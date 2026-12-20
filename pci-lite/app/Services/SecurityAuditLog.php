<?php

namespace App\Services;

use App\Auth\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SecurityAuditLog
{
    // Fixed fields only. Never accept a request body, arbitrary metadata, or exception text.
    public function web(
        Request $request,
        string $event,
        string $outcome = 'success',
        ?string $reason = null,
        ?string $resourceType = null,
        ?int $resourceId = null,
        ?int $institutionId = null,
        ?int $httpStatus = null,
        ?User $actor = null,
        ?string $accountFingerprint = null,
    ): void {
        $actor ??= $request->user();
        $ip = $request->ip();
        $this->append([
            'event' => $event,
            'outcome' => $outcome,
            'reason' => $reason,
            'origin' => 'web',
            'request_id' => $this->requestId($request),
            'actor_id' => $actor?->getKey(),
            'actor_role' => Role::tryFrom($actor?->role ?? '')?->value,
            'source_ip' => filter_var($ip, FILTER_VALIDATE_IP) ?: null,
            'route_name' => $request->route()?->getName(),
            'http_method' => $request->method(),
            'http_status' => $httpStatus,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'institution_id' => $institutionId,
            'account_fingerprint' => $accountFingerprint,
        ]);
    }

    public function console(
        string $event,
        ?int $subjectUserId = null,
        ?int $institutionId = null,
        ?Role $previousRole = null,
        ?Role $newRole = null,
        string $outcome = 'success',
        ?string $reason = null,
        ?string $resourceType = null,
        ?int $resourceId = null,
    ): void {
        $this->append([
            'event' => $event,
            'outcome' => $outcome,
            'reason' => $reason,
            'origin' => 'cli',
            'request_id' => (string) Str::uuid(),
            'operator_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
            'subject_user_id' => $subjectUserId,
            'institution_id' => $institutionId,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'previous_role' => $previousRole?->value,
            'new_role' => $newRole?->value,
        ]);
    }

    public function requestId(Request $request): string
    {
        // Generate server-side; do not trust incoming correlation headers.
        if (! $request->attributes->has('pci_lite_audit_id')) {
            $request->attributes->set('pci_lite_audit_id', (string) Str::uuid());
        }

        return $request->attributes->get('pci_lite_audit_id');
    }

    public function accountFingerprint(mixed $email): ?string
    {
        if (! is_string($email) || strlen($email) > 255 || ! filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        // Allows correlation of failed attempts without retaining the submitted address.
        return hash_hmac('sha256', 'pci-lite:audit:account:'.Str::lower(trim($email)), (string) config('app.key'));
    }

    private function append(array $fields): void
    {
        try {
            DB::table('security_audit_logs')->insert([
                'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'),
                ...$fields,
            ]);
        } catch (Throwable) {
            // Do not emit the query, its bindings, or exception details.
            Log::critical('PCI-Lite security audit write failed.');
            abort(503, 'Security audit unavailable.');
        }
    }
}
