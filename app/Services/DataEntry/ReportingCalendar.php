<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportingCalendar
{
    public const ZONE = 'Europe/Moscow';

    public const CUTOFF_HOUR = 9;

    public function latestReportingDate(): ?string
    {
        return $this->latestWorkingDate(config('data_entry.launch_date') ?? '9999-12-31');
    }

    public function latestWorkingDate(?string $since = null): ?string
    {
        return DB::table('enterprise_calendar_days')->where('working', true)
            ->where('date', '<', now(self::ZONE)->toDateString())
            ->when($since, fn ($query) => $query->where('date', '>=', $since))->max('date');
    }

    public function previousReportingDate(string $date): ?string
    {
        $expected = CarbonImmutable::parse($date, self::ZONE)->subDay();
        $days = DB::table('enterprise_calendar_days')->where('date', '<', $date)->orderByDesc('date')->cursor();
        foreach ($days as $day) {
            if ($day->date !== $expected->toDateString()) {
                return null;
            }
            if ($day->working) {
                return $day->date;
            }
            $expected = $expected->subDay();
        }

        return null;
    }

    public function entryDate(): string
    {
        $now = CarbonImmutable::now(self::ZONE);
        $today = $now->toDateString();
        $working = DB::table('enterprise_calendar_days')->where('date', $today)->value('working');
        if ($working && $now->hour >= self::CUTOFF_HOUR) {
            return $today;
        }

        return $this->latestReportingDate() ?? $today;
    }

    public function cutoff(string $date): ?CarbonImmutable
    {
        $launch = config('data_entry.launch_date');
        $working = DB::table('enterprise_calendar_days')->where('date', $date)->value('working');
        $next = DB::table('enterprise_calendar_days')->where('working', true)->where('date', '>', $date)->min('date');
        if (! $launch || $date < $launch || ! $working || ! $next) {
            return null;
        }

        return CarbonImmutable::parse($next, self::ZONE)->setTime(self::CUTOFF_HOUR, 0);
    }

    public function assertOpen(string $date, CarbonImmutable $receivedAt): CarbonImmutable
    {
        $closes = $this->cutoff($date);
        if (! $closes) {
            throw ValidationException::withMessages(['report_date' => 'Для этой даты нет открытого отчётного дня. Проверьте дату запуска и календарь предприятия.']);
        }
        $opens = CarbonImmutable::parse($date, self::ZONE)->startOfDay();
        if ($receivedAt->lt($opens) || $receivedAt->gte($closes)) {
            throw ValidationException::withMessages(['report_date' => 'Период ввода закрыт. Срок сдачи: '.$closes->format('d.m.Y H:i').' МСК.']);
        }

        return $closes;
    }

    public function receivedAt(): CarbonImmutable
    {
        $receipt = request()->server('DASHBOARD_RECEIVED_AT') ?? request()->server('REQUEST_TIME_FLOAT');

        return is_numeric($receipt)
            ? CarbonImmutable::createFromTimestamp((float) $receipt, self::ZONE)
            : CarbonImmutable::now(self::ZONE);
    }
}
