<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\Models\NomenDivision;
use App\Models\ProductDivision;
use App\Models\ProductType;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\AttendanceResource;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApprovedDataEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public static function forms(): array
    {
        return [
            'output plan' => ['daily_output_plan', 'entry_daily_output_plans', ['positions_plan' => 12, 'hours_plan' => '10.125'], []],
            'shift pdo' => ['shift_output_pdo', 'entry_shift_outputs_pdo', [], ['shifts' => [['shift' => '1', 'plan' => 10, 'fact' => 8, 'deviation' => 2, 'correction' => 1, 'reason' => 'Материал', 'correction_deadline' => '2026-10-03', 'problematic_questions' => 'Поставка', 'work_date' => '2026-10-01', 'with_whom_discussed' => 'Закупки']]]],
            'division equipment' => ['equipment_daily_division', 'entry_equipment_divisions', ['total' => 10, 'repair' => 2, 'idle' => 1], []],
            'materials' => ['material_resource', 'entry_material_resources', [], ['materials' => [['designation' => 'Деталь-1', 'quantity' => 10, 'material' => 'Сталь', 'deficit' => 2]]]],
            'attendance' => ['attendance_daily', 'entry_attendance', ['plan' => 10, 'actual' => 8, 'absent' => 2, 'unexcused' => 1], []],
            'monthly production' => ['production_plan', 'entry_production_plan_items', [], ['items' => [[
                'identifier' => 'Д-100', 'kind' => 'Новое', 'plan' => 1, 'fact' => 1,
                'assembly_start' => '2026-10-01', 'assembly_end' => '2026-10-04',
                'testing_start' => '2026-10-05', 'testing_end' => '2026-10-06', 'shipment_date' => '2026-10-08',
            ]]]],
            'daily output' => ['daily_output', 'entry_daily_outputs', [
                'positions_fact' => 10, 'hours_fact' => '12.346',
            ], []],
            'shift output' => ['shift_output', 'entry_shift_outputs', [], ['shifts' => [[
                'shift' => '1', 'new_plan' => 2, 'new_fact' => 2, 'repair_plan' => 1, 'repair_fact' => 1,
                'deviations' => 0,
            ]]]],
            'engines' => ['engine_tests', 'entry_engine_tests', [], ['engines' => [[
                'engine_number' => 'Д-100', 'plan' => 1, 'fact' => 1, 'state' => 'Прошел испытания',
            ]]]],
            'packaging' => ['packaging', 'entry_packaging', [], ['packages' => [[
                'station' => 'КС Северная', 'plan' => 3, 'fact' => 2, 'total' => 50, 'remaining' => 28,
            ]]]],
            'quality' => ['quality_daily', 'entry_quality_defects', [], [
                'defects' => [['designation' => 'А-10', 'name' => 'Корпус', 'quantity' => 1]],
                'removals' => [['engine_number' => 'Д-11', 'removed_at' => '2026-10-01', 'reason' => 'Вибрация']],
                'stoppages' => [['reason' => 'Документы', 'initiator' => 'УТК']],
                'withdrawals' => [['engine_number' => 'Д-12', 'stopped_at' => '2026-10-01', 'operating_hours' => '140.125', 'reason' => 'Отказ']],
                'measures' => [['unfulfilled' => 3]],
            ]],
            'monthly labor' => ['labor_monthly', 'entry_labor_monthly_plans', [], ['divisions' => [['planned_hours' => '1234.567']]]],
            'daily labor' => ['labor_daily', 'entry_labor_daily', [], ['divisions' => [['planned_hours' => '12.345', 'actual_hours' => '10.123']]]],
            'equipment' => ['equipment_daily', 'entry_equipment_daily', [], ['equipment' => [['total' => 100, 'planned_repair' => 2, 'unplanned_repair' => 3]]]],
            'emergency' => ['emergency_daily', 'entry_emergency_summaries', [], ['tasks' => [[
                'quantity' => 3, 'state' => 'В работе', 'deadline' => '2026-10-09',
            ]]]],
        ];
    }

    #[DataProvider('forms')]
    public function test_approved_form_saves_typed_data_and_renders_through_its_resource(string $key, string $table, array $values, array $rows): void
    {
        [$assignment, $user] = $this->assignment($key);
        if ($key === 'equipment_daily') {
            $rows['equipment'][0]['nomen_division_id'] = NomenDivision::query()->create(['name' => 'Цех'])->id;
        }
        if ($key === 'equipment_daily_division') {
            $values['nomen_division_id'] = NomenDivision::query()->create(['name' => 'Цех'])->id;
        }
        if ($key === 'production_plan') {
            $rows['items'][0]['product_division_id'] = ProductDivision::query()->forceCreate(['name' => 'Авиация'])->id;
            $rows['items'][0]['product_type_id'] = ProductType::query()->forceCreate([
                'name' => 'НК-16', 'product_division_id' => $rows['items'][0]['product_division_id'],
            ])->id;
        }
        if (in_array($key, ['labor_monthly', 'labor_daily'], true)) {
            $rows['divisions'][0]['nomen_division_id'] = NomenDivision::query()->create(['name' => 'Литьё'])->id;
        }
        if (in_array($key, ['quality_daily', 'material_resource'], true)) {
            $nomen = NomenDivision::query()->create(['name' => 'Цех 18']);
            if ($key === 'quality_daily') {
                foreach (['defects', 'stoppages', 'measures'] as $section) {
                    $rows[$section][0]['nomen_division_id'] = $nomen->id;
                }

            } else {
                $rows['materials'][0]['nomen_division_id'] = $nomen->id;
            }
        }
        if ($key === 'emergency_daily') {
            $rows['tasks'][0]['issuer_division_id'] = $assignment->division_id;
        }
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), [
            'entries' => [$assignment->id => $this->payload(['intent' => 'completed', 'values' => $values, 'rows' => $rows])],
        ])->assertOk()->assertJsonPath('version', 1);
        $report = DataEntryReport::query()->sole();
        $this->assertDatabaseHas($table, ['report_id' => $report->id]);
        if ($values !== []) {
            $this->assertDatabaseHas($table, ['report_id' => $report->id, ...$values]);
        }
        foreach ($rows as $tableKey => $items) {
            foreach ($items as $item) {
                $this->assertDatabaseHas(config("data_entry.forms.$key.tables.$tableKey.table"), ['report_id' => $report->id, ...$item]);
            }
        }
        $this->assertFalse(Schema::hasTable('data_entry_rows'));
        $this->assertCount(1, $report->revisions);
        $this->assertSame('completed', $report->status);

        $resource = app(config("data_entry.forms.$key.resource"));
        $this->get($resource->getIndexPageUrl())->assertOk();
        $response = $this->get($resource->getFormPageUrl($report->id));
        $response->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//form[@action="'.route('moonshine.data-entry.save', $assignment).'"]')->length);
        if (in_array($key, ['labor_monthly', 'labor_daily'], true)) {
            $this->assertSame(0, $xpath->query('//*[@data-entry-rows]')->length);
            foreach ($rows['divisions'][0] as $column => $value) {
                $inputs = $xpath->query('//input[@name="entries['.$assignment->id.'][rows][divisions][0]['.$column.']"]');
                $this->assertSame(1, $inputs->length, $column);
                $this->assertEquals($value, $inputs->item(0)->getAttribute('value'));
            }
        } elseif ($rows !== []) {
            $editors = $xpath->query('//*[@data-entry-rows]');
            $this->assertSame(count($rows), $editors->length);
            foreach ($editors as $editor) {
                $config = json_decode($editor->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(1, $config['rows'][0]['_row_id']);
                $this->assertStringStartsWith('entries['.$assignment->id.'][rows]', $config['inputName']);
            }
        }
        foreach ($values as $column => $value) {
            if ($column === 'nomen_division_id') {
                continue;
            }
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
            'intent' => 'completed', 'values' => ['plan' => 12, 'actual' => 99, 'absent' => 0, 'unexcused' => 0],
        ])]])->assertRedirect($url)->assertSessionHasErrors('values.actual');
        $response = $this->get($url)->assertOk()->assertDontSee('Перечень форм');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//input[@name="entries['.$first->id.'][values][plan]" and @value="12"]')->length);
        $editors = $xpath->query('//*[@data-entry-rows]');
        $this->assertSame(1, $editors->length);
        $config = json_decode($editors->item(0)->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $config['rows']);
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
        $this->postJson($url, $this->payload(['rows' => ['packages' => [['station' => 'А'], ['station' => 'Б']]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $rows = app(DataEntryService::class)->payload($report)['rows']['packages'];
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
            'report_date' => '2026-10-18', 'rows' => ['divisions' => [['planned_hours' => '1234.567']]],
        ]))->assertOk();
        $this->postJson(route('moonshine.data-entry.save', $daily), $this->payload(['rows' => ['divisions' => [['actual_hours' => '4.123']]]]))->assertOk();
        $monthly = DataEntryReport::query()->where('assignment_id', $assignment->id)->sole();
        $this->assertSame('2026-10-01', $monthly->report_date->toDateString());
        $context = app(DataEntryService::class)->context($user, ['date' => '2026-10-29']);
        $this->assertTrue($context['reports']->has($assignment->id));
        $this->assertFalse($context['reports']->has($daily->id));
        $this->assertSame('1234.567', app(DataEntryService::class)->payload($monthly)['rows']['divisions'][0]['planned_hours']);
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

    public function test_invalid_business_counts_and_removed_engine_without_reasons_are_rejected(): void
    {
        [$assignment, $user] = $this->assignment('equipment_daily');
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'rows' => ['equipment' => [['nomen_division_id' => NomenDivision::query()->create(['name' => 'Цех'])->id, 'total' => 2, 'planned_repair' => 2, 'unplanned_repair' => 1]]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.equipment.0.total');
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
        $formKeys = array_keys(config('data_entry.forms'));
        foreach ($formKeys as $key) {
            DataEntryAssignment::query()->firstOrCreate(['division_id' => $first->division_id, 'form_key' => $key], ['is_active' => true]);
        }
        $this->actingAs($user, 'moonshine');
        $response = $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']))->assertOk()->assertDontSee('Перечень форм');
        $this->assertSame(count($formKeys), $this->xpath($response->getContent())->query('//input[contains(@name, "[payload_complete]")]')->length);
        $this->get(app(AttendanceResource::class)->getFormPageUrl())->assertOk();
    }

    public static function invalidApprovedInputs(): array
    {
        return [
            'duplicate shifts' => ['shift_output', ['rows' => ['shifts' => [['shift' => '1'], ['shift' => '1']]]], 'rows.shifts.1'],
            'duplicate engines' => ['engine_tests', ['rows' => ['engines' => [['engine_number' => 'Д-1'], ['engine_number' => 'д-1']]]], 'rows.engines.1'],
            'invalid remainder' => ['packaging', ['rows' => ['packages' => [['total' => 10, 'remaining' => 11]]]], 'rows.packages.0.remaining'],
            'stage ends before start' => ['production_plan', ['rows' => ['items' => [['assembly_start' => '2026-10-05', 'assembly_end' => '2026-10-04']]]], 'rows.items.0.assembly_end'],
            'duplicate quality balance' => ['quality_daily', ['rows' => ['measures' => [['nomen_division_id' => 1, 'unfulfilled' => 1], ['nomen_division_id' => 1, 'unfulfilled' => 2]]]], 'rows.measures.1.nomen_division_id'],
            'excessive precision' => ['labor_daily', ['rows' => ['divisions' => [['actual_hours' => '1.0001']]]], 'rows.divisions.0.actual_hours'],
        ];
    }

    #[DataProvider('invalidApprovedInputs')]
    public function test_invalid_approved_values_are_rejected_without_creating_reports(string $key, array $input, string $error): void
    {
        [$assignment, $user] = $this->assignment($key);
        if ($key === 'quality_daily') {
            NomenDivision::query()->create(['id' => 1, 'name' => 'Цех 18']);
        }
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

    public function test_labor_metrics_are_separate_for_each_nomen_division_and_only_include_completed_reports(): void
    {
        [$monthly, $user] = $this->assignment('labor_monthly');
        $daily = DataEntryAssignment::factory()->create(['division_id' => $monthly->division_id, 'form_key' => 'labor_daily']);
        $first = NomenDivision::query()->create(['name' => 'Литьё']);
        $second = NomenDivision::query()->create(['name' => 'Ковка']);
        $service = app(DataEntryService::class);
        $row = fn ($division, $plan, $actual): array => ['nomen_division_id' => $division->id, 'planned_hours' => $plan, 'actual_hours' => $actual];
        $service->save($user, $monthly, $this->payload(['intent' => 'completed', 'rows' => ['divisions' => [
            ['nomen_division_id' => $first->id, 'planned_hours' => 220],
            ['nomen_division_id' => $second->id, 'planned_hours' => 500],
        ]]]));
        $service->save($user, $daily, $this->payload(['intent' => 'completed', 'rows' => ['divisions' => [$row($first, 10, 5), $row($second, 100, 80)]]]));
        $report = $service->save($user, $daily, $this->payload(['intent' => 'completed', 'report_date' => '2026-10-02',
            'rows' => ['divisions' => [$row($first, 30, 30), $row($second, 0, 0)]],
        ]));
        $draft = $service->save($user, $daily, $this->payload(['report_date' => '2026-10-03', 'rows' => ['divisions' => [$row($first, 1000, 1000)]]]));
        [$foreign, $otherUser] = $this->assignment('labor_daily');
        $service->save($otherUser, $foreign, $this->payload(['intent' => 'completed', 'rows' => ['divisions' => [$row($first, 1000, 1000)]]]));

        $metrics = $service->metrics($report);
        $this->assertSame(87.5, $metrics['Литьё (#'.$first->id.') · Выполнение плана с начала месяца, %']);
        $this->assertSame(80.0, $metrics['Ковка (#'.$second->id.') · Выполнение плана с начала месяца, %']);
        $this->assertSame('220.000', $metrics['Литьё (#'.$first->id.') · План месяца, н-ч']);
        $this->assertEquals(35, $service->metrics($draft)['Литьё (#'.$first->id.') · Факт с начала месяца, н-ч (заполненные отчёты)']);
    }

    public function test_near_full_attendance_keeps_its_precision_and_partial_drafts_have_no_rate(): void
    {
        [$assignment, $user] = $this->assignment('attendance_daily');
        $service = app(DataEntryService::class);
        $report = $service->save($user, $assignment, $this->payload(['intent' => 'completed', 'values' => ['plan' => 100000, 'actual' => 99999, 'absent' => 1, 'unexcused' => 0]]));
        $this->assertSame(99.999, $service->metrics($report)['Явка, %']);
        $report = $service->save($user, $assignment, $this->payload(['version' => 1, 'values' => ['plan' => 10]]));
        $this->assertSame([], $service->metrics($report));
        $this->assertDatabaseHas('entry_attendance', ['report_id' => $report->id, 'actual' => null, 'unexcused' => null]);
    }

    public function test_nomen_division_rows_validate_references_and_keep_their_identity_on_edit(): void
    {
        [$assignment, $user] = $this->assignment('labor_daily');
        $first = NomenDivision::query()->create(['name' => 'Литьё']);
        $second = NomenDivision::query()->create(['name' => 'Ковка']);
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $row = ['nomen_division_id' => $first->id, 'planned_hours' => '10.125', 'actual_hours' => '0'];

        $this->postJson($url, $this->payload(['rows' => ['divisions' => [$row, $row]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.divisions.1.nomen_division_id');
        $this->postJson($url, $this->payload(['rows' => ['divisions' => [['nomen_division_id' => 999999]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.divisions.0.nomen_division_id');
        $this->postJson($url, $this->payload(['intent' => 'completed', 'rows' => ['divisions' => [['planned_hours' => 10]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.divisions.0.nomen_division_id', 'rows.divisions.0.actual_hours']);
        $this->assertDatabaseCount('data_entry_reports', 0);

        $this->postJson($url, $this->payload(['intent' => 'completed', 'rows' => ['divisions' => [
            $row, ['nomen_division_id' => $second->id, 'planned_hours' => 5, 'actual_hours' => 7],
        ]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $rows = app(DataEntryService::class)->payload($report)['rows']['divisions'];
        $rows[0]['actual_hours'] = '9.125';
        $this->postJson($url, $this->payload(['intent' => 'completed', 'version' => 1, 'rows' => ['divisions' => [$rows[1], $rows[0]]]]))->assertOk();
        $this->assertDatabaseCount('entry_labor_daily', 2);
        $this->assertDatabaseHas('entry_labor_daily', ['id' => $rows[0]['_row_id'], 'position' => 1, 'actual_hours' => '9.125']);
        $this->assertDatabaseHas('entry_labor_daily', ['id' => $rows[1]['_row_id'], 'position' => 0, 'actual_hours' => 7]);
        $this->get(app(config('data_entry.forms.labor_daily.resource'))->getFormPageUrl($report->id))
            ->assertOk()->assertSee('Литьё')->assertSee('Ковка')->assertDontSee('Рабочих дней');
    }

    public function test_labor_forms_show_the_whole_catalogue_with_inline_fields_and_collapsible_sections(): void
    {
        [$monthly, $user] = $this->assignment('labor_monthly');
        $daily = DataEntryAssignment::factory()->create(['division_id' => $monthly->division_id, 'form_key' => 'labor_daily']);
        $first = NomenDivision::query()->create(['name' => 'А — литьё']);
        $second = NomenDivision::query()->create(['name' => 'Б — ковка']);
        $this->actingAs($user, 'moonshine');
        $response = $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']))->assertOk()
            ->assertSee('А — литьё')->assertSee('Б — ковка')->assertDontSee('Добавить строку');
        $xpath = $this->xpath($response->getContent());

        foreach ([$monthly, $daily] as $assignment) {
            $form = '//form[@action="'.route('moonshine.data-entry.save', $assignment).'"]';
            $this->assertSame(1, $xpath->query($form.'/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " accordion ")]')->length);
            $this->assertSame(2, $xpath->query($form.'//*[@data-labor-division]')->length);
            $this->assertSame(0, $xpath->query($form.'//table | '.$form.'//*[@data-entry-rows]')->length);
            $this->assertSame(0, $xpath->query($form.'//input[contains(@name, "[modal_rows]")]')->length);
            foreach ([$first, $second] as $index => $division) {
                $name = 'entries['.$assignment->id.'][rows][divisions]['.$index.']';
                $this->assertSame((string) $division->id, $xpath->query($form.'//input[@name="'.$name.'[nomen_division_id]"]')->item(0)->getAttribute('value'));
                $this->assertSame(1, $xpath->query($form.'//input[@name="'.$name.'[planned_hours]"]')->length);
                $this->assertSame($assignment->is($daily) ? 1 : 0, $xpath->query($form.'//input[@name="'.$name.'[actual_hours]"]')->length);
            }
        }
        $this->postJson(route('moonshine.data-entry.save', $daily), ['entries' => [$daily->id => $this->payload([
            'intent' => 'completed', 'rows' => ['divisions' => [
                ['nomen_division_id' => $first->id, 'planned_hours' => '10.125', 'actual_hours' => '9.500', 'reason' => 'Ремонт'],
                ['nomen_division_id' => $second->id, 'planned_hours' => '0', 'actual_hours' => '0'],
            ]],
        ])]])->assertOk();
        $this->assertDatabaseHas('entry_labor_daily', ['nomen_division_id' => $first->id, 'planned_hours' => '10.125', 'actual_hours' => '9.500', 'reason' => 'Ремонт']);
        $this->assertDatabaseHas('entry_labor_daily', ['nomen_division_id' => $second->id, 'planned_hours' => 0, 'actual_hours' => 0]);
    }

    public function test_labor_inline_fields_keep_old_input_and_saved_ids_when_catalogue_grows(): void
    {
        [$assignment, $user] = $this->assignment('labor_daily');
        $existing = NomenDivision::query()->create(['name' => 'Ковка']);
        $report = app(DataEntryService::class)->save($user, $assignment, $this->payload([
            'rows' => ['divisions' => [['nomen_division_id' => $existing->id, 'planned_hours' => '15.125', 'actual_hours' => 5]]],
        ]));
        $row = app(DataEntryService::class)->payload($report)['rows']['divisions'][0];
        $added = NomenDivision::query()->create(['name' => 'А — новое подразделение']);
        $this->actingAs($user, 'moonshine');
        $url = app(config('data_entry.forms.labor_daily.resource'))->getFormPageUrl($report->id);
        $this->from($url)->post(route('moonshine.data-entry.save', $assignment), ['entries' => [$assignment->id => $this->payload([
            'version' => 1, 'intent' => 'completed', 'rows' => ['divisions' => [
                [...$row, 'planned_hours' => '25.375', 'actual_hours' => '-1', 'reason' => 'Новая причина'],
                ['nomen_division_id' => $added->id, 'planned_hours' => '2', 'actual_hours' => '1'],
            ]],
        ])]])->assertRedirect($url)->assertSessionHasErrors('rows.divisions.0.actual_hours');

        $response = $this->get($url)->assertOk()->assertSee('Новая причина');
        $xpath = $this->xpath($response->getContent());
        $prefix = 'entries['.$assignment->id.'][rows][divisions]';
        foreach (['nomen_division_id' => $existing->id, '_row_id' => $row['_row_id'], 'planned_hours' => '25.375', 'actual_hours' => '-1'] as $field => $value) {
            $this->assertSame((string) $value, $xpath->query('//input[@name="'.$prefix.'[0]['.$field.']"]')->item(0)->getAttribute('value'));
        }
        $this->assertSame((string) $added->id, $xpath->query('//input[@name="'.$prefix.'[1][nomen_division_id]"]')->item(0)->getAttribute('value'));
        $this->assertDatabaseHas('entry_labor_daily', ['id' => $row['_row_id'], 'planned_hours' => '15.125']);
    }

    public function test_labor_migration_preserves_old_hours_and_allows_manual_assignment_to_nomen_division(): void
    {
        $daysMigration = require database_path('migrations/2026_10_06_113305_fix_tables.php');
        $daysMigration->down();
        $migration = require database_path('migrations/2026_10_05_134122_add_nomen_divisions_to_labor_entries.php');
        $migration->down();
        [$assignment, $user] = $this->assignment('labor_monthly');
        $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id, 'report_date' => '2026-10-01']);
        $id = DB::table('entry_labor_monthly_plans')->insertGetId(['report_id' => $report->id, 'planned_hours' => '123.456', 'working_days' => 22]);

        $migration->up();

        $service = app(DataEntryService::class);
        $rows = $service->payload($report)['rows']['divisions'];
        $this->assertSame('123.456', $rows[0]['planned_hours']);
        $this->assertNull($rows[0]['nomen_division_id']);
        $rows[0]['nomen_division_id'] = NomenDivision::query()->create(['name' => 'Литьё'])->id;
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'intent' => 'completed', 'version' => $report->version, 'rows' => ['divisions' => [
                ...$rows,
                ['nomen_division_id' => $rows[0]['nomen_division_id'], '_row_id' => null, 'planned_hours' => null],
            ]],
        ]))->assertOk();
        $this->assertDatabaseCount('entry_labor_monthly_plans', 1);
        $this->assertDatabaseHas('entry_labor_monthly_plans', ['id' => $id, 'nomen_division_id' => $rows[0]['nomen_division_id'], 'planned_hours' => '123.456']);
    }

    public function test_migration_rollback_does_not_delete_filled_reports(): void
    {
        [$assignment, $user] = $this->assignment('attendance_daily');
        app(DataEntryService::class)->save($user, $assignment, $this->payload(['values' => ['plan' => 5]]));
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
        $this->postJson($url, $this->payload(['version' => 1, 'no_events' => ['packages' => true], 'rows' => ['packages' => [['station' => 'А']]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.packages');
        $attack = '<script>alert("test")</script>';
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['packages' => [['station' => $attack]]]]))->assertOk();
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
