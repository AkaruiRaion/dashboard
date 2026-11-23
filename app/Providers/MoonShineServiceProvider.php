<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Requests\HybridLoginRequest;
use App\Models\MoonshineUser;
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
                    if ($resource instanceof MoonShineUserResource || $resource instanceof MoonShineUserRoleResource) {
                        return $user instanceof MoonshineUser && $user->isSuperUser();
                    }

                    return true;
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
                EnterpriseCalendarPage::class,
                QualityStatisticsPage::class,
                AttendanceEntryStatisticsPage::class,
                EquipmentStatisticsPage::class,
            ]);
    }
}
