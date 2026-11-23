<?php

declare(strict_types=1);

namespace App\MoonShine\Layouts;

use App\MoonShine\Pages\AttendanceEntryStatisticsPage;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\MoonShine\Pages\EquipmentStatisticsPage;
use App\MoonShine\Pages\QualityStatisticsPage;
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
            MenuItem::make(DataEntryPage::class, 'Внесение данных')->icon('pencil-square'),
            MenuGroup::make(static fn (): string|array => __('moonshine::ui.resource.system'), [
                MenuItem::make(EnterpriseCalendarPage::class, 'Календарь предприятия')->icon('calendar-days'),
                MenuGroup::make('Справочники', [
                    MenuItem::make(ProductDivisionResource::class, 'Подразделения продукции'),
                    MenuItem::make(ProductTypeResource::class, 'Типы продукции'),
                    MenuItem::make(NomenDivisionResource::class, 'Номенклатурные подразделения'),
                ], 'document'),
                MenuItem::make(MoonShineUserResource::class),
                MenuItem::make(MoonShineUserRoleResource::class),
                MenuItem::make(DivisionResource::class, 'Подразделения')->icon('building-office'),
            ])->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
            MenuGroup::make('Основные показатели', [
                MenuItem::make(AttendanceEntryStatisticsPage::class, 'Статистика посещаемости')->icon('identification'),
                MenuItem::make(EquipmentStatisticsPage::class, 'Сверка оборудования')->icon('wrench-screwdriver'),
                MenuItem::make(QualityStatisticsPage::class, 'Статистика качества')->icon('calendar-days'),
            ], 'chart-pie')->canSee(static fn (): bool => request()->user()?->isSuperUser() ?? false),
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
