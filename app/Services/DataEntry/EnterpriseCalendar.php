<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EnterpriseCalendar
{
    public const MIN_YEAR = 1000;

    public const MAX_YEAR = 9999;

    /** @return Generator<string, CarbonImmutable> */
    public function days(int $year): Generator
    {
        $first = CarbonImmutable::create($year, 1, 1, 0, 0, 0, ReportingCalendar::ZONE)->locale('ru');
        for ($day = $first; $day->year === $year; $day = $day->addDay()) {
            yield $day->toDateString() => $day;
        }
    }

    /** @return array<string, int|bool> */
    public function savedDays(int $year): array
    {
        return DB::table('enterprise_calendar_days')
            ->whereBetween('date', ["$year-01-01", "$year-12-31"])
            ->pluck('working', 'date')->all();
    }

    /** @return list<int> */
    public function years(): array
    {
        return DB::table('enterprise_calendar_days')->distinct()
            ->selectRaw('SUBSTR(date, 1, 4) as calendar_year')
            ->orderByDesc('calendar_year')->pluck('calendar_year')->map(fn ($year): int => (int) $year)->all();
    }

    /** @param list<string> $workingDates */
    public function save(int $year, array $workingDates): void
    {
        $working = array_fill_keys($workingDates, true);
        $rows = [];
        foreach ($this->days($year) as $date => $day) {
            $rows[$date] = ['date' => $date, 'working' => isset($working[$date])];
        }
        if ($working === [] || array_diff_key($working, $rows) !== []) {
            throw ValidationException::withMessages(['working_dates' => 'Отметьте рабочие даты выбранного года.']);
        }

        try {
            DB::transaction(function () use ($year, $rows): void {
                $saved = $this->savedDays($year);
                $missing = array_diff_key($rows, $saved);
                if ($missing === []) {
                    throw ValidationException::withMessages(['year' => 'Календарь на этот год уже заполнен.']);
                }
                if (! array_filter($saved) && ! in_array(true, array_column($missing, 'working'), true)) {
                    throw ValidationException::withMessages(['working_dates' => 'Отметьте хотя бы один рабочий день.']);
                }
                foreach (array_chunk($missing, 100) as $batch) {
                    DB::table('enterprise_calendar_days')->insert($batch);
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['year' => 'Календарь уже сохранён другим администратором. Откройте год для просмотра.']);
        }
    }
}
