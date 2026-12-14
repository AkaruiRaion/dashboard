<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\EquipmentDivision;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\EquipmentImportPage;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\RegisterWorkbook;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class EquipmentImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const array HEADER = [
        'Месяц', 'Цех', 'Кол-во оборудования в цехе всего',
        'Кол-во оборудования в плановом ремонте (План)',
        'Фактически выполнено плановых ремонтов',
        'Кол-во оборудования на вне плановом ремонте',
    ];

    public function test_workshop_sample_publishes_117_rows_and_is_visible_on_the_dashboard(): void
    {
        $sample = storage_path('app/excel-templates/Оборудование.xlsx');
        if (! is_file($sample)) {
            $this->markTestSkipped('Локальный образец ОГМех отсутствует.');
        }

        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        DB::table('equipment_repair_archive')->delete();
        $response = $this->post(route('moonshine.register-import.store', 'equipment'), [
            'year' => 2026,
            'workbook' => new UploadedFile($sample, 'Оборудование.xlsx', test: true),
        ]);
        $published = DB::table('register_import_runs')->sole();
        $response->assertRedirect($this->journalUrl(['run' => $published->id]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('register_import_status', 'Добавлено: 117. Изменено: 0. Пропущено: 0.');

        $this->assertDatabaseCount('equipment_repair_archive', 117);
        $this->assertDatabaseHas('equipment_repair_archive', [
            'year' => 2026, 'month' => 1, 'unit' => '1', 'unit_label' => '1',
            'park' => 592, 'plan' => 12, 'fact' => 12, 'unplanned' => 2, 'snapshot' => null,
        ]);
        $this->get(route('dashboard.equipment', ['year' => 2026]))->assertInertia(fn (Page $page) => $page
            ->component('Equipment', false)->where('equipment.year', 2026)->has('equipment.rows', 117)
            ->where('equipment.rows', static function ($rows): bool {
                $months = collect($rows)->groupBy('month')->map->count();

                return $months->keys()->all() === range(1, 9) && $months->unique()->values()->all() === [13];
            }));

        $this->post(route('moonshine.register-import.store', 'equipment'), [
            'year' => 2026, 'mode' => 'replace',
            'workbook' => new UploadedFile($sample, 'Копия.xlsx', test: true),
        ])->assertSessionHas('register_import_status', 'Добавлено: 0. Изменено: 0. Пропущено: 117.');
        $this->assertDatabaseCount('equipment_repair_versions', 0);
        $this->assertDatabaseHas('register_input_revisions', ['dataset' => 'equipment', 'revision' => 1]);
        $this->assertSame('1', $published->revision);
        $this->assertDatabaseHas('register_import_runs', ['mode' => 'replace', 'revision' => null, 'status' => 'succeeded']);
        $this->assertDatabaseCount('register_import_items', 234);
    }

    public function test_cumulative_upload_adds_only_new_keys_and_replacement_keeps_history_and_other_rows(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $january = ['ЯнВаРь', '1', 592, 12, null, 2];
        $february = ['Февраль', '1', 600, 5, 0, 1];
        $janKey = ['year' => 2028, 'month' => 1, 'unit' => '1'];
        $febKey = ['year' => 2028, 'month' => 2, 'unit' => '1'];
        $this->upload([array_values(RegisterWorkbook::fields('equipment')), [2028, 1, '1', 'Цех 1', 592, 12, null, 2, '2028-01-20']])
            ->assertSessionHas('register_import_status', 'Добавлено: 1. Изменено: 0. Пропущено: 0.');

        $this->upload([self::HEADER, ['январь', '1', 999, 12, null, 2], $february, ['Февраль', '4', 15, 0, 0, 0], ['Февраль', '138', 3, 0, 0, 0]], ['year' => 2028])
            ->assertSessionHas('register_import_status', 'Добавлено: 3. Изменено: 0. Пропущено: 1.');
        $this->assertDatabaseHas('equipment_repair_archive', [...$janKey, 'park' => 592, 'fact' => null]);
        $this->assertDatabaseHas('register_import_items', ['year' => 2028, 'month' => 1, 'item_key' => '1', 'result' => 'skipped', 'reason' => 'different']);
        $this->assertDatabaseHas('equipment_repair_archive', [...$febKey, 'park' => 600, 'fact' => 0]);
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'month' => 2, 'unit' => '4', 'unit_label' => '4']);
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'month' => 2, 'unit' => '138', 'unit_label' => '138']);

        $this->upload([self::HEADER, $january, $february], ['year' => 2028, 'mode' => 'replace'])
            ->assertSessionHas('register_import_status', 'Добавлено: 0. Изменено: 0. Пропущено: 2.');

        $january[4] = 0;
        $this->upload([self::HEADER, $january], ['year' => 2028, 'mode' => 'replace'])
            ->assertSessionHas('register_import_status', 'Добавлено: 0. Изменено: 1. Пропущено: 0.');
        $this->assertDatabaseHas('equipment_repair_archive', [...$janKey, 'fact' => 0, 'snapshot' => '2028-01-20']);
        $this->assertDatabaseHas('equipment_repair_archive', [...$febKey, 'park' => 600, 'fact' => 0]);
        $this->assertSame(4, DB::table('equipment_repair_archive')->where('year', 2028)->count());
        $this->assertDatabaseCount('equipment_repair_versions', 1);
        $version = DB::table('equipment_repair_versions')->sole();
        $previous = json_decode($version->previous, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, $version->revision);
        $this->assertSame(592, $previous['park']);
        $this->assertNull($previous['fact']);
        $this->assertSame('2028-01-20', $previous['snapshot']);
        $this->assertSame('Цех 1', $previous['unit_label']);
        $this->assertDatabaseHas('equipment_repair_archive', [...$janKey, 'unit_label' => 'Цех 1']);
    }

    public function test_both_formats_accept_codes_and_display_catalog_or_fallback_labels(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload([
            array_values(RegisterWorkbook::fields('equipment')),
            [2028, 1, '272', null, 10, 0, 0, 0],
            [2028, 1, '143', 'Название из старого шаблона', 10, 0, 0, 0],
            [2028, 1, '991', 'Новое подразделение', 10, 0, 0, 0],
        ])->assertSessionHasNoErrors();
        $this->upload([self::HEADER, ['Январь', '997', 12, 0, 0, 0]], ['year' => 2028])->assertSessionHasNoErrors();

        $url = route('dashboard.equipment', ['year' => 2028]);
        $this->get($url)->assertInertia(fn (Page $page) => $page
            ->where('equipment.rows', static fn ($rows): bool => collect($rows)->pluck('unit_label', 'unit')->sortKeys()->all() === [
                143 => 'Энергохоз.', 272 => 'ИЦ', 991 => 'Новое подразделение', 997 => '997',
            ]));

        EquipmentDivision::factory()->create(['number' => '997', 'short_name' => 'Уч.997']);
        $this->get($url)->assertInertia(fn (Page $page) => $page
            ->where('equipment.rows', static fn ($rows): bool => collect($rows)->firstWhere('unit', '997')['unit_label'] === 'Уч.997'));
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'unit' => '997', 'unit_label' => '997']);
    }

    #[TestWith(['skip'])]
    #[TestWith(['replace'])]
    public function test_duplicate_keys_cancel_the_entire_upload_in_both_modes(string $mode): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->upload([self::HEADER, ['январь', '1', 12, 0, 0, 0], ['ЯНВАРЬ', '1', 13, 0, 0, 0]], ['year' => 2028, 'mode' => $mode])
            ->assertSessionHasErrors(['workbook' => 'Лист «Оборудование». Строка 3. Повторяется сочетание года, месяца и кода цеха из строки 2.']);

        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2028]);
        $this->assertDatabaseHas('register_input_revisions', ['dataset' => 'equipment', 'revision' => 0]);
    }

    #[TestWith([[null, '2', 4, 1, 0, 0], 'Ячейка A4. Укажите название месяца на русском языке.'])]
    #[TestWith([['Январь', '2', null, 1, 0, 0], 'Строка 4. Заполните поле «Парк».'])]
    #[TestWith([['Январь', '2', 4, 1.5, 0, 0], 'Строка 4. Поле «План ППР» должно содержать целое число.'])]
    #[TestWith([['Январь', '2', 4, 1, 0, -1], 'Строка 4. Поле «Внеплановые ремонты» должно быть в диапазоне от 0 до 4294967295.'])]
    public function test_error_on_last_row_rolls_back_changes(array $invalid, string $message): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload([self::HEADER, ['Январь', '1', 12, 0, 0, 0]], ['year' => 2028])->assertSessionHasNoErrors();

        $this->upload([
            self::HEADER, ['Январь', '1', 13, 0, 0, 0], [null, '3', 15, 1, 0, 0], $invalid,
        ], ['year' => 2028, 'mode' => 'replace'], merge: 'A2:A3')
            ->assertSessionHasErrors(['workbook' => 'Лист «Оборудование». '.$message]);

        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'unit' => '1', 'park' => 12]);
        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2028, 'unit' => '3']);
        $this->assertDatabaseCount('equipment_repair_versions', 0);
        $this->assertDatabaseHas('register_input_revisions', ['dataset' => 'equipment', 'revision' => 1]);
        $failed = DB::table('register_import_runs')->where('status', 'failed')->sole();
        $this->assertNull($failed->revision);
        $this->assertSame(1, DB::table('register_import_items')->where('run_id', $failed->id)->count());
        $this->assertDatabaseHas('register_import_items', ['run_id' => $failed->id, 'row_number' => 4, 'sheet' => 'Оборудование', 'result' => 'rejected']);
    }

    public function test_import_requires_a_year_for_the_monthly_format(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->upload([self::HEADER, ['Январь', '1', 12, 0, 0, 0]])
            ->assertSessionHasErrors(['year' => 'Выберите отчётный год для книги ОГМех.']);
    }

    public function test_unknown_header_reports_the_sheet_name(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->upload([['Неверная шапка'], ['Январь', '1', 12, 0, 0, 0]], ['year' => 2028])
            ->assertSessionHasErrors(['workbook' => 'Листы «Оборудование». Не найдена шапка с заголовками шаблона.']);
    }

    public function test_moonshine_page_downloads_a_template_with_the_same_workshops_for_all_months(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(app(EquipmentImportPage::class)->getUrl())
            ->assertSee('Отчётный год')
            ->assertSee('name="year" required', escape: false)
            ->assertSee('Скачать шаблон XLSX')
            ->assertSee('Подразделения оборудования')
            ->assertSee('value="skip" selected', escape: false);

        $response = $this->get(route('moonshine.register-import.template', 'equipment'))->assertDownload();
        $path = $response->baseResponse->getFile()->getPathname();
        $workbook = new RegisterWorkbook('equipment');
        $months = [
            'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
            'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь',
        ];
        $workshops = ['1', '2', '4', '5', '6', '9', '10', '11', '17', '18', '138', '143', '272'];
        $expectedRows = [1 => self::HEADER];
        $expectedMerges = [];
        foreach ($months as $month) {
            $firstRow = count($expectedRows) + 1;
            $lastRow = $firstRow + count($workshops) - 1;
            $expectedMerges[] = "A{$firstRow}:A{$lastRow}";
            foreach ($workshops as $index => $workshop) {
                $expectedRows[] = $index === 0 ? [$month, $workshop] : [1 => $workshop];
            }
        }

        $this->assertSame($expectedRows, $workbook->read($path));
        $this->assertSame(
            [1 => array_values(RegisterWorkbook::fields('equipment'))],
            $workbook->readEquipment($path, 2028)['rows'],
        );

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
        try {
            $document = new DOMDocument;
            $this->assertTrue($document->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'), LIBXML_NONET));
            $sheet = new DOMXPath($document);
            $sheet->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('A2', $sheet->evaluate('string(//s:pane[@state="frozen"]/@topLeftCell)'));

            $this->assertSame(
                $expectedMerges,
                array_map(static fn ($range): string => $range->nodeValue, iterator_to_array($sheet->query('//s:mergeCell/@ref'))),
            );
            $this->assertCount(1, $sheet->query('//s:dataValidation[@type="whole" and @sqref="C2:F157"]'));
        } finally {
            $zip->close();
        }
    }

    public function test_non_administrator_cannot_upload_or_download_equipment_workbooks(): void
    {
        $this->actingAs(MoonshineUser::factory()->viewer()->create(), 'moonshine');

        $this->upload([self::HEADER, ['Январь', '1', 12, 0, 0, 0]], ['year' => 2028])->assertForbidden();
        $this->get(route('moonshine.register-import.template', 'equipment'))->assertForbidden();
        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2028]);
    }

    public function test_repeated_local_file_imports_keep_independent_contexts_and_system_initiator(): void
    {
        $path = tempnam(storage_path('framework/cache'), 'equipment-test-');
        try {
            (new RegisterWorkbook('equipment'))->write($path, [self::HEADER, ['Январь', '1', 12, 0, 0, 0]]);
            $journal = app(RegisterImportJournal::class);
            $first = $journal->equipment($path, 'Оборудование.xlsx', 2028, trigger: 'automatic');
            $second = $journal->equipment($path, 'Оборудование.xlsx', 2029, 'replace', trigger: 'automatic');

            $this->assertDatabaseHas('register_import_runs', [
                'id' => $first['id'], 'report_year' => 2028, 'mode' => 'skip', 'sha256' => hash_file('sha256', $path),
                'trigger' => 'automatic', 'operator_id' => null, 'status' => 'succeeded',
            ]);
            $this->assertDatabaseHas('register_import_runs', [
                'id' => $second['id'], 'report_year' => 2029, 'mode' => 'replace', 'sha256' => hash_file('sha256', $path),
                'trigger' => 'automatic', 'operator_id' => null, 'status' => 'succeeded',
            ]);
            $this->assertDatabaseCount('register_import_runs', 2);
            $this->assertDatabaseCount('register_import_items', 2);
        } finally {
            unlink($path);
        }
    }

    public function test_json_upload_returns_the_registered_attempt_for_early_errors(): void
    {
        $this->withoutVite();
        $operator = MoonshineUser::factory()->create(['name' => 'Оператор импорта']);
        $this->actingAs($operator, 'moonshine');
        $url = route('moonshine.register-import.store', 'equipment');
        $responses = [
            $this->postJson($url, ['year' => 1899]),
            $this->post($url, ['workbook' => UploadedFile::fake()->createWithContent('broken.xlsx', 'invalid')], ['Accept' => 'application/json']),
            $this->post($url, ['workbook' => UploadedFile::fake()->createWithContent('large.xlsx', str_repeat(' ', 8 * 1024 * 1024 + 1))], ['Accept' => 'application/json']),
        ];
        $ids = DB::table('register_import_runs')->orderBy('id')->pluck('id');
        foreach ($responses as $index => $response) {
            $response->assertOk()->assertJsonPath('redirect', $this->journalUrl(['run' => $ids[$index]]));
        }
        $this->assertDatabaseCount('register_import_runs', 3);
        $this->assertSame(3, DB::table('register_import_runs')->where('status', 'failed')->count());
        $this->get($this->journalUrl(['run' => $ids[1]]))->assertOk()->assertSee('Выберите книгу Excel в формате XLSX.');
        $this->get($this->journalUrl(['run' => $ids[2]]))->assertOk()->assertSee('Размер книги превышает 8 МиБ.');

        $operator->delete();
        $this->assertDatabaseHas('register_import_runs', ['id' => $ids[0], 'operator_id' => null, 'operator_name' => 'Оператор импорта']);
    }

    public function test_journal_filters_by_actual_period_and_links_each_historical_publication(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        foreach ([11, 22, 33] as $park) {
            $this->upload([array_values(RegisterWorkbook::fields('equipment')), [2028, 3, '999', 'Исторический цех', $park, 1, null, 2]], [
                'year' => 2029, 'mode' => 'replace',
            ])->assertSessionHasNoErrors();
        }
        $filters = ['filename' => 'EQUIPMENT.XLSX', 'dataset' => 'equipment', 'year' => 2028, 'month' => 3,
            'mode' => 'replace', 'trigger' => 'manual', 'status' => 'succeeded', 'from' => now('Europe/Moscow')->toDateString(),
            'to' => now('Europe/Moscow')->toDateString()];
        $this->get($this->journalUrl($filters))->assertOk()->assertSee('equipment.xlsx')->assertSee('03.2028');
        $this->get($this->journalUrl([...$filters, 'year' => 2029]))->assertOk()->assertSee('По этим фильтрам загрузок нет.');
        $items = DB::table('register_import_items')->orderBy('id')->get();
        $this->get($this->journalUrl(['run' => $items[1]->run_id, 'item' => $items[1]->id]))->assertOk()
            ->assertSee('появилась более новая редакция')->assertSee('<td>11</td><td>22</td>', false)
            ->assertSee(route('dashboard.equipment', ['year' => 2028]));
        $this->get($this->journalUrl(['run' => $items[0]->run_id, 'item' => $items[0]->id]))->assertOk()->assertSee('<td>—</td><td>11</td>', false);
        $this->get($this->journalUrl(['run' => $items[0]->run_id, 'item' => $items[1]->id]))->assertNotFound();

        $unfinished = DB::table('register_import_runs')->insertGetId([
            'dataset' => 'equipment', 'source' => 'ogmeh-equipment', 'trigger' => 'manual',
            'started_at' => now(), 'status' => 'running', 'stage' => 'registered',
        ]);
        $this->get($this->journalUrl(['run' => $unfinished]))->assertOk()->assertSee('Окончание не зафиксировано');
        $this->actingAs(MoonshineUser::factory()->moderator()->create(), 'moonshine');
        $this->get($this->journalUrl())->assertForbidden();
        $this->get($this->journalUrl(['run' => $items[0]->run_id, 'item' => $items[0]->id]))->assertForbidden();
        $this->upload([self::HEADER, ['Январь', '1', 12, 0, 0, 0]], ['year' => 2028])->assertForbidden();
        $this->assertDatabaseCount('register_import_runs', 4);
    }

    public function test_journal_write_failure_rolls_back_publication_and_allows_retry(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload([self::HEADER, ['Январь', '1', 12, 0, 0, 0]], ['year' => 2028])->assertSessionHasNoErrors();
        $fail = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'update') && str_contains($sql, 'register_import_runs') && str_contains($sql, 'finished_at')) {
                $fail = false;
                throw new RuntimeException('Simulated journal write failure');
            }
        });
        $rows = [self::HEADER, ['Январь', '1', 22, 0, 0, 0]];
        $fields = ['year' => 2028, 'mode' => 'replace'];
        $response = $this->upload($rows, $fields);
        $failed = DB::table('register_import_runs')->where('status', 'failed')->sole();
        $response->assertRedirect($this->journalUrl(['run' => $failed->id]))->assertSessionHasErrors('workbook');
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'unit' => '1', 'park' => 12]);
        $this->assertDatabaseCount('equipment_repair_versions', 0);
        $this->assertSame('read', $failed->stage);
        $this->assertNull($failed->revision);
        $this->assertSame(['rejected'], DB::table('register_import_items')->where('run_id', $failed->id)->pluck('result')->all());

        $this->upload($rows, $fields)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'unit' => '1', 'park' => 22]);
        $this->assertDatabaseCount('equipment_repair_versions', 1);
        $this->assertDatabaseHas('register_import_runs', ['status' => 'succeeded', 'revision' => '2']);
    }

    private function journalUrl(array $query = []): string
    {
        return url()->query(app(RegisterImportJournalPage::class)->getUrl(), $query);
    }

    private function upload(array $rows, array $fields = [], ?string $merge = null): TestResponse
    {
        $path = tempnam(storage_path('framework/cache'), 'equipment-test-');
        try {
            (new RegisterWorkbook('equipment'))->write($path, $rows);
            if ($merge !== null) {
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($path));
                $sheet = 'xl/worksheets/sheet1.xml';
                $xml = $zip->getFromName($sheet);
                $zip->addFromString($sheet, str_replace('</worksheet>', '<mergeCells><mergeCell ref="'.$merge.'"/></mergeCells></worksheet>', $xml));
                $zip->close();
            }

            return $this->post(route('moonshine.register-import.store', 'equipment'), [
                ...$fields, 'workbook' => new UploadedFile($path, 'equipment.xlsx', test: true),
            ]);
        } finally {
            unlink($path);
        }
    }
}
