<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ssz_import_runs', function (Blueprint $table): void {
            $table->foreignId('register_import_run_id')->nullable()->unique()->constrained('register_import_runs')->nullOnDelete();
        });
        Schema::table('ssz_import_sheets', function (Blueprint $table): void {
            $table->unsignedInteger('sheet_index')->nullable();
            $table->unique(['run_id', 'sheet_index']);
        });
    }

    public function down(): void
    {
        Schema::table('ssz_import_sheets', function (Blueprint $table): void {
            $table->dropUnique(['run_id', 'sheet_index']);
            $table->dropColumn('sheet_index');
        });
        Schema::table('ssz_import_runs', function (Blueprint $table): void {
            $table->dropForeign(['register_import_run_id']);
            $table->dropUnique(['register_import_run_id']);
            $table->dropColumn('register_import_run_id');
        });
    }
};
