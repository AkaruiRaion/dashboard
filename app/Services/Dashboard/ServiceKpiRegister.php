<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ServiceKpiRegister
{
    public const MONTHS = ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

    public static function books(object $register): array
    {
        $months = json_decode($register->months, true, flags: JSON_THROW_ON_ERROR);

        ksort($months, SORT_NUMERIC);

        return [[
            'file' => $register->file, 'sheet' => $register->sheet, 'months' => array_values($months),
            'columns' => array_map(fn (int $i): int => $i + 2, array_keys($months)),
            'services' => json_decode($register->services, true, flags: JSON_THROW_ON_ERROR),
        ], ...json_decode($register->additional_workbooks ?? '[]', true, flags: JSON_THROW_ON_ERROR)];
    }

    private function selectMonths(array $book, array $months): array
    {
        $indices = array_keys($months);
        $book['columns'] = array_map(fn (int $i): int => $i + 2, $indices);
        $book['months'] = array_values($months);
        foreach ($book['services'] as &$service) {
            foreach ($service['rows'] as &$row) {
                $values = $row['values'];
                $row['values'] = array_map(fn (int $i) => $values[$i], $indices);
            }
            unset($row);
        }

        return $book;
    }

    /** @return array{added:array,skipped:array,empty:array} */
    public function append(int $year, array $book, bool $replace = false): array
    {
        $filled = [];
        foreach ($book['services'] as $group) {
            foreach ($group['rows'] as $row) {
                foreach ($row['values'] as $index => $value) {
                    if ($value !== null) {
                        $filled[$index] = true;
                    }
                }
            }
        }
        $available = array_intersect_key($book['months'], $filled);
        if (! $available) {
            $record = DB::table('service_kpi_registers')->where('year', $year)->first();
            $existing = $record ? array_merge(...array_column(self::books($record), 'months')) : [];

            return ['added' => [], 'skipped' => array_values(array_intersect($book['months'], $existing)),
                'empty' => array_values(array_diff($book['months'], $existing))];
        }
        $empty = array_values(array_diff($book['months'], $available));
        $json = fn (array $data): string => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return DB::transaction(function () use ($year, $book, $available, $empty, $json, $replace): array {
            $table = DB::table('service_kpi_registers');
            $created = $table->insertOrIgnore(['year' => $year, 'file' => $book['file'], 'sheet' => $book['sheet'],
                'months' => $json($available), 'services' => $json($this->selectMonths($book, $available)['services']), 'revision' => (string) Str::uuid()]);
            if ($created) {
                return ['added' => array_values($available), 'skipped' => [], 'empty' => $empty];
            }
            $yearRegister = $table->where('year', $year);
            $register = (clone $yearRegister)->lockForUpdate()->firstOrFail();
            $existing = array_merge(...array_column(self::books($register), 'months'));
            if ($replace) {
                $books = self::books($register);
                foreach ($books as &$previous) {
                    $keep = array_diff($previous['months'], $available);
                    $columns = array_intersect_key($previous['columns'], $keep);
                    $previous = $this->selectMonths($previous, $keep);
                    $previous['columns'] = array_values($columns);
                }
                unset($previous);
                $base = array_shift($books);
                $baseMonths = [];
                foreach ($base['months'] as $i => $label) {
                    $baseMonths[$base['columns'][$i] - 2] = $label;
                }
                $books = array_values(array_filter($books, fn (array $old): bool => $old['months'] !== []));
                $books[] = $this->selectMonths($book, $available);
                $yearRegister->update(['months' => $json($baseMonths), 'services' => $json($base['services']),
                    'additional_workbooks' => $json($books), 'revision' => (string) Str::uuid()]);

                return ['added' => array_values($available), 'skipped' => [], 'empty' => $empty];
            }
            $new = array_diff($available, $existing);
            if ($new) {
                $extras = json_decode($register->additional_workbooks ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $extras[] = $this->selectMonths($book, $new);
                $yearRegister->update(['additional_workbooks' => $json($extras), 'revision' => (string) Str::uuid()]);
            }

            return ['added' => array_values($new), 'skipped' => array_values(array_intersect($book['months'], $existing)),
                'empty' => array_values(array_diff($empty, $existing))];
        }, 3);
    }
}
