<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DashboardStatisticsService
{
    public function filters(array $query): array
    {
        $today = CarbonImmutable::now(config('data_entry.timezone', 'Europe/Moscow'))->startOfDay();
        $preset = Validator::make($query + ['preset' => 'today'], [
            'preset' => ['required', Rule::in(['today', 'month', 'quarter', 'year', 'custom'])],
        ])->validate()['preset'];
        $input = $preset === 'custom' ? array_intersect_key($query, array_flip(['period', 'date', 'month', 'from', 'to'])) : [
            'period' => 'range',
            'from' => match ($preset) {
                'month' => $today->startOfMonth()->toDateString(),
                'quarter' => $today->startOfQuarter()->toDateString(),
                'year' => $today->startOfYear()->toDateString(),
                default => $today->toDateString(),
            },
            'to' => $today->toDateString(),
        ];
        $filters = app(AttendanceStatisticsService::class)->filters($input + [
            'period' => 'day', 'date' => $today->toDateString(), 'month' => $today->format('Y-m'),
            'from' => $today->startOfMonth()->toDateString(), 'to' => $today->toDateString(),
        ]);

        return $filters + ['preset' => $preset];
    }

    public function summary(array $filters): array
    {
        $quality = app(QualityStatisticsService::class)->summary($filters + ['status' => 'completed']);
        $quality['reports'] = DataEntryReport::query()->where('status', 'completed')
            ->where('report_date', '>=', $filters['from'])
            ->where('report_date', '<', CarbonImmutable::parse($filters['to'])->addDay()->toDateString())
            ->whereHas('assignment', fn ($query) => $query->where('form_key', 'quality_daily'))->count();

        return [
            'attendance' => app(AttendanceStatisticsService::class)->summary($filters),
            'quality' => $quality,
        ];
    }
}
