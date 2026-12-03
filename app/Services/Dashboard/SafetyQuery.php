<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SafetyQuery
{
    public function overview(?string $from, ?string $to, ?string $reportDate): array
    {
        $summary = $this->period($from, $to);
        if ($to !== $reportDate) {
            $current = $this->period($reportDate, $reportDate, withJournal: false);
            $summary['days'] = $current['days'];
            $summary['lastDate'] = $current['lastDate'];
        }

        return $summary;
    }

    /** @return array{days:?int,lastDate:?string,count:?int,reportCount:int,events:array,timeline:array} */
    public function period(?string $from, ?string $to, ?int $division = null, bool $withJournal = true): array
    {
        $empty = ['lastDate' => null, 'days' => null, 'count' => null, 'reportCount' => 0, 'timeline' => [], 'events' => []];
        if (! $from || ! $to) {
            return $empty;
        }
        $latest = DB::table('daily_reports as r')->join('daily_report_versions as v', 'v.daily_report_id', '=', 'r.id')
            ->where('r.report_date', '<=', $to)
            ->when($division, fn ($query) => $query->where('r.division_id', $division))
            ->groupBy('r.id')->selectRaw('MAX(v.id) as id');
        $reports = DB::table('daily_report_versions as v')->joinSub($latest, 'latest', 'latest.id', '=', 'v.id')
            ->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id')
            ->join('published_report_forms as p', 'p.daily_report_version_id', '=', 'v.id')
            ->join('form_versions as f', 'f.id', '=', 'p.form_version_id')->where('f.form_key', 'safety_events');
        $reportCount = (clone $reports)->whereBetween('r.report_date', [$from, $to])->count();
        $columns = ['e.id', 'e.event_number', 'e.event_date', 'e.description', 'e.severity', 'e.equipment', 'e.causes',
            'e.measures', 'e.document_number', 'e.document_date', 'e.document_form', 'e.source_label',
            'e.source_note'];
        $historical = DB::table('entry_safety_events as e')->whereNotNull('e.historical_source')
            ->leftJoin('divisions as d', 'd.name', '=', 'e.historical_division')
            ->where('e.event_date', '<=', $to)
            ->when($division, fn ($q) => $q->whereRaw('COALESCE(e.historical_division_id, d.id) = ?', [$division]))
            ->select([...$columns, 'e.historical_division as division_name'])
            ->selectRaw('COALESCE(e.historical_division_id, d.id) as division_id')->get();
        $events = $reports->join('entry_safety_events as e', 'e.form_version_id', '=', 'f.id')
            ->orderByDesc('r.report_date')->orderByDesc('e.id')
            ->get([...$columns, 'r.division_id', 'v.division_name', 'r.report_date'])
            ->concat($historical)
            ->unique(fn ($event): string => ($event->division_id ?? $event->division_name).'/'.mb_strtolower($event->event_number))
            ->sortByDesc('event_date')->values();
        $timeline = $events->whereBetween('event_date', [$from, $to])->values();
        $last = $events->first()?->event_date;

        return [
            'lastDate' => $last, 'days' => $last ? (int) CarbonImmutable::parse($last, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC')) : null,
            'count' => $reportCount || $timeline->isNotEmpty() ? $timeline->count() : null, 'reportCount' => $reportCount,
            'timeline' => $timeline->all(), 'events' => $withJournal ? $events->all() : [],
        ];
    }
}
