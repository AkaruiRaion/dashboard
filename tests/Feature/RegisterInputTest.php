<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterInputPage;
use App\Services\Dashboard\MonthlyRegisterEntry;
use App\Services\Dashboard\RegisterInput;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RegisterInputTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_register_service_skips_replaces_and_rejects_invalid_batches(): void
    {
        $input = app(RegisterInput::class);
        $samples = [
            'map' => ['engine_register', ['engine' => 'TEST-001', 'place' => 'Площадка', 'runtime' => '0'], 'runtime', '15'],
            'equipment' => ['equipment_repair_archive', ['year' => 2027, 'month' => 1, 'unit' => '99', 'unit_label' => 'Цех 99', 'park' => 30, 'plan' => 5, 'fact' => 0, 'unplanned' => 1], 'fact', '4'],
            'ssz' => ['ssz_rows', ['date' => '2027-01-03', 'unit' => 'Цех 9', 'plan' => 5, 'fact' => 0], 'fact', '3'],
            'emergency' => ['emergency_tasks', ['number' => 'TEST-01', 'issue_date' => '2027-01-03', 'recipient' => 'Цех 9', 'summary' => 'Задание', 'description' => 'Описание', 'source' => 'ПДО', 'initial_state' => 'В работе'], 'summary', 'Изменено'],
        ];
        foreach ($samples as $dataset => [$table,$row,$field,$value]) {
            $book = new RegisterWorkbook($dataset);
            $path = tempnam(storage_path('framework/cache'), 'register-test-');
            try {
                $fields = RegisterWorkbook::fields($dataset);
                $publish = function (array $rows, bool $replace = false) use ($fields, $book, $path, $dataset, $input): array {
                    $book->write($path, [array_values($fields), ...array_map(fn ($r) => array_map(fn ($k) => $r[$k] ?? null, array_keys($fields)), $rows)]);

                    return $input->import($dataset, $book->read($path), $replace, 'test.xlsx');
                };
                $count = DB::table($table)->count();
                $this->assertThrows(fn () => $publish([$row, [$field => $value]], replace: true), ValidationException::class);
                $this->assertDatabaseCount($table, $count);
                $this->assertSame(['added' => 1, 'skipped' => 0, 'replaced' => 0], $publish([$row]));
                $this->assertSame(['added' => 0, 'skipped' => 1, 'replaced' => 0], $publish([[...$row, $field => $value]]));
                $this->assertSame(['added' => 0, 'skipped' => 0, 'replaced' => 1], $publish([[...$row, $field => $value]], replace: true));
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

    public function test_manual_input_requires_a_current_assignment_and_preserves_legacy_grants(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $admin = MoonshineUser::factory()->create();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $legacy = ['division_id' => $division->id, 'dataset' => 'equipment'];
        DB::table('register_input_grants')->insert($legacy);
        $this->actingAs($moderator, 'moonshine')->get(app(RegisterInputPage::class)->getUrl())->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.register.assign'), ['division_id' => $division->id, 'datasets' => ['equipment']])->assertSessionHasErrors('datasets.0');
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.register.assign'), ['division_id' => $division->id, 'datasets' => ['equipment_entry']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('register_input_grants', $legacy);
        $this->actingAs($moderator, 'moonshine')->get(app(RegisterInputPage::class)->getUrl())->assertOk()->assertSee('Сохранить запись');
        $this->get(app(RegisterInputPage::class)->getUrl().'?dataset=equipment')->assertNotFound();
        $this->post(route('moonshine.register.store', 'equipment_entry'), ['mode' => 'skip', 'row' => ['year' => '2028', 'month' => '7', 'unit' => '18', 'unit_label' => 'Цех 18', 'park' => '5', 'plan' => '2', 'unplanned' => '0']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2028, 'month' => 7, 'unit' => '18', 'source' => 'Ручной ввод']);
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine')->post(route('moonshine.register.store', 'equipment_entry'))->assertForbidden();
    }
}
