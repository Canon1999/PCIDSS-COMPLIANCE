<?php

use App\Auth\Role;
use App\Models\User;
use App\Models\Institution;
use App\Services\SecurityAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pci-lite:create-user {email} {--name=} {--role=viewer}', function () {
    $email = Str::lower(trim((string) $this->argument('email')));
    $name = trim((string) ($this->option('name') ?: $this->ask('Full name')));

    $role = Role::tryFrom((string) $this->option('role'));

    if ($role === null) {
        app(SecurityAuditLog::class)->console('users.create_rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Invalid role. Allowed: administrator, assessor, reviewer, viewer.');

        return 1;
    }

    $identity = Validator::make(['email' => $email, 'name' => $name], [
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'name' => ['required', 'string', 'max:255'],
    ]);

    if ($identity->fails()) {
        app(SecurityAuditLog::class)->console('users.create_rejected', outcome: 'denied', reason: 'invalid_input');
        foreach ($identity->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    // Never accept a password via CLI arguments, where process lists/history expose it.
    $password = $this->secret('Password (12+ characters, letters and numbers)', false);
    $confirmation = $this->secret('Confirm password', false);

    $validation = Validator::make(['password' => $password, 'password_confirmation' => $confirmation], [
        'password' => ['required', 'string', 'confirmed', Password::min(12)->letters()->numbers()],
    ]);

    if ($validation->fails() || ! is_string($password) || strlen($password) > 72) {
        app(SecurityAuditLog::class)->console('users.create_rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Password must match its confirmation, contain at least 12 characters with letters and numbers, and fit within 72 bytes.');

        return 1;
    }

    // User's existing hashed cast hashes the password before database insertion.
    $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
    $user->role = $role->value;
    DB::transaction(function () use ($user, $role) {
        $user->save();
        app(SecurityAuditLog::class)->console('users.created', subjectUserId: $user->id, newRole: $role);
    });
    $this->info('User created. No password or token has been displayed.');

    return 0;
})->purpose('Provision a named PCI-Lite user interactively (trusted operator only)');

