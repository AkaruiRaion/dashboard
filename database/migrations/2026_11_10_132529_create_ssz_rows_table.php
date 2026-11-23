<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ssz_rows', function (Blueprint $table): void {
            $table->string('id', 80)->primary();
            $table->date('report_date')->index();
            $table->string('unit');
            $table->string('canonical_unit')->index();
            $table->boolean('is_total');
            $table->string('sheet');
            $table->unsignedInteger('row_number');
            $table->decimal('plan', 16, 4)->nullable();
            $table->decimal('fact', 16, 4)->nullable();
            $table->json('source_row');
        });

        Schema::create('ssz_archives', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->json('metadata');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ssz_archives');
        Schema::dropIfExists('ssz_rows');
    }
};
