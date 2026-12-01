<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class AttentionDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_both_views_apply_section_grants_before_selecting_the_latest_three_records(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-01 10:00 Europe/Moscow'));
        $division = DataEntryAssignment::factory()->create()->division;
        $user = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $period = ['from' => '2026-11-03', 'to' => '2026-11-03'];
        $home = route('dashboard.overview', $period);
        $journal = route('dashboard.deviations', $period);
        $this->actingAs($user, 'moonshine')->get($home)->assertInertia(fn (Page $p) => $p->where('attention', null));
        $this->get($journal)->assertRedirect(route('dashboard.overview'));
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'quality']);
        $this->get($home)->assertInertia(fn (Page $p) => $p->has('attention.rows', 3)
            ->has('attention.sources', 1)->has('attention.sources.quality')->where('attention.journalUrl', $journal));
        $rows = $this->get($journal)->assertInertia(fn (Page $p) => $p->component('Deviations', false)
            ->has('rows', 4))->inertiaProps('rows');
        $this->assertSame(['quality'], array_values(array_unique(array_column($rows, 'kind'))));
        $this->get(route('dashboard.overview', ['from' => '2026-11-01', 'to' => '2026-11-01']))
            ->assertInertia(fn (Page $p) => $p->has('attention.rows', 0));
    }

    public function test_open_tasks_carry_over_closed_tasks_stay_in_the_journal_and_future_tasks_are_hidden(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-01 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $date = '2026-11-26';
        $closed = EmergencyTask::factory()->create(['initial_state' => 'Выполнено']);
        $late = EmergencyTask::factory()->create(['issue_date' => '2026-11-25', 'due_date' => '2026-11-25']);
        $due = EmergencyTask::factory()->create(['issue_date' => '2026-11-25', 'due_date' => $date]);
        $future = EmergencyTask::factory()->create(['issue_date' => '2026-11-27']);
        $period = ['from' => $date, 'to' => $date];
        $rows = collect($this->get(route('dashboard.deviations', $period))->inertiaProps('rows'));
        $tasks = $rows->where('kind', 'emergency')->keyBy('id');
        $this->assertSame('Закрыто', $tasks[$closed->id]['status']);
        $this->assertSame('Просрочено', $tasks[$late->id]['status']);
        $this->assertSame('Открыто', $tasks[$due->id]['status']);
        $this->assertFalse($tasks->has($future->id));
        $this->assertTrue($rows->contains('kind', 'safety'));
        $expected = $rows->where('status', '!=', 'Закрыто')->take(3)->pluck('id')->values()->all();
        $this->assertSame($expected, array_column($this->get(route('dashboard.overview', $period))->inertiaProps('attention.rows'), 'id'));
    }

    public function test_ssz_notes_are_grouped_by_date_and_unit_and_keep_their_source_rows(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-01 10:00 Europe/Moscow'));
        $division = DataEntryAssignment::factory()->create()->division;
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'ssz']);
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine');
        foreach ([['Замена', '', false], ['', 'Перенос', false], ['', '', false], ['Старая строка', '', true]] as $i => [$note, $reason, $superseded]) {
            DB::table('ssz_rows')->insert(['id' => "test-$i", 'report_date' => '2026-11-26', 'unit' => 'Цех 1', 'canonical_unit' => 'Цех 1',
                'is_total' => false, 'superseded' => $superseded, 'plan' => 10, 'fact' => 5, 'sheet' => '26', 'row_number' => $i + 1,
                'source_row' => json_encode(['note' => $note, 'correctionReason' => $reason])]);
        }
        $this->get(route('dashboard.overview', ['from' => '2026-11-26', 'to' => '2026-11-26']))
            ->assertInertia(fn (Page $p) => $p->has('attention.rows', 1)->where('attention.rows.0.kind', 'ssz')
                ->where('attention.rows.0.problem', 'Замена · Перенос')->has('attention.rows.0.records', 2));
    }
}
