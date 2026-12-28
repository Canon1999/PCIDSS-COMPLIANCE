<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            // Historical actor/target IDs are retained without user cascade.
            $table->unsignedBigInteger('requested_by');
            $table->unsignedBigInteger('requester_auth_version');
            $table->unsignedBigInteger('target_user_id')->nullable();
            $table->string('target_email', 255);
            $table->string('action', 24);
            $table->string('requested_role', 32)->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('pending_key', 64)->nullable()->unique();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['institution_id', 'status', 'id'], 'access_request_institution_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_change_requests');
    }
};
