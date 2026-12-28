<?php

use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\AccessAdministrationController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Middleware\EnsureVerifiedSession;
use App\Http\Middleware\RequireRecentFactor;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\InstitutionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RemediationController;
use App\Http\Middleware\PrivateWorkspaceResponse;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
    Route::middleware(PrivateWorkspaceResponse::class)->group(function () {
        Route::get('/mfa/challenge', [MfaController::class, 'challenge'])->name('mfa.challenge');
        Route::post('/mfa/challenge', [MfaController::class, 'verify'])->name('mfa.verify');
        Route::get('/mfa/enroll', [MfaController::class, 'enroll'])->name('mfa.enroll');
        Route::post('/mfa/activate', [MfaController::class, 'activate'])->name('mfa.activate');
        Route::post('/mfa/confirm', [MfaController::class, 'confirm'])->name('mfa.confirm');
    });
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::middleware([EnsureVerifiedSession::class, PrivateWorkspaceResponse::class])->group(function () {
        Route::get('/security/verify', [MfaController::class, 'stepUp'])->name('mfa.stepup');
        Route::post('/security/verify', [MfaController::class, 'reverify'])->name('mfa.reverify');
    });
    Route::middleware([EnsureVerifiedSession::class, 'can:workspace.view', PrivateWorkspaceResponse::class])->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

        Route::get('/account', [AccountController::class, 'show'])->name('account.show');
        Route::post('/account/profile', [AccountController::class, 'update'])->name('account.update');
        Route::post('/account/password', [AccountController::class, 'password'])
            ->middleware([RequireRecentFactor::class, 'throttle:5,1,password-change'])->name('account.password');

        Route::middleware('can:access.request')->group(function () {
            Route::get('/administration/access/{institution?}', [AccessAdministrationController::class, 'index'])->name('admin.access.index');
            Route::post('/administration/access/{institution}', [AccessAdministrationController::class, 'store'])
                ->middleware([RequireRecentFactor::class, 'throttle:10,1,access-request'])->name('admin.access.store');
        });

        Route::get('/institutions', [InstitutionController::class, 'index'])->name('institutions.index');
        Route::middleware('can:institutions.manage')->group(function () {
            Route::get('/institutions/create', [InstitutionController::class, 'create'])->name('institutions.create');
            Route::post('/institutions', [InstitutionController::class, 'store'])->name('institutions.store');
            Route::get('/institutions/{institution}/edit', [InstitutionController::class, 'edit'])->name('institutions.edit');
            Route::match(['put', 'patch'], '/institutions/{institution}', [InstitutionController::class, 'update'])->name('institutions.update');
            Route::delete('/institutions/{institution}', [InstitutionController::class, 'destroy'])->middleware(RequireRecentFactor::class)->name('institutions.destroy');
        });

        Route::get('/assessments', [AssessmentController::class, 'index'])->name('assessments.index');
        Route::middleware('can:assessments.write')->group(function () {
            Route::get('/assessments/create', [AssessmentController::class, 'create'])->name('assessments.create');
            Route::post('/assessments', [AssessmentController::class, 'store'])->name('assessments.store');
            Route::get('/assessments/{assessment}/edit', [AssessmentController::class, 'edit'])->name('assessments.edit');
            Route::match(['put', 'patch'], '/assessments/{assessment}', [AssessmentController::class, 'update'])->name('assessments.update');
            Route::post('/assessments/{assessment}/results', [AssessmentController::class, 'saveResults'])->name('assessments.results');
        });
        Route::get('/assessments/{assessment}', [AssessmentController::class, 'show'])->name('assessments.show');
        Route::delete('/assessments/{assessment}', [AssessmentController::class, 'destroy'])->middleware(['can:assessments.delete', RequireRecentFactor::class])->name('assessments.destroy');

        Route::get('/evidence', [EvidenceController::class, 'index'])->name('evidence.index');
        Route::middleware('can:evidence.upload')->group(function () {
            Route::get('/evidence/create', [EvidenceController::class, 'create'])->name('evidence.create');
            Route::post('/evidence', [EvidenceController::class, 'store'])->name('evidence.store');
        });
        Route::get('/evidence/{evidence}/download', [EvidenceController::class, 'download'])->middleware(['can:evidence.download', RequireRecentFactor::class])->name('evidence.download');
        Route::post('/evidence/{evidence}/review', [EvidenceController::class, 'review'])->middleware(['can:evidence.review,evidence', RequireRecentFactor::class])->name('evidence.review');
        Route::delete('/evidence/{evidence}', [EvidenceController::class, 'destroy'])->middleware(['can:evidence.delete', RequireRecentFactor::class])->name('evidence.destroy');

        Route::get('/remediation', [RemediationController::class, 'index'])->name('remediation.index');
        Route::get('/remediation/{remediation}', [RemediationController::class, 'show'])->name('remediation.show');
        Route::middleware(RequireRecentFactor::class)->group(function () {
            Route::post('/remediation/{remediation}/plan', [RemediationController::class, 'plan'])->middleware('can:remediation.manage')->name('remediation.plan');
            Route::post('/remediation/{remediation}/start', [RemediationController::class, 'start'])->middleware('can:remediation.work')->name('remediation.start');
            Route::post('/remediation/{remediation}/submit', [RemediationController::class, 'submit'])->middleware('can:remediation.work')->name('remediation.submit');
            Route::post('/remediation/{remediation}/verify', [RemediationController::class, 'verify'])->middleware('can:remediation.verify')->name('remediation.verify');
            Route::post('/remediation/{remediation}/reopen', [RemediationController::class, 'reopen'])->middleware('can:remediation.manage')->name('remediation.reopen');
        });

        Route::get('/reports/analytics/{institution?}', [AnalyticsController::class, 'index'])->name('reports.analytics');
        Route::get('/reports/analytics/{institution}/print', [AnalyticsController::class, 'print'])->middleware(['can:reports.export', RequireRecentFactor::class])->name('reports.analytics.print');
        Route::get('/reports/analytics/{institution}/csv', [AnalyticsController::class, 'csv'])->middleware(['can:reports.export', RequireRecentFactor::class])->name('reports.analytics.csv');

        Route::get('/reports/monitoring/{institution?}', [MonitoringController::class, 'index'])->name('reports.monitoring');

        Route::get('/reports/{assessment}', [ReportController::class, 'summary'])->name('reports.summary');
        Route::get('/reports/{assessment}/csv', [ReportController::class, 'csv'])->middleware(['can:reports.export', RequireRecentFactor::class])->name('reports.csv');
    });
});

Route::get('/up', fn () => response()->json(['status' => 'ok']));
