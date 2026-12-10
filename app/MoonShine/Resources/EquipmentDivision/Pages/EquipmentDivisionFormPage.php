<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\EquipmentDivision\Pages;

use App\Models\EquipmentDivision;
use App\MoonShine\Resources\EquipmentDivision\EquipmentDivisionResource;
use Illuminate\Validation\Rule;
use MoonShine\Contracts\Core\TypeCasts\DataWrapperContract;
use MoonShine\Laravel\Pages\Crud\FormPage;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Fields\ID;
use MoonShine\UI\Fields\Text;

/** @extends FormPage<EquipmentDivisionResource> */
class EquipmentDivisionFormPage extends FormPage
{
    protected function fields(): iterable
    {
        return [
            Box::make([
                ID::make(),
                Text::make('Номер подразделения', 'number')->required(),
                Text::make('Сокращённое название', 'short_name')->required(),
            ]),
        ];
    }

    protected function rules(DataWrapperContract $item): array
    {
        return [
            'number' => ['bail', 'required', 'string', 'max:255', 'regex:/^[0-9]+$/D',
                Rule::unique(EquipmentDivision::class, 'number')->ignore($item->getKey())],
            'short_name' => ['required', 'string', 'max:255'],
        ];
    }
}
