<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\ProductType;

use App\Models\ProductType;
use App\MoonShine\Resources\ProductType\Pages\ProductTypeDetailPage;
use App\MoonShine\Resources\ProductType\Pages\ProductTypeFormPage;
use App\MoonShine\Resources\ProductType\Pages\ProductTypeIndexPage;
use MoonShine\Contracts\Core\PageContract;
use MoonShine\Laravel\Resources\ModelResource;

/**
 * @extends ModelResource<ProductType, ProductTypeIndexPage, ProductTypeFormPage, ProductTypeDetailPage>
 */
class ProductTypeResource extends ModelResource
{
    protected string $model = ProductType::class;

    protected string $title = 'Типы продукции';

    protected string $column = 'name';

    protected array $with = ['productDivision'];

    /**
     * @return list<class-string<PageContract>>
     */
    protected function pages(): array
    {
        return [
            ProductTypeIndexPage::class,
            ProductTypeFormPage::class,
            ProductTypeDetailPage::class,
        ];
    }
}
