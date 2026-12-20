<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Institution;
use App\Models\User;
use App\Services\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Synthetic-Phase5-Test-Pass-2026';

    private function user(bool $enrolled = true, string $role = 'administrator'): User
    {
        $user = User::factory()->create(['password' => self::PASSWORD, 'role' => $role]);
        return $enrolled ? $this->enrolled($user) : $user->fresh();
    }

    private function passwordStep(User $user, string $route = 'mfa.challenge'): void
    {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertRedirect(route($route));
        $this->assertGuest();
    }

    private function operation(User $user, string $action): void
    {
        $this->artisan('pci-lite:account', ['email' => $user->email, 'action' => $action])
            ->expectsConfirmation("Confirm {$action} for {$user->email} after verifying authorization?", 'yes')->assertSuccessful();
    }

    private function assessment(User $user): Assessment
    {
        $bank = Institution::create(['name' => 'Synthetic institution', 'institution_type' => 'Bank', 'status' => 'Active']);
        $user->institutions()->attach($bank->id);
        return Assessment::create(['institution_id' => $bank->id, 'title' => 'Synthetic assessment', 'assessment_date' => '2026-01-01', 'status' => 'Draft']);
    }

    public function test_password_only_cannot_access_workspace_or_mutate_records(): void
    {
        $user = $this->user();
        $this->passwordStep($user);
        $this->getJson('/dashboard')->assertUnauthorized();
        $this->postJson(route('institutions.store'), ['name' => 'Unauthorized', 'institution_type' => 'Bank', 'status' => 'Active'])->assertUnauthorized();
        $this->assertDatabaseCount('institutions', 0);
        $this->get(route('mfa.challenge'))->assertOk();
    }

    public function test_raw_guard_without_mfa_state_is_denied(): void
    {
        $user = $this->user();
        $this->actingAs($user)->getJson('/dashboard')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_valid_factor_regenerates_session_and_does_not_log_code(): void
    {
        $user = $this->user();
        $this->passwordStep($user);
        $old = session()->getId();
        $code = $this->currentCode($user);
        $this->post(route('mfa.verify'), ['code' => $code, 'method' => 'totp'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($old, session()->getId());
        $this->assertNull(session('pending_mfa'));
        $this->get('/dashboard')->assertOk();
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'auth.login', 'actor_id' => $user->id, 'reason' => 'totp_verified']);
        $this->assertStringNotContainsString($user->mfa_secret, DB::table('security_audit_logs')->get()->toJson());
        $this->assertNotSame($user->mfa_secret, $user->getRawOriginal('mfa_secret'));
    }

    public function test_factor_is_not_reusable_after_logout(): void
    {
        $user = $this->user();
        $this->passwordStep($user);
        $code = $this->currentCode($user);
        $this->post(route('mfa.verify'), ['code' => $code])->assertRedirect(route('dashboard'));
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->passwordStep($user);
        $this->postJson(route('mfa.verify'), ['code' => $code])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_pending_login_expires_and_cannot_be_skipped(): void
    {
        $user = $this->user();
        $this->postJson(route('mfa.verify'), ['code' => $this->currentCode($user)])->assertUnauthorized();
        $this->passwordStep($user);
        $this->travel(6)->minutes();
        $this->postJson(route('mfa.verify'), ['code' => $this->currentCode($user)])->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_wrong_codes_are_limited_across_source_addresses(): void
    {
        $user = $this->user();
        $this->passwordStep($user);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson(route('mfa.verify'), ['code' => 'invalid'])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.31'])->postJson(route('mfa.verify'), ['code' => $this->currentCode($user)])->assertUnprocessable();
        $this->assertGuest();
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'auth.mfa_rejected', 'reason' => 'rate_limited', 'actor_id' => $user->id]);
    }

    public function test_initial_enrollment_requires_operator_activation_then_valid_totp(): void
    {
        $user = $this->user(false);
        $token = bin2hex(random_bytes(32));
        $user->mfa_activation_hash = hash('sha256', $token);
        $user->mfa_activation_expires_at = now()->addMinutes(15);
        $user->save();
        $this->passwordStep($user, 'mfa.enroll');
        $this->postJson(route('mfa.confirm'), ['code' => '123456'])->assertForbidden();
        $this->postJson(route('mfa.activate'), ['activation_token' => str_repeat('0', 64)])->assertUnprocessable();
        $this->post(route('mfa.activate'), ['activation_token' => $token])->assertRedirect(route('mfa.enroll'));
        $this->assertNull($user->fresh()->mfa_activation_hash);
        $secret = Crypt::decryptString(session('pending_mfa.seed'));
        $page = $this->get(route('mfa.enroll'))->assertOk()->assertSee($secret);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $code = app(Totp::class)->code($secret, intdiv(now()->timestamp, 30));
        $response = $this->post(route('mfa.confirm'), ['code' => $code])->assertOk()->assertSee('Save your recovery codes');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame($secret, $user->fresh()->mfa_secret);
        $this->assertDatabaseCount('mfa_recovery_codes', 8);
        $codes = $response->viewData('codes');
        $this->assertDatabaseHas('mfa_recovery_codes', ['code_hash' => hash('sha256', $codes[0]), 'user_id' => $user->id]);
        $logs = DB::table('security_audit_logs')->get()->toJson();
        foreach ([$secret, $token, $codes[0]] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $logs);
        }
        $this->assertNull(session('pending_mfa'));
    }

    public function test_operator_can_issue_activation_but_cannot_reenroll_an_enrolled_account(): void
    {
        $user = $this->user(false);
        $this->operation($user, 'enroll-mfa');
        $fresh = $user->fresh();
        $this->assertSame(64, strlen($fresh->mfa_activation_hash));
        $this->assertTrue($fresh->mfa_activation_expires_at->isFuture());
        $this->assertNull($fresh->mfa_secret);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'account.enroll-mfa', 'subject_user_id' => $user->id]);
        $enrolled = $this->user();
        $this->artisan('pci-lite:account', ['email' => $enrolled->email, 'action' => 'enroll-mfa'])
            ->expectsConfirmation("Confirm enroll-mfa for {$enrolled->email} after verifying authorization?", 'yes')->assertExitCode(1);
        $this->assertNotNull($enrolled->fresh()->mfa_secret);
    }

    public function test_client_cannot_switch_pending_account_using_submitted_user_id(): void
    {
        $user = $this->user();
        $other = $this->user();
        $this->passwordStep($user);
        $this->post(route('mfa.verify'), ['code' => $this->currentCode($user), 'user_id' => $other->id])
            ->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_expired_activation_token_is_rejected(): void
    {
        $user = $this->user(false);
        $token = bin2hex(random_bytes(32));
        $user->mfa_activation_hash = hash('sha256', $token);
        $user->mfa_activation_expires_at = now()->subSecond();
        $user->save();
        $this->passwordStep($user, 'mfa.enroll');
        $this->postJson(route('mfa.activate'), ['activation_token' => $token])->assertUnprocessable();
        $this->assertNull(session('pending_mfa.seed'));
        $this->assertGuest();
    }

    public function test_recovery_code_is_single_use_and_cannot_authorize_sensitive_actions(): void
    {
        $user = $this->user();
        $assessment = $this->assessment($user);
        $code = bin2hex(random_bytes(16));
        DB::table('mfa_recovery_codes')->insert(['user_id' => $user->id, 'code_hash' => hash('sha256', $code)]);
        $this->passwordStep($user);
        $this->post(route('mfa.verify'), ['method' => 'recovery', 'code' => $code])->assertRedirect(route('dashboard'));
        $this->assertDatabaseCount('mfa_recovery_codes', 0);
        $this->get(route('assessments.show', $assessment))->assertOk();
        $this->get(route('reports.csv', $assessment))->assertForbidden();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->passwordStep($user);
        $this->postJson(route('mfa.verify'), ['method' => 'recovery', 'code' => $code])->assertUnprocessable();
        $this->assertGuest();
    }

    public function test_suspension_rejects_active_session_and_login_and_reactivation_does_not_restore_old_session(): void
    {
        $user = $this->user();
        $this->actingAsVerified($user);
        $oldVersion = $user->auth_version;
        $this->operation($user, 'suspend');
        $this->getJson('/dashboard')->assertUnauthorized();
        $this->postJson(route('login.store'), ['email' => $user->email, 'password' => self::PASSWORD])->assertUnprocessable();
        $this->operation($user, 'reactivate');
        $this->actingAs($user->fresh())->withSession(['verified_user_id' => $user->id, 'verified_auth_version' => $oldVersion])
            ->getJson('/dashboard')->assertUnauthorized();
        $this->passwordStep($user);
    }

    public function test_revoke_sessions_invalidates_pending_login_and_verified_sessions(): void
    {
        $user = $this->user();
        $this->passwordStep($user);
        $this->operation($user, 'revoke-sessions');
        $this->postJson(route('mfa.verify'), ['code' => $this->currentCode($user)])->assertUnauthorized();
        $this->actingAsVerified($user->fresh());
        $this->operation($user, 'revoke-sessions');
        $this->getJson('/dashboard')->assertUnauthorized();
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'account.revoke-sessions', 'subject_user_id' => $user->id]);
    }

    public function test_reset_clears_factors_and_old_recovery_codes_and_revokes_session(): void
    {
        $user = $this->user();
        DB::table('mfa_recovery_codes')->insert(['user_id' => $user->id, 'code_hash' => hash('sha256', random_bytes(16))]);
        $this->actingAsVerified($user);
        $this->operation($user, 'reset-mfa');
        $fresh = $user->fresh();
        $this->assertNull($fresh->mfa_secret);
        $this->assertNotNull($fresh->mfa_activation_hash);
        $this->assertDatabaseCount('mfa_recovery_codes', 0);
        $this->getJson('/dashboard')->assertUnauthorized();
        $this->passwordStep($fresh, 'mfa.enroll');
    }

    public function test_sensitive_actions_require_fresh_password_and_totp(): void
    {
        $user = $this->user();
        $assessment = $this->assessment($user);
        $this->actingAsVerified($user)->withSession(['recent_totp_at' => now()->timestamp - 301]);
        $this->get(route('reports.csv', $assessment))->assertForbidden();
        $this->postJson(route('mfa.reverify'), ['password' => 'wrong', 'code' => $this->currentCode($user)])->assertUnprocessable();
        $this->post(route('mfa.reverify'), ['password' => self::PASSWORD, 'code' => $this->currentCode($user)])->assertRedirect(route('dashboard'));
        $this->get(route('reports.csv', $assessment))->assertOk();
    }

    public function test_audit_outage_does_not_consume_totp_or_establish_authentication(): void
    {
        $user = $this->user();
        $this->passwordStep($user);
        DB::unprepared("CREATE TRIGGER test_audit_outage BEFORE INSERT ON security_audit_logs BEGIN SELECT RAISE(ABORT, 'Synthetic outage'); END");
        $this->postJson(route('mfa.verify'), ['code' => $this->currentCode($user)])->assertStatus(503);
        $this->assertGuest();
        $this->assertNull($user->fresh()->mfa_last_step);
    }

    public function test_factor_and_activation_values_are_not_flashed_to_session(): void
    {
        $user = $this->user(false);
        $this->passwordStep($user, 'mfa.enroll');
        $this->from(route('mfa.enroll'))->post(route('mfa.activate'), ['activation_token' => 'invalid'])->assertSessionHasErrors('code');
        $this->assertNull(session('_old_input.activation_token'));
        $user = $this->user();
        $this->passwordStep($user);
        $this->from(route('mfa.challenge'))->post(route('mfa.verify'), ['code' => 'invalid'])->assertSessionHasErrors('code');
        $this->assertNull(session('_old_input.code'));
    }
}
