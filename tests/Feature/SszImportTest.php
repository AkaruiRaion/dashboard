<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\MoonShine\Pages\SszImportPage;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\RegisterInput;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\BuildsSszWorkbook;
use Tests\TestCase;

class SszImportTest extends TestCase
{
    use BuildsSszWorkbook, LazilyRefreshDatabase;

    public function test_a_broken_day_leaves_other_days_published_and_a_retry_keeps_manual_corrections(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $complete = [];
        foreach (range(5, 16) as $line) {
            $complete['T'.$line] = 24;
            $complete['U'.$line] = 24;
        }

        $first = $this->upload([
            '03.01' => ['T5' => 4, 'U5' => 0, 'B5' => 17, 'C5' => 17],
            '04.01' => ['A8' => null, 'T5' => 22],
            '05.01.' => $complete,
        ])->assertSessionHasNoErrors();
        $this->get($first->headers->get('Location'))->assertOk()->assertSee('Отклонён')->assertSee('Ячейка A8');
        $this->assertSame(['published', 'rejected', 'published'], DB::table('ssz_import_sheets')->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseHas('ssz_import_runs', ['id' => 1, 'source_file' => 'ССЗ.xlsx', 'operator_id' => $admin->id]);
        $this->assertDatabaseCount('ssz_rows', 26);
        $this->assertDatabaseMissing('ssz_rows', ['report_date' => '2027-01-04']);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-03', 'canonical_unit' => 'Цех 1', 'plan' => 4, 'fact' => 0]);
        $this->assertDatabaseMissing('ssz_rows', ['report_date' => '2027-01-03', 'canonical_unit' => 'Участок 27']);
        $row = DB::table('ssz_rows')->where(['report_date' => '2027-01-03', 'canonical_unit' => 'Цех 1'])->first();
        $this->getJson(route('dashboard.ssz.record', $row->id))->assertOk()->assertJsonPath('categories.0', ['Изготовление', '17', '17']);

        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $edit = $this->put(route('moonshine.ssz-import.update', $row->id), ['revision' => 1, 'field' => 'fact', 'value' => '3'])->assertSessionHasNoErrors();
        $this->get($edit->headers->get('Location'))->assertOk()->assertSee('История исправлений');
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->put(route('moonshine.ssz-import.update', $row->id), ['revision' => 1, 'field' => 'fact', 'value' => '5'])->assertSessionHasErrors('revision');

        $this->upload([
            '03.01' => ['A8' => null, 'U5' => 44],
            '04.01' => ['T5' => 22, 'U5' => 22],
            '05.01.' => $complete,
        ], 'Исправленная книга.xlsx')->assertSessionHasNoErrors();
        $this->assertSame(['skipped', 'published', 'skipped'], DB::table('ssz_import_sheets')->where('run_id', 2)->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseCount('ssz_rows', 39);
        $this->assertDatabaseHas('ssz_row_corrections', ['ssz_row_id' => $row->id, 'revision' => 2, 'field' => 'fact', 'value' => '3', 'operator_id' => $admin->id]);
        $this->get(route('dashboard.ssz', ['from' => '2027-01-03', 'to' => '2027-01-03', 'unit' => 'Цех 1']))
            ->assertInertia(fn (Page $page) => $page->where('ssz.totals.plan', 4)->where('ssz.totals.fact', 3));
    }

    public function test_empty_template_stays_open_until_an_explicit_zero_is_uploaded(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(route('moonshine.ssz-import.template'))->assertDownload('SSZ.xlsx');

        $this->upload(['07.01' => []])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ssz_import_sheets', ['report_date' => '2027-01-07', 'status' => 'empty']);
        $this->assertDatabaseCount('ssz_rows', 0);

        $this->upload(['07.01' => ['T5' => 0, 'U5' => 0]])->assertSessionHasNoErrors();
        $this->upload(['07.01' => ['T5' => 0, 'U5' => 0]])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('ssz_rows', 13);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-07', 'canonical_unit' => 'Цех 1', 'plan' => 0, 'fact' => 0]);
        $this->assertSame(['empty', 'published', 'skipped'], DB::table('ssz_import_sheets')->orderBy('id')->pluck('status')->all());
    }

    public function test_legacy_rows_are_skipped_with_diagnostics_and_totals_use_the_other_units(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $response = $this->upload([
            '07.01' => ['A15' => 'Участок 27', 'T15' => 999, 'U15' => 998, 'T18' => 1009, 'U18' => 1008, 'T5' => 10, 'U5' => 10],
            '08.01' => ['A15' => 'Цех № 27', 'T15' => 'устаревшее значение', 'U15' => 20, 'T18' => 'устаревший итог', 'T17' => 4, 'U17' => 3],
            '09.01' => ['T15' => 1, 'U15' => 1],
        ], legacy: true)->assertSessionHasNoErrors();

        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSeeText('Ячейка A15. Подразделение «Участок 27» исключено из ССЗ. Строка пропущена.')
            ->assertSeeText('Ячейка A15. Подразделение «Цех № 27» исключено из ССЗ. Строка пропущена.');
        $this->assertSame(['published', 'published', 'empty'], DB::table('ssz_import_sheets')->orderBy('sheet_index')->pluck('status')->all());
        $this->assertDatabaseCount('ssz_rows', 26);
        $this->assertDatabaseHas('ssz_import_sheets', ['report_date' => '2027-01-08', 'row_count' => 12]);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-08', 'canonical_unit' => 'ЗМЗ', 'row_number' => 17]);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-07', 'is_total' => true, 'row_number' => 18, 'plan' => 10, 'fact' => 10]);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-08', 'is_total' => true, 'row_number' => 18, 'plan' => 4, 'fact' => 3]);
        $this->get(route('dashboard.ssz', ['from' => '2027-01-07', 'to' => '2027-01-08']))->assertInertia(fn (Page $page) => $page
            ->where('ssz.totals.plan', 14)->where('ssz.totals.fact', 13)->has('ssz.cells', 2));
    }

