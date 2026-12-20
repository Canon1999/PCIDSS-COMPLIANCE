<?php

namespace App\Services;

use App\Models\Assessment;

class ComplianceScoringService
{
    public const STATUSES = [
        'Compliant',
        'Partially compliant',
        'Non-compliant',
        'Not applicable',
        'Not assessed',
    ];

    public function calculate(Assessment $assessment): array
    {
        $results = $assessment->results()->with('control')->get();
        $applicable = $results->whereNotIn('status', ['Not applicable', 'Not assessed']);
        $total = $applicable->count();
        $points = $applicable->sum(fn ($result) => match ($result->status) {
            'Compliant' => 1,
            'Partially compliant' => 0.5,
            default => 0,
        });

        $score = $total === 0 ? 0 : (int) round(($points / $total) * 100);

        return [
            'score' => $score,
            'compliant' => $applicable->where('status', 'Compliant')->count(),
            'partial' => $applicable->where('status', 'Partially compliant')->count(),
            'non_compliant' => $applicable->where('status', 'Non-compliant')->count(),
            'not_applicable' => $results->where('status', 'Not applicable')->count(),
            'not_assessed' => $results->where('status', 'Not assessed')->count(),
            'gaps' => $applicable->whereIn('status', ['Partially compliant', 'Non-compliant'])->count(),
            'applicable' => $total,
        ];
    }
}
