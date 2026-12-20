<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institution_user', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('institution_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['user_id', 'institution_id']);
            $table->index('institution_id');
        });
        // Fail closed: existing users get no implicit institution memberships.
    }

    public function down(): void
    {
        Schema::dropIfExists('institution_user');
    }
};
