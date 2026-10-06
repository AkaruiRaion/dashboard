<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\ProductDivision;

use App\Models\ProductDivision;
use App\MoonShine\Resources\ProductDivision\Pages\ProductDivisionDetailPage;
use App\MoonShine\Resources\ProductDivision\Pages\ProductDivisionFormPage;
use App\MoonShine\Resources\ProductDivision\Pages\ProductDivisionIndexPage;
use MoonShine\Contracts\Core\PageContract;
use MoonShine\Laravel\Resources\ModelResource;

/**
 * @extends ModelResource<ProductDivision, ProductDivisionIndexPage, ProductDivisionFormPage, ProductDivisionDetailPage>
 */
class ProductDivisionResource extends ModelResource
{
    protected string $model = ProductDivision::class;

    protected string $title = 'Подразделения продукции';

    protected string $column = 'name';

    /**
     * @return list<class-string<PageContract>>
     */
    protected function pages(): array
    {
        return [
            ProductDivisionIndexPage::class,
            ProductDivisionFormPage::class,
            ProductDivisionDetailPage::class,
        ];
    }
}
