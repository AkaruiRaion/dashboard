<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_safety_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->nullable()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->foreignId('form_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->string('historical_source')->nullable()->unique();
            $table->string('historical_division')->nullable();
            $table->foreignId('historical_division_id')->nullable()->constrained('divisions')->nullOnDelete();
            $table->text('source_note')->nullable();
            $table->string('event_number')->nullable();
            $table->date('event_date')->nullable();
            $table->text('description')->nullable();
            $table->string('severity')->nullable();
            $table->string('equipment')->nullable();
            $table->text('causes')->nullable();
            $table->text('measures')->nullable();
            $table->string('document_number')->nullable();
            $table->date('document_date')->nullable();
            $table->string('document_form')->nullable();
            $table->string('source_label')->nullable();
            $table->index(['report_id', 'position']);
            $table->unique(['form_version_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_safety_events');
    }
};
