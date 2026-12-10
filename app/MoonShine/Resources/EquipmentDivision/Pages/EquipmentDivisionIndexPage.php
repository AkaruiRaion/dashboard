<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\EquipmentDivision\Pages;

use App\MoonShine\Resources\EquipmentDivision\EquipmentDivisionResource;
use MoonShine\Laravel\Pages\Crud\IndexPage;
use MoonShine\UI\Fields\ID;
use MoonShine\UI\Fields\Text;

/** @extends IndexPage<EquipmentDivisionResource> */
class EquipmentDivisionIndexPage extends IndexPage
{
    protected bool $isLazy = true;

    protected function fields(): iterable
    {
        return [
            ID::make(),
            Text::make('Номер подразделения', 'number')->sortable(),
            Text::make('Сокращённое название', 'short_name')->sortable(),
        ];
    }
}
