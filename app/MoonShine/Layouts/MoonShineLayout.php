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
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\MoonShine\Pages\RegisterImportPage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Pages\SszImportPage;
use App\MoonShine\Resources\Division\DivisionResource;
use App\MoonShine\Resources\EquipmentDivision\EquipmentDivisionResource;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use App\MoonShine\Resources\MoonShineUserRole\MoonShineUserRoleResource;
use Illuminate\Support\Facades\Vite;
use MoonShine\AssetManager\Css;
use MoonShine\Contracts\AssetManager\AssetElementContract;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Laravel\Layouts\AppLayout;
use MoonShine\MenuManager\MenuGroup;
use MoonShine\MenuManager\MenuItem;
use MoonShine\Support\Enums\Ability;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Head;
use MoonShine\UI\Components\Layout\Header;

final class MoonShineLayout extends AppLayout
{
    protected bool $topBar = true;

    protected bool $sidebar = false;

    protected function getHeadComponent(bool $withAssetsFragment = true): Head
    {
        $head = parent::getHeadComponent($withAssetsFragment);
        $page = $this->getPage();
        if ($page instanceof RegisterImportPage || $page instanceof RegisterImportJournalPage
            || $page instanceof SszImportPage || $page instanceof MeetingReportImportPage
            || ($page instanceof EngineRegisterPage && $page->isImport())) {
            $head->setComponents([
                ...$head->getComponents(),
                FlexibleRender::make('<noscript><style>body[x-cloak] { display: block !important; }</style></noscript>'),
            ]);
        }

        return $head;
    }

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

    /** @return list<ComponentContract> */
    protected function getContentComponents(): array
    {
        $parents = array_slice(array_keys($this->getPage()->getBreadcrumbs()), 0, -1);
        $backUrl = $parents[array_key_last($parents)] ?? $this->getHomeUrl();

        return [
            FlexibleRender::make(view('moonshine.page-back', ['backUrl' => $backUrl])),
            ...parent::getContentComponents(),
        ];
    }

    /**
     * @return list<AssetElementContract>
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
                MenuItem::make(ReportJournalPage::class, 'Журнал и контроль заполнения')->icon('clipboard-document-list')
                    ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            ], 'clipboard-document-list'),
            MenuGroup::make('Импорт данных', [
                MenuItem::make(DataImportPage::class, 'Все источники')->icon('list-bullet')
                    ->canSee(static fn (): bool => request()->user()?->canEnterEngineRegister() ?? false),
                MenuItem::make(RegisterImportJournalPage::class, 'Журнал загрузок')->icon('clipboard-document-list')
                    ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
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
                MenuItem::make(EquipmentDivisionResource::class),
            ], 'book-open')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
        ];
    }

    private function formJournals(): MenuGroup
    {
        $items = [];

        foreach (array_column(config('data_entry.forms'), 'resource') as $resourceClass) {
            $resource = app($resourceClass);
            $items[] = MenuItem::make(static fn (): string => $resource->getIndexPageUrl(), $resource->getTitle())
                ->canSee(static fn (): bool => $resource->can(Ability::VIEW_ANY));
        }

        return MenuGroup::make('Журналы форм', $items, 'folder');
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
