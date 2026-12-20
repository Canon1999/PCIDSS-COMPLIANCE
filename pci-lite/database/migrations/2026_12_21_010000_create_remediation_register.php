<?php

use App\Compliance\PciLiteFrameworkV1;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remediation_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained()->restrictOnDelete();
            $table->foreignId('pci_control_id')->constrained()->restrictOnDelete();
            $table->unique(['assessment_id', 'pci_control_id']);
            $table->string('status', 24)->default('Open');
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedInteger('cycle')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->unsignedTinyInteger('likelihood')->nullable();
            $table->unsignedTinyInteger('impact')->nullable();
            $table->text('risk_rationale')->nullable();
            $table->text('action')->nullable();
            $table->string('owner_label', 120)->nullable();
            $table->date('due_on')->nullable();
            $table->timestamp('opened_at');
            $table->unsignedBigInteger('evidence_floor_id')->default(0);
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('evidence_id')->nullable()->constrained('evidence')->restrictOnDelete();
            $table->string('evidence_digest', 64)->nullable();
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_note')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_on']);
        });
        Schema::create('remediation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('remediation_task_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('assignee_id')->nullable();
            $table->unsignedInteger('cycle');
            $table->string('event', 32);
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->unsignedTinyInteger('likelihood')->nullable();
            $table->unsignedTinyInteger('impact')->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedBigInteger('evidence_id')->nullable();
            $table->text('note')->nullable();
            $table->text('action')->nullable();
            $table->text('risk_rationale')->nullable();
            $table->string('owner_label', 120)->nullable();
            $table->timestamp('occurred_at');
        });

        // Import existing v1 gaps as unclassified/unassigned; never invent risk ratings.
        DB::table('assessment_results')->join('assessments', 'assessments.id', '=', 'assessment_results.assessment_id')
            ->where('assessments.framework_version', PciLiteFrameworkV1::VERSION)
            ->whereIn('assessment_results.status', ['Partially compliant', 'Non-compliant'])
            ->select('assessment_results.*')->orderBy('assessment_results.id')->chunkById(200, function ($results) {
                foreach ($results as $r) {
                    $id = DB::table('remediation_tasks')->insertGetId([
                        'assessment_id' => $r->assessment_id, 'pci_control_id' => $r->pci_control_id,
                        'created_by' => $r->assessed_by, 'action' => $r->remediation_action,
                        'owner_label' => $r->remediation_owner, 'due_on' => $r->remediation_due_on,
                        'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                        'evidence_floor_id' => DB::table('evidence')->where('assessment_id', $r->assessment_id)
                            ->where('pci_control_id', $r->pci_control_id)->max('id') ?? 0,
                    ]);
                    DB::table('remediation_events')->insert(['remediation_task_id' => $id, 'cycle' => 1,
                        'event' => 'imported', 'to_status' => 'Open', 'due_on' => $r->remediation_due_on, 'action' => $r->remediation_action,
                        'owner_label' => $r->remediation_owner, 'occurred_at' => now()]);
                }
            }, 'assessment_results.id', 'id');

        // Preserve task history even if a privileged application query attempts deletion.
        $driver = DB::getDriverName();
        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'remediation_events_no_'.strtolower($operation);
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON remediation_events BEGIN SELECT RAISE(ABORT, 'Remediation history is append-only'); END");
            } else {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON remediation_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Remediation history is append-only'");
            }
        }
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER remediation_events_no_replace BEFORE INSERT ON remediation_events WHEN EXISTS (SELECT 1 FROM remediation_events WHERE id = NEW.id) BEGIN SELECT RAISE(ABORT, 'Remediation history is append-only'); END");
        }
    }

    public function down(): void
    {
        if (DB::table('remediation_tasks')->exists() || DB::table('remediation_events')->exists()) {
            throw new RuntimeException('Remediation history must be retained; rollback refused.');
        }
        foreach (['update', 'delete', 'replace'] as $operation) {
            DB::unprepared("DROP TRIGGER IF EXISTS remediation_events_no_{$operation}");
        }
        Schema::dropIfExists('remediation_events');
        Schema::dropIfExists('remediation_tasks');
    }
};
