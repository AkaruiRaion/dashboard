<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;

class ServiceKpiWorkbook extends XlsxWorksheet
{
    public const string SHEET = 'Лист1';

    protected const bool PRESERVE_ROW_NUMBERS = true;

    protected const bool READ_PERCENT_STYLES = true;

    protected const bool READ_CACHED_FORMULAS = true;

    public function __construct(private readonly ServiceKpiRegister $register) {}

    public function template(int $year, bool $allMonths = false): array
    {
        $table = DB::table('service_kpi_registers');
        $record = (clone $table)->where('year', $year)->first() ?? $table->orderByDesc('year')->first();
        $books = $record ? ServiceKpiRegister::books($record) : [];
        $existing = ! $allMonths && $record && (int) $record->year === $year ? array_merge(...array_column($books, 'months')) : [];
        $months = array_values(array_diff(ServiceKpiRegister::MONTHS, $existing)) ?: ServiceKpiRegister::MONTHS;
        $latest = $books ? end($books) : [];
        $rows = [['№', 'Наименование показателя', ...$months]];
        foreach ($latest['services'] ?? [] as $group) {
            $rows[$group['row'] - 1] = [$group['name']];
            foreach ($group['rows'] as $row) {
                $rows[$row['row'] - 1] = [$row['number'], $row['name']];
            }
        }
        ksort($rows);

        return $rows;
    }

    public function publish(int $year, string $filename, string $path, bool $replace = false): array
    {
        $record = DB::table('service_kpi_registers')->where('year', $year)->first();
        $existing = $record ? array_merge(...array_column(ServiceKpiRegister::books($record), 'months')) : [];
        $rows = $this->read($path, $replace ? [] : array_map('mb_strtolower', $existing));

        return $this->publishRows($year, $filename, $rows, $replace);
    }

    public function publishRows(int $year, string $filename, array $rows, bool $replace): array
    {
        ksort($rows);
        $header = $rows[1] ?? [];
        unset($rows[1]);
        $months = [];
        for ($col = 2; $col <= ($header ? max(array_keys($header)) : 0); $col++) {
            $index = array_search(mb_strtolower(trim($header[$col] ?? '')), array_map('mb_strtolower', ServiceKpiRegister::MONTHS), true);
            if ($index === false || in_array(ServiceKpiRegister::MONTHS[$index], $months, true)) {
                $this->invalid('В первой строке с колонки C укажите названия месяцев без повторов и пропусков между колонками.');
            }
            $months[] = ServiceKpiRegister::MONTHS[$index];
        }
        if (! $months) {
            $this->invalid('Отсутствуют месяцы в заголовке листа «Лист1».');
        }
        $groups = $names = $numbers = [];
        $current = null;
        foreach ($rows as $line => $cells) {
            $number = trim($cells[0] ?? '');
            $name = trim($cells[1] ?? '');
            $data = array_filter($cells, fn ($v, $k): bool => $k >= 2 && trim((string) $v) !== '', ARRAY_FILTER_USE_BOTH);
            if ($number === '' && $name === '' && ! $data) {
                continue;
            }
            if (! $data && (($number === '') !== ($name === ''))) {
                $label = preg_replace('/\s+/u', ' ', $name !== '' ? $name : $number);
                if (preg_match('/^[\d.]+$/u', $label)) {
                    $this->invalid("Строка $line: укажите название показателя.");
                }
                if (isset($names[mb_strtolower($label)])) {
                    $this->invalid("Строка $line: служба «$label» повторяется.");
                }
                $names[mb_strtolower($label)] = true;
                $numbers = [];
                $current = $line;
                $groups[$line] = ['id' => (string) $line, 'row' => $line, 'name' => $label, 'rows' => []];

                continue;
            }
            if ($current === null || $number === '' || $name === '' || isset($numbers[$number])) {
                $this->invalid("Строка $line: проверьте службу, название и уникальность номера показателя в службе.");
            }
            if ($data && max(array_keys($data)) >= count($months) + 2) {
                $this->invalid("Строка $line: значение находится за пределами указанных месяцев.");
            }
            $numbers[$number] = true;
            $values = [];
            foreach (array_keys($months) as $i) {
                $value = $this->percentage($cells[$i + 2] ?? null, chr(67 + $i).$line);
                $values[] = $value;
            }
            $groups[$current]['rows'][] = ['row' => $line, 'number' => $number, 'name' => $name, 'values' => $values, 'heading' => ! count(array_filter($values, 'is_numeric'))];
        }
        if (! $groups) {
            $this->invalid('В книге отсутствуют строки служб и показателей.');
        }
        foreach ($groups as $group) {
            if ($group['rows'] === []) {
                $this->invalid('У службы «'.$group['name'].'» отсутствуют строки показателей.');
            }
        }

        return $this->register->append($year, ['file' => $filename, 'sheet' => self::SHEET, 'months' => $months, 'services' => array_values($groups)], $replace);
    }

    private function percentage(?string $raw, string $cell): ?float
    {
        $raw = trim($raw ?? '');
        if ($raw === '') {
            return null;
        }
        $number = str_replace(',', '.', trim(preg_replace('/%$/u', '', $raw)));
        if (! is_numeric($number) || ! is_finite((float) $number) || (float) $number < 0 || (float) $number > 100) {
            $this->invalid("В ячейке $cell ожидается число от 0 до 100%.");
        }

        return (float) $number;
    }
}
