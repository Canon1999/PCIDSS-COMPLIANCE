<?php

namespace Tests\Feature;

use App\Models\Institution;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_is_public_but_registration_is_not_available(): void
    {
        $this->get(route('login'))->assertOk()->assertSee('Sign in');
        $this->get('/register')->assertNotFound();
        $this->post('/register')->assertNotFound();
        $this->get('/up')->assertOk();
    }

    public function test_all_business_routes_are_protected_by_auth_middleware(): void
    {
        $businessRoutes = array_filter(Route::getRoutes()->getRoutes(), function ($route) {
            return preg_match('/^(dashboard$|institutions\.|assessments\.|evidence\.|remediation\.|reports\.|admin\.|account\.)/', $route->getName() ?? '');
        });

        $this->assertCount(39, $businessRoutes);

        foreach ($businessRoutes as $route) {
            $this->assertContains('auth', $route->gatherMiddleware(), $route->getName());
            $this->assertContains('can:workspace.view', $route->gatherMiddleware(), $route->getName());
            $this->assertContains(\App\Http\Middleware\EnsureVerifiedSession::class, $route->gatherMiddleware(), $route->getName());
        }
    }

    #[DataProvider('guestReadRoutes')]
    public function test_guests_are_redirected_to_login(string $uri): void
    {
        $this->get($uri)->assertRedirect(route('login'));
    }

    public static function guestReadRoutes(): array
    {
        return [
            ['/dashboard'], ['/institutions'], ['/institutions/create'],
            ['/institutions/1/edit'], ['/assessments'], ['/assessments/create'],
            ['/assessments/1'], ['/assessments/1/edit'], ['/evidence'],
            ['/remediation'], ['/remediation/1'], ['/evidence/create'], ['/evidence/1/download'], ['/reports/1'], ['/reports/1/csv'], ['/reports/analytics'], ['/reports/analytics/1'],
            ['/reports/analytics/1/print'], ['/reports/analytics/1/csv'], ['/reports/monitoring'], ['/reports/monitoring/1'], ['/account'], ['/administration/access'], ['/administration/access/1'],
        ];
    }

    public function test_guest_cannot_mutate_records(): void
    {
        $institution = Institution::create(['name' => 'Example Bank', 'institution_type' => 'Bank']);
        $this->post(route('institutions.store'), [
            'name' => 'Unauthorized Bank', 'institution_type' => 'Bank', 'status' => 'Active',
        ])->assertRedirect(route('login'));
        $this->put(route('institutions.update', $institution), [
            'name' => 'Changed', 'institution_type' => 'Bank', 'status' => 'Active',
        ])->assertRedirect(route('login'));
        $this->delete(route('institutions.destroy', $institution))->assertRedirect(route('login'));

        $this->assertDatabaseMissing('institutions', ['name' => 'Unauthorized Bank']);
        $this->assertDatabaseHas('institutions', ['id' => $institution->id, 'name' => 'Example Bank']);
        $this->assertDatabaseCount('institutions', 1);
        $this->getJson('/dashboard')->assertUnauthorized();
    }

    public function test_valid_credentials_authenticate_and_regenerate_session(): void
    {
        $password = 'Synthetic-Test-Password-2026';
        $user = $this->enrolled(User::factory()->create(['email' => 'member@example.test', 'password' => $password]));
        $this->assertNotSame($password, $user->getRawOriginal('password'));
        $this->assertTrue(Hash::check($password, $user->getRawOriginal('password')));

        $this->withSession(['test_marker' => true]);
        $oldId = session()->getId();

        $response = $this->post(route('login.store'), [
            'email' => 'MEMBER@example.test', 'password' => $password,
        ]);

        $response->assertRedirect(route('mfa.challenge'));
        $this->assertGuest('web');
        $this->post(route('mfa.verify'), ['method' => 'totp', 'code' => $this->currentCode($user)])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotSame($oldId, session()->getId());
        $this->get('/dashboard')->assertOk()->assertSee('Overview');
        $this->get(route('login'))->assertRedirect(route('dashboard'));
    }

    public function test_wrong_password_and_unknown_account_receive_same_error(): void
    {
        User::factory()->create(['email' => 'member@example.test']);
        foreach (['member@example.test', 'unknown@example.test'] as $email) {
            $this->from(route('login'))->post(route('login.store'), [
                'email' => $email, 'password' => 'Wrong-Synthetic-Password-9',
            ])->assertRedirect(route('login'))
                ->assertSessionHasErrors(['email' => 'Unable to sign in with those credentials.'])
                ->assertSessionMissing('_old_input.password');
            $this->assertGuest('web');
        }
    }

    public function test_account_lockout_survives_source_ip_change_and_expires(): void
    {
        $email = 'locked@example.test';
        $password = 'Synthetic-Test-Password-2026';
        $user = $this->enrolled(User::factory()->create(['email' => $email, 'password' => $password]));
        for ($i = 0; $i < 10; $i++) {
            $this->post(route('login.store'), [
                'email' => $email, 'password' => 'Wrong-Synthetic-Password-9',
            ])->assertSessionHasErrors('email');
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.24'])
            ->post(route('login.store'), ['email' => $email, 'password' => $password])
            ->assertSessionHasErrors(['email' => 'Unable to sign in. Try again later.']);
        $this->assertGuest('web');

        $this->travel(31)->minutes();
        $this->post(route('login.store'), ['email' => $email, 'password' => $password])
            ->assertRedirect(route('mfa.challenge'));
        $this->post(route('mfa.verify'), ['method' => 'totp', 'code' => $this->currentCode($user)])->assertRedirect(route('dashboard'));
        $this->assertAuthenticated('web');
    }

    public function test_source_throttle_applies_across_account_names(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->post(route('login.store'), [
                'email' => 'unknown'.$i.'@example.test',
                'password' => 'Wrong-Synthetic-Password-9',
            ])->assertSessionHasErrors('email');
        }

        $user = User::factory()->create([
            'email' => 'member@example.test', 'password' => 'Synthetic-Test-Password-2026',
        ]);

        $this->post(route('login.store'), [
            'email' => $user->email, 'password' => 'Synthetic-Test-Password-2026',
        ])->assertSessionHasErrors(['email' => 'Unable to sign in. Try again later.']);
        $this->assertGuest();
    }

    public function test_operator_can_provision_an_account_without_plaintext_password_storage(): void
    {
        $password = 'Synthetic-Test-Password-2026';
        $this->artisan('pci-lite:create-user', ['email' => 'NEW@example.test', '--name' => 'Example User'])
            ->expectsQuestion('Password (12+ characters, letters and numbers)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();

        $user = User::where('email', 'new@example.test')->firstOrFail();
        $this->assertTrue(Hash::check($password, $user->getRawOriginal('password')));
        $this->assertNotSame($password, $user->getRawOriginal('password'));
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }

    public function test_operator_cannot_provision_a_weak_password(): void
    {
        $this->artisan('pci-lite:create-user', ['email' => 'weak@example.test', '--name' => 'Example User'])
            ->expectsQuestion('Password (12+ characters, letters and numbers)', 'weak')
            ->expectsQuestion('Confirm password', 'weak')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => 'weak@example.test']);
    }

    public function test_logout_requires_post_and_invalidates_session(): void
    {
        $user = User::factory()->create();
        $this->actingAsVerified($user, 'web')->withSession(['test_marker' => true]);
        $oldId = session()->getId();
        $oldToken = session()->token();

        $this->get('/logout')->assertMethodNotAllowed();
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest('web');
        $this->assertNotSame($oldId, session()->getId());
        $this->assertNotSame($oldToken, session()->token());
        $this->assertFalse(session()->has('test_marker'));
        $this->get('/dashboard')->assertRedirect(route('login'));
    }
}
