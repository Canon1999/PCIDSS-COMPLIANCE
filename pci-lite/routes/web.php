<?php

use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\InstitutionController;
use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::resource('institutions', InstitutionController::class)->except(['show']);
    Route::resource('assessments', AssessmentController::class);
    Route::post('/assessments/{assessment}/results', [AssessmentController::class, 'saveResults'])->name('assessments.results');
    Route::resource('evidence', EvidenceController::class)->except(['show', 'edit', 'update']);
    Route::get('/reports/{assessment}', [ReportController::class, 'summary'])->name('reports.summary');
    Route::get('/reports/{assessment}/csv', [ReportController::class, 'csv'])->name('reports.csv');
});

Route::get('/up', fn () => response()->json(['status' => 'ok']));
