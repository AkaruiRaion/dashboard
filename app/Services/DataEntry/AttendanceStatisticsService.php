<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\Division;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceStatisticsService
{
    public function filters(array $query): array
    {
        $today = CarbonImmutable::today();
        $input = array_replace([
            'period' => 'month', 'date' => $today->toDateString(), 'month' => $today->format('Y-m'),
            'from' => $today->startOfMonth()->toDateString(), 'to' => $today->toDateString(), 'division_id' => null,
        ], $query);
        $filters = Validator::make($input, [
            'period' => ['required', Rule::in(['day', 'month', 'range'])],
            'date' => ['exclude_unless:period,day', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'month' => ['exclude_unless:period,month', 'required', 'date_format:Y-m', 'regex:/^(19|20)\d{2}-\d{2}$|^2100-\d{2}$/'],
            'from' => ['exclude_unless:period,range', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'to' => ['exclude_unless:period,range', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:2100-12-31'],
            'division_id' => ['nullable', 'integer', Rule::exists('divisions', 'id')],
        ], [], ['period' => 'Период', 'date' => 'Дата', 'month' => 'Месяц', 'from' => 'Начало периода', 'to' => 'Конец периода', 'division_id' => 'Подразделение'])->validate();
        [$from, $to] = match ($filters['period']) {
            'day' => [$filters['date'], $filters['date']],
            'month' => [$filters['month'].'-01', CarbonImmutable::parse($filters['month'].'-01')->endOfMonth()->toDateString()],
            default => [$filters['from'], $filters['to']],
        };
        if (CarbonImmutable::parse($from)->diffInDays($to) > 365) {
            throw ValidationException::withMessages(['to' => 'Выберите период не более 366 дней.']);
        }

        return array_replace($filters, [
            'from' => $from, 'to' => $to, 'date' => $filters['date'] ?? $from,
            'month' => $filters['month'] ?? substr($from, 0, 7),
        ]);
    }

    public function summary(array $filters): array
    {
        $base = DB::table('data_entry_reports as reports')
            ->join('data_entry_assignments as assignments', 'assignments.id', '=', 'reports.assignment_id')
            ->where('assignments.form_key', 'attendance_daily')
            ->where('reports.report_date', '>=', $filters['from'])
            ->where('reports.report_date', '<', CarbonImmutable::parse($filters['to'])->addDay()->toDateString())
            ->when($filters['division_id'] ?? null, fn (Builder $query, $id) => $query->where('assignments.division_id', $id));
        $drafts = (clone $base)->where('reports.status', 'draft')->count();
        $completed = (clone $base)->where('reports.status', 'completed')->count();
        $valid = (clone $base)->join('entry_attendance as entries', 'entries.report_id', '=', 'reports.id')
            ->where('reports.status', 'completed')
            ->whereNotNull('entries.plan')->whereNotNull('entries.actual')->whereNotNull('entries.unexcused')
            ->where('entries.plan', '>=', 0)->where('entries.actual', '>=', 0)->where('entries.unexcused', '>=', 0)
            ->whereColumn('entries.actual', '<=', 'entries.plan')
            ->whereRaw('entries.actual + entries.unexcused <= entries.plan');
        $aggregate = 'SUM(entries.plan) AS plan, SUM(entries.actual) AS actual, SUM(entries.unexcused) AS unexcused, COUNT(*) AS reports';
        $daily = (clone $valid)->select('reports.report_date')->selectRaw($aggregate)
            ->groupBy('reports.report_date')->orderBy('reports.report_date')->get()
            ->mapWithKeys(fn (object $row): array => [CarbonImmutable::parse($row->report_date)->toDateString() => $this->metrics((array) $row)]);
        $divisions = (clone $valid)->join('divisions', 'divisions.id', '=', 'assignments.division_id')
            ->select(['divisions.id', 'divisions.name'])->selectRaw($aggregate)
            ->groupBy('divisions.id', 'divisions.name')->get()
            ->map(fn (object $row): array => ['id' => $row->id, 'name' => $row->name, ...$this->metrics((array) $row)])
            ->sortBy([['rate', 'asc'], ['name', 'asc']])->values()->all();
        $days = [];
        for ($day = CarbonImmutable::parse($filters['from']); $day->toDateString() <= $filters['to']; $day = $day->addDay()) {
            $date = $day->toDateString();
            $days[] = ['date' => $date, 'label' => $day->format('d.m.Y'), ...($daily->get($date) ?? [
                'plan' => null, 'actual' => null, 'absent' => null, 'unexcused' => null, 'other' => null, 'rate' => null, 'reports' => 0,
            ])];
        }
        $totals = $this->metrics([
            'plan' => $daily->sum('plan'), 'actual' => $daily->sum('actual'),
            'unexcused' => $daily->sum('unexcused'), 'reports' => $daily->sum('reports'),
        ]);

        return [
            'totals' => $totals, 'days' => $days, 'divisions' => $divisions,
            'days_with_data' => $daily->count(), 'drafts' => $drafts,
            'invalid' => $completed - $totals['reports'],
            'division_name' => empty($filters['division_id']) ? 'Все подразделения' : Division::query()->findOrFail($filters['division_id'])->name,
        ];
    }

    private function metrics(array $row): array
    {
        $plan = (int) $row['plan'];
        $actual = (int) $row['actual'];
        $unexcused = (int) $row['unexcused'];

        return [
            'plan' => $plan, 'actual' => $actual, 'absent' => $plan - $actual,
            'unexcused' => $unexcused, 'other' => $plan - $actual - $unexcused,
            'rate' => $plan > 0 ? round(100 * $actual / $plan, 1) : null,
            'reports' => (int) $row['reports'],
        ];
    }
}
