<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('register_import_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('dataset', 32);
            $table->string('source', 80);
            $table->string('trigger', 12);
            $table->string('filename')->nullable();
            $table->string('filename_search')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->unsignedSmallInteger('report_year')->nullable();
            $table->string('mode', 12)->nullable();
            $table->foreignId('operator_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('operator_name')->nullable();
            $table->dateTime('started_at')->index();
            $table->dateTime('finished_at')->nullable();
            $table->string('status', 12);
            $table->string('stage', 24);
            $table->string('revision', 36)->nullable();
            $table->index(['dataset', 'started_at']);
            $table->index(['source', 'report_year', 'started_at']);
        });

        Schema::create('register_import_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('register_import_runs');
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedTinyInteger('month')->nullable();
            $table->string('item_key')->nullable();
            $table->string('source_key')->nullable();
            $table->string('sheet')->nullable();
            $table->unsignedInteger('row_number')->nullable();
            $table->string('cell', 16)->nullable();
            $table->string('result', 12);
            $table->string('reason', 32)->nullable();
            $table->text('message')->nullable();
            $table->string('history_revision', 36)->nullable();
            $table->index(['run_id', 'result']);
            $table->index(['year', 'month', 'run_id']);
            $table->index(['month', 'run_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('register_import_items');
        Schema::dropIfExists('register_import_runs');
    }
};
