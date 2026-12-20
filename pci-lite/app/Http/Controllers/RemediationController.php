<?php

namespace App\Http\Controllers;

use App\Models\RemediationTask;
use App\Services\ComplianceScoringService;
use App\Services\RemediationWorkflow;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class RemediationController extends Controller
{
    public function index(Request $request, ComplianceScoringService $scoring)
    {
        $filters = $request->validate([
            'severity' => ['nullable', 'in:Unclassified,Low,Medium,High,Critical'],
            'state' => ['nullable', 'in:Open,In progress,Pending verification,Closed,Needs reassessment'],
            'overdue' => ['nullable', 'in:1'], 'mine' => ['nullable', 'in:1'],
        ]);
        $items = RemediationTask::visibleTo($request->user())->with(['assessment.institution', 'control', 'evidence'])->get()
            ->map(fn ($task) => ['task' => $task, 'state' => $task->effectiveStatus($scoring),
                'overdue' => $task->effectiveStatus($scoring) !== 'Closed' && $task->due_on?->lt(today()) === true]);
        $active = $items->where('state', '!=', 'Closed');
        $filtered = $items->filter(fn ($row) =>
            (empty($filters['severity']) || $row['task']->severity() === $filters['severity'])
            && (empty($filters['state']) || $row['state'] === $filters['state'])
            && (empty($filters['overdue']) || $row['overdue'])
            && (empty($filters['mine']) || (int) $row['task']->assignee_id === (int) $request->user()->id))
            ->sortByDesc(fn ($row) => [
                $row['state'] !== 'Closed', $row['overdue'], $row['task']->riskScore() === null,
                $row['task']->riskScore() ?? 0,
            ])->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $tasks = new LengthAwarePaginator($filtered->forPage($page, 20)->values(), $filtered->count(), 20, $page,
            ['path' => $request->url(), 'query' => $filters]);

        return view('remediation.index', [
            'tasks' => $tasks, 'filters' => $filters, 'openCount' => $active->count(),
            'overdueCount' => $active->where('overdue', true)->count(),
            'highCount' => $active->filter(fn ($row) => in_array($row['task']->severity(), ['High', 'Critical'], true))->count(),
            'unclassifiedCount' => $active->filter(fn ($row) => $row['task']->riskScore() === null)->count(),
        ]);
    }

    public function show(Request $request, RemediationTask $remediation, RemediationWorkflow $workflow, ComplianceScoringService $scoring)
    {
        $remediation->load(['assessment.institution', 'control', 'events', 'evidence']);
        $members = $request->user()->can('remediation.manage') ? $workflow->assignable($remediation->assessment) : collect();
        $eligible = $remediation->assessment->evidence()->where('pci_control_id', $remediation->pci_control_id)->get()
            ->filter(fn ($item) => $scoring->evidenceEligible($item) && $item->id > $remediation->evidence_floor_id && $item->created_at->gte($remediation->opened_at)
                && $item->reviewed_at->gte($remediation->opened_at));
        return view('remediation.show', ['task' => $remediation, 'members' => $members, 'eligible' => $eligible,
            'state' => $remediation->effectiveStatus($scoring)]);
    }

    private function apply(Request $request, RemediationTask $task, string $event, array $rules = [])
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'assessment_id' => ['prohibited'], 'pci_control_id' => ['prohibited'], 'status' => ['prohibited'],
            'verified_by' => ['prohibited'], 'submitted_by' => ['prohibited'], 'created_by' => ['prohibited'],
            'evidence_digest' => ['prohibited'], 'risk_score' => ['prohibited'], 'severity' => ['prohibited'],
            ...$rules,
        ]);
        app(RemediationWorkflow::class)->transition($request, $task, $event, $data);
        return redirect()->route('remediation.show', $task)->with('success', 'Remediation updated.');
    }

    public function plan(Request $request, RemediationTask $remediation)
    {
        return $this->apply($request, $remediation, 'plan_updated', [
            'assignee_id' => ['required', 'integer', 'min:1'],
            'likelihood' => ['required', 'integer', 'between:1,5'], 'impact' => ['required', 'integer', 'between:1,5'],
            'risk_rationale' => ['required', 'string', 'max:1000'], 'action' => ['required', 'string', 'max:1000'],
            'due_on' => ['required', 'date_format:Y-m-d'],
        ]);
    }

    public function start(Request $request, RemediationTask $remediation)
    {
        return $this->apply($request, $remediation, 'started');
    }

    public function submit(Request $request, RemediationTask $remediation)
    {
        return $this->apply($request, $remediation, 'submitted', [
            'evidence_id' => ['required', 'integer', 'min:1'], 'note' => ['required', 'string', 'max:1000'],
        ]);
    }

    public function verify(Request $request, RemediationTask $remediation)
    {
        $request->validate(['decision' => ['required', 'in:approve,reject']]);
        return $this->apply($request, $remediation, $request->input('decision') === 'approve' ? 'closed' : 'rejected',
            ['note' => ['required', 'string', 'max:1000']]);
    }

    public function reopen(Request $request, RemediationTask $remediation)
    {
        return $this->apply($request, $remediation, 'reopened', ['note' => ['required', 'string', 'max:1000']]);
    }
}
