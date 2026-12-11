<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class ServiceKpiDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_approved_workbook_matches_all_legacy_indicator_mappings(): void
    {
        $path = storage_path('app/excel-templates/KPI.xlsx');
        if (! is_file($path)) {
            $this->markTestSkipped('Локальный утверждённый шаблон KPI отсутствует.');
        }

        $rows = app(ServiceKpiWorkbook::class)->read($path);
        $archive = json_decode(file_get_contents(database_path('seeders/service-kpi-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        $mapping = json_decode(file_get_contents(database_path('seeders/service-kpi-identifiers-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        $codes = [];
        foreach ($archive['services'] as $group) {
            $header = $rows[$group['row']];
            $this->assertSame(Str::squish($group['name']), Str::squish($header[0]));
            $this->assertSame('', trim($header[1] ?? ''));
            foreach ($group['rows'] as $row) {
                [$code, $name] = $rows[$row['row']];
                $this->assertSame($mapping[$group['id']]['indicators'][$row['number']], $code);
                $this->assertSame(Str::squish($row['name']), Str::squish($name));
                $codes[] = strtolower($code);
            }
        }
        $this->assertCount(57, $mapping);
        $this->assertCount(167, $codes);
        $this->assertCount(167, array_unique($codes));
    }

    public function test_backfill_links_legacy_rows_and_preserves_every_published_value(): void
    {
        $archive = json_decode(file_get_contents(database_path('seeders/service-kpi-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        $register = DB::table('service_kpi_registers')->where('year', 2026)->sole();
        $published = json_decode($register->services, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($archive['months'], json_decode($register->months, true, flags: JSON_THROW_ON_ERROR));
        $this->assertCount(57, $published);
        $this->assertDatabaseCount('service_kpi_groups', 57);
        $this->assertDatabaseCount('service_kpi_indicators', 167);
        foreach ($archive['services'] as $index => $legacy) {
            $actual = $published[$index];
            $this->assertNotEmpty($actual['group_code']);
            unset($actual['group_code']);
            foreach ($actual['rows'] as $row => &$indicator) {
                $this->assertNotEmpty($indicator['indicator_code']);
                $this->assertSame($legacy['rows'][$row]['values'], $indicator['values']);
                unset($indicator['indicator_code']);
            }
            unset($indicator);
            $this->assertEquals($legacy, $actual);
        }
        $groups = DB::table('service_kpi_groups')->whereIn('code_key', ['feo', 'feo_btz'])->pluck('id', 'code_key');
        $this->assertCount(2, $groups);
        $this->assertDatabaseHas('service_kpi_indicators', ['code' => 'Feo_01', 'group_id' => $groups['feo']]);
        $this->assertDatabaseHas('service_kpi_indicators', ['code' => 'Feo_Btz_01', 'group_id' => $groups['feo_btz']]);
        $parent = DB::table('service_kpi_indicators')->where('code_key', 'ceh_001_03')->sole();
        $this->assertDatabaseHas('service_kpi_indicators', ['code' => 'Ceh_001_03_01', 'parent_id' => $parent->id, 'group_id' => $parent->group_id]);
        $this->assertSame(6, DB::table('service_kpi_indicators')->whereNotNull('parent_id')->count());
    }

    public function test_backfill_rejects_an_unmapped_additional_workbook_before_touching_data(): void
    {
        $registers = DB::table('service_kpi_registers');
        $original = (clone $registers)->where('year', 2026)->sole();
        $published = json_decode($original->services, true, flags: JSON_THROW_ON_ERROR);
        $group = $published[0];
        $group['rows'][0]['number'] = '999';
        (clone $registers)->where('year', 2026)->update([
            'additional_workbooks' => json_encode([['services' => [$group]]], JSON_THROW_ON_ERROR),
        ]);
        $before = (clone $registers)->where('year', 2026)->sole();
        $migration = require database_path('migrations/2026_12_11_085002_backfill_service_kpi_identifiers.php');

        $this->assertThrows(fn () => $migration->up(), RuntimeException::class, 'год 2026, дополнительная книга №1');
        $this->assertEquals($before, $registers->where('year', 2026)->sole());
        $this->assertDatabaseCount('service_kpi_groups', 57);
        $this->assertDatabaseCount('service_kpi_indicators', 167);
    }

    public function test_database_reserves_archived_codes_case_insensitively(): void
    {
        $indicators = DB::table('service_kpi_indicators');
        $original = (clone $indicators)->where('code_key', 'dit_01')->sole();
        (clone $indicators)->where('id', $original->id)->update(['name' => 'Новое название', 'archived_at' => now()]);
        $this->assertDatabaseHas('service_kpi_indicators', ['id' => $original->id, 'code' => 'Dit_01', 'name' => 'Новое название']);
        $this->assertThrows(fn () => DB::table('service_kpi_groups')->insert(['code' => 'dIT', 'name' => 'Другой ДИТ']), UniqueConstraintViolationException::class);
        $this->assertThrows(fn () => $indicators->insert([
            'group_id' => $original->group_id, 'code' => 'dIT_01', 'name' => 'Новый показатель',
        ]), UniqueConstraintViolationException::class);
    }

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

    public function test_viewing_requires_the_department_grant(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $this->get(route('dashboard.kpi'))->assertRedirect(route('moonshine.login'));
        $this->actingAs($moderator, 'moonshine')->get(route('dashboard.kpi'))->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('kpi', null)->where('kpiUrl', null));
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('kpi', false)->json('token');
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'kpi']);
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->assertJsonPath('kpi', true)->json('token'));
        $this->get(route('dashboard.kpi'))->assertOk();
        $this->actingAs($viewer, 'moonshine')->get(route('dashboard.kpi'))->assertOk();
    }

    public function test_import_reads_excel_percentages_cached_formulas_and_sparse_source_rows_atomically(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $path = tempnam(storage_path('framework/cache'), 'kpi-test-');
        $workbook = app(ServiceKpiWorkbook::class);
        $publish = fn (bool $replace = false): array => $workbook->publish(2027, 'KPI.xlsx', $path, $replace);
        try {
            $workbook->write($path, $workbook->template(2026, false));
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
            $this->post(route('moonshine.register-import.store', 'kpi'), [
                'year' => 2027, 'mode' => 'skip',
                'workbook' => new UploadedFile($path, 'KPI.xlsx', test: true),
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->get(route('dashboard.kpi', ['year' => 2027]))->assertInertia(fn (Page $p) => $p
                ->where('kpi.count', 4)->where('kpi.low', 2)->where('kpi.deviating', 2)->where('kpi.matrix.0.periods.1.file', 'KPI.xlsx')
                ->where('kpi.matrix.0.periods.1.rows.0.value', 98)->where('kpi.matrix.0.periods.2.rows.0.value', 0)
                ->where('kpi.matrix.0.periods.1.rows.1.row', 6)->where('kpi.matrix.0.periods.1.rows.1.value', 99)->where('kpi.matrix.0.periods.1.rows.2.value', null));
            $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
            $revision = DB::table('service_kpi_registers')->where('year', 2027)->value('revision');
            $workbook->write($path, [...$rows, ['1', 'Повтор номера', 100]]);
            $this->assertThrows($publish, ValidationException::class);
            $workbook->write($path, [['№', 'Показатель', 'Март'], ['Служба'], ['1', 'Брак', 120]]);
            $this->assertThrows($publish, ValidationException::class);
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2027, 'revision' => $revision]);
            $workbook->write($path, [['№', 'Показатель', 'Март', 'Январь', 'Апрель'], ['Служба Б'], 5 => ['1', 'Брак', 0, 100],
                8 => ['Служба А'], 10 => ['1', 'Выпуск', 100, 'исправление старого месяца']]);
            $this->assertSame(['added' => ['Март'], 'skipped' => ['Январь'], 'empty' => ['Апрель']], $publish());
            $this->get(route('dashboard.kpi', ['year' => 2027, 'service' => '2']))->assertInertia(fn (Page $p) => $p
                ->where('kpi.matrix.0.periods.1.rows.0.value', 98)->where('kpi.matrix.0.periods.1.rows.0.row', 3)
                ->where('kpi.matrix.0.periods.3.rows.0.value', 100)->where('kpi.matrix.0.periods.3.rows.0.row', 11)
                ->where('kpi.matrix.0.periods.3.column', 'C')->missing('kpi.months.4'));
            $after = DB::table('service_kpi_registers')->where('year', 2027)->value('revision');
            $publish();
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2027, 'revision' => $after]);
            $workbook->write($path, [['№', 'Наименование', 'Январь'], ['Служба А'], ['1', 'Выпуск', 55]]);
            $publish(replace: true);
            $this->get(route('dashboard.kpi', ['year' => 2027, 'service' => '2']))->assertInertia(fn (Page $p) => $p
                ->where('kpi.matrix.0.periods.1.rows.0.value', 55)->where('kpi.matrix.0.periods.3.rows.0.value', 100));
            $this->get(route('dashboard.kpi', ['year' => 2026]))->assertInertia(fn (Page $p) => $p->where('kpi.count', 1660));
        } finally {
            unlink($path);
        }
    }
}
