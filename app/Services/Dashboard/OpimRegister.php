<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OpimRegister
{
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
            'id' => $sheet['id'], 'name' => $sheet['name'], 'source' => $sheet['source'], 'asOf' => $sheet['asOf'],
            'rows' => array_map(fn (array $row): array => array_intersect_key($row, $columns), $sheet['rows']),
        ]);
    }

    public function sheet(int $id): array
    {
        return $this->decode(DB::table('opim_registers')->where('id', $id)->firstOrFail());
    }

    private function decode(object $sheet): array
    {
        return ['id' => (int) $sheet->id, 'name' => $sheet->name, 'source' => $sheet->source, 'asOf' => $sheet->as_of,
            'revision' => (int) $sheet->revision, 'fields' => json_decode($sheet->fields, true, flags: JSON_THROW_ON_ERROR),
            'rows' => json_decode($sheet->positions, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function engineKey(string $engine): string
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
        $rows[$index] = [...$record, 'id' => $position ?? (string) Str::uuid(), 'row' => $rows[$index]['row'] ?? null];
        $this->publish($sheet, $rows, $date, $revision);
    }

    /** @return array{added:int,skipped:int,replaced:int} */
    public function append(int $id, string $date, array $input, bool $replace = false): array
    {
        return DB::transaction(function () use ($id, $date, $input, $replace): array {
            $sheet = $this->decode(DB::table('opim_registers')->where('id', $id)->lockForUpdate()->firstOrFail());
            $rows = $sheet['rows'];
            $seen = [];
            foreach ($rows as $index => $row) {
                $seen[$this->engineKey($row['engine'])] = $index;
            }
            $skipped = $replaced = 0;
            foreach ($input as $line => $values) {
                $key = $this->engineKey((string) ($values['engine'] ?? ''));
                if (isset($seen[$key]) && ! $replace) {
                    $skipped++;

                    continue;
                }
                try {
                    $index = $seen[$key] ?? count($rows);
                    $position = $this->position($sheet, $values);
                    if (isset($rows[$index])) {
                        $replaced++;
                    }
                    $rows[$index] = [...$position, 'id' => $rows[$index]['id'] ?? (string) Str::uuid(), 'row' => $line];
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['workbook' => "Строка $line. ".collect($e->errors())->flatten()->first()]);
                }
                $seen[$key] = $index;
            }
            $added = count($rows) - count($sheet['rows']);
            if ($added + $replaced > 0) {
                $this->publish($sheet, $rows, $date, $sheet['revision']);
            }

            return compact('added', 'skipped', 'replaced');
        }, 3);
    }

    private function publish(array $sheet, array $rows, string $date, int $revision): void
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

    private function position(array $sheet, array $values): array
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
        if ($monthAllowed && preg_match('/^(январь|февраль|март|апрель|май|июнь|июль|август|сентябрь|октябрь|ноябрь|декабрь)\s+20\d{2}$/iuD', $value)) {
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
