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
        $previous = Role::tryFrom($user->role ?? '');
        $user->role = $role->value;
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
