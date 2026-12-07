<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\EngineRegisterPage;
use App\Services\Dashboard\EngineRegister;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
        $this->getJson(route('dashboard.map.history', 1))->assertForbidden();
        $this->getJson(route('dashboard.map.archive'))->assertForbidden();
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('mapUrl', null)->missing('engines'));
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'map']);
        $this->get($url)->assertInertia(fn (Page $page) => $page->component('Map', false)->has('engines', 839)
            ->where('engines.0.runtime', 74593)->where('engines.0.source_row', 2)->where('mapUrl', $url));
        $this->getJson(route('dashboard.changes'))->assertJsonPath('map', true);
        $this->getJson(route('dashboard.map.history', 1))->assertOk()->assertJsonPath('versions.0.channel', 'baseline');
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
        $editUrl = app(EngineRegisterPage::class)->getUrl().'?edit='.$id;
        $this->put(route('moonshine.map.update', $id), [...$values, 'revision' => 1])
            ->assertRedirect($editUrl)->assertSessionHasErrors('revision');
        $this->get($editUrl)->assertOk()->assertSee('name="revision" value="2"', false)->assertSee('История изменений');
        $this->assertDatabaseHas('engine_register', ['id' => $id, 'runtime' => 123, 'revision' => 2, 'source_row' => null]);
        $this->actingAs($admin, 'moonshine');
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
    }

    public function test_weekly_workbook_preserves_history_and_matches_the_corrected_name(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $register = app(EngineRegister::class);
        $header = array_values(RegisterWorkbook::fields('map'));
        $values = ['engine' => 'ОСО-ошибка', 'place' => 'Площадка'];
        $this->post(route('moonshine.map.create'), $values)->assertSessionHasNoErrors();
        $id = DB::table('engine_register')->where('engine', $values['engine'])->value('id');
        $values += ['area' => 'Россия', 'region' => 'Пермский край', 'city' => 'Пермь'];
        $values['engine'] = 'ОСО-1';
        $this->put(route('moonshine.map.update', $id), [...$values, 'revision' => 1])->assertSessionHasNoErrors();
        $this->get(app(EngineRegisterPage::class)->getUrl().'?search=ОСО-1')->assertOk()->assertSee('ОСО-1')->assertDontSee('ОСО-ошибка');

        $row = ['ОСО-1', 'Площадка', '0', 'russia', 'Пермский край', 'Кунгур'];
        $rows = [1 => $header, 2 => $row, 3 => ['ОСО-2', 'Другая площадка']];
        $this->assertSame(['added' => 1, 'skipped' => 0, 'replaced' => 1, 'removed' => 0], $register->import(
            $rows, false, 'weekly.xlsx', '2026-12-07', $admin->id,
        ));
        $this->put(route('moonshine.map.update', $id), [...$values, 'city' => 'Чусовой', 'revision' => 3])->assertSessionHasNoErrors();

        $preview = $register->previewImport($rows, false, 'weekly.xlsx');
        $this->assertTrue($preview['changes'][0]['manual_changes']);
        $this->assertSame(['city'], $preview['changes'][0]['changed_fields']);
        $row[5] = null;
        $withBlankCity = [1 => $header, 2 => $row];
        $this->assertSame(['added' => 0, 'skipped' => 1, 'replaced' => 0, 'removed' => 0],
            $register->import($withBlankCity, false, 'weekly.xlsx'));
        $this->assertDatabaseHas('engine_register', ['id' => $id, 'city' => 'Чусовой', 'runtime' => 0, 'revision' => 4]);
        $this->assertThrows(fn () => $register->import($withBlankCity, false, 'weekly.xlsx', token: $preview['token']), ValidationException::class);
        $register->import($rows, false, 'weekly.xlsx', token: $preview['token']);
        $this->assertSame(2, $register->import($rows, false, 'weekly.xlsx')['skipped']);
        $this->assertDatabaseHas('engine_register', ['id' => $id, 'city' => 'Кунгур', 'revision' => 5]);
        $this->assertDatabaseCount('engine_register', 841);
        $this->getJson(route('dashboard.map.history', $id))->assertOk()
            ->assertJsonCount(5, 'versions')->assertJsonPath('versions.0.snapshot.city', 'Кунгур')
            ->assertJsonPath('versions.1.snapshot.city', 'Чусовой')->assertJsonPath('versions.2.snapshot_date', '2026-12-07')
            ->assertJsonPath('versions.4.snapshot.engine', 'ОСО-ошибка');
    }

    public function test_register_filters_current_and_archived_engines_and_keeps_context_after_editing(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->withCookie(config('session.cookie'), session()->getId());
        $pageUrl = app(EngineRegisterPage::class)->getUrl();
        [$first, $second] = DB::table('engine_register')->orderBy('id')->limit(2)->get()->all();
        DB::table('engine_register')->whereIn('id', [$first->id, $second->id])->update(['city' => 'Проверочный город']);
        DB::table('engine_register')->where('id', $second->id)->update(['active' => false]);

        $filters = ['search' => 'Проверочный город', 'fleet' => 'active', 'page' => 1];
        $activeUrl = url()->query($pageUrl, $filters);
        $this->get($activeUrl)->assertOk()->assertSee($first->engine)->assertDontSee($second->engine)
            ->assertSeeInOrder(['search-form-field', 'Добавить двигатель', 'offcanvas-title'], false)
            ->assertDontSee('Эксплуатационный парк')
            ->assertDontSee('География и оператор');
        $archiveUrl = url()->query($pageUrl, array_replace($filters, ['fleet' => 'archived']));
        $this->get($archiveUrl)->assertOk()->assertSee($second->engine)->assertDontSee($first->engine);

        $this->get(url()->query($pageUrl, $filters + ['create' => 1]))->assertOk()
            ->assertSee('<legend>Основные данные</legend>', false)
            ->assertSee('<legend>География и оператор</legend>', false)
            ->assertSeeInOrder(['id="engine-place"', 'data-search-enabled="data-search-enabled"', 'id="engine-region"'], false)
            ->assertDontSee('<datalist', false);
        $editUrl = url()->query($pageUrl, $filters + ['edit' => $first->id]);
        $this->get($editUrl)->assertOk()->assertSee(e($activeUrl), false)->assertSee('История изменений');
        $action = route('moonshine.map.update', ['id' => $first->id, ...$filters]);
        $input = ['engine' => $first->engine, 'place' => $first->place, 'revision' => $first->revision];
        $this->from($editUrl)->put($action, [...$input, 'place' => 'Новая площадка', 'runtime' => '-1'])
            ->assertRedirect($editUrl)->assertSessionHasErrors('runtime');
        $this->get($editUrl)->assertOk()->assertSee('id="engine-runtime-error"', false)
            ->assertSee('<option value="Новая площадка" selected>', false);
        $this->put($action, [...$input, 'runtime' => '0'])->assertRedirect($editUrl)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('engine_register', ['id' => $first->id, 'runtime' => 0]);
    }

    public function test_moonshine_page_links_keep_the_fleet_filter_and_selected_page_size(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $pageUrl = app(EngineRegisterPage::class)->getUrl();
        $filters = ['fleet' => 'active', 'per_page' => 50];
        $secondPage = url()->query($pageUrl, $filters + ['page' => 2]);
        $engineOnSecondPage = DB::table('engine_register')->orderByDesc('id')->offset(50)->value('engine');

        $this->get(url()->query($pageUrl, $filters))->assertOk()->assertSee('pagination-list', false)
            ->assertSee(e($secondPage), false)->assertDontSee($engineOnSecondPage);
        $this->get($secondPage)->assertOk()->assertSee($engineOnSecondPage)
            ->assertSee('aria-label="Страницы реестра"', false)->assertSee('pagination-link  _is-active', false);
    }

    public function test_full_workbook_archives_absent_engines_and_reactivation_keeps_their_ids(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $register = app(EngineRegister::class);
        $header = array_values(RegisterWorkbook::fields('map'));
        [$first, $second] = DB::table('engine_register')->orderBy('id')->limit(2)->get()->all();
        $rows = [1 => $header, 2 => [$first->engine, $first->place]];
        $preview = $register->previewImport($rows, true, 'fleet.xlsx');
        $this->post(route('moonshine.map.create'), ['engine' => 'После сверки', 'place' => 'Площадка'])->assertSessionHasNoErrors();
        $this->assertThrows(fn () => $register->import($rows, true, 'fleet.xlsx', token: $preview['token']), ValidationException::class);
        $this->assertDatabaseHas('engine_register', ['id' => $second->id, 'active' => true]);
        $preview = $register->previewImport($rows, true, 'fleet.xlsx');
        $this->assertSame(839, $register->import($rows, true, 'fleet.xlsx', token: $preview['token'])['removed']);
        $this->assertSame(0, $register->import($rows, true, 'fleet.xlsx')['removed']);
        $this->get(route('dashboard.map'))->assertInertia(fn (Page $page) => $page->has('engines', 1)->where('engines.0.id', $first->id));
        $this->getJson(route('dashboard.map.archive'))->assertOk()->assertJsonCount(839, 'engines');
        $this->getJson(route('dashboard.map.history', $second->id))->assertOk()
            ->assertJsonPath('versions.0.snapshot.active', false)->assertJsonPath('versions.1.snapshot.active', true);
        $register->import([1 => $header, 2 => [$second->engine, $second->place]], false, 'fleet.xlsx');
        $this->assertDatabaseHas('engine_register', ['id' => $second->id, 'active' => true, 'revision' => 3]);
        $this->get(route('dashboard.map'))->assertInertia(fn (Page $page) => $page->has('engines', 2)->where('engines.1.id', $second->id));
    }
}
