<?php

declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('entry_safety_events')->insert([
            'historical_source' => 'safety:source-2', 'historical_division' => 'Цех 2',
            'historical_division_id' => DB::table('divisions')->where('name', 'Цех 2')->value('id'),
            'position' => 0, 'event_number' => 'Н-1/2-2025', 'event_date' => '2025-12-05',
            'description' => 'Защемление кисти при работе на токарно-револьверном станке',
            'severity' => 'Лёгкая производственная травма', 'equipment' => '1В340Ф30 · инв. № ТР-558',
            'causes' => implode("\n", ['Неосторожность / невнимательность / поспешность (2.15.1)', 'Неправильная эксплуатация оборудования (2.05.2)',
                'Недостатки содержания и организации рабочих мест (2.09)', 'Неприменение СИЗ (2.11)', 'Необеспечение контроля (2.08.1)']),
            'measures' => implode("\n", ['Пересмотр ИОТ 06-07.011-2021 | 2026-02-27', 'Усиление контроля хода работ | Постоянно',
                'Повторное ознакомление работников с картой опасностей и рисков | 2026-02-27']),
            'document_form' => 'Н-1', 'document_number' => '2', 'document_date' => '2025-12-25',
            'source_label' => 'Акт Н-1 № 2 от 25.12.2025 · архив dashboard_v3_6',
            'source_note' => 'Группа № 3. В п. 1.1 указано 10:00, в описании — около 09:40. Требует сверки.',
        ]);
    }

    public function down(): void
    {
        DB::table('entry_safety_events')->where('historical_source', 'safety:source-2')->delete();
    }
};
