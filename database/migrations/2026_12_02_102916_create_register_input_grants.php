<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engine_register', function (Blueprint $table): void {
            $table->string('import_file')->nullable();
            $table->unsignedInteger('import_revision')->nullable();
        });
        Schema::create('register_input_revisions', function (Blueprint $table): void {
            $table->string('dataset', 32)->primary();
            $table->unsignedBigInteger('revision')->default(0);
        });
        foreach (['ssz', 'emergency', 'equipment', 'map'] as $dataset) {
            DB::table('register_input_revisions')->insert(['dataset' => $dataset]);
        }
        Schema::create('register_input_grants', function (Blueprint $table): void {
            $table->foreignId('division_id')->constrained()->cascadeOnDelete();
            $table->string('dataset', 32);
            $table->primary(['division_id', 'dataset']);
        });
    }

    public function down(): void
    {
        Schema::table('engine_register', function (Blueprint $table): void {
            $table->dropColumn(['import_file', 'import_revision']);
        });
        Schema::dropIfExists('register_input_grants');
        Schema::dropIfExists('register_input_revisions');
    }
};
