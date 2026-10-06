<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\NomenDivision;

use App\Models\NomenDivision;
use App\MoonShine\Resources\NomenDivision\Pages\NomenDivisionFormPage;
use App\MoonShine\Resources\NomenDivision\Pages\NomenDivisionIndexPage;
use MoonShine\Contracts\Core\PageContract;
use MoonShine\Laravel\Resources\ModelResource;

/**
 * @extends ModelResource<NomenDivision, NomenDivisionIndexPage, NomenDivisionFormPage>
 */
class NomenDivisionResource extends ModelResource
{
    protected string $model = NomenDivision::class;

    protected string $title = 'Номенклатурные подразделения';

    protected string $column = 'name';

    /**
     * @return list<class-string<PageContract>>
     */
    protected function pages(): array
    {
        return [
            NomenDivisionIndexPage::class,
            NomenDivisionFormPage::class,
        ];
    }
}
