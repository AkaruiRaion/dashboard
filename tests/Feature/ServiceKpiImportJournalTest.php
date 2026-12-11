<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\MoonShine\Pages\ServiceKpiImportPage;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class ServiceKpiImportJournalTest extends TestCase
{
    use RefreshDatabase;

    private const int YEAR = 2028;

    private const array HEADER = [ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь', 'Март', 'Февраль'];

    public function test_journal_links_all_published_months_and_preserves_a_repeated_attempt(): void
    {
        $this->withoutVite();
        $operator = MoonshineUser::factory()->create();
        $this->actingAs($operator, 'moonshine');
        $rows = [self::HEADER, ['ДИТ (252)'], ['Dit_Journal', 'Срок', 60, 0]];
        $response = $this->upload($rows, 'first-kpi.xlsx');
        $first = DB::table('register_import_runs')->sole();
        $response->assertRedirect($this->journalUrl(['run' => $first->id]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('register_import_runs', [
            'id' => $first->id, 'dataset' => 'kpi', 'source' => 'kpi', 'filename' => 'first-kpi.xlsx',
            'operator_id' => $operator->id, 'operator_name' => $operator->name, 'report_year' => self::YEAR,
            'trigger' => 'manual', 'mode' => 'skip', 'status' => 'succeeded', 'stage' => 'completed',
        ]);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $first->sha256);
        $this->assertGreaterThan(0, $first->file_size);
        $this->assertNotNull($first->finished_at);

        $versions = DB::table('service_kpi_month_versions')->where('run_id', $first->id)->orderBy('month')->get();
        $this->assertSame([1, 3], $versions->pluck('month')->all());
        $this->assertSame([$first->revision, $first->revision], $versions->pluck('revision')->all());
        $this->assertDatabaseHas('register_import_items', [
            'run_id' => $first->id, 'year' => self::YEAR, 'month' => 3, 'item_key' => 'Dit_Journal',
            'sheet' => 'Лист1', 'row_number' => 3, 'cell' => 'D3', 'result' => 'added', 'history_revision' => $first->revision,
        ]);
        $period = ['dataset' => 'kpi', 'year' => self::YEAR, 'filename' => 'FIRST-KPI.XLSX'];
        foreach ([1, 3] as $month) {
            $this->get($this->journalUrl([...$period, 'month' => $month]))->assertOk()
                ->assertSee('first-kpi.xlsx')->assertSee('01.2028')->assertSee('03.2028')->assertDontSee('02.2028');
        }
        $this->get($this->journalUrl([...$period, 'month' => 2]))->assertOk()->assertDontSee('first-kpi.xlsx');
        $this->get($this->journalUrl([...$period, 'year' => 2029, 'month' => 3]))->assertOk()->assertDontSee('first-kpi.xlsx');

        $this->upload($rows, 'repeat-kpi.xlsx', json: true)->assertOk();
        $repeat = DB::table('register_import_runs')->where('filename', 'repeat-kpi.xlsx')->sole();
        $this->assertSame('succeeded', $repeat->status);
        $this->assertNull($repeat->revision);
        $this->assertDatabaseCount('service_kpi_month_versions', 2);
        $this->assertDatabaseHas('register_import_items', [
            'run_id' => $repeat->id, 'month' => 3, 'result' => 'skipped', 'reason' => 'unchanged', 'history_revision' => null,
        ]);
        $this->get($this->journalUrl(['run' => $repeat->id, 'revision_month' => 3]))->assertNotFound();

        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Journal', 'Срок']], 'blank-kpi.xlsx', 'replace')->assertSessionHasNoErrors();
        $blank = DB::table('register_import_runs')->where('filename', 'blank-kpi.xlsx')->sole();
        $blankCell = DB::table('register_import_items')->where('run_id', $blank->id)->where('month', 3)->sole();
        $this->assertNull($blank->revision);
        $this->assertSame('empty_cell', $blankCell->reason);
        $this->assertSame(0.0, json_decode($blankCell->details, true, flags: JSON_THROW_ON_ERROR)['after']);
        $this->assertDatabaseCount('service_kpi_month_versions', 2);
        $this->get($this->journalUrl(['dataset' => 'kpi', 'year' => self::YEAR, 'month' => 3]))->assertOk()->assertDontSee('blank-kpi.xlsx');

        $revisionUrl = $this->journalUrl(['run' => $first->id, 'revision_month' => 3]);
        $this->get($this->journalUrl(['run' => $first->id]))->assertOk()
            ->assertSee('Январь 2028 · редакция №1')->assertSee('Март 2028 · редакция №1')->assertSee($revisionUrl.'#month-revision');
        $this->get($revisionUrl)->assertOk()->assertSee('Снимок KPI 03.2028 · редакция №1')
            ->assertSee('ДИТ (252)')->assertSee('Dit_Journal')->assertSee('0 %');
    }

    public function test_journal_reports_added_values_corrections_and_preserved_values(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Value', 'Срок', 60], ['Dit_Fill', 'Выпуск'], ['Dit_Keep', 'Брак', 43]], 'base.xlsx');
        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Value', 'Срок', 70], ['Dit_Fill', 'Выпуск', 0]], 'fill.xlsx');
        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Value', 'Срок', 0], ['Dit_Keep', 'Брак']], 'correct.xlsx', 'replace');
        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Value', 'Новый срок', 0]], 'rename.xlsx', 'replace');

        $items = DB::table('register_import_items')->join('register_import_runs', 'run_id', '=', 'register_import_runs.id')
            ->where('month', 1)->get(['filename', 'run_id', 'item_key', 'result', 'reason', 'details'])->keyBy(fn (object $item): string => $item->filename.'/'.$item->item_key);
        $expected = [
            'fill.xlsx/Dit_Value' => ['skipped', 'different', 60.0, 60.0],
            'fill.xlsx/Dit_Fill' => ['added', 'missing_value', null, 0.0],
            'correct.xlsx/Dit_Value' => ['replaced', 'value_changed', 60.0, 0.0],
            'correct.xlsx/Dit_Keep' => ['skipped', 'empty_cell', 43.0, 43.0],
            'rename.xlsx/Dit_Value' => ['replaced', 'name_changed', 0.0, 0.0],
        ];
        foreach ($expected as $key => $values) {
            $item = $items[$key];
            $details = json_decode($item->details, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($values, [$item->result, $item->reason, $details['before'], $details['after']]);
            $this->assertSame('Dit', $details['group_code']);
            $this->assertSame(['252'], $details['divisions']);
        }

        $corrected = $items['correct.xlsx/Dit_Value'];
        $this->get($this->journalUrl(['run' => $corrected->run_id, 'result' => 'replaced']))->assertOk()
            ->assertSee('<td>60 %</td>', false)->assertSee('<td>0 %</td>', false)->assertSee('<td>252</td>', false)->assertSee('C3')->assertDontSee('Dit_Keep');
        $this->get($this->journalUrl(['run' => $corrected->run_id, 'revision_month' => 1]))->assertOk()
            ->assertSee('Снимок KPI 01.2028 · редакция №3')->assertSee('Dit_Fill')->assertDontSee('Новый срок');
    }

    public function test_validation_failures_are_registered_and_identify_the_rejected_cell(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->postJson(route('moonshine.register-import.store', 'kpi'), ['year' => 'abc', 'mode' => 'invalid'])->assertOk();
        $registered = DB::table('register_import_runs')->sole();
        $this->assertSame('registered', $registered->stage);
        $this->assertNull($registered->report_year);
        $this->assertNull($registered->mode);
        $this->postJson(route('moonshine.register-import.store', 'kpi'), [
            'year' => self::YEAR, 'mode' => 'skip', 'workbook' => UploadedFile::fake()->createWithContent('broken.xlsx', 'invalid ZIP'),
        ])->assertOk();
        $broken = DB::table('register_import_runs')->where('filename', 'broken.xlsx')->sole();
        $this->assertSame('failed', $broken->status);
        $this->assertSame('validated', $broken->stage);
        $response = $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Never', 'Срок', 75, 120]], 'invalid.xlsx', json: true);
        $failed = DB::table('register_import_runs')->where('filename', 'invalid.xlsx')->sole();
        $response->assertOk()->assertJsonPath('redirect', $this->journalUrl(['run' => $failed->id]));
        $this->assertSame('failed', $failed->status);
        $this->assertDatabaseHas('register_import_items', [
            'run_id' => $failed->id, 'year' => self::YEAR, 'month' => 3, 'sheet' => 'Лист1', 'row_number' => 3,
            'cell' => 'D3', 'item_key' => 'Dit_Never', 'result' => 'rejected', 'reason' => 'validation',
        ]);
        $this->get($this->journalUrl(['run' => $failed->id]))->assertOk()->assertSee('В ячейке D3 ожидается число от 0 до 100%.');

        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Never', 'Срок', 75], ['Неизвестная служба'], ['Other', 'Факт', 85]], 'unknown.xlsx')
            ->assertSessionHasErrors('workbook');
        $unknown = DB::table('register_import_runs')->where('filename', 'unknown.xlsx')->sole();
        $this->assertDatabaseHas('register_import_items', ['run_id' => $unknown->id, 'row_number' => 4, 'sheet' => 'Лист1', 'result' => 'rejected']);
        $this->assertDatabaseMissing('service_kpi_indicators', ['code' => 'Dit_Never']);
        $this->assertDatabaseMissing('service_kpi_registers', ['year' => self::YEAR]);
        $this->assertDatabaseCount('service_kpi_month_versions', 0);
    }

    #[TestWith(['Dit_Duplicate'])]
    #[TestWith(['dit_duplicate'])]
    public function test_duplicate_code_reports_both_workbook_cells(string $duplicate): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $response = $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Duplicate', 'Срок', 60], [$duplicate, 'Факт', 75]], 'duplicate.xlsx', 'replace');

        $run = DB::table('register_import_runs')->sole();
        $response->assertRedirect($this->journalUrl(['run' => $run->id]))->assertSessionHasErrors('workbook');
        $this->assertSame('failed', $run->status);
        $this->assertDatabaseHas('register_import_items', [
            'run_id' => $run->id, 'sheet' => 'Лист1', 'row_number' => 4, 'cell' => 'A4',
            'item_key' => $duplicate, 'result' => 'rejected', 'reason' => 'validation',
        ]);
        $this->get($this->journalUrl(['run' => $run->id]))
            ->assertSee("Код «{$duplicate}» в ячейке A4 повторяется. Первое вхождение в ячейке A3.");
        $this->assertDatabaseMissing('service_kpi_registers', ['year' => self::YEAR]);
        $this->assertDatabaseMissing('service_kpi_indicators', ['code' => 'Dit_Duplicate']);
    }

    public function test_duplicate_group_is_reported_as_a_validation_failure(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_First', 'Срок', 60], ['дит (252)'], ['Dit_Second', 'Факт', 75]], 'duplicate-group.xlsx');

        $run = DB::table('register_import_runs')->sole();
        $this->assertDatabaseHas('register_import_items', ['run_id' => $run->id, 'sheet' => 'Лист1', 'row_number' => 4, 'result' => 'rejected', 'reason' => 'validation']);
        $this->get($this->journalUrl(['run' => $run->id]))->assertSee('Строка 4: служба «дит (252)» повторяется.');
        $this->assertDatabaseMissing('service_kpi_registers', ['year' => self::YEAR]);
    }

    public function test_failure_to_finalize_the_journal_rolls_back_details_snapshots_register_and_catalog(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload([self::HEADER, ['ДИТ (252)'], ['Dit_Before', 'Срок', 42]], 'before.xlsx');
        $before = DB::table('service_kpi_registers')->where('year', self::YEAR)->sole();
        $fail = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'update') && str_contains($sql, 'register_import_runs') && str_contains($sql, 'finished_at')) {
                $fail = false;
                throw new RuntimeException('Simulated KPI journal finalization failure');
            }
        });
        $rows = [self::HEADER, ['ДИТ (252)'], ['Dit_Before', 'Срок', 65, 75], ['Dit_Rollback_Journal', 'Факт', 13]];
        $this->upload($rows, 'failed.xlsx', 'replace')->assertSessionHasErrors('workbook');
        $failed = DB::table('register_import_runs')->where('status', 'failed')->sole();
        $this->assertNull($failed->revision);
        $this->assertSame('read', $failed->stage);
        $this->assertSame(['rejected'], DB::table('register_import_items')->where('run_id', $failed->id)->pluck('result')->all());
        $this->assertDatabaseHas('register_import_items', ['run_id' => $failed->id, 'reason' => 'processing']);
        $this->assertDatabaseMissing('service_kpi_indicators', ['code' => 'Dit_Rollback_Journal']);
        $this->assertDatabaseHas('service_kpi_registers', ['year' => self::YEAR, 'revision' => $before->revision]);
        $this->assertDatabaseCount('service_kpi_month_versions', 1);

        $this->upload($rows, 'retry.xlsx', 'replace')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('service_kpi_month_versions', 3);
        $this->assertDatabaseHas('service_kpi_indicators', ['code' => 'Dit_Rollback_Journal']);
    }

    public function test_local_workbook_uses_the_same_journal_with_a_system_initiator(): void
    {
        $path = storage_path('app/excel-templates/KPI.xlsx');
        $temporary = ! is_file($path);
        if ($temporary) {
            $path = tempnam(storage_path('framework/cache'), 'kpi-system-');
            $workbook = app(ServiceKpiWorkbook::class);
            $rows = $workbook->template(self::YEAR, allMonths: true);
            $rows[2][2] = 0;
            $workbook->write($path, $rows);
        }
        try {
            $result = app(RegisterImportJournal::class)->kpi($path, 'KPI.xlsx', self::YEAR, source: 'kpi-folder', trigger: 'automatic', operatorName: 'Импорт KPI');
        } finally {
            if ($temporary) {
                unlink($path);
            }
        }

        $this->assertSame([], $result['errors']);
        $this->assertDatabaseHas('register_import_runs', [
            'id' => $result['id'], 'operator_id' => null, 'operator_name' => 'Импорт KPI',
            'status' => 'succeeded', 'trigger' => 'automatic', 'source' => 'kpi-folder',
        ]);
        $this->assertGreaterThan(1000, DB::table('register_import_items')->where('run_id', $result['id'])->count());
    }

    public function test_upload_and_journal_revision_require_the_administrator_role(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(app(ServiceKpiImportPage::class)->getUrl())->assertOk()
            ->assertSee($this->journalUrl(['dataset' => 'kpi']))->assertSee('data-register-import')->assertSee('data-upload-progress');
        $rows = [self::HEADER, ['ДИТ (252)'], ['Dit_Access', 'Срок', 75]];
        $this->upload($rows, 'access.xlsx')->assertSessionHasNoErrors();
        $run = DB::table('register_import_runs')->sole();

        $this->actingAs(MoonshineUser::factory()->moderator()->create(), 'moonshine');
        $this->upload($rows, 'denied.xlsx')->assertForbidden();
        $this->get($this->journalUrl(['dataset' => 'kpi']))->assertForbidden();
        $this->get($this->journalUrl(['run' => $run->id]))->assertForbidden();
        $this->get($this->journalUrl(['run' => $run->id, 'revision_month' => 1]))->assertForbidden();
        $this->assertDatabaseCount('register_import_runs', 1);
    }

    private function journalUrl(array $query = []): string
    {
        return url()->query(app(RegisterImportJournalPage::class)->getUrl(), $query);
    }

    private function upload(array $rows, string $filename, string $mode = 'skip', bool $json = false): TestResponse
    {
        $path = tempnam(storage_path('framework/cache'), 'kpi-journal-');
        try {
            app(ServiceKpiWorkbook::class)->write($path, $rows);

            return $this->post(route('moonshine.register-import.store', 'kpi'), [
                'year' => self::YEAR, 'mode' => $mode, 'workbook' => new UploadedFile($path, $filename, test: true),
            ], $json ? ['Accept' => 'application/json'] : []);
        } finally {
            unlink($path);
        }
    }
}
