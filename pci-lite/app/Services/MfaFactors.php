<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class MfaFactors
{
    public function consumeTotp(User $user, string $code): bool
    {
        if ($user->mfa_secret === null) {
            return false;
        }
        $step = app(Totp::class)->matchingStep($user->mfa_secret, $code, now()->timestamp, $user->mfa_last_step);
        if ($step === null) {
            return false;
        }
        return User::whereKey($user->id)->where('auth_version', $user->auth_version)
            ->whereNull('suspended_at')
            ->where(fn ($q) => $q->whereNull('mfa_last_step')->orWhere('mfa_last_step', '<', $step))
            ->update(['mfa_last_step' => $step]) === 1;
    }

    public function consumeRecovery(User $user, string $code): bool
    {
        if (! preg_match('/\A[a-fA-F0-9]{32}\z/', $code) || $user->mfa_secret === null) {
            return false;
        }
        // Caller holds account row lock and wraps consumption plus audit in a transaction.
        return DB::table('mfa_recovery_codes')->where('user_id', $user->id)
            ->where('code_hash', hash('sha256', strtolower($code)))->delete() === 1;
    }

    public function newRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $code = bin2hex(random_bytes(16));
            DB::table('mfa_recovery_codes')->insert(['user_id' => $user->id, 'code_hash' => hash('sha256', $code)]);
            $codes[] = $code;
        }
        return $codes;
    }
}
