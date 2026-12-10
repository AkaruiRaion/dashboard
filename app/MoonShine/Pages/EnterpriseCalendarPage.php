<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\DataEntry\EnterpriseCalendar;
use App\Services\DataEntry\ReportingCalendar;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class EnterpriseCalendarPage extends Page
{
    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

    public function getTitle(): string
    {
        return 'Календарь предприятия';
    }

    public function yearUrl(int $year): string
    {
        return $this->getUrl().'?'.http_build_query(['year' => $year]);
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $year = filter_var(request()->query('year', now(ReportingCalendar::ZONE)->year), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => EnterpriseCalendar::MIN_YEAR, 'max_range' => EnterpriseCalendar::MAX_YEAR],
        ]);
        abort_if($year === false, 422, 'Укажите четырёхзначный год.');

        $calendar = app(EnterpriseCalendar::class);
        $saved = $calendar->savedDays($year);
        $retry = in_array(old('year'), [$year, (string) $year], true) && is_array(old('working_dates', []));
        $selection = $retry ? array_fill_keys(array_filter(old('working_dates', []), 'is_string'), true) : [];
        $months = [];
        $workingDays = 0;
        $totalDays = 0;
        foreach ($calendar->days($year) as $date => $day) {
            $locked = array_key_exists($date, $saved);
            $working = $locked ? (bool) $saved[$date] : ($retry ? isset($selection[$date]) : $day->isWeekday());
            $months[$day->monthName][] = ['date' => $date, 'day' => $day->day, 'weekday' => $day->dayOfWeekIso,
                'label' => $day->isoFormat('D MMMM YYYY, dddd'), 'working' => $working, 'locked' => $locked];
            $workingDays += (int) $working;
            $totalDays++;
        }

        return [Box::make([
            FlexibleRender::make(view('moonshine.enterprise-calendar', [
                'pageUrl' => $this->getUrl(), 'yearUrl' => $this->yearUrl(...),
                'year' => $year, 'years' => $calendar->years(), 'months' => $months,
                'workingDays' => $workingDays, 'totalDays' => $totalDays, 'savedDays' => count($saved),
                'minYear' => EnterpriseCalendar::MIN_YEAR, 'maxYear' => EnterpriseCalendar::MAX_YEAR,
            ])),
        ])];
    }
}
