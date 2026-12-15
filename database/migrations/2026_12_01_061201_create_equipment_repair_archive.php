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
        Schema::create('equipment_repair_archive', function (Blueprint $table): void {
            $table->string('source_key')->primary();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('unit');
            $table->string('unit_label');
            $table->unique(['year', 'month', 'unit']);
            $table->unsignedInteger('park');
            $table->unsignedInteger('plan');
            $table->unsignedInteger('fact')->nullable();
            $table->unsignedInteger('unplanned');
            $table->date('snapshot')->nullable();
            $table->unsignedSmallInteger('source_year')->nullable();
            $table->unsignedInteger('source_row');
            $table->string('source');
        });
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $rows = json_decode(file_get_contents(database_path('seeders/equipment-repairs-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('equipment_repair_archive')->insert(array_map(static fn (array $row): array => [
                ...$row, 'year' => 2026,
                'source' => 'Оборудование_Дашборд(2).docx · обновление: Оборудование ППР и внеплан. рем. для Дашборд_11_11_26.docx',
            ], $chunk));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_repair_archive');
    }
};
