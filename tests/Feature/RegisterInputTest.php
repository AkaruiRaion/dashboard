<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\MoonShine\Pages\RegisterImportJournalPage;
use App\Services\Dashboard\MonthlyRegisterEntry;
use App\Services\Dashboard\RegisterInput;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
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
            'equipment' => ['equipment_repair_archive', ['year' => 2027, 'month' => 1, 'unit' => '99', 'unit_label' => 'Цех 99', 'park' => 30, 'plan' => 5, 'fact' => 0, 'unplanned' => 1], 'fact', '4'],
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
                    'equipment' => 'unit','emergency' => 'number'
                } => ($dataset === 'equipment' ? '99' : reset($row))]);
            } finally {
                unlink($path);
            }
        }
    }

    public function test_map_workbook_rejects_duplicate_rows_and_invalid_geography_before_publication(): void
    {
        $book = new RegisterWorkbook('map');
        $input = app(RegisterInput::class);
        $header = array_values(RegisterWorkbook::fields('map'));
        $path = tempnam(storage_path('framework/cache'), 'map-test-');
        try {
            $valid = ['TEST-001', 'Площадка', '0'];
            foreach ([['test-001', 'Другая площадка'], ['TEST-002', 'Площадка', '0', 'Россия'], ['TEST-002', 'Площадка', '-1']] as $invalid) {
                $book->write($path, [$header, $valid, $invalid]);
                $this->assertThrows(
                    fn () => $input->import('map', $book->read($path), true, 'map.xlsx'),
                    fn (ValidationException $error): bool => str_contains($error->errors()['workbook'][0], 'Лист «Карта», строка 3'),
                );
                $this->assertDatabaseMissing('engine_register', ['engine' => 'TEST-001']);
                $this->assertDatabaseCount('engine_register_versions', 0);
                $this->assertSame(839, DB::table('engine_register')->where('active', true)->count());
            }
        } finally {
            unlink($path);
        }
    }

    public function test_monthly_entry_publishes_values_preserves_other_months_and_rejects_stale_submissions(): void
    {
        $service = app(MonthlyRegisterEntry::class);
        foreach (['kpi_entry', 'cash_entry'] as $kind) {
            $grid = $service->grid($kind, 2026, 1);
            $other = $service->grid($kind, 2026, 2)['cells'];
            $values = collect($grid['cells'])->map(fn ($c) => isset($c['value']) ? (string) $c['value'] : null)->all();
            $key = array_key_first($values);
            $values[$key] = '23';
            if ($kind === 'cash_entry') {
                $values[2] ??= '0';
            }
            $service->save($kind, 2026, 1, $grid['version'], $values);
            $this->assertEquals(23, $service->grid($kind, 2026, 1)['cells'][$key]['value']);
            $this->assertEquals($other, $service->grid($kind, 2026, 2)['cells']);
            $this->assertThrows(
                fn () => $service->save($kind, 2026, 1, $grid['version'], $values),
                fn (ValidationException $error): bool => isset($error->errors()['version']),
            );
        }
    }

    public function test_equipment_import_publishes_a_workbook_and_preserves_a_missing_fact(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $workbook = new RegisterWorkbook('equipment');
        $path = tempnam(storage_path('framework/cache'), 'equipment-test-');
        try {
            $workbook->write($path, [
                array_values(RegisterWorkbook::fields('equipment')),
                [2028, 7, '18', 'Цех 18', 5, 2, null, 0, '2028-07-12'],
            ]);
            $response = $this->post(route('moonshine.register-import.store', 'equipment'), [
                'mode' => 'skip', 'workbook' => new UploadedFile($path, 'equipment.xlsx', test: true),
            ]);
            $run = DB::table('register_import_runs')->sole();
            $response->assertRedirect(url()->query(app(RegisterImportJournalPage::class)->getUrl(), ['run' => $run->id]))
                ->assertSessionHasNoErrors();
            $this->assertDatabaseHas('equipment_repair_archive', [
                'year' => 2028, 'month' => 7, 'unit' => '18', 'fact' => null,
                'snapshot' => '2028-07-12', 'source' => 'equipment.xlsx',
            ]);
        } finally {
            unlink($path);
        }
    }
}