Artisan::command('pci-lite:set-role {email} {role}', function () {
    $role = Role::tryFrom((string) $this->argument('role'));
    if ($role === null) {
        app(SecurityAuditLog::class)->console('users.role_rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Invalid role. Allowed: administrator, assessor, reviewer, viewer.');

        return 1;
    }

    $email = Str::lower(trim((string) $this->argument('email')));
    $user = User::where('email', $email)->first();
    if ($user === null) {
        app(SecurityAuditLog::class)->console('users.role_rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('User not found.');

        return 1;
    }

    if (! $this->confirm("Change {$user->email} from {$user->role} to {$role->value}?")) {
        app(SecurityAuditLog::class)->console('operator.cancelled', outcome: 'denied', reason: 'cancelled');
        $this->info('No change made.');

        return 1;
    }

    DB::transaction(function () use ($user, $role) {
        $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        $previous = Role::tryFrom($user->role ?? '');
        $user->role = $role->value;
        $user->auth_version++;
        $user->save();
        app(SecurityAuditLog::class)->console('users.role_changed', subjectUserId: $user->id,
            previousRole: $previous, newRole: $role);
    });
    $this->info('Role updated.');

    return 0;
})->purpose('Change a named user role interactively (trusted operator only)');

// Only trusted server operators may assign memberships; web roles cannot grant them.
Artisan::command('pci-lite:membership {email} {institution} {action}', function () {
    $action = (string) $this->argument('action');
    if (! in_array($action, ['grant', 'revoke'], true)) {
        app(SecurityAuditLog::class)->console('memberships.rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Action must be grant or revoke.');

        return 1;
    }

    $email = Str::lower(trim((string) $this->argument('email')));
    $institutionId = filter_var($this->argument('institution'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($institutionId === false) {
        app(SecurityAuditLog::class)->console('memberships.rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Institution must be a positive numeric ID.');

        return 1;
    }
    $user = User::where('email', $email)->first();
    $institution = Institution::find($institutionId);
    if ($user === null || $institution === null) {
        app(SecurityAuditLog::class)->console('memberships.rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('User or institution not found.');

        return 1;
    }

    if (! $this->confirm(ucfirst($action)." {$user->email} access to institution #{$institution->id} ({$institution->name})?")) {
        app(SecurityAuditLog::class)->console('operator.cancelled', outcome: 'denied', reason: 'cancelled');
        $this->info('No change made.');

        return 1;
    }

    DB::transaction(function () use ($action, $user, $institution) {
        // Coordinate with Phase 11 approval's global-role membership count.
        $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        if ($action === 'grant') {
            $user->institutions()->syncWithoutDetaching([$institution->id]);
        } else {
            $user->institutions()->detach($institution->id);
        }
        app(SecurityAuditLog::class)->console('memberships.'.$action, subjectUserId: $user->id,
            institutionId: $institution->id);
    });
    $this->info('Membership updated.');

    return 0;
})->purpose('Grant or revoke a named user institution membership (trusted operator only)');

Artisan::command('pci-lite:institutions', function () {
    app(SecurityAuditLog::class)->console('institutions.operator_list');
    $this->table(['ID', 'Institution'], Institution::orderBy('id')->get(['id', 'name'])->map(fn ($institution) => [
        $institution->id, $institution->name,
    ])->all());
})->purpose('List institution IDs for trusted server operators');

// Global security events are deliberately not exposed in the institution web workspace.
Artisan::command('pci-lite:audit {--limit=100}', function () {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    if ($limit === false) {
        $this->error('Limit must be between 1 and 1000.');

        return 1;
    }

    app(SecurityAuditLog::class)->console('audit.read');
    $rows = DB::table('security_audit_logs')->orderByDesc('id')->limit($limit)->get();
    // Fixed columns, structured JSON; do not print secrets or arbitrary request payloads.
    $this->line($rows->toJson(JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Read recent security audit records (trusted server operators only)');

// Separate trusted operator channel; verify the person's identity before issuing/resetting MFA.
Artisan::command('pci-lite:account {email} {action}', function () {
    $email = Str::lower(trim((string) $this->argument('email')));
    $action = (string) $this->argument('action');
    $user = User::where('email', $email)->first();
    $actions = ['enroll-mfa', 'reset-mfa', 'suspend', 'reactivate', 'revoke-sessions'];
    if (! $user || ! in_array($action, $actions, true)) {
        app(SecurityAuditLog::class)->console('account.rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Unknown account or action.');
        return 1;
    }
    if (! $this->confirm("Confirm {$action} for {$user->email} after verifying authorization?")) {
        app(SecurityAuditLog::class)->console('account.cancelled', subjectUserId: $user->id, outcome: 'denied', reason: 'cancelled');
        return 1;
    }
    $result = DB::transaction(function () use ($user, $action) {
        $fresh = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        if (($action === 'enroll-mfa' && $fresh->mfa_secret !== null)
            || (in_array($action, ['enroll-mfa', 'reset-mfa'], true) && $fresh->suspended_at !== null)) {
            app(SecurityAuditLog::class)->console('account.rejected', subjectUserId: $fresh->id, outcome: 'denied', reason: 'invalid_state');
            return [false, null];
        }
        $token = null;
        if (in_array($action, ['enroll-mfa', 'reset-mfa'], true)) {
            $token = bin2hex(random_bytes(32));
            $fresh->mfa_secret = null;
            $fresh->mfa_last_step = null;
            $fresh->mfa_activation_hash = hash('sha256', $token);
            $fresh->mfa_activation_expires_at = now()->addMinutes(15);
            DB::table('mfa_recovery_codes')->where('user_id', $fresh->id)->delete();
        } elseif ($action === 'suspend') {
            $fresh->suspended_at = now();
            $fresh->mfa_activation_hash = null;
            $fresh->mfa_activation_expires_at = null;
        } elseif ($action === 'reactivate') {
            $fresh->suspended_at = null;
        }
        $fresh->auth_version++;
        $fresh->save();
        app(SecurityAuditLog::class)->console('account.'.$action, subjectUserId: $fresh->id);
        return [true, $token];
    });
    if (! $result[0]) {
        $this->error('Action not permitted in current account state.');
        return 1;
    }
    if ($result[1] !== null) {
        $this->warn('Deliver the one-time token via an independently verified secure channel. Do not log it.');
        $this->line($result[1]);
    }
    $this->info('Account updated. Existing sessions are revoked.');
    return 0;
})->purpose('Manage account security after independent identity verification (trusted operator only)');

// No web role can release quarantine, override retention or purge bytes.
Artisan::command('pci-lite:evidence {id} {action}', function () {
    $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = (string) $this->argument('action');
    if ($id === false || ! in_array($action, ['scan', 'hold', 'release', 'purge'], true)
        || ! \App\Models\Evidence::whereKey($id)->exists()) {
        app(SecurityAuditLog::class)->console('evidence.operation_rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Unknown evidence or action.');
        return 1;
    }
    if (! $this->confirm("Confirm {$action} for evidence #{$id}?")) {
        app(SecurityAuditLog::class)->console('evidence.operation_rejected', outcome: 'denied',
            reason: 'cancelled', resourceType: 'evidence', resourceId: $id);
        return 1;
    }
    if (! app(\App\Services\EvidenceLifecycle::class)->execute($id, $action)) {
        $this->error('Evidence operation denied or failed. Review the audit record.');
        return 1;
    }
    $this->info('Evidence operation completed.');
    return 0;
})->purpose('Scan or manage evidence retention (trusted server operator only)');

// Local in-app alerts; this trusted job never sends institutional data off-host.
Artisan::command('pci-lite:monitor', function () {
    $result = app(\App\Services\ComplianceMonitor::class)->run();
    $this->info('Monitoring completed: '.$result['succeeded'].' institution(s) succeeded; '.$result['failed'].' failed.');
    return $result['failed'] > 0 ? 1 : 0;
})->purpose('Reconcile compliance monitoring alerts (trusted server operator or scheduler)');

\Illuminate\Support\Facades\Schedule::command('pci-lite:monitor')->dailyAt('01:00')->timezone('UTC')->withoutOverlapping(60);

// Administrative requests are not approvals. Verify identities/authorization
// out of band, including new users, before applying an access change.
Artisan::command('pci-lite:access-requests {--limit=100}', function () {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
    if ($limit === false) {
        $this->error('Limit must be between 1 and 500.');
        return 1;
    }
    app(SecurityAuditLog::class)->console('access_request.operator_list');
    $rows = DB::table('access_change_requests')->where('status', 'pending')->orderBy('id')->limit($limit)
        ->get(['id', 'institution_id', 'requested_by', 'action', 'target_email', 'requested_role']);
    $this->table(['ID', 'Institution ID', 'Requested by', 'Action', 'Target email', 'Requested role'], $rows->map(fn ($row) => (array) $row)->all());
    return 0;
})->purpose('List pending access changes (trusted operator only)');

Artisan::command('pci-lite:access-request {id} {decision}', function () {
    $id = filter_var($this->argument('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $decision = (string) $this->argument('decision');
    $entry = $id === false ? null : DB::table('access_change_requests')->where('id', $id)->where('status', 'pending')->first();
    if (!$entry || !in_array($decision, ['approve', 'reject'], true)) {
        app(SecurityAuditLog::class)->console('access_request.operator_rejected', outcome: 'denied', reason: 'invalid_input');
        $this->error('Pending request or decision not found.');
        return 1;
    }
    $target = $decision === 'approve' ? User::where('email', $entry->target_email)->first() : null;
    $this->table(['Institution ID', 'Requested by', 'Action', 'Target email', 'Current role', 'Requested role'], [
        [$entry->institution_id, $entry->requested_by, $entry->action, $entry->target_email, $target?->role ?? '—', $entry->requested_role ?? '—'],
    ]);
    $this->warn('Verify requester and target identity, current membership, least privilege, and approval outside the app. User roles are global.');
    if (!$this->confirm(ucfirst($decision)." access request #{$id}?")) {
        app(SecurityAuditLog::class)->console('operator.cancelled', outcome: 'denied', reason: 'cancelled',
            resourceType: 'access_request', resourceId: $id);
        $this->info('No change made.');
        return 1;
    }
    if (!app(\App\Services\AccessAdministration::class)->decide($id, $decision, $target?->id, $target?->role)) {
        $this->error('Request blocked or stale. Review membership and account state or reject the request. New users must be provisioned separately.');
        return 1;
    }
    $this->info('Access request decision recorded.');
    return 0;
})->purpose('Approve or reject one access request (trusted operator only)');

// Compose readiness probe: fixed messages only; never dump config, exceptions or secrets.
// Malware signatures, backup restore, TLS and the scheduler are separate release gates.
Artisan::command('pci-lite:deployment-check', function () {
    $key = config('app.key');
    $validKey = is_string($key) && str_starts_with($key, 'base64:')
        && strlen(base64_decode(substr($key, 7), true) ?: '') === 32;
    $url = parse_url((string) config('app.url'));
    $proxy = config('deployment.trusted_proxy');
    if (! app()->environment('production') || config('app.debug')
        || ! $validKey || ($url['scheme'] ?? '') !== 'https'
        || ! is_string($proxy) || ! filter_var($proxy, FILTER_VALIDATE_IP)
        || config('session.driver') !== 'database' || ! config('session.secure')
        || ! config('session.http_only') || ! config('session.encrypt')
        || ! in_array(config('session.same_site'), ['lax', 'strict'], true)
        || config('cache.default') !== 'database' || config('database.default') !== 'mysql'
        || config('database.connections.mysql.username') !== 'pci_app'
        || config('filesystems.disks.local.serve') !== false) {
        $this->error('Deployment configuration rejected.');
        return 1;
    }
    try {
        \Illuminate\Support\Facades\DB::select('SELECT 1');
        foreach (['users', 'sessions', 'cache', 'cache_locks', 'security_audit_logs', 'monitoring_status', 'access_change_requests'] as $table) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                throw new RuntimeException('Schema incomplete.');
            }
        }
        $lock = \Illuminate\Support\Facades\Cache::lock('pci-lite:readiness:'.bin2hex(random_bytes(8)), 10);
        if (! $lock->get()) {
            throw new RuntimeException('Cache lock unavailable.');
        }
        $lock->release();
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $probe = '.readiness-'.bin2hex(random_bytes(16));
        try {
            if (! $disk->put($probe, 'ok') || $disk->get($probe) !== 'ok') {
                throw new RuntimeException('Storage unavailable.');
            }
        } finally {
            if (! $disk->delete($probe)) {
                throw new RuntimeException('Storage cleanup failed.');
            }
        }
    } catch (Throwable $e) {
        $this->error('Deployment dependencies unavailable.');
        return 1;
    }
    $this->info('Deployment configuration and dependencies ready.');
    return 0;
})->purpose('Check production configuration, database, shared cache and private storage');
