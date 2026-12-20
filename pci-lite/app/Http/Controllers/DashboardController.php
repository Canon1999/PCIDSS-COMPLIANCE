<?php

namespace App\Http\Controllers;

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
        $average = $scores->isEmpty() ? 0 : (int) round($scores->avg('score'));
        $gaps = $scores->sum('gaps');

        return view('dashboard', [
            'institutions' => Institution::visibleTo($request->user())->count(),
            'controls' => PciControl::count(),
            'assessments' => $assessments,
            'scores' => $scores,
            'average' => $average,
            'gaps' => $gaps,
        ]);
    }
}
