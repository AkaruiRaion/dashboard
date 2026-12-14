<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('register_import_runs', function (Blueprint $table): void {
            $table->uuid('operation_id')->nullable()->unique();
            $table->uuid('job_uuid')->nullable()->unique();
            $table->string('input_path')->nullable()->index();
            $table->dateTime('queued_at')->nullable();
            $table->dateTime('activity_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedInteger('row_count')->nullable();
            $table->index(['finished_at', 'activity_at']);
        });
    }

    public function down(): void
    {
        Schema::table('register_import_runs', function (Blueprint $table): void {
            $table->dropUnique(['operation_id']);
            $table->dropUnique(['job_uuid']);
            $table->dropIndex(['input_path']);
            $table->dropIndex(['finished_at', 'activity_at']);
            $table->dropColumn(['operation_id', 'job_uuid', 'input_path', 'queued_at', 'activity_at', 'attempts', 'row_count']);
        });
    }
};
