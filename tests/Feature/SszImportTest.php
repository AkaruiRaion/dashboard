<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\SszImportPage;
use App\Services\Dashboard\RegisterInput;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;
use ZipArchive;

class SszImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_broken_day_leaves_other_days_published_and_a_retry_keeps_manual_corrections(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $complete = [];
        foreach (range(5, 17) as $line) {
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
        $this->assertDatabaseCount('ssz_rows', 28);
        $this->assertDatabaseMissing('ssz_rows', ['report_date' => '2027-01-04']);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-03', 'canonical_unit' => 'Цех 1', 'plan' => 4, 'fact' => 0]);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-03', 'canonical_unit' => 'Участок 27', 'plan' => null, 'fact' => null]);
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
        $this->assertDatabaseCount('ssz_rows', 42);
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
        $this->assertDatabaseCount('ssz_rows', 14);
        $this->assertDatabaseHas('ssz_rows', ['report_date' => '2027-01-07', 'canonical_unit' => 'Цех 1', 'plan' => 0, 'fact' => 0]);
        $this->assertSame(['empty', 'published', 'skipped'], DB::table('ssz_import_sheets')->orderBy('id')->pluck('status')->all());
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
        $this->assertThrows(fn () => app(RegisterInput::class)->import('ssz', [], true, 'old.xlsx'), ValidationException::class);

        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->upload(['07.01' => ['T5' => 0]], input: ['mode' => 'replace'])->assertSessionHasErrors('mode');
        $this->assertDatabaseCount('ssz_import_runs', 0);
        $this->assertDatabaseCount('ssz_rows', 0);
    }

    public function test_an_oversized_workbook_is_rejected_before_publication(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->postJson(route('moonshine.ssz-import.store'), ['workbook' => UploadedFile::fake()->create('oversized.xlsx', 8193)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.workbook.0', 'Размер книги превышает 8 МиБ.');

        $this->assertDatabaseCount('ssz_import_runs', 0);
        $this->assertDatabaseCount('ssz_rows', 0);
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

    private function upload(array $days, string $name = 'ССЗ.xlsx', int $year = 2027, array $input = []): TestResponse
    {
        $path = tempnam(storage_path('framework/cache'), 'ssz-test-');
        copy(storage_path('app/excel-templates/ssz-project.xlsx'), $path);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $original = $zip->getFromName('xl/worksheets/sheet1.xml');
            $workbook = $zip->getFromName('xl/workbook.xml');
            $relationships = $zip->getFromName('xl/_rels/workbook.xml.rels');
            $tabs = '';
            $number = 0;
            foreach ($days as $tab => $cells) {
                $number++;
                $part = "worksheets/ssz-test-{$number}.xml";
                $tabs .= '<sheet name="'.$tab.'" sheetId="'.$number.'" r:id="sszTest'.$number.'"/>';
                $relationships = str_replace('</Relationships>', '<Relationship Id="sszTest'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'.$part.'"/></Relationships>', $relationships);
                $date = rtrim($tab, '.').'.'.$year;
                $values = ['A1' => 'Отчёт по выполнению суточного задания за '.$date, ...$cells];
                $sheet = $original;
                foreach ($values as $ref => $value) {
                    $sheet = preg_replace('/<c r="'.$ref.'"(?: [^>]*)?(?:(?<=\/)\>|(?<!\/)\>.*?<\/c>)/s', '', $sheet);
                    if ($value !== null) {
                        $cell = is_string($value) ? '<c r="'.$ref.'" t="inlineStr"><is><t>'.$value.'</t></is></c>' : '<c r="'.$ref.'"><v>'.$value.'</v></c>';
                        $sheet = preg_replace('/(<row r="'.substr($ref, 1).'"[^>]*>)/', '$1'.$cell, $sheet);
                    }
                }
                $zip->addFromString('xl/'.$part, $sheet);
            }
            $zip->addFromString('xl/workbook.xml', preg_replace('/<sheets>.*?<\/sheets>/s', '<sheets>'.$tabs.'</sheets>', $workbook));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $relationships);
            $this->assertTrue($zip->close());

            return $this->from(app(SszImportPage::class)->getUrl())->post(route('moonshine.ssz-import.store'), [
                'workbook' => new UploadedFile($path, $name, test: true), ...$input,
            ]);
        } finally {
            unlink($path);
        }
    }
}
