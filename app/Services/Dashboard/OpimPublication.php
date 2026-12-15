<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OpimPublication
{
    public function __construct(private readonly OpimRegister $register) {}

    /** @return array{added:int,skipped:int,replaced:int} */
    public function publish(string $kind, int $year, array $book, bool $replace, bool $original, ?Closure $record = null, ?Closure $duplicate = null): array
    {
        if (! $book['rows']) {
            throw ValidationException::withMessages(['workbook' => 'В справке нет заполненных позиций.']);
        }

        return DB::transaction(function () use ($kind, $year, $book, $replace, $original, $record, $duplicate): array {
            $date = $book['asOf'];
            $sheet = $this->register->annual($kind, $year, $date);
            if ($original && $sheet['asOf'] !== null && $date < $sheet['asOf']) {
                throw ValidationException::withMessages(['workbook' => "Дата состояния $date раньше опубликованной {$sheet['asOf']}."]);
            }
            $counts = ['added' => 0, 'skipped' => 0, 'replaced' => 0];
            if ($record && $duplicate && ($previous = $duplicate($sheet['revision'])) !== null) {
                $record([[
                    'year' => $year, 'sheet' => $book['sheet'], 'result' => 'skipped', 'reason' => 'same_workbook',
                    'message' => "Книга уже обработана в попытке №$previous для этой редакции справки.",
                    'history_revision' => $sheet['revision'], 'details' => [
                        'registerId' => $sheet['id'], 'beforeDate' => $sheet['asOf'], 'actualDate' => $sheet['asOf'],
                        'mixed' => false, 'published' => false, 'duplicateOf' => $previous,
                    ],
                ]], $sheet['revision']);

                return $counts;
            }
            $rows = $sheet['rows'];
            $indices = $incoming = $items = [];
            foreach ($rows as $index => $row) {
                $key = $this->register->engineKey($row['engine']);
                if (isset($indices[$key])) {
                    throw ValidationException::withMessages(['workbook' => "В справке повторяется двигатель {$row['engine']}."]);
                }
                $indices[$key] = $index;
            }
            $mixed = false;
            foreach ($book['rows'] as $line => $values) {
                $key = $this->register->engineKey((string) ($values['engine'] ?? ''));
                $location = $book['locations'][$line] ?? [];
                $coordinates = $location['coordinates'] ?? [];
                if (! $original) {
                    $coordinates = array_map(static fn (string $column): string => $column.$line, $book['columns'] ?? []);
                    $location['coordinates'] = $coordinates;
                }
                $index = $indices[$key] ?? count($rows);
                $old = $rows[$index] ?? null;
                $skip = $old && ! $replace;
                try {
                    if ($original && isset($incoming[$key])) {
                        throw ValidationException::withMessages(['engine' => "Двигатель {$values['engine']} повторяется в строках {$incoming[$key]} и $line."]);
                    }
                    $candidate = $skip && ! $original ? $old : $this->register->position($sheet, $values);
                    if ($old && $original) {
                        $candidate = $this->merge($old, $candidate, $replace);
                    }
                } catch (ValidationException $error) {
                    $cell = $coordinates[array_key_first($error->errors())] ?? $coordinates['engine'] ?? null;
                    $failure = RegisterImportValidationException::onSheet($book['sheet'], "Строка $line. ".collect($error->errors())->flatten()->first(), $line, $cell);
                    $failure->location['item_key'] = Str::limit((string) ($values['engine'] ?? ''), 255, '');
                    $failure->location['details'] = $location + ['positionId' => $old['id'] ?? null] + array_intersect_key($values, array_flip(['engine', 'customer', 'contract', 'currency']));
                    throw $failure;
                }
                $incoming[$key] = $line;
                $changes = $this->changes($old, $candidate);
                $unchanged = $original && ! $changes;
                $result = ($skip || $unchanged) ? 'skipped' : ($old ? 'replaced' : 'added');
                $counts[$result]++;
                $reason = match ($result) {
                    'added' => 'new_engine',
                    'replaced' => 'value_changed',
                    default => ! $original ? 'existing_engine' : ($unchanged ? 'unchanged' : 'different'),
                };
                $mixed = $mixed || $reason === 'different';
                if ($result !== 'skipped') {
                    $rows[$index] = [...($old ?? []), ...$candidate, 'id' => $old['id'] ?? (string) Str::uuid(), 'row' => $line];
                    $indices[$key] = $index;
                }
                $position = $rows[$index];
                $warning = $result === 'replaced' && $original && $old && isset($changes['base']) && $old['vatMode'] === 'manual'
                    && $candidate['currency'] === 'RUB' && $candidate['vatMode'] === 'manual' && ! isset($changes['vat']);
                $items[] = [
                    'year' => $year, 'item_key' => Str::limit($candidate['engine'], 255, ''), 'source_key' => $sheet['id'].':'.$position['id'],
                    'sheet' => $book['sheet'], 'row_number' => $line, 'cell' => $coordinates['engine'] ?? 'B'.$line,
                    'result' => $result, 'reason' => $reason, 'message' => $warning ? 'Проверьте стоимость с НДС. При изменении базы прежняя ручная сумма сохранена.' : null,
                    'details' => $location + ['positionId' => $position['id'], 'changes' => $changes,
                        'engine' => $candidate['engine'], 'customer' => $candidate['customer'], 'contract' => $candidate['contract'], 'currency' => $candidate['currency']],
                ];
            }
            $missing = [];
            if ($original) {
                foreach (array_diff_key($indices, $incoming) as $index) {
                    $missing[] = $rows[$index]['engine'];
                }
            }
            $published = $counts['added'] + $counts['replaced'] > 0;
            $actualDate = $mixed || $missing || ! $published ? $sheet['asOf'] : $date;
            $revision = $sheet['revision'] + (int) $published;
            if ($published) {
                $this->register->publish($sheet, $rows, $actualDate, $sheet['revision']);
            }
            if ($record) {
                foreach ($items as $i => &$item) {
                    $item['history_revision'] = $revision;
                    $item['details'] += ['registerId' => $sheet['id'], 'beforeDate' => $sheet['revision'] ? $sheet['asOf'] : null,
                        'actualDate' => $actualDate, 'mixed' => $mixed, 'published' => $published];
                    if ($i === 0) {
                        $item['details']['missing'] = $missing;
                    }
                }
                unset($item);
                $record($items, $revision);
            }

            return $counts;
        }, 3);
    }

    private function merge(array $old, array $candidate, bool $replace): array
    {
        foreach ($candidate as $key => $value) {
            if (($value === null || $value === '') && ! in_array($key, ['comments', 'timingOverride314', 'vat'], true)) {
                $candidate[$key] = $old[$key] ?? $value;
            }
        }
        foreach (['engine', 'customer', 'contract', 'currency'] as $field) {
            if ($this->register->engineKey($candidate[$field]) === $this->register->engineKey($old[$field])) {
                $candidate[$field] = $old[$field];
            } elseif ($replace && $field !== 'engine' && $old[$field] !== '') {
                throw ValidationException::withMessages([$field => "Для {$old['engine']} изменился заказчик, договор или валюта. Требуется подтверждение."]);
            }
        }
        if ($candidate['currency'] === 'USD' && $old['currency'] === 'USD') {
            $candidate['vat'] = $old['vat'];
        } elseif ($candidate['vatMode'] === 'auto' && $old['vatMode'] === 'manual') {
            $candidate['vatMode'] = 'manual';
            $candidate['vat'] = $old['vat'];
        } elseif ($candidate['vatMode'] === 'auto' && $candidate['base'] === $old['base']) {
            $candidate['vat'] = $old['vat'];
        }

        return $candidate;
    }

    private function changes(?array $old, array $candidate): array
    {
        $changes = [];
        $candidate['timing'] = $this->timing($candidate);
        if ($old) {
            $old['timing'] = $this->timing($old);
        }
        foreach ($candidate as $key => $value) {
            $before = $old[$key] ?? null;
            if (in_array($key, ['arrival', 'delivery', 'release', 'fact', 'plan'], true) && $before && $value
                && $this->date($before) === $this->date($value)) {
                continue;
            }
            if ($before !== $value && ($old || $value !== '')) {
                $changes[$key] = ['before' => $before, 'after' => $value];
            }
        }

        return $changes;
    }

    private function date(string $value): string
    {
        if (preg_match('~^(\d{1,2})[./-](\d{1,2})[./-](\d{4}|\d{2})(?:\s*г\.?)?$~iuD', $value, $p)) {
            return sprintf('%04d-%02d-%02d', strlen($p[3]) === 2 ? 2000 + $p[3] : $p[3], $p[2], $p[1]);
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $value, $p)) {
            return sprintf('%04d-%02d-%02d', $p[1], $p[2], $p[3]);
        }
        if (preg_match('/^(\p{L}+)\s+(\d{4})$/uD', $value, $p) && ($month = array_search(mb_strtolower($p[1]), OpimRegister::MONTHS, true)) !== false) {
            return sprintf('%04d-%02d', $p[2], $month + 1);
        }

        return $value;
    }

    private function timing(array $row): ?string
    {
        if (! $row['plan'] || ! $row['fact']) {
            return null;
        }
        if ($row['timingOverride314'] ?? '') {
            return OpimRegister::TIMING[$row['timingOverride314']];
        }
        $plan = $this->date($row['plan']);
        $fact = substr($this->date($row['fact']), 0, strlen($plan));

        return OpimRegister::TIMING[match ($fact <=> $plan) {
            -1 => 'early',0 => 'onTime',1 => 'late'
        }];
    }
}
