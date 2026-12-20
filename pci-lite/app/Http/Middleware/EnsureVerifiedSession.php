<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SecurityAuditLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureVerifiedSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();
        $fresh = $actor ? User::find($actor->id) : null;
        if (! $fresh || $fresh->suspended_at || $fresh->mfa_secret === null
            || $request->session()->get('verified_user_id') !== $fresh->id
            || $request->session()->get('verified_auth_version') !== $fresh->auth_version) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            app(SecurityAuditLog::class)->web($request, 'auth.session_rejected', 'denied', 'session_revoked', actor: $fresh ?? $actor);
            return $request->expectsJson() ? response()->json(['message' => 'Unauthenticated.'], 401) : redirect()->route('login');
        }
        Auth::guard('web')->setUser($fresh);
        return $next($request);
    }
}
