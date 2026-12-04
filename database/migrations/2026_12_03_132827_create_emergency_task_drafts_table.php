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
        Schema::create('emergency_task_drafts', function (Blueprint $table): void {
            $table->foreignId('division_id')->constrained()->cascadeOnDelete();
            $table->date('report_date');
            $table->uuid('revision');
            $table->json('tasks');
            $table->primary(['division_id', 'report_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('emergency_task_drafts');
    }
};
