<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MonthlyRegisterEntry
{
    public function __construct(private readonly CashFlowImport $cash, private readonly ServiceKpiWorkbook $kpi) {}

    public function grid(string $kind, int $year, int $month): array
    {
        $cells = [];
        if ($kind === 'cash_entry') {
            $rows = $this->cash->sheet($year);
            foreach (array_slice($rows, 1, null, true) as $key => $row) {
                if ($month === 0 && $row[0] !== 'Остатки') {
                    continue;
                }
                $value = $row[3 + $month];
                if (! is_array($value)) {
                    $cells[$key] = ['label' => $row[0].' · '.$row[2], 'value' => $value];
                }
            }
        } else {
            $record = DB::table('service_kpi_registers')->where('year', $year)->first()
                ?? DB::table('service_kpi_registers')->orderByDesc('year')->firstOrFail();
            $books = array_values(array_filter(ServiceKpiRegister::books($record), fn ($b) => ! empty($b['months'])));
            $latest = end($books);
            $index = false;
            if ((int) $record->year === $year) {
                foreach ($books as $candidate) {
                    $column = array_search(ServiceKpiRegister::MONTHS[$month - 1], $candidate['months'], true);
                    if ($column !== false) {
                        $latest = $candidate;
                        $index = $column;
                        break;
                    }
                }
            }
            $rows = [1 => [ServiceKpiWorkbook::CODE_HEADER, 'Показатель', ServiceKpiRegister::MONTHS[$month - 1]]];
            foreach ($latest['services'] as $group) {
                $rows[] = [$group['name']];
                foreach ($group['rows'] as $indicator) {
                    $key = array_key_last($rows) + 1;
                    $value = $index === false ? null : $indicator['values'][$index];
                    $cells[$key] = ['label' => $group['name'].' · '.$indicator['number'].' · '.$indicator['name'], 'value' => $value];
                    $rows[$key] = [$indicator['indicator_code'], $indicator['name'], $value];
                }
            }
        }
        $version = hash('sha256', json_encode([$year, $month, $cells], JSON_THROW_ON_ERROR));

        return compact('cells', 'rows', 'version');
    }

    public function save(string $kind, int $year, int $month, string $version, array $values): void
    {
        DB::transaction(function () use ($kind, $year, $month, $version, $values): void {
            if ($kind === 'cash_entry') {
                DB::table('cash_flow_statements')->where('year', 2026)->lockForUpdate()->firstOrFail();
                DB::table('cash_flow_statements')->where('year', $year)->lockForUpdate()->first();
            } else {
                app(ServiceKpiRegister::class)->lockForPublication();
            }
            $grid = $this->grid($kind, $year, $month);
            if ($grid['version'] !== $version || array_diff_key($grid['cells'], $values) || array_diff_key($values, $grid['cells'])) {
                throw ValidationException::withMessages(['version' => 'Данные месяца изменились или форма получена не полностью. Откройте месяц заново.']);
            }
            $rows = $grid['rows'];
            foreach ($values as $key => $value) {
                $rows[$key][$kind === 'cash_entry' ? 3 + $month : 2] = $value;
            }
            if ($kind === 'cash_entry') {
                $this->cash->apply($year, $rows);
            } else {
                $result = $this->kpi->publishRows($year, 'Ручной ввод', $rows, true);
                if ($result['empty'] !== []) {
                    throw ValidationException::withMessages(['values' => 'Введите хотя бы одно значение KPI.']);
                }
            }
        }, 3);
    }
}
