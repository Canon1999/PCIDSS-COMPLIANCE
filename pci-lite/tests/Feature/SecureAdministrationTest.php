<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecureAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $bank = Institution::create(['name' => 'Synthetic Bank A', 'institution_type' => 'Bank']);
        $foreign = Institution::create(['name' => 'Foreign Bank B', 'institution_type' => 'Bank']);
        $admin = User::factory()->create(['role' => 'administrator', 'name' => 'Local Admin']);
        $member = User::factory()->create(['role' => 'assessor', 'name' => 'Local Assessor']);
        $outsider = User::factory()->create(['role' => 'reviewer', 'name' => 'Foreign Reviewer']);
        $admin->institutions()->attach($bank->id);
        $member->institutions()->attach($bank->id);
        $outsider->institutions()->attach($foreign->id);
        return [$bank, $foreign, $admin->fresh(), $member->fresh(), $outsider->fresh()];
    }

    private function requestChange(Institution $bank, array $data)
    {
        return $this->postJson(route('admin.access.store', $bank), $data);
    }

    private function latestRequest()
    {
        return DB::table('access_change_requests')->orderByDesc('id')->first();
    }

    private function decide(int $id, string $decision, bool $success = true): void
    {
        $command = $this->artisan('pci-lite:access-request', ['id' => (string) $id, 'decision' => $decision])
            ->expectsConfirmation(ucfirst($decision)." access request #{$id}?", 'yes');
        $success ? $command->assertSuccessful() : $command->assertExitCode(1);
    }

    public function test_roster_is_scoped_searchable_and_never_displays_foreign_users_or_secret_fields(): void
    {
        [$bank, $foreign, $admin, $member, $outsider] = $this->fixture();
        $this->actingAsVerified($admin)->get(route('admin.access.index'))->assertOk()->assertSee('Synthetic Bank A')->assertDontSee('Foreign Bank B');
        $response = $this->get(route('admin.access.index', [$bank, 'q' => 'Local Assessor', 'role' => 'assessor']))
            ->assertOk()->assertSee('Local Assessor')->assertDontSee('Foreign Reviewer')->assertViewHas('members');
        $page = $response->viewData('members');
        $this->assertSame(1, $page->total(), 'Roster search and role filters must return exactly one scoped member.');
        $this->assertSame($member->id, (int) $page->items()[0]->id);
        // Assert keys only, never emit credential values in a failing test.
        $keys = array_keys((array) $page->items()[0]);
        sort($keys);
        $this->assertSame(['email', 'enrolled', 'id', 'name', 'role', 'suspended_at'], $keys,
            'Roster projection must contain only the explicitly permitted metadata.');
        $this->assertNotContains('mfa_secret', $keys);
        $this->assertNotContains('password', $keys);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get(route('admin.access.index', $foreign))->assertNotFound();
        $this->requestChange($foreign, ['action' => 'grant', 'email' => $member->email])->assertNotFound();
        $this->assertDatabaseCount('access_change_requests', 0);
    }

    public function test_nonadministrators_and_stale_mfa_cannot_request_access(): void
    {
        [$bank, , $admin, $member] = $this->fixture();
        $this->actingAsVerified($member)->get(route('admin.access.index', $bank))->assertForbidden();
        $this->requestChange($bank, ['action' => 'grant', 'email' => 'new@example.test'])->assertForbidden();
        $this->actingAsVerified($admin)->withSession(['recent_totp_at' => now()->subMinutes(6)->timestamp]);
        $this->get(route('admin.access.index', $bank))->assertOk();
        $this->requestChange($bank, ['action' => 'grant', 'email' => 'new@example.test'])->assertForbidden();
        $this->assertDatabaseCount('access_change_requests', 0);
    }

    public function test_grant_request_does_not_enumerate_accounts_or_change_membership_until_operator_approval(): void
    {
        [$bank, , $admin, , $outsider] = $this->fixture();
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'grant', 'email' => $outsider->email])->assertRedirect();
        $entry = $this->latestRequest();
        $this->assertSame('pending', $entry->status);
        $this->assertNull($entry->target_user_id);
        $this->assertFalse($outsider->institutions()->whereKey($bank->id)->exists());
        $this->requestChange($bank, ['action' => 'grant', 'email' => 'unprovisioned@example.test'])->assertRedirect();
        $this->assertNull($this->latestRequest()->target_user_id);
        $this->requestChange($bank, ['action' => 'grant', 'email' => strtoupper($outsider->email)])->assertStatus(409);
        $this->decide($entry->id, 'approve');
        $this->assertTrue($outsider->institutions()->whereKey($bank->id)->exists());
        $this->assertSame($outsider->auth_version + 1, $outsider->fresh()->auth_version);
        $this->assertDatabaseHas('access_change_requests', ['id' => $entry->id, 'status' => 'applied', 'pending_key' => null]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'access_request.applied', 'resource_id' => $entry->id,
            'institution_id' => $bank->id, 'subject_user_id' => $outsider->id]);
    }

    public function test_role_requests_cannot_target_admin_self_foreign_users_or_elevate_to_admin(): void
    {
        [$bank, , $admin, $member, $outsider] = $this->fixture();
        $otherAdmin = User::factory()->create(['role' => 'administrator']);
        $otherAdmin->institutions()->attach($bank->id);
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'role_change', 'target_user_id' => $admin->id, 'requested_role' => 'viewer'])->assertForbidden();
        $this->requestChange($bank, ['action' => 'revoke', 'target_user_id' => $otherAdmin->id])->assertForbidden();
        $this->requestChange($bank, ['action' => 'revoke', 'target_user_id' => $outsider->id])->assertNotFound();
        $this->requestChange($bank, ['action' => 'role_change', 'target_user_id' => $member->id, 'requested_role' => 'administrator'])->assertUnprocessable();
        $this->requestChange($bank, ['action' => 'role_change', 'target_user_id' => $member->id, 'requested_role' => 'reviewer', 'status' => 'applied'])->assertUnprocessable();
        $this->assertDatabaseCount('access_change_requests', 0);
        $this->assertSame('assessor', $member->fresh()->role);
    }

    public function test_operator_applies_role_change_for_single_institution_and_revokes_sessions(): void
    {
        [$bank, , $admin, $member] = $this->fixture();
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'role_change', 'target_user_id' => $member->id, 'requested_role' => 'reviewer'])->assertRedirect();
        $entry = $this->latestRequest();
        $this->assertSame('assessor', $member->fresh()->role);
        $this->decide($entry->id, 'approve');
        $this->assertSame('reviewer', $member->fresh()->role);
        $this->assertSame($member->auth_version + 1, $member->fresh()->auth_version);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'access_request.applied', 'resource_id' => $entry->id,
            'previous_role' => 'assessor', 'new_role' => 'reviewer']);
    }

    public function test_multi_institution_role_change_and_revoked_requester_are_blocked_at_approval(): void
    {
        [$bank, $foreign, $admin, $member] = $this->fixture();
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'role_change', 'target_user_id' => $member->id, 'requested_role' => 'reviewer'])->assertRedirect();
        $roleRequest = $this->latestRequest();
        $member->institutions()->attach($foreign->id);
        $this->decide($roleRequest->id, 'approve', false);
        $this->assertSame('assessor', $member->fresh()->role);
        $this->assertDatabaseHas('access_change_requests', ['id' => $roleRequest->id, 'status' => 'pending']);
        $this->requestChange($bank, ['action' => 'revoke', 'target_user_id' => $member->id])->assertRedirect();
        $request = $this->latestRequest();
        $admin->institutions()->detach($bank->id);
        $this->decide($request->id, 'approve', false);
        $this->assertTrue($member->institutions()->whereKey($bank->id)->exists());
        $this->decide($request->id, 'reject');
        $this->assertDatabaseHas('access_change_requests', ['id' => $request->id, 'status' => 'rejected', 'pending_key' => null]);
    }

    public function test_revocation_only_removes_requested_membership_and_audit_outage_rolls_back(): void
    {
        [$bank, $foreign, $admin, $member] = $this->fixture();
        $member->institutions()->attach($foreign->id);
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'revoke', 'target_user_id' => $member->id])->assertRedirect();
        $entry = $this->latestRequest();
        DB::unprepared("CREATE TRIGGER phase11_test_outage BEFORE INSERT ON security_audit_logs WHEN NEW.event = 'access_request.applied' BEGIN SELECT RAISE(ABORT, 'Synthetic outage'); END");
        // Exercise the operator service directly to assert transaction rollback.
        try {
            app(\App\Services\AccessAdministration::class)->decide($entry->id, 'approve', $member->id, $member->role);
            $this->fail('Audit outage must reject the change.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        $this->assertTrue($member->institutions()->whereKey($bank->id)->exists());
        $this->assertSame($member->auth_version, $member->fresh()->auth_version);
        $this->assertDatabaseHas('access_change_requests', ['id' => $entry->id, 'status' => 'pending']);
        DB::unprepared('DROP TRIGGER phase11_test_outage');
        $this->decide($entry->id, 'approve');
        $this->assertFalse($member->institutions()->whereKey($bank->id)->exists());
        $this->assertTrue($member->institutions()->whereKey($foreign->id)->exists());
    }

    public function test_requester_session_revocation_invalidates_pending_approval_and_rejection_clears_key(): void
    {
        [$bank, , $admin, , $outsider] = $this->fixture();
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'grant', 'email' => $outsider->email])->assertRedirect();
        $entry = $this->latestRequest();
        $admin->refresh();
        $admin->auth_version++;
        $admin->save();
        $this->decide($entry->id, 'approve', false);
        $this->assertFalse($outsider->institutions()->whereKey($bank->id)->exists());
        $this->decide($entry->id, 'reject');
        $this->actingAsVerified($admin);
        $this->requestChange($bank, ['action' => 'grant', 'email' => $outsider->email])->assertRedirect();
        $this->assertDatabaseCount('access_change_requests', 2);
    }

    public function test_password_change_attempts_are_rate_limited(): void
    {
        [, , , $member] = $this->fixture();
        $this->actingAsVerified($member);
        $payload = ['current_password' => 'Incorrect-synthetic-password', 'password' => 'Valid-Synthetic-123', 'password_confirmation' => 'Valid-Synthetic-123'];
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('account.password'), $payload)->assertUnprocessable();
        }
        $this->postJson(route('account.password'), $payload)->assertStatus(429);
        $this->assertSame($member->auth_version, $member->fresh()->auth_version);
    }

    public function test_own_profile_changes_only_name_and_never_role_or_email(): void
    {
        [$bank, , , $member] = $this->fixture();
        $this->actingAsVerified($member)->get(route('account.show'))->assertOk()->assertSee('Synthetic Bank A')->assertDontSee('Foreign Bank B');
        $this->postJson(route('account.update'), ['name' => 'Renamed', 'role' => 'administrator'])->assertUnprocessable();
        $this->postJson(route('account.update'), ['name' => 'Renamed', 'email' => 'changed@example.test'])->assertUnprocessable();
        $this->postJson(route('account.update'), ['name' => 'Renamed'])->assertRedirect(route('account.show'));
        $this->assertSame('Renamed', $member->fresh()->name);
        $this->assertSame('assessor', $member->fresh()->role);
        $this->assertSame($member->email, $member->fresh()->email);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'account.profile_updated', 'resource_id' => $member->id]);
    }

    public function test_password_change_requires_recent_mfa_current_password_and_revokes_sessions(): void
    {
        [, , , $member] = $this->fixture();
        $old = 'Synthetic-Old-Pass-123';
        $new = 'Synthetic-New-Pass-456';
        $member->password = $old;
        $member->save();
        $this->actingAsVerified($member)->withSession(['recent_totp_at' => now()->subMinutes(6)->timestamp]);
        $payload = ['current_password' => $old, 'password' => $new, 'password_confirmation' => $new];
        $this->postJson(route('account.password'), $payload)->assertForbidden();
        $this->actingAsVerified($member);
        $this->from(route('account.show'))->post(route('account.password'), array_replace($payload, ['current_password' => 'Wrong-synthetic-password']))
            ->assertRedirect(route('account.show'))->assertSessionHasErrors('current_password')
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.current_password')->assertSessionMissing('_old_input.password_confirmation');
        $this->postJson(route('account.password'), $payload)->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertTrue(Hash::check($new, $member->fresh()->password));
        $this->assertFalse(Hash::check($old, $member->fresh()->password));
        $this->assertSame($member->auth_version + 1, $member->fresh()->auth_version);
        $logs = DB::table('security_audit_logs')->get()->toJson();
        $this->assertStringNotContainsString($old, $logs);
        $this->assertStringNotContainsString($new, $logs);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'account.password_changed', 'resource_id' => $member->id]);
        $this->actingAs($member->fresh())->withSession(['verified_user_id' => $member->id, 'verified_auth_version' => $member->auth_version]);
        $this->getJson(route('account.show'))->assertUnauthorized();
    }
}
