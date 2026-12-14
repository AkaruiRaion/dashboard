<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataImportPage;
use App\MoonShine\Pages\EngineRegisterPage;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EngineRegisterImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_map_import_is_available_to_administrators_and_moderators_can_only_open_the_register(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $page = app(EngineRegisterPage::class);
        $this->get(app(DataImportPage::class)->getUrl())->assertOk()->assertSee('Реестр двигателей')->assertSee('Доклады');
        $this->get($page->getUrl())->assertOk()->assertSee('Импортировать Excel')->assertDontSee('Проверить изменения');
        $filters = ['search' => 'Кунгур', 'fleet' => 'active'];
        $registryUrl = url()->query($page->getUrl(), $filters);
        $this->get($page->importUrl($filters))->assertOk()->assertSee('Проверить изменения')
            ->assertSeeInOrder(['<!-- Breadcrumbs -->', 'Импорт данных', 'href="'.e($registryUrl).'"', 'Реестр двигателей', 'Загрузка из Excel', '<!-- END: Breadcrumbs -->'], false)
            ->assertDontSee('class="page-back"', false);

        $this->get(app(EngineRegisterPage::class)->getUrl())->assertSee('Скачать примерный шаблон XLSX');
        $template = $this->get(route('moonshine.map.template'))->assertOk()->assertDownload('Karta.xlsx');
        $path = $template->baseResponse->getFile()->getPathname();
        $this->assertSame([1 => array_values(RegisterWorkbook::fields('map'))], (new RegisterWorkbook('map'))->read($path));

        $division = DataEntryAssignment::factory()->create()->division;
        $division->update(['engine_register_entry' => true]);
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]), 'moonshine');
        $this->get($page->getUrl())->assertOk()->assertDontSee('Импортировать Excel');
        $this->get($page->importUrl())->assertForbidden();
        $this->get(route('moonshine.map.template'))->assertForbidden();
        $this->post(route('moonshine.map.import.preview'))->assertForbidden();
        $this->post(route('moonshine.map.import.publish'))->assertForbidden();
    }

    public function test_incremental_preview_shows_manual_overrides_and_confirmation_publishes_the_reviewed_values(): void
    {
        $admin = $this->signInForImport();
        $first = $this->preview([['ОСО-новый', 'Площадка', '0', 'Россия', 'Пермский край', 'Кунгур']]);
        $this->assertDatabaseMissing('engine_register', ['engine' => 'ОСО-новый']);
        $this->get($first->headers->get('Location'))->assertOk()->assertSee('Будет добавлено 1')->assertSee('Подтвердить публикацию');
        $firstId = $this->previewId($first);
        $this->post(route('moonshine.map.import.publish'), ['preview_id' => $firstId])->assertSessionHasNoErrors();
        $engine = DB::table('engine_register')->where('engine', 'ОСО-новый')->firstOrFail();
        $this->assertDatabaseHas('engine_register_versions', ['engine_id' => $engine->id, 'operator_id' => $admin->id,
            'snapshot_date' => '2026-12-07', 'source_file' => 'Карта ОСО.xlsx', 'source_row' => 2, 'channel' => 'xlsx', 'import_id' => $firstId]);
        $this->assertDatabaseHas('engine_register_imports', ['id' => $firstId, 'operator_id' => $admin->id, 'snapshot_date' => '2026-12-07', 'full' => false]);
        $this->get(app(EngineRegisterPage::class)->importUrl())->assertOk()->assertSee('Журнал публикаций')->assertSee('Карта ОСО.xlsx');

        $this->put(route('moonshine.map.update', $engine->id), [
            'engine' => $engine->engine, 'place' => $engine->place, 'city' => 'Чусовой', 'revision' => $engine->revision,
        ])->assertSessionHasNoErrors();
        $second = $this->preview([[$engine->engine, null, null, null, null, 'Кунгур']]);
        $this->get($second->headers->get('Location'))->assertOk()
            ->assertSee('Есть ручная правка после предыдущего импорта.')->assertSee('Чусовой → Кунгур');
        $this->assertDatabaseHas('engine_register', ['id' => $engine->id, 'city' => 'Чусовой']);
        $this->post(route('moonshine.map.import.publish'), ['preview_id' => $this->previewId($second)])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('engine_register', ['id' => $engine->id, 'city' => 'Кунгур', 'runtime' => 0, 'revision' => 3]);
        $this->assertSame(840, DB::table('engine_register')->where('active', true)->count());

        $repeat = $this->preview([[$engine->engine, null, null, null, null, 'Кунгур']]);
        $this->get($repeat->headers->get('Location'))->assertOk()
            ->assertSee('Текущий реестр уже соответствует книге.')->assertDontSee('Подтвердить публикацию');
        $this->post(route('moonshine.map.import.publish'), ['preview_id' => $firstId])->assertSessionHasErrorsIn('engineImport', 'workbook');
        $this->assertDatabaseCount('engine_register_imports', 2);
    }

    public function test_full_import_requires_a_current_preview_and_preserves_archived_engine_history(): void
    {
        $this->signInForImport();
        [$first, $second] = DB::table('engine_register')->orderBy('id')->limit(2)->get()->all();
        $rows = [[$first->engine, $first->place]];
        $preview = $this->preview($rows, 'full');
        $this->get($preview->headers->get('Location'))->assertOk()->assertSee('перенесено в архив 838')
            ->assertSee('aria-label="Страницы предпросмотра"', false);
        $this->post(route('moonshine.map.create'), ['engine' => 'После предпросмотра', 'place' => 'Площадка'])->assertSessionHasNoErrors();
        $this->post(route('moonshine.map.import.publish'), ['preview_id' => $this->previewId($preview)])
            ->assertSessionHasErrorsIn('engineImport', ['workbook' => 'Книга или реестр изменились. Проверьте изменения заново.']);
        $this->assertSame(840, DB::table('engine_register')->where('active', true)->count());
        $this->assertDatabaseCount('engine_register_imports', 0);

        $preview = $this->preview($rows, 'full');
        $id = $this->previewId($preview);
        $this->post(route('moonshine.map.import.publish'), ['preview_id' => (string) Str::uuid()])
            ->assertSessionHasErrorsIn('engineImport', 'workbook');
        $this->post(route('moonshine.map.import.publish'), ['preview_id' => $id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('engine_register_imports', ['id' => $id, 'full' => true]);
        $this->assertSame([$first->id], DB::table('engine_register')->where('active', true)->pluck('id')->all());
        $this->getJson(route('dashboard.map.history', $second->id))->assertOk()
            ->assertJsonPath('versions.0.snapshot.active', false)->assertJsonPath('versions.1.snapshot.active', true);
    }

    public function test_invalid_workbook_returns_the_sheet_and_row_without_changing_the_register(): void
    {
        $this->signInForImport();
        $this->preview([['ОСО-новый', 'Площадка'], ['ОСО-ошибка', 'Площадка', '-1']], 'full')
            ->assertSessionHasErrorsIn('engineImport', 'workbook');
        $this->assertStringContainsString('Лист «Карта», строка 3', session('errors')->getBag('engineImport')->first('workbook'));
        $this->assertSame(839, DB::table('engine_register')->where('active', true)->count());
        $this->assertDatabaseCount('engine_register_versions', 0);
        $this->assertDatabaseCount('engine_register_imports', 0);
        $this->preview([[' ', ' ']], 'full')->assertSessionHasErrorsIn('engineImport', 'workbook');
        $this->assertSame(839, DB::table('engine_register')->where('active', true)->count());
    }

    public function test_unexpected_map_column_reports_the_sheet_and_cell_without_publishing(): void
    {
        $this->signInForImport();

        $this->preview([['ОСО-новый', 'Площадка'], ['ОСО-ошибка', 'Площадка', 8 => 'Лишнее значение']], 'full')
            ->assertSessionHasErrorsIn('engineImport', ['workbook' => 'Лист «Карта». Лишний столбец или неверный адрес ячейки I3.']);

        $this->assertDatabaseMissing('engine_register', ['engine' => 'ОСО-новый']);
        $this->assertSame(839, DB::table('engine_register')->where('active', true)->count());
        $this->assertDatabaseCount('engine_register_versions', 0);
        $this->assertDatabaseCount('engine_register_imports', 0);
    }

    public function test_xhr_preview_and_confirmation_open_the_review_and_publication_journal(): void
    {
        $this->signInForImport();
        $page = app(EngineRegisterPage::class);
        $this->withHeader('Accept', 'application/json');

        $this->preview([['Ошибка', 'Площадка', '-1']])->assertUnprocessable()->assertJsonValidationErrors('workbook');
        $preview = $this->preview([['Новый двигатель', 'Площадка']])->assertOk()->json('redirect');
        $this->get($preview, ['Accept' => 'text/html'])->assertOk()->assertSeeText('Предпросмотр изменений');
        $this->assertDatabaseMissing('engine_register', ['engine' => 'Новый двигатель']);
        parse_str(parse_url($preview, PHP_URL_QUERY), $query);

        $this->postJson(route('moonshine.map.import.publish'), ['preview_id' => $query['import_preview']])
            ->assertOk()->assertJsonPath('redirect', $page->importUrl());
        $this->get($page->importUrl(), ['Accept' => 'text/html'])->assertOk()
            ->assertSeeText('Добавлено 1')->assertSee('href="#engine-import-'.$query['import_preview'].'"', escape: false);
        $this->assertDatabaseHas('engine_register_imports', ['id' => $query['import_preview']]);
    }

    private function signInForImport(): MoonshineUser
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine')->withCookie(config('session.cookie'), session()->getId());

        return $admin;
    }

    private function preview(array $rows, string $mode = 'incremental'): TestResponse
    {
        $path = tempnam(storage_path('framework/cache'), 'map-import-test-');
        try {
            $workbook = new RegisterWorkbook('map');
            $workbook->write($path, [array_values(RegisterWorkbook::fields('map')), ...$rows]);

            return $this->from(app(EngineRegisterPage::class)->getUrl())->post(route('moonshine.map.import.preview'), [
                'workbook' => new UploadedFile($path, 'Карта ОСО.xlsx', test: true),
                'mode' => $mode,
                'snapshot_date' => '2026-12-07',
            ]);
        } finally {
            unlink($path);
        }
    }

    private function previewId(TestResponse $response): string
    {
        $response->assertRedirect()->assertSessionHasNoErrors();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['import_preview'];
    }
}
