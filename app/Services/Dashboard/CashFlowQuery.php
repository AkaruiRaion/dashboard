<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Facades\DB;

class CashFlowQuery
{
    public function statement(bool $details = false, ?int $year = null): array
    {
        $columns = $details ? ['year', 'periods', 'articles'] : ['year', 'periods'];
        $record = DB::table('cash_flow_statements')->when($year, fn ($q) => $q->where('year', $year))->orderByDesc('year')->first($columns);
        if (! $record) {
            return ['year' => null, 'years' => [], 'months' => [], 'articles' => []];
        }

        $months = [];
        foreach (json_decode($record->periods, true, flags: JSON_THROW_ON_ERROR) as $index => $period) {
            $banks = [];
            foreach ($period['accounts'] as $account) {
                foreach ($account['amounts'] as $value) {
                    if ($value !== null) {
                        $bank = $account['bank'];
                        $banks[$bank] = ($banks[$bank] ?? 0) + $value;
                    }
                }
            }

            $balance = $banks === [] ? null : round(array_sum($banks), 6);
            if ($balance === null && $period['inflow'] === null && $period['outflow'] === null) {
                continue;
            }

            $month = ['index' => $index, 'date' => $period['date'], 'inflow' => $period['inflow'], 'outflow' => $period['outflow'], 'balance' => $balance];
            if ($details) {
                $month['banks'] = (object) $banks;
            }
            $months[] = $month;
        }

        return ['year' => $record->year, 'years' => $details ? DB::table('cash_flow_statements')->orderByDesc('year')->pluck('year') : [], 'months' => $months, 'articles' => $details ? json_decode($record->articles, true, flags: JSON_THROW_ON_ERROR) : []];
    }
}
