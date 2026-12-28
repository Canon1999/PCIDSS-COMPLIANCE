<?php

namespace App\Services;

use App\Auth\Permission;
use App\Auth\Role;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccessAdministration
{
    public const MEMBER_ROLES = ['assessor', 'reviewer', 'viewer'];
    public const ACTIONS = ['grant', 'revoke', 'role_change'];

    private function authorized(User $actor, Institution $institution): bool
    {
        return $actor->suspended_at === null && $actor->mfa_secret !== null
            && Role::permits($actor->role, Permission::RequestAccessChanges)
            && $actor->institutions()->whereKey($institution->id)->exists();
    }

    // Web administrators may request changes, never apply them.
    public function submit(Request $request, Institution $bound, array $data): int
    {
        return DB::transaction(function () use ($request, $bound, $data) {
            $institution = Institution::visibleTo($request->user())->whereKey($bound->id)->lockForUpdate()->firstOrFail();
            $actor = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->authorized($actor, $institution)
                && $actor->auth_version === $request->user()->auth_version, 403);
            $action = $data['action'];
            abort_unless(in_array($action, self::ACTIONS, true), 422);
            $target = null;
            if ($action === 'grant') {
                // Deliberately do not query the global user directory from a web request.
                $email = Str::lower(trim($data['email']));
                abort_if($email === Str::lower($actor->email), 403);
            } else {
                $target = $institution->members()->where('users.id', $data['target_user_id'])->firstOrFail();
                abort_if($target->id === $actor->id || ! in_array($target->role, self::MEMBER_ROLES, true), 403);
                $email = Str::lower($target->email);
            }
            $role = $action === 'role_change' ? $data['requested_role'] : null;
            abort_if($role !== null && (! in_array($role, self::MEMBER_ROLES, true) || $role === $target?->role), 422, 'Select a different permitted role.');
            $key = hash('sha256', $institution->id.'|'.$action.'|'.$email);
            abort_if(DB::table('access_change_requests')->where('pending_key', $key)->exists(), 409, 'A matching request is already pending.');
            $id = DB::table('access_change_requests')->insertGetId([
                'institution_id' => $institution->id, 'requested_by' => $actor->id,
                'requester_auth_version' => $actor->auth_version,
                'target_user_id' => $target?->id, 'target_email' => $email, 'action' => $action,
                'requested_role' => $role, 'status' => 'pending', 'pending_key' => $key,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(SecurityAuditLog::class)->web($request, 'admin.access.store', reason: $action,
                resourceType: 'access_request', resourceId: $id, institutionId: $institution->id, httpStatus: 302);
            return $id;
        });
    }

    // Trusted operator only; caller must confirm the displayed account and current role.
    public function decide(int $id, string $decision, ?int $expectedTarget = null, ?string $expectedRole = null): bool
    {
        return DB::transaction(function () use ($id, $decision, $expectedTarget, $expectedRole) {
            $entry = DB::table('access_change_requests')->where('id', $id)->lockForUpdate()->first();
            if (!$entry || $entry->status !== 'pending' || !in_array($decision, ['approve', 'reject'], true)) {
                return false;
            }
            $institution = Institution::whereKey($entry->institution_id)->lockForUpdate()->firstOrFail();
            $audit = app(SecurityAuditLog::class);
            $finish = function (string $status, ?User $target = null, ?Role $previous = null, ?Role $next = null) use ($entry, $audit, $id, $institution) {
                DB::table('access_change_requests')->where('id', $id)->update([
                    'status' => $status, 'pending_key' => null, 'decided_at' => now(), 'updated_at' => now(),
                ]);
                $audit->console('access_request.'.$status, subjectUserId: $target?->id, institutionId: $institution->id,
                    previousRole: $previous, newRole: $next, reason: $entry->action,
                    resourceType: 'access_request', resourceId: $id);
            };
            if ($decision === 'reject') {
                $finish('rejected');
                return true;
            }
            $requester = User::whereKey($entry->requested_by)->lockForUpdate()->first();
            $target = User::where('email', $entry->target_email)->lockForUpdate()->first();
            $block = function () use ($audit, $id, $institution) {
                $audit->console('access_request.blocked', institutionId: $institution->id, outcome: 'denied',
                    reason: 'stale_or_invalid', resourceType: 'access_request', resourceId: $id);
                return false;
            };
            if (!$requester || !$this->authorized($requester, $institution)
                || $requester->auth_version !== (int) $entry->requester_auth_version || !$target
                || $target->id !== $expectedTarget || $target->role !== $expectedRole
                || $target->id === $requester->id || !in_array($target->role, self::MEMBER_ROLES, true)
                || ($entry->target_user_id !== null && (int) $entry->target_user_id !== $target->id)) {
                return $block();
            }
            $member = $target->institutions()->whereKey($institution->id)->exists();
            $old = Role::from($target->role);
            $new = null;
            if ($entry->action === 'grant' && !$member && $target->suspended_at === null) {
                $target->institutions()->attach($institution->id);
            } elseif ($entry->action === 'revoke' && $member) {
                $target->institutions()->detach($institution->id);
            } elseif ($entry->action === 'role_change' && $member && $target->suspended_at === null
                && $target->institutions()->count() === 1 && $target->role !== $entry->requested_role
                && in_array($entry->requested_role, self::MEMBER_ROLES, true)) {
                // Global roles must not be changed through a request affecting multiple institutions.
                $new = Role::from($entry->requested_role);
                $target->role = $new->value;
            } else {
                return $block();
            }
            // All existing sessions (including pending MFA) must reauthenticate.
            $target->auth_version++;
            $target->save();
            DB::table('access_change_requests')->where('id', $id)->update(['target_user_id' => $target->id]);
            $finish('applied', $target, $new ? $old : null, $new);
            return true;
        });
    }
}
