<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\ServiceKpiImportPage;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;
use ZipArchive;

class ServiceKpiDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_filters_and_source_coordinates_match_the_register(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get('/')->assertInertia(fn (Page $p) => $p->has('kpi.segments', 10)
            ->where('kpi.count', 1660)->where('kpi.deviating', 12)->where('kpi.low', 30)
            ->where('kpi.serviceCount', 57)->missing('kpi.matrix'));
        $this->get(route('dashboard.kpi'))->assertInertia(fn (Page $p) => $p->component('ServiceKpi', false)
            ->has('kpi.matrix', 57)->has('kpi.options', 57)->where('kpi.matrix.0.periods.1.sheet', 'Лист1')
            ->where('kpi.average', fn (float $v): bool => round($v, 6) === 99.743367));
        $this->get(route('dashboard.kpi', ['month' => 1, 'service' => '2']))->assertInertia(fn (Page $p) => $p
            ->has('kpi.matrix', 1)->where('kpi.matrix.0.name', 'ДИТ (252)')->where('kpi.matrix.0.periods.1.rows.0.row', 3)
            ->where('kpi.count', 3)->where('month', 1));
        $this->get(route('dashboard.kpi', ['month' => 12]))->assertSessionHasErrors('month');
        $this->get(route('dashboard.kpi', ['service' => 'unknown']))->assertSessionHasErrors('service');
    }

    public function test_viewing_importing_and_assigning_require_their_own_permissions(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $admin = MoonshineUser::factory()->create();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $page = app(ServiceKpiImportPage::class)->getUrl();
        $this->get(route('dashboard.kpi'))->assertRedirect(route('moonshine.login'));
        $this->actingAs($moderator, 'moonshine')->get(route('dashboard.kpi'))->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('kpi', null)->where('kpiUrl', null));
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('kpi', false)->json('token');
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'kpi']);
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->assertJsonPath('kpi', true)->json('token'));
        $this->get(route('dashboard.kpi'))->assertOk();
        $this->get($page)->assertForbidden();
        $this->get(route('moonshine.kpi.template', ['year' => 2026]))->assertForbidden();
        $this->post(route('moonshine.kpi.import'))->assertForbidden();
        $grant = ['division_id' => $division->id, 'enabled' => 1];
        $this->put(route('moonshine.kpi.assign'), $grant)->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.kpi.assign'), $grant)->assertSessionHasNoErrors();
        $this->actingAs($moderator, 'moonshine')->get($page)->assertOk()->assertSee('Импортировать и опубликовать');
        $this->actingAs($viewer, 'moonshine')->get(route('dashboard.kpi'))->assertOk();
        $this->post(route('moonshine.kpi.import'))->assertForbidden();
    }

    public function test_import_reads_excel_percentages_cached_formulas_and_sparse_source_rows_atomically(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $download = $this->get(route('moonshine.kpi.template', ['year' => 2026]))->assertDownload();
        $path = $download->baseResponse->getFile()->getPathname();
        $workbook = app(ServiceKpiWorkbook::class);
        $submit = fn (string $mode = 'skip') => $this->post(route('moonshine.kpi.import'), ['mode' => $mode, 'year' => 2027, 'workbook' => new UploadedFile($path, 'KPI.xlsx', test: true)]);
        try {
            $this->assertSame('Ноябрь', $workbook->read($path)[1][2]);
            $rows = [['№', 'Показатель', 'Январь', 'Февраль'], ['Служба А'], ['1', 'Выпуск', 0.98, 0],
                5 => ['2', 'Срок', ['formula' => '100-1', 'value' => 99]],
                6 => ['3', 'Группа'], 7 => ['Служба Б'], 8 => ['1', 'Брак', '97,99999%']];
            $workbook->write($path, $rows);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="10"/></cellXfs></styleSheet>');
            $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('r="C3"', 'r="C3" s="1"', $zip->getFromName('xl/worksheets/sheet1.xml')));
            $zip->close();
            $token = $this->getJson(route('dashboard.changes'))->json('token');
            $submit()->assertSessionHasNoErrors();
            $this->get(route('dashboard.kpi', ['year' => 2027]))->assertInertia(fn (Page $p) => $p
                ->where('kpi.count', 4)->where('kpi.low', 2)->where('kpi.deviating', 2)->where('kpi.matrix.0.periods.1.file', 'KPI.xlsx')
                ->where('kpi.matrix.0.periods.1.rows.0.value', 98)->where('kpi.matrix.0.periods.2.rows.0.value', 0)
                ->where('kpi.matrix.0.periods.1.rows.1.row', 6)->where('kpi.matrix.0.periods.1.rows.1.value', 99)->where('kpi.matrix.0.periods.1.rows.2.value', null));
            $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
            $revision = DB::table('service_kpi_registers')->where('year', 2027)->value('revision');
            $workbook->write($path, [...$rows, ['1', 'Повтор номера', 100]]);
            $submit()->assertSessionHasErrors('workbook');
            $workbook->write($path, [['№', 'Показатель', 'Март'], ['Служба'], ['1', 'Брак', 120]]);
            $submit()->assertSessionHasErrors('workbook');
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2027, 'revision' => $revision]);
            $workbook->write($path, [['№', 'Показатель', 'Март', 'Январь', 'Апрель'], ['Служба Б'], 5 => ['1', 'Брак', 0, 100],
                8 => ['Служба А'], 10 => ['1', 'Выпуск', 100, 'исправление старого месяца']]);
            $submit()->assertSessionHasNoErrors()->assertSessionHas('kpi_status', 'Добавлены: Март. Уже были в регистре: Январь. Без значений: Апрель.');
            $this->get(route('dashboard.kpi', ['year' => 2027, 'service' => '2']))->assertInertia(fn (Page $p) => $p
                ->where('kpi.matrix.0.periods.1.rows.0.value', 98)->where('kpi.matrix.0.periods.1.rows.0.row', 3)
                ->where('kpi.matrix.0.periods.3.rows.0.value', 100)->where('kpi.matrix.0.periods.3.rows.0.row', 11)
                ->where('kpi.matrix.0.periods.3.column', 'C')->missing('kpi.months.4'));
            $after = DB::table('service_kpi_registers')->where('year', 2027)->value('revision');
            $submit()->assertSessionHasNoErrors();
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2027, 'revision' => $after]);
            $workbook->write($path, [['№', 'Наименование', 'Январь'], ['Служба А'], ['1', 'Выпуск', 55]]);
            $submit('replace')->assertSessionHasNoErrors();
            $this->get(route('dashboard.kpi', ['year' => 2027, 'service' => '2']))->assertInertia(fn (Page $p) => $p
                ->where('kpi.matrix.0.periods.1.rows.0.value', 55)->where('kpi.matrix.0.periods.3.rows.0.value', 100));
            $this->get(route('dashboard.kpi', ['year' => 2026]))->assertInertia(fn (Page $p) => $p->where('kpi.count', 1660));
        } finally {
            unlink($path);
        }
    }
}
