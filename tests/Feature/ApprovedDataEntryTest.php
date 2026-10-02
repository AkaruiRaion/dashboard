<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\Models\ProductDivision;
use App\Models\ProductType;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\AttendanceResource;
use App\Services\DataEntry\ApprovedDataEntryService;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApprovedDataEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public static function forms(): array
    {
        return [
            'attendance' => ['attendance_daily', 'entry_attendance', ['plan' => 10, 'actual' => 8, 'unexcused' => 1], []],
            'monthly production' => ['production_plan', 'entry_production_plan_items', [], ['items' => [[
                'identifier' => 'Д-100', 'kind' => 'Новое', 'plan' => 1, 'fact' => 1,
                'assembly_start' => '2026-10-01', 'assembly_end' => '2026-10-04',
                'testing_start' => '2026-10-05', 'testing_end' => '2026-10-06', 'shipment_date' => '2026-10-08',
            ]]]],
            'daily output' => ['daily_output', 'entry_daily_outputs', [
                'positions_plan' => 10, 'positions_fact' => 10, 'hours_plan' => '12.345', 'hours_fact' => '12.346',
            ], []],
            'shift output' => ['shift_output', 'entry_shift_outputs', [], ['shifts' => [[
                'shift' => '1', 'new_plan' => 2, 'new_fact' => 2, 'repair_plan' => 1, 'repair_fact' => 1,
                'transport_plan' => 1, 'transport_fact' => 1, 'deviations' => 0,
                'equipment_total' => 5, 'equipment_repair' => 1, 'equipment_idle' => 0, 'defects' => 0,
            ]]]],
            'engines' => ['engine_tests', 'entry_engine_tests', [], ['engines' => [[
                'engine_number' => 'Д-100', 'plan' => 1, 'fact' => 1, 'state' => 'Прошел испытания',
            ]]]],
            'packaging' => ['packaging', 'entry_packaging', [], ['packages' => [[
                'project' => 'КС-123', 'station' => 'КС Северная', 'plan' => 3, 'fact' => 2, 'total' => 50, 'remaining' => 28,
            ]]]],
            'quality' => ['quality_daily', 'entry_quality_defects', [], [
                'defects' => [['designation' => 'А-10', 'name' => 'Корпус', 'quantity' => 1]],
                'removals' => [['engine_number' => 'Д-11', 'removed_at' => '2026-10-01', 'reason' => 'Вибрация']],
                'stoppages' => [['reason' => 'Документы', 'initiator' => 'УТК']],
                'withdrawals' => [['engine_number' => 'Д-12', 'stopped_at' => '2026-10-01', 'operating_hours' => '140.125', 'reason' => 'Отказ']],
                'measures' => [['unfulfilled' => 3]],
            ]],
            'monthly labor' => ['labor_monthly', 'entry_labor_monthly_plans', ['planned_hours' => '1234.567', 'working_days' => 22], []],
            'daily labor' => ['labor_daily', 'entry_labor_daily', ['planned_hours' => '12.345', 'actual_hours' => '10.123', 'elapsed_working_days' => 1], []],
            'equipment' => ['equipment_daily', 'entry_equipment_daily', ['total' => 100, 'planned_repair' => 2, 'unplanned_repair' => 3], []],
            'emergency' => ['emergency_daily', 'entry_emergency_summaries', [], ['tasks' => [[
                'quantity' => 3, 'state' => 'В работе', 'deadline' => '2026-10-09',
            ]]]],
        ];
    }

    #[DataProvider('forms')]
    public function test_approved_form_saves_typed_data_and_renders_through_its_resource(string $key, string $table, array $values, array $rows): void
    {
        [$assignment, $user] = $this->assignment($key);
        if ($key === 'production_plan') {
            $rows['items'][0]['product_division_id'] = ProductDivision::query()->forceCreate(['name' => 'Авиация'])->id;
            $rows['items'][0]['product_type_id'] = ProductType::query()->forceCreate(['name' => 'НК-16'])->id;
        }
        if ($key === 'emergency_daily') {
            $rows['tasks'][0]['issuer_division_id'] = $assignment->division_id;
        }
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), [
            'entries' => [$assignment->id => $this->payload(['intent' => 'completed', 'values' => $values, 'rows' => $rows])],
        ])->assertOk()->assertJsonPath('version', 1);
        $report = DataEntryReport::query()->sole();
        $this->assertNull($report->values);
        $this->assertDatabaseHas($table, ['report_id' => $report->id]);
        $this->assertDatabaseCount('data_entry_rows', 0);
        $this->assertCount(1, $report->revisions);
        $this->assertSame('completed', $report->status);

        $resource = app(config("data_entry_approved.$key.resource"));
        $this->get($resource->getIndexPageUrl())->assertOk();
        $response = $this->get($resource->getFormPageUrl($report->id));
        $response->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//form[@action="'.route('moonshine.data-entry.save', $assignment).'"]')->length);
        if ($rows !== []) {
            $editors = $xpath->query('//*[@data-entry-rows]');
            $this->assertSame(count($rows), $editors->length);
            foreach ($editors as $editor) {
                $config = json_decode($editor->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(1, $config['rows'][0]['_row_id']);
                $this->assertStringStartsWith('entries['.$assignment->id.'][rows]', $config['inputName']);
            }
        }
        foreach ($values as $column => $value) {
            $inputs = $xpath->query('//input[@name="entries['.$assignment->id.'][values]['.$column.']"]');
            $this->assertSame(1, $inputs->length, $column);
            $this->assertEquals($value, $inputs->item(0)->getAttribute('value'));
        }
    }

    public function test_all_assigned_forms_are_rendered_sequentially_without_catalogue_and_with_separate_old_input(): void
    {
        [$first, $user] = $this->assignment('attendance_daily');
        $second = DataEntryAssignment::factory()->create(['division_id' => $first->division_id, 'form_key' => 'equipment_daily']);
        $this->actingAs($user, 'moonshine');
        $url = app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']);
        $this->from($url)->post(route('moonshine.data-entry.save', $first), ['entries' => [$first->id => $this->payload([
            'intent' => 'completed', 'values' => ['plan' => 12, 'actual' => 99, 'unexcused' => 0],
        ])]])->assertRedirect($url)->assertSessionHasErrors('values.actual');
        $response = $this->get($url)->assertOk()->assertDontSee('Перечень форм');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//input[@name="entries['.$first->id.'][values][plan]" and @value="12"]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="entries['.$second->id.'][values][total]"]')->length);
        $this->assertSame(0, $xpath->query('//input[@name="entries['.$second->id.'][values][total]" and @value="12"]')->length);
        $this->assertSame(2, $xpath->query('//input[contains(@name, "[payload_complete]") and @value="1"]')->length);
        $this->assertSame(0, $xpath->query('//input[@type="file"]')->length);
        $this->assertSame(0, $xpath->query('//textarea[contains(@name, "[note]")]')->length);
        $this->assertLessThan(strpos($response->getContent(), 'id="entry-'.$second->id.'"'), strpos($response->getContent(), 'id="entry-'.$first->id.'"'));
    }

    public function test_rows_keep_ids_on_reordering_and_reject_ids_from_another_report(): void
    {
        [$assignment, $user] = $this->assignment('packaging');
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload(['rows' => ['packages' => [['project' => 'А'], ['project' => 'Б']]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $rows = app(ApprovedDataEntryService::class)->payload($report)['rows']['packages'];
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['packages' => [3 => $rows[1], 5 => $rows[0]]]]))->assertOk();
        $this->assertSame([$rows[1]['_row_id'], $rows[0]['_row_id']], DB::table('entry_packaging')->orderBy('position')->pluck('id')->all());

        $this->postJson($url, $this->payload(['report_date' => '2026-10-02', 'rows' => ['packages' => [$rows[0]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.packages');
        $this->assertDatabaseCount('data_entry_reports', 1);
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['packages' => []]]))
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertDatabaseCount('entry_packaging', 2);
        $this->postJson($url, $this->payload(['version' => 2, 'rows' => ['packages' => [$rows[0]]]]))->assertOk();
        $this->assertDatabaseCount('entry_packaging', 1);
        $this->assertDatabaseHas('entry_packaging', ['id' => $rows[0]['_row_id']]);
    }

    public function test_monthly_report_is_shared_by_all_days_in_month_and_daily_report_is_not(): void
    {
        [$assignment, $user] = $this->assignment('labor_monthly');
        $daily = DataEntryAssignment::factory()->create(['division_id' => $assignment->division_id, 'form_key' => 'labor_daily']);
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'report_date' => '2026-10-18', 'values' => ['planned_hours' => '1234.567', 'working_days' => 22],
        ]))->assertOk();
        $this->postJson(route('moonshine.data-entry.save', $daily), $this->payload(['values' => ['actual_hours' => '4.123']]))->assertOk();
        $monthly = DataEntryReport::query()->where('assignment_id', $assignment->id)->sole();
        $this->assertSame('2026-10-01', $monthly->report_date->toDateString());
        $context = app(DataEntryService::class)->context($user, ['date' => '2026-10-29']);
        $this->assertTrue($context['reports']->has($assignment->id));
        $this->assertFalse($context['reports']->has($daily->id));
        $this->assertSame('1234.567', app(ApprovedDataEntryService::class)->payload($monthly)['values']['planned_hours']);
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->payload(['report_date' => '2026-10-30']))
            ->assertUnprocessable()->assertJsonValidationErrors('version');
    }

    public function test_foreign_division_and_wrong_resource_are_inaccessible_and_native_writes_are_blocked(): void
    {
        [$own, $user] = $this->assignment('attendance_daily');
        $foreign = DataEntryAssignment::factory()->create(['form_key' => 'attendance_daily']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $foreign->id]);
        $equipment = DataEntryAssignment::factory()->create(['division_id' => $own->division_id, 'form_key' => 'equipment_daily']);
        $wrongType = DataEntryReport::factory()->create(['assignment_id' => $equipment->id]);
        $this->actingAs($user, 'moonshine');
        $resource = app(AttendanceResource::class);
        $this->postJson(route('moonshine.data-entry.save', $foreign), $this->payload())->assertForbidden();
        $this->get($resource->getFormPageUrl($report->id))->assertNotFound();
        $this->get($resource->getFormPageUrl($wrongType->id))->assertNotFound();
        $this->post($resource->getRoute('crud.store'), ['assignment_id' => $own->id])->assertForbidden();
        $this->put($resource->getRoute('crud.update', $report->id), ['status' => 'completed'])->assertForbidden();
        $this->get(app(DataEntryPage::class)->entryUrl(['archive' => $report->id]))->assertForbidden();
        $this->assertDatabaseCount('data_entry_reports', 2);
    }

    public function test_legacy_report_remains_in_archive_when_replacement_is_assigned(): void
    {
        [$assignment, $user] = $this->assignment('attendance_daily');
        $legacy = DataEntryAssignment::factory()->create(['division_id' => $assignment->division_id, 'form_key' => 'attendance']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $legacy->id, 'values' => ['plan' => 14, 'actual' => 10, 'unexcused' => 1]]);
        $this->assertSame([$assignment->id], app(DataEntryService::class)->scopeAssignments($user)->pluck('id')->all());
        $response = $this->actingAs($user, 'moonshine')->get(app(DataEntryPage::class)->entryUrl(['archive' => $report->id]));
        $response->assertOk()->assertSee('Сохранённый отчёт');
        $this->assertSame(14, $report->fresh()->values['plan']);
    }

    public function test_invalid_business_counts_and_removed_engine_without_reasons_are_rejected(): void
    {
        [$assignment, $user] = $this->assignment('equipment_daily');
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'values' => ['total' => 2, 'planned_repair' => 2, 'unplanned_repair' => 1],
        ]))->assertUnprocessable()->assertJsonValidationErrors('values.total');
        $tests = DataEntryAssignment::factory()->create(['division_id' => $assignment->division_id, 'form_key' => 'engine_tests']);
        $this->postJson(route('moonshine.data-entry.save', $tests), $this->payload([
            'intent' => 'completed', 'rows' => ['engines' => [[
                'engine_number' => 'Д-1', 'plan' => 1, 'fact' => 0, 'state' => 'Снят с испытания',
            ]]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.engines.0.removal_reason');
        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_native_add_page_and_all_forms_on_one_page_render(): void
    {
        [$first, $user] = $this->assignment('attendance_daily');
        foreach (array_column(self::forms(), 0) as $key) {
            DataEntryAssignment::query()->firstOrCreate(['division_id' => $first->division_id, 'form_key' => $key], ['is_active' => true]);
        }
        $this->actingAs($user, 'moonshine');
        $response = $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']))->assertOk()->assertDontSee('Перечень форм');
        $this->assertSame(11, $this->xpath($response->getContent())->query('//input[contains(@name, "[payload_complete]")]')->length);
        $this->get(app(AttendanceResource::class)->getFormPageUrl())->assertOk();
    }

    public static function invalidApprovedInputs(): array
    {
        return [
            'duplicate shifts' => ['shift_output', ['rows' => ['shifts' => [['shift' => '1'], ['shift' => '1']]]], 'rows.shifts.1'],
            'duplicate engines' => ['engine_tests', ['rows' => ['engines' => [['engine_number' => 'Д-1'], ['engine_number' => 'д-1']]]], 'rows.engines.1'],
            'invalid remainder' => ['packaging', ['rows' => ['packages' => [['total' => 10, 'remaining' => 11]]]], 'rows.packages.0.remaining'],
            'zero work days' => ['labor_monthly', ['values' => ['working_days' => 0]], 'values.working_days'],
            'too many elapsed days' => ['labor_daily', ['values' => ['elapsed_working_days' => 2]], 'values.elapsed_working_days'],
            'stage ends before start' => ['production_plan', ['rows' => ['items' => [['assembly_start' => '2026-10-05', 'assembly_end' => '2026-10-04']]]], 'rows.items.0.assembly_end'],
            'duplicate quality balance' => ['quality_daily', ['rows' => ['measures' => [['unfulfilled' => 1], ['unfulfilled' => 2]]]], 'rows.measures'],
            'excessive precision' => ['labor_daily', ['values' => ['actual_hours' => '1.0001']], 'values.actual_hours'],
        ];
    }

    #[DataProvider('invalidApprovedInputs')]
    public function test_invalid_approved_values_are_rejected_without_creating_reports(string $key, array $input, string $error): void
    {
        [$assignment, $user] = $this->assignment($key);
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload($input))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('data_entry_reports', 0);
        $this->assertDatabaseCount('data_entry_revisions', 0);
    }

    private function assignment(string $key): array
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => $key]);
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Цех']);
        $user = MoonshineUser::factory()->create(['division_id' => $assignment->division_id, 'moonshine_user_role_id' => $role->id]);

        return [$assignment, $user];
    }

    public function test_labor_metrics_use_completed_reports_of_own_division_and_actual_calendar_inputs(): void
    {
        [$monthly, $user] = $this->assignment('labor_monthly');
        $daily = DataEntryAssignment::factory()->create(['division_id' => $monthly->division_id, 'form_key' => 'labor_daily']);
        $service = app(ApprovedDataEntryService::class);
        $service->save($user, $monthly, $this->payload(['intent' => 'completed', 'values' => ['planned_hours' => '220.000', 'working_days' => 22]]));
        $service->save($user, $daily, $this->payload(['intent' => 'completed', 'values' => ['planned_hours' => '10.000', 'actual_hours' => '5.000', 'elapsed_working_days' => 1]]));
        $report = $service->save($user, $daily, $this->payload(['intent' => 'completed', 'report_date' => '2026-10-02',
            'values' => ['planned_hours' => '30.000', 'actual_hours' => '30.000', 'elapsed_working_days' => 2],
        ]));
        $service->save($user, $daily, $this->payload(['report_date' => '2026-10-03', 'values' => ['planned_hours' => 1000, 'actual_hours' => 1000, 'elapsed_working_days' => 3]]));
        [$foreign, $otherUser] = $this->assignment('labor_daily');
        $service->save($otherUser, $foreign, $this->payload(['intent' => 'completed', 'values' => ['planned_hours' => 1000, 'actual_hours' => 1000, 'elapsed_working_days' => 1]]));
        $metrics = $service->metrics($report);
        $this->assertSame(87.5, $metrics['Выполнение плана с начала месяца, %']);
        $this->assertSame(20.0, $metrics['Равномерный план, н-ч']);
        $this->assertSame(175.0, $metrics['Выполнение равномерного плана, %']);
        $draft = DataEntryReport::query()->where('assignment_id', $daily->id)->whereDate('report_date', '2026-10-03')->sole();
        $this->assertEquals(35, $service->metrics($draft)['Факт с начала месяца, н-ч (заполненные отчёты)']);
    }

    public function test_zero_denominators_and_incomplete_drafts_do_not_make_invalid_metrics(): void
    {
        [$assignment, $user] = $this->assignment('attendance_daily');
        $service = app(ApprovedDataEntryService::class);
        $report = $service->save($user, $assignment, $this->payload(['intent' => 'completed', 'values' => ['plan' => 0, 'actual' => 0, 'unexcused' => 0]]));
        $this->assertSame('—', $service->metrics($report)['Явка, %']);
        $report = $service->save($user, $assignment, $this->payload(['version' => 1, 'values' => ['plan' => 10]]));
        $this->assertSame([], $service->metrics($report));
        $this->assertDatabaseHas('entry_attendance', ['report_id' => $report->id, 'actual' => null, 'unexcused' => null]);
    }

    public function test_new_migration_preserves_legacy_data_and_assigns_forms_to_workshops(): void
    {
        $migration = require database_path('migrations/2026_10_02_053255_create_approved_data_entry_tables.php');
        $migration->down();
        $division = Division::query()->create(['name' => 'Цех 18']);
        $assignment = DataEntryAssignment::factory()->create(['division_id' => $division->id, 'form_key' => 'production']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id, 'values' => ['responsible' => 'Петров']]);
        $report->rows()->create(['table_key' => 'plan', 'position' => 0, 'data' => ['item' => 'Старое изделие', 'plan' => 10]]);
        $migration->up();
        $this->assertDatabaseHas('data_entry_assignments', ['division_id' => $division->id, 'form_key' => 'quality_daily', 'is_active' => true]);
        $this->assertDatabaseHas('data_entry_assignments', ['division_id' => $division->id, 'form_key' => 'equipment_daily', 'is_active' => true]);
        $this->assertDatabaseHas('data_entry_assignments', ['division_id' => $division->id, 'form_key' => 'labor_daily', 'is_active' => true]);
        $this->assertSame('Петров', $report->fresh()->values['responsible']);
        $this->assertSame('Старое изделие', $report->fresh()->rows->sole()->data['item']);
        $this->assertDatabaseCount('data_entry_reports', 1);
    }

    public function test_migration_rollback_does_not_delete_filled_reports(): void
    {
        [$assignment, $user] = $this->assignment('attendance_daily');
        app(ApprovedDataEntryService::class)->save($user, $assignment, $this->payload(['values' => ['plan' => 5]]));
        $migration = require database_path('migrations/2026_10_02_053255_create_approved_data_entry_tables.php');
        try {
            $migration->down();
            $this->fail('Rollback must preserve existing reports.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Нельзя удалить таблицы', $exception->getMessage());
        }
        $this->assertDatabaseHas('entry_attendance', ['plan' => 5]);
        $this->assertDatabaseCount('data_entry_reports', 1);
    }

    public function test_no_events_completion_and_readonly_archive_escape_entered_text(): void
    {
        [$assignment, $user] = $this->assignment('packaging');
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload(['intent' => 'completed', 'no_events' => ['packages' => true]]))->assertOk();
        $this->assertDatabaseCount('entry_packaging', 0);
        $this->postJson($url, $this->payload(['version' => 1, 'no_events' => ['packages' => true], 'rows' => ['packages' => [['project' => 'А']]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.packages');
        $attack = '<script>alert("test")</script>';
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['packages' => [['project' => $attack]]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $this->get(app(DataEntryPage::class)->entryUrl(['archive' => $report->id]))
            ->assertOk()->assertDontSee($attack, false);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'report_date' => '2026-10-01', 'version' => 0, 'intent' => 'draft',
            'values' => [], 'rows' => [], 'no_events' => [], 'payload_complete' => 1,
        ], $overrides);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
