<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\ProductType;

use Illuminate\Database\Eloquent\Model;
use App\Models\ProductType;
use App\MoonShine\Resources\ProductType\Pages\ProductTypeIndexPage;
use App\MoonShine\Resources\ProductType\Pages\ProductTypeFormPage;
use App\MoonShine\Resources\ProductType\Pages\ProductTypeDetailPage;

use MoonShine\Laravel\Resources\ModelResource;
use MoonShine\Contracts\Core\PageContract;

/**
 * @extends ModelResource<ProductType, ProductTypeIndexPage, ProductTypeFormPage, ProductTypeDetailPage>
 */
class ProductTypeResource extends ModelResource
{
    protected string $model = ProductType::class;

    protected string $title = 'ProductTypes';
    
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
