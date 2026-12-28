<?php

namespace Tests\Feature;

use App\Auth\Permission;
use App\Auth\Role;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\RemediationTask;
use App\Models\User;
use App\Services\ComplianceScoringService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RemediationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $createGap = true): array
    {
        Storage::fake('local');
        $bank = Institution::create(['name' => 'Synthetic institution', 'institution_type' => 'Bank']);
        $admin = User::factory()->create(['role' => 'administrator']);
        $worker = User::factory()->create(['role' => 'assessor']);
        $reviewer = User::factory()->create(['role' => 'reviewer']);
        foreach ([$admin, $worker, $reviewer] as $user) {
            $user->institutions()->attach($bank->id);
        }
        $this->actingAsVerified($admin)->post(route('assessments.store'), [
            'institution_id' => $bank->id, 'title' => 'Synthetic review', 'assessment_date' => '2026-12-20', 'status' => 'Draft',
        ])->assertRedirect();
        $assessment = Assessment::firstOrFail();
        $control = $assessment->catalog()->firstOrFail();
        if ($createGap) {
            $this->gap($assessment, $control->id);
        }
        return [$assessment, $control, $admin, $worker, $reviewer, RemediationTask::first()];
    }

    private function gap(Assessment $assessment, int $id): void
    {
        $this->postJson(route('assessments.results', $assessment), [
            'revision' => $assessment->fresh()->result_revision, 'statuses' => [$id => 'Non-compliant'],
            'notes' => [$id => 'Synthetic gap'], 'remediation_owner' => [$id => 'Security team'],
            'remediation_action' => [$id => 'Implement control and retest'],
            'remediation_due_on' => [$id => '2027-01-20'],
        ])->assertRedirect();
    }

    private function plan(RemediationTask $task, User $assignee, array $override = [])
    {
        return $this->postJson(route('remediation.plan', $task), array_replace([
            'revision' => $task->fresh()->revision, 'assignee_id' => $assignee->id,
            'likelihood' => 4, 'impact' => 5, 'risk_rationale' => 'Synthetic high exposure',
            'action' => 'Implement and retest', 'due_on' => '2027-01-20',
        ], $override));
    }

    private function action(RemediationTask $task, string $route, array $extra = [])
    {
        return $this->postJson(route('remediation.'.$route, $task), array_replace([
            'revision' => $task->fresh()->revision,
        ], $extra));
    }

    private function evidence(Assessment $a, int $id, User $uploader, User $reviewer): Evidence
    {
        $item = Evidence::create(['assessment_id' => $a->id, 'pci_control_id' => $id, 'title' => 'Synthetic retest',
            'file_name' => 'retest.txt', 'file_path' => 'evidence/risk-'.uniqid().'.enc', 'evidence_type' => 'Document']);
        $item->forceFill(['uploaded_by' => $uploader->id])->save();
        $this->sealEvidence($item, 'Synthetic remediation proof');
        $item->forceFill(['validated' => true, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();
        return $item;
    }

    private function submitted(): array
    {
        [$a, $c, $admin, $worker, $reviewer, $task] = $this->fixture();
        $this->plan($task, $worker)->assertRedirect();
        $this->actingAsVerified($worker);
        $this->action($task, 'start')->assertRedirect();
        $item = $this->evidence($a, $c->id, $worker, $reviewer);
        $this->action($task, 'submit', ['evidence_id' => $item->id, 'note' => 'Work and retest documented'])->assertRedirect();
        return [$a, $c, $admin, $worker, $reviewer, $task, $item];
    }

    private function close(RemediationTask $task)
    {
        return $this->action($task, 'verify', ['decision' => 'approve', 'note' => 'Independent retest confirmed']);
    }

    public function test_remediation_permission_matrix_matches_separation_of_duties(): void
    {
        $expected = [
            'administrator' => [true, true, true],
            'assessor' => [false, true, false],
            'reviewer' => [false, false, true],
            'viewer' => [false, false, false],
        ];
        foreach ($expected as $role => $grants) {
            foreach ([Permission::ManageRemediation, Permission::WorkRemediation, Permission::VerifyRemediation] as $i => $permission) {
                $this->assertSame($grants[$i], Role::permits($role, $permission), $role.' / '.$permission->value);
            }
        }
    }

    public function test_reviewer_cannot_plan_work_or_reopen_and_foreign_reviewer_cannot_verify(): void
    {
        [$a, , , $worker, $reviewer, $task] = $this->submitted();
        $this->actingAsVerified($reviewer);
        $this->plan($task, $worker)->assertForbidden();
        $this->action($task, 'start')->assertForbidden();
        $this->action($task, 'submit', ['evidence_id' => $task->fresh()->evidence_id, 'note' => 'Synthetic'])->assertForbidden();
        $this->action($task, 'reopen', ['note' => 'Synthetic'])->assertForbidden();

        $outsider = User::factory()->create(['role' => 'reviewer']);
        $this->actingAsVerified($outsider);
        $this->close($task)->assertNotFound();
        $this->assertSame('Pending verification', $task->fresh()->status);
        $this->actingAsVerified($reviewer);
        $this->close($task)->assertRedirect();
    }

    public function test_gap_automatically_creates_one_unclassified_task_and_audits(): void
    {
        [$a, $c, $admin, , , $task] = $this->fixture();
        $this->assertSame('Open', $task->status);
        $this->assertNull($task->riskScore());
        $this->assertSame('Unclassified', $task->severity());
        $this->assertNull($task->assignee_id);
        $this->gap($a, $c->id);
        $this->assertDatabaseCount('remediation_tasks', 1);
        $this->assertDatabaseHas('remediation_events', ['remediation_task_id' => $task->id, 'event' => 'opened', 'actor_id' => $admin->id]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'remediation.opened', 'resource_id' => $task->id]);
        $this->assertDatabaseCount('remediation_events', 1);
    }

    public function test_risk_is_server_derived_and_plan_mirrors_assessment(): void
    {
        [$a, $c, , $worker, , $task] = $this->fixture();
        $this->plan($task, $worker, ['likelihood' => 6])->assertUnprocessable();
        $this->plan($task, $worker, ['severity' => 'Low'])->assertUnprocessable();
        $this->plan($task, $worker)->assertRedirect();
        $task = $task->fresh();
        $this->assertSame(20, $task->riskScore());
        $this->assertSame('Critical', $task->severity());
        $this->assertEquals($worker->id, $task->assignee_id);
        $this->assertDatabaseHas('assessment_results', ['assessment_id' => $a->id, 'pci_control_id' => $c->id, 'remediation_owner' => $worker->name]);
    }

    public function test_foreign_suspended_and_nonworker_assignments_fail(): void
    {
        [$a, , , $worker, $reviewer, $task] = $this->fixture();
        $outsider = User::factory()->create(['role' => 'assessor']);
        $this->plan($task, $outsider)->assertUnprocessable();
        $this->plan($task, $reviewer)->assertUnprocessable();
        $worker->forceFill(['suspended_at' => now()])->save();
        $this->plan($task, $worker)->assertUnprocessable();
        $this->assertNull($task->fresh()->assignee_id);
    }

    public function test_scope_and_permissions_deny_foreign_or_viewer_mutations(): void
    {
        [$a, , , $worker, , $task] = $this->fixture();
        $foreign = User::factory()->create(['role' => 'administrator']);
        $this->actingAsVerified($foreign)->get(route('remediation.index'))->assertOk()->assertViewHas('openCount', 0);
        $this->get(route('remediation.show', $task))->assertNotFound();
        $this->plan($task, $worker)->assertNotFound();
        $viewer = User::factory()->create(['role' => 'viewer']);
        $viewer->institutions()->attach($a->institution_id);
        $this->actingAsVerified($viewer)->get(route('remediation.show', $task))->assertOk();
        $this->plan($task, $worker)->assertForbidden();
        $this->action($task, 'start')->assertForbidden();
        $this->action($task, 'verify', ['decision' => 'approve', 'note' => 'Test'])->assertForbidden();
    }

    public function test_recent_mfa_and_exact_revision_required(): void
    {
        [, , $admin, $worker, , $task] = $this->fixture();
        $this->withSession(['recent_totp_at' => now()->subMinutes(6)->timestamp]);
        $this->plan($task, $worker)->assertForbidden();
        $this->actingAsVerified($admin);
        $this->plan($task, $worker)->assertRedirect();
        $this->plan($task, $worker, ['revision' => 0])->assertStatus(409);
    }

    public function test_only_assigned_worker_can_start_and_submit(): void
    {
        [$a, , $admin, $worker, , $task] = $this->fixture();
        $this->action($task, 'start')->assertForbidden();
        $this->plan($task, $worker)->assertRedirect();
        $this->action($task, 'start')->assertForbidden();
        $this->actingAsVerified($worker);
        $this->action($task, 'submit', ['evidence_id' => 1, 'note' => 'Premature'])->assertStatus(409);
        $this->action($task, 'start')->assertRedirect();
        $this->assertSame('In progress', $task->fresh()->status);
    }

    public function test_old_unreviewed_or_wrong_control_evidence_cannot_be_submitted(): void
    {
        [$a, $c, , $worker, $reviewer] = $this->fixture(false);
        $old = $this->evidence($a, $c->id, $worker, $reviewer);
        $this->gap($a, $c->id);
        $task = RemediationTask::firstOrFail();
        $this->plan($task, $worker)->assertRedirect();
        $this->actingAsVerified($worker);
        $this->action($task, 'start')->assertRedirect();
        $this->action($task, 'submit', ['evidence_id' => $old->id, 'note' => 'Old'])->assertUnprocessable();
        $other = $this->evidence($a, $a->catalog()->where('id','!=',$c->id)->firstOrFail()->id, $worker, $reviewer);
        $this->action($task, 'submit', ['evidence_id' => $other->id, 'note' => 'Wrong'])->assertUnprocessable();
        $pending = $this->evidence($a, $c->id, $worker, $reviewer);
        $pending->forceFill(['scan_status' => 'pending'])->save();
        $this->action($task, 'submit', ['evidence_id' => $pending->id, 'note' => 'Pending'])->assertUnprocessable();
    }

    public function test_creator_cannot_self_verify_and_independent_approval_updates_score(): void
    {
        [$a, $c, $admin, $worker, $reviewer, $task, $item] = $this->submitted();
        $this->actingAsVerified($admin);
        $this->close($task)->assertForbidden();
        $this->actingAsVerified($worker);
        $this->close($task)->assertForbidden();
        $this->actingAsVerified($reviewer);
        $this->close($task)->assertRedirect();
        $this->assertSame('Closed', $task->fresh()->status);
        $this->assertEquals($reviewer->id, $task->fresh()->verified_by);
        $this->assertSame('Compliant', app(ComplianceScoringService::class)->calculate($a->fresh())['rows'][$c->id]['effective']);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'remediation.closed', 'resource_id' => $task->id]);
    }

    public function test_direct_assessment_change_cannot_bypass_verification(): void
    {
        [$a, $c, $admin, , , $task] = $this->submitted();
        $this->actingAsVerified($admin)->postJson(route('assessments.results', $a), [
            'revision' => $a->fresh()->result_revision, 'statuses' => [$c->id => 'Compliant'], 'notes' => [$c->id => 'Bypass'],
        ])->assertStatus(409);
        $this->assertSame('Pending verification', $task->fresh()->status);
    }

    public function test_rejection_returns_work_without_credit_and_requires_new_submission(): void
    {
        [$a, $c, , $worker, $reviewer, $task, $item] = $this->submitted();
        $this->actingAsVerified($reviewer);
        $this->action($task, 'verify', ['decision' => 'reject', 'note' => 'Retest incomplete'])->assertRedirect();
        $this->assertSame('In progress', $task->fresh()->status);
        $this->assertNull($task->fresh()->evidence_id);
        $this->assertSame('Non-compliant', app(ComplianceScoringService::class)->calculate($a->fresh())['rows'][$c->id]['effective']);
        $this->actingAsVerified($worker);
        $this->action($task, 'submit', ['evidence_id' => $item->id, 'note' => 'Additional testing'])->assertRedirect();
    }

    public function test_tampered_evidence_cannot_close_and_retirement_of_closure_evidence_reopens_effective_status(): void
    {
        [$a, $c, , , $reviewer, $task, $item] = $this->submitted();
        $cipher = Storage::disk('local')->get($item->file_path);
        Storage::disk('local')->put($item->file_path, 'tampered');
        $this->actingAsVerified($reviewer);
        $this->close($task)->assertStatus(409);
        $this->assertSame('Pending verification', $task->fresh()->status);
        Storage::disk('local')->put($item->file_path, $cipher);
        $this->close($task)->assertRedirect();
        $item->forceFill(['retired_at' => now()])->save();
        $score = app(ComplianceScoringService::class);
        $this->assertSame('Needs reassessment', $task->fresh()->effectiveStatus($score));
        $this->assertSame('Not assessed', $score->calculate($a->fresh())['rows'][$c->id]['effective']);
    }

    public function test_reopening_preserves_history_and_resets_risk_assignment_and_evidence(): void
    {
        [$a, $c, $admin, , $reviewer, $task] = $this->submitted();
        $this->actingAsVerified($reviewer);
        $this->close($task)->assertRedirect();
        $this->actingAsVerified($admin);
        $this->action($task, 'reopen', ['note' => 'New gap identified'])->assertRedirect();
        $task = $task->fresh();
        $this->assertSame('Open', $task->status);
        $this->assertSame(2, $task->cycle);
        $this->assertNull($task->assignee_id);
        $this->assertNull($task->riskScore());
        $this->assertNull($task->evidence_id);
        $this->assertSame(6, $task->events()->count());
        $this->assertSame('Non-compliant', app(ComplianceScoringService::class)->calculate($a->fresh())['rows'][$c->id]['effective']);
    }

    public function test_overdue_filter_and_parent_delete_guard(): void
    {
        [$a, , , $worker, , $task] = $this->fixture();
        $this->plan($task, $worker, ['due_on' => now()->subDay()->toDateString()])->assertRedirect();
        $this->get(route('remediation.index', ['severity' => 'Critical', 'overdue' => 1]))
            ->assertOk()->assertViewHas('overdueCount', 1)->assertViewHas('tasks', fn ($p) => $p->total() === 1);
        $this->deleteJson(route('assessments.destroy', $a))->assertStatus(409);
        $this->deleteJson(route('institutions.destroy', $a->institution))->assertStatus(409);
        $this->assertDatabaseHas('remediation_tasks', ['id' => $task->id]);
    }

    public function test_task_history_is_append_only(): void
    {
        [, , , , , $task] = $this->fixture();
        $event = $task->events()->firstOrFail();
        $this->expectException(QueryException::class);
        DB::table('remediation_events')->where('id', $event->id)->update(['event' => 'forged']);
    }

    public function test_audit_outage_rolls_back_planning_and_event_history(): void
    {
        [, , , $worker, , $task] = $this->fixture();
        DB::unprepared("CREATE TRIGGER test_remediation_audit_outage BEFORE INSERT ON security_audit_logs BEGIN SELECT RAISE(ABORT, 'Synthetic outage'); END");
        $this->plan($task, $worker)->assertStatus(503);
        $this->assertNull($task->fresh()->assignee_id);
        $this->assertDatabaseCount('remediation_events', 1);
    }
}
