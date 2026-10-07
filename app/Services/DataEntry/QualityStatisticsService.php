<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntry\ReportEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QualityStatisticsService
{
    public function tables(): array
    {
        return config('data_entry.forms.quality_daily.tables');
    }

    public function filters(array $query): array
    {
        $today = CarbonImmutable::today();
        $input = array_replace([
            'period' => 'month', 'date' => $today->toDateString(), 'month' => $today->format('Y-m'),
            'from' => $today->startOfMonth()->toDateString(), 'to' => $today->toDateString(),
            'view' => 'auto', 'status' => 'all',
        ], $query);
        $rules = [
            'period' => ['required', Rule::in(['day', 'month', 'range'])],
            'date' => ['exclude_unless:period,day', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'month' => ['exclude_unless:period,month', 'required', 'date_format:Y-m', 'regex:/^(19|20|21)\d{2}-\d{2}$/'],
            'from' => ['exclude_unless:period,range', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'to' => ['exclude_unless:period,range', 'required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:2100-12-31'],
            'view' => ['required', Rule::in(['auto', 'tables', 'calendar'])],
            'status' => ['required', Rule::in(['all', 'completed', 'draft'])],
            'day' => ['nullable', 'date_format:Y-m-d'],
        ];
        foreach (array_keys($this->tables()) as $key) {
            $rules[$key.'_page'] = ['nullable', 'integer', 'min:1', 'max:100000'];
        }
        $filters = Validator::make($input, $rules, [], [
            'period' => 'период', 'date' => 'дата', 'month' => 'месяц', 'from' => 'начало периода',
            'to' => 'конец периода', 'view' => 'вид отображения', 'status' => 'статус', 'day' => 'выбранный день',
        ])->validate();
        [$from, $to] = match ($filters['period']) {
            'day' => [$filters['date'], $filters['date']],
            'month' => [
                $filters['month'].'-01',
                CarbonImmutable::parse($filters['month'].'-01')->endOfMonth()->toDateString(),
            ],
            default => [$filters['from'], $filters['to']],
        };
        if (CarbonImmutable::parse($from)->diffInDays($to) > 365) {
            throw ValidationException::withMessages(['to' => 'Выберите период не более 366 дней.']);
        }
        if (isset($filters['day']) && ($filters['day'] < $from || $filters['day'] > $to)) {
            throw ValidationException::withMessages(['day' => 'Выбранный день должен входить в период.']);
        }

        return array_replace($filters, [
            'from' => $from, 'to' => $to,
            'date' => $filters['date'] ?? $filters['day'] ?? $from,
            'month' => $filters['month'] ?? substr($from, 0, 7),
            'display' => $filters['view'] === 'auto' ? ($from === $to ? 'tables' : 'calendar') : $filters['view'],
        ]);
    }

    /** @return array{days: array<string, int>, categories: array<string, int>, total: int, with_records: int, without_records: int} */
    public function summary(array $filters): array
    {
        $days = [];
        for ($day = CarbonImmutable::parse($filters['from']); $day->toDateString() <= $filters['to']; $day = $day->addDay()) {
            $days[$day->toDateString()] = 0;
        }
        $categories = [];
        foreach (array_keys($this->tables()) as $key) {
            $counts = $this->query($key, $filters)->select('reports.report_date')
                ->selectRaw('COUNT(*) AS row_count')->groupBy('reports.report_date')->pluck('row_count', 'report_date');
            $categories[$key] = (int) $counts->sum();
            foreach ($counts as $date => $count) {
                $days[CarbonImmutable::parse($date)->toDateString()] += (int) $count;
            }
        }
        $withRecords = count(array_filter($days));

        return [
            'days' => $days, 'categories' => $categories, 'total' => array_sum($days),
            'with_records' => $withRecords, 'without_records' => count($days) - $withRecords,
        ];
    }

    /** @return LengthAwarePaginator<int, ReportEntry> */
    public function rows(string $key, array $filters): LengthAwarePaginator
    {
        $query = $this->query($key, $filters);
        $table = $query->getModel()->getTable();
        $pageName = $key.'_page';
        $columns = [$table.'.*', 'reports.report_date', 'reports.status as report_status', 'divisions.name as division_name'];
        if (isset($this->tables()[$key]['fields']['nomen_division_id'])) {
            $query->leftJoin('nomen_divisions', 'nomen_divisions.id', '=', $table.'.nomen_division_id');
            $columns[] = 'nomen_divisions.name as nomen_division_name';
        }

        return $query->leftJoin('divisions', 'divisions.id', '=', 'assignments.division_id')
            ->select($columns)
            ->orderBy('reports.report_date')->orderBy('reports.id')->orderBy($table.'.position')->orderBy($table.'.id')
            ->paginate(20, ['*'], $pageName, (int) ($filters[$pageName] ?? 1))
            ->appends($this->queryParameters($filters))->fragment('quality-details');
    }

    public function queryParameters(array $filters): array
    {
        return array_intersect_key($filters, array_flip(['period', 'date', 'month', 'from', 'to', 'view', 'status', 'day']));
    }

    public function calendarMonths(array $days): array
    {
        $months = [];
        foreach ($days as $date => $count) {
            $month = substr($date, 0, 7);
            if (isset($months[$month])) {
                continue;
            }
            $start = CarbonImmutable::parse($month.'-01');
            $cells = array_fill(0, $start->dayOfWeekIso - 1, null);
            for ($day = $start; $day->month === $start->month; $day = $day->addDay()) {
                $key = $day->toDateString();
                $cells[] = [
                    'date' => $key, 'number' => $day->day, 'count' => $days[$key] ?? null,
                    'label' => $day->format('d.m.Y'),
                ];
            }
            $months[$month] = ['label' => $start->locale('ru')->translatedFormat('F Y'), 'cells' => $cells];
        }

        return array_values($months);
    }

    /** @return Builder<ReportEntry> */
    private function query(string $key, array $filters): Builder
    {
        /** @var class-string<ReportEntry> $model */
        $model = $this->tables()[$key]['model'];
        $query = $model::query();

        return $query->join('data_entry_reports as reports', 'reports.id', '=', $query->getModel()->getTable().'.report_id')
            ->join('data_entry_assignments as assignments', 'assignments.id', '=', 'reports.assignment_id')
            ->where('assignments.form_key', 'quality_daily')
            ->where('reports.report_date', '>=', $filters['from'])
            ->where('reports.report_date', '<', CarbonImmutable::parse($filters['to'])->addDay()->toDateString())
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('reports.status', $filters['status']));
    }
}
