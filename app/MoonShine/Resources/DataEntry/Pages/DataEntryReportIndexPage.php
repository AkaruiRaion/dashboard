<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry\Pages;

use App\Models\DataEntryReport;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
use App\Services\DataEntry\DataEntryFormRenderer;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Crud\IndexPage;
use MoonShine\Support\ListOf;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Text;

/** @extends IndexPage<DataEntryReportResource> */
class DataEntryReportIndexPage extends IndexPage
{
    public function getBreadcrumbs(): array
    {
        return [app(DataEntryPage::class)->getUrl() => 'Внесение данных', '#' => $this->getResource()->getTitle()];
    }

    protected function buttons(): ListOf
    {
        $buttons = parent::buttons();
        if (MoonShineAuth::getGuard()->user()?->isSuperUser()) {
            $delete = app(DataEntryFormRenderer::class)->deleteButton();
            if ($this->getResource() instanceof QualityPositionsResource) {
                $delete->canSee(static fn (DataEntryReport $report): bool => ! $report->has_publication);
            }
            $buttons->add($delete);
        }

        return $buttons;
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
