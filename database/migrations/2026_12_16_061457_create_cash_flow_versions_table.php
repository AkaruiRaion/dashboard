<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_flow_versions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('revision')->unique();
            $table->uuid('previous_revision')->nullable();
            $table->unsignedSmallInteger('year');
            $table->string('kind', 16);
            $table->unsignedTinyInteger('month')->nullable();
            $table->date('balance_date')->nullable();
            $table->json('previous')->nullable();
            $table->timestamp('created_at');
            $table->index(['year', 'kind', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_flow_versions');
    }
};
