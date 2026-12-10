<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EquipmentDivision;
use App\Models\MoonshineUser;
use App\MoonShine\Resources\EquipmentDivision\EquipmentDivisionResource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class EquipmentDivisionCatalogTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_administrator_can_manage_equipment_divisions_in_moonshine(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $resource = app(EquipmentDivisionResource::class);

        $this->get($resource->getIndexPageUrl())->assertOk()->assertSee('Подразделения оборудования')
            ->assertDontSee('Подразделения продукции')->assertDontSee('Типы продукции')->assertDontSee('Номенклатурные подразделения');
        $this->post($resource->getRoute('crud.store'), ['number' => '999', 'short_name' => 'Уч.999'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $division = EquipmentDivision::query()->where('number', '999')->sole();
        $this->get($resource->getFormPageUrl($division->id))->assertOk()->assertSee('Уч.999');

        $this->put($resource->getRoute('crud.update', $division->id), ['number' => '999', 'short_name' => 'Опытный участок'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('equipment_divisions', ['number' => '999', 'short_name' => 'Опытный участок']);

        $this->delete($resource->getRoute('crud.destroy', $division->id))->assertRedirect();
        $this->assertModelMissing($division);
    }

    public function test_moonshine_rejects_missing_invalid_and_duplicate_division_numbers(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $resource = app(EquipmentDivisionResource::class);
        $store = $resource->getRoute('crud.store');
        $existing = EquipmentDivision::factory()->create();
        $other = EquipmentDivision::factory()->create();

        $this->postJson($store, [])->assertUnprocessable()->assertJsonValidationErrors(['number', 'short_name']);
        $this->postJson($store, ['number' => 'Уч.4', 'short_name' => 'Участок'])->assertUnprocessable()->assertJsonValidationErrors('number');
        $this->postJson($store, ['number' => $existing->number, 'short_name' => 'Участок'])->assertUnprocessable()->assertJsonValidationErrors('number');
        $this->putJson($resource->getRoute('crud.update', $other->id), ['number' => $existing->number, 'short_name' => 'Участок'])
            ->assertUnprocessable()->assertJsonValidationErrors('number');
    }

    public function test_moderator_cannot_access_or_change_the_catalog(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->moderator()->create(), 'moonshine');
        $resource = app(EquipmentDivisionResource::class);

        $this->get($resource->getIndexPageUrl())->assertForbidden();
        $this->postJson($resource->getRoute('crud.store'), ['number' => '999', 'short_name' => 'Уч.999'])->assertForbidden();
    }

    public function test_moonshine_rename_updates_equipment_labels_and_refresh_token(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $resource = app(EquipmentDivisionResource::class);
        $division = EquipmentDivision::query()->where('number', '143')->sole();
        $token = $this->getJson(route('dashboard.changes'))->json('token');

        $this->put($resource->getRoute('crud.update', $division->id), ['number' => '143', 'short_name' => 'Энергослужба'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->get(route('dashboard.equipment'))->assertInertia(fn (Page $page) => $page
            ->where('equipment.rows', static fn ($rows): bool => collect($rows)->where('unit', '143')
                ->pluck('unit_label')->unique()->values()->all() === ['Энергослужба']));
        $this->assertDatabaseHas('equipment_repair_archive', ['unit' => '143', 'unit_label' => '143']);
    }
}
