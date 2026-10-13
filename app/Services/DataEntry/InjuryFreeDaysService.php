<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntry\InjuryFreeEntry;
use App\Models\DataEntryReport;
use Carbon\CarbonImmutable;

class InjuryFreeDaysService
{
    public function today(): string
    {
        return CarbonImmutable::now(config('data_entry.timezone', 'Europe/Moscow'))->toDateString();
    }

    public function daysAt(int $days, string $reportedAt, string $date): int
    {
        return $days + (int) CarbonImmutable::parse($reportedAt, 'UTC')->diffInDays(CarbonImmutable::parse($date, 'UTC'));
    }

    /** @return array{days: int|null, date: string, reported_at: string|null} */
    public function summary(): array
    {
        $date = $this->today();
        $entry = InjuryFreeEntry::query()
            ->join('data_entry_reports as reports', 'reports.id', '=', 'entry_injury_free_days.report_id')
            ->join('data_entry_assignments as assignments', 'assignments.id', '=', 'reports.assignment_id')
            ->where('assignments.form_key', 'injury_free_days')
            ->where('reports.status', DataEntryReport::STATUS_COMPLETED)
            ->where('reports.report_date', '<', CarbonImmutable::parse($date)->addDay()->toDateString())
            ->whereNotNull('entry_injury_free_days.days')
            ->orderByDesc('reports.report_date')->orderByDesc('reports.updated_at')->orderByDesc('reports.id')
            ->select('entry_injury_free_days.*', 'reports.report_date as reported_at')->first();

        $reportedAt = $entry === null ? null : CarbonImmutable::parse($entry->reported_at)->toDateString();

        return [
            'days' => $entry === null ? null : $this->daysAt($entry->days, $reportedAt, $date),
            'date' => $date,
            'reported_at' => $reportedAt,
        ];
    }
}
