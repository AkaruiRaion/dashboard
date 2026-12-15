<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_kpi_registers', function (Blueprint $table): void {
            $table->unsignedSmallInteger('year')->primary();
            $table->string('file');
            $table->string('sheet');
            $table->json('months');
            $table->json('services');
            $table->uuid('revision');
        });
        Schema::table('divisions', function (Blueprint $table): void {
            $table->boolean('service_kpi_import')->default(false);
        });
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $archive = json_decode(file_get_contents(database_path('seeders/service-kpi-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::table('service_kpi_registers')->insert([
            'year' => 2026, 'file' => $archive['file'], 'sheet' => $archive['sheet'],
            'months' => json_encode($archive['months'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'services' => json_encode($archive['services'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'revision' => (string) Str::uuid(),
        ]);
    }

    public function down(): void
    {
        Schema::table('divisions', function (Blueprint $table): void {
            $table->dropColumn('service_kpi_import');
        });
        Schema::dropIfExists('service_kpi_registers');
    }
};
