<?php

namespace App\Http\Controllers;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Institution;
use App\Models\PciControl;
use App\Services\ComplianceScoringService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request, ComplianceScoringService $scoring)
    {
        $assessments = Assessment::visibleTo($request->user())->with(['institution', 'results'])->latest()->get();
        $scores = $assessments->mapWithKeys(fn ($assessment) => [
            $assessment->id => $scoring->calculate($assessment),
        ]);
        $modern = $scores->filter(fn ($score) => ! $score['legacy']);
        $scored = $modern->whereNotNull('score');
        $average = $scored->isEmpty() ? null : (int) floor($scored->avg('score'));
        $gaps = $modern->sum('gaps');

        return view('dashboard', [
            'institutions' => Institution::visibleTo($request->user())->count(),
            'controls' => PciControl::where('framework_version', PciLiteFrameworkV1::VERSION)->count(),
            'assessments' => $assessments,
            'scores' => $scores,
            'average' => $average,
            'gaps' => $gaps,
            'unassessed' => $modern->sum('not_assessed'),
            'legacyCount' => $scores->where('legacy', true)->count(),
        ]);
    }
}
