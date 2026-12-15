<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function archive(): array
    {
        return json_decode(file_get_contents(database_path('seeders/quality-acts-v3-6.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function up(): void
    {
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        $rows = [];
        foreach ($this->archive() as $record) {
            if ($record['provenance'] !== 'REAL' || $record['source'] !== 'quality') {
                throw new RuntimeException('Неизвестный источник записи качества.');
            }
            $rows[] = [
                'source_key' => $record['id'], 'source_file' => 'Сводка по актам на брак за 2026г.xls',
                'sheet' => $record['sheet'], 'source_row' => $record['row'], 'act_date' => $record['date'],
                'act_number' => $record['number'], 'unit' => $record['unit'], 'culprit' => $record['culprit'],
                'part' => $record['part'], 'part_name' => $record['name'], 'product' => $record['product'],
                'quantity' => $record['qty'], 'deviation_code' => $record['code'], 'cause' => $record['cause'], 'operation' => $record['operation'],
            ];
        }
        if (count($rows) !== 23 || array_sum(array_column($rows, 'quantity')) !== 82) {
            throw new RuntimeException('Состав архива качества расходится с макетом v3.6.');
        }
        DB::table('quality_act_records')->insert($rows);
    }

    public function down(): void
    {
        if (! config('dashboard.load_prototype_data')) {
            return;
        }

        DB::table('quality_act_records')->whereIn('source_key', array_column($this->archive(), 'id'))->delete();
    }
};
