<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\Models\NomenDivision;
use App\Models\ProductDivision;
use App\Models\ProductType;
use App\MoonShine\Pages\QualityStatisticsPage;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class UpdatedApprovedFormsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_gpa_can_complete_shifts_without_repair_and_cannot_submit_hidden_repair(): void
    {
        [$assignment, $user] = $this->assignment('shift_output', ['name' => 'Производство ГПА', 'shift_has_repair' => false]);
        $this->actingAs($user, 'moonshine');
        $resource = app(config('data_entry.forms.shift_output.resource'));
        $this->get($resource->getFormPageUrl())->assertOk()->assertDontSee('Ремонт: план')->assertDontSee('Ремонт: факт');
        $row = ['shift' => '1', 'new_plan' => 10, 'new_fact' => 8, 'deviations' => 2, 'reason' => 'Поставка', 'responsible' => 'Отдел закупок'];
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload(['rows' => ['shifts' => [$row]]]))->assertOk();
        $this->assertDatabaseHas('entry_shift_outputs', ['new_plan' => 10, 'new_fact' => 8, 'repair_plan' => null, 'repair_fact' => null]);
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['shifts' => [[...$row, 'repair_plan' => 5]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.shifts.0');
        $this->assertSame(1, DataEntryReport::query()->sole()->version);
    }

    public function test_other_divisions_still_require_repair_and_no_longer_require_removed_measures(): void
    {
        [$assignment, $user] = $this->assignment('shift_output');
        $this->actingAs($user, 'moonshine');
        $this->get(app(config('data_entry.forms.shift_output.resource'))->getFormPageUrl())
            ->assertOk()->assertSee('Ремонт: план')->assertDontSee('Транспорт: план');
        $row = ['shift' => '1', 'new_plan' => 10, 'new_fact' => 8, 'deviations' => 2, 'reason' => 'Поставка', 'responsible' => 'Снабжение'];
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload(['rows' => ['shifts' => [$row]]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['rows.shifts.0.repair_plan', 'rows.shifts.0.repair_fact']);
        $this->assertDatabaseCount('data_entry_reports', 0);
        $this->postJson($url, $this->payload(['rows' => ['shifts' => [[...$row, 'repair_plan' => 5, 'repair_fact' => 5]]]]))->assertOk();
        $this->assertDatabaseHas('entry_shift_outputs', ['repair_plan' => 5, 'repair_fact' => 5]);
    }

    public function test_quality_allows_many_events_and_one_balance_per_nomen_division(): void
    {
        [$assignment, $user] = $this->assignment('quality_daily');
        $first = NomenDivision::query()->create(['name' => 'Литейное производство']);
        $second = NomenDivision::query()->create(['name' => 'Кузнечное производство']);
        $rows = [
            'defects' => [
                ['nomen_division_id' => $first->id, 'designation' => 'Д-1', 'name' => 'Корпус', 'quantity' => 1],
                ['nomen_division_id' => $first->id, 'designation' => 'Д-2', 'name' => 'Вал', 'quantity' => 2],
            ],
            'stoppages' => [
                ['nomen_division_id' => $first->id, 'reason' => 'Документы', 'initiator' => 'УТК'],
                ['nomen_division_id' => $first->id, 'reason' => 'Контроль', 'initiator' => 'Газнадзор'],
            ],
            'measures' => [
                ['nomen_division_id' => $first->id, 'unfulfilled' => 2],
                ['nomen_division_id' => $second->id, 'unfulfilled' => 3],
            ],
        ];
        $input = $this->payload(['rows' => $rows, 'no_events' => ['removals' => true, 'withdrawals' => true]]);
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $input)->assertOk();
        $this->assertDatabaseCount('entry_quality_defects', 2);
        $this->assertDatabaseCount('entry_acceptance_stoppages', 2);
        $this->assertDatabaseCount('entry_quality_measures', 2);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get(app(QualityStatisticsPage::class)->statisticsUrl(['period' => 'day', 'date' => '2026-10-07']))
            ->assertOk()->assertSee('Литейное производство')->assertSee('Кузнечное производство');
        $rows['measures'][1]['nomen_division_id'] = $first->id;
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), [...$input, 'rows' => $rows, 'version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.measures.1.nomen_division_id');
        $this->assertDatabaseHas('entry_quality_measures', ['nomen_division_id' => $second->id, 'unfulfilled' => 3]);
    }

    public function test_separate_output_plan_is_used_only_for_same_date_and_division(): void
    {
        [$plan, $user] = $this->assignment('daily_output_plan');
        $fact = DataEntryAssignment::factory()->create(['division_id' => $plan->division_id, 'form_key' => 'daily_output']);
        $this->actingAs($user, 'moonshine');
        $this->postJson(route('moonshine.data-entry.save', $plan), $this->payload(['values' => ['positions_plan' => 10, 'hours_plan' => '20.000']]))->assertOk();
        $this->postJson(route('moonshine.data-entry.save', $fact), $this->payload(['values' => ['positions_fact' => 5, 'hours_fact' => '15.000']]))->assertOk();
        $report = DataEntryReport::query()->where('assignment_id', $fact->id)->sole();
        $service = app(DataEntryService::class);
        $this->assertSame(['Выполнение по позициям, %' => 50.0, 'Выполнение по нормо-часам, %' => 75.0], $service->metrics($report));
        $next = $service->save($user, $fact, $this->payload(['report_date' => '2026-10-08', 'values' => ['positions_fact' => 1, 'hours_fact' => 1]]));
        $this->assertSame([], $service->metrics($next));
        [$foreign, $otherUser] = $this->assignment('daily_output');
        $other = $service->save($otherUser, $foreign, $this->payload(['values' => ['positions_fact' => 1, 'hours_fact' => 1]]));
        $this->assertSame([], $service->metrics($other));
    }

    public function test_equipment_state_carries_to_next_month_and_daily_equipment_rejects_excessive_repair_and_idle(): void
    {
        [$monthly, $user] = $this->assignment('equipment_daily');
        $nomen = NomenDivision::query()->create(['name' => 'Цех']);
        $daily = DataEntryAssignment::factory()->create(['division_id' => $monthly->division_id, 'form_key' => 'equipment_daily_division']);
        $this->actingAs($user, 'moonshine');
        $this->postJson(route('moonshine.data-entry.save', $monthly), $this->payload(['rows' => ['equipment' => [[
            'nomen_division_id' => $nomen->id, 'total' => 10, 'planned_repair' => 2, 'unplanned_repair' => 1,
        ]]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $this->assertSame('2026-10-07', $report->report_date->toDateString());
        $this->assertTrue(app(DataEntryService::class)->context($user, ['date' => '2026-11-27'])['reports']->has($monthly->id));
        $this->postJson(route('moonshine.data-entry.save', $daily), $this->payload(['values' => ['nomen_division_id' => $nomen->id, 'total' => 10, 'repair' => 6, 'idle' => 5]]))
            ->assertUnprocessable()->assertJsonValidationErrors('values.total');
        $this->assertDatabaseCount('entry_equipment_divisions', 0);
    }

    public function test_pdo_rows_reject_duplicate_shifts_and_unassigned_users_cannot_write_new_forms(): void
    {
        [$assignment, $user] = $this->assignment('shift_output_pdo');
        $this->actingAs($user, 'moonshine');
        $row = ['shift' => '1', 'plan' => 10, 'fact' => 8, 'deviation' => 2, 'correction' => 0];
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->payload(['rows' => ['shifts' => [$row, $row]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.shifts.1');
        $this->assertDatabaseCount('entry_shift_outputs_pdo', 0);
        foreach (['daily_output_plan', 'shift_output_pdo', 'equipment_daily_division', 'material_resource'] as $key) {
            $foreign = DataEntryAssignment::factory()->create(['form_key' => $key]);
            $this->postJson(route('moonshine.data-entry.save', $foreign), $this->payload())->assertForbidden();
        }
        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_production_rejects_wrong_product_division_and_reversed_shipment_dates(): void
    {
        [$assignment, $user] = $this->assignment('production_plan');
        $own = ProductDivision::query()->create(['name' => 'Авиация']);
        $other = ProductDivision::query()->create(['name' => 'Наземные']);
        $type = ProductType::query()->create(['name' => 'Изделие-1', 'product_division_id' => $own->id]);
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'intent' => 'draft', 'rows' => ['items' => [[
                'product_division_id' => $other->id, 'product_type_id' => $type->id,
                'shipment_date' => '2026-10-08', 'actual_shipment_date' => '2026-10-07',
            ]]],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['rows.items.0.product_type_id', 'rows.items.0.actual_shipment_date']);
        $this->assertDatabaseCount('entry_production_plan_items', 0);
        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_migration_preserves_old_output_plans_and_daily_equipment_reports(): void
    {
        $migration = require database_path('migrations/2026_10_07_073256_align_approved_data_entry_forms.php');
        [$output, $user] = $this->assignment('daily_output', ['name' => 'Производство ГПА']);
        $equipment = DataEntryAssignment::factory()->create(['division_id' => $output->division_id, 'form_key' => 'equipment_daily']);
        $equipmentMigration = require database_path('migrations/2026_10_08_110939_make_equipment_reference_report_tabular.php');
        Schema::table('entry_equipment_daily', function (Blueprint $table): void {
            $table->dropUnique('equipment_report_nomen_unique');
            $table->unique(['report_id', 'division_id'], 'equipment_report_division_unique');
        });
        $equipmentMigration->down();
        $migration->down();
        $old = DataEntryReport::factory()->create(['assignment_id' => $output->id, 'report_date' => '2026-10-07', 'status' => 'completed']);
        DB::table('entry_daily_outputs')->insert(['report_id' => $old->id, 'positions_plan' => 10, 'hours_plan' => '15.125', 'positions_fact' => 9, 'hours_fact' => '14.000']);
        foreach (['2026-10-03' => 50, '2026-10-06' => 100] as $date => $total) {
            $report = DataEntryReport::factory()->create(['assignment_id' => $equipment->id, 'report_date' => $date, 'status' => 'completed']);
            DB::table('entry_equipment_daily')->insert(['report_id' => $report->id, 'total' => $total, 'planned_repair' => 2, 'unplanned_repair' => 3]);
        }

        $migration->up();

        $this->assertFalse($output->division->fresh()->shift_has_repair);
        $planAssignment = DataEntryAssignment::query()->where('form_key', 'daily_output_plan')->sole();
        $plan = DataEntryReport::query()->where('assignment_id', $planAssignment->id)->sole();
        $this->assertDatabaseHas('entry_daily_output_plans', ['report_id' => $plan->id, 'positions_plan' => 10, 'hours_plan' => '15.125']);
        $this->assertSame('completed', $plan->status);
        $this->assertDatabaseHas('entry_daily_outputs', ['report_id' => $old->id, 'positions_plan' => 10, 'positions_fact' => 9]);
        $month = DataEntryReport::query()->where('assignment_id', $equipment->id)->whereDate('report_date', '2026-10-01')->sole();
        $this->assertDatabaseHas('entry_equipment_daily', ['report_id' => $month->id, 'total' => 100, 'nomen_division_id' => null]);
        $this->assertSame('draft', $month->status);
        $this->assertCount(1, $month->revisions);
        $this->assertSame(3, DataEntryReport::query()->where('assignment_id', $equipment->id)->count());
        $equipmentMigration->up();
        (require database_path('migrations/2026_10_08_113034_use_nomen_divisions_for_equipment.php'))->up();
        $this->actingAs($user, 'moonshine')->get(app(config('data_entry.forms.equipment_daily.resource'))->getFormPageUrl($report->id))
            ->assertOk()->assertSee('Оборудование по подразделениям')->assertSee('Сохранить черновик');
    }

    private function assignment(string $key, array $division = []): array
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => $key, 'division_id' => Division::query()->create(['name' => fake()->unique()->company(), ...$division])->id]);
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Цех']);
        $user = MoonshineUser::factory()->create(['division_id' => $assignment->division_id, 'moonshine_user_role_id' => $role->id]);

        return [$assignment, $user];
    }

    private function payload(array $data = []): array
    {
        return array_replace(['report_date' => '2026-10-07', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1], $data);
    }
}
