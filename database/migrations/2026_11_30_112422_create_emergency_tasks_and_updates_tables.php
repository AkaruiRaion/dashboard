<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emergency_tasks', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 100);
            $table->date('issue_date')->index();
            $table->string('recipient');
            $table->foreignId('division_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('owner')->nullable();
            $table->string('summary');
            $table->text('description');
            $table->text('reason')->nullable();
            $table->date('due_date')->nullable();
            $table->string('due_text')->nullable();
            $table->string('provided_division')->nullable();
            $table->string('object')->nullable();
            $table->text('source');
            $table->string('initial_state')->default('Нет сведений');
            $table->boolean('preliminary')->default(false);
            $table->json('positions')->nullable();
            $table->string('source_key')->nullable()->unique();
            $table->timestamps();
            $table->unique(['number', 'issue_date']);
        });
        Schema::create('entry_emergency_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->nullable()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->foreignId('form_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('task_id')->nullable()->constrained('emergency_tasks')->restrictOnDelete();
            $table->unsignedInteger('position_number')->nullable();
            $table->string('state')->nullable();
            $table->text('done')->nullable();
            $table->decimal('cumulative', 14, 3)->nullable();
            $table->date('actual_date')->nullable();
            $table->date('expected_date')->nullable();
            $table->text('remaining')->nullable();
            $table->date('new_due_date')->nullable();
            $table->text('due_basis')->nullable();
            $table->text('basis')->nullable();
            $table->index(['report_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_emergency_updates');
        Schema::dropIfExists('emergency_tasks');
    }
};
