<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Requests\HybridLoginRequest;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\AttendanceEntryStatisticsPage;
use App\MoonShine\Pages\CashFlowImportPage;
use App\MoonShine\Pages\DashboardAccessPage;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\EmergencyTasksPage;
use App\MoonShine\Pages\EngineRegisterPage;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\MoonShine\Pages\EquipmentStatisticsPage;
use App\MoonShine\Pages\FanSchedulePage;
use App\MoonShine\Pages\OpimRegistersPage;
use App\MoonShine\Pages\QualityStatisticsPage;
use App\MoonShine\Pages\RegisterInputPage;
use App\MoonShine\Pages\ServiceKpiImportPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\MoonShine\Resources\Division\DivisionResource;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use App\MoonShine\Resources\MoonShineUserRole\MoonShineUserRoleResource;
use App\MoonShine\Resources\NomenDivision\NomenDivisionResource;
use App\MoonShine\Resources\ProductDivision\ProductDivisionResource;
use App\MoonShine\Resources\ProductType\ProductTypeResource;
use Illuminate\Support\ServiceProvider;
use MoonShine\Contracts\Core\DependencyInjection\ConfiguratorContract;
use MoonShine\Contracts\Core\DependencyInjection\CoreContract;
use MoonShine\Contracts\Core\ResourceContract;
use MoonShine\Laravel\DependencyInjection\MoonShineConfigurator;
use MoonShine\Laravel\Http\Requests\LoginFormRequest;

class MoonShineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(LoginFormRequest::class, HybridLoginRequest::class);

        $this->app->afterResolving(ConfiguratorContract::class, static function (MoonShineConfigurator $config): void {
            $config->authorizationRules(
                static function (ResourceContract $resource, mixed $user): bool {
                    return $user instanceof MoonshineUser && ($user->isSuperUser()
                        || ($user->canAccessAdmin() && $resource instanceof DataEntryReportResource));
                },
            );
        });
    }

    /**
     * @param  CoreContract<MoonShineConfigurator>  $core
     */
    public function boot(CoreContract $core): void
    {
        $core
            ->resources([
                ...array_column(config('data_entry.forms', []), 'resource'),
                MoonShineUserResource::class,
                MoonShineUserRoleResource::class,
                DivisionResource::class,
                ProductDivisionResource::class,
                ProductTypeResource::class,
                NomenDivisionResource::class,
            ])
            ->pages([
                ...$core->getConfig()->getPages(),
                DataEntryPage::class,
                DashboardAccessPage::class,
                CashFlowImportPage::class,
                OpimRegistersPage::class,
                ServiceKpiImportPage::class,
                RegisterInputPage::class,
                EngineRegisterPage::class,
                FanSchedulePage::class,
                DivisionFormAssignmentsPage::class,
                EnterpriseCalendarPage::class,
                EmergencyTasksPage::class,
                QualityStatisticsPage::class,
                AttendanceEntryStatisticsPage::class,
                EquipmentStatisticsPage::class,
            ]);
    }
}
