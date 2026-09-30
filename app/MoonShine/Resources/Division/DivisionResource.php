<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\Division;

use Illuminate\Database\Eloquent\Model;
use App\Models\Division;
use App\MoonShine\Resources\Division\Pages\DivisionIndexPage;
use App\MoonShine\Resources\Division\Pages\DivisionFormPage;
use App\MoonShine\Resources\Division\Pages\DivisionDetailPage;

use MoonShine\Laravel\Resources\ModelResource;
use MoonShine\Contracts\Core\PageContract;

/**
 * @extends ModelResource<Division, DivisionIndexPage, DivisionFormPage>
 */
class DivisionResource extends ModelResource
{
    protected string $model = Division::class;

    protected string $title = 'Подразделения';
    protected bool $createInModal = true;
    protected bool $editInModal = true;
    /**
     * @return list<class-string<PageContract>>
     */
    protected function pages(): array
    {
        return [
            DivisionIndexPage::class,
            DivisionFormPage::class,
        ];
    }

    
}