    public function test_technical_retry_keeps_completed_legacy_diagnostics_and_a_manual_edit(): void
    {
        Storage::fake('local');
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        config(['queue.ssz_async' => true]);
        $this->upload([
            '07.01' => ['T5' => 0, 'U5' => 0, 'T15' => 30],
            '08.01' => ['T5' => 4, 'U5' => 3, 'T15' => 30],
        ], legacy: true)->assertRedirect();
        $run = DB::table('register_import_runs')->sole();
        DB::unprepared("CREATE TEMP TRIGGER ssz_test_retry BEFORE INSERT ON ssz_import_sheets WHEN NEW.sheet_index = 2 BEGIN SELECT RAISE(FAIL, 'test journal failure'); END");
        try {
            app(RegisterImportJournal::class)->process($run->id, $run->job_uuid);
            $this->fail('Expected the second journal write to fail.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('test journal failure', $error->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER ssz_test_retry');
        }

        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'retrying', 'attempts' => 1]);
        $completed = DB::table('ssz_import_sheets')->sole();
        $this->assertDatabaseMissing('ssz_rows', ['report_date' => '2027-01-08']);
        $row = DB::table('ssz_rows')->where('canonical_unit', 'Цех 1')->sole();
        $this->put(route('moonshine.ssz-import.update', $row->id), ['revision' => 1, 'field' => 'fact', 'value' => '2'])->assertSessionHasNoErrors();

        app(RegisterImportJournal::class)->process($run->id, $run->job_uuid);

        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'succeeded', 'attempts' => 2]);
        $this->assertDatabaseHas('ssz_import_sheets', ['id' => $completed->id, 'error' => $completed->error, 'status' => 'published']);
        $this->assertDatabaseHas('ssz_rows', ['id' => $row->id, 'revision' => 2, 'plan' => 0, 'fact' => 2]);
        $this->assertDatabaseHas('ssz_row_corrections', ['ssz_row_id' => $row->id, 'previous_value' => '0', 'value' => '2']);
        $this->assertDatabaseCount('ssz_import_sheets', 2);
        $this->assertDatabaseCount('ssz_rows', 26);
    }

    public function test_a_date_from_the_archived_workbook_is_skipped_before_reading_details(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->artisan('dashboard:import-ssz-archive')->assertSuccessful();
        $count = DB::table('ssz_rows')->count();

        $this->upload(['03.11' => ['A8' => null]], year: 2026)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('ssz_import_sheets', ['report_date' => '2026-11-03', 'status' => 'skipped']);
        $this->assertDatabaseCount('ssz_rows', $count);
    }

    public function test_moderators_and_the_old_replacement_path_cannot_write_ssz(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        DB::table('register_input_grants')->insert(['division_id' => $division->id, 'dataset' => 'ssz']);
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]), 'moonshine');
        $this->get(app(SszImportPage::class)->getUrl())->assertForbidden();
        $this->post(route('moonshine.ssz-import.store'))->assertForbidden();
        $this->put(route('moonshine.ssz-import.update', 'xlsx:'.str_repeat('a', 64)))->assertForbidden();
        $this->get(route('moonshine.ssz-import.template'))->assertForbidden();
        $this->get(app(SszImportPage::class)->getUrl())->assertForbidden();
        $this->get(app(RegisterImportJournalPage::class)->getUrl())->assertForbidden();
        $this->getJson(route('moonshine.register-import.status', 1))->assertForbidden();
        $this->assertThrows(fn () => app(RegisterInput::class)->import('ssz', [], true, 'old.xlsx'), ValidationException::class);

        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload(['07.01' => ['T5' => 0]], input: ['mode' => 'replace'])->assertSessionHasErrors('mode');
        $this->assertDatabaseCount('ssz_import_runs', 0);
        $this->assertDatabaseCount('ssz_rows', 0);
    }

    public function test_an_oversized_workbook_is_rejected_before_publication(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->postJson(route('moonshine.ssz-import.store'), ['workbook' => UploadedFile::fake()->create('oversized.xlsx', 16385)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.workbook.0', 'Размер книги превышает 16 МиБ.');

        $this->assertDatabaseCount('ssz_import_runs', 0);
        $this->assertDatabaseCount('ssz_rows', 0);
    }

    public function test_a_12_9_mib_workbook_is_published_through_the_upload_and_journal(): void
    {
        $this->withoutVite()->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(app(SszImportPage::class)->getUrl())->assertOk()->assertSeeText('Формат XLSX, до 16 МиБ.');
        $path = tempnam(storage_path('framework/cache'), 'ssz-test-');
        try {
            $this->sszBook($path, ['07.01' => ['T5' => 25, 'U5' => 24]]);
            $this->padSszBook($path, 12 * 1024 * 1024 + 900 * 1024);
            $this->assertSame(12.9, round(filesize($path) / 1024 ** 2, 1));
            $this->post(route('moonshine.ssz-import.store'), ['workbook' => new UploadedFile($path, 'ССЗ.xlsx', test: true)], ['Accept' => 'application/json'])
                ->assertOk();
            $this->assertDatabaseHas('register_import_runs', ['dataset' => 'ssz', 'status' => 'succeeded', 'file_size' => filesize($path)]);
            $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-07', 'plan' => 25, 'fact' => 24]);

            $this->padSszBook($path, 16 * 1024 * 1024);
            $result = app(RegisterImportJournal::class)->ssz($path, 'oversized.xlsx');
            $this->assertDatabaseHas('register_import_items', ['run_id' => $result['id'], 'message' => 'Размер книги превышает 16 МиБ.']);
            $this->assertDatabaseCount('ssz_rows', 13);
        } finally {
            unlink($path);
        }
    }

    public function test_xhr_upload_links_to_the_attempt_with_partially_published_results(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $response = $this->withHeader('Accept', 'application/json')->upload([
            '03.01' => ['T5' => 4],
            '04.01' => ['A8' => null, 'T5' => 22],
        ]);

        $run = DB::table('ssz_import_runs')->sole();
        $url = url()->query(app(SszImportPage::class)->getUrl(), ['run' => $run->id]);
        $response->assertOk()->assertJsonPath('redirect', $url);
        $this->get($url, ['Accept' => 'text/html'])->assertOk()
            ->assertSeeText('Опубликовано дней: 1. Отклонено листов: 1.')
            ->assertSee('href="#ssz-import-result"', escape: false);
    }

    public function test_editor_opens_the_selected_value_and_returns_to_the_same_import_context(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload(['07.01' => ['T5' => 8, 'U5' => 0]])->assertSessionHasNoErrors();
        $id = DB::table('ssz_rows')->where('canonical_unit', 'Цех 1')->value('id');
        $pageUrl = app(SszImportPage::class)->getUrl();
        $run = DB::table('ssz_import_runs')->sole()->id;
        $editUrl = url()->query($pageUrl, ['row' => $id, 'field' => 'fact', 'run' => $run]);

        $this->get(url()->query($pageUrl, ['run' => $run]))->assertOk()->assertSee('Исправить факт · Цех 1');
        $form = $this->get($editUrl)->assertOk()->assertSee('Текущее значение: 0');
        $this->assertMatchesRegularExpression('/<input\b(?=[^>]*\bname="value")(?=[^>]*\btype="number")(?=[^>]*\bvalue="0")/s', $form->getContent());
        $this->put(route('moonshine.ssz-import.update', $id), ['revision' => 1, 'field' => 'fact', 'run' => $run, 'value' => null])
            ->assertRedirect($editUrl)->assertSessionHasNoErrors();

        $this->get($editUrl)->assertOk()->assertSee('Текущее значение: —')->assertSee('История исправлений');
        $this->assertDatabaseHas('ssz_row_corrections', ['ssz_row_id' => $id, 'field' => 'fact', 'previous_value' => '0', 'value' => null]);
        $this->get(url()->query($pageUrl, ['row' => $id, 'field' => 'note']))->assertOk()->assertSee('<textarea', false);
    }

    public function test_queued_upload_reports_committed_sheets_and_links_both_journals(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $disk = Storage::fake('local');
        config(['queue.ssz_async' => true]);
        $response = $this->upload([
            '07.01' => ['T5' => 0], '08.01' => [], '09.01' => ['A1' => 'Нет даты'],
            '10.01' => ['A1' => 'Отчёт за 12.01.2027'], '13.01' => ['T5' => 8],
        ])->assertRedirect();
        $run = DB::table('register_import_runs')->sole();
        $sszRun = DB::table('ssz_import_runs')->sole();
        $this->assertSame($run->id, $sszRun->register_import_run_id);
        $this->assertSame($run->sha256, hash_file('sha256', $disk->path($run->input_path)));
        $job = DB::table('jobs')->sole();
        $this->assertSame('imports', $job->queue);
        $this->assertSame($run->job_uuid, json_decode($job->payload)->uuid);
        $this->assertStringNotContainsString('UploadedFile', $job->payload);
        $this->assertDatabaseCount('ssz_import_sheets', 0);
        $this->get($response->headers->get('Location'))->assertOk()->assertSeeText('В очереди');
        $status = route('moonshine.register-import.status', $run->id);
        $this->getJson($status)->assertExactJson(['status' => 'queued', 'stage' => 'validated', 'attempts' => 0, 'total' => null, 'processed' => 0]);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'imports', '--once' => true])->assertSuccessful();

        $this->getJson($status)->assertJsonPath('status', 'partial')->assertJsonPath('processed', 5)->assertJsonPath('total', 5);
        $this->assertSame(['published', 'empty', 'rejected', 'rejected', 'published'], DB::table('ssz_import_sheets')->orderBy('sheet_index')->pluck('status')->all());
        $this->assertDatabaseHas('ssz_import_sheets', ['sheet_index' => 3, 'report_date' => null, 'status' => 'rejected']);
        $this->assertDatabaseHas('ssz_import_sheets', ['sheet_index' => 4, 'report_date' => '2027-01-12', 'status' => 'rejected']);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-07', 'canonical_unit' => 'Цех 1', 'plan' => 0]);
        $this->assertDatabaseCount('register_import_items', 0);
        $disk->assertMissing($run->input_path);
        $journal = app(RegisterImportJournalPage::class)->getUrl();
        $day = url()->query(app(SszImportPage::class)->getUrl(), ['run' => $sszRun->id, 'date' => '2027-01-07']);
        $this->get(url()->query($journal, ['run' => $run->id]))->assertOk()->assertSeeText('Книга обработана частично.')
            ->assertSeeText('Пустая заготовка')->assertSee(e($day), false);
        $this->get(url()->query($journal, ['dataset' => 'ssz', 'year' => 2027, 'month' => 1]))->assertOk()->assertSeeText('ССЗ.xlsx');
        $this->get(url()->query($journal, ['dataset' => 'ssz', 'year' => 2027, 'month' => 2]))->assertOk()->assertDontSeeText('ССЗ.xlsx');
    }

    public function test_system_submission_adds_new_days_and_skips_a_corrected_day(): void
    {
        $disk = Storage::fake('local');
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $this->upload(['07.01' => ['U5' => 8]])->assertRedirect();
        $id = DB::table('ssz_rows')->where('canonical_unit', 'Цех 1')->value('id');
        $this->put(route('moonshine.ssz-import.update', $id), ['revision' => 1, 'field' => 'fact', 'value' => '9'])->assertSessionHasNoErrors();
        $path = $disk->path('system.xlsx');
        $this->sszBook($path, ['07.01' => ['A8' => null, 'U5' => 42], '08.01' => ['T5' => 0]]);
        auth('moonshine')->logout();

        $result = app(RegisterImportJournal::class)->ssz($path);

        $this->assertSame('succeeded', $result['status']);
        $this->assertSame(['published' => 1, 'skipped' => 1, 'empty' => 0, 'rejected' => 0], $result['counts']);
        $this->assertDatabaseHas('ssz_rows', ['id' => $id, 'revision' => 2, 'fact' => 9]);
        $this->assertDatabaseHas('register_import_runs', [
            'id' => $result['id'], 'trigger' => 'automatic', 'source' => 'ssz', 'mode' => 'skip',
            'operator_id' => null, 'operator_name' => 'Система', 'input_path' => null,
        ]);
    }

    public function test_revoked_initiator_cannot_publish_queued_sheets(): void
    {
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $disk = Storage::fake('local');
        config(['queue.ssz_async' => true]);
        $this->upload(['07.01' => ['T5' => 0]])->assertRedirect();
        $run = DB::table('register_import_runs')->sole();
        $admin->update(['moonshine_user_role_id' => MoonshineUser::ROLE_MODERATOR]);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'imports', '--once' => true])->assertSuccessful();

        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'failed', 'attempts' => 1, 'row_count' => null]);
        $this->assertDatabaseHas('register_import_items', ['run_id' => $run->id, 'message' => 'Нет прав на выполнение импорта.']);
        $this->assertDatabaseCount('ssz_rows', 0);
        $this->assertDatabaseCount('ssz_import_sheets', 0);
        $disk->assertMissing($run->input_path);
    }

    private function upload(array $days, string $name = 'ССЗ.xlsx', int $year = 2027, array $input = [], bool $legacy = false): TestResponse
    {
        $path = tempnam(storage_path('framework/cache'), 'ssz-test-');
        try {
            $this->sszBook($path, $days, $year, $legacy);

            return $this->from(app(SszImportPage::class)->getUrl())->post(route('moonshine.ssz-import.store'), [
                'workbook' => new UploadedFile($path, $name, test: true), ...$input,
            ]);
        } finally {
            unlink($path);
        }
    }
}
