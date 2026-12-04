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
        Schema::create('entry_fan_facts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->nullable()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->foreignId('form_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('release_key', 270)->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->unique(['form_version_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('entry_fan_facts');
    }
};
