<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Audit protection requires SQLite or MySQL/MariaDB.');
        }

        Schema::create('security_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('occurred_at', 6);
            $table->string('event', 64);
            $table->string('outcome', 16);
            $table->string('reason', 32)->nullable();
            $table->string('origin', 8);
            $table->uuid('request_id');
            // No cascading foreign keys: historical attribution survives deletion.
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_role', 32)->nullable();
            $table->unsignedBigInteger('operator_uid')->nullable();
            $table->string('source_ip', 45)->nullable();
            $table->string('route_name', 64)->nullable();
            $table->string('http_method', 8)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('institution_id')->nullable();
            $table->string('resource_type', 32)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->unsignedBigInteger('subject_user_id')->nullable();
            $table->string('previous_role', 32)->nullable();
            $table->string('new_role', 32)->nullable();
            $table->string('account_fingerprint', 64)->nullable();
            $table->index(['occurred_at', 'id']);
            $table->index(['event', 'occurred_at']);
            $table->index(['institution_id', 'occurred_at']);
        });

        if ($driver === 'sqlite') {
            // REPLACE can bypass delete triggers when recursive triggers are disabled.
            DB::unprepared("CREATE TRIGGER security_audit_no_replace BEFORE INSERT ON security_audit_logs WHEN EXISTS (SELECT 1 FROM security_audit_logs WHERE id = NEW.id) BEGIN SELECT RAISE(ABORT, 'Audit log is append-only'); END");
        }

        foreach (['UPDATE', 'DELETE'] as $operation) {
            $name = 'security_audit_no_'.strtolower($operation);
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON security_audit_logs BEGIN SELECT RAISE(ABORT, 'Audit log is append-only'); END");
            } else {
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$operation} ON security_audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Audit log is append-only'");
            }
        }
    }

    public function down(): void
    {
        // Migration rollback is a privileged destructive operation, not a retention policy.
        DB::unprepared('DROP TRIGGER IF EXISTS security_audit_no_replace');
        DB::unprepared('DROP TRIGGER IF EXISTS security_audit_no_update');
        DB::unprepared('DROP TRIGGER IF EXISTS security_audit_no_delete');
        Schema::dropIfExists('security_audit_logs');
    }
};
