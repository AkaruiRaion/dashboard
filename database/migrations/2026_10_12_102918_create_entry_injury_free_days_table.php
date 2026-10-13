<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_injury_free_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('report_id')->unique()->constrained('data_entry_reports')->cascadeOnDelete();
            $table->unsignedInteger('days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_injury_free_days');
    }
};
