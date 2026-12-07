<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\MeetingReportPublications;
use App\Services\DataEntry\ReportingCalendar;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class MeetingReportImportPage extends Page
{
    public function getTitle(): string
    {
        return 'Импорт докладов';
    }

    public function getBreadcrumbs(): array
    {
        return [app(DataImportPage::class)->getUrl() => 'Импорт данных', '#' => $this->getTitle()];
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $today = now(ReportingCalendar::ZONE)->toDateString();
        $date = request()->validate(['date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.$today]])['date'] ?? null;
        $participants = config('meeting_reports.participants');

        return [
            Box::make('Подготовка и загрузка', [
                FlexibleRender::make(view('moonshine.meeting-report-import', ['participantCount' => count($participants)])),
            ]),
            Box::make('Журнал редакций', [
                FlexibleRender::make(view('moonshine.meeting-report-revisions', [
                    'revisions' => app(MeetingReportPublications::class)->journal($date),
                    'participants' => $participants,
                    'pageUrl' => $this->getUrl(), 'date' => $date, 'today' => $today,
                ])),
            ]),
        ];
    }
}
