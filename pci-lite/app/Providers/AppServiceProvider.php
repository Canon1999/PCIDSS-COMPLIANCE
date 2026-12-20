<?php

namespace App\Providers;

use App\Auth\Permission;
use App\Auth\Role;
use App\Models\Evidence;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (Permission::cases() as $permission) {
            if ($permission === Permission::ReviewEvidence) {
                continue;
            }

            Gate::define($permission->value, fn (User $user): bool =>
                Role::permits($user->role, $permission)
            );
        }

        // No administrator shortcut: separation of duties applies to every reviewer.
        Gate::define(Permission::ReviewEvidence->value, fn (User $user, Evidence $evidence): bool =>
            Role::permits($user->role, Permission::ReviewEvidence)
            && $evidence->uploaded_by !== null
            && (int) $evidence->uploaded_by !== (int) $user->getKey()
            && $evidence->reviewed_at === null
        );
    }
}
