<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterInputPage;
use App\Services\Dashboard\MonthlyRegisterEntry;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegisterInputTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_new_register_templates_skip_replace_and_reject_invalid_batches(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $samples = [
            'map' => ['engine_register', ['engine' => 'TEST-001', 'place' => 'Площадка', 'runtime' => '0'], 'runtime', '15'],
            'equipment' => ['equipment_repair_archive', ['year' => 2027, 'month' => 1, 'unit' => '99', 'unit_label' => 'Цех 99', 'park' => 30, 'plan' => 5, 'fact' => 0, 'unplanned' => 1], 'fact', '4'],
            'ssz' => ['ssz_rows', ['date' => '2027-01-03', 'unit' => 'Цех 9', 'plan' => 5, 'fact' => 0], 'fact', '3'],
            'emergency' => ['emergency_tasks', ['number' => 'TEST-01', 'issue_date' => '2027-01-03', 'recipient' => 'Цех 9', 'summary' => 'Задание', 'description' => 'Описание', 'source' => 'ПДО', 'initial_state' => 'В работе'], 'summary', 'Изменено'],
        ];
        foreach ($samples as $dataset => [$table,$row,$field,$value]) {
            $book = new RegisterWorkbook($dataset);
            $download = $this->get(route('moonshine.register.template', $dataset))->assertDownload();
            $path = $download->baseResponse->getFile()->getPathname();
            try {
                $headers = $book->read($path)[1];
                $fields = array_keys(RegisterWorkbook::fields($dataset));
                $post = function (array $rows, string $mode) use ($headers, $fields, $book, $path, $dataset) {
                    $book->write($path, [$headers, ...array_map(fn ($r) => array_map(fn ($k) => $r[$k] ?? null, $fields), $rows)]);

                    return $this->post(route('moonshine.register.store', $dataset), ['mode' => $mode, 'workbook' => new UploadedFile($path, 'test.xlsx', test: true)]);
                };
                $count = DB::table($table)->count();
                $post([$row, [$field => $value]], 'replace')->assertSessionHasErrors('workbook');
                $this->assertDatabaseCount($table, $count);
                $post([$row], 'skip')->assertSessionHasNoErrors();
                $post([[...$row, $field => $value]], 'skip')->assertSessionHas('register_status', 'Добавлено: 0. Заменено: 0. Пропущено: 1.');
                $post([[...$row, $field => $value]], 'replace')->assertSessionHas('register_status', 'Добавлено: 0. Заменено: 1. Пропущено: 0.');
                $this->assertDatabaseCount($table, $count + 1);
                $this->assertDatabaseHas($table, [$field => $value, match ($dataset) {
                    'ssz' => 'report_date','map' => 'engine','equipment' => 'unit','emergency' => 'number'
                } => ($dataset === 'equipment' ? '99' : reset($row))]);
            } finally {
                unlink($path);
            }
        }
    }

    public function test_monthly_entry_publishes_values_preserves_other_months_and_rejects_stale_submissions(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $service = app(MonthlyRegisterEntry::class);
        foreach (['kpi_entry', 'cash_entry'] as $kind) {
            $page = app(RegisterInputPage::class)->getUrl().'?'.http_build_query(['dataset' => $kind, 'year' => 2026, 'month' => 1]);
            $this->get($page)->assertOk()->assertSee('Опубликовать месяц');
            $grid = $service->grid($kind, 2026, 1);
            $other = $service->grid($kind, 2026, 2)['cells'];
            $values = collect($grid['cells'])->map(fn ($c) => isset($c['value']) ? (string) $c['value'] : null)->all();
            $key = array_key_first($values);
            $values[$key] = '23';
            if ($kind === 'cash_entry') {
                $values[2] ??= '0';
            }
            $payload = ['year' => 2026, 'month' => 1, 'version' => $grid['version'], 'values' => $values];
            $this->post(route('moonshine.register.store', $kind), $payload)->assertSessionHasNoErrors();
            $this->assertEquals(23, $service->grid($kind, 2026, 1)['cells'][$key]['value']);
            $this->assertEquals($other, $service->grid($kind, 2026, 2)['cells']);
            $this->post(route('moonshine.register.store', $kind), $payload)->assertSessionHasErrors('version');
        }
    }

    public function test_input_requires_an_explicit_assignment_and_viewers_cannot_upload(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $admin = MoonshineUser::factory()->create();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $this->actingAs($moderator, 'moonshine')->get(route('moonshine.register.template', 'map'))->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.register.assign'), ['division_id' => $division->id, 'datasets' => ['equipment_entry']])->assertSessionHasNoErrors();
        $this->actingAs($moderator, 'moonshine')->get(app(RegisterInputPage::class)->getUrl())->assertOk()->assertSee('Сохранить запись');
        $this->post(route('moonshine.register.store', 'equipment_entry'), ['mode' => 'skip', 'row' => ['year' => '2028', 'month' => '7', 'unit' => '18', 'unit_label' => 'Цех 18', 'park' => '5', 'plan' => '2', 'unplanned' => '0']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'month' => 7, 'unit' => '18', 'source' => 'Ручной ввод']);
        $this->post(route('moonshine.register.store', 'equipment'))->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine')->post(route('moonshine.register.store', 'equipment_entry'))->assertForbidden();
    }
}
