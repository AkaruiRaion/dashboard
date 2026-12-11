<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceKpiQuery
{
    public function report(?int $year = null, ?int $month = null, ?string $service = null, bool $overview = false): ?array
    {
        $register = DB::table('service_kpi_registers')->when($year, fn ($q) => $q->where('year', $year))->orderByDesc('year')->first();
        if (! $register) {
            return null;
        }
        $groups = $options = $months = $segments = [];
        $books = ServiceKpiRegister::books($register);
        $baseIds = [];
        $groupKey = static fn (array $group): string => isset($group['group_code'])
            ? 'code:'.strtolower($group['group_code'])
            : 'name:'.mb_strtolower(preg_replace('/\s+/u', ' ', trim($group['name'])));
        foreach ($books[0]['services'] as $original) {
            $baseIds[$groupKey($original)] = $original['id'];
        }
        foreach ($books as $book) {
            foreach ($book['months'] as $index => $label) {
                $m = array_search($label, ServiceKpiRegister::MONTHS, true) + 1;
                $months[$m] = $label;
                $segments[$m] ??= [];
                foreach ($book['services'] as $source) {
                    $key = $groupKey($source);
                    $fallbackId = ($source['group_code'] ?? null) === $source['id'] ? $source['id']
                        : 's'.substr(hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', trim($source['name'])))), 0, 18);
                    $options[$key] ??= ['id' => $baseIds[$key] ?? $fallbackId, 'name' => $source['name']];
                    $id = $options[$key]['id'];
                    if (($service !== null && $id !== $service) || ($month !== null && $month !== $m)) {
                        continue;
                    }
                    $groups[$key] ??= [...$options[$key], 'periods' => [], 'sum' => 0.0, 'count' => 0, 'low' => 0, 'deviating' => false];
                    $group = &$groups[$key];
                    $values = $rows = [];
                    foreach ($source['rows'] as $row) {
                        $v = $row['values'][$index];
                        if ($v !== null) {
                            $values[] = $v;
                        }
                        if (! $overview) {
                            $rows[] = ['row' => $row['row'], 'name' => $row['name'], 'number' => $row['number'], 'value' => $v,
                                'code' => $row['indicator_code'] ?? null,
                                'source' => $row['source'] ?? null,
                                'heading' => $row['heading'] ?? ! count(array_filter($row['values'], 'is_numeric'))];
                        }
                    }
                    $sum = array_sum($values);
                    $n = count($values);
                    $avg = $n ? $sum / $n : null;
                    $group['sum'] += $sum;
                    $group['count'] += $n;
                    $group['low'] += count(array_filter($values, fn (float $v): bool => $v < 98));
                    $group['deviating'] = $group['deviating'] || ($n && min($values) < 100);
                    if ($overview && $avg !== null && $avg < 100) {
                        $segments[$m][] = ['name' => $source['name'], 'average' => $avg];
                    }
                    if (! $overview) {
                        $group['periods'][$m] = ['file' => $book['file'], 'sheet' => $book['sheet'], 'column' => chr(65 + $book['columns'][$index]),
                            'average' => $avg, 'rows' => $rows];
                    }
                    unset($group);
                }
            }
        }
        if ($month !== null && ! isset($months[$month])) {
            throw ValidationException::withMessages(['month' => 'За выбранный месяц нет регистра KPI.']);
        }
        if ($service !== null && ! in_array($service, array_column($options, 'id'), true)) {
            throw ValidationException::withMessages(['service' => 'Служба отсутствует в выбранном регистре.']);
        }
        ksort($months);
        $count = array_sum(array_column($groups, 'count'));
        $summary = ['year' => (int) $register->year, 'months' => $months, 'average' => $count ? array_sum(array_column($groups, 'sum')) / $count : null,
            'count' => $count, 'low' => array_sum(array_column($groups, 'low')), 'deviating' => count(array_filter(array_column($groups, 'deviating'))), 'serviceCount' => count($groups)];
        if ($overview) {
            foreach ($segments as &$column) {
                usort($column, fn (array $a, array $b): int => $a['average'] <=> $b['average']);
            }

            return [...$summary, 'segments' => $segments];
        }

        return [...$summary, 'matrix' => array_values(array_map(fn (array $group): array => [
            'id' => $group['id'], 'name' => $group['name'], 'periods' => $group['periods'],
            'average' => $group['count'] ? $group['sum'] / $group['count'] : null,
        ], $groups)), 'options' => array_values($options), 'years' => DB::table('service_kpi_registers')->orderByDesc('year')->pluck('year')];
    }
}
