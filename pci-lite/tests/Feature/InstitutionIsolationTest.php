<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\PciControl;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InstitutionIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function control(): PciControl
    {
        return PciControl::create([
            'requirement_number' => 1, 'control_code' => 'R01-D01',
            'title' => 'Shared control', 'description' => 'Illustrative', 'category' => 'Network',
        ]);
    }

    private function institution(string $label, PciControl $control, string $status): array
    {
        $institution = Institution::create(['name' => "Bank $label", 'institution_type' => 'Bank', 'status' => 'Active']);
        $assessment = Assessment::create([
            'institution_id' => $institution->id, 'title' => "Assessment $label",
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ]);
        AssessmentResult::create([
            'assessment_id' => $assessment->id, 'pci_control_id' => $control->id,
            'status' => $status, 'notes' => "Private notes $label",
        ]);
        $uploader = User::factory()->create(['role' => 'assessor']);
        $uploader->institutions()->attach($institution->id);
        $evidence = new Evidence([
            'assessment_id' => $assessment->id, 'pci_control_id' => $control->id,
            'title' => "Evidence $label", 'file_name' => "$label.txt",
            'file_path' => "evidence/$label.enc", 'evidence_type' => 'Document',
        ]);
        $evidence->uploaded_by = $uploader->id;
        $evidence->validated = false;
        $evidence->save();
        $this->sealEvidence($evidence, "Private file $label");

        return [$institution, $assessment, $evidence];
    }

    private function fixture(): array
    {
        Storage::fake('local');
        $control = $this->control();

        return [
            $control,
            $this->institution('Alpha', $control, 'Compliant'),
            $this->institution('Beta', $control, 'Non-compliant'),
        ];
    }

    private function member(Institution $institution, string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->institutions()->attach($institution->id);

        return $user;
    }

    public static function roles(): array
    {
        return array_map(fn ($role) => [$role], ['administrator', 'assessor', 'reviewer', 'viewer']);
    }

    #[DataProvider('roles')]
    public function test_lists_and_dashboard_exclude_other_institutions(string $role): void
    {
        [, [$alpha, $assessmentA], [$beta, $assessmentB]] = $this->fixture();
        $actor = $this->member($alpha, $role);
        $this->actingAsVerified($actor);
        $dash = $this->get(route('dashboard'))->assertOk()
            ->assertSee('Bank Alpha')->assertDontSee('Bank Beta')
            ->assertSee('Assessment Alpha')->assertDontSee('Assessment Beta')
            ->assertViewHas('institutions', 1)->assertViewHas('average', fn ($value) => $value === null)
            ->assertViewHas('gaps', 0)->assertViewHas('controls', 36);
        $this->assertStringContainsString('no-store', $dash->headers->get('Cache-Control'));

        $this->get(route('institutions.index'))->assertOk()
            ->assertSee('Bank Alpha')->assertDontSee('Bank Beta')
            ->assertViewHas('institutions', fn ($page) => $page->total() === 1);
        $this->get(route('assessments.index'))->assertOk()
            ->assertSee('Assessment Alpha')->assertDontSee('Assessment Beta')
            ->assertViewHas('assessments', fn ($page) => $page->total() === 1);
        $this->get(route('evidence.index'))->assertOk()
            ->assertSee('Evidence Alpha')->assertDontSee('Evidence Beta')
            ->assertViewHas('evidence', fn ($page) => $page->total() === 1);
        $this->get(route('assessments.show', $assessmentA))->assertOk()->assertSee('Private notes Alpha');
        $this->get(route('reports.summary', $assessmentA))->assertOk()->assertDontSee('Private notes Beta');
    }

    public static function foreignObjectRoutes(): array
    {
        $routes = [
            ['GET', 'institutions.edit', 'institution'],
            ['PUT', 'institutions.update', 'institution'],
            ['PATCH', 'institutions.update', 'institution'],
            ['DELETE', 'institutions.destroy', 'institution'],
            ['GET', 'assessments.show', 'assessment'],
            ['GET', 'assessments.edit', 'assessment'],
            ['PUT', 'assessments.update', 'assessment'],
            ['PATCH', 'assessments.update', 'assessment'],
            ['POST', 'assessments.results', 'assessment'],
            ['DELETE', 'assessments.destroy', 'assessment'],
            ['GET', 'evidence.download', 'evidence'],
            ['POST', 'evidence.review', 'evidence'],
            ['DELETE', 'evidence.destroy', 'evidence'],
            ['GET', 'reports.summary', 'assessment'],
            ['GET', 'reports.csv', 'assessment'],
        ];

        $cases = [];
        foreach (['administrator', 'assessor', 'reviewer', 'viewer'] as $role) {
            foreach ($routes as [$method, $name, $model]) {
                $cases["$role $method $name"] = [$role, $method, $name, $model];
            }
        }

        return $cases;
    }

    #[DataProvider('foreignObjectRoutes')]
    public function test_guessed_foreign_record_ids_cannot_be_accessed_or_mutated(
        string $role, string $method, string $name, string $model
    ): void {
        [$control, [$alpha], [$beta, $assessment, $evidence]] = $this->fixture();
        $actor = $this->member($alpha, $role);
        $this->actingAsVerified($actor);
        $record = match ($model) {
            'institution' => $beta,
            'assessment' => $assessment,
            'evidence' => $evidence,
        };
        $data = match ($name) {
            'institutions.update' => ['name' => 'Forged bank', 'institution_type' => 'Bank', 'status' => 'Active'],
            'assessments.update' => [
                'institution_id' => $beta->id, 'title' => 'Forged assessment',
                'assessment_date' => '2026-01-15', 'status' => 'Draft',
            ],
            'assessments.results' => ['statuses' => [$control->id => 'Compliant']],
            default => [],
        };
        $response = $this->json($method, route($name, $record), $data);
        $response->assertNotFound();
        $this->json($method, route($name, 999999), $data)->assertNotFound();
        $this->assertDatabaseHas('institutions', ['id' => $beta->id, 'name' => 'Bank Beta']);
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'title' => 'Assessment Beta', 'institution_id' => $beta->id]);
        $this->assertDatabaseHas('assessment_results', [
            'assessment_id' => $assessment->id, 'status' => 'Non-compliant', 'notes' => 'Private notes Beta',
        ]);
        $this->assertDatabaseHas('evidence', ['id' => $evidence->id, 'validated' => false, 'reviewed_by' => null]);
        Storage::disk('local')->assertExists('evidence/Beta.enc');
        $this->assertDatabaseCount('evidence', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_create_and_upload_selectors_and_submitted_ids_are_scoped(): void
    {
        [, [$alpha, $assessmentA], [$beta, $assessmentB]] = $this->fixture();
        $actor = $this->member($alpha, 'assessor');
        $this->actingAsVerified($actor);
        $this->get(route('assessments.create'))->assertOk()->assertSee('Bank Alpha')->assertDontSee('Bank Beta');
        $this->get(route('evidence.create', ['assessment_id' => $assessmentB->id]))
            ->assertOk()->assertSee('Assessment Alpha')->assertDontSee('Assessment Beta');
        $this->postJson(route('assessments.store'), [
            'institution_id' => $beta->id, 'title' => 'Cross-tenant write',
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ])->assertNotFound();
        $this->post(route('evidence.store'), [
            'assessment_id' => $assessmentB->id, 'title' => 'Cross-tenant upload', 'evidence_type' => 'Document',
            'file' => UploadedFile::fake()->createWithContent('new.txt', 'Synthetic proof'),
        ])->assertNotFound();
        $this->assertDatabaseCount('assessments', 2);
        $this->assertDatabaseCount('assessment_results', 2);
        $this->assertDatabaseCount('evidence', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles());

        $this->post(route('assessments.store'), [
            'institution_id' => $alpha->id, 'title' => 'Authorized assessment',
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ])->assertRedirect();
        $this->assertDatabaseHas('assessments', ['institution_id' => $alpha->id, 'title' => 'Authorized assessment']);
        $this->post(route('evidence.store'), [
            'assessment_id' => $assessmentA->id, 'title' => 'Authorized upload', 'evidence_type' => 'Document',
            'file' => UploadedFile::fake()->createWithContent('new.txt', 'Synthetic proof'),
        ])->assertRedirect();
        $this->assertDatabaseHas('evidence', ['assessment_id' => $assessmentA->id, 'title' => 'Authorized upload']);
    }

    public function test_assessment_cannot_be_reparented_even_when_member_of_both_institutions(): void
    {
        [, [$alpha, $assessmentA], [$beta]] = $this->fixture();
        $actor = $this->member($alpha, 'administrator');
        $actor->institutions()->attach($beta->id);
        $this->actingAsVerified($actor);
        $this->get(route('assessments.edit', $assessmentA))->assertOk()->assertSee('Institution (fixed)')
            ->assertDontSee('Bank Beta');
        $this->patchJson(route('assessments.update', $assessmentA), [
            'institution_id' => $beta->id, 'title' => 'Moved',
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ])->assertUnprocessable()->assertJsonValidationErrors('institution_id');
        $this->assertDatabaseHas('assessments', ['id' => $assessmentA->id, 'institution_id' => $alpha->id, 'title' => 'Assessment Alpha']);
        $this->patch(route('assessments.update', $assessmentA), [
            'title' => 'Updated locally', 'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ])->assertRedirect();
        $this->assertDatabaseHas('assessments', ['id' => $assessmentA->id, 'institution_id' => $alpha->id, 'title' => 'Updated locally']);
    }

    public function test_multi_membership_is_explicit_and_revocation_applies_without_relogin(): void
    {
        [, [$alpha, $assessmentA], [$beta, $assessmentB, $evidenceB]] = $this->fixture();
        $actor = $this->member($alpha, 'reviewer');
        $this->actingAsVerified($actor);
        $this->get(route('assessments.show', $assessmentA))->assertOk();
        $this->get(route('reports.csv', $assessmentB))->assertNotFound();
        $actor->institutions()->attach($beta->id);
        $this->get(route('dashboard'))->assertViewHas('institutions', 2)->assertViewHas('average', fn ($value) => $value === null)->assertViewHas('gaps', 0);
        $report = $this->get(route('reports.csv', $assessmentB))->assertOk();
        $content = $report->streamedContent();
        $this->assertStringContainsString('Private notes Beta', $content);
        $this->assertStringNotContainsString('Private notes Alpha', $content);
        $download = $this->get(route('evidence.download', $evidenceB))->assertOk();
        $this->assertSame('Private file Beta', $download->streamedContent());
        $actor->institutions()->detach($beta->id);
        $this->get(route('reports.csv', $assessmentB))->assertNotFound();
        $this->get(route('evidence.download', $evidenceB))->assertNotFound();
        $this->get(route('dashboard'))->assertViewHas('institutions', 1)->assertViewHas('average', fn ($value) => $value === null);
    }

    public function test_unassigned_admin_cannot_access_existing_records_but_can_create_new_institution(): void
    {
        [, [$alpha, $assessmentA], [$beta]] = $this->fixture();
        $admin = User::factory()->create(['role' => 'administrator']);
        $other = User::factory()->create(['role' => 'administrator']);
        $this->actingAsVerified($admin)->get(route('dashboard'))->assertOk()->assertViewHas('institutions', 0);
        $this->get(route('assessments.show', $assessmentA))->assertNotFound();
        $this->get(route('institutions.edit', $alpha))->assertNotFound();
        $this->post(route('institutions.store'), ['name' => 'Bank Gamma', 'institution_type' => 'Bank', 'status' => 'Active'])->assertRedirect();
        $gamma = Institution::where('name', 'Bank Gamma')->firstOrFail();
        $this->assertDatabaseHas('institution_user', ['institution_id' => $gamma->id, 'user_id' => $admin->id]);
        $this->assertDatabaseMissing('institution_user', ['institution_id' => $gamma->id, 'user_id' => $other->id]);
        $this->get(route('institutions.edit', $gamma))->assertOk();
        $this->actingAsVerified($other)->get(route('institutions.edit', $gamma))->assertNotFound();
    }

    public function test_membership_operator_commands_grant_and_revoke_idempotently(): void
    {
        [, [$alpha, $assessmentA]] = $this->fixture();
        $actor = User::factory()->create(['email' => 'member@example.test', 'role' => 'viewer']);
        $args = ['email' => $actor->email, 'institution' => (string) $alpha->id, 'action' => 'grant'];
        $prompt = "Grant {$actor->email} access to institution #{$alpha->id} ({$alpha->name})?";
        $this->artisan('pci-lite:membership', $args)->expectsConfirmation($prompt, 'no')->assertExitCode(1);
        $this->assertDatabaseMissing('institution_user', ['user_id' => $actor->id]);
        foreach ([1, 2] as $_) {
            $this->artisan('pci-lite:membership', $args)->expectsConfirmation($prompt, 'yes')->assertSuccessful();
        }
        $this->assertSame(1, $actor->institutions()->count());
        $this->actingAsVerified($actor)->get(route('assessments.show', $assessmentA))->assertOk();
        $args['action'] = 'revoke';
        $this->artisan('pci-lite:membership', $args)
            ->expectsConfirmation("Revoke {$actor->email} access to institution #{$alpha->id} ({$alpha->name})?", 'yes')->assertSuccessful();
        $this->get(route('assessments.show', $assessmentA))->assertNotFound();
        $args['action'] = 'invalid';
        $this->artisan('pci-lite:membership', $args)->assertExitCode(1);
    }

    public function test_empty_membership_and_generic_file_route_fail_closed(): void
    {
        [, [$alpha, $assessmentA, $evidenceA]] = $this->fixture();
        $user = User::factory()->create(['role' => 'reviewer']);
        $this->actingAsVerified($user)->get(route('dashboard'))->assertOk()->assertViewHas('institutions', 0)
            ->assertViewHas('average', fn ($value) => $value === null);
        $this->get(route('assessments.index'))->assertViewHas('assessments', fn ($page) => $page->total() === 0);
        $this->get(route('evidence.download', $evidenceA))->assertNotFound();
        $user->institutions()->attach($alpha->id);
        $this->get('/storage/evidence/Alpha.enc')->assertNotFound();
        $this->assertFalse(config('filesystems.disks.local.serve'));
        $this->get(route('assessments.show', 'not-a-number'))->assertNotFound();
    }
}
