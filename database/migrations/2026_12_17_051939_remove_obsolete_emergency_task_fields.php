<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('emergency_tasks')
            ->whereIn('source_key', [
                'prototype:az:115', 'prototype:az:116', 'prototype:az:117', 'prototype:az:138', 'prototype:az:139',
                'prototype:az:140', 'prototype:az:141', 'prototype:az:142', 'prototype:az:143',
            ])
            ->whereNull('registration_report_id')
            ->whereNull('author_id')
            ->whereNull('import_file')
            ->where('journal_revision', 0)
            ->whereNotIn('id', DB::table('entry_emergency_updates')->whereNotNull('task_id')->select('task_id'))
            ->delete();

        Schema::table('emergency_tasks', function (Blueprint $table): void {
            $table->dropColumn(['source', 'provided_division', 'object']);
        });
    }

    public function down(): void
    {
        Schema::table('emergency_tasks', function (Blueprint $table): void {
            $table->text('source')->nullable();
            $table->string('provided_division')->nullable();
            $table->string('object')->nullable();
        });
    }
};
