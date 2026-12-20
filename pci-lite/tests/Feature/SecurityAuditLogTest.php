<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\PciControl;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecurityAuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $role = 'administrator'): array
    {
        Storage::fake('local');
        $bank = Institution::create(['name' => 'Synthetic Bank A', 'institution_type' => 'Bank', 'status' => 'Active']);
        $other = Institution::create(['name' => 'Synthetic Bank B', 'institution_type' => 'Bank', 'status' => 'Active']);
        $assessment = Assessment::create([
            'institution_id' => $bank->id, 'title' => 'Synthetic assessment',
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ]);
        $foreign = Assessment::create([
            'institution_id' => $other->id, 'title' => 'Foreign assessment',
            'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ]);
        $control = PciControl::create([
            'requirement_number' => 1, 'control_code' => 'R1.1',
            'title' => 'Test control', 'description' => 'Test', 'category' => 'Network',
        ]);
        $uploader = User::factory()->create(['role' => 'assessor']);
        $uploader->institutions()->attach($bank->id);
        $evidence = new Evidence([
            'assessment_id' => $assessment->id, 'pci_control_id' => $control->id,
            'title' => 'Synthetic evidence', 'file_name' => 'private-name.txt',
            'file_path' => 'evidence/sample.enc', 'evidence_type' => 'Document',
        ]);
        $evidence->uploaded_by = $uploader->id;
        $evidence->validated = false;
        $evidence->save();
        $this->sealEvidence($evidence, "private-file-content");
        $actor = User::factory()->create(['role' => $role]);
        $actor->institutions()->attach($bank->id);

        return [$actor, $bank, $assessment, $evidence, $control, $foreign];
    }

    private function logs()
    {
        return DB::table('security_audit_logs');
    }

    public function test_login_success_failure_and_logout_are_attributed_without_secrets(): void
    {
        $password = 'Synthetic-Password-2026';
        $user = $this->enrolled(User::factory()->create(['email' => 'audit@example.test', 'password' => $password]));
        $this->postJson(route('login.store'), ['email' => $user->email, 'password' => 'Wrong-Synthetic-Secret'])->assertUnprocessable();
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'auth.login', 'outcome' => 'denied', 'actor_id' => null, 'reason' => 'login_rejected',
        ]);
        $failed = $this->logs()->where('event', 'auth.login')->first();
        $this->assertSame(64, strlen($failed->account_fingerprint));
        $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])->assertRedirect(route('mfa.challenge'));
        $this->post(route('mfa.verify'), ['method' => 'totp', 'code' => $this->currentCode($user)])->assertRedirect(route('dashboard'));
        $this->post(route('logout'))->assertRedirect(route('login'));
        foreach (['auth.login', 'auth.logout'] as $event) {
            $this->assertDatabaseHas('security_audit_logs', [
                'event' => $event, 'outcome' => 'success', 'actor_id' => $user->id, 'origin' => 'web',
            ]);
        }
        $this->assertSame(4, $this->logs()->count());
        $this->assertSame(4, $this->logs()->distinct()->count('request_id'));
        $json = $this->logs()->get()->toJson();
        foreach ([$password, 'Wrong-Synthetic-Secret', $user->email, $user->getRawOriginal('password')] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
    }

    public function test_account_throttle_records_a_distinct_reason(): void
    {
        $email = 'locked-audit@example.test';
        User::factory()->create(['email' => $email]);
        for ($i = 0; $i < 11; $i++) {
            $this->postJson(route('login.store'), ['email' => $email, 'password' => 'Wrong-Synthetic-Secret'])->assertUnprocessable();
        }
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'auth.login', 'outcome' => 'denied', 'reason' => 'rate_limited', 'http_status' => 422,
        ]);
        $this->assertSame(11, $this->logs()->count());
        $this->assertSame(1, $this->logs()->distinct()->count('account_fingerprint'));
        $this->assertStringNotContainsString($email, $this->logs()->get()->toJson());
    }

    public function test_guest_role_and_cross_tenant_denials_do_not_leak_foreign_metadata(): void
    {
        [$actor, $bank, $assessment, $evidence, , $foreign] = $this->fixture('viewer');
        $this->get(route('assessments.show', $assessment))->assertRedirect(route('login'));
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'assessments.show', 'outcome' => 'denied', 'actor_id' => null,
            'reason' => 'authentication_required', 'institution_id' => null,
        ]);
        $this->actingAsVerified($actor)->get(route('evidence.download', $evidence))->assertForbidden();
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'evidence.download', 'outcome' => 'denied', 'actor_id' => $actor->id,
            'reason' => 'permission_denied', 'resource_id' => $evidence->id, 'http_status' => 403,
            'institution_id' => null,
        ]);
        $this->get(route('assessments.show', $foreign))->assertNotFound();
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'assessments.show', 'outcome' => 'denied', 'actor_id' => $actor->id,
            'reason' => 'missing_or_hidden', 'resource_id' => $foreign->id, 'institution_id' => null, 'http_status' => 404,
        ]);
        $this->assertStringNotContainsString('Foreign assessment', $this->logs()->get()->toJson());
    }

    public static function readRoutes(): array
    {
        return [
            ['dashboard', null], ['institutions.index', null], ['institutions.create', null],
            ['institutions.edit', 'institution'], ['assessments.index', null], ['assessments.create', null],
            ['assessments.show', 'assessment'], ['assessments.edit', 'assessment'],
            ['evidence.index', null], ['evidence.create', null], ['evidence.download', 'evidence'],
            ['reports.summary', 'assessment'], ['reports.csv', 'assessment'],
        ];
    }

    #[DataProvider('readRoutes')]
    public function test_successful_reads_record_actor_and_authorized_resource(string $route, ?string $type): void
    {
        [$actor, $bank, $assessment, $evidence] = $this->fixture();
        $record = match ($type) {
            'institution' => $bank, 'assessment' => $assessment, 'evidence' => $evidence, default => null,
        };
        $this->actingAsVerified($actor)->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->get(route($route, $record ? [$record] : []), ['X-Request-ID' => 'forged-client-id'])->assertOk();
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => $route, 'outcome' => 'success', 'actor_id' => $actor->id,
            'actor_role' => 'administrator', 'source_ip' => '192.0.2.10',
            'institution_id' => $record ? $bank->id : null, 'resource_type' => $type,
            'resource_id' => $record?->id, 'http_status' => 200,
        ]);
        $this->assertNotSame('forged-client-id', $this->logs()->value('request_id'));
        $this->assertStringNotContainsString('private-file-content', $this->logs()->get()->toJson());
    }

    public static function mutations(): array
    {
        return [
            ['institutions.store', 'POST'], ['institutions.update', 'PATCH'], ['institutions.destroy', 'DELETE'],
            ['assessments.store', 'POST'], ['assessments.update', 'PUT'], ['assessments.results', 'POST'],
            ['assessments.destroy', 'DELETE'], ['evidence.store', 'POST'], ['evidence.review', 'POST'],
            ['evidence.destroy', 'DELETE'],
        ];
    }

    #[DataProvider('mutations')]
    public function test_successful_mutations_log_exactly_one_event_and_preserve_audit_history(string $route, string $method): void
    {
        [$actor, $bank, $assessment, $evidence, $control] = $this->fixture();
        if ($route === 'institutions.destroy') {
            $bank = Institution::create(['name' => 'Empty bank', 'institution_type' => 'Bank', 'status' => 'Active']);
            $actor->institutions()->attach($bank->id);
        }
        if ($route === 'assessments.destroy') {
            $assessment = Assessment::create(['institution_id' => $bank->id, 'title' => 'Empty assessment',
                'assessment_date' => '2026-01-15', 'status' => 'Draft']);
        }
        $type = match (strtok($route, '.')) {
            'institutions' => 'institution', 'assessments' => 'assessment', 'evidence' => 'evidence',
        };
        $record = match ($type) {
            'institution' => $bank, 'assessment' => $assessment, 'evidence' => $evidence,
        };
        $isCreate = str_ends_with($route, '.store');
        $payload = match ($route) {
            'institutions.store', 'institutions.update' => ['name' => 'New synthetic bank', 'institution_type' => 'Bank', 'status' => 'Active', 'notes' => 'private-note-marker'],
            'assessments.store', 'assessments.update' => ['institution_id' => $bank->id, 'title' => 'Updated synthetic assessment', 'assessment_date' => '2026-01-15', 'status' => 'Draft', 'summary' => 'private-note-marker'],
            'assessments.results' => ['statuses' => [$control->id => 'Compliant'], 'notes' => [$control->id => 'private-note-marker']],
            'evidence.store' => ['assessment_id' => $assessment->id, 'title' => 'New evidence', 'evidence_type' => 'Document', 'file' => UploadedFile::fake()->createWithContent('private-note-marker.txt', 'private-file-content')],
            default => [],
        };
        $this->actingAsVerified($actor);
        $url = route($route, $isCreate ? [] : [$record]);
        (match ($method) {
            'POST' => $this->post($url, $payload),
            'PUT' => $this->put($url, $payload),
            'PATCH' => $this->patch($url, $payload),
            'DELETE' => $this->delete($url, $payload),
        })->assertRedirect();
        $this->assertSame(1, $this->logs()->count());
        $log = $this->logs()->first();
        $expectedId = $isCreate ? match ($type) {
            'institution' => Institution::where('name', 'New synthetic bank')->firstOrFail()->id,
            'assessment' => Assessment::where('title', 'Updated synthetic assessment')->firstOrFail()->id,
            'evidence' => Evidence::where('title', 'New evidence')->firstOrFail()->id,
        } : $record->id;
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => $route, 'outcome' => 'success', 'actor_id' => $actor->id,
            'resource_type' => $type, 'resource_id' => $expectedId,
            'institution_id' => $type === 'institution' ? $expectedId : $bank->id,
        ]);
        $this->assertStringNotContainsString('private-note-marker', json_encode($log));
        $this->assertStringNotContainsString('private-file-content', json_encode($log));
    }

    public function test_operator_changes_and_log_reads_are_logged_and_no_web_log_route_exists(): void
    {
        [$actor, $bank] = $this->fixture('viewer');
        $this->artisan('pci-lite:set-role', ['email' => $actor->email, 'role' => 'reviewer'])
            ->expectsConfirmation("Change {$actor->email} from viewer to reviewer?", 'yes')->assertSuccessful();
        $prompt = " to institution #{$bank->id} ({$bank->name})?";
        $args = ['email' => $actor->email, 'institution' => (string) $bank->id, 'action' => 'revoke'];
        $this->artisan('pci-lite:membership', $args)->expectsConfirmation("Revoke {$actor->email} access".$prompt, 'yes')->assertSuccessful();
        $args['action'] = 'grant';
        $this->artisan('pci-lite:membership', $args)->expectsConfirmation("Grant {$actor->email} access".$prompt, 'yes')->assertSuccessful();
        $this->artisan('pci-lite:audit', ['--limit' => 2])->assertSuccessful();
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'users.role_changed', 'origin' => 'cli', 'subject_user_id' => $actor->id, 'previous_role' => 'viewer', 'new_role' => 'reviewer',
        ]);
        foreach (['memberships.grant', 'memberships.revoke'] as $event) {
            $this->assertDatabaseHas('security_audit_logs', ['event' => $event, 'subject_user_id' => $actor->id, 'institution_id' => $bank->id]);
        }
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'audit.read', 'origin' => 'cli']);
        $this->actingAsVerified($actor->fresh())->get('/audit')->assertNotFound();
        $this->post('/audit')->assertNotFound();
        $admin = User::factory()->create(['role' => 'administrator']);
        $admin->institutions()->attach($bank->id);
        $this->actingAsVerified($admin)->get('/audit')->assertNotFound();
    }

    public function test_operator_provisioning_records_subject_but_not_password_and_rejection_is_logged(): void
    {
        $password = 'Synthetic-Provision-Audit-2026';
        $this->artisan('pci-lite:create-user', ['email' => 'new-audit@example.test', '--name' => 'Test member', '--role' => 'assessor'])
            ->expectsQuestion('Password (12+ characters, letters and numbers)', $password)
            ->expectsQuestion('Confirm password', $password)->assertSuccessful();
        $user = User::where('email', 'new-audit@example.test')->firstOrFail();
        $this->assertDatabaseHas('security_audit_logs', [
            'event' => 'users.created', 'origin' => 'cli', 'subject_user_id' => $user->id, 'new_role' => 'assessor',
        ]);
        $this->artisan('pci-lite:set-role', ['email' => $user->email, 'role' => 'invalid'])->assertExitCode(1);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'users.role_rejected', 'outcome' => 'denied']);
        $json = $this->logs()->get()->toJson();
        $this->assertStringNotContainsString($password, $json);
        $this->assertStringNotContainsString($user->getRawOriginal('password'), $json);
        $this->assertStringNotContainsString($user->email, $json);
    }

    public function test_audit_rows_reject_update_and_delete_even_through_query_builder(): void
    {
        [$actor] = $this->fixture();
        $this->actingAsVerified($actor)->get(route('dashboard'))->assertOk();
        foreach (['update', 'delete'] as $operation) {
            try {
                $query = $this->logs()->where('event', 'dashboard');
                $operation === 'update' ? $query->update(['event' => 'forged']) : $query->delete();
                $this->fail('Audit mutation unexpectedly succeeded');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
        try {
            DB::statement('INSERT OR REPLACE INTO security_audit_logs SELECT * FROM security_audit_logs WHERE event = ?', ['dashboard']);
            $this->fail('Audit replacement unexpectedly succeeded');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('append-only', $exception->getMessage());
        }
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'dashboard', 'actor_id' => $actor->id]);
    }

    public function test_login_does_not_establish_session_when_audit_storage_fails(): void
    {
        $password = 'Synthetic-Password-2026';
        $user = User::factory()->create(['email' => 'unavailable@example.test', 'password' => $password]);
        DB::unprepared("CREATE TRIGGER test_audit_outage BEFORE INSERT ON security_audit_logs BEGIN SELECT RAISE(ABORT, 'Synthetic audit outage'); END");
        $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])->assertStatus(503);
        $this->assertGuest();
    }

    public function test_audit_outage_rolls_back_changes_and_blocks_read_delivery(): void
    {
        [$actor, $bank, $assessment, $evidence] = $this->fixture();
        // Synthetic SQLite outage, no real audit data is destroyed.
        DB::unprepared("CREATE TRIGGER test_audit_outage BEFORE INSERT ON security_audit_logs BEGIN SELECT RAISE(ABORT, 'Synthetic audit outage'); END");
        $this->actingAsVerified($actor)->patchJson(route('assessments.update', $assessment), [
            'title' => 'Unlogged update', 'assessment_date' => '2026-01-15', 'status' => 'Draft',
        ])->assertStatus(503);
        $this->assertDatabaseHas('assessments', ['id' => $assessment->id, 'title' => 'Synthetic assessment']);
        $this->post(route('evidence.store'), [
            'assessment_id' => $assessment->id, 'title' => 'Unlogged upload', 'evidence_type' => 'Document',
            'file' => UploadedFile::fake()->createWithContent('test.txt', 'synthetic proof'),
        ])->assertStatus(503);
        $this->assertDatabaseCount('evidence', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->deleteJson(route('evidence.destroy', $evidence))->assertStatus(503);
        Storage::disk('local')->assertExists('evidence/sample.enc');
        $this->assertDatabaseHas('evidence', ['id' => $evidence->id]);
        $this->get(route('evidence.download', $evidence))->assertStatus(503);
        $this->assertDatabaseCount('security_audit_logs', 0);
    }
}
