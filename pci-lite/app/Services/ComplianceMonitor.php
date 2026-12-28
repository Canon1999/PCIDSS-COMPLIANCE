<?php

namespace App\Services;

use App\Compliance\PciLiteFrameworkV1;
use App\Models\Assessment;
use App\Models\Evidence;
use App\Models\Institution;
use App\Models\RemediationTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Trusted server-side job. It writes alert metadata only, never changes decisions,
 * evidence bytes, retention holds, risk assignments or institution permissions.
 */
final class ComplianceMonitor
{
    public const LABELS = [
        'assessment_missing' => 'No effectively completed v1 assessment',
        'assessment_review_due' => 'Institution reassessment due',
        'catalog_invalid' => 'Assessment catalog invalid',
        'checkpoint_reassessment' => 'Reported decision needs reassessment',
        'evidence_review_due' => 'Evidence freshness review due',
        'evidence_review_pending' => 'Evidence awaits independent review',
        'evidence_unavailable' => 'Evidence unavailable or quarantined',
        'retention_review_due' => 'Retention deadline review (not purge permission)',
        'remediation_overdue' => 'Overdue remediation',
        'risk_escalation' => 'High or critical active risk',
        'closure_reassessment' => 'Remediation closure needs reassessment',
    ];

    public function __construct(private ComplianceScoringService $scoring, private SecurityAuditLog $audit) {}

