<?php

namespace Tests\Feature;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\PciControl;
use App\Models\User;
use App\Services\ComplianceScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ControlAssessmentEngineTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('local');
        $bank = Institution::create(['name' => 'Synthetic bank', 'institution_type' => 'Bank']);
        $actor = User::factory()->create(['role' => 'assessor']);
        $reviewer = User::factory()->create(['role' => 'reviewer']);
        foreach ([$actor, $reviewer] as $user) {
            $user->institutions()->attach($bank->id);
        }
        $this->actingAsVerified($actor)->post(route('assessments.store'), [
            'institution_id' => $bank->id, 'title' => 'Readiness review',
            'assessment_date' => '2026-12-20', 'status' => 'Draft', 'summary' => 'Synthetic scope',
        ])->assertRedirect();
        $assessment = Assessment::firstOrFail();
        return [$assessment, $actor, $reviewer, $assessment->catalog()->get()];
    }

    private function score(Assessment $a): array
    {
        return app(ComplianceScoringService::class)->calculate($a->fresh());
    }

    private function decide(Assessment $a, int $id, string $status, array $extra = [])
    {
        return $this->postJson(route('assessments.results', $a), array_replace([
            'revision' => $a->fresh()->result_revision,
            'statuses' => [$id => $status], 'notes' => [$id => 'Synthetic decision rationale'],
        ], $extra));
    }

    private function reviewed(Assessment $a, int $id, User $actor, User $reviewer): Evidence
    {
        $item = Evidence::create(['assessment_id' => $a->id, 'pci_control_id' => $id, 'title' => 'Synthetic proof',
            'file_name' => 'proof.txt', 'file_path' => 'evidence/test-'.$id.'-'.uniqid().'.enc', 'evidence_type' => 'Document']);
        $item->forceFill(['uploaded_by' => $actor->id])->save();
        $this->sealEvidence($item, 'Synthetic proof');
        $item->forceFill(['reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'validated' => true])->save();
        return $item;
    }

    public function test_new_framework_covers_twelve_requirements_and_initializes_all_checkpoints(): void
    {
        [$a, , , $controls] = $this->fixture();
        $this->assertSame(PciLiteFrameworkV1::VERSION, $a->framework_version);
        $this->assertCount(36, $controls);
        $this->assertCount(12, $controls->groupBy('requirement_number'));
        $this->assertCount(36, $a->results);
        $score = $this->score($a);
        $this->assertTrue($score['catalog_valid']);
        $this->assertSame(0, $score['score']);
        $this->assertSame(0, $score['coverage']);
        $this->assertSame(36, $score['not_assessed']);
    }

    public function test_unassessed_and_missing_rows_cannot_inflate_readiness(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $id = $controls[0]->id;
        $this->reviewed($a, $id, $actor, $reviewer);
        $this->decide($a, $id, 'Compliant')->assertRedirect();
        $a->results()->where('pci_control_id', $controls[1]->id)->delete();
        $score = $this->score($a);
        $this->assertSame(2, $score['score']); // floor(100 / 36)
        $this->assertSame(2, $score['coverage']);
        $this->assertSame(35, $score['not_assessed']);
        $this->assertFalse($score['complete']);
    }

    public function test_compliant_and_na_require_reviewed_linked_evidence_and_rationale(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $id = $controls[0]->id;
        $this->decide($a, $id, 'Compliant')->assertUnprocessable()->assertJsonValidationErrors("statuses.{$id}");
        $this->reviewed($a, $controls[1]->id, $actor, $reviewer);
        $this->decide($a, $id, 'Not applicable')->assertUnprocessable();
        $item = $this->reviewed($a, $id, $actor, $reviewer);
        $item->forceFill(['scan_status' => 'pending'])->save();
        $this->decide($a, $id, 'Not applicable')->assertUnprocessable();
        $item->forceFill(['scan_status' => 'clean'])->save();
        $this->decide($a, $id, 'Not applicable', ['notes' => [$id => '']])->assertUnprocessable();
        $this->decide($a, $id, 'Not applicable')->assertRedirect();
        $score = $this->score($a);
        $this->assertSame(35, $score['applicable']);
        $this->assertSame(1, $score['not_applicable']);
        $this->assertSame(0, $score['score']);
    }

    public function test_evidence_retirement_reopens_effective_decision(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $id = $controls[0]->id;
        $item = $this->reviewed($a, $id, $actor, $reviewer);
        $this->decide($a, $id, 'Not applicable')->assertRedirect();
        $item->forceFill(['retired_at' => now()])->save();
        $score = $this->score($a);
        $this->assertSame('Not applicable', $score['rows'][$id]['reported']);
        $this->assertSame('Not assessed', $score['rows'][$id]['effective']);
        $this->assertSame(36, $score['applicable']);
        $this->assertSame(0, $score['coverage']);
    }

    public function test_gap_plan_is_mandatory_and_partial_credit_is_explicit(): void
    {
        [$a, , , $controls] = $this->fixture();
        $id = $controls[0]->id;
        $this->decide($a, $id, 'Partially compliant')->assertUnprocessable();
        $this->decide($a, $id, 'Partially compliant', [
            'remediation_owner' => [$id => 'Network team'], 'remediation_due_on' => [$id => '2027-01-20'],
            'remediation_action' => [$id => 'Review configuration'],
        ])->assertRedirect();
        $score = $this->score($a);
        $this->assertSame(1, $score['score']); // floor(50 / 36)
        $this->assertSame(1, $score['gaps']);
        $this->assertSame(16, $score['requirements'][1]['score']); // 0.5 / 3
        $this->assertDatabaseHas('assessment_results', ['assessment_id' => $a->id, 'pci_control_id' => $id,
            'remediation_owner' => 'Network team']);
    }

    public function test_legacy_control_and_forged_attribution_are_rejected(): void
    {
        [$a, , , $controls] = $this->fixture();
        $legacy = PciControl::create(['requirement_number' => 1, 'control_code' => 'legacy-X',
            'title' => 'Example', 'description' => 'Legacy', 'category' => 'Demo']);
        $this->decide($a, $legacy->id, 'Not assessed')->assertUnprocessable();
        $this->decide($a, $controls[0]->id, 'Not assessed', ['assessed_by' => 999])->assertUnprocessable();
        $this->postJson(route('evidence.store'), ['assessment_id' => $a->id, 'pci_control_id' => $legacy->id,
            'title' => 'Wrong framework', 'evidence_type' => 'Document',
            'file' => UploadedFile::fake()->createWithContent('proof.txt', 'Synthetic proof')])->assertUnprocessable();
        $this->assertDatabaseCount('evidence', 0);
    }

    public function test_completion_is_blocked_until_all_decisions_documented_and_scope_present(): void
    {
        [$a, , , $controls] = $this->fixture();
        $payload = ['title' => $a->title, 'assessment_date' => '2026-12-20', 'status' => 'Completed', 'summary' => 'Synthetic scope'];
        $this->patchJson(route('assessments.update', $a), $payload)->assertUnprocessable();
        $ids = $controls->pluck('id')->all();
        $this->postJson(route('assessments.results', $a), [
            'revision' => $a->fresh()->result_revision,
            'statuses' => array_fill_keys($ids, 'Non-compliant'),
            'notes' => array_fill_keys($ids, 'Not implemented in synthetic scope'),
            'remediation_owner' => array_fill_keys($ids, 'Security team'),
            'remediation_due_on' => array_fill_keys($ids, '2027-01-20'),
            'remediation_action' => array_fill_keys($ids, 'Implement and retest'),
        ])->assertRedirect();
        $this->assertTrue($this->score($a)['complete']);
        $this->assertSame(0, $this->score($a)['score']);
        $this->patchJson(route('assessments.update', $a), array_replace($payload, ['summary' => '']))->assertUnprocessable();
        $this->patchJson(route('assessments.update', $a), $payload)->assertRedirect();
        $this->assertSame('Completed', $a->fresh()->status);
    }

    public function test_stale_revision_blocks_overwrite_and_bulk_validation_is_atomic(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $first = $controls[0]->id; $second = $controls[1]->id;
        $this->reviewed($a, $first, $actor, $reviewer);
        $this->postJson(route('assessments.results', $a), ['revision' => 0,
            'statuses' => [$first => 'Compliant', $second => 'Compliant'],
            'notes' => [$first => 'Evidence present', $second => 'Missing evidence']])->assertUnprocessable();
        $this->assertSame('Not assessed', $this->score($a)['rows'][$first]['reported']);
        $this->decide($a, $first, 'Compliant')->assertRedirect();
        $this->decide($a, $first, 'Not assessed', ['revision' => 0])->assertStatus(409);
        $this->assertSame('Compliant', $this->score($a)['rows'][$first]['reported']);
    }

    public function test_catalog_drift_fails_closed(): void
    {
        [$a, , , $controls] = $this->fixture();
        DB::table('pci_controls')->where('id', $controls[0]->id)->update(['title' => 'Changed catalog']);
        $score = $this->score($a);
        $this->assertFalse($score['catalog_valid']);
        $this->assertNull($score['score']);
        $this->assertFalse($score['complete']);
        $this->decide($a, $controls[0]->id, 'Not assessed')->assertStatus(503);
    }

    public function test_reports_escape_spreadsheet_formulas_and_preserve_scope(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $id = $controls[0]->id;
        $this->reviewed($a, $id, $actor, $reviewer);
        $this->decide($a, $id, 'Compliant', ['notes' => [$id => '=1+1']])->assertRedirect();
        $this->actingAsVerified($reviewer);
        $this->postJson(route('assessments.results', $a), ['revision' => 1, 'statuses' => [$id => 'Not assessed']])->assertForbidden();
        $response = $this->get(route('reports.csv', $a))->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=1+1", $csv);
        $this->assertStringContainsString('Effective status', $csv);
        $this->assertStringContainsString(PciLiteFrameworkV1::VERSION, $csv);
        $reviewer->institutions()->detach($a->institution_id);
        $this->get(route('reports.csv', $a))->assertNotFound();
    }
    public function test_real_upload_scan_review_then_compliant_decision(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $id = $controls[0]->id;
        $this->post(route('evidence.store'), ['assessment_id' => $a->id, 'pci_control_id' => $id,
            'title' => 'Mapped proof', 'evidence_type' => 'Document',
            'file' => UploadedFile::fake()->createWithContent('proof.txt', 'Synthetic proof')])->assertRedirect();
        $item = Evidence::firstOrFail();
        $this->decide($a, $id, 'Compliant')->assertUnprocessable();
        $this->mock(\App\Services\EvidenceScanner::class)->shouldReceive('scan')->once()->with('Synthetic proof')->andReturn('clean');
        $this->artisan('pci-lite:evidence', ['id' => (string) $item->id, 'action' => 'scan'])
            ->expectsConfirmation("Confirm scan for evidence #{$item->id}?", 'yes')->assertSuccessful();
        $this->decide($a, $id, 'Compliant')->assertUnprocessable();
        $this->actingAsVerified($reviewer)->post(route('evidence.review', $item))->assertRedirect();
        $this->actingAsVerified($actor);
        $this->decide($a, $id, 'Compliant')->assertRedirect();
        $this->assertSame('Compliant', $this->score($a)['rows'][$id]['effective']);
    }

    public function test_dashboard_average_is_scoped_and_excludes_legacy(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $this->reviewed($a, $controls[0]->id, $actor, $reviewer);
        $this->decide($a, $controls[0]->id, 'Compliant')->assertRedirect();
        $legacy = Assessment::create(['institution_id' => $a->institution_id, 'title' => 'Legacy demo',
            'assessment_date' => '2026-12-20', 'status' => 'Draft']);
        $legacyControl = PciControl::create(['requirement_number' => 1, 'control_code' => 'legacy-score',
            'title' => 'Legacy example', 'description' => 'Legacy', 'category' => 'Demo']);
        $legacy->results()->create(['pci_control_id' => $legacyControl->id, 'status' => 'Compliant']);
        $this->assertSame(100, $this->score($legacy)['score']);
        $foreign = Institution::create(['name' => 'Foreign bank', 'institution_type' => 'Bank']);
        $other = new Assessment(['institution_id' => $foreign->id, 'title' => 'Foreign review',
            'assessment_date' => '2026-12-20', 'status' => 'Draft']);
        $other->framework_version = PciLiteFrameworkV1::VERSION;
        $other->save();
        $this->get(route('dashboard'))->assertOk()->assertViewHas('average', 2)->assertDontSee('Foreign review');
        $actor->institutions()->attach($foreign->id);
        $this->get(route('dashboard'))->assertOk()->assertViewHas('average', 1)->assertSee('Foreign review');
        $actor->institutions()->detach($foreign->id);
        $this->get(route('dashboard'))->assertOk()->assertViewHas('average', 2)->assertDontSee('Foreign review');
    }
    public function test_all_na_never_displays_a_perfect_score_or_allows_completion(): void
    {
        [$a, $actor, $reviewer, $controls] = $this->fixture();
        $ids = $controls->pluck('id')->all();
        foreach ($ids as $id) {
            $this->reviewed($a, $id, $actor, $reviewer);
        }
        $this->postJson(route('assessments.results', $a), [
            'revision' => 0, 'statuses' => array_fill_keys($ids, 'Not applicable'),
            'notes' => array_fill_keys($ids, 'Synthetic applicability rationale'),
        ])->assertRedirect();
        $score = $this->score($a);
        $this->assertNull($score['score']);
        $this->assertSame(100, $score['coverage']);
        $this->assertSame(0, $score['applicable']);
        $this->assertFalse($score['complete']);
    }
}
