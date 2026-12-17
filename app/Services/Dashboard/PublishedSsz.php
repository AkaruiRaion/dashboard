<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublishedSsz
{
    private function entries(string $side, ?string $from = null, ?string $to = null): Builder
    {
        $latest = DB::table('daily_reports as report')->join('daily_report_versions as version', 'version.daily_report_id', '=', 'report.id')
            ->when($from, fn ($query) => $query->where('report.report_date', '>=', $from))
            ->when($to, fn ($query) => $query->where('report.report_date', '<=', $to))
            ->groupBy('report.id')->selectRaw('MAX(version.id) as id');

        return DB::table('entry_ssz_'.$side.'s as entry')->join('published_report_forms as published', 'published.form_version_id', '=', 'entry.form_version_id')
            ->joinSub($latest, 'latest', 'latest.id', '=', 'published.daily_report_version_id')
            ->join('daily_report_versions as v', 'v.id', '=', 'latest.id')->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id');
    }

    public function recentDates(string $to): Collection
    {
        $excludedNames = DB::table('divisions')->pluck('name')->filter(SszWorkbook::excludesUnit(...))
            ->merge(SszWorkbook::EXCLUDED_UNITS)->unique();
        $dates = collect();
        foreach (['plan', 'fact'] as $side) {
            $entries = $this->entries($side, to: $to);
            if ($side === 'plan') {
                $entries->join('divisions as shop', 'shop.id', '=', 'entry.target_division_id')->whereNotIn('shop.name', $excludedNames);
            } else {
                $entries->whereNotIn('v.division_name', $excludedNames);
            }
            $dates = $dates->concat($entries->select('r.report_date')->distinct()->orderByDesc('r.report_date')->limit(7)->pluck('r.report_date'));
        }

        return $dates->unique();
    }

    /** @return Collection<int,array> */
    public function rows(string $from, string $to, ?int $divisionId = null): Collection
    {
        $plans = $this->entries('plan', $from, $to)->join('divisions as shop', 'shop.id', '=', 'entry.target_division_id')
            ->when($divisionId, fn ($query) => $query->where('entry.target_division_id', $divisionId))
            ->get(['entry.*', 'entry.target_division_id as division_id', 'r.report_date', 'shop.name as division_name', 'v.division_name as author']);
        $facts = $this->entries('fact', $from, $to)->when($divisionId, fn ($query) => $query->where('r.division_id', $divisionId))
            ->get(['entry.*', 'r.division_id', 'r.report_date', 'v.division_name']);
        $key = fn (object $row): string => $row->report_date.'|'.$row->division_id;
        $plans = $plans->groupBy($key);
        $facts = $facts->keyBy($key);
        $rows = collect();
        foreach ($plans->keys()->merge($facts->keys())->unique() as $id) {
            $fact = $facts->get($id);
            foreach ($plans->get($id, [null]) as $plan) {
                $rows->push($this->sourceRow($plan, $fact));
            }
        }

        return $rows->values();
    }

    private function sourceRow(?object $plan, ?object $fact): array
    {
        $base = $fact ?? $plan;
        $number = static fn (mixed $value): ?float => $value !== null ? (float) $value : null;
        $categories = [];
        foreach (config('data_entry.ssz_categories') as $key => $label) {
            $categories[] = [$label, $number($plan?->$key), $number($fact?->$key)];
        }
        $notes = static fn (string $field): string => collect([$plan?->$field, $fact?->$field])->filter(fn ($text): bool => filled($text))->unique()->implode("\n");
        $planValue = $number($plan?->plan);
        $factValue = $number($fact?->fact);

        return ['id' => 'daily:'.$base->report_date.':'.$base->division_id.':'.($plan?->id ?? 0), 'date' => $base->report_date,
            'formVersion' => max((int) $plan?->form_version_id, (int) $fact?->form_version_id), 'unit' => $base->division_name, 'divisionId' => $base->division_id, 'source' => 'daily', 'sheet' => 'Дневной отчёт', 'row' => null,
            'plan' => $planValue, 'fact' => $factValue, 'sourcePercent' => null, 'correction' => $number($fact?->correction ?? $plan?->correction),
            'planAuthor' => $plan?->author, 'factAuthor' => $fact?->division_name, 'planCorrection' => $number($plan?->correction), 'factCorrection' => $number($fact?->correction),
            'correctionReason' => $notes('correction_reason'), 'note' => $notes('deviation'), 'oun' => $notes('oun'), 'categories' => $categories];
    }
}
