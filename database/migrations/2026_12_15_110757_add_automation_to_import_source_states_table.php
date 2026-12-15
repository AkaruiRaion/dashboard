<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_source_states', function (Blueprint $table): void {
            $table->boolean('enabled')->nullable();
            $table->unsignedSmallInteger('interval_minutes')->nullable();
        });
        Schema::create('import_source_actions', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 32);
            $table->unsignedBigInteger('actor_id');
            $table->string('action', 16);
            $table->uuid('job_uuid')->nullable();
            $table->json('previous_settings')->nullable();
            $table->json('new_settings')->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_source_actions');
        Schema::table('import_source_states', function (Blueprint $table): void {
            $table->dropColumn(['enabled', 'interval_minutes']);
        });
    }
};
