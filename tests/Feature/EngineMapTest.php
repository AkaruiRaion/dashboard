<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\EngineRegisterPage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class EngineMapTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_and_map_are_available_only_with_view_permission(): void
    {
        $this->withoutVite();
        $url = route('dashboard.map');
        $this->get($url)->assertRedirect(route('moonshine.login'));
        $division = DataEntryAssignment::factory()->create()->division;
        $user = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $this->actingAs($user, 'moonshine')->get($url)->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('mapUrl', null)->missing('engines'));
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'map']);
        $this->get($url)->assertInertia(fn (Page $page) => $page->component('Map', false)->has('engines', 839)
            ->where('engines.0.runtime', 74593)->where('engines.0.source_row', 2)->where('mapUrl', $url));
        $this->getJson(route('dashboard.changes'))->assertJsonPath('map', true);
        $this->post(route('moonshine.map.create'))->assertForbidden();
        DB::table('dashboard_section_grants')->where('division_id', $division->id)->delete();
        $this->getJson(route('dashboard.changes'))->assertJsonPath('map', false);
    }

    public function test_manual_assignment_edits_and_refresh_are_independent_from_viewing(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $assignment = ['division_id' => $division->id, 'enabled' => 1];
        $this->actingAs($moderator, 'moonshine')->put(route('moonshine.map.assign'), $assignment)->assertForbidden();
        $this->post(route('moonshine.map.create'))->assertForbidden();
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.map.assign'), $assignment)->assertSessionHasNoErrors();
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $this->actingAs($moderator, 'moonshine')->get(route('dashboard.map'))->assertRedirect(route('dashboard.overview'));
        $this->get(app(EngineRegisterPage::class)->getUrl())->assertOk()->assertSee('Добавить двигатель');
        $values = ['engine' => 'ТЕСТ-840', 'runtime' => 0, 'place' => 'Площадка'];
        $this->post(route('moonshine.map.create'), $values)->assertSessionHasNoErrors();
        $this->post(route('moonshine.map.create'), $values)->assertSessionHasErrors('engine');
        $id = DB::table('engine_register')->where('engine', $values['engine'])->value('id');
        $this->put(route('moonshine.map.update', $id), [...$values, 'runtime' => 123, 'revision' => 1])->assertSessionHasNoErrors();
        $this->put(route('moonshine.map.update', $id), [...$values, 'revision' => 1])->assertSessionHasErrors('revision');
        $this->assertDatabaseHas('engine_register', ['id' => $id, 'runtime' => 123, 'revision' => 2, 'source_row' => null]);
        $this->actingAs($admin, 'moonshine');
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
    }
}
