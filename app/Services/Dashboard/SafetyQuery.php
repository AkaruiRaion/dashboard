<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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
        $events = $this->activeEvents($to, $division)->orderByDesc('event_date')->orderByDesc('id')
            ->get(['id', 'event_number', 'event_date', 'description', 'severity', 'equipment', 'causes',
                'measures', 'source_label', 'source_note', 'division_id', 'division_name', 'report_date']);
        $timeline = $events->whereBetween('event_date', [$from, $to])->values();
        $last = $events->first()?->event_date;

        return [
            'lastDate' => $last, 'days' => $last ? (int) CarbonImmutable::parse($last, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC')) : null,
            'count' => $timeline->count(), 'reportCount' => $reportCount,
            'timeline' => $timeline->all(), 'events' => $withJournal ? $events->all() : [],
        ];
    }

    public function activeEvents(?string $through = null, ?int $division = null): Builder
    {
        $ranked = $this->candidates($through, $division)->select('events.*')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY COALESCE(CAST(division_id AS CHAR), division_name, ''), LOWER(event_number)
                ORDER BY CASE WHEN report_date IS NULL THEN 1 ELSE 0 END, report_date DESC, id DESC) as journal_rank");

        return DB::query()->fromSub($ranked, 'ranked_events')->where('journal_rank', 1);
    }

    public function excludeEarlierCopies(int $id): void
    {
        $events = $this->candidates();
        $scope = "COALESCE(CAST(division_id AS CHAR), division_name, '')";
        $target = (clone $events)->where('id', $id)->first(['id', 'event_number', DB::raw("$scope as division_key")]);
        if ($target === null) {
            return;
        }
        $copies = $events->where('id', '<>', $id)->whereRaw("$scope = ?", [$target->division_key])
            ->whereRaw('LOWER(event_number) = LOWER(?)', [$target->event_number])->get(['id', 'publication_report_id', 'journal_key']);
        if ($copies->isNotEmpty()) {
            DB::table('safety_event_journal_exclusions')->insertOrIgnore($copies->map(fn (object $row): array => [
                'event_id' => $row->id, 'report_id' => $row->publication_report_id, 'journal_key' => $row->journal_key,
            ])->all());
        }
    }

    private function candidates(?string $through = null, ?int $division = null): Builder
    {
        $latest = DB::table('daily_report_versions')->groupBy('daily_report_id')->selectRaw('MAX(id) as id');
        $columns = ['e.id', 'e.event_number', 'e.event_date', 'e.description', 'e.severity', 'e.equipment',
            'e.causes', 'e.measures', 'e.source_label', 'e.source_note', 'e.form_version_id', 'e.historical_source', 'e.journal_key'];
        $published = DB::table('entry_safety_events as e')
            ->join('published_report_forms as p', 'p.form_version_id', '=', 'e.form_version_id')
            ->joinSub($latest, 'current_version', 'current_version.id', '=', 'p.daily_report_version_id')
            ->join('daily_report_versions as v', 'v.id', '=', 'current_version.id')
            ->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id')
            ->join('form_versions as f', 'f.id', '=', 'e.form_version_id')
            ->join('data_entry_revisions as revision', 'revision.id', '=', 'f.revision_id')
            ->when($through, fn (Builder $q) => $q->where('r.report_date', '<=', $through))
            ->when($division, fn (Builder $q) => $q->where('r.division_id', $division))
            ->select([...$columns, 'r.division_id', 'v.division_name', 'r.report_date', 'revision.report_id as publication_report_id']);
        $historical = DB::table('entry_safety_events as e')->whereNull(['e.report_id', 'e.form_version_id', 'e.deleted_at'])
            ->leftJoin('divisions as d', 'd.name', '=', 'e.historical_division')
            ->leftJoin('divisions as mapped', 'mapped.id', '=', 'e.historical_division_id')
            ->when($through, fn (Builder $q) => $q->where('e.event_date', '<=', $through))
            ->when($division, fn (Builder $q) => $q->whereRaw('COALESCE(e.historical_division_id, d.id) = ?', [$division]))
            ->select($columns)->selectRaw('COALESCE(e.historical_division_id, d.id) as division_id,
                COALESCE(e.historical_division, mapped.name) as division_name, NULL as report_date, NULL as publication_report_id');

        return DB::query()->fromSub($published->unionAll($historical), 'events')
            ->whereNotExists(fn (Builder $query) => $query->from('safety_event_journal_exclusions')
                ->where(fn (Builder $query) => $query->whereColumn('event_id', 'events.id')
                    ->orWhere(fn (Builder $query) => $query->whereColumn('report_id', 'events.publication_report_id')
                        ->whereColumn('journal_key', 'events.journal_key'))));
    }
}
