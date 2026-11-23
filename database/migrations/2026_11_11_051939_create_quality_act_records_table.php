<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quality_act_records', function (Blueprint $table): void {
            $table->id();
            $table->string('source_key', 100)->unique();
            $table->string('source_file');
            $table->string('sheet');
            $table->unsignedInteger('source_row');
            $table->date('act_date')->index();
            $table->string('act_number');
            $table->string('unit');
            $table->string('culprit')->nullable();
            $table->string('part');
            $table->string('part_name')->nullable();
            $table->string('product')->nullable();
            $table->unsignedInteger('quantity')->nullable();
            $table->string('deviation_code')->nullable();
            $table->text('cause')->nullable();
            $table->string('operation')->nullable();
        });

        Schema::create('entry_quality_act_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->nullable()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->foreignId('form_version_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->foreignId('record_id')->nullable()->constrained('quality_act_records')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_quality_act_links');
        Schema::dropIfExists('quality_act_records');
    }
};
