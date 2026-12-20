<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireRecentFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $when = $request->session()->get('recent_totp_at');
        if (! is_int($when) || $when > now()->timestamp || now()->timestamp - $when > 300) {
            $request->attributes->set('pci_lite_stepup_required', true);
            abort(403, 'Recent authentication required. Open Security verification and retry.');
        }
        return $next($request);
    }
}
