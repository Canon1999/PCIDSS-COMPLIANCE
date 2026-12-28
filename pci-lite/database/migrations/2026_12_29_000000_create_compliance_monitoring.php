<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitoring_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id');
            $table->string('severity', 16);
            $table->date('due_on')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->uuid('last_seen_run');
            $table->timestamp('resolved_at')->nullable();
            $table->unique(['institution_id', 'kind', 'source_type', 'source_id'], 'monitoring_alert_key');
            $table->index(['institution_id', 'resolved_at', 'severity'], 'monitoring_active_lookup');
        });

        Schema::create('monitoring_status', function (Blueprint $table) {
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->primary('institution_id');
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitoring_status');
        Schema::dropIfExists('monitoring_alerts');
    }
};
