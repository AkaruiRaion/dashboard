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

    public function test_all_four_grants_are_required_for_preview_journal_and_evidence(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-01 10:00 Europe/Moscow'));
        $division = DataEntryAssignment::factory()->create()->division;
        $user = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $period = ['from' => '2026-11-03', 'to' => '2026-11-03'];
        $home = route('dashboard.overview', $period);
        $journal = route('dashboard.deviations', $period);
        $changes = route('dashboard.changes');
        $sections = ['attention', ...MoonshineUser::ATTENTION_SOURCES];
        $this->actingAs($user, 'moonshine');
        $noAccessToken = $this->getJson($changes)->assertJsonPath('attention', false)->json('token');
        $grant = fn (string $section): array => ['division_id' => $division->id, 'section' => $section];
        DB::table('dashboard_section_grants')->insert($grant('attention'));
        $this->getJson($changes)->assertJsonPath('token', $noAccessToken);
        DB::table('dashboard_section_grants')->insert(array_map($grant, MoonshineUser::ATTENTION_SOURCES));
        $token = $this->getJson($changes)->assertJsonPath('attention', true)->json('token');
        $this->get($home)->assertInertia(fn (Page $p) => $p->has('attention.rows', 3)
            ->has('attention.sources', 3)->missing('attention.sources.safety')->where('attention.journalUrl', $journal)
            ->where('refreshToken', $token));
        $rows = $this->get($journal)->assertInertia(fn (Page $p) => $p->component('Deviations', false)
            ->has('rows')->where('refreshToken', $token))->inertiaProps('rows');
        $id = collect($rows)->firstWhere('kind', 'quality')['id'];
        $detail = route('dashboard.deviations.record', ['kind' => 'quality', 'id' => $id]);
        $this->getJson($detail)->assertOk()->assertJsonPath('id', $id);
        foreach ($sections as $section) {
            DB::table('dashboard_section_grants')->where($grant($section))->delete();
            $this->get($home)->assertInertia(fn (Page $p) => $p->where('attention', null));
            $this->get($journal)->assertRedirect(route('dashboard.overview'));
            $this->getJson($detail)->assertForbidden();
            $this->assertNotSame($token, $this->getJson($changes)->assertJsonPath('attention', false)->json('token'));
            if ($section === 'attention') {
                $this->getJson(route('dashboard.quality.record', $id))->assertOk();
            }
            DB::table('dashboard_section_grants')->insert($grant($section));
        }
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
        $open = EmergencyTask::factory()->create(['issue_date' => $date, 'due_date' => null]);
        $lateOnDate = EmergencyTask::factory()->create(['issue_date' => $date, 'due_date' => '2026-11-25']);
        $quality = DB::table('quality_act_records')->insertGetId([
            'source_key' => 'quality:attention:test', 'source_file' => 'Архив.xls', 'sheet' => 'P', 'source_row' => 1,
            'act_date' => $date, 'act_number' => '298', 'unit' => '18', 'part' => 'ПП-2',
        ]);
        $period = ['from' => $date, 'to' => $date];
        $rows = collect($this->get(route('dashboard.deviations', $period))->inertiaProps('rows'));
        $tasks = $rows->where('kind', 'emergency')->keyBy('id');
        $this->assertSame('Закрыто', $tasks[$closed->id]['status']);
        $this->assertSame('Просрочено', $tasks[$late->id]['status']);
        $this->assertSame('Открыто', $tasks[$due->id]['status']);
        $this->assertSame('Открыто', $tasks[$open->id]['status']);
        $this->assertNull($tasks[$open->id]['due']);
        $this->assertFalse($tasks->has($future->id));
        $this->assertFalse($rows->contains('kind', 'safety'));
        $preview = collect($this->get(route('dashboard.overview', $period))->inertiaProps('attention.rows'));
        $this->assertSame([['emergency', $lateOnDate->id], ['emergency', $open->id], ['quality', $quality]],
            $preview->map(fn (array $row): array => [$row['kind'], $row['id']])->all());
        $this->assertSame($rows->where('status', '!=', 'Закрыто')->take(3)->values()->all(), $preview->all());
    }

    public function test_each_current_ssz_row_with_a_note_or_reason_has_its_own_evidence(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-01 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        foreach ([['Замена', 'Другой текст', false, 10], ['', 'Перенос', false, 5], [' ', '', false, 5], ['Старая строка', '', true, 5]] as $i => [$note, $reason, $superseded, $fact]) {
            DB::table('ssz_rows')->insert(['id' => "test-$i", 'report_date' => '2026-11-26', 'unit' => 'Цех 1', 'canonical_unit' => 'Цех 1',
                'is_total' => false, 'superseded' => $superseded, 'plan' => 10, 'fact' => $fact, 'sheet' => '26', 'row_number' => $i + 1,
                'source_row' => json_encode(['note' => $note, 'correctionReason' => $reason])]);
        }
        $period = ['from' => '2026-11-26', 'to' => '2026-11-26'];
        $rows = collect($this->get(route('dashboard.deviations', $period))->inertiaProps('rows'))->where('kind', 'ssz');
        $this->assertSame(['test-0' => 'Замена', 'test-1' => 'Перенос'], $rows->pluck('problem', 'id')->all());
        $preview = collect($this->get(route('dashboard.overview', $period))->inertiaProps('attention.rows'));
        $this->assertSame($rows->pluck('id')->all(), $preview->where('kind', 'ssz')->pluck('id')->all());
        $this->getJson(route('dashboard.deviations.record', ['kind' => 'ssz', 'id' => 'test-1']))->assertOk()
            ->assertJsonPath('correctionReason', 'Перенос');
    }
}
