<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_repair_versions', function (Blueprint $table): void {
            $table->string('source_key');
            $table->unsignedBigInteger('revision');
            $table->json('previous');
            $table->timestamp('recorded_at');
            $table->primary(['source_key', 'revision']);
            $table->foreign('source_key')->references('source_key')->on('equipment_repair_archive');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_repair_versions');
    }
};
