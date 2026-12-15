<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Closure;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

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

    public function lockForPublication(): void
    {
        $lock = DB::table('register_input_revisions')->where('dataset', 'kpi');
        if (DB::getDriverName() === 'sqlite') {
            $lock->increment('revision', 0);
        }
        $lock->lockForUpdate()->firstOrFail();
    }

    /** @return array{added:list<string>, updated:list<string>, skipped:list<string>, empty:list<string>, revisions:array<int, string>} */
    public function append(int $year, array $book, bool $replace = false, ?int $runId = null, ?Closure $recordImport = null, bool $automatic = false): array
    {
        return DB::transaction(function () use ($year, $book, $replace, $runId, $recordImport, $automatic): array {
            $this->lockForPublication();
            $yearRegister = DB::table('service_kpi_registers')->where('year', $year);
            $register = (clone $yearRegister)->first();
            $books = $register ? self::books($register) : [];
            [$book, $catalog] = $this->identify($book, $automatic);
            $current = [];
            foreach ($books as $stored) {
                foreach ($stored['months'] as $index => $month) {
                    $current[$month] = [$stored, $index];
                }
            }

            $result = ['added' => [], 'updated' => [], 'skipped' => [], 'empty' => [], 'revisions' => []];
            $changed = $comparisons = [];
            $revision = (string) Str::uuid();
            foreach ($book['months'] as $index => $month) {
                $incoming = $this->month($book, $index, $catalog);
                $hasValues = $this->hasValues($incoming);
                $before = ($hasValues || $recordImport !== null) && isset($current[$month])
                    ? $this->month($current[$month][0], $current[$month][1], $catalog) : null;
                if ($automatic && $hasValues && $before !== null) {
                    $this->checkPublishedNames($before, $incoming);
                }
                $after = ! $hasValues ? null : ($before === null ? $incoming : $this->mergeMonth($before, $incoming, $replace));
                $number = array_search($month, self::MONTHS, true) + 1;
                if ($recordImport !== null) {
                    $comparisons[$number] = [$incoming, $before, $after];
                }

                if (! $hasValues) {
                    $result['empty'][] = $month;

                    continue;
                }

                if ($after === null) {
                    $result['skipped'][] = $month;

                    continue;
                }

                if ($changed === [] && $register !== null) {
                    $this->recordBaseline($year, $register->revision, $current, $catalog);
                }
                $this->recordMonth($year, $number, $after, $revision, $replace, $runId);
                $changed[$month] = $after;
                $result[$before === null ? 'added' : 'updated'][] = $month;
                $result['revisions'][$number] = $revision;
            }

            if ($changed !== []) {
                $books = array_map(fn (array $stored): array => $this->selectMonths($stored, array_diff($stored['months'], array_keys($changed))), $books);
                array_push($books, ...array_values($changed));
                $base = array_shift($books);
                $books = array_values(array_filter($books, fn (array $stored): bool => $stored['months'] !== []));
                $indices = array_map(fn (int $column): int => $column - 2, $base['columns']);
                $values = [
                    'file' => $base['file'], 'sheet' => $base['sheet'],
                    'months' => $this->json(array_combine($indices, $base['months'])),
                    'services' => $this->json($base['services']),
                    'additional_workbooks' => $this->json($books), 'revision' => $revision,
                ];
                if ($register === null) {
                    DB::table('service_kpi_registers')->insert(['year' => $year, ...$values]);
                } else {
                    $yearRegister->update($values);
                }
            }

            if ($recordImport !== null) {
                $recordImport($this->importItems($year, $comparisons, $result['revisions']), $changed === [] ? null : $revision);
            }

            return $result;
        }, 3);
    }

    public function monthRevision(int $year, int $month, string $revision): ?array
    {
        $record = DB::table('service_kpi_month_versions')->where(compact('year', 'month', 'revision'))->first();

        return $record === null ? null : [...(array) $record, 'snapshot' => json_decode($record->snapshot, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function importItems(int $year, array $comparisons, array $revisions): Generator
    {
        foreach ($comparisons as $month => [$incoming, $before, $after]) {
            $previousGroups = array_column($before['services'] ?? [], null, 'group_code');
            $publishedGroups = array_column(($after ?? $before)['services'] ?? [], null, 'group_code');
            foreach ($incoming['services'] as $group) {
                $groupCode = $group['group_code'];
                $previousRows = array_column($previousGroups[$groupCode]['rows'] ?? [], null, 'indicator_code');
                $publishedRows = array_column($publishedGroups[$groupCode]['rows'] ?? [], null, 'indicator_code');
                foreach ($group['rows'] as $row) {
                    $code = $row['indicator_code'];
                    $previous = $previousRows[$code] ?? null;
                    $published = $publishedRows[$code] ?? null;
                    $oldValue = $previous['values'][0] ?? null;
                    $newValue = $published['values'][0] ?? null;
                    $oldName = $previous['name'] ?? null;
                    $newName = $published['name'] ?? null;
                    $input = $row['values'][0];
                    [$result, $reason] = match (true) {
                        $input === null => ['skipped', 'empty_cell'],
                        $oldValue === null => ['added', $before === null ? 'new_period' : 'missing_value'],
                        (float) $oldValue !== (float) $newValue => ['replaced', 'value_changed'],
                        $oldName !== $newName => ['replaced', 'name_changed'],
                        (float) $oldValue !== (float) $input => ['skipped', 'different'],
                        default => ['skipped', 'unchanged'],
                    };

                    yield [
                        'year' => $year, 'month' => $month, 'item_key' => $code,
                        'sheet' => $incoming['sheet'], 'row_number' => $row['row'], 'cell' => chr(65 + $incoming['columns'][0]).$row['row'],
                        'result' => $result, 'reason' => $reason, 'history_revision' => $revisions[$month] ?? null,
                        'details' => [
                            'group_code' => $groupCode, 'group' => $group['name'], 'name' => $row['name'],
                            'before' => $oldValue, 'after' => $newValue, 'before_name' => $oldName, 'after_name' => $newName,
                        ],
                    ];
                }
            }
        }
    }

    private function identify(array $book, bool $automatic): array
    {
        $groups = DB::table('service_kpi_groups')->get()->groupBy(fn (object $group): string => mb_strtolower(Str::squish($group->name)));
        $table = DB::table('service_kpi_indicators');
        $catalog = $table->get()->keyBy('code_key')->all();
        $byId = $automatic ? array_column($catalog, null, 'id') : [];
        $new = [];

        foreach ($book['services'] as &$group) {
            $matches = $groups->get(mb_strtolower(Str::squish($group['name'])));
            if ($matches?->count() !== 1) {
                throw RegisterImportValidationException::at(['workbook' => "Строка {$group['row']}: у группы нет однозначного соответствия в справочнике KPI."], [
                    'sheet' => $book['sheet'], 'row_number' => $group['row'], 'details' => ['group' => $group['name']],
                ]);
            }

            $registered = $matches->first();
            $group['id'] = $group['group_code'] = $registered->code;
            $group['name'] = $registered->name;
            foreach ($group['rows'] as $row) {
                $key = strtolower($row['indicator_code']);
                $indicator = $catalog[$key] ?? null;
                if ($indicator !== null && ($indicator->group_id !== $registered->id || $indicator->archived_at !== null)) {
                    throw RegisterImportValidationException::at(['workbook' => "Строка {$row['row']}: код {$indicator->code} архивирован или закреплён за другой группой."], [
                        'sheet' => $book['sheet'], 'row_number' => $row['row'], 'cell' => 'A'.$row['row'], 'item_key' => $indicator->code,
                        'details' => ['group_code' => $registered->code, 'group' => $registered->name, 'name' => $row['name']],
                    ]);
                }
                if ($automatic) {
                    if ($indicator === null || $indicator->name !== $row['name']) {
                        $this->classificationConflict($book, $group, $row, $indicator === null
                            ? 'Код отсутствует в утверждённом справочнике KPI.'
                            : "Название в справочнике KPI — «{$indicator->name}».");
                    }
                    $parent = $this->parentByCode($key, $catalog);
                    if (($parent !== null && $parent->group_id === $indicator->group_id && $parent->id !== $indicator->parent_id)
                        || ($indicator->parent_id !== null && ($byId[$indicator->parent_id]->group_id !== $indicator->group_id
                            || $byId[$indicator->parent_id]->archived_at !== null))) {
                        $this->classificationConflict($book, $group, $row, 'Родительская связь расходится с утверждённым справочником KPI.');
                    }
                } elseif ($indicator === null) {
                    $data = ['group_id' => $registered->id, 'code' => $row['indicator_code'], 'name' => $row['name']];
                    $id = $table->insertGetId($data);
                    $catalog[$key] = (object) ['id' => $id, 'parent_id' => null, ...$data];
                    $new[] = $key;
                } elseif ($indicator->name !== $row['name']) {
                    (clone $table)->where('id', $indicator->id)->update(['name' => $row['name']]);
                }
            }
        }
        unset($group);

        foreach ($new as $key) {
            $parent = $this->parentByCode($key, $catalog);
            if ($parent !== null && $parent->group_id === $catalog[$key]->group_id) {
                (clone $table)->where('id', $catalog[$key]->id)->update(['parent_id' => $parent->id]);
                $catalog[$key]->parent_id = $parent->id;
            }
        }

        return [$book, $catalog];
    }

    private function parentByCode(string $code, array $catalog): ?object
    {
        return preg_match('/\A(.+)_\d{2}\z/', $code, $parts) ? ($catalog[$parts[1]] ?? null) : null;
    }

    private function checkPublishedNames(array $before, array $incoming): void
    {
        $groups = array_column($before['services'], null, 'group_code');
        foreach ($incoming['services'] as $group) {
            $rows = array_column($groups[$group['group_code']]['rows'] ?? [], null, 'indicator_code');
            foreach ($group['rows'] as $row) {
                $published = $rows[$row['indicator_code']] ?? null;
                if ($row['values'][0] !== null && $published !== null && $published['name'] !== $row['name']) {
                    $this->classificationConflict($incoming, $group, $row, "Название в опубликованном месяце — «{$published['name']}».");
                }
            }
        }
    }

    private function classificationConflict(array $book, array $group, array $row, string $message): never
    {
        throw RegisterImportValidationException::at([
            'workbook' => "Строка {$row['row']}, код {$row['indicator_code']}: $message Требуется ручное согласование.",
        ], [
            'sheet' => $book['sheet'], 'row_number' => $row['row'], 'cell' => 'A'.$row['row'], 'item_key' => $row['indicator_code'],
            'details' => ['group_code' => $group['group_code'], 'group' => $group['name'], 'name' => $row['name']],
        ]);
    }

    private function selectMonths(array $book, array $months): array
    {
        $indices = array_keys($months);
        $columns = $book['columns'] ?? array_map(fn (int $i): int => $i + 2, array_keys($book['months']));
        $book['columns'] = array_map(fn (int $i): int => $columns[$i], $indices);
        $book['months'] = array_values($months);
        foreach ($book['services'] as &$service) {
            foreach ($service['rows'] as &$row) {
                $values = $row['values'];
                $row['values'] = array_map(fn (int $i) => $values[$i], $indices);
            }
            unset($row);
        }
        unset($service);

        return $book;
    }

    private function month(array $book, int $index, array $catalog): array
    {
        $book = $this->selectMonths($book, [$index => $book['months'][$index]]);
        $codesById = array_column($catalog, 'code', 'id');
        $parentIds = array_fill_keys(array_filter(array_column($catalog, 'parent_id')), true);
        foreach ($book['services'] as &$group) {
            foreach ($group['rows'] as &$row) {
                $code = $row['indicator_code'] ?? '';
                $indicator = $catalog[strtolower($code)] ?? null;
                if ($indicator === null) {
                    throw ValidationException::withMessages(['workbook' => 'Опубликованный месяц содержит показатель без постоянного кода. Проверьте перенос идентификаторов KPI.']);
                }
                $row['indicator_code'] = $indicator->code;
                $row['number'] ??= $indicator->code;
                $row['indicator_id'] = $indicator->id;
                $row['parent_code'] = $codesById[$indicator->parent_id] ?? null;
                $row['heading'] ??= isset($parentIds[$indicator->id]) && $row['values'][0] === null;
                $row['source'] ??= [
                    'file' => $book['file'], 'sheet' => $book['sheet'],
                    'column' => chr(65 + $book['columns'][0]), 'row' => $row['row'],
                ];
            }
            unset($row);
        }
        unset($group);

        return $book;
    }

    private function hasValues(array $book): bool
    {
        foreach ($book['services'] as $group) {
            foreach ($group['rows'] as $row) {
                if ($row['values'][0] !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    private function mergeMonth(array $before, array $incoming, bool $replace): ?array
    {
        $groups = array_column($before['services'], null, 'group_code');
        $changed = false;
        foreach ($incoming['services'] as $group) {
            $key = $group['group_code'];
            $filled = array_filter($group['rows'], fn (array $row): bool => $row['values'][0] !== null);
            if ($filled === []) {
                continue;
            }

            if (! isset($groups[$key])) {
                $groups[$key] = $group;
                $changed = true;

                continue;
            }

            $rows = array_column($groups[$key]['rows'], null, 'indicator_code');
            $incomingRows = array_column($group['rows'], null, 'indicator_code');
            foreach ($filled as $row) {
                $code = $row['indicator_code'];
                $previous = $rows[$code] ?? null;
                if ($previous === null || $previous['values'][0] === null
                    || ($replace && (float) $previous['values'][0] !== (float) $row['values'][0])) {
                    $rows[$code] = $row;
                    $changed = true;
                } elseif ($previous['name'] !== $row['name']) {
                    $rows[$code]['name'] = $row['name'];
                    $changed = true;
                }

                $parent = $row['parent_code'];
                while ($parent !== null && ! isset($rows[$parent]) && isset($incomingRows[$parent])) {
                    $rows[$parent] = $incomingRows[$parent];
                    $parent = $rows[$parent]['parent_code'];
                    $changed = true;
                }
            }
            $groups[$key]['rows'] = array_values($rows);
        }

        return $changed ? [...$incoming, 'services' => array_values($groups)] : null;
    }

    private function recordBaseline(int $year, string $revision, array $current, array $catalog): void
    {
        $history = DB::table('service_kpi_month_versions');
        if ($history->where('year', $year)->exists()) {
            return;
        }
        foreach ($current as $month => [$book, $index]) {
            DB::table('service_kpi_month_versions')->insert([
                'year' => $year, 'month' => array_search($month, self::MONTHS, true) + 1,
                'version' => 1, 'revision' => $revision,
                'snapshot' => $this->json($this->month($book, $index, $catalog)),
            ]);
        }
    }

    private function recordMonth(int $year, int $month, array $after, string $revision, bool $replace, ?int $runId): void
    {
        $history = DB::table('service_kpi_month_versions');
        $key = compact('year', 'month');
        $version = (int) (clone $history)->where($key)->max('version');
        $history->insert([
            ...$key, 'version' => $version + 1, 'revision' => $revision,
            'run_id' => $runId, 'mode' => $replace ? 'replace' : 'skip', 'published_at' => now(),
            'snapshot' => $this->json($after),
        ]);
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
