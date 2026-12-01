<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FanScheduleQuery
{
    public function months(bool $latestOnly = false): Collection
    {
        $months = DB::table('fan_schedule_months')->orderByDesc('month')
            ->when($latestOnly, fn ($query) => $query->limit(1))->get(['month', 'as_of']);
        $rows = DB::table('fan_schedule_rows')->whereIn('month', $months->pluck('month'))
            ->orderBy('planned_date')->orderBy('model')->get(['month', 'model', 'plan', 'fact', 'planned_date', 'actual_date'])->groupBy('month');

        return $months->map(fn (object $month): array => [
            'month' => $month->month, 'asOf' => $month->as_of, 'rows' => $rows->get($month->month, collect())->values(),
        ]);
    }
}
