<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\MoonShine\Pages\CashFlowImportPage;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\Services\Dashboard\CashFlowImport;
use App\Services\Dashboard\CashFlowPublication;
use App\Services\Dashboard\CashFlowQuery;
use App\Services\Dashboard\CashFlowWorkbook;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class CashFlowMonthlyImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    private function temporary(): string
    {
        return $this->files[] = tempnam(storage_path('framework/testing'), 'cash-');
    }

    private function sample(string $name, array $edits = []): string
    {
        $source = storage_path("app/excel-templates/$name.xlsx");
        if (! is_file($source)) {
            $this->markTestSkipped('Локальные образцы финансовой службы отсутствуют.');
        }
        $path = $this->temporary();
        copy($source, $path);
        $zip = new ZipArchive;
        $zip->open($path);
        foreach ($edits as $index => $cells) {
            $part = "xl/worksheets/sheet$index.xml";
            $doc = new DOMDocument;
            $doc->loadXML($zip->getFromName($part));
            $xml = new DOMXPath($doc);
            foreach ($cells as $ref => $value) {
                $cell = $xml->query('//*[local-name()="c" and @r="'.$ref.'"]')->item(0);
                $this->assertNotNull($cell, $ref);
                $cell->removeAttribute('t');
                $old = $xml->query('*[local-name()="v"]', $cell)->item(0);
                $old?->remove();
                if ($value !== null) {
                    $cell->appendChild($doc->createElementNS($cell->namespaceURI, 'v', (string) $value));
                }
            }
            $zip->addFromString($part, $doc->saveXML());
        }
        $zip->close();

        return $path;
    }

    private function publish(string $path, string $format = 'flows', ?int $month = null, string $mode = 'replace', int $year = 2026): array
    {
        $user = MoonshineUser::factory()->create();

        return app(CashFlowPublication::class)->import($path, 'test.xlsx', $year, $format, $month, $mode, $user->id, $user->name);
    }

    public function test_local_working_months_keep_totals_separate_from_hidden_children_and_offsets(): void
    {
        $path = $this->sample('ДДС_2026', [
            1 => ['C10' => 80, 'D10' => '100.25', 'C9' => 80, 'D9' => '100.25', 'C37' => 80, 'D37' => '100.25', 'D48' => -5, 'D47' => -5, 'D46' => -5, 'D197' => -5, 'G31' => 8, 'G37' => 8, 'G133' => 8, 'G197' => 8],
            2 => ['C10' => 120, 'C9' => 120, 'C39' => 120, 'D38' => 150, 'D39' => 150],
        ]);
        $result = $this->publish($path);
        $this->assertSame([], $result['errors']);
        $this->assertDatabaseHas('register_import_items', ['sheet' => '2 мес.', 'reason' => 'ignored_sheet']);
        [$periods, $articles] = app(CashFlowImport::class)->structure(2026);
        $this->assertSame('100.25', $periods[1]['inflow']);
        $this->assertSame('150', $periods[2]['inflow']);
        $this->assertSame('-5', $periods[1]['outflow']);
        $this->assertSame('100.25', $articles[7]['values'][0]);
        $this->assertSame('-5', $articles[78]['values'][0]);
        $this->assertSame('8', $articles[56]['offsets'][0]);
        $this->assertSame('120', $articles[66]['plans'][1]);
        $this->assertNull($periods[3]['inflow']);
        $months = app(CashFlowQuery::class)->statement(true, 2026)['months'];
        $this->assertSame(['plan' => '200', 'fact' => '250.25', 'deviation' => '50.25', 'execution' => '125.13'], $months[1]['metrics']['inflow']['year']);
        $this->assertSame('105.25', $months[0]['net']);
        $this->publish($path);
        $this->assertDatabaseCount('cash_flow_versions', 2);
    }

    public function test_opening_is_unique_positions_are_distinct_and_bad_caption_is_a_warning(): void
    {
        $path = $this->sample('ДДС_Остатки_2026', [
            1 => ['D9' => '1.2', 'E10' => '2.3', 'D27' => 4, 'F28' => '5.01'],
            2 => ['D9' => '1.2', 'E10' => '2.3', 'D26' => 7],
            3 => ['D9' => '1.2', 'E10' => '2.3'],
        ]);
        $result = $this->publish($path, 'balances');
        $this->assertSame([], $result['errors']);
        $this->assertDatabaseHas('register_import_items', ['sheet' => '2026 (1м)', 'cell' => 'B37', 'reason' => 'date_mismatch']);
        $this->assertDatabaseCount('cash_flow_versions', 3);
        $this->assertDatabaseHas('cash_flow_versions', ['month' => 0, 'balance_date' => '2026-01-01']);
        [$periods] = app(CashFlowImport::class)->structure(2026);
        $this->assertSame('1.2', $periods[0]['accounts'][1]['amounts'][0]);
        $this->assertSame('2.3', $periods[0]['accounts'][2]['amounts'][1]);
        $this->assertNull($periods[1]['inflow']);
        $months = app(CashFlowQuery::class)->statement(true)['months'];
        $this->assertEquals(3.5, $months[0]['balance']);
        $this->assertEquals(9.01, $months[1]['banks']->{'Банк ВТБ'});
        $this->assertEquals(7, $months[2]['balance']);
        $this->publish($path, 'balances', 2);
        $this->assertDatabaseCount('cash_flow_versions', 3);
    }

    public function test_conflicting_opening_does_not_block_independent_closings(): void
    {
        $path = $this->sample('ДДС_Остатки_2026', [1 => ['D8' => 10, 'D26' => 20], 2 => ['D8' => 11, 'D26' => 30]]);
        $result = $this->publish($path, 'balances', 2);
        $this->assertSame('partial', $result['status']);
        $this->assertDatabaseHas('register_import_items', ['month' => 0, 'reason' => 'opening_conflict', 'cell' => 'D8']);
        $this->assertDatabaseCount('cash_flow_versions', 1);
        $this->assertDatabaseHas('cash_flow_versions', ['month' => 2, 'balance_date' => '2026-03-01']);
    }

    public function test_unavailable_formula_cache_rejects_one_month_only(): void
    {
        $result = $this->publish($this->sample('ДДС_2026', [1 => ['D37' => null]]));
        $this->assertSame('partial', $result['status']);
        $this->assertDatabaseHas('register_import_items', ['month' => 1, 'cell' => 'D37', 'result' => 'rejected']);
        $this->assertDatabaseCount('cash_flow_versions', 1);
        $this->assertDatabaseHas('cash_flow_versions', ['month' => 2]);
    }

    public function test_balance_corrections_preserve_missing_values_and_do_not_create_empty_snapshots(): void
    {
        $blank = $this->sample('ДДС_Остатки_2026');
        $this->assertSame([], $this->publish($blank, 'balances')['errors']);
        $this->assertDatabaseCount('cash_flow_versions', 0);
        $first = $this->sample('ДДС_Остатки_2026', [1 => ['D26' => 4, 'E26' => 3], 2 => ['D26' => 10]]);
        $this->publish($first, 'balances');
        $patch = $this->sample('ДДС_Остатки_2026', [1 => ['D26' => 0, 'F26' => 2], 2 => ['D26' => 11]]);
        $this->publish($patch, 'balances', 1, 'skip');
        [$periods] = app(CashFlowImport::class)->structure(2026);
        $this->assertSame(['4', '3', '2'], $periods[1]['accounts'][0]['amounts']);
        $this->publish($patch, 'balances', 1);
        $this->publish($blank, 'balances');
        [$periods] = app(CashFlowImport::class)->structure(2026);
        $this->assertSame(['0', '3', '2'], $periods[1]['accounts'][0]['amounts']);
        $this->assertSame('10', $periods[2]['accounts'][0]['amounts'][0]);
        $this->assertDatabaseCount('cash_flow_versions', 4);
    }

    private function workbook(array $rows, string $sheet = '  МАРТ  '): string
    {
        $path = $this->temporary();
        app(CashFlowWorkbook::class)->write($path, $rows);
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/workbook.xml', str_replace('Данные ДДС', $sheet, $zip->getFromName('xl/workbook.xml')));
        $zip->close();

        return $path;
    }

    private function flows(array $extra, mixed $amount = null): string
    {
        return $this->workbook([
            ['Исполнение БДДС за март 2027г.'], [null, null, null, null, null, null, 'в тыс.руб.'],
            ['№ п/п', 'ПРИХОД', 'план', 'факт', null, null, 'в т.ч. зачёт'],
            ...$extra,
            [null, 'ИТОГО:', null, $amount],
            ['№ п/п', 'РАСХОД', 'план', 'факт', null, null, 'в т.ч. зачёт'],
            ['№ п/п', 'РАСХОД', 'план', 'факт', null, null, 'в т.ч. зачёт'],
            [null, 'ИТОГО'],
        ]);
    }

    public function test_skip_replace_zero_blanks_renaming_and_reordering_preserve_identity_and_history(): void
    {
        $first = ['П 1.1.', 'Переименовано', '12.125', 10];
        $new = ['А-777', 'Новая статья', null, '0.000001'];
        $this->publish($this->flows([$first, $new], 10), year: 2027);
        $this->publish($this->flows([$new, ['П1.1', 'Другое название', '12.125', 10]], 10), year: 2027);
        $this->assertDatabaseCount('cash_flow_versions', 1);
        $this->publish($this->flows([['П1.1', 'Другое название', null, 0], ['П1.7', 'Ещё статья', null, -2]], 0), mode: 'skip', year: 2027);
        $this->assertDatabaseHas('register_import_items', ['month' => 3, 'source_key' => '6.D', 'reason' => 'different']);
        $this->assertDatabaseCount('cash_flow_versions', 2);
        $this->publish($this->flows([['П1.1', 'Другое название', null, 0]], 0), year: 2027);
        [$periods, $articles] = app(CashFlowImport::class)->structure(2027);
        $this->assertSame('0', $periods[3]['inflow']);
        $this->assertSame('0', $articles[6]['values'][2]);
        $this->assertSame('12.125', $articles[6]['plans'][2]);
        $this->assertSame('-2', $articles[53]['values'][2]);
        $this->assertCount(271, $articles);
        $this->assertSame('0.000001', collect($articles)->firstWhere('code', 'А-777')['values'][2]);
        $this->assertDatabaseCount('cash_flow_versions', 3);
        $previous = json_decode(DB::table('cash_flow_versions')->orderByDesc('id')->value('previous'), true);
        $this->assertSame('10', $previous['periods'][3]['inflow']);
        $this->assertNull(app(CashFlowQuery::class)->statement(true, 2027)['months'][0]['metrics']['inflow']['year']['fact']);
    }

    public function test_unresolved_codes_and_duplicates_do_not_publish_and_template_zeros_are_not_facts(): void
    {
        $this->publish($this->flows([['П1.1', 'Группа', null, ['formula' => 'SUM(D5:D6)', 'value' => 0]]], ['formula' => 'D4', 'value' => 0]), year: 2027);
        $this->assertDatabaseMissing('cash_flow_statements', ['year' => 2027]);
        $result = $this->publish($this->flows([['П1.8', 'Неоднозначно', null, 4], ['X', 'А', null, 2], ['X', 'Б', null, 3]]), year: 2027);
        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseHas('register_import_items', ['reason' => 'ambiguous', 'cell' => 'D4']);
        $this->assertDatabaseCount('cash_flow_versions', 0);
        foreach (['0.0000001', '1000000000001', '-1e500'] as $bad) {
            $this->assertSame('failed', $this->publish($this->flows([], $bad), year: 2027)['status']);
        }
        $this->assertSame('failed', $this->publish($this->flows([], 1))['status']);
        $this->assertDatabaseCount('cash_flow_versions', 0);
    }

    public function test_december_balance_belongs_to_reporting_year_and_turnover_is_independent(): void
    {
        $this->publish($this->flows([], 5), year: 2027);
        $columns = [null, 'Наименование банка', 'Валюта размещения', 'Остатки на р/сч.', 'ГОЗ счета', 'Депозиты', 'Итого'];
        $path = $this->workbook([
            [null, 'Остаток денежных средств на 01.01.2027'], [null, null, null, null, null, null, null, 'тыс.руб.'], $columns,
            [null, 'Банк ВТБ', 'рубли', 1], [null, 'ИТОГО остаток на 01.01.27'], [null, 'ПРИХОД', null, null, null, null, 888],
            [null, 'Остаток денежных средств на 01.01.2028'], $columns, [null, 'Банк ВТБ', 'рубли', 3, 4, 5, 12],
            [null, 'ИТОГО остаток на 01.01.28'], [null, 'Ожидаемый остаток денежных средств на 01.02.2028', null, null, null, null, 777],
        ], '2027 (12м)');
        $this->assertSame([], $this->publish($path, 'balances', year: 2027)['errors']);
        $this->assertDatabaseHas('cash_flow_versions', ['year' => 2027, 'month' => 12, 'balance_date' => '2028-01-01']);
        $months = app(CashFlowQuery::class)->statement(true, 2027)['months'];
        $this->assertSame('5', $months[1]['inflow']);
        $this->assertEquals(12, $months[2]['balance']);
        $this->assertEquals(1, $months[2]['opening']);
        $this->assertNull($months[2]['outflow']);
    }

    public function test_admin_upload_feedback_journal_and_dashboard_are_linked(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = app(CashFlowImportPage::class)->getUrl();
        $this->get($url)->assertOk()->assertSeeText('ДДС — остатки денежных средств');
        $this->post(route('moonshine.register-import.store', 'cash-flow'), [
            'format' => 'flows', 'year' => 2027, 'month' => 3, 'mode' => 'skip',
            'workbook' => new UploadedFile($this->flows([], 0), 'march.xlsx', test: true),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'?year=2027')->assertOk()->assertSeeText('Открыть журнал загрузки');
        $run = DB::table('register_import_runs')->where('dataset', 'cash-flow')->sole();
        $journal = app(RegisterImportJournalPage::class)->getUrl();
        $this->get($journal.'?dataset=cash-flow')->assertOk()->assertSeeText('march.xlsx');
        $this->get($journal.'?run='.$run->id)->assertOk()->assertSeeText('D4')->assertSeeText($run->revision);
        $this->assertDatabaseHas('cash_flow_statements', ['year' => 2027, 'revision' => $run->revision]);
        $this->assertDatabaseHas('register_import_items', ['history_revision' => $run->revision, 'cell' => 'D4']);
    }

    public function test_failed_journal_insert_rolls_back_statement_and_version_together(): void
    {
        $fail = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'insert into') && str_contains($sql, 'register_import_items')) {
                $fail = false;
                throw new \RuntimeException('Simulated cash journal failure.');
            }
        });
        $result = $this->publish($this->flows([], 17), year: 2027);
        $this->assertSame('failed', $result['status']);
        $this->assertDatabaseCount('cash_flow_versions', 0);
        $this->assertDatabaseMissing('cash_flow_statements', ['year' => 2027]);
        $this->assertDatabaseHas('register_import_items', ['result' => 'rejected', 'month' => 3]);
    }

    public function test_shared_formulas_use_their_own_cache_and_excel_error_blocks_the_period(): void
    {
        $path = $this->flows([
            ['П1.1', 'Группа', ['formula' => 'SUM(C5:C6)', 'value' => 10], ['formula' => 'SUM(D5:D6)', 'value' => 0]],
            [null, 'Вентиляторы', 10, -2],
            [null, 'ВК-2500', null, 2],
        ], 0);
        $zip = new ZipArchive;
        $zip->open($path);
        $part = 'xl/worksheets/sheet1.xml';
        $xml = str_replace(['<f>SUM(C5:C6)</f>', '<f>SUM(D5:D6)</f>'],
            ['<f t="shared" si="1" ref="C4:D4">SUM(C5:C6)</f>', '<f t="shared" si="1"/>'], $zip->getFromName($part));
        $zip->addFromString($part, $xml);
        $zip->close();
        $this->assertSame([], $this->publish($path, year: 2027)['errors']);
        [, $articles] = app(CashFlowImport::class)->structure(2027);
        $this->assertSame('0', $articles[6]['values'][2]);
        $this->assertSame('10', $articles[6]['plans'][2]);
        $zip->open($path);
        $zip->addFromString($part, str_replace('<c r="D4">', '<c r="D4" t="e">', $xml));
        $zip->close();
        $this->assertSame('failed', $this->publish($path, year: 2027)['status']);
        $this->assertDatabaseCount('cash_flow_versions', 1);
    }

    public function test_project_round_trip_keeps_working_totals_and_an_uncoded_rename_requires_review(): void
    {
        $rows = [['П1.1', 'Группа', null, 13], [null, 'Новый договор', null, 8]];
        $this->publish($this->flows($rows, 13), year: 2027);
        $path = $this->temporary();
        app(CashFlowWorkbook::class)->write($path, app(CashFlowImport::class)->sheet(2027));
        $this->assertSame([], $this->publish($path, 'project', year: 2027)['errors']);
        $this->assertDatabaseCount('cash_flow_versions', 1);
        $rows[1][1] = 'Переименованный договор';
        $this->publish($this->flows($rows, 13), year: 2027);
        $this->assertDatabaseHas('register_import_items', ['reason' => 'ambiguous', 'cell' => 'D5']);
        $this->assertDatabaseCount('cash_flow_versions', 1);
        [, $articles] = app(CashFlowImport::class)->structure(2027);
        $this->assertSame('13', $articles[6]['values'][2]);
        $this->assertCount(271, $articles);
    }
}
