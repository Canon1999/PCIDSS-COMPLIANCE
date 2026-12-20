<?php

namespace App\Services;

use App\Auth\Permission;
use App\Auth\Role;
use App\Models\Assessment;
use App\Models\AssessmentResult;
use App\Models\Evidence;
use App\Models\RemediationTask;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RemediationWorkflow
{
    public const GAPS = ['Partially compliant', 'Non-compliant'];

    public function record(Request $request, RemediationTask $task, string $event, ?string $from, ?string $note = null): void
    {
        DB::table('remediation_events')->insert([
            'remediation_task_id' => $task->id, 'actor_id' => $request->user()->id,
            'assignee_id' => $task->assignee_id, 'cycle' => $task->cycle, 'event' => $event,
            'from_status' => $from, 'to_status' => $task->status, 'likelihood' => $task->likelihood,
            'impact' => $task->impact, 'due_on' => $task->due_on?->toDateString(),
            'evidence_id' => $task->evidence_id, 'note' => $note, 'occurred_at' => now(),
            'action' => $task->action, 'risk_rationale' => $task->risk_rationale, 'owner_label' => $task->owner_label,
        ]);
        app(SecurityAuditLog::class)->web($request, 'remediation.'.$event, resourceType: 'remediation',
            resourceId: $task->id, institutionId: $task->assessment->institution_id, httpStatus: 302);
    }

    private function resetCycle(RemediationTask $task, AssessmentResult $result): void
    {
        $task->forceFill(['status' => 'Open', 'cycle' => $task->cycle + 1,
            'revision' => $task->revision + 1, 'opened_at' => now(), 'assignee_id' => null,
            'evidence_floor_id' => $task->assessment->evidence()->where('pci_control_id', $task->pci_control_id)->max('id') ?? 0,
            'likelihood' => null, 'impact' => null, 'risk_rationale' => null,
            'action' => $result->remediation_action, 'owner_label' => $result->remediation_owner,
            'due_on' => $result->remediation_due_on, 'submitted_by' => null, 'submitted_at' => null,
            'evidence_id' => null, 'evidence_digest' => null, 'verified_by' => null, 'verified_at' => null,
            'verification_note' => null])->save();
    }

    // Called within Phase 7's parent-assessment transaction and lock.
    public function checkDecision(Assessment $assessment, int $id, array $fields): void
    {
        $task = $assessment->remediationTasks()->where('pci_control_id', $id)->lockForUpdate()->first();
        if (! $task) {
            return;
        }
        $old = $assessment->results()->where('pci_control_id', $id)->firstOrFail();
        $gap = in_array($fields['status'], self::GAPS, true);
        if ($task->status === 'Closed' && $gap) {
            return; // A newly reported gap opens a new cycle.
        }
        // No assessment form may bypass independent closure, reopen a closed task as N/A,
        // or edit a submitted remediation decision during verification.
        if ($task->status === 'Closed' || $task->status === 'Pending verification') {
            abort_unless($old->status === $fields['status'] && $old->notes === $fields['notes']
                && $old->remediation_owner === $fields['remediation_owner']
                && $old->remediation_action === $fields['remediation_action']
                && $old->remediation_due_on?->toDateString() === $fields['remediation_due_on'],
                409, 'Use the remediation workflow for this checkpoint.');
            return;
        }
        abort_unless($gap, 409, 'Close this remediation through independent verification.');
        abort_unless($task->owner_label === $fields['remediation_owner'] && $task->action === $fields['remediation_action']
            && $task->due_on?->toDateString() === $fields['remediation_due_on'], 409, 'Update the plan from the remediation register.');
    }

    public function syncGap(Request $request, Assessment $assessment, AssessmentResult $result): void
    {
        if (! in_array($result->status, self::GAPS, true)) {
            return;
        }
        $task = $assessment->remediationTasks()->where('pci_control_id', $result->pci_control_id)->lockForUpdate()->first();
        if (! $task) {
            $task = new RemediationTask;
            $task->forceFill(['assessment_id' => $assessment->id, 'pci_control_id' => $result->pci_control_id,
                'status' => 'Open', 'cycle' => 1, 'revision' => 0, 'created_by' => $request->user()->id,
                'action' => $result->remediation_action, 'owner_label' => $result->remediation_owner,
                'due_on' => $result->remediation_due_on, 'opened_at' => now(),
                'evidence_floor_id' => $assessment->evidence()->where('pci_control_id', $result->pci_control_id)->max('id') ?? 0])->save();
            $this->record($request, $task, 'opened', null);
        } elseif ($task->status === 'Closed') {
            $this->resetCycle($task, $result);
            $this->record($request, $task, 'reopened', 'Closed', 'New gap recorded.');
        }
    }

    public function assignable(Assessment $assessment)
    {
        return $assessment->institution->members()->whereNull('suspended_at')
            ->whereIn('role', ['administrator', 'assessor'])->orderBy('name')->get(['users.id', 'users.name']);
    }

    private function eligibleEvidence(RemediationTask $task, int $id, ComplianceScoringService $scoring): Evidence
    {
        $item = Evidence::whereKey($id)->where('assessment_id', $task->assessment_id)
            ->where('pci_control_id', $task->pci_control_id)->lockForUpdate()->first();
        abort_unless($item && $scoring->evidenceEligible($item) && $item->id > $task->evidence_floor_id
            && $item->created_at->gte($task->opened_at) && $item->reviewed_at->gte($task->opened_at),
            422, 'Use clean independently reviewed evidence for this checkpoint and remediation cycle.');
        return $item;
    }

    public function transition(Request $request, RemediationTask $bound, string $event, array $data): void
    {
        DB::transaction(function () use ($request, $bound, $event, $data) {
            $actor = $request->user();
            // All mutation paths lock assessment first, then task, then evidence.
            $assessment = Assessment::visibleTo($actor)->whereKey($bound->assessment_id)->lockForUpdate()->firstOrFail();
            $task = RemediationTask::where('assessment_id', $assessment->id)->whereKey($bound->id)->lockForUpdate()->firstOrFail();
            $result = $assessment->results()->where('pci_control_id', $task->pci_control_id)->lockForUpdate()->firstOrFail();
            $scoring = app(ComplianceScoringService::class);
            abort_unless($scoring->catalogValid($assessment), 503, 'Assessment catalog unavailable.');
            abort_unless((int) $data['revision'] === $task->revision, 409, 'Task changed; reload before retrying.');
            $from = $task->status;
            $note = $data['note'] ?? null;
            switch ($event) {
                case 'plan_updated':
                    abort_unless(Role::permits($actor->role, Permission::ManageRemediation), 403);
                    abort_unless(in_array($from, ['Open', 'In progress'], true), 409, 'Only active work can be replanned.');
                    $assignee = $this->assignable($assessment)->firstWhere('id', (int) $data['assignee_id']);
                    if (! $assignee) {
                        throw ValidationException::withMessages(['assignee_id' => 'Select an active eligible member of this institution.']);
                    }
                    if ((int) $task->assignee_id !== (int) $assignee->id) {
                        $task->status = 'Open';
                    }
                    $task->forceFill(['assignee_id' => $assignee->id, 'likelihood' => $data['likelihood'],
                        'impact' => $data['impact'], 'risk_rationale' => $data['risk_rationale'],
                        'action' => $data['action'], 'owner_label' => mb_substr($assignee->name, 0, 120), 'due_on' => $data['due_on']]);
                    $result->update(['remediation_owner' => $task->owner_label, 'remediation_action' => $task->action,
                        'remediation_due_on' => $task->due_on]);
                    break;
                case 'started':
                case 'submitted':
                    abort_unless(Role::permits($actor->role, Permission::WorkRemediation) && (int) $task->assignee_id === (int) $actor->id, 403);
                    abort_unless($task->riskScore() !== null && $task->due_on && trim((string) $task->action) !== '', 409, 'Assign and assess risk first.');
                    if ($event === 'started') {
                        abort_unless($from === 'Open', 409);
                        $task->status = 'In progress';
                    } else {
                        abort_unless($from === 'In progress', 409);
                        $item = $this->eligibleEvidence($task, (int) $data['evidence_id'], $scoring);
                        app(EvidenceVault::class)->read($item);
                        $task->forceFill(['status' => 'Pending verification', 'submitted_by' => $actor->id,
                            'submitted_at' => now(), 'evidence_id' => $item->id, 'evidence_digest' => $item->sha256,
                            'verification_note' => null]);
                    }
                    break;
                case 'closed':
                case 'rejected':
                    abort_unless(Role::permits($actor->role, Permission::VerifyRemediation), 403);
                    abort_unless($from === 'Pending verification', 409);
                    // Original creator, any assigned worker in this cycle, submitter and evidence uploader cannot verify.
                    abort_if(in_array((int) $actor->id, [(int) $task->created_by, (int) $task->assignee_id, (int) $task->submitted_by], true)
                        || $task->events()->where('cycle', $task->cycle)->where('assignee_id', $actor->id)->exists()
                        || $task->events()->where('cycle', $task->cycle)->where('event', 'reopened')->where('actor_id', $actor->id)->exists(), 403, 'Independent verifier required.');
                    if ($event === 'rejected') {
                        $task->forceFill(['status' => 'In progress', 'verification_note' => $note,
                            'submitted_by' => null, 'submitted_at' => null, 'evidence_id' => null, 'evidence_digest' => null]);
                    } else {
                        $item = $this->eligibleEvidence($task, (int) $task->evidence_id, $scoring);
                        abort_if((int) $item->uploaded_by === (int) $actor->id, 403, 'Independent verifier required.');
                        abort_unless(hash_equals((string) $task->evidence_digest, (string) $item->sha256), 409, 'Evidence changed; reject and resubmit.');
                        app(EvidenceVault::class)->read($item);
                        $task->forceFill(['status' => 'Closed', 'verified_by' => $actor->id,
                            'verified_at' => now(), 'verification_note' => $note]);
                        $result->forceFill(['status' => 'Compliant', 'notes' => $note, 'assessed_by' => $actor->id,
                            'assessed_at' => now(), 'remediation_owner' => null, 'remediation_action' => null,
                            'remediation_due_on' => null])->save();
                    }
                    break;
                case 'reopened':
                    abort_unless(Role::permits($actor->role, Permission::ManageRemediation), 403);
                    abort_unless($from === 'Closed', 409);
                    $result->forceFill(['status' => 'Non-compliant', 'notes' => $note,
                        'assessed_by' => $actor->id, 'assessed_at' => now(),
                        'remediation_owner' => $task->owner_label, 'remediation_action' => $task->action,
                        'remediation_due_on' => $task->due_on])->save();
                    $this->resetCycle($task, $result);
                    // resetCycle already advanced revision.
                    $assessment->result_revision++;
                    $assessment->status = 'In progress';
                    $assessment->save();
                    $this->record($request, $task, $event, $from, $note);
                    return;
                default:
                    abort(422, 'Unknown action.');
            }
            $task->revision++;
            $task->save();
            // Result edits invalidate stale assessment forms as well.
            $assessment->result_revision++;
            $assessment->status = 'In progress';
            $assessment->save();
            $this->record($request, $task, $event, $from, $note);
        });
    }
}
