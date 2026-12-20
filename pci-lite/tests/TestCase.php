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

    // Clean encrypted fixture only; real upload/scan path is covered in SecureEvidenceTest.
    protected function sealEvidence(\App\Models\Evidence $evidence, string $bytes): void
    {
        \Illuminate\Support\Facades\Storage::disk('local')->put($evidence->file_path,
            \Illuminate\Support\Facades\Crypt::encryptString($bytes));
        $evidence->forceFill(['scan_status' => 'clean', 'scanned_at' => now(),
            'sha256' => hash('sha256', $bytes), 'byte_size' => strlen($bytes),
            'content_type' => 'text/plain', 'retain_until' => now()->addYear()])->save();
    }

    protected function currentCode(User $user): string
    {
        return app(Totp::class)->code($user->mfa_secret, intdiv(now()->timestamp, 30));
    }
}
