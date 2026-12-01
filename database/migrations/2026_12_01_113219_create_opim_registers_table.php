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
        $archive = json_decode(file_get_contents(database_path('seeders/opim-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        Schema::create('opim_registers', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->string('name');
            $table->string('source');
            $table->date('as_of');
            $table->json('fields');
            $table->json('positions');
            $table->unsignedInteger('revision')->default(1);
        });
        foreach ($archive as $index => $sheet) {
            DB::table('opim_registers')->insert(['id' => $index + 1, 'name' => $sheet['name'], 'source' => $sheet['source'],
                'as_of' => $sheet['asOf'], 'fields' => json_encode($sheet['fields'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'positions' => json_encode($sheet['rows'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }
        Schema::table('divisions', function (Blueprint $table): void {
            $table->boolean('opim_entry')->default(false);
            $table->boolean('opim_import')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('divisions', function (Blueprint $table): void {
            $table->dropColumn(['opim_entry', 'opim_import']);
        });
        Schema::dropIfExists('opim_registers');
    }
};
