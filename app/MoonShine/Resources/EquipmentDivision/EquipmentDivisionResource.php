<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\EquipmentDivision;

use App\Models\EquipmentDivision;
use App\MoonShine\Resources\EquipmentDivision\Pages\EquipmentDivisionFormPage;
use App\MoonShine\Resources\EquipmentDivision\Pages\EquipmentDivisionIndexPage;
use MoonShine\Contracts\Core\PageContract;
use MoonShine\Laravel\Resources\ModelResource;

/**
 * @extends ModelResource<EquipmentDivision, EquipmentDivisionIndexPage, EquipmentDivisionFormPage>
 */
class EquipmentDivisionResource extends ModelResource
{
    protected string $model = EquipmentDivision::class;

    protected string $title = 'Подразделения оборудования';

    protected string $column = 'short_name';

    /**
     * @return list<class-string<PageContract>>
     */
    protected function pages(): array
    {
        return [
            EquipmentDivisionIndexPage::class,
            EquipmentDivisionFormPage::class,
        ];
    }
}
