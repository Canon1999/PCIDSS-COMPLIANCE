<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MfaFactors;
use App\Services\SecurityAuditLog;
use App\Services\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class MfaController extends Controller
{
    private function pending(Request $request, bool $lock = false): User
    {
        $pending = $request->session()->get('pending_mfa');
        abort_unless(is_array($pending) && isset($pending['id'], $pending['issued'], $pending['version'])
            && is_int($pending['issued']) && $pending['issued'] <= now()->timestamp
            && now()->timestamp - $pending['issued'] <= 300, 401, 'Sign in again.');
        $query = User::whereKey($pending['id']);
        $user = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($user && $user->suspended_at === null && $user->auth_version === $pending['version'], 401, 'Sign in again.');
        return $user;
    }

    private function limit(Request $request, User $user): void
    {
        // Atomic counter shared by login challenges, enrollment and step-up across IPs.
        if (RateLimiter::hit('pci-lite:mfa:'.$user->id, 300) > 5) {
            $this->reject($request, $user, 'rate_limited');
        }
    }

    private function reject(Request $request, User $user, string $reason = 'invalid_factor'): never
    {
        app(SecurityAuditLog::class)->web($request, 'auth.mfa_rejected', 'denied', $reason,
            httpStatus: $request->expectsJson() ? 422 : 302, actor: $user);
        $request->attributes->set('pci_lite_auth_audited', true);
        throw ValidationException::withMessages(['code' => 'Verification failed. Try again later or contact support.']);
    }

    private function value(Request $request, string $key): string
    {
        $value = $request->input($key);
        return is_string($value) && strlen($value) <= 128 ? $value : '';
    }

    private function establish(Request $request, User $user, bool $totp): void
    {
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate(true);
        $request->session()->forget('pending_mfa');
        $request->session()->put([
            'verified_user_id' => $user->id,
            'verified_auth_version' => $user->auth_version,
            'recent_totp_at' => $totp ? now()->timestamp : null,
        ]);
        RateLimiter::clear('pci-lite:mfa:'.$user->id);
        $request->attributes->set('pci_lite_auth_audited', true);
    }

    public function challenge(Request $request)
    {
        $user = $this->pending($request);
        abort_unless($user->mfa_secret !== null, 403);
        return view('auth.mfa', ['mode' => 'challenge']);
    }

    public function verify(Request $request)
    {
        $user = $this->pending($request);
        $this->limit($request, $user);
        $code = $this->value($request, 'code');
        $method = $request->input('method', 'totp');
        if (! in_array($method, ['totp', 'recovery'], true)) {
            $this->reject($request, $user);
        }
        $recovery = $method === 'recovery';
        $verified = DB::transaction(function () use ($request, $code, $recovery) {
            $user = $this->pending($request, true);
            $factors = app(MfaFactors::class);
            if (! ($recovery ? $factors->consumeRecovery($user, $code) : $factors->consumeTotp($user, $code))) {
                return null;
            }
            app(SecurityAuditLog::class)->web($request, 'auth.login', reason: $recovery ? 'recovery_used' : 'totp_verified', httpStatus: 302, actor: $user);
            return $user;
        });
        if (! $verified) {
            $this->reject($request, $user);
        }
        $this->establish($request, $verified, ! $recovery);
        return redirect()->route('dashboard');
    }

    public function enroll(Request $request)
    {
        $user = $this->pending($request);
        abort_unless($user->mfa_secret === null, 403);
        $encrypted = $request->session()->get('pending_mfa.seed');
        return view('auth.mfa', [
            'mode' => $encrypted ? 'confirm' : 'activate',
            'secret' => $encrypted ? Crypt::decryptString($encrypted) : null,
        ]);
    }

    public function activate(Request $request)
    {
        $user = $this->pending($request);
        $this->limit($request, $user);
        $token = $this->value($request, 'activation_token');
        $ok = DB::transaction(function () use ($request, $token) {
            $user = $this->pending($request, true);
            if ($user->mfa_secret !== null || ! $user->mfa_activation_hash || ! $user->mfa_activation_expires_at
                || $user->mfa_activation_expires_at->lte(now())
                || ! preg_match('/\A[a-f0-9]{64}\z/', $token)
                || ! hash_equals($user->mfa_activation_hash, hash('sha256', $token))) {
                return false;
            }
            $updated = User::whereKey($user->id)->where('auth_version', $user->auth_version)
                ->where('mfa_activation_hash', $user->mfa_activation_hash)
                ->whereNull('mfa_secret')->whereNull('suspended_at')
                ->update(['mfa_activation_hash' => null, 'mfa_activation_expires_at' => null]);
            if ($updated !== 1) {
                return false;
            }
            app(SecurityAuditLog::class)->web($request, 'auth.activation_used', actor: $user, httpStatus: 302);
            return true;
        });
        if (! $ok) {
            $this->reject($request, $user);
        }
        $request->session()->put('pending_mfa.seed', Crypt::encryptString(app(Totp::class)->generateSecret()));
        $request->attributes->set('pci_lite_auth_audited', true);
        return redirect()->route('mfa.enroll');
    }

    public function confirm(Request $request)
    {
        $user = $this->pending($request);
        $this->limit($request, $user);
        $encrypted = $request->session()->get('pending_mfa.seed');
        abort_unless(is_string($encrypted), 403);
        $secret = Crypt::decryptString($encrypted);
        $code = $this->value($request, 'code');
        $result = DB::transaction(function () use ($request, $secret, $code) {
            $user = $this->pending($request, true);
            $step = app(Totp::class)->matchingStep($secret, $code, now()->timestamp, null);
            if ($user->mfa_secret !== null || $step === null) {
                return null;
            }
            // CAS prevents two setup sessions from installing different factors.
            $updated = User::whereKey($user->id)->where('auth_version', $user->auth_version)
                ->whereNull('mfa_secret')->whereNull('suspended_at')
                ->update(['mfa_secret' => Crypt::encryptString($secret), 'mfa_last_step' => $step,
                    'auth_version' => $user->auth_version + 1]);
            if ($updated !== 1) {
                return null;
            }
            $user = $user->fresh();
            $codes = app(MfaFactors::class)->newRecoveryCodes($user);
            app(SecurityAuditLog::class)->web($request, 'auth.mfa_enrolled', actor: $user, httpStatus: 200);
            app(SecurityAuditLog::class)->web($request, 'auth.login', reason: 'totp_verified', actor: $user, httpStatus: 200);
            return [$user, $codes];
        });
        if (! $result) {
            $this->reject($request, $user);
        }
        [$user, $codes] = $result;
        $this->establish($request, $user, true);
        return view('auth.mfa', ['mode' => 'recovery', 'codes' => $codes]);
    }

    public function stepUp(Request $request)
    {
        return view('auth.mfa', ['mode' => 'stepup']);
    }

    public function reverify(Request $request)
    {
        $user = $request->user();
        $this->limit($request, $user);
        $password = $this->value($request, 'password');
        $code = $this->value($request, 'code');
        $ok = DB::transaction(function () use ($request, $user, $password, $code) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->suspended_at || $fresh->auth_version !== $user->auth_version
                || strlen($password) > 72 || ! Hash::check($password, $fresh->password)
                || ! app(MfaFactors::class)->consumeTotp($fresh, $code)) {
                return false;
            }
            app(SecurityAuditLog::class)->web($request, 'auth.step_up', actor: $fresh, httpStatus: 302);
            return true;
        });
        if (! $ok) {
            $this->reject($request, $user);
        }
        $request->session()->regenerate(true);
        $request->session()->put('recent_totp_at', now()->timestamp);
        RateLimiter::clear('pci-lite:mfa:'.$user->id);
        $request->attributes->set('pci_lite_auth_audited', true);
        return redirect()->route('dashboard');
    }
}
