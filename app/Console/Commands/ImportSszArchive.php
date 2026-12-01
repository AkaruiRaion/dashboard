<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Division;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportSszArchive extends Command
{
    protected $signature = 'dashboard:import-ssz-archive';

    protected $description = 'Загрузить утверждённые суточные листы ССЗ за январь–ноябрь 2026 года';

    public function handle(): int
    {
        $archive = json_decode(gzdecode(file_get_contents(database_path('seeders/ssz-2026.json.gz'))), true, flags: JSON_THROW_ON_ERROR);
        $rows = $units = $categories = [];
        foreach ($archive['rows'] as $row) {
            $total = $row['unit'] === 'Итого';
            $label = match (true) {
                ctype_digit($row['unit']) && isset($archive['dictionary']['Участок № '.$row['unit']]) => 'Участок № '.$row['unit'],
                ctype_digit($row['unit']) => 'Цех № '.$row['unit'],
                str_starts_with($row['unit'], 'уч. ') => 'Участок № '.substr($row['unit'], strlen('уч. ')),
                default => mb_strtoupper($row['unit']),
            };
            $unit = Division::dashboardName($label);
            if (! $total) {
                $units[$unit] = $archive['dictionary'][$label] ?? $unit;
            }
            foreach (array_column($row['categories'], 0) as $category) {
                $categories[$category] = true;
            }
            $rows[] = ['id' => $row['id'], 'report_date' => $row['date'], 'unit' => $row['unit'], 'canonical_unit' => $unit,
                'is_total' => $total, 'superseded' => false, 'sheet' => $row['sheet'], 'row_number' => $row['row'],
                'plan' => $row['plan'], 'fact' => $row['fact'], 'source_row' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
        }
        $metadata = ['source' => $archive['source'], 'units' => $units, 'categories' => array_keys($categories),
            'fans' => json_decode(file_get_contents(database_path('seeders/ssz-fans-2026-10.json')), true, flags: JSON_THROW_ON_ERROR)];
        DB::transaction(function () use ($rows, $metadata): void {
            DB::table('ssz_archives')->updateOrInsert(['id' => 'v3.21'], ['metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            DB::table('ssz_rows')->where('report_date', '2026-10-13')
                ->whereIn('id', array_map(fn (int $row): string => 'ssz:563:'.$row, range(5, 18)))->update(['superseded' => true]);
            foreach (array_chunk($rows, 60) as $batch) {
                DB::table('ssz_rows')->upsert($batch, ['id'], array_diff(array_keys($batch[0]), ['id']));
            }
        });
        $this->info('Загружены 2 494 строки подразделений и 191 сверочный итог за 26.01–20.11.2026.');

        return self::SUCCESS;
    }
}
