<?php

use App\Http\Controllers\AssessmentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EvidenceController;
use App\Http\Controllers\InstitutionController;
use App\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', [DashboardController::class, 'index']);

Route::resource('institutions', InstitutionController::class);

Route::resource('assessments', AssessmentController::class);

Route::post('/assessments/{assessment}/run', [AssessmentController::class, 'run'])->name('assessments.run');

Route::resource('evidence', EvidenceController::class);

Route::get('/reports/{assessment}', [ReportController::class, 'summary'])->name('report.summary');
Route::get('/reports/{assessment}/pdf', [ReportController::class, 'pdf'])->name('report.pdf');

Route::get('/up', function () {
    return response()->json(['status' => 'ok']);
});
