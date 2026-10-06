<?php

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\Models\ProductDivision;
use App\Models\ProductType;
use App\MoonShine\Resources\ProductDivision\ProductDivisionResource;
use App\MoonShine\Resources\ProductType\ProductTypeResource;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProductCatalogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_one_division_has_many_types_and_a_type_has_one_division(): void
    {
        $division = ProductDivision::query()->create(['name' => 'Авиация']);
        $first = $division->productTypes()->create(['name' => 'НК-16']);
        $second = $division->productTypes()->create(['name' => 'НК-8']);
        $other = ProductDivision::query()->create(['name' => 'Энергетика']);
        $other->productTypes()->create(['name' => 'ГТУ']);

        $this->assertSame([$first->id, $second->id], $division->productTypes()->orderBy('id')->pluck('id')->all());
        $this->assertTrue($first->productDivision->is($division));
    }

    public function test_moonshine_creates_catalog_records_and_changes_a_types_division(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $divisionResource = app(ProductDivisionResource::class);
        $typeResource = app(ProductTypeResource::class);
        $this->post($divisionResource->getRoute('crud.store'), ['name' => 'Авиация'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $division = ProductDivision::query()->sole();
        $this->post($typeResource->getRoute('crud.store'), ['name' => 'НК-16', 'product_division_id' => $division->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $type = ProductType::query()->sole();
        $other = ProductDivision::query()->create(['name' => 'Энергетика']);

        $this->put($typeResource->getRoute('crud.update', $type->id), ['name' => 'НК-16', 'product_division_id' => $other->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($type->fresh()->productDivision->is($other));
        $this->assertSame(0, $division->productTypes()->count());
    }

    public function test_type_form_requires_an_existing_division(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $route = app(ProductTypeResource::class)->getRoute('crud.store');

        $this->postJson($route, ['name' => 'НК-16'])->assertUnprocessable()->assertJsonValidationErrors('product_division_id');
        $this->postJson($route, ['name' => 'НК-16', 'product_division_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('product_division_id');
        $this->assertDatabaseCount('product_types', 0);
    }

    public function test_resource_pages_render_names_and_relations(): void
    {
        $division = ProductDivision::query()->create(['name' => 'Авиация']);
        $type = $division->productTypes()->create(['name' => 'НК-16']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $divisionResource = app(ProductDivisionResource::class);
        $typeResource = app(ProductTypeResource::class);

        $this->get($typeResource->getFormPageUrl($type->id))->assertOk()->assertSee('НК-16')->assertSee('Авиация');
        $this->get($typeResource->getDetailPageUrl($type->id))->assertOk()->assertSee('НК-16')->assertSee('Авиация');
        $this->get($divisionResource->getFormPageUrl($division->id))->assertOk()->assertSee('Авиация')->assertSee('НК-16');
        $this->get($divisionResource->getDetailPageUrl($division->id))->assertOk()->assertSee('Типы продукции')->assertSee('НК-16');
        $this->get($typeResource->getIndexPageUrl())->assertOk()->assertSee('Подразделение продукции');
        $this->get($divisionResource->getIndexPageUrl())->assertOk()->assertSee('Название');
    }

    public function test_database_prevents_deleting_a_division_with_types(): void
    {
        $division = ProductDivision::query()->create(['name' => 'Авиация']);
        $division->productTypes()->create(['name' => 'НК-16']);

        $this->expectException(QueryException::class);
        $division->delete();
    }

    public function test_database_requires_a_division_for_each_type(): void
    {
        $this->expectException(QueryException::class);
        ProductType::query()->create(['name' => 'Без подразделения']);
    }
}
