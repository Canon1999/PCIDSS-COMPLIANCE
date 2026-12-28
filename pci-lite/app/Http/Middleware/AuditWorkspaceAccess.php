<?php

namespace App\Http\Middleware;

use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\RemediationTask;
use App\Services\SecurityAuditLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class AuditWorkspaceAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $name = $request->route()?->getName();

        if (! is_string($name) || ! preg_match('/^(dashboard$|institutions\.|assessments\.|evidence\.|remediation\.|reports\.|admin\.|account\.|login\.store$|logout$|mfa\.)/', $name)) {
            return $response;
        }

        // A successful password change signs out intentionally; it is already audited in its transaction.
        if ($name === 'account.password' && $request->attributes->get('pci_lite_password_change_audited')) {
            return $response;
        }
        $status = $response->getStatusCode();
        $authRoute = in_array($name, ['login.store', 'logout'], true) || str_starts_with($name, 'mfa.');
        if ($authRoute && $request->attributes->get('pci_lite_auth_audited')) {
            return $response;
        }
        $guestRedirect = ($name === 'logout' || ! $authRoute || in_array($name, ['mfa.stepup', 'mfa.reverify'], true))
            && $status === 302 && $request->user() === null;
        $validation = ($response->exception ?? null) instanceof ValidationException;
        // Login validation is recorded explicitly by the login controller.
        $failure = in_array($status, [401, 403, 404, 409, 419, 422, 429, 500], true)
            || $guestRedirect || (! $authRoute && $validation);

        $read = ! $authRoute && $request->isMethodSafe() && $status >= 200 && $status < 300;
        if (! $failure && ! $read) {
            return $response;
        }

        [$type, $id, $institution] = $this->target($request, $read);
        app(SecurityAuditLog::class)->web(
            $request,
            $name,
            $status === 500 ? 'failure' : ($failure ? 'denied' : 'success'),
            $failure ? match (true) {
                $guestRedirect, $status === 401 => 'authentication_required',
                $status === 403 && $request->attributes->get('pci_lite_stepup_required') => 'step_up_required',
                $status === 403 => 'permission_denied',
                $status === 404 => 'missing_or_hidden',
                $status === 409 => 'conflict',
                $status === 419 => 'csrf_rejected',
                $status === 429 => 'rate_limited',
                $status === 500 => 'internal_error',
                default => 'validation_rejected',
            } : null,
            $type,
            $id,
            $institution,
            $status,
        );

        return $response;
    }

    private function target(Request $request, bool $authorized): array
    {
        foreach (['institution', 'assessment', 'evidence', 'remediation'] as $type) {
            $value = $request->route()->parameter($type);
            if ($value === null) {
                continue;
            }
            if ($authorized) {
                if ($value instanceof Institution) {
                    return [$type, $value->id, $value->id];
                }
                if ($value instanceof Assessment) {
                    return [$type, $value->id, $value->institution_id];
                }
                if ($value instanceof Evidence || $value instanceof RemediationTask) {
                    return [$type, $value->id, $value->assessment->institution_id];
                }
            }
            // On denied requests record only the attempted ID, never resolve foreign data.
            $id = $request->route()->originalParameter($type);

            return [$type, filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null, null];
        }

        return [null, null, null];
    }
}
