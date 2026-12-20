<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\PciControl;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RoleAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public static function permissions(): array
    {
        $admin = ['administrator'];
        $writers = ['administrator', 'assessor'];
        $reviewers = ['administrator', 'reviewer'];
        $everyone = ['administrator', 'assessor', 'reviewer', 'viewer'];

        // This independent expected matrix covers the original workspace routes; remediation has its own workflow suite.
        $routes = [
            'dashboard' => ['GET', $everyone],
            'institutions.index' => ['GET', $everyone],
            'institutions.create' => ['GET', $admin],
            'institutions.store' => ['POST', $admin],
            'institutions.edit' => ['GET', $admin],
            'institutions.update' => ['PUT', $admin],
            'institutions.destroy' => ['DELETE', $admin],
            'assessments.index' => ['GET', $everyone],
            'assessments.create' => ['GET', $writers],
            'assessments.store' => ['POST', $writers],
            'assessments.show' => ['GET', $everyone],
            'assessments.edit' => ['GET', $writers],
            'assessments.update' => ['PUT', $writers],
            'assessments.results' => ['POST', $writers],
            'assessments.destroy' => ['DELETE', $admin],
            'evidence.index' => ['GET', $everyone],
            'evidence.create' => ['GET', $writers],
            'evidence.store' => ['POST', $writers],
            'evidence.download' => ['GET', $reviewers],
            'evidence.review' => ['POST', $reviewers],
            'evidence.destroy' => ['DELETE', $admin],
            'reports.summary' => ['GET', $everyone],
            'reports.csv' => ['GET', $reviewers],
        ];

        $cases = [];
        foreach ($routes as $route => [$method, $allowed]) {
            foreach ($everyone as $role) {
                $cases["$role $route"] = [$role, $route, $method, in_array($role, $allowed, true)];
            }
        }

        return $cases;
    }

    private function fixture(): array
    {
        Storage::fake('local');
        $uploader = User::factory()->create(['role' => 'assessor']);
        $institution = Institution::create(['name' => 'Demo Bank', 'institution_type' => 'Bank', 'status' => 'Active']);
        $uploader->institutions()->attach($institution->id);
        $assessment = Assessment::create([
            'institution_id' => $institution->id,
            'title' => 'Original assessment',
            'assessment_date' => '2026-01-15',
            'status' => 'Draft',
        ]);
        $control = PciControl::create([
            'requirement_number' => 1, 'control_code' => 'R01-D01',
            'title' => 'Demo control', 'description' => 'Synthetic', 'category' => 'Network',
        ]);
        $evidence = new Evidence([
            'assessment_id' => $assessment->id, 'pci_control_id' => $control->id,
            'title' => 'Proof', 'file_name' => 'proof.txt', 'file_path' => 'evidence/proof.enc',
            'evidence_type' => 'Document',
        ]);
        $evidence->uploaded_by = $uploader->id;
        $evidence->validated = false;
        $evidence->save();
        $this->sealEvidence($evidence, "Synthetic evidence");

        return [$uploader, $institution, $assessment, $control, $evidence];
    }

    private function member(Institution $institution, array $attributes): User
    {
        $user = User::factory()->create($attributes);
        $user->institutions()->attach($institution->id);

        return $user;
    }

    #[DataProvider('permissions')]
    public function test_http_permission_matrix(string $role, string $routeName, string $method, bool $allowed): void
    {
        [, $institution, $assessment, $control, $evidence] = $this->fixture();
        $actor = $this->member($institution, ['role' => $role]);
        $this->actingAsVerified($actor);

        if ($allowed && $routeName === 'institutions.destroy') {
            $institution = Institution::create(['name' => 'Empty bank', 'institution_type' => 'Bank', 'status' => 'Active']);
            $actor->institutions()->attach($institution->id);
        }
        if ($allowed && $routeName === 'assessments.destroy') {
            $assessment = Assessment::create(['institution_id' => $institution->id, 'title' => 'Empty assessment',
                'assessment_date' => '2026-01-15', 'status' => 'Draft']);
        }
        $parameters = match ($routeName) {
            'institutions.edit', 'institutions.update', 'institutions.destroy' => [$institution],
            'assessments.show', 'assessments.edit', 'assessments.update', 'assessments.results',
            'assessments.destroy', 'reports.summary', 'reports.csv' => [$assessment],
            'evidence.download', 'evidence.review', 'evidence.destroy' => [$evidence],
            default => [],
        };
        $data = match ($routeName) {
            'institutions.store', 'institutions.update' => [
                'name' => 'Changed Bank', 'institution_type' => 'Bank', 'status' => 'Active',
            ],
            'assessments.store', 'assessments.update' => [
                'institution_id' => $institution->id, 'title' => 'Changed assessment',
                'assessment_date' => '2026-01-15', 'status' => 'Draft',
            ],
            'assessments.results' => ['statuses' => [$control->id => 'Compliant']],
            'evidence.store' => [
                'assessment_id' => $assessment->id, 'title' => 'New proof',
                'evidence_type' => 'Document',
                'file' => UploadedFile::fake()->createWithContent('new.txt', 'Synthetic proof'),
            ],
            default => [],
        };
        $response = match ($method) {
            'GET' => $this->get(route($routeName, $parameters)),
            'POST' => $this->post(route($routeName, $parameters), $data),
            'PUT' => $this->put(route($routeName, $parameters), $data),
            'DELETE' => $this->delete(route($routeName, $parameters)),
        };

        if (! $allowed) {
            $response->assertForbidden();
            $this->assertDatabaseCount('institutions', 1);
            $this->assertDatabaseCount('assessments', 1);
            $this->assertDatabaseCount('evidence', 1);
            $this->assertDatabaseCount('assessment_results', 0);
            $this->assertDatabaseHas('institutions', ['id' => $institution->id, 'name' => 'Demo Bank']);
            $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'title' => 'Original assessment']);
            $this->assertDatabaseHas('evidence', ['id' => $evidence->id, 'validated' => false, 'reviewed_by' => null]);
            Storage::disk('local')->assertExists('evidence/proof.enc');
            $this->assertCount(1, Storage::disk('local')->allFiles());
            return;
        }

        if ($method === 'GET') {
            $response->assertOk();
            return;
        }

        $response->assertRedirect();
        match ($routeName) {
            'institutions.store' => $this->assertDatabaseCount('institutions', 2),
            'institutions.update' => $this->assertDatabaseHas('institutions', ['id' => $institution->id, 'name' => 'Changed Bank']),
            'institutions.destroy' => $this->assertDatabaseMissing('institutions', ['id' => $institution->id]),
            'assessments.store' => $this->assertDatabaseHas('assessments', ['title' => 'Changed assessment']),
            'assessments.update' => $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'title' => 'Changed assessment']),
            'assessments.results' => $this->assertDatabaseHas('assessment_results', ['assessment_id' => $assessment->id, 'status' => 'Compliant']),
            'assessments.destroy' => $this->assertDatabaseMissing('assessments', ['id' => $assessment->id]),
            'evidence.store' => $this->assertDatabaseHas('evidence', ['title' => 'New proof', 'uploaded_by' => $actor->id, 'validated' => false]),
            'evidence.review' => $this->assertDatabaseHas('evidence', ['id' => $evidence->id, 'reviewed_by' => $actor->id, 'validated' => true]),
            'evidence.destroy' => $this->assertDatabaseHas('evidence', ['id' => $evidence->id, 'retired_by' => $actor->id]),
            default => $this->fail('Missing mutation assertion for '.$routeName),
        };
        if ($routeName === 'evidence.destroy') {
            Storage::disk('local')->assertExists('evidence/proof.enc');
            $this->assertNotNull($evidence->fresh()->retired_at);
        }
        if ($routeName === 'evidence.review') {
            $this->assertNotNull($evidence->fresh()->reviewed_at);
        }
    }

    public function test_upload_cannot_forge_review_or_actor_fields(): void
    {
        [, $institution, $assessment, , $evidence] = $this->fixture();
        $actor = $this->member($institution, ['role' => 'assessor']);
        $this->actingAsVerified($actor)->post(route('evidence.store'), [
            'assessment_id' => $assessment->id, 'title' => 'Forged review',
            'evidence_type' => 'Document', 'file' => UploadedFile::fake()->createWithContent('new.txt', 'Synthetic'),
            'validated' => true, 'uploaded_by' => $evidence->uploaded_by,
            'reviewed_by' => $actor->id, 'reviewed_at' => now()->toDateTimeString(),
        ])->assertSessionHasErrors(['validated', 'uploaded_by', 'reviewed_by', 'reviewed_at']);
        $this->assertDatabaseCount('evidence', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_uploader_cannot_review_own_evidence_even_after_promotion(): void
    {
        [$uploader, , , , $evidence] = $this->fixture();
        foreach (['reviewer', 'administrator'] as $role) {
            $uploader->role = $role;
            $uploader->save();
            $this->actingAsVerified($uploader)->post(route('evidence.review', $evidence))->assertForbidden();
        }
        $this->assertFalse($evidence->fresh()->validated);
        $this->assertNull($evidence->fresh()->reviewed_by);
    }

    public function test_legacy_and_already_reviewed_evidence_cannot_be_reviewed(): void
    {
        [, $institution, , , $evidence] = $this->fixture();
        $reviewer = $this->member($institution, ['role' => 'reviewer']);
        $this->actingAsVerified($reviewer)->post(route('evidence.review', $evidence))->assertRedirect();
        $reviewedAt = $evidence->fresh()->reviewed_at;
        $this->actingAsVerified($this->member($institution, ['role' => 'administrator']))
            ->post(route('evidence.review', $evidence))->assertForbidden();
        $this->assertSame($reviewer->id, $evidence->fresh()->reviewed_by);
        $this->assertEquals($reviewedAt, $evidence->fresh()->reviewed_at);

        $evidence->forceFill(['uploaded_by' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save();
        $this->post(route('evidence.review', $evidence))->assertForbidden();
        $this->get(route('evidence.index'))->assertOk()->assertSee('Legacy');
    }

    public function test_missing_evidence_file_cannot_be_reviewed_or_downloaded(): void
    {
        [, $institution, , , $evidence] = $this->fixture();
        Storage::disk('local')->delete($evidence->file_path);
        $this->actingAsVerified($this->member($institution, ['role' => 'reviewer']))
            ->get(route('evidence.download', $evidence))->assertNotFound();
        $this->post(route('evidence.review', $evidence))->assertNotFound();
        $this->assertFalse($evidence->fresh()->validated);
    }

    public function test_roles_default_to_viewer_and_invalid_roles_fail_closed(): void
    {
        $user = User::factory()->create();
        $this->assertSame('viewer', $user->fresh()->role);
        $user->fill(['role' => 'administrator']);
        $this->assertSame('viewer', $user->role);
        $user->role = 'invalid-role';
        $user->save();
        $this->actingAsVerified($user)->get(route('dashboard'))->assertForbidden();
        $this->post(route('logout'))->assertRedirect(route('login'));
    }

    public function test_viewer_interface_hides_writes_but_preserves_read_only_results(): void
    {
        [, $institution, $assessment] = $this->fixture();
        $this->actingAsVerified($this->member($institution, ['role' => 'viewer']))
            ->get(route('dashboard'))->assertOk()->assertDontSee('New assessment');
        $this->get(route('assessments.show', $assessment))->assertOk()
            ->assertDontSee('Save results')->assertDontSee('Upload evidence')->assertSee('Not assessed');
        $this->get(route('reports.summary', $assessment))->assertOk()->assertDontSee('Export CSV');
    }

    public function test_trusted_operator_can_change_role_but_invalid_role_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'role@example.test']);
        $this->artisan('pci-lite:set-role', ['email' => $user->email, 'role' => 'superuser'])->assertExitCode(1);
        $this->assertSame('viewer', $user->fresh()->role);
        $this->artisan('pci-lite:set-role', ['email' => $user->email, 'role' => 'reviewer'])
            ->expectsConfirmation('Change role@example.test from viewer to reviewer?', 'yes')
            ->assertSuccessful();
        $this->assertSame('reviewer', $user->fresh()->role);
    }

    public function test_explicit_provisioning_role_and_invalid_value(): void
    {
        $this->artisan('pci-lite:create-user', [
            'email' => 'invalid@example.test', '--name' => 'Example User', '--role' => 'superuser',
        ])->assertExitCode(1);
        $this->assertDatabaseMissing('users', ['email' => 'invalid@example.test']);

        $password = 'Synthetic-Test-Password-2026';
        $this->artisan('pci-lite:create-user', [
            'email' => 'reviewer@example.test', '--name' => 'Example Reviewer', '--role' => 'reviewer',
        ])->expectsQuestion('Password (12+ characters, letters and numbers)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => 'reviewer@example.test', 'role' => 'reviewer']);
    }

    public function test_patch_is_protected_and_demotion_removes_write_permission(): void
    {
        [, $institution, $assessment] = $this->fixture();
        $actor = $this->member($institution, ['role' => 'assessor']);
        $data = [
            'institution_id' => $institution->id, 'title' => 'Allowed change',
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ];
        $this->actingAsVerified($actor)->patch(route('assessments.update', $assessment), $data)->assertRedirect();
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'title' => 'Allowed change']);
        $actor->role = 'viewer';
        $actor->save();
        $data['title'] = 'Denied change';
        $this->actingAsVerified($actor->fresh())->patch(route('assessments.update', $assessment), $data)->assertForbidden();
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'title' => 'Allowed change']);
    }

    public function test_guest_cannot_review_evidence(): void
    {
        [, , , , $evidence] = $this->fixture();
        $this->post(route('evidence.review', $evidence))->assertRedirect(route('login'));
        $this->assertFalse($evidence->fresh()->validated);
    }
}
