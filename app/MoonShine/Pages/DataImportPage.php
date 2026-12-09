<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Layout\Box;

class DataImportPage extends Page
{
    public function getTitle(): string
    {
        return 'Импорт данных';
    }

    public function getBreadcrumbs(): array
    {
        return ['#' => $this->getTitle()];
    }

    protected function components(): iterable
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user?->canEnterEngineRegister(), 403);

        return [Box::make('Источники', [
            ActionButton::make('Реестр двигателей', app(EngineRegisterPage::class)->getUrl())->icon('map'),
            ActionButton::make('Доклады', app(MeetingReportImportPage::class)->getUrl())
                ->icon('document-text')->canSee(fn (): bool => $user->isSuperUser()),
            ActionButton::make('ССЗ', app(SszImportPage::class)->getUrl())
                ->icon('table-cells')->canSee(fn (): bool => $user->isSuperUser()),
            ...array_map(
                fn (string $page, string $label): ActionButton => ActionButton::make($label, app($page)->getUrl())
                    ->icon('table-cells')->canSee(fn (): bool => $user->isSuperUser()),
                array_values(RegisterImportPage::SOURCES),
                array_values(RegisterImportPage::LABELS),
            ),
        ])];
    }
}
