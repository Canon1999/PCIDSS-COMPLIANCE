<?php

namespace App\Providers;

use App\Auth\Permission;
use App\Auth\Role;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\RemediationTask;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\EvidenceScanner::class, \App\Services\ClamAvScanner::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Authentication precedes SubstituteBindings; outsiders see the same 404
        // as a missing record. No role (including administrator) bypasses this.
        Route::bind('institution', fn (string $value) =>
            Institution::visibleTo(request()->user())->findOrFail($this->institutionKey($value))
        );
        Route::bind('assessment', fn (string $value) =>
            Assessment::visibleTo(request()->user())->findOrFail($this->institutionKey($value))
        );
        Route::bind('evidence', fn (string $value) =>
            Evidence::visibleTo(request()->user())->findOrFail($this->institutionKey($value))
        );

        Route::bind('remediation', fn (string $value) =>
            RemediationTask::visibleTo(request()->user())->findOrFail($this->institutionKey($value))
        );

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
            && Evidence::visibleTo($user)->whereKey($evidence->getKey())->exists()
            && $evidence->available()
            && $evidence->uploaded_by !== null
            && (int) $evidence->uploaded_by !== (int) $user->getKey()
            && $evidence->reviewed_at === null
        );
    }

    private function institutionKey(string $value): int
    {
        $key = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($key === false, 404);

        return $key;
    }
}
