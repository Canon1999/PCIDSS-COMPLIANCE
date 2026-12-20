<?php

namespace Tests;

use App\Models\User;
use App\Services\Totp;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    // Only test fixtures can simulate a completed MFA session. No production bypass.
    protected function enrolled(User $user): User
    {
        if ($user->mfa_secret === null) {
            $user->mfa_secret = app(Totp::class)->generateSecret();
            $user->save();
        }
        return $user->fresh();
    }

    protected function actingAsVerified(User $user, string $guard = 'web'): static
    {
        $user = $this->enrolled($user);
        return $this->actingAs($user, $guard)->withSession([
            'verified_user_id' => $user->id,
            'verified_auth_version' => $user->auth_version,
            'recent_totp_at' => now()->timestamp,
        ]);
    }

    protected function currentCode(User $user): string
    {
        return app(Totp::class)->code($user->mfa_secret, intdiv(now()->timestamp, 30));
    }
}
