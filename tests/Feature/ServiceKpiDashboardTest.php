<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\Dashboard\ServiceKpiRegister;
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

    public function test_download_keeps_kpi_formatting_with_the_current_indicator_list(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $workbook = app(ServiceKpiWorkbook::class);
        foreach ([false, true] as $changed) {
            if ($changed) {
                DB::table('service_kpi_indicators')->where('code', 'Dit_02')->update(['archived_at' => now()]);
                DB::table('service_kpi_indicators')->where('code', 'Dit_03')->update(['name' => 'План & факт']);
            }
            $download = $this->get(route('moonshine.register-import.template', ['dataset' => 'kpi', 'year' => 2026]))
                ->assertDownload('KPI 2026.xlsx');
            $path = $download->baseResponse->getFile()->getPathname();
            try {
                $this->assertSame($workbook->template(2026, true), array_values($workbook->read($path)));
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($path));
                $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
                $styles = $zip->getFromName('xl/styles.xml');
                $zip->close();
                $this->assertStringContainsString('Times New Roman', $styles);
                $this->assertStringContainsString('wrapText="1"', $styles);
                $this->assertStringContainsString('ref="A2:N2"', $sheet);
                $this->assertStringContainsString('r="3" ht="44.25"', $sheet);
                $this->assertStringNotContainsString('FFFFFF00', $styles);
                $this->assertStringContainsString('r="N3" s="5"', $sheet);
            } finally {
                unlink($path);
            }
        }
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
            $rows = [[ServiceKpiWorkbook::CODE_HEADER, 'Показатель', 'Январь', 'Февраль'], ['ДИТ (252)'], ['Dit_Test_01', 'Выпуск', 0.98, 0],
                5 => ['Dit_Test_02', 'Срок', ['formula' => '100-1', 'value' => 99]],
                6 => ['Dit_Test_03', 'Группа'], 7 => ['ФЭО (259)'], 8 => ['Feo_Test_01', 'Брак', '97,99999%']];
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
            $workbook->write($path, [...$rows, ['dit_test_01', 'Повтор кода в другой группе', 100]]);
            $this->assertThrows($publish, ValidationException::class);
            $workbook->write($path, [[ServiceKpiWorkbook::CODE_HEADER, 'Показатель', 'Январь'], ['ФЭО (259)'], ['Feo_Test_01', 'Брак', 120]]);
            $this->assertThrows($publish, ValidationException::class);
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2027, 'revision' => $revision]);
            $workbook->write($path, [[ServiceKpiWorkbook::CODE_HEADER, 'Показатель', 'Март', 'Январь', 'Апрель'], ['ФЭО (259)'], 5 => ['Feo_Test_01', 'Брак', 0, 100],
                8 => ['ДИТ (252)'], 10 => ['Dit_Test_01', 'Выпуск', 100, 91]]);
            $result = $publish();
            $this->assertSame(['Март'], $result['added']);
            $this->assertSame(['Январь'], $result['skipped']);
            $this->assertSame(['Апрель'], $result['empty']);
            $this->get(route('dashboard.kpi', ['year' => 2027, 'service' => 'Dit']))->assertInertia(fn (Page $p) => $p
                ->where('kpi.matrix.0.periods.1.rows.0.value', 98)->where('kpi.matrix.0.periods.1.rows.0.row', 3)
                ->where('kpi.matrix.0.periods.3.rows.0.value', 100)->where('kpi.matrix.0.periods.3.rows.0.row', 11)
                ->where('kpi.matrix.0.periods.3.column', 'C')->missing('kpi.months.4'));
            $after = DB::table('service_kpi_registers')->where('year', 2027)->value('revision');
            $publish();
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2027, 'revision' => $after]);
            $workbook->write($path, [[ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь'], ['ДИТ (252)'], ['Dit_Test_01', 'Выпуск', 55]]);
            $publish(replace: true);
            $this->get(route('dashboard.kpi', ['year' => 2027, 'service' => 'Dit']))->assertInertia(fn (Page $p) => $p
                ->where('kpi.matrix.0.periods.1.rows.0.value', 55)->where('kpi.matrix.0.periods.1.rows.1.value', 99)
                ->where('kpi.matrix.0.periods.1.rows.1.source.column', 'C')->where('kpi.matrix.0.periods.3.rows.0.value', 100));
            $this->get(route('dashboard.kpi', ['year' => 2026]))->assertInertia(fn (Page $p) => $p->where('kpi.count', 1660));
        } finally {
            unlink($path);
        }
    }

    public function test_monthly_versions_preserve_codes_values_names_and_all_publications_of_an_import(): void
    {
        $workbook = app(ServiceKpiWorkbook::class);
        $register = app(ServiceKpiRegister::class);
        $header = [ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь', 'Февраль'];
        $base = [1 => $header, ['ДИТ (252)'], ['Dit_History', 'Первое имя', 76], ['Dit_Fill', 'Заполнение'], ['Dit_Keep', 'Остаётся', 50]];
        $first = $workbook->publishRows(2028, 'first.xlsx', $base, false);
        $this->assertSame(['Январь'], $first['added']);
        $this->assertSame(['Февраль'], $first['empty']);
        $this->assertSame([], $workbook->publishRows(2028, 'copy.xlsx', $base, true)['revisions']);

        $next = [1 => $header, ['ДИТ (252)'], ['Dit_Fill', 'Заполнение', 0], ['DIT_HISTORY', 'Первое имя', 12], ['Dit_New', 'Новый', 33]];
        $second = $workbook->publishRows(2028, 'skip.xlsx', $next, false);
        $this->assertSame(['Январь'], $second['updated']);
        $run = DB::table('register_import_runs')->insertGetId([
            'dataset' => 'kpi', 'source' => 'kpi', 'trigger' => 'manual', 'started_at' => now(), 'status' => 'running', 'stage' => 'registered',
        ]);
        $final = [1 => $header, ['ДИТ (252)'], ['Dit_New', 'Новый', null, 18], ['dit_history', 'Новое имя', 0, 32]];
        $third = $workbook->publishRows(2028, 'replace.xlsx', $final, true, $run);
        $this->assertSame(['Январь'], $third['updated']);
        $this->assertSame(['Февраль'], $third['added']);
        $this->assertSame($third['revisions'][1], $third['revisions'][2]);
        $this->assertSame(2, DB::table('service_kpi_month_versions')->where('run_id', $run)->count());

        $read = fn (array $result): array => array_column($register->monthRevision(2028, 1, $result['revisions'][1])['snapshot']['services'][0]['rows'], null, 'indicator_code');
        $early = $read($first);
        $filled = $read($second);
        $latest = $read($third);
        $this->assertEquals([76], $early['Dit_History']['values']);
        $this->assertEquals([76], $filled['Dit_History']['values']);
        $this->assertEquals([0], $filled['Dit_Fill']['values']);
        $this->assertEquals([33], $latest['Dit_New']['values']);
        $this->assertEquals([50], $latest['Dit_Keep']['values']);
        $this->assertEquals([0], $latest['Dit_History']['values']);
        $this->assertSame('Первое имя', $early['Dit_History']['name']);
        $this->assertSame('Новое имя', $latest['Dit_History']['name']);
        $this->assertSame($early['Dit_History']['indicator_id'], $latest['Dit_History']['indicator_id']);
        $this->assertSame('first.xlsx', $latest['Dit_Keep']['source']['file']);
        $this->assertSame([], $workbook->publishRows(2028, 'repeat.xlsx', [1 => $header, ['ДИТ (252)'], $final[4], $final[3]], true)['revisions']);
        $this->assertDatabaseHas('service_kpi_registers', ['year' => 2028, 'revision' => $third['revisions'][1]]);

        $nextYear = $workbook->publishRows(2029, 'new-year.xlsx', $final, true);
        $this->assertNotSame($third['revisions'][1], $nextYear['revisions'][1]);
        $this->assertSame($early['Dit_History']['indicator_id'], $register->monthRevision(2029, 1, $nextYear['revisions'][1])['snapshot']['services'][0]['rows'][1]['indicator_id']);
    }

    public function test_failure_during_second_month_rolls_back_first_month_and_new_codes(): void
    {
        $writes = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$writes): void {
            if (str_starts_with($sql, 'insert') && str_contains($sql, 'service_kpi_month_versions') && ++$writes === 2) {
                throw new RuntimeException('Simulated KPI history write failure');
            }
        });
        $rows = [1 => [ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь', 'Февраль'], ['ДИТ (252)'], ['Dit_Rollback', 'Показатель', 60, 70]];
        $publish = fn (): array => app(ServiceKpiWorkbook::class)->publishRows(2028, 'rollback.xlsx', $rows, true);
        $this->assertThrows($publish, RuntimeException::class, 'Simulated KPI history write failure');
        $this->assertDatabaseMissing('service_kpi_registers', ['year' => 2028]);
        $this->assertDatabaseMissing('service_kpi_month_versions', ['year' => 2028]);
        $this->assertDatabaseMissing('service_kpi_indicators', ['code' => 'Dit_Rollback']);
        $this->assertCount(2, $publish()['revisions']);
    }

    public function test_first_change_keeps_the_legacy_months_and_parent_relationships_restorable(): void
    {
        $year = 2026;
        $annual = DB::table('service_kpi_registers')->where('year', $year)->sole();
        $previousBook = ServiceKpiRegister::books($annual)[0];
        $indicator = $previousBook['services'][0]['rows'][0];
        $rows = [1 => [ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь'], [$previousBook['services'][0]['name']],
            [$indicator['indicator_code'], $indicator['name'], 0]];
        $result = app(ServiceKpiWorkbook::class)->publishRows($year, 'january.xlsx', $rows, true);
        $register = app(ServiceKpiRegister::class);
        $before = $register->monthRevision($year, 1, $annual->revision);
        $after = $register->monthRevision($year, 1, $result['revisions'][1]);
        $this->assertNull($before['published_at']);
        $this->assertSame([$indicator['values'][0]], $before['snapshot']['services'][0]['rows'][0]['values']);
        $this->assertEquals([0], $after['snapshot']['services'][0]['rows'][0]['values']);
        $groups = array_column($before['snapshot']['services'], null, 'group_code');
        $workshop = array_column($groups['Ceh_001']['rows'], null, 'indicator_code');
        $this->assertSame('Ceh_001_03', $workshop['Ceh_001_03_01']['parent_code']);
        $this->assertNotNull($register->monthRevision($year, 2, $annual->revision));
        $this->assertNull($register->monthRevision($year, 2, $result['revisions'][1]));
    }

    public function test_approved_workbook_can_publish_and_repeat_in_a_new_year(): void
    {
        $path = storage_path('app/excel-templates/KPI.xlsx');
        if (! is_file($path)) {
            $this->markTestSkipped('Локальный утверждённый шаблон KPI отсутствует.');
        }

        $workbook = app(ServiceKpiWorkbook::class);
        $first = $workbook->publish(2030, 'KPI.xlsx', $path);
        $this->assertNotEmpty($first['revisions']);
        $this->assertSame([], $workbook->publish(2030, 'KPI.xlsx', $path, true)['revisions']);
        $this->assertSame(count($first['added']), DB::table('service_kpi_month_versions')->where('year', 2030)->count());
    }
}
