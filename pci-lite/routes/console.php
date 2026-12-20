<?php

use App\Auth\Role;
use App\Models\User;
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
        $this->error('Invalid role. Allowed: administrator, assessor, reviewer, viewer.');

        return 1;
    }

    $identity = Validator::make(['email' => $email, 'name' => $name], [
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'name' => ['required', 'string', 'max:255'],
    ]);

    if ($identity->fails()) {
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
        $this->error('Password must match its confirmation, contain at least 12 characters with letters and numbers, and fit within 72 bytes.');

        return 1;
    }

    // User's existing hashed cast hashes the password before database insertion.
    $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
    $user->role = $role->value;
    $user->save();
    $this->info('User created. No password or token has been displayed.');

    return 0;
})->purpose('Provision a named PCI-Lite user interactively (trusted operator only)');

Artisan::command('pci-lite:set-role {email} {role}', function () {
    $role = Role::tryFrom((string) $this->argument('role'));
    if ($role === null) {
        $this->error('Invalid role. Allowed: administrator, assessor, reviewer, viewer.');

        return 1;
    }

    $email = Str::lower(trim((string) $this->argument('email')));
    $user = User::where('email', $email)->first();
    if ($user === null) {
        $this->error('User not found.');

        return 1;
    }

    if (! $this->confirm("Change {$user->email} from {$user->role} to {$role->value}?")) {
        $this->info('No change made.');

        return 1;
    }

    $user->role = $role->value;
    $user->save();
    $this->info('Role updated.');

    return 0;
})->purpose('Change a named user role interactively (trusted operator only)');
