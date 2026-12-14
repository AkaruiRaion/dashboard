<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\Services\Dashboard\OpimOriginalWorkbook;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\RegisterImportJournal;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class OpimImportJournalTest extends TestCase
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

    private function original(): string
    {
        $path = storage_path('app/excel-templates/ОПиМ.xlsx');
        if (! is_file($path)) {
            $this->markTestSkipped('Для проверки оригинала нужен ОПиМ.xlsx из Excel.');
        }

        return $path;
    }

    private function book(array $gas = [], array $operators = [], ?string $note = "Первая\nВторая", array $replace = []): string
    {
        $path = tempnam(storage_path('framework/cache'), 'opim-');
        $this->files[] = $path;
        copy($this->original(), $path);
        $zip = new ZipArchive;
        $zip->open($path);
        foreach (['xl/workbook.xml', 'xl/sharedStrings.xml'] as $name) {
            $zip->addFromString($name, strtr(str_replace('2026', '2027', $zip->getFromName($name)), $replace));
        }
        foreach ([1 => $operators, 2 => $gas] as $i => $cells) {
            $name = "xl/worksheets/sheet$i.xml";
            $doc = new DOMDocument;
            $doc->loadXML($zip->getFromName($name));
            $xml = new DOMXPath($doc);
            foreach ($cells as $ref => $value) {
                $cell = $xml->query('//*[local-name()="c" and @r="'.$ref.'"]')->item(0);
                $cell->textContent = '';
                if (is_array($value)) {
                    $cell->setAttribute('t', $value[1] ?? 'n');
                    $cell->appendChild($doc->createElementNS($cell->namespaceURI, 'f', '1+1'));
                    if ($value[0] === null) {
                        continue;
                    }
                    $value = $value[0];
                } else {
                    $cell->setAttribute('t', is_string($value) ? 'str' : 'n');
                }
                $cell->appendChild($doc->createElementNS($cell->namespaceURI, 'v', (string) $value));
            }
            $zip->addFromString($name, strtr($doc->saveXML(), $replace));
            $name = "xl/comments$i.xml";
            $contents = $zip->getFromName($name);
            $ref = $i === 1 ? 'S5' : 'AE6';
            $contents = preg_replace('~<comment ref="'.$ref.'".*?</comment>~s', '', $contents);
            $text = htmlspecialchars($note ?? '', ENT_XML1);
            $insert = $note === null ? '' : '<comment ref="'.$ref.'" authorId="0"><text><t>'.$text.'</t></text></comment>';
            $zip->addFromString($name, strtr(str_replace('</commentList>', $insert.'</commentList>', $contents), $replace));
        }
        $zip->close();

        return $path;
    }

    private function upload(string $path, string $mode = 'replace', array $kinds = ['gazprom']): array
    {
        return app(RegisterImportJournal::class)->opim($path, 'ОПиМ.xlsx', 2027, kinds: $kinds, mode: $mode, trigger: 'automatic');
    }

    private function sheet(int $id = 4054): array
    {
        return app(OpimRegister::class)->sheet($id);
    }

    public function test_empty_original_and_invalid_files_do_not_publish_positions(): void
    {
        foreach (['gazprom', 'operators'] as $kind) {
            $book = (new OpimOriginalWorkbook($kind, 2026))->positions($this->original());
            $this->assertSame('2026-10-16', $book['asOf']);
            $this->assertSame([], $book['rows']);
        }
        $journal = app(RegisterImportJournal::class);
        $journal->opim($this->original(), 'original.xlsx', 2026);
        $journal->opim(null, null, 2027);
        $this->assertSame(4, DB::table('register_import_runs')->where('status', 'failed')->count());
        $this->assertDatabaseCount('opim_registers', 2);
        $this->assertSame(1, $this->sheet(1)['revision']);
    }

    public function test_both_annual_registers_publish_with_independent_currencies_and_notes(): void
    {
        $before = $this->sheet(1);
        $path = $this->book(['D4' => 'АО Новое №001/А', 'D6' => 'ГТД', 'M6' => '007 / Б-2', 'Q6' => 10.55, 'S6' => 500, 'U6' => [2], 'AD6' => 'май 2027', 'AE6' => '31.05.2027', 'AQ6' => '00-007'],
            ['B5' => 'ГТД', 'C5' => 'Завод', 'I5' => '0012', 'M5' => 0, 'K5' => 10, 'L5' => 12, 'B83' => 'У-1', 'K83' => 100, 'M83' => 55]);
        $runs = $this->upload($path, kinds: ['gazprom', 'operators']);
        $this->assertSame([], array_merge(...array_values(array_column($runs, 'errors'))));
        $this->assertSame($before, $this->sheet(1));
        $gas = $this->sheet()['rows'][0];
        $this->assertSame(['АО Новое', '001/А', '007 / Б-2', 1055, 1287, 200, '00-007', "Первая\nВторая"], array_map(fn (string $key) => $gas[$key], ['customer', 'contract', 'spec', 'base', 'vat', 'advance', 'invoice', 'comments']));
        $this->assertArrayNotHasKey('specSuffix', $gas);
        [$rub,$usd] = $this->sheet(4055)['rows'];
        $this->assertSame(['Завод', '0012', 'RUB', 1200, 'manual', 0, "Первая\nВторая"], [$rub['customer'], $rub['contract'], $rub['currency'], $rub['vat'], $rub['vatMode'], $rub['advance'], $rub['comments']]);
        $this->assertSame(['USD', 10000, null, 5500], [$usd['currency'], $usd['base'], $usd['vat'], $usd['advance']]);
        $this->assertSame($runs['gazprom']['id'], $runs['operators']['details']['related']);
        $this->assertDatabaseHas('register_import_runs', ['trigger' => 'automatic', 'sha256' => hash_file('sha256', $path), 'revision' => '1']);
        $this->assertDatabaseCount('register_import_items', 3);
    }

    public function test_numeric_excel_amounts_round_to_cents_before_comparison(): void
    {
        $path = $this->book(
            ['D6' => 'ГТД', 'Q6' => 10.55, 'R6' => ['12.871000000000001'], 'U6' => ['5.275']],
            ['B5' => 'ГТД', 'K5' => 10.25, 'L5' => ['12.505'], 'B83' => 'USD', 'K83' => 15.999, 'M83' => ['-5E-3']],
        );
        $runs = $this->upload($path, kinds: ['gazprom', 'operators']);
        $this->assertSame([], array_merge(...array_values(array_column($runs, 'errors'))));
        $gas = $this->sheet()['rows'][0];
        [$rub, $usd] = $this->sheet(4055)['rows'];
        $this->assertSame([1287, 'manual', 528], [$gas['vat'], $gas['vatMode'], $gas['advance']]);
        $this->assertSame([1251, 1600, -1], [$rub['vat'], $usd['base'], $usd['advance']]);

        $before = $this->sheet();
        $this->upload($this->book(['D6' => 'ГТД', 'R6' => 12.87, 'U6' => 5.28]));
        $this->assertSame($before, $this->sheet());
    }

    public function test_weekly_updates_preserve_ids_and_ordinary_blanks_but_clear_removed_notes(): void
    {
        $path = $this->book(['D6' => 'Тест ГТД', 'K6' => 'отгружено', 'Q6' => 100, 'U6' => 10, 'AD6' => 'май 2027', 'AE6' => '15.05.2027']);
        $first = $this->upload($path)['gazprom'];
        $initial = $this->sheet();
        $id = $initial['rows'][0]['id'];
        $this->assertSame(1, $first['counts']['added']);
        $this->assertSame(1, $this->upload($path)['gazprom']['counts']['skipped']);
        $this->assertSame($initial, $this->sheet());
        $changed = $this->book(['D6' => 'тест   гтд', 'Q6' => 200, 'U6' => 0, 'AE6' => '01.06.2027', 'D7' => 'Другой'], note: 'Изменено', replace: ['16.10.2027' => '23.10.2027']);
        $skip = $this->upload($changed, 'skip')['gazprom'];
        $this->assertSame(['added' => 1, 'skipped' => 1, 'replaced' => 0], $skip['counts']);
        $this->assertTrue($skip['details']['mixed']);
        $this->assertSame('2027-10-16', $this->sheet()['asOf']);
        $this->assertSame($initial['rows'][0], $this->sheet()['rows'][0]);
        $this->assertDatabaseHas('register_import_items', ['run_id' => $skip['id'], 'reason' => 'different']);
        $run = $this->upload($changed)['gazprom'];
        $row = $this->sheet()['rows'][0];
        $this->assertSame('2027-10-23', $this->sheet()['asOf']);
        $this->assertSame([$id, 'отгружено', 24400, 0, 'Изменено'], [$row['id'], $row['status'], $row['vat'], $row['advance'], $row['comments']]);
        $this->assertSame(['before' => 'В срок', 'after' => 'С отклонением'], $this->details($run['id'])['changes']['timing']);
        $this->assertNotEmpty($this->upload($path)['gazprom']['errors']);
        $this->assertSame($row, $this->sheet()['rows'][0]);

        $clear = $this->book(['D6' => 'Тест ГТД'], note: null, replace: ['16.10.2027' => '30.10.2027']);
        $removed = $this->upload($clear)['gazprom'];
        $this->assertSame('', $this->sheet()['rows'][0]['comments']);
        $this->assertCount(2, $this->sheet()['rows']);
        $details = $this->details($removed['id']);
        $this->assertSame(['Другой'], $details['missing']);
        $this->assertSame('AE6', $details['coordinates']['comments']);
        $this->assertSame(['before' => 'Изменено', 'after' => ''], $details['changes']['comments']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = app(RegisterImportJournalPage::class)->getUrl();
        $this->get(url()->query($url, ['run' => $removed['id']]))->assertOk()->assertSeeText('комментарий очищен')->assertSeeText('AE6')->assertSeeText('Другой');
        $this->get(url()->query($url, ['run' => $first['id']]))->assertOk()->assertSeeText('отличается от редакции попытки');
    }

    private function details(int $run): array
    {
        return json_decode(DB::table('register_import_items')->where('run_id', $run)->orderBy('id')->value('details'), true, flags: JSON_THROW_ON_ERROR);
    }

    #[TestWith([['D6' => 'ГТД', 'Q6' => [null]], 'Q6'])]
    #[TestWith([['D6' => 'ГТД', 'R6' => '12.505'], 'точностью'])]
    #[TestWith([['D6' => 'ГТД', 'U6' => ['#DIV/0!', 'e']], 'U6'])]
    #[TestWith([['U6' => 0], 'D6'])]
    #[TestWith([['D6' => 'ГТД', 'D7' => ' гтд '], '6 и 7'])]
    #[TestWith([['D6' => 'ГТД', 'D4' => 'Завод №Новый'], 'подтверждение'])]
    #[TestWith([['D6' => 'ГТД'], 'примечания', ['<commentList>' => '<commentList><bad/>']])]
    #[TestWith([['D6' => 'ГТД'], 'дату', ['16.10.2027' => '16.10.2028']])]
    #[TestWith([['D6' => 'ГТД'], 'дату', ['16.10.2027' => '16.10.2027 и 17.10.2027']])]
    public function test_unreliable_values_reject_the_sheet_without_clearing_prior_data(array $gas, string $message, array $replace = []): void
    {
        $this->upload($this->book(['D6' => 'ГТД']));
        $before = $this->sheet();
        $result = $this->upload($this->book($gas, note: null, replace: $replace))['gazprom'];
        $this->assertStringContainsString($message, $result['errors']['workbook'][0]);
        $this->assertSame($before, $this->sheet());
    }

    public function test_manual_vat_and_automatic_timing_are_recorded_after_replacement(): void
    {
        $this->upload($this->book(['D6' => 'ГТД', 'Q6' => 10, 'R6' => 11]));
        $row = $this->sheet()['rows'][0];
        app(OpimRegister::class)->save(4054, 1, '2027-10-16', $row['id'], ['engine' => 'ГТД', 'base' => 10, 'vat' => 11, 'plan' => 'май 2027', 'fact' => '01.05.2027', 'timing' => 'Ранее плана']);
        $run = $this->upload($this->book(['D6' => 'ГТД', 'Q6' => 30]))['gazprom'];
        $row = $this->sheet()['rows'][0];
        $this->assertSame([1100, 'manual', ''], [$row['vat'], $row['vatMode'], $row['timingOverride314']]);
        $this->assertSame(['before' => 'Ранее плана', 'after' => 'В срок'], $this->details($run['id'])['changes']['timing']);
        $this->assertStringContainsString('ручная сумма', DB::table('register_import_items')->where('run_id', $run['id'])->value('message'));
    }

    public function test_failed_completion_rolls_back_first_publication_and_all_details_before_retry(): void
    {
        $fail = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'update') && str_contains($sql, 'register_import_runs') && str_contains($sql, 'finished_at')) {
                $fail = false;
                throw new RuntimeException('Simulated OPIM journal failure');
            }
        });
        $book = $this->book(['D6' => 'Тест']);
        $run = $this->upload($book)['gazprom'];
        $this->assertNotEmpty($run['errors']);
        $this->assertDatabaseCount('opim_registers', 2);
        $this->assertDatabaseCount('register_import_items', 1);
        $this->assertDatabaseHas('register_import_items', ['run_id' => $run['id'], 'reason' => 'processing']);
        $this->assertSame(1, $this->upload($book)['gazprom']['counts']['added']);
        $this->assertSame(1, $this->sheet()['revision']);
    }

    public function test_one_good_sheet_publishes_and_the_other_is_linked_for_retry(): void
    {
        $this->withoutVite();
        $file = $this->book(['D6' => 'ГТД'], ['B5' => 'Завод', 'B83' => 'завод']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $response = $this->postJson(route('moonshine.register-import.store', 'opim'), [
            'year' => 2027, 'format' => 'original', 'kind' => 'both', 'mode' => 'skip', 'workbook' => new UploadedFile($file, 'test.xlsx', test: true),
        ])->assertOk();
        $this->get($response->json('redirect'))->assertOk()->assertSeeText('Опубликована.')->assertSeeText('Повторите загрузку')->assertSeeText('5 и 83');
        $this->assertDatabaseHas('register_import_runs', ['status' => 'succeeded', 'report_year' => 2027]);
        $this->assertDatabaseHas('register_import_runs', ['status' => 'failed', 'report_year' => 2027]);
        $this->assertDatabaseMissing('opim_registers', ['id' => 4055]);
        $this->get(route('dashboard.opim'))->assertInertia(fn ($page) => $page->where('reportYear', 2027)->has('sheets', 1));
        $this->get(route('dashboard.opim', ['year' => 2026]))->assertInertia(fn ($page) => $page->where('reportYear', 2026)->has('sheets', 2));
    }

    public function test_shifted_dollar_header_repeated_groups_and_other_years_are_isolated(): void
    {
        $path = $this->book(['D6' => 'Тест'], ['B4' => 'Группа Б', 'B5' => 'Позиция 1', 'C5' => 'Филиал', 'B9' => 'Группа А', 'B10' => 'Позиция 2', 'B83' => 'Позиция 3', 'K83' => 1]);
        $zip = new ZipArchive;
        $zip->open($path);
        $name = 'xl/worksheets/sheet1.xml';
        $xml = $zip->getFromName($name);
        $xml = preg_replace_callback('/\b(r|ref)="([A-Z]*)([89]\d|[1-9]\d{2,})(?::([A-Z]+)([89]\d|[1-9]\d{2,}))?"/',
            static fn (array $m): string => $m[1].'="'.$m[2].($m[3] + 10).(isset($m[4]) ? ':'.$m[4].($m[5] + 10) : '').'"', $xml);
        $zip->addFromString($name, $xml);
        $zip->addFromString('xl/workbook.xml', str_replace('</sheets>', '<sheet name="Независимые операторы 2028" sheetId="50" r:id="unused"/></sheets>', $zip->getFromName('xl/workbook.xml')));
        $zip->close();
        $result = $this->upload($path, kinds: ['operators'])['operators'];
        $this->assertSame([], $result['errors']);
        $this->assertSame(3, $result['counts']['added']);
        $this->assertSame('Группа Б', $this->details($result['id'])['group']);
        $this->assertDatabaseHas('register_import_items', ['row_number' => 93, 'cell' => 'B93']);
        $this->assertDatabaseMissing('opim_registers', ['id' => 4054]);
        $this->assertSame('USD', $this->sheet(4055)['rows'][2]['currency']);
        $this->withoutVite()->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(route('dashboard.opim'))->assertInertia(fn ($page) => $page->has('sheets', 1)->where('sheets.0.kind', 'operators'));
    }

    #[TestWith(['Стоимость выполненных работ ($)', 'Стоимость выполненных работ (руб.)'])]
    #[TestWith(['K80:L81', 'K80:K81'])]
    #[TestWith(['Оплата аванса (руб.)', 'Оплата аванса (€)'])]
    public function test_ambiguous_currency_headers_prevent_publication(string $from, string $to): void
    {
        $result = $this->upload($this->book(operators: ['B5' => 'ГТД'], replace: [$from => $to]), kinds: ['operators']);
        $this->assertNotEmpty($result['operators']['errors']);
        $this->assertDatabaseCount('opim_registers', 2);
    }

    public function test_merged_operator_cells_and_moved_groups_preserve_the_position_identity(): void
    {
        $path = $this->book(note: null, operators: ['B5' => 'А', 'C5' => 'Филиал', 'I5' => '001', 'B6' => 'Б', 'B10' => 'В', 'C10' => 'Завод', 'I10' => '002'],
            replace: ['</mergeCells>' => '<mergeCell ref="C5:C6"/><mergeCell ref="I5:I6"/></mergeCells>']);
        $this->assertSame([], $this->upload($path, kinds: ['operators'])['operators']['errors']);
        $rows = $this->sheet(4055)['rows'];
        $this->assertSame('Филиал', $rows[1]['customer']);
        $this->assertSame('001', $rows[1]['contract']);
        $moved = $this->book(note: null, operators: ['B5' => 'В', 'C5' => 'Завод', 'I5' => '002', 'B10' => 'А', 'C10' => 'Филиал', 'I10' => '001', 'B23' => 'Б', 'C23' => 'Филиал', 'I23' => '001',
            'A5' => $rows[2]['number'], 'A10' => $rows[0]['number'], 'A23' => $rows[1]['number']]);
        $this->assertSame(3, $this->upload($moved, kinds: ['operators'])['operators']['counts']['skipped']);
        $this->assertSame($rows, $this->sheet(4055)['rows']);
        $this->assertSame(1, $this->sheet(4055)['revision']);
    }
}
