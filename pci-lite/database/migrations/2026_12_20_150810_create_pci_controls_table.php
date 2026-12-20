<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pci_controls', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('requirement_number');
            $table->string('control_code');
            $table->string('title');
            $table->text('description');
            $table->string('category');
            $table->timestamps();
            $table->unique(['control_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pci_controls');
    }
};
