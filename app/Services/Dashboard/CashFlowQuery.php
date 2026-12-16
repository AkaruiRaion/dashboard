<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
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
        $running = [];
        $opening = null;
        foreach (json_decode($record->periods, true, flags: JSON_THROW_ON_ERROR) as $index => $period) {
            $banks = [];
            $balance = null;
            foreach ($period['accounts'] as $account) {
                foreach ($account['amounts'] as $value) {
                    if ($value !== null) {
                        $bank = $account['bank'];
                        $banks[$bank] = ($banks[$bank] ?? BigDecimal::zero())->plus((string) $value);
                        $balance = ($balance ?? BigDecimal::zero())->plus((string) $value);
                    }
                }
            }

            $balance = $balance?->toFloat();
            if ($index === 0) {
                $opening = $balance;
            }
            $month = ['index' => $index, 'date' => $period['date'], 'balance' => $balance];
            foreach (['inflow', 'outflow'] as $flow) {
                $fact = $period[$flow];
                $plan = $period['plans'][$flow] ?? null;
                $month[$flow] = $fact;
                if ($details && $index) {
                    foreach (['fact' => $fact, 'plan' => $plan] as $metric => $value) {
                        $running[$flow][$metric] = $value === null || ($index > 1 && ! isset($running[$flow][$metric]))
                            ? null : ($running[$flow][$metric] ?? BigDecimal::zero())->plus((string) $value);
                    }
                    $month['metrics'][$flow] = [
                        'month' => $this->metrics($plan, $fact),
                        'year' => $this->metrics($running[$flow]['plan'], $running[$flow]['fact']),
                    ];
                }
            }
            if ($balance === null && $period['inflow'] === null && $period['outflow'] === null && empty($period['plans']) && empty($period['hasDetails'])) {
                continue;
            }

            $month['net'] = $period['inflow'] === null || $period['outflow'] === null ? null
                : (string) BigDecimal::of((string) $period['inflow'])->minus((string) $period['outflow']);
            if ($details) {
                $month['opening'] = $opening;
                $month['banks'] = (object) array_map(fn (BigDecimal $value): float => $value->toFloat(), $banks);
            }
            $months[] = $month;
        }

        $articles = $details ? json_decode($record->articles, true, flags: JSON_THROW_ON_ERROR) : [];
        foreach ($articles as &$article) {
            unset($article['offsets']);
        }
        unset($article);

        return ['year' => $record->year, 'years' => $details ? DB::table('cash_flow_statements')->orderByDesc('year')->pluck('year') : [], 'months' => $months, 'articles' => $articles];
    }

    /** @return array{plan:?string,fact:?string,deviation:?string,execution:?string} */
    private function metrics(mixed $plan, mixed $fact): array
    {
        $plan = $plan === null ? null : (string) $plan;
        $fact = $fact === null ? null : (string) $fact;
        $deviation = $execution = null;
        if ($plan !== null && $fact !== null) {
            $amount = BigDecimal::of($fact);
            $deviation = (string) $amount->minus($plan);
            if (BigDecimal::of($plan)->isPositive()) {
                $execution = (string) $amount->multipliedBy(100)->dividedBy($plan, 2, RoundingMode::HalfUp);
            }
        }

        return compact('plan', 'fact', 'deviation', 'execution');
    }
}
