<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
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
        // Limit all login submissions from a source, even malformed ones.
        $sourceKey = 'pci-lite:login:ip:'.hash('sha256', $request->ip() ?? 'unknown');

        if (RateLimiter::tooManyAttempts($sourceKey, 30)) {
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
            Cache::lock($accountKey.':mutex', 15)->block(3, function () use ($accountKey, $lockoutKey, $credentials) {
                if (RateLimiter::tooManyAttempts($lockoutKey, 1) || RateLimiter::tooManyAttempts($accountKey, 10)) {
                    throw ValidationException::withMessages([
                        'email' => 'Unable to sign in. Try again later.',
                    ]);
                }

                if (! Auth::guard('web')->attempt($credentials, false)) {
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
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'email' => 'Unable to sign in. Try again later.',
            ]);
        }

        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
