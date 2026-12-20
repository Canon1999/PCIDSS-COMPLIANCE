<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable();
            $table->unsignedBigInteger('auth_version')->default(1);
            $table->text('mfa_secret')->nullable();
            $table->unsignedBigInteger('mfa_last_step')->nullable();
            $table->string('mfa_activation_hash', 64)->nullable();
            $table->timestamp('mfa_activation_expires_at')->nullable();
        });
        Schema::create('mfa_recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->unique(['user_id', 'code_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mfa_recovery_codes');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspended_at', 'auth_version', 'mfa_secret', 'mfa_last_step', 'mfa_activation_hash', 'mfa_activation_expires_at']);
        });
    }
};
