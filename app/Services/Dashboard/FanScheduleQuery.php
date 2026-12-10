<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FanScheduleQuery
{
    public function months(bool $latestOnly = false, ?string $selectedMonth = null): Collection
    {
        $months = DB::table('fan_schedule_months')->when($selectedMonth, fn ($query) => $query->where('month', $selectedMonth))->orderByDesc('month')
            ->when($latestOnly, fn ($query) => $query->limit(1))->get(['month', 'as_of']);
        $rows = DB::table('fan_schedule_rows')->whereIn('month', $months->pluck('month'))
            ->orderBy('planned_date')->orderBy('model')->get(['month', 'model', 'plan', 'fact', 'planned_date', 'actual_date', 'baseline_excluded_at'])->groupBy('month');

        $latest = DB::table('daily_report_versions')->selectRaw('MAX(id) as id')->groupBy('daily_report_id');
        $actuals = DB::table('daily_report_versions as v')->joinSub($latest, 'latest', 'latest.id', '=', 'v.id')
            ->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id')
            ->join('published_report_forms as p', 'p.daily_report_version_id', '=', 'v.id')
            ->join('entry_fan_facts as e', 'e.form_version_id', '=', 'p.form_version_id')
            ->groupBy('e.release_key', 'r.report_date')->selectRaw('e.release_key, r.report_date, SUM(e.quantity) as quantity, MAX(v.published_at) as updated_at')
            ->get()->concat(DB::table('entry_fan_facts')->whereNull(['report_id', 'form_version_id', 'deleted_at'])
            ->whereNotNull('report_date')->get(['release_key', 'report_date', 'quantity', 'report_date as updated_at']))
            ->groupBy('release_key');
        $asOf = $months->pluck('as_of', 'month');
        foreach ($rows as $month => $releases) {
            foreach ($releases as $release) {
                $baselineDate = $release->actual_date;
                if ($release->baseline_excluded_at !== null) {
                    $release->fact = null;
                    $release->actual_date = null;
                }
                unset($release->baseline_excluded_at);
                foreach ($actuals->get($release->planned_date.' | '.$release->model, []) as $daily) {
                    if ($baselineDate !== null && $daily->report_date <= $baselineDate) {
                        continue;
                    }
                    $release->fact = (int) $release->fact + (int) $daily->quantity;
                    if ($daily->quantity > 0) {
                        $release->actual_date = max($release->actual_date, $daily->report_date);
                    }
                    $asOf[$month] = max($asOf[$month], substr($daily->updated_at, 0, 10));
                }
            }
        }

        return $months->map(fn (object $month): array => [
            'month' => $month->month, 'asOf' => $asOf[$month->month], 'rows' => $rows->get($month->month, collect())->values(),
        ]);
    }
}
