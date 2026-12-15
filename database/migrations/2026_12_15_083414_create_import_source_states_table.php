<?php

declare(strict_types=1);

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
        Schema::create('import_source_states', function (Blueprint $table): void {
            $table->string('source', 32)->primary();
            $table->uuid('check_job_uuid')->nullable();
            $table->dateTime('last_queued_at')->nullable();
            $table->dateTime('last_checked_at')->nullable();
            $table->dateTime('last_received_at')->nullable();
            $table->dateTime('last_synchronized_at')->nullable();
            $table->char('observation', 64)->nullable();
            $table->dateTime('observed_at')->nullable();
            $table->char('last_sha256', 64)->nullable();
            $table->json('run_ids')->nullable();
            $table->string('diagnostic', 32)->nullable();
        });
        Schema::table('register_import_runs', function (Blueprint $table): void {
            $table->char('source_version', 64)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('register_import_runs', function (Blueprint $table): void {
            $table->dropIndex(['source_version']);
            $table->dropColumn('source_version');
        });
        Schema::dropIfExists('import_source_states');
    }
};
