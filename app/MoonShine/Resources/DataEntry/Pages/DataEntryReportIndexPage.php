<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry\Pages;

use App\Models\DataEntryReport;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\Services\DataEntry\DataEntryFormRenderer;
use MoonShine\Laravel\Pages\Crud\IndexPage;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Text;

/** @extends IndexPage<DataEntryReportResource> */
class DataEntryReportIndexPage extends IndexPage
{
    public function getBreadcrumbs(): array
    {
        return [app(DataEntryPage::class)->getUrl() => 'Внесение данных', '#' => $this->getResource()->getTitle()];
    }

    protected function fields(): iterable
    {
        return [
            Date::make('Период', 'report_date')->format('d.m.Y')->sortable(),
            Text::make('Подразделение', 'assignment.division.name'),
            Text::make('Статус', 'status', fn (DataEntryReport $report): string => app(DataEntryFormRenderer::class)->statusLabel($report->status))->badge(),
            Text::make('Сохранил', 'updater.name'),
            Text::make('Версия', 'version'),
        ];
    }
}
