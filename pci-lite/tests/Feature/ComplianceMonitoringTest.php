<?php

namespace Tests\Feature;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\RemediationTask;
use App\Models\User;
use App\Services\ComplianceScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ComplianceMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private function bank(string $name = 'Synthetic institution'): Institution
    {
        Storage::fake('local');
        return Institution::create(['name' => $name, 'institution_type' => 'Bank']);
    }

    private function assessment(Institution $bank, string $date, string $status = 'Draft'): Assessment
    {
        $a = new Assessment(['institution_id' => $bank->id, 'title' => 'Synthetic review', 'assessment_date' => $date, 'status' => $status]);
        $a->framework_version = PciLiteFrameworkV1::VERSION;
        $a->save();
        return $a;
    }

    private function user(Institution $bank, string $role): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->institutions()->attach($bank->id);
        return $user;
    }

    private function reviewed(Assessment $a, int $control, User $uploader, User $reviewer): Evidence
    {
        $item = Evidence::create(['assessment_id' => $a->id, 'pci_control_id' => $control, 'title' => 'Synthetic proof',
            'file_name' => 'private-proof.txt', 'file_path' => 'evidence/monitor-'.uniqid().'.enc', 'evidence_type' => 'Document']);
        $item->forceFill(['uploaded_by' => $uploader->id])->save();
        $this->sealEvidence($item, 'Synthetic confidential proof');
        $item->forceFill(['validated' => true, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()])->save();
        return $item;
    }

    private function task(Assessment $a, int $control, string $status = 'Open'): RemediationTask
    {
        $task = new RemediationTask;
        $task->forceFill(['assessment_id' => $a->id, 'pci_control_id' => $control, 'status' => $status,
            'likelihood' => 5, 'impact' => 4, 'due_on' => now('UTC')->subDay()->toDateString(), 'opened_at' => now()])->save();
        return $task;
    }

    private function active(Institution $bank, string $kind)
    {
        return DB::table('monitoring_alerts')->where('institution_id', $bank->id)->where('kind', $kind)->whereNull('resolved_at');
    }

    private function scan(): void
    {
        $this->artisan('pci-lite:monitor')->assertSuccessful();
    }

    public function test_monitor_creates_audited_alert_once_and_updates_last_scan(): void
    {
        $bank = $this->bank();
        $this->scan();
        $id = $this->active($bank, 'assessment_missing')->value('id');
        $this->assertNotNull($id);
        $this->scan();
        $this->assertSame($id, $this->active($bank, 'assessment_missing')->value('id'));
        $this->assertDatabaseCount('monitoring_alerts', 1);
        $this->assertDatabaseHas('monitoring_status', ['institution_id' => $bank->id]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'monitoring.alert_raised', 'institution_id' => $bank->id,
            'resource_type' => 'monitoring_alert', 'resource_id' => $id]);
        $this->assertSame(1, DB::table('security_audit_logs')->where('event', 'monitoring.alert_raised')->count());
        $this->assertSame(2, DB::table('security_audit_logs')->where('event', 'monitoring.completed')->count());
    }

    public function test_reassessment_schedule_requires_effective_completed_assessment_not_draft_or_future(): void
    {
        $bank = $this->bank();
        $assessor = $this->user($bank, 'assessor');
        $date = now('UTC')->subDays(350)->toDateString();
        $a = $this->assessment($bank, $date, 'Completed');
        foreach ($a->catalog()->pluck('id') as $control) {
            $a->results()->make(['pci_control_id' => $control, 'status' => 'Non-compliant', 'notes' => 'Synthetic rationale',
                'remediation_owner' => 'Team', 'remediation_action' => 'Fix', 'remediation_due_on' => now('UTC')->addMonth()->toDateString()])
                ->forceFill(['assessed_by' => $assessor->id, 'assessed_at' => now()])->save();
        }
        $this->assessment($bank, now('UTC')->toDateString());
        $this->assessment($bank, now('UTC')->addDay()->toDateString(), 'Completed');
        $this->scan();
        $alert = $this->active($bank, 'assessment_review_due')->first();
        $this->assertNotNull($alert);
        $this->assertSame('warning', $alert->severity);
        $this->assertSame(now('UTC')->addDays(15)->toDateString(), $alert->due_on);
        $this->assertFalse($this->active($bank, 'assessment_missing')->exists());
        $a->update(['assessment_date' => now('UTC')->subDays(366)->toDateString()]);
        $this->scan();
        $this->assertSame('high', $this->active($bank, 'assessment_review_due')->value('severity'));
        $this->assertSame($alert->id, $this->active($bank, 'assessment_review_due')->value('id'));
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'monitoring.alert_changed', 'resource_id' => $alert->id]);
    }

    public function test_evidence_review_and_retention_deadlines_are_distinct_and_do_not_purge_or_change_credit(): void
    {
        $bank = $this->bank();
        $a = $this->assessment($bank, now('UTC')->toDateString());
        $uploader = $this->user($bank, 'assessor');
        $reviewer = $this->user($bank, 'reviewer');
        $control = $a->catalog()->firstOrFail()->id;
        $item = $this->reviewed($a, $control, $uploader, $reviewer);
        $item->forceFill(['reviewed_at' => now('UTC')->subDays(181), 'retain_until' => now('UTC')->addDays(10)])->save();
        $a->results()->make(['pci_control_id' => $control, 'status' => 'Compliant', 'notes' => 'Synthetic rationale'])
            ->forceFill(['assessed_by' => $uploader->id, 'assessed_at' => now()])->save();
        $before = app(ComplianceScoringService::class)->calculate($a)['score'];
        $this->scan();
        $this->assertSame('high', $this->active($bank, 'evidence_review_due')->value('severity'));
        $this->assertSame('warning', $this->active($bank, 'retention_review_due')->value('severity'));
        $this->assertSame($before, app(ComplianceScoringService::class)->calculate($a->fresh())['score']);
        $this->assertNull($item->fresh()->purged_at);
        $this->assertNull($item->fresh()->retired_at);
        Storage::disk('local')->assertExists($item->file_path);
        $item->forceFill(['retention_hold' => true])->save();
        $this->scan();
        $this->assertFalse($this->active($bank, 'retention_review_due')->exists());
        $this->assertTrue($this->active($bank, 'evidence_review_due')->exists());
    }

    public function test_lost_evidence_flags_reassessment_and_reconciles_when_replacement_available(): void
    {
        $bank = $this->bank();
        $a = $this->assessment($bank, now('UTC')->toDateString());
        $uploader = $this->user($bank, 'assessor');
        $reviewer = $this->user($bank, 'reviewer');
        $control = $a->catalog()->firstOrFail()->id;
        $item = $this->reviewed($a, $control, $uploader, $reviewer);
        $result = $a->results()->make(['pci_control_id' => $control, 'status' => 'Compliant', 'notes' => 'Synthetic rationale']);
        $result->forceFill(['assessed_by' => $uploader->id, 'assessed_at' => now()])->save();
        $this->scan();
        $this->assertFalse($this->active($bank, 'checkpoint_reassessment')->exists());
        $item->forceFill(['scan_status' => 'integrity_failed'])->save();
        $this->scan();
        $alert = $this->active($bank, 'checkpoint_reassessment')->first();
        $this->assertSame($result->id, $alert->source_id);
        $this->assertSame('high', $this->active($bank, 'evidence_unavailable')->value('severity'));
        $this->assertSame('Compliant', $result->fresh()->status); // automation does not overwrite decisions
        $this->reviewed($a, $control, $uploader, $reviewer);
        $this->scan();
        $this->assertFalse($this->active($bank, 'checkpoint_reassessment')->exists());
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'monitoring.alert_resolved', 'resource_id' => $alert->id]);
    }

    public function test_risk_escalation_overdue_resolution_reopening_and_invalid_closure(): void
    {
        $bank = $this->bank();
        $a = $this->assessment($bank, now('UTC')->toDateString());
        $controls = $a->catalog()->limit(2)->pluck('id');
        $task = $this->task($a, $controls[0]);
        $closed = $this->task($a, $controls[1], 'Closed'); // missing closure evidence
        $this->scan();
        $this->assertSame(2, $this->active($bank, 'remediation_overdue')->count());
        $this->assertSame(2, $this->active($bank, 'risk_escalation')->count());
        $this->assertSame($closed->id, $this->active($bank, 'closure_reassessment')->value('source_id'));
        $alert = $this->active($bank, 'remediation_overdue')->where('source_id', $task->id)->first();
        $this->assertSame('critical', $alert->severity);
        $task->forceFill(['due_on' => now('UTC')->toDateString(), 'likelihood' => 1])->save();
        $this->scan();
        $this->assertFalse($this->active($bank, 'remediation_overdue')->where('source_id', $task->id)->exists());
        $this->assertFalse($this->active($bank, 'risk_escalation')->where('source_id', $task->id)->exists());
        $task->forceFill(['due_on' => now('UTC')->subDay()->toDateString()])->save();
        $this->scan();
        $this->assertSame($alert->id, $this->active($bank, 'remediation_overdue')->where('source_id', $task->id)->value('id'));
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'monitoring.alert_reopened', 'resource_id' => $alert->id]);
    }

    public function test_monitoring_is_membership_scoped_and_requires_verified_session(): void
    {
        $bank = $this->bank('Visible bank');
        $foreign = $this->bank('Foreign bank');
        $viewer = $this->user($bank, 'viewer');
        $this->scan();
        $this->getJson(route('reports.monitoring', $bank))->assertUnauthorized();
        $this->actingAsVerified($viewer)->get(route('reports.monitoring'))->assertOk()->assertSee('Visible bank')->assertDontSee('Foreign bank');
        $response = $this->get(route('reports.monitoring', $bank))->assertOk()->assertViewHas('alerts', fn ($page) =>
            $page->total() === 1 && (int) $page->items()[0]->institution_id === $bank->id);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->get(route('reports.monitoring', $foreign))->assertNotFound();
        $viewer->institutions()->detach($bank->id);
        $this->get(route('reports.monitoring', $bank))->assertNotFound();
    }

    public function test_stale_and_missing_monitor_heartbeat_are_not_green(): void
    {
        $bank = $this->bank();
        $viewer = $this->user($bank, 'viewer');
        $this->actingAsVerified($viewer)->get(route('reports.monitoring', $bank))->assertOk()->assertViewHas('stale', true);
        $this->scan();
        $this->get(route('reports.monitoring', $bank))->assertOk()->assertViewHas('stale', false);
        DB::table('monitoring_status')->where('institution_id', $bank->id)->update(['last_success_at' => now('UTC')->subHours(37)]);
        $this->get(route('reports.monitoring', $bank))->assertOk()->assertViewHas('stale', true);
    }

    public function test_failed_scan_rolls_back_alert_resolution_and_heartbeat_but_other_institutions_continue(): void
    {
        $bank = $this->bank();
        $other = $this->bank('Other synthetic institution');
        $a = $this->assessment($bank, now('UTC')->toDateString());
        $task = $this->task($a, $a->catalog()->firstOrFail()->id);
        $this->scan();
        $old = now('UTC')->subDays(2)->format('Y-m-d H:i:s');
        DB::table('monitoring_status')->where('institution_id', $bank->id)->update(['last_success_at' => $old]);
        $task->forceFill(['due_on' => now('UTC')->addDay()->toDateString()])->save();
        DB::unprepared("CREATE TRIGGER monitoring_test_failure BEFORE INSERT ON security_audit_logs WHEN NEW.event = 'monitoring.completed' AND NEW.institution_id = ".$bank->id." BEGIN SELECT RAISE(ABORT, 'Synthetic outage'); END");
        $this->artisan('pci-lite:monitor')->assertExitCode(1);
        $this->assertTrue($this->active($bank, 'remediation_overdue')->exists());
        $this->assertSame($old, DB::table('monitoring_status')->where('institution_id', $bank->id)->value('last_success_at'));
        $this->assertNotNull(DB::table('monitoring_status')->where('institution_id', $bank->id)->value('last_failure_at'));
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'monitoring.failed', 'institution_id' => $bank->id]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'monitoring.completed', 'institution_id' => $other->id]);
    }

    public function test_catalog_corruption_is_flagged_and_not_a_valid_decision(): void
    {
        $bank = $this->bank();
        $a = $this->assessment($bank, now('UTC')->toDateString());
        $a->catalog()->firstOrFail()->update(['title' => 'Synthetic invalid title']);
        $this->scan();
        $this->assertSame('critical', $this->active($bank, 'catalog_invalid')->value('severity'));
    }
}
