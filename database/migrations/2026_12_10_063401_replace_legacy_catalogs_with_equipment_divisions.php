<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array LEGACY_CATALOGS = ['product_divisions', 'product_types', 'nomen_divisions'];

    public function up(): void
    {
        if (! Schema::hasTable('equipment_divisions')) {
            $this->initializeEquipmentDivisions();
        }

        foreach (self::LEGACY_CATALOGS as $table) {
            if (Schema::hasTable($table)) {
                Schema::rename($table, 'legacy_'.$table);
            }
        }
    }

    private function initializeEquipmentDivisions(): void
    {
        $staging = 'equipment_divisions_initializing';
        if (! Schema::hasTable($staging)) {
            Schema::create($staging, function (Blueprint $table): void {
                $table->id();
                $table->string('number')->unique('equipment_divisions_number_unique');
                $table->string('short_name');
                $table->timestamps();
            });
        }

        /** Сокращения из podr2.xls (лист podr, столбцы A и B) для номеров из архива оборудования. */
        $names = [
            1 => 'Цех 1',
            2 => 'Цех 2',
            4 => 'Уч.4',
            5 => 'Цех 5',
            6 => 'Цех 6',
            9 => 'Цех 9',
            10 => 'Цех 10',
            11 => 'Цех 11',
            17 => 'Цех 17',
            18 => 'Цех 18',
            138 => 'Цех 138',
            143 => 'Энергохоз.',
            272 => 'ИЦ',
        ];
        $timestamp = now();
        DB::table($staging)->insertOrIgnore(array_map(
            static fn (int $number, string $name): array => [
                'number' => (string) $number,
                'short_name' => $name,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            array_keys($names),
            array_values($names),
        ));

        Schema::rename($staging, 'equipment_divisions');
    }

    public function down(): void
    {
        // The previous release ignores equipment_divisions. Keep later edits for the next upgrade.
        foreach (array_reverse(self::LEGACY_CATALOGS) as $table) {
            if (Schema::hasTable('legacy_'.$table)) {
                Schema::rename('legacy_'.$table, $table);
            }
        }
    }
};
