<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PublishedAttendance
{
    /** @return array{rows:Collection,expected:int,expectedDays:int,reportStatuses:array,totals:?array{plan:int,actual:int}} */
    public function period(?string $from, ?string $to, ?int $division = null): array
    {
        $published = DB::table('daily_reports as d')
            ->join('daily_report_versions as v', 'v.daily_report_id', '=', 'd.id')
            ->whereBetween('d.report_date', [$from, $to])
            ->when($division, fn ($q, $id) => $q->where('d.division_id', $id))
            ->selectRaw('MAX(v.id) as version_id')->groupBy('d.id');

        $rows = DB::table('entry_attendance as a')
            ->join('published_report_forms as f', 'f.form_version_id', '=', 'a.form_version_id')
            ->joinSub($published, 'current_versions', 'current_versions.version_id', '=', 'f.daily_report_version_id')
            ->join('daily_report_versions as v', 'v.id', '=', 'f.daily_report_version_id')
            ->join('daily_reports as d', 'd.id', '=', 'v.daily_report_id')
            ->orderBy('d.report_date')->orderBy('v.division_name')
            ->get(['d.division_id', 'd.report_date', 'v.division_name', 'a.plan', 'a.actual', 'a.absent', 'a.unexcused', 'a.comment']);

        $expected = 0;
        $expectedDates = [];
        $statuses = [];
        if ($from && config('data_entry.launch_date')) {
            $reports = DB::table('daily_reports')->whereBetween('report_date', [$from, $to])
                ->when($division, fn ($q, $id) => $q->where('division_id', $id))->get()
                ->keyBy(fn ($row): string => $row->division_id.'.'.$row->report_date);
            $represented = $rows->keyBy(fn ($row): string => $row->division_id.'.'.$row->report_date);
            foreach ($reports as $report) {
                if (! $report->attendance_required) {
                    continue;
                }
                $expected++;
                $expectedDates[$report->report_date] = true;
                if ($report->closure_status !== 'completed' && ! $represented->has($report->division_id.'.'.$report->report_date)) {
                    $statuses[] = [
                        'division_id' => $report->division_id, 'division_name' => $report->division_name, 'date' => $report->report_date,
                        'status' => $report->closure_status, 'eligible' => $report->eligible_forms, 'required' => $report->expected_forms,
                    ];
                }
            }
            $days = DB::table('enterprise_calendar_days')->where('working', true)
                ->whereBetween('date', [max($from, config('data_entry.launch_date')), min($to, now(ReportingCalendar::ZONE)->toDateString())])
                ->orderBy('date')->pluck('date');
            $assignments = DataEntryAssignment::query()->where('form_key', 'attendance_daily')->where('is_active', true)
                ->with('division:id,name')->when($division, fn ($q, $id) => $q->where('division_id', $id))->get();
            foreach ($assignments as $assignment) {
                $first = $assignment->created_at->timezone(ReportingCalendar::ZONE)->toDateString();
                foreach ($days as $day) {
                    $key = $assignment->division_id.'.'.$day;
                    $report = $reports->get($key);
                    if ($day < $first || $report?->closed_at !== null) {
                        continue;
                    }
                    $expected++;
                    $expectedDates[$day] = true;
                    if (! $represented->has($key)) {
                        $statuses[] = ['division_id' => $assignment->division_id, 'division_name' => $assignment->division->name,
                            'date' => $day, 'status' => 'pending'];
                    }
                }
            }
        }

        return [
            'rows' => $rows, 'expected' => $expected, 'expectedDays' => count($expectedDates),
            'reportStatuses' => collect($statuses)->sortBy([['date', 'desc'], ['division_name', 'asc']])->values()->all(),
            'totals' => $rows->isEmpty() ? null : ['plan' => $rows->sum('plan'), 'actual' => $rows->sum('actual')],
        ];
    }
}
