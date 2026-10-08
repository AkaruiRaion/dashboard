<?php

namespace Tests\Feature;

use App\Models\DataEntry\EquipmentDailyState;
use App\Models\DataEntry\EquipmentDivisionState;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\Models\NomenDivision;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\EquipmentStatisticsPage;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\EquipmentStatisticsService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class EquipmentStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_cannot_view_statistics(): void
    {
        $this->get(app(EquipmentStatisticsPage::class)->getUrl())->assertRedirect(route('moonshine.login'));
    }

    public function test_comparison_uses_effective_snapshot_and_exact_day_and_distinguishes_zero_from_missing(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $first = NomenDivision::query()->create(['name' => 'Цех сравнения']);
        $zero = NomenDivision::query()->create(['name' => 'Нулевые показатели']);
        $draft = NomenDivision::query()->create(['name' => 'Черновик']);
        $missing = NomenDivision::query()->create(['name' => 'Нет отчёта']);
        $old = $this->reference($assignment, '2026-09-20', [
            $this->row($first->id, 100, 10, 5), $this->row($zero->id, 0, 0, 0),
            $this->row($draft->id, 10, 0, 0), $this->row($missing->id, 10, 0, 0),
        ]);
        $this->reference($assignment, '2026-10-04', [$this->row($first->id, 999, 0, 0)], 'draft');
        $this->reference($assignment, '2026-10-06', [$this->row($first->id, 999, 0, 0)]);
        $this->daily($first->id, '2026-10-05', 98, 8, 7);
        $this->daily($zero->id, '2026-10-05', 0, 0, 0);
        $this->daily($draft->id, '2026-10-05', 10, 0, 0, 'draft');
        $this->daily($missing->id, '2026-10-04', 10, 0, 0);

        $service = app(EquipmentStatisticsService::class);
        $filters = $service->filters(['date' => '2026-10-05']);
        $this->assertSame($assignment->id, $filters['source_id']);
        $summary = $service->summary($filters);
        $rows = collect($summary['rows'])->keyBy('id');
        $this->assertSame('20.09.2026', $summary['reference_date']);
        $this->assertSame(['total' => -2, 'repair' => -2, 'idle' => 2, 'working' => -2], $rows[$first->id]['delta']);
        $this->assertTrue($rows[$first->id]['different']);
        $this->assertSame('Совпадает', $rows[$zero->id]['status']);
        $this->assertNull($rows[$missing->id]['delta']['total']);
        $this->assertFalse($rows[$draft->id]['comparable']);
        $this->assertSame(2, $summary['compared']);
        $this->assertSame(1, $summary['different']);
        $this->assertSame(2, $summary['missing']);
        $this->assertSame(['reference' => [100, 10, 5], 'local' => [98, 8, 7]], $summary['charts']['totals']);

        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Просмотр']);
        $this->actingAs(MoonshineUser::factory()->create(['moonshine_user_role_id' => $role->id]), 'moonshine');
        $url = app(EquipmentStatisticsPage::class)->getUrl();
        $this->get($url.'?date=2026-10-05')->assertOk()->assertSee('Сверка оборудования')
            ->assertSee('Цех сравнения')->assertSee('20.09.2026')->assertSee('Расхождение')->assertSee('data-equipment-statistics', false);
        $filtered = $service->summary($service->filters(['date' => '2026-10-05', 'nomen_division_id' => $zero->id]));
        $this->assertCount(1, $filtered['rows']);
        $this->assertSame(1, $filtered['compared']);
        $this->assertSame(0, $filtered['different']);

        $before = $service->summary($service->filters(['date' => '2026-09-19']));
        $this->assertNull($before['reference_date']);
        $this->assertSame(0, $before['compared']);
    }

    public function test_sources_are_not_summed_and_invalid_filters_render_without_server_error(): void
    {
        $first = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $second = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $this->reference($first, '2026-10-01', [$this->row(NomenDivision::query()->firstOrCreate(['name' => 'Цех'])->id, 10, 0, 1)]);
        $this->reference($second, '2026-10-01', [$this->row(NomenDivision::query()->firstOrCreate(['name' => 'Цех'])->id, 20, 0, 2)]);
        $service = app(EquipmentStatisticsService::class);
        $this->assertNull($service->filters(['date' => '2026-10-05'])['source_id']);
        $summary = $service->summary($service->filters(['date' => '2026-10-05', 'source_id' => $first->id]));
        $this->assertSame(10, $summary['rows'][0]['reference']['total']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = app(EquipmentStatisticsPage::class)->getUrl();
        $this->get($url.'?date=2026-10-05')->assertOk()->assertSee('Выберите ответственного');
        foreach (['date=invalid', 'source_id=999999', 'nomen_division_id[]=1'] as $query) {
            $this->get($url.'?'.$query)->assertOk()->assertDontSee('data-equipment-statistics', false);
        }
    }

    public function test_tabular_state_is_carried_without_writes_and_changes_create_independent_history(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Ответственный']);
        $user = MoonshineUser::factory()->create(['moonshine_user_role_id' => $role->id, 'division_id' => $assignment->division_id]);
        $other = NomenDivision::query()->create(['name' => 'Другое подразделение']);
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $rows = [$this->row(NomenDivision::query()->firstOrCreate(['name' => 'Основной цех'])->id, 100, 10, 5), $this->row($other->id, 20, 1, 1)];
        $this->postJson($url, $this->input('2026-10-01', $rows))->assertOk();
        $old = DataEntryReport::query()->sole();
        $service = app(DataEntryService::class);
        $this->assertSame($old->id, $service->context($user, ['date' => '2026-11-05'])['reports'][$assignment->id]->id);
        $response = $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-11-05']))->assertOk()->assertSee('Действуют данные от 01.10.2026');
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame('0', $xpath->query('//input[@name="entries['.$assignment->id.'][version]"]')->item(0)->getAttribute('value'));
        $config = json_decode($xpath->query('//*[@data-entry-rows]')->item(0)->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(2, $config['rows']);
        $this->assertEmpty($config['rows'][0]['_row_id'] ?? null);
        $this->assertDatabaseCount('data_entry_reports', 1);
        $rows[0]['total'] = 110;
        $this->postJson($url, $this->input('2026-11-05', $rows))->assertOk();
        $this->assertDatabaseCount('data_entry_reports', 2);
        $this->assertDatabaseHas('entry_equipment_daily', ['report_id' => $old->id, 'nomen_division_id' => NomenDivision::query()->where('name', 'Основной цех')->sole()->id, 'total' => 100]);
        $this->assertSame('2026-11-05', $service->context($user, ['date' => '2026-12-01'])['reports'][$assignment->id]->report_date->toDateString());
        $this->postJson($url, $this->input('2026-11-05', $rows))->assertUnprocessable()->assertJsonValidationErrors('version');

        $new = DataEntryReport::query()->whereDate('report_date', '2026-11-05')->sole();
        $rows = $service->payload($new)['rows']['equipment'];
        [$rows[0]['nomen_division_id'], $rows[1]['nomen_division_id']] = [$rows[1]['nomen_division_id'], $rows[0]['nomen_division_id']];
        $this->postJson($url, $this->input('2026-11-05', $rows, 1))->assertOk();
        // Replacing a removed row with a new row for the same division must not violate uniqueness.
        unset($rows[0]['_row_id']);
        $this->postJson($url, $this->input('2026-11-05', $rows, 2))->assertOk();
        $this->assertSame(2, EquipmentDailyState::query()->where('report_id', $new->id)->count());
        $this->postJson($url, $this->input('2026-11-05', [$rows[0], $rows[0]], 3))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.equipment.1');
        $this->postJson($url, $this->input('2026-11-06', [$this->row(999999, 1, 0, 0)]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.equipment.0.nomen_division_id');
        $foreign = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $this->postJson(route('moonshine.data-entry.save', $foreign), $this->input('2026-11-05', []))->assertForbidden();
    }

    public function test_duplicate_workshop_reports_and_unmapped_history_are_not_compared(): void
    {
        $source = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $nomen = NomenDivision::query()->create(['name' => 'Номенклатурный цех']);
        $report = $this->reference($source, '2026-10-01', [$this->row($nomen->id, 10, 1, 2)]);
        EquipmentDailyState::query()->create(['report_id' => $report->id, 'position' => 1, 'total' => 100]);
        $this->daily($nomen->id, '2026-10-05', 10, 1, 2);
        $this->daily($nomen->id, '2026-10-05', 99, 1, 2);
        $service = app(EquipmentStatisticsService::class);
        $summary = $service->summary($service->filters(['date' => '2026-10-05', 'source_id' => $source->id]));
        $this->assertSame(0, $summary['compared']);
        $this->assertSame(1, $summary['unmapped']);
        $this->assertSame('Несколько отчётов 10.2 — уточните подразделение', $summary['rows'][0]['local_status']);
        $this->assertNull($summary['rows'][0]['delta']['total']);
    }

    private function input(string $date, array $rows, int $version = 0): array
    {
        return ['report_date' => $date, 'version' => $version, 'intent' => 'completed', 'payload_complete' => 1, 'rows' => ['equipment' => $rows]];
    }

    private function row(int $divisionId, int $total, int $planned, int $unplanned): array
    {
        return ['nomen_division_id' => $divisionId, 'total' => $total, 'planned_repair' => $planned, 'unplanned_repair' => $unplanned];
    }

    private function reference(DataEntryAssignment $assignment, string $date, array $rows, string $status = 'completed'): DataEntryReport
    {
        $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id, 'report_date' => $date, 'status' => $status]);
        foreach ($rows as $position => $row) {
            EquipmentDailyState::query()->create(['report_id' => $report->id, 'position' => $position, ...$row]);
        }

        return $report;
    }

    private function daily(int $divisionId, string $date, int $total, int $repair, int $idle, string $status = 'completed'): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily_division']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id, 'report_date' => $date, 'status' => $status]);
        EquipmentDivisionState::query()->create(['report_id' => $report->id, 'nomen_division_id' => $divisionId, 'total' => $total, 'repair' => $repair, 'idle' => $idle]);
    }
}
