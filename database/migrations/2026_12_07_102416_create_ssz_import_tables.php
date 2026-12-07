<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssz_import_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('source_file');
            $table->foreignId('operator_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('operator_name');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
        });
        Schema::create('ssz_import_sheets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('ssz_import_runs');
            $table->date('report_date')->nullable();
            $table->string('sheet');
            $table->string('status', 16);
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('row_count')->default(0);
            $table->unsignedBigInteger('register_revision')->nullable();
        });
        Schema::table('ssz_rows', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1);
        });
        Schema::create('ssz_row_corrections', function (Blueprint $table): void {
            $table->id();
            $table->string('ssz_row_id', 80);
            $table->foreign('ssz_row_id')->references('id')->on('ssz_rows');
            $table->unsignedInteger('revision');
            $table->unique(['ssz_row_id', 'revision']);
            $table->string('field');
            $table->text('previous_value')->nullable();
            $table->text('value')->nullable();
            $table->foreignId('operator_id')->nullable()->constrained('moonshine_users')->nullOnDelete();
            $table->string('operator_name');
            $table->timestamp('published_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ssz_row_corrections');
        Schema::table('ssz_rows', fn (Blueprint $table) => $table->dropColumn('revision'));
        Schema::dropIfExists('ssz_import_sheets');
        Schema::dropIfExists('ssz_import_runs');
    }
};
