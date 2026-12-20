<?php

namespace App\Services;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Evidence;

class ComplianceScoringService
{
    public const STATUSES = ['Compliant', 'Partially compliant', 'Non-compliant', 'Not applicable', 'Not assessed'];

    public function evidenceEligible(Evidence $item): bool
    {
        // Metadata from Phase 6; bytes are reverified when downloaded/reviewed.
        return $item->available() && $item->validated && $item->reviewed_at !== null
            && $item->reviewed_by !== null && (int) $item->reviewed_by !== (int) $item->uploaded_by;
    }

    public function evidenceCounts(Assessment $assessment)
    {
        return $assessment->evidence()->whereNotNull('pci_control_id')->get()
            ->filter(fn (Evidence $item) => $this->evidenceEligible($item))
            ->countBy('pci_control_id');
    }

    public function effective(?AssessmentResult $result, int $eligibleEvidence): string
    {
        $status = $result?->status ?? 'Not assessed';
        if (! in_array($status, self::STATUSES, true)) {
            return 'Not assessed';
        }
        if ($status === 'Not assessed') {
            return $status;
        }
        if ($result->assessed_by === null || $result->assessed_at === null || trim((string) $result->notes) === '') {
            return 'Not assessed';
        }
        if (in_array($status, ['Compliant', 'Not applicable'], true) && $eligibleEvidence === 0) {
            return 'Not assessed';
        }
        if (in_array($status, ['Partially compliant', 'Non-compliant'], true)
            && (trim((string) $result->remediation_owner) === '' || trim((string) $result->remediation_action) === ''
                || $result->remediation_due_on === null)) {
            return 'Not assessed';
        }
        return $status;
    }

    public function catalogValid(Assessment $assessment): bool
    {
        if ($assessment->framework_version !== PciLiteFrameworkV1::VERSION) {
            return false;
        }
        $fields = ['framework_version', 'requirement_number', 'control_code', 'title', 'description', 'category', 'recommendation'];
        $expected = collect(PciLiteFrameworkV1::rows())->map(fn ($r) => \Illuminate\Support\Arr::only($r, $fields))->keyBy('control_code')->sortKeys();
        $actual = $assessment->catalog()->get()->map(fn ($r) => \Illuminate\Support\Arr::only($r->getAttributes(), $fields))->keyBy('control_code')->sortKeys();
        return $expected->count() === PciLiteFrameworkV1::COUNT && $expected->all() == $actual->all();
    }

    public function calculate(Assessment $assessment): array
    {
        $results = $assessment->results()->with('control')->get()->keyBy('pci_control_id');
        if (! $assessment->isVersioned()) {
            // Preserve historical demo figures but never aggregate with v1 readiness.
            $applicable = $results->whereIn('status', ['Compliant', 'Partially compliant', 'Non-compliant']);
            $count = $applicable->count();
            $points = $applicable->sum(fn ($r) => $r->status === 'Compliant' ? 1 : ($r->status === 'Partially compliant' ? 0.5 : 0));

            return [
                'legacy' => true, 'score' => $count ? (int) round(100 * $points / $count) : 0,
                'compliant' => $applicable->where('status', 'Compliant')->count(),
                'partial' => $applicable->where('status', 'Partially compliant')->count(),
                'non_compliant' => $applicable->where('status', 'Non-compliant')->count(),
                'not_applicable' => $results->where('status', 'Not applicable')->count(),
                'not_assessed' => $results->where('status', 'Not assessed')->count(),
                'gaps' => $applicable->whereIn('status', ['Partially compliant', 'Non-compliant'])->count(),
                'applicable' => $count, 'coverage' => null, 'total' => $results->count(),
                'complete' => false, 'catalog_valid' => false, 'requirements' => [], 'rows' => [],
            ];
        }

        $controls = $assessment->catalog()->get();
        $valid = $this->catalogValid($assessment);
        $evidence = $this->evidenceCounts($assessment);
        $tasks = $assessment->remediationTasks()->with('evidence')->get()->keyBy('pci_control_id');
        $rows = $controls->map(function ($control) use ($results, $evidence, $tasks) {
            $result = $results->get($control->id);
            $count = (int) ($evidence->get($control->id) ?? 0);
            $effective = $this->effective($result, $count);
            $task = $tasks->get($control->id);
            if ($task && in_array($effective, ['Compliant', 'Not applicable'], true)
                && ($effective !== 'Compliant' || ! $task->closureValid($this))) {
                $effective = 'Not assessed';
            }
            return ['control' => $control, 'result' => $result, 'task' => $task,
                'reported' => $result?->status ?? 'Not assessed',
                'effective' => $effective, 'evidence' => $count];
        });
        $summarize = function ($subset) {
            $counts = $subset->countBy('effective');
            $total = $subset->count();
            $na = (int) $counts->get('Not applicable', 0);
            $unassessed = (int) $counts->get('Not assessed', 0);
            $compliant = (int) $counts->get('Compliant', 0);
            $partial = (int) $counts->get('Partially compliant', 0);
            $non = (int) $counts->get('Non-compliant', 0);
            $applicable = $total - $na;
            return [
                // Integer floor avoids displaying 100% when anything remains open.
                'score' => $applicable ? (int) floor(100 * ($compliant + 0.5 * $partial) / $applicable) : null,
                'coverage' => $total ? (int) floor(100 * ($total - $unassessed) / $total) : 0,
                'total' => $total, 'applicable' => $applicable, 'compliant' => $compliant,
                'partial' => $partial, 'non_compliant' => $non, 'not_applicable' => $na,
                'not_assessed' => $unassessed, 'gaps' => $partial + $non,
            ];
        };
        $summary = $summarize($rows);
        return [...$summary, 'score' => $valid ? $summary['score'] : null,
            'legacy' => false, 'catalog_valid' => $valid,
            'complete' => $valid && $summary['applicable'] > 0 && $summary['not_assessed'] === 0,
            'requirements' => $rows->groupBy(fn ($r) => $r['control']->requirement_number)->map($summarize),
            'rows' => $rows->keyBy(fn ($r) => $r['control']->id),
            'queue' => $rows->whereIn('effective', ['Not assessed', 'Non-compliant', 'Partially compliant'])
                ->sortBy(fn ($r) => match (true) {
                    $r['result']?->remediation_due_on?->lt(today()) === true => 0,
                    $r['effective'] === 'Non-compliant' => 1,
                    $r['effective'] === 'Not assessed' => 2,
                    default => 3,
                })->values(),
        ];
    }
}
