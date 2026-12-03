<?php

declare(strict_types=1);

namespace App\MoonShine\Layouts;

use App\MoonShine\Pages\CashFlowImportPage;
use App\MoonShine\Pages\DashboardAccessPage;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\EmergencyTasksPage;
use App\MoonShine\Pages\EngineRegisterPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\MoonShine\Pages\FanSchedulePage;
use App\MoonShine\Pages\OpimRegistersPage;
use App\MoonShine\Pages\RegisterInputPage;
use App\MoonShine\Pages\ServiceKpiImportPage;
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
use MoonShine\Laravel\Layouts\AppLayout;
use MoonShine\MenuManager\MenuGroup;
use MoonShine\MenuManager\MenuItem;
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
                MenuItem::make(RegisterInputPage::class, 'Ввод и импорт по разделам')->icon('table-cells')
                    ->canSee(static fn (): bool => ! empty(request()->user()?->registerInputs())),
                MenuItem::make(EngineRegisterPage::class, 'Реестр двигателей')->icon('map')
                    ->canSee(static fn (): bool => request()->user()?->canEnterEngineRegister() ?? false),
                MenuItem::make(FanSchedulePage::class, 'График вентиляторов')->icon('calendar-days')
                    ->canSee(static fn (): bool => (request()->user()?->canEnterFanSchedule() || request()->user()?->canImportFanSchedule())),
                MenuItem::make(OpimRegistersPage::class, 'Справки ОПиМ')->icon('table-cells')
                    ->canSee(static fn (): bool => request()->user()?->canEnterOpim() || request()->user()?->canImportOpim()),
                MenuItem::make(ServiceKpiImportPage::class, 'Импорт KPI служб')->icon('document-arrow-up')
                    ->canSee(static fn (): bool => request()->user()?->canImportServiceKpi() ?? false),
                MenuItem::make(CashFlowImportPage::class, 'Импорт ДДС')->icon('document-arrow-up')
                    ->canSee(static fn (): bool => request()->user()?->canImportCashFlow() ?? false),
                MenuItem::make(EmergencyTasksPage::class, 'Аварийные задания')->icon('clipboard-document-list')
                    ->canSee(static fn (): bool => EmergencyTasksPage::canRegister(request()->user())),
                MenuItem::make(EnterpriseCalendarPage::class, 'Календарь предприятия')->icon('calendar-days')
                    ->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            ], 'clipboard-document-list'),
            MenuGroup::make('Подразделения', [
                MenuItem::make(DivisionResource::class, 'Список подразделений')->icon('building-office'),
                MenuItem::make(DashboardAccessPage::class, 'Доступ подразделений')->icon('lock-closed'),
                MenuItem::make(DivisionFormAssignmentsPage::class, 'Назначение форм')->icon('clipboard-document-list'),
            ], 'building-office')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            MenuGroup::make('Пользователи и роли', [
                MenuItem::make(MoonShineUserResource::class, 'Пользователи')->icon('users'),
                MenuItem::make(MoonShineUserRoleResource::class, 'Роли')->icon('identification'),
            ], 'users')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            MenuGroup::make('Справочники', [
                MenuItem::make(ProductDivisionResource::class, 'Подразделения продукции'),
                MenuItem::make(ProductTypeResource::class, 'Типы продукции'),
                MenuItem::make(NomenDivisionResource::class, 'Номенклатурные подразделения'),
            ], 'book-open')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
        ];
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
