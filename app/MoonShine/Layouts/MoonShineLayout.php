<?php

declare(strict_types=1);

namespace App\MoonShine\Layouts;

use App\MoonShine\Pages\DashboardAccessPage;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\DataImportPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\EngineRegisterPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\MoonShine\Pages\FanSchedulePage;
use App\MoonShine\Pages\MeetingReportImportPage;
use App\MoonShine\Pages\RegisterImportPage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Pages\SszImportPage;
use App\MoonShine\Resources\Division\DivisionResource;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use App\MoonShine\Resources\MoonShineUserRole\MoonShineUserRoleResource;
use App\MoonShine\Resources\NomenDivision\NomenDivisionResource;
use App\MoonShine\Resources\ProductDivision\ProductDivisionResource;
use App\MoonShine\Resources\ProductType\ProductTypeResource;
use Illuminate\Support\Facades\Vite;
use MoonShine\AssetManager\Css;
use MoonShine\ColorManager\ColorManager;
use MoonShine\Contracts\ColorManager\ColorManagerContract;
use MoonShine\Contracts\ColorManager\PaletteContract;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Layouts\AppLayout;
use MoonShine\MenuManager\MenuGroup;
use MoonShine\MenuManager\MenuItem;
use MoonShine\Support\Enums\Ability;
use MoonShine\UI\Components\Layout\Header;

final class MoonShineLayout extends AppLayout
{
    protected bool $topBar = true;

    protected bool $sidebar = false;

    protected function getHeaderComponent(): Header
    {
        $header = parent::getHeaderComponent();
        $header->getComponents()->findByName('profile')?->canSee(static fn (): bool => false);

        return $header;
    }

    protected function getSearchComponent(): ComponentContract
    {
        $page = $this->getPage();

        return ($page instanceof EngineRegisterPage ? $page->registerSearch() : null) ?? parent::getSearchComponent();
    }

    /**
     * @var null|class-string<PaletteContract>
     */
    protected function assets(): array
    {
        return [
            ...parent::assets(),
            Css::make(Vite::asset('resources/css/moonshine.css')),
        ];
    }

    protected function menu(): array
    {
        return [
            MenuItem::make(static fn (): string => route('dashboard.overview'), 'Общий обзор')->icon('home'),
            MenuGroup::make('Отчётность', [
                MenuItem::make(DataEntryPage::class, 'Внесение данных')->icon('pencil-square'),
                $this->formJournals(),
                MenuItem::make(FanSchedulePage::class, 'График вентиляторов')->icon('calendar-days')
                    ->canSee(static fn (): bool => request()->user()?->canEnterFanSchedule() ?? false),
                MenuItem::make(EnterpriseCalendarPage::class, 'Календарь предприятия')->icon('calendar-days')
                    ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            ], 'clipboard-document-list'),
            MenuGroup::make('Импорт данных', [
                MenuItem::make(DataImportPage::class, 'Все источники')->icon('list-bullet')
                    ->canSee(static fn (): bool => request()->user()?->canEnterEngineRegister() ?? false),
                MenuItem::make(EngineRegisterPage::class, 'Реестр двигателей')->icon('map')
                    ->canSee(static fn (): bool => request()->user()?->canEnterEngineRegister() ?? false),
                MenuItem::make(MeetingReportImportPage::class, 'Доклады')->icon('document-text')
                    ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
                MenuItem::make(SszImportPage::class, 'ССЗ')->icon('table-cells')
                    ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
                ...array_map(
                    static fn (string $page, string $label): MenuItem => MenuItem::make($page, $label)->icon('table-cells')
                        ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
                    array_values(RegisterImportPage::SOURCES),
                    array_values(RegisterImportPage::LABELS),
                ),
            ], 'document-arrow-up'),
            MenuGroup::make('Пользователи и подразделения', [
                MenuItem::make(MoonShineUserResource::class, 'Пользователи')->icon('users'),
                MenuItem::make(MoonShineUserRoleResource::class, 'Роли')->icon('identification'),
                MenuItem::make(DivisionResource::class, 'Список подразделений')->icon('building-office'),
                MenuItem::make(DashboardAccessPage::class, 'Доступ подразделений')->icon('lock-closed'),
                MenuItem::make(DivisionFormAssignmentsPage::class, 'Назначение форм')->icon('clipboard-document-list'),
            ], 'users')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            MenuGroup::make('Справочники', [
                MenuItem::make(ProductDivisionResource::class, 'Подразделения продукции'),
                MenuItem::make(ProductTypeResource::class, 'Типы продукции'),
                MenuItem::make(NomenDivisionResource::class, 'Номенклатурные подразделения'),
            ], 'book-open')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
        ];
    }

    private function formJournals(): MenuGroup
    {
        $items = [
            MenuItem::make(ReportJournalPage::class, 'Журнал и контроль заполнения')->icon('clipboard-document-list')
                ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
        ];

        foreach (array_column(config('data_entry.forms'), 'resource') as $resourceClass) {
            $resource = app($resourceClass);
            $items[] = MenuItem::make(static fn (): string => $resource->getIndexPageUrl(), $resource->getTitle())
                ->canSee(static fn (): bool => $resource->can(Ability::VIEW_ANY));
        }

        return MenuGroup::make('Журналы форм', $items, 'folder');
    }

    /**
     * @param  ColorManager  $colorManager
     */
    protected function colors(ColorManagerContract $colorManager): void
    {
        parent::colors($colorManager);

        // $colorManager->primary('#00000');
    }

    protected function getFooterCopyright(): string
    {
        return \sprintf('&copy; %d KMPO', now()->year);
    }

    protected function getFooterMenu(): array
    {
        return [];
    }
}
