<?php

namespace App\Services;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Institution;
use App\Models\User;

final class ReportingAnalytics
{
    public const HISTORY_LIMIT = 24;

    public function __construct(private ComplianceScoringService $scoring) {}

    public function forInstitution(User $actor, Institution $institution): array
    {
        // Defense in depth: this service must not trust a caller's institution object.
        $scope = Institution::visibleTo($actor)->whereKey($institution->getKey())->firstOrFail();
        $assessments = Assessment::visibleTo($actor)->where('institution_id', $scope->id);
        $records = (clone $assessments)->where('framework_version', PciLiteFrameworkV1::VERSION)
            ->orderByDesc('assessment_date')->orderByDesc('id')->limit(self::HISTORY_LIMIT + 1)->get();
        $truncated = $records->count() > self::HISTORY_LIMIT;
        $records = $records->take(self::HISTORY_LIMIT)->values();
        $latest = $records->first();
        $latestScore = null;
        $history = $records->map(function (Assessment $assessment) use ($latest, &$latestScore) {
            $score = $this->scoring->calculate($assessment);
            if ($assessment->is($latest)) {
                $latestScore = $score;
            }
            $valid = $score['catalog_valid'];
            return [
                'id' => $assessment->id, 'date' => $assessment->assessment_date->toDateString(),
                'title' => $assessment->title, 'framework' => $assessment->framework_version,
                'valid' => $valid, 'readiness' => $valid ? $score['score'] : null,
                'coverage' => $valid ? $score['coverage'] : null,
                'gaps' => $valid ? $score['gaps'] : null, 'unassessed' => $valid ? $score['not_assessed'] : null,
            ];
        })->reverse()->values();

        $risk = ['open' => 0, 'overdue' => 0, 'critical' => 0, 'high' => 0, 'unclassified' => 0,
            'awaiting_verification' => 0, 'needs_reassessment' => 0, 'closed' => 0];
        $evidence = ['total' => 0, 'eligible' => 0, 'awaiting_review' => 0, 'unavailable' => 0, 'retired' => 0];
        if ($latest) {
            foreach ($latest->remediationTasks()->with('evidence')->get() as $task) {
                $state = $task->effectiveStatus($this->scoring);
                if ($state === 'Closed') {
                    $risk['closed']++;
                    continue;
                }
                $risk['open']++;
                $risk['overdue'] += (int) ($task->due_on?->lt(today()) === true);
                $risk['critical'] += (int) ($task->severity() === 'Critical');
                $risk['high'] += (int) ($task->severity() === 'High');
                $risk['unclassified'] += (int) ($task->severity() === 'Unclassified');
                $risk['awaiting_verification'] += (int) ($state === 'Pending verification');
                $risk['needs_reassessment'] += (int) ($state === 'Needs reassessment');
            }
            foreach ($latest->evidence()->cursor() as $item) {
                $evidence['total']++;
                $category = match (true) {
                    $item->retired_at !== null || $item->purged_at !== null => 'retired',
                    $this->scoring->evidenceEligible($item) => 'eligible',
                    $item->available() && $item->reviewed_at === null => 'awaiting_review',
                    default => 'unavailable',
                };
                $evidence[$category]++;
            }
        }

        return [
            'institution' => $scope, 'latest' => $latest, 'latestScore' => $latestScore,
            'history' => $history, 'truncated' => $truncated, 'risk' => $risk, 'evidence' => $evidence,
            'excludedCount' => (clone $assessments)->where(function ($query) {
                $query->whereNull('framework_version')->orWhere('framework_version', '!=', PciLiteFrameworkV1::VERSION);
            })->count(),
            'generatedAt' => now('UTC')->format('Y-m-d H:i:s').' UTC',
        ];
    }
}
