<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evidence', function (Blueprint $table) {
            // Existing bytes are not trusted retroactively.
            $table->string('scan_status', 24)->default('legacy');
            $table->timestamp('scanned_at')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->unsignedBigInteger('byte_size')->nullable();
            $table->string('content_type', 40)->nullable();
            $table->unsignedInteger('version_number')->default(1);
            $table->unsignedBigInteger('previous_evidence_id')->nullable()->unique();
            $table->timestamp('retain_until')->nullable();
            $table->boolean('retention_hold')->default(false);
            $table->timestamp('retired_at')->nullable();
            $table->unsignedBigInteger('retired_by')->nullable();
            $table->timestamp('purge_requested_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->index(['scan_status', 'retired_at']);
        });

        // Prevent cascade deletion of evidence history, including legacy/purged metadata.
        $guards = [
            'evidence' => '1 = 1',
            'assessments' => 'EXISTS (SELECT 1 FROM evidence WHERE assessment_id = OLD.id)',
            'institutions' => 'EXISTS (SELECT 1 FROM evidence JOIN assessments ON evidence.assessment_id = assessments.id WHERE assessments.institution_id = OLD.id)',
        ];
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER retain_evidence_no_replace BEFORE INSERT ON evidence WHEN EXISTS (SELECT 1 FROM evidence WHERE id = NEW.id) BEGIN SELECT RAISE(ABORT, 'Evidence history must be retained'); END");
        }
        foreach ($guards as $table => $condition) {
            $name = 'retain_'.$table.'_history';
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE DELETE ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'Evidence history must be retained'); END");
            } else {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE DELETE ON {$table} FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Evidence history must be retained'; END IF; END");
            }
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS retain_evidence_no_replace');
        foreach (['evidence', 'assessments', 'institutions'] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS retain_{$table}_history");
        }
        Schema::table('evidence', function (Blueprint $table) {
            $table->dropUnique(['previous_evidence_id']);
            $table->dropIndex(['scan_status', 'retired_at']);
            $table->dropColumn(['scan_status', 'scanned_at', 'sha256', 'byte_size', 'content_type', 'version_number',
                'previous_evidence_id', 'retain_until', 'retention_hold', 'retired_at', 'retired_by',
                'purge_requested_at', 'purged_at']);
        });
    }
};
