<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\SecurityAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $audit = app(SecurityAuditLog::class);
        $request->session()->forget('pending_mfa');
        try {
            $user = $this->authenticate($request);
        } catch (ValidationException $exception) {
            $audit->web($request, 'auth.login', 'denied', $request->attributes->get('pci_lite_login_reason', 'login_rejected'),
                httpStatus: $request->expectsJson() ? 422 : 302,
                accountFingerprint: $audit->accountFingerprint($request->input('email')));
            $request->attributes->set('pci_lite_auth_audited', true);
            throw $exception;
        }

        // Do not establish the authenticated guard until the second factor succeeds.
        $audit->web($request, 'auth.password_verified', actor: $user, httpStatus: 302);
        $request->session()->regenerate(true);
        $request->session()->put('pending_mfa', [
            'id' => $user->id, 'version' => $user->auth_version, 'issued' => now()->timestamp,
        ]);
        $request->attributes->set('pci_lite_auth_audited', true);
        return redirect()->route($user->mfa_secret === null ? 'mfa.enroll' : 'mfa.challenge');
    }

    private function authenticate(Request $request): User
    {
        // Limit all login submissions from a source, even malformed ones.
        $sourceKey = 'pci-lite:login:ip:'.hash('sha256', $request->ip() ?? 'unknown');

        if (RateLimiter::tooManyAttempts($sourceKey, 30)) {
            $request->attributes->set('pci_lite_login_reason', 'rate_limited');
            throw ValidationException::withMessages([
                'email' => 'Unable to sign in. Try again later.',
            ]);
        }

        RateLimiter::hit($sourceKey, 60);

        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => Str::lower(trim($email))]);
        }

        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:72'],
        ]);

        if (strlen($credentials['password']) > 72) {
            throw ValidationException::withMessages([
                'email' => 'Unable to sign in with those credentials.',
            ]);
        }

        // The account key does not include IP, so changing IP cannot reset failures.
        $accountKey = 'pci-lite:login:account:'.hash('sha256', $credentials['email']);
        $lockoutKey = $accountKey.':locked';

        // Serialize attempts for one account across workers where the cache supports locks.
        try {
            return Cache::lock($accountKey.':mutex', 15)->block(3, function () use ($accountKey, $lockoutKey, $credentials, $request) {
                if (RateLimiter::tooManyAttempts($lockoutKey, 1) || RateLimiter::tooManyAttempts($accountKey, 10)) {
                    $request->attributes->set('pci_lite_login_reason', 'rate_limited');
                    throw ValidationException::withMessages([
                        'email' => 'Unable to sign in. Try again later.',
                    ]);
                }

                $user = User::where('email', $credentials['email'])->first();
                // Perform a password hash operation even for unknown accounts.
                if ($user === null) {
                    Hash::make(Str::random(32));
                    $valid = false;
                } else {
                    $valid = Hash::check($credentials['password'], $user->password);
                }
                if (! $valid || $user->suspended_at !== null) {
                    RateLimiter::hit($accountKey, 1800);

                    // Start a full lockout window at the tenth failure.
                    if (RateLimiter::tooManyAttempts($accountKey, 10)) {
                        RateLimiter::hit($lockoutKey, 1800);
                    }

                    throw ValidationException::withMessages([
                        'email' => 'Unable to sign in with those credentials.',
                    ]);
                }

                RateLimiter::clear($accountKey);
                return $user;
            });
        } catch (LockTimeoutException) {
            $request->attributes->set('pci_lite_login_reason', 'lock_timeout');
            throw ValidationException::withMessages([
                'email' => 'Unable to sign in. Try again later.',
            ]);
        }
    }

    public function destroy(Request $request): RedirectResponse
    {
        $actor = $request->user();
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        app(SecurityAuditLog::class)->web($request, 'auth.logout', httpStatus: 302, actor: $actor);
        $request->attributes->set('pci_lite_auth_audited', true);

        return redirect()->route('login');
    }
}