    // Per-institution transactions prevent a partial scan from clearing alerts.
    public function run(): array
    {
        $result = ['succeeded' => 0, 'failed' => 0];
        Institution::query()->select('id')->chunkById(100, function ($institutions) use (&$result) {
            foreach ($institutions as $institution) {
                try {
                    $this->scan($institution->id);
                    $result['succeeded']++;
                } catch (Throwable) {
                    $result['failed']++;
                    // Never echo SQL, filenames, payloads or exception text.
                    Log::error('PCI-Lite institution monitoring failed.');
                    try {
                        DB::transaction(function () use ($institution) {
                            Institution::query()->whereKey($institution->id)->lockForUpdate()->firstOrFail();
                            $this->audit->console('monitoring.failed', institutionId: $institution->id,
                                outcome: 'failure', reason: 'scan_failed', resourceType: 'institution', resourceId: $institution->id);
                            DB::table('monitoring_status')->updateOrInsert(['institution_id' => $institution->id],
                                ['last_failure_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')]);
                        });
                    } catch (Throwable) {
                        Log::critical('PCI-Lite monitoring failure could not be audited.');
                    }
                }
            }
        });
        return $result;
    }

    private function days(string $key, int $fallback, int $maximum): int
    {
        return max(1, min($maximum, (int) config('monitoring.'.$key, $fallback)));
    }

    private function scan(int $id): void
    {
        DB::transaction(function () use ($id) {
            // Serialize scans for the same tenant even if invoked outside scheduler.
            Institution::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            $date = $now->toDateString();
            $timestamp = $now->format('Y-m-d H:i:s');
            $window = $now->addDays($this->days('warning_days', 30, 90))->toDateString();
            $run = (string) Str::uuid();
            $flag = fn (string $kind, string $type, int $source, string $severity, ?string $due = null) =>
                $this->touch($id, $kind, $type, $source, $severity, $due, $run, $timestamp);

            $assessments = Assessment::where('institution_id', $id)
                ->where('framework_version', PciLiteFrameworkV1::VERSION);
            // A draft or a future-dated record cannot postpone a reassessment.
            $completed = (clone $assessments)->whereDate('assessment_date', '<=', $date)->where('status', 'Completed')
                ->orderByDesc('assessment_date')->orderByDesc('id')->first();
            if (! $completed || ! $this->scoring->calculate($completed)['complete']) {
                $flag('assessment_missing', 'institution', $id, 'high');
            } else {
                $due = $completed->assessment_date->copy()->addDays($this->days('reassessment_days', 365, 3650))->toDateString();
                if ($due <= $window) {
                    $flag('assessment_review_due', 'institution', $id, $due <= $date ? 'high' : 'warning', $due);
                }
            }

            // Effective statuses are authoritative; not a new scoring engine.
            $assessments->chunkById(50, function ($items) use ($flag) {
                foreach ($items as $assessment) {
                    $score = $this->scoring->calculate($assessment);
                    if (! $score['catalog_valid']) {
                        $flag('catalog_invalid', 'assessment', $assessment->id, 'critical');
                        continue;
                    }
                    foreach ($score['rows'] as $row) {
                        if ($row['result'] && in_array($row['reported'], ['Compliant', 'Not applicable'], true)
                            && $row['effective'] === 'Not assessed') {
                            $flag('checkpoint_reassessment', 'assessment_result', $row['result']->id, 'high');
                        }
                    }
                }
            });

            // Review age and retention are deliberately separate policies.
            Evidence::whereHas('assessment', fn ($q) => $q->where('institution_id', $id))
                ->whereNull('purged_at')->chunkById(200, function ($items) use ($flag, $date, $window) {
                    foreach ($items as $item) {
                        if (! $item->retention_hold && $item->retain_until !== null) {
                            $due = $item->retain_until->toDateString();
                            if ($due <= $window) {
                                $flag('retention_review_due', 'evidence', $item->id, 'warning', $due);
                            }
                        }
                        if ($item->retired_at !== null) {
                            continue;
                        }
                        if ($this->scoring->evidenceEligible($item)) {
                            $due = $item->reviewed_at->copy()->addDays($this->days('evidence_review_days', 180, 3650))->toDateString();
                            if ($due <= $window) {
                                $flag('evidence_review_due', 'evidence', $item->id, $due <= $date ? 'high' : 'warning', $due);
                            }
                        } elseif ($item->available()) {
                            $flag('evidence_review_pending', 'evidence', $item->id, 'warning');
                        } else {
                            $severity = in_array($item->scan_status, ['blocked', 'integrity_failed', 'error'], true) ? 'high' : 'warning';
                            $flag('evidence_unavailable', 'evidence', $item->id, $severity);
                        }
                    }
                });

            RemediationTask::whereHas('assessment', fn ($q) => $q->where('institution_id', $id))
                ->with('evidence')->chunkById(200, function ($tasks) use ($date, $flag) {
                    foreach ($tasks as $task) {
                        $state = $task->effectiveStatus($this->scoring);
                        if ($state === 'Closed') {
                            continue;
                        }
                        $critical = $task->severity() === 'Critical';
                        if ($critical || $task->severity() === 'High') {
                            $flag('risk_escalation', 'remediation', $task->id, $critical ? 'critical' : 'high');
                        }
                        if ($task->due_on !== null && $task->due_on->toDateString() < $date) {
                            $flag('remediation_overdue', 'remediation', $task->id, $critical ? 'critical' : 'high', $task->due_on->toDateString());
                        }
                        if ($state === 'Needs reassessment') {
                            $flag('closure_reassessment', 'remediation', $task->id, 'high');
                        }
                    }
                });

            // Resolve only after all checks succeeded, never when a scan failed.
            DB::table('monitoring_alerts')->where('institution_id', $id)->whereNull('resolved_at')
                ->where('last_seen_run', '!=', $run)->chunkById(200, function ($alerts) use ($id, $timestamp) {
                    foreach ($alerts as $alert) {
                        DB::table('monitoring_alerts')->where('id', $alert->id)->update(['resolved_at' => $timestamp]);
                        $this->audit->console('monitoring.alert_resolved', institutionId: $id,
                            reason: $alert->kind, resourceType: 'monitoring_alert', resourceId: $alert->id);
                    }
                });
            DB::table('monitoring_status')->updateOrInsert(['institution_id' => $id], ['last_success_at' => $timestamp, 'last_failure_at' => null]);
            $this->audit->console('monitoring.completed', institutionId: $id, resourceType: 'institution', resourceId: $id);
        });
    }

    private function touch(int $institution, string $kind, string $type, int $source,
        string $severity, ?string $due, string $run, string $timestamp): void
    {
        $key = ['institution_id' => $institution, 'kind' => $kind, 'source_type' => $type, 'source_id' => $source];
        $existing = DB::table('monitoring_alerts')->where($key)->first();
        $values = ['severity' => $severity, 'due_on' => $due, 'last_seen_at' => $timestamp, 'last_seen_run' => $run, 'resolved_at' => null];
        if (! $existing) {
            $alertId = DB::table('monitoring_alerts')->insertGetId([...$key, ...$values, 'first_seen_at' => $timestamp]);
            $event = 'monitoring.alert_raised';
        } else {
            $alertId = $existing->id;
            $event = null;
            if ($existing->resolved_at !== null) {
                $values['first_seen_at'] = $timestamp;
                $event = 'monitoring.alert_reopened';
            } elseif ($existing->severity !== $severity || $existing->due_on !== $due) {
                $event = 'monitoring.alert_changed';
            }
            DB::table('monitoring_alerts')->where('id', $alertId)->update($values);
        }
        if ($event !== null) {
            $this->audit->console($event, institutionId: $institution, reason: $kind,
                resourceType: 'monitoring_alert', resourceId: $alertId);
        }
    }
}
