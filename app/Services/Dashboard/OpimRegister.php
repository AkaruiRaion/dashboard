<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OpimRegister
{
    public const SOURCES = ['gazprom' => 'ГТД РЭН', 'operators' => 'Независимые операторы'];

    public const NAMES = ['gazprom' => 'Газпром', 'operators' => 'Остальные контрагенты'];

    public const MONTHS = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];

    public const MONEY = ['base', 'vat', 'advance'];

    public const TIMING = ['' => 'Авто', 'onTime' => 'В срок', 'early' => 'Ранее плана', 'late' => 'С отклонением'];

    public function sheets(): Collection
    {
        return DB::table('opim_registers')->orderBy('id')->get()->map($this->decode(...));
    }

    public function overview(): Collection
    {
        $columns = array_flip(['id', 'engine', 'customer', 'contract', 'status', 'plan', 'fact', 'currency', 'base', 'timingOverride314']);

        return $this->sheets()->map(fn (array $sheet): array => [
            'id' => $sheet['id'], 'kind' => $sheet['kind'], 'reportYear' => $sheet['reportYear'], 'name' => $sheet['name'], 'source' => $sheet['source'], 'asOf' => $sheet['asOf'],
            'rows' => array_map(fn (array $row): array => array_intersect_key($row, $columns) + ['reportYear' => $sheet['reportYear']], $sheet['rows']),
        ]);
    }

    public function sheet(int $id): array
    {
        return $this->decode(DB::table('opim_registers')->where('id', $id)->firstOrFail());
    }

    private function decode(object $sheet): array
    {
        if (! preg_match('/^(.+) (\d{4})$/uD', $sheet->source, $parts) || ($kind = array_search($parts[1], self::SOURCES, true)) === false) {
            throw ValidationException::withMessages(['workbook' => 'Неизвестный источник справки ОПиМ.']);
        }
        $fields = json_decode($sheet->fields, true, flags: JSON_THROW_ON_ERROR);

        return ['kind' => $kind, 'reportYear' => (int) $parts[2], 'id' => (int) $sheet->id, 'name' => $sheet->name, 'source' => $sheet->source,
            'asOf' => (int) $sheet->revision === 0 ? null : $sheet->as_of,
            'revision' => (int) $sheet->revision, 'fields' => array_values(array_filter($fields, static fn (array $field): bool => $field[0] !== 'specSuffix')),
            'rows' => json_decode($sheet->positions, true, flags: JSON_THROW_ON_ERROR)];
    }

    public function annual(string $kind, int $year, ?string $createOn = null): array
    {
        $prefix = self::SOURCES[$kind];
        $source = "$prefix $year";
        $table = DB::table('opim_registers');
        $matches = (clone $table)->where('source', $source)->get();
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['workbook' => "Несколько справок с источником «$source»."]);
        }
        $id = $matches->first()?->id ?? 2 * $year + ($kind === 'operators' ? 1 : 0);
        if ($matches->isEmpty()) {
            $template = (clone $table)->whereLike('source', $prefix.' ____')->orderBy('id')->firstOrFail(['fields']);
            $definition = ['id' => $id, 'source' => $source, 'name' => self::NAMES[$kind].' '.$year, 'fields' => $template->fields,
                'positions' => '[]', 'revision' => 0, 'as_of' => $createOn];
            $new = $this->decode((object) $definition);
            if ($createOn === null) {
                return $new;
            }
            $definition['fields'] = json_encode($new['fields'], JSON_THROW_ON_ERROR);
            (clone $table)->insertOrIgnore($definition);
        }
        $record = $createOn === null ? $matches->first() : $table->where('id', $id)->lockForUpdate()->first();
        if ($record?->source !== $source) {
            throw ValidationException::withMessages(['workbook' => "Конфликт ID $id для «$source»."]);
        }

        return $this->decode($record);
    }

    public function engineKey(string $engine): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $engine)));
    }

    public function save(int $id, int $revision, string $date, ?string $position, array $values): void
    {
        $sheet = $this->sheet($id);
        $rows = $sheet['rows'];
        $record = $this->position($sheet, $values);
        $index = $position === null ? count($rows) : array_search($position, array_column($rows, 'id'), true);
        if ($index === false) {
            throw ValidationException::withMessages(['position' => 'Позиция отсутствует в справке. Откройте справку заново.']);
        }
        foreach ($rows as $i => $existing) {
            if ($i !== $index && $this->engineKey($existing['engine']) === $this->engineKey($record['engine'])) {
                throw ValidationException::withMessages(['engine' => 'В этой справке уже есть позиция с таким обозначением двигателя.']);
            }
        }
        $rows[$index] = [...($rows[$index] ?? []), ...$record, 'id' => $position ?? (string) Str::uuid(), 'row' => $rows[$index]['row'] ?? null];
        $this->publish($sheet, $rows, $date, $revision);
    }

    /** @return array{added:int,skipped:int,replaced:int} */
    public function append(int $id, string $date, array $input, bool $replace = false): array
    {
        $sheet = $this->sheet($id);
        $book = ['sheet' => $sheet['name'], 'asOf' => $date, 'rows' => $input];

        return (new OpimPublication($this))->publish($sheet['kind'], $sheet['reportYear'], $book, $replace, false);
    }

    public function publish(array $sheet, array $rows, string $date, int $revision): void
    {
        $sums = [];
        foreach ($rows as $row) {
            foreach (self::MONEY as $key) {
                $sum = ($sums[$row['currency']][$key] ?? 0) + abs($row[$key] ?? 0);
                if ($sum > 9007199254740991) {
                    throw ValidationException::withMessages([$key => 'Сумма по валюте превышает точность расчёта.']);
                }
                $sums[$row['currency']][$key] = $sum;
            }
        }
        $count = DB::table('opim_registers')->where('id', $sheet['id'])->where('revision', $revision)->update([
            'revision' => $revision + 1, 'as_of' => $date, 'positions' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
        if ($count !== 1) {
            throw ValidationException::withMessages(['revision' => 'Справка уже изменилась. Откройте актуальную версию перед сохранением.']);
        }
    }

    public function position(array $sheet, array $values): array
    {
        $row = [];
        foreach ($sheet['fields'] as [$key, $label]) {
            $value = $values[$key] ?? '';
            if (! is_scalar($value) || mb_strlen((string) $value) > ($key === 'comments' ? 10000 : 1000)) {
                throw ValidationException::withMessages([$key => "Проверьте поле «$label»."]);
            }
            $row[$key] = trim((string) $value);
        }
        if ($row['engine'] === '') {
            throw ValidationException::withMessages(['engine' => 'Введите обозначение двигателя.']);
        }
        $row['currency'] = match (mb_strtoupper($row['currency'] ?? 'RUB')) {
            'RUB', 'РУБ', 'РУБ.', '₽' => 'RUB',
            'USD', '$' => 'USD',
            default => throw ValidationException::withMessages(['currency' => 'Выберите валюту RUB или USD.']),
        };
        $timing = array_search($row['timing'] ?: 'Авто', self::TIMING, true);
        if ($timing === false || ($timing !== '' && ($row['plan'] === '' || $row['fact'] === ''))) {
            throw ValidationException::withMessages(['timing' => 'Для ручного срока выберите статус и заполните план и факт.']);
        }
        unset($row['timing']);
        $row['timingOverride314'] = $timing;
        foreach (['plan', 'fact'] as $key) {
            if ($row[$key] !== '' && ! $this->validDate($row[$key], $key === 'plan')) {
                throw ValidationException::withMessages([$key => $key === 'plan' ? 'План реализации: укажите дату или месяц и год.' : 'Укажите полную дату факта реализации.']);
            }
        }
        $row['vatMode'] = $row['currency'] === 'RUB' && $row['vat'] === '' ? 'auto' : 'manual';
        foreach (self::MONEY as $key) {
            $value = str_replace(',', '.', preg_replace('/\s/u', '', $row[$key]));
            if ($value !== '' && ! preg_match('/^([+-]?)(\d{1,14})(?:\.(\d{1,2}))?$/D', $value, $parts)) {
                throw ValidationException::withMessages([$key => 'Введите сумму с точностью до двух знаков после запятой.']);
            }
            $row[$key] = $value === '' ? null : ((int) $parts[2] * 100 + (int) str_pad($parts[3] ?? '', 2, '0')) * ($parts[1] === '-' ? -1 : 1);
        }
        if ($row['vatMode'] === 'auto' && $row['base'] !== null) {
            $row['vat'] = intdiv($row['base'] * 122 + ($row['base'] < 0 ? -50 : 50), 100);
        }

        return $row;
    }

    private function validDate(string $value, bool $monthAllowed): bool
    {
        if ($monthAllowed && preg_match('/^('.implode('|', self::MONTHS).')\s+\d{4}$/iuD', $value)) {
            return true;
        }
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/D', $value, $parts)) {
            return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
        }
        if (preg_match('~^(\d{1,2})[./-](\d{1,2})[./-](\d{4}|\d{2})(?:\s*г\.?)?$~iuD', $value, $parts)) {
            return checkdate((int) $parts[2], (int) $parts[1], strlen($parts[3]) === 2 ? 2000 + (int) $parts[3] : (int) $parts[3]);
        }

        return false;
    }
}
