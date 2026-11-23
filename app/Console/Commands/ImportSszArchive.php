<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use SplFileObject;

class ImportSszArchive extends Command
{
    protected $signature = 'dashboard:import-ssz-archive';

    protected $description = 'Перенести суточную выборку ССЗ из утверждённого макета v3.6';

    public function handle(): int
    {
        $file = new SplFileObject(base_path('dashboard_v3_6.html'));
        $raw = $dictionary = null;
        foreach ($file as $line) {
            $line = trim($line);
            if (str_starts_with($line, 'const RAW = ')) {
                $raw = json_decode(substr($line, strlen('const RAW = '), -1), true, flags: JSON_THROW_ON_ERROR);
            }
            if (str_starts_with($line, 'const UNIT_DICTIONARY36 = ') && preg_match('/(\[.*\])\.map/', $line, $match)) {
                $dictionary = array_column(json_decode($match[1], true, flags: JSON_THROW_ON_ERROR), 'full', 'short');
            }
            if ($raw && $dictionary) {
                break;
            }
        }
        $sheets = collect($raw['sszSheets'] ?? [])->where('connected', true)->pluck('date', 'name');
        if ($sheets->count() !== 117 || count($raw['ssz'] ?? []) !== 1534 || count($raw['sszSummaries'] ?? []) !== 117 || ! $dictionary) {
            throw new RuntimeException('Состав выборки отличается от макета v3.6.');
        }
        $rows = [];
        $categories = $units = [];
        foreach (['ssz' => false, 'sszSummaries' => true] as $group => $isTotal) {
            foreach ($raw[$group] as $row) {
                if ($row['provenance'] !== 'REAL' || $row['basis'] !== 'current-2026-otp' || $sheets->get($row['sheet']) !== $row['date']
                    || ($row['unit'] === 'Итого') !== $isTotal || isset($rows[$row['id']])) {
                    throw new RuntimeException('Не удалось проверить источник строки '.$row['id']);
                }
                $label = match (true) {
                    ctype_digit($row['unit']) => 'Цех № '.$row['unit'],
                    str_starts_with($row['unit'], 'уч. ') => 'Участок № '.substr($row['unit'], strlen('уч. ')),
                    default => mb_strtoupper($row['unit']),
                };
                $unit = str_replace(' № ', ' ', $label);
                if (! $isTotal) {
                    $units[$unit] = $dictionary[$label] ?? null;
                }
                foreach (array_column($row['categories'], 0) as $category) {
                    $categories[$category] = true;
                }
                $rows[$row['id']] = ['id' => $row['id'], 'report_date' => $row['date'], 'unit' => $row['unit'], 'canonical_unit' => $unit,
                    'is_total' => (int) $isTotal, 'sheet' => $row['sheet'], 'row_number' => $row['row'],
                    'plan' => $row['plan'], 'fact' => $row['fact'], 'source_row' => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            }
        }
        $metadata = ['categories' => array_keys($categories), 'units' => $units,
            'fans' => json_decode(file_get_contents(database_path('seeders/ssz-fans-2026-10.json')), true, flags: JSON_THROW_ON_ERROR)];
        DB::transaction(function () use ($rows, $metadata): void {
            $archive = DB::table('ssz_archives')->where('id', 'v3.6');
            if (! (clone $archive)->lockForUpdate()->exists()) {
                DB::table('ssz_archives')->insert(['id' => 'v3.6', 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                foreach (array_chunk($rows, 60) as $chunk) {
                    DB::table('ssz_rows')->insert($chunk);
                }
            }
            if (json_decode($archive->value('metadata'), true, flags: JSON_THROW_ON_ERROR) != $metadata) {
                throw new RuntimeException('Сведения об архиве ССЗ расходятся с макетом.');
            }
            foreach (array_chunk($rows, 200, true) as $chunk) {
                $saved = DB::table('ssz_rows')->whereIn('id', array_keys($chunk))->get()->keyBy('id');
                foreach ($chunk as $id => $expected) {
                    $record = (array) $saved->get($id);
                    if ($record === [] || ! $this->matches($record, $expected)) {
                        throw new RuntimeException('Расхождение в строке ССЗ '.$id);
                    }
                }
            }
        });
        $this->info('Проверены 1 534 строки цехов, 117 сверочных итогов и октябрьский срез цеха 18.');

        return self::SUCCESS;
    }

    private function matches(array $record, array $expected): bool
    {
        $record['source_row'] = json_decode($record['source_row'], true, flags: JSON_THROW_ON_ERROR);
        $expected['source_row'] = json_decode($expected['source_row'], true, flags: JSON_THROW_ON_ERROR);
        $sourcePercent = $expected['source_row']['sourcePercent'];
        if (is_float($sourcePercent)) {
            $savedPercent = $record['source_row']['sourcePercent'];
            if (! is_numeric($savedPercent) || abs($savedPercent - $sourcePercent) > max(1, abs($sourcePercent)) * PHP_FLOAT_EPSILON * 2) {
                return false;
            }
            $record['source_row']['sourcePercent'] = $sourcePercent;
        }
        ksort($record['source_row']);
        ksort($expected['source_row']);
        if ($record['source_row'] !== $expected['source_row']) {
            return false;
        }
        foreach (['plan', 'fact'] as $key) {
            $record[$key] = $record[$key] === null ? null : (float) $record[$key];
            $expected[$key] = $expected[$key] === null ? null : (float) $expected[$key];
            if ($record[$key] !== $expected[$key]) {
                return false;
            }
        }

        return $record == $expected;
    }
}
