<?php

namespace Tests\Feature;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\RemediationTask;
use App\Models\User;
use App\Services\ReportingAnalytics;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportingAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Storage::fake('local');
        $bank = Institution::create(['name' => 'Synthetic Bank A', 'institution_type' => 'Bank']);
        $foreign = Institution::create(['name' => 'Foreign Bank B', 'institution_type' => 'Bank']);
        $reviewer = User::factory()->create(['role' => 'reviewer']);
        $worker = User::factory()->create(['role' => 'assessor']);
        $reviewer->institutions()->attach($bank->id);
        $worker->institutions()->attach($bank->id);
        return [$bank, $foreign, $reviewer, $worker];
    }

    private function assessment(Institution $bank, string $title, string $date, bool $versioned = true): Assessment
    {
        $record = new Assessment(['institution_id' => $bank->id, 'title' => $title, 'assessment_date' => $date, 'status' => 'Draft']);
        $record->framework_version = $versioned ? PciLiteFrameworkV1::VERSION : PciLiteFrameworkV1::LEGACY;
        $record->save();
        return $record;
    }

    private function report(User $actor, Institution $bank): array
    {
        return app(ReportingAnalytics::class)->forInstitution($actor, $bank);
    }

    private function evidence(Assessment $a, int $control, User $worker, User $reviewer, string $state): Evidence
    {
        $item = Evidence::create(['assessment_id' => $a->id, 'pci_control_id' => $control,
            'title' => 'Synthetic proof', 'file_name' => 'secret-name.txt', 'file_path' => 'evidence/report-'.uniqid().'.enc', 'evidence_type' => 'Document']);
        $item->forceFill(['uploaded_by' => $worker->id])->save();
        $this->sealEvidence($item, 'Synthetic confidential evidence body');
        if ($state === 'eligible') {
            $item->forceFill(['validated' => true, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();
        } elseif ($state === 'retired') {
            $item->forceFill(['retired_at' => now()])->save();
        } elseif ($state === 'unavailable') {
            $item->forceFill(['scan_status' => 'pending'])->save();
        }
        return $item;
    }

    public function test_landing_and_all_report_formats_are_institution_scoped(): void
    {
        [$bank, $foreign, $reviewer] = $this->fixture();
        $this->assessment($bank, 'Visible review', '2026-12-20');
        $this->assessment($foreign, 'Hidden review', '2026-12-21');
        $this->actingAsVerified($reviewer)->get(route('reports.analytics'))->assertOk()
            ->assertSee('Synthetic Bank A')->assertDontSee('Foreign Bank B')->assertViewHas('report', fn ($value) => $value === null);
        $this->get(route('reports.analytics', $bank))->assertOk()->assertSee('Visible review')->assertDontSee('Hidden review');
        foreach (['reports.analytics', 'reports.analytics.csv', 'reports.analytics.print'] as $route) {
            $this->get(route($route, $foreign))->assertNotFound();
        }
        $reviewer->institutions()->detach($bank->id);
        $this->get(route('reports.analytics.csv', $bank))->assertNotFound();
        $this->expectException(ModelNotFoundException::class);
        $this->report($reviewer, $bank);
    }

    public function test_read_access_is_distinct_from_export_and_requires_verified_session(): void
    {
        [$bank, , $reviewer, $assessor] = $this->fixture();
        $viewer = User::factory()->create(['role' => 'viewer']);
        $viewer->institutions()->attach($bank->id);
        $this->getJson(route('reports.analytics', $bank))->assertUnauthorized();
        foreach ([$viewer, $assessor] as $actor) {
            $this->actingAsVerified($actor)->get(route('reports.analytics', $bank))->assertOk()
                ->assertDontSee('Export readiness CSV');
            $this->get(route('reports.analytics.csv', $bank))->assertForbidden();
            $this->get(route('reports.analytics.print', $bank))->assertForbidden();
        }
        $this->actingAsVerified($reviewer)->withSession(['recent_totp_at' => now()->subMinutes(6)->timestamp]);
        $this->get(route('reports.analytics', $bank))->assertOk();
        $this->get(route('reports.analytics.csv', $bank))->assertForbidden();
        $this->get(route('reports.analytics.print', $bank))->assertForbidden();
        $this->actingAsVerified($reviewer)->get(route('reports.analytics.print', $bank))->assertOk();
        $this->withSession(['verified_auth_version' => -1])->getJson(route('reports.analytics', $bank))->assertUnauthorized();
    }

    public function test_latest_is_by_assessment_date_and_history_excludes_legacy_and_foreign(): void
    {
        [$bank, $foreign, $reviewer, $worker] = $this->fixture();
        $latest = $this->assessment($bank, 'Newest v1', '2026-12-20');
        $old = $this->assessment($bank, 'Older v1', '2026-11-20');
        $this->assessment($bank, 'Legacy newer', '2026-12-25', false);
        $this->assessment($foreign, 'Foreign v1', '2026-12-26');
        $control = $latest->catalog()->firstOrFail();
        $item = $this->evidence($latest, $control->id, $worker, $reviewer, 'eligible');
        $latest->results()->make(['pci_control_id' => $control->id, 'status' => 'Compliant', 'notes' => 'Synthetic rationale'])
            ->forceFill(['assessed_by' => $worker->id, 'assessed_at' => now()])->save();
        $report = $this->report($reviewer, $bank);
        $this->assertSame($latest->id, $report['latest']->id);
        $this->assertSame([$old->id, $latest->id], $report['history']->pluck('id')->all());
        $this->assertSame([0, 2], $report['history']->pluck('readiness')->all());
        $this->assertSame(1, $report['excludedCount']);
        $this->assertCount(12, $report['latestScore']['requirements']);
        // Prior scores are live recalculations: retirement removes compliance credit.
        $item->forceFill(['retired_at' => now()])->save();
        $this->assertSame(0, $this->report($reviewer, $bank)['latestScore']['score']);
    }

    public function test_risk_and_evidence_metrics_use_effective_state_and_latest_assessment_only(): void
    {
        [$bank, , $reviewer, $worker] = $this->fixture();
        $older = $this->assessment($bank, 'Old', '2026-11-20');
        $latest = $this->assessment($bank, 'Latest', '2026-12-20');
        $controls = $latest->catalog()->limit(3)->get();
        foreach (['eligible', 'awaiting_review', 'retired', 'unavailable'] as $state) {
            $this->evidence($latest, $controls[0]->id, $worker, $reviewer, $state);
        }
        $this->evidence($older, $controls[0]->id, $worker, $reviewer, 'eligible');
        foreach ([
            [$latest, $controls[0]->id, 'Open', 5, 4, today()->subDay()->toDateString()],
            [$latest, $controls[1]->id, 'Closed', null, null, null],
            [$latest, $controls[2]->id, 'Pending verification', 3, 4, today()->toDateString()],
            [$older, $controls[0]->id, 'Open', 5, 5, today()->subDay()->toDateString()],
        ] as [$assessment, $control, $status, $likelihood, $impact, $due]) {
            $task = new RemediationTask;
            $task->forceFill(['assessment_id' => $assessment->id, 'pci_control_id' => $control, 'status' => $status,
                'likelihood' => $likelihood, 'impact' => $impact, 'due_on' => $due, 'opened_at' => now()])->save();
        }
        $report = $this->report($reviewer, $bank);
        $this->assertSame(['open' => 3, 'overdue' => 1, 'critical' => 1, 'high' => 1, 'unclassified' => 1,
            'awaiting_verification' => 1, 'needs_reassessment' => 1, 'closed' => 0], $report['risk']);
        $this->assertSame(['total' => 4, 'eligible' => 1, 'awaiting_review' => 1, 'unavailable' => 1, 'retired' => 1], $report['evidence']);
    }

    public function test_csv_and_print_are_private_audited_formula_safe_and_exclude_evidence_payloads(): void
    {
        [$bank, , $reviewer, $worker] = $this->fixture();
        $bank->update(['name' => '=1+1']);
        $latest = $this->assessment($bank, '@Synthetic review', '2026-12-20');
        $this->evidence($latest, $latest->catalog()->firstOrFail()->id, $worker, $reviewer, 'eligible');
        $this->actingAsVerified($reviewer);
        $csv = $this->get(route('reports.analytics.csv', $bank))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $csv->headers->get('Cache-Control'));
        $text = $csv->streamedContent();
        $this->assertStringContainsString("'=1+1", $text);
        $this->assertStringContainsString("'@Synthetic review", $text);
        $this->assertStringContainsString('Current recalculation', $text);
        $this->assertStringNotContainsString('secret-name.txt', $text);
        $this->assertStringNotContainsString('Synthetic confidential evidence body', $text);
        $print = $this->get(route('reports.analytics.print', $bank))->assertOk()->assertSee('Save as PDF')
            ->assertSee('not PCI DSS certification')->assertDontSee('secret-name.txt');
        $this->assertStringContainsString('no-store', $print->headers->get('Cache-Control'));
        foreach (['reports.analytics.csv', 'reports.analytics.print'] as $event) {
            $this->assertDatabaseHas('security_audit_logs', ['event' => $event, 'actor_id' => $reviewer->id,
                'institution_id' => $bank->id, 'resource_type' => 'institution', 'resource_id' => $bank->id, 'outcome' => 'success']);
        }
    }

    public function test_empty_and_invalid_catalog_are_not_presented_as_valid_scores(): void
    {
        [$bank, , $reviewer] = $this->fixture();
        $report = $this->report($reviewer, $bank);
        $this->assertNull($report['latest']);
        $this->assertCount(0, $report['history']);
        $this->actingAsVerified($reviewer)->get(route('reports.analytics', $bank))->assertOk()->assertSee('No v1 assessments');
        $latest = $this->assessment($bank, 'Invalid catalog review', '2026-12-20');
        $latest->catalog()->firstOrFail()->update(['title' => 'Synthetic catalog modification']);
        $report = $this->report($reviewer, $bank);
        $this->assertFalse($report['history'][0]['valid']);
        $this->assertNull($report['history'][0]['readiness']);
        $this->assertNull($report['history'][0]['coverage']);
        $this->get(route('reports.analytics', $bank))->assertOk()->assertSee('Catalog validation failed');
    }

    public function test_comparison_is_bounded_and_uses_id_to_break_date_ties(): void
    {
        [$bank, , $reviewer] = $this->fixture();
        for ($i = 0; $i < 25; $i++) {
            $latest = $this->assessment($bank, 'Same date '.$i, '2026-12-20');
        }
        $report = $this->report($reviewer, $bank);
        $this->assertCount(24, $report['history']);
        $this->assertTrue($report['truncated']);
        $this->assertSame($latest->id, $report['latest']->id);
        $this->assertSame($latest->id, $report['history']->last()['id']);
        $this->assertSame($latest->id - 23, $report['history']->first()['id']);
    }

    public function test_audit_outage_blocks_export_before_streaming(): void
    {
        [$bank, , $reviewer] = $this->fixture();
        $this->actingAsVerified($reviewer);
        DB::unprepared("CREATE TRIGGER test_analytics_audit_outage BEFORE INSERT ON security_audit_logs BEGIN SELECT RAISE(ABORT, 'Synthetic outage'); END");
        $this->getJson(route('reports.analytics.csv', $bank))->assertStatus(503);
    }
}
