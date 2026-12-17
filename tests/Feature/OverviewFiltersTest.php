<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use Carbon\CarbonImmutable;
use Database\Seeders\EmergencyTaskSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OverviewFiltersTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_presets_use_moscow_dates_and_the_enterprise_calendar(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 00:15 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-01-01']);
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-12-30', 'working' => true]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        foreach (['today' => ['2026-12-30', '2026-12-30'], 'week' => ['2026-12-29', '2027-01-04'],
            'month' => ['2027-01-01', '2027-01-04'], 'quarter' => ['2027-01-01', '2027-01-04'],
            'year' => ['2027-01-01', '2027-01-04']] as $period => [$from, $to]) {
            $this->get(route('dashboard.overview', ['period' => $period]))->assertInertia(fn (Page $p) => $p
                ->component('Overview', false)->where('period', $period)->where('from', $from)->where('to', $to));
        }
        $this->get(route('dashboard.overview'))->assertInertia(fn (Page $p) => $p->where('period', 'today')
            ->where('from', '2026-12-30')->where('reportDate', '2026-12-30')->where('today', '2027-01-04'));
    }

    public function test_historical_ranges_filter_quality_emergency_and_safety_timeline_without_replacing_current_safety_days(): void
    {
        $this->withoutVite();
        $this->seed(EmergencyTaskSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00 Europe/Moscow'));
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-11-27', 'working' => true]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = fn (string $from, string $to): string => route('dashboard.overview', compact('from', 'to'));
        $currentDays = $this->get(route('dashboard.overview'))->inertiaProps('safety.days');

        $this->get(route('dashboard.overview', ['period' => 'year']))->assertInertia(fn (Page $p) => $p
            ->where('qualityCount', 32)->where('emergency.count', 9)->where('safety.days', $currentDays)
            ->where('qualityDays.0.date', '2026-02-13')->where('qualityDays.0.count', 3));
        $this->get($url('2026-11-03', '2026-11-03'))->assertInertia(fn (Page $p) => $p
            ->where('qualityCount', 4)->has('qualityDays', 1)->where('qualityDays.0.count', 4)->where('emergency.count', 0));
        $this->get($url('2026-11-01', '2026-11-01'))->assertInertia(fn (Page $p) => $p
            ->where('qualityCount', null)->has('qualityDays', 0)->where('totals', null)->where('ssz.totals.plan', null));
        $this->get($url('2025-12-05', '2025-12-05'))->assertInertia(fn (Page $p) => $p
            ->has('safety.timeline', 1)->where('safety.days', $currentDays)->where('safety.lastDate', '2025-12-05'));
    }

    public function test_ssz_totals_follow_the_whole_selected_range_and_history_stays_separate(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        foreach ([['first', '2026-11-26', 100, 90], ['second', '2026-11-27', 200, 210]] as [$id, $date, $plan, $fact]) {
            DB::table('ssz_rows')->insert(['id' => $id, 'report_date' => $date, 'unit' => 'Цех 1', 'canonical_unit' => 'Цех 1',
                'is_total' => false, 'plan' => $plan, 'fact' => $fact, 'sheet' => $date, 'row_number' => 1,
                'source_row' => json_encode(['note' => '', 'correctionReason' => ''])]);
        }

        $this->get(route('dashboard.overview', ['from' => '2026-11-26', 'to' => '2026-11-27']))
            ->assertInertia(fn (Page $p) => $p->where('ssz.totals.plan', 300)->where('ssz.totals.fact', 300)->has('ssz.history', 0));
        $this->get(route('dashboard.overview', ['from' => '2026-11-27', 'to' => '2026-11-27']))
            ->assertInertia(fn (Page $p) => $p->where('ssz.totals.plan', 200)->where('ssz.totals.fact', 210));
        $this->get(route('dashboard.overview', ['from' => '2026-11-28', 'to' => '2026-11-28']))
            ->assertInertia(fn (Page $p) => $p->where('ssz.totals.plan', null)->has('ssz.history', 2));
        $this->get(route('dashboard.overview', ['from' => '2026-11-25', 'to' => '2026-11-25']))
            ->assertInertia(fn (Page $p) => $p->where('ssz.totals.plan', null)->has('ssz.history', 0));
    }

    public function test_attendance_card_ignores_selector_totals_and_opens_the_selected_period(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $year = ['period' => 'year'];
        $day = ['from' => '2026-11-10', 'to' => '2026-11-10'];

        $this->get(route('dashboard.overview', $year))->assertInertia(fn (Page $p) => $p

            ->where('totals', null)->where('attendanceDetailUrl', route('dashboard.attendance', $year)));
        $this->get(route('dashboard.overview', $day))->assertInertia(fn (Page $p) => $p

            ->where('attendanceDetailUrl', route('dashboard.attendance', $day)));
        $this->get(route('dashboard.overview'))->assertInertia(fn (Page $p) => $p
            ->missing('attendanceHistory')->where('attendanceDetailUrl', route('dashboard.attendance', ['period' => 'today'])));
        $this->get(route('dashboard.overview', ['period' => 'today']))->assertInertia(fn (Page $p) => $p
            ->missing('attendanceHistory')->where('attendanceDetailUrl', route('dashboard.attendance', ['period' => 'today'])));
    }

    public function test_attendance_range_sums_only_published_reports_and_keeps_draft_corrections_hidden(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-26']);
        DB::table('enterprise_calendar_days')->insert([
            ['date' => '2026-11-26', 'working' => true], ['date' => '2026-11-27', 'working' => true],
            ['date' => '2026-11-28', 'working' => false], ['date' => '2026-11-29', 'working' => false], ['date' => '2026-11-30', 'working' => true],
        ]);
        $assignment = DataEntryAssignment::factory()->create();
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => $assignment->division_id]), 'moonshine');
        foreach ([['2026-11-26', 10, 8], ['2026-11-27', 20, 19]] as [$date, $plan, $actual]) {
            $this->travelTo(CarbonImmutable::parse($date.' 12:00 Europe/Moscow'));
            $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
            $base = ['report_date' => $date, 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1];
            $values = ['plan' => $plan, 'actual' => $actual, 'absent' => $plan - $actual, 'unexcused' => 0];
            $id = $this->postJson(route('moonshine.data-entry.save', $assignment), [...$base, 'values' => $values])->assertOk()->json('id');
        }
        $this->postJson(route('moonshine.data-entry.save', $assignment), [...$base, 'version' => 1, 'intent' => 'draft',
            'values' => [...$values, 'actual' => 20, 'absent' => 0]])->assertOk();

        $this->get(route('dashboard.overview', ['from' => '2026-11-26', 'to' => '2026-11-27']))
            ->assertInertia(fn (Page $p) => $p->where('totals.plan', 30)->where('totals.actual', 27)->where('represented', 2));
        $this->get(route('dashboard.overview', ['from' => '2026-11-26', 'to' => '2026-11-26']))
            ->assertInertia(fn (Page $p) => $p->where('totals.plan', 10)->where('totals.actual', 8)->where('represented', 1));
        $this->get(route('dashboard.overview', ['period' => 'year']))->assertInertia(fn (Page $p) => $p
            ->where('totals.plan', 30)->where('totals.actual', 27)->missing('attendanceHistory'));

        $this->travelTo(CarbonImmutable::parse('2026-11-30 00:15 Europe/Moscow'));
        $this->get(route('dashboard.overview', ['period' => 'today']))->assertInertia(fn (Page $p) => $p
            ->where('today', '2026-11-30')->where('reportDate', '2026-11-27')->where('totals.plan', 20)->where('totals.actual', 19));
    }

    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([true, true])]
    #[TestWith([false, false])]
    public function test_attendance_day_uses_the_working_date_even_when_closure_has_no_launch_date(bool $previousPublished, bool $currentPublished): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-12-15']);
        DB::table('enterprise_calendar_days')->insert([
            ['date' => '2026-12-15', 'working' => true],
            ['date' => '2026-12-16', 'working' => true],
            ['date' => '2026-12-17', 'working' => true],
        ]);
        $assignment = DataEntryAssignment::factory()->create();
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => $assignment->division_id]), 'moonshine');

        foreach ([['2026-12-15', $previousPublished, 0], ['2026-12-16', $currentPublished, 9]] as [$date, $published, $actual]) {
            $this->travelTo(CarbonImmutable::parse($date.' 12:00 Europe/Moscow'));
            $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
            $this->postJson(route('moonshine.data-entry.save', $assignment), [
                'report_date' => $date, 'version' => 0, 'intent' => $published ? 'completed' : 'draft', 'payload_complete' => 1,
                'values' => ['plan' => 10, 'actual' => $actual, 'absent' => 10 - $actual, 'unexcused' => 0],
            ])->assertOk();
        }
        config(['data_entry.launch_date' => null]);

        $day = ['period' => 'today'];
        $expectedTotals = $previousPublished ? ['plan' => 10, 'actual' => 0] : null;
        $this->get(route('dashboard.overview', $day))->assertInertia(fn (Page $p) => $p
            ->where('today', '2026-12-16')->where('from', '2026-12-15')->where('to', '2026-12-15')->where('reportDate', '2026-12-15')
            ->where('totals', $expectedTotals)->where('attendanceDetailUrl', route('dashboard.attendance', $day)));
        $this->get(route('dashboard.attendance', $day))->assertInertia(fn (Page $p) => $p->where('totals', $expectedTotals));

        $rangeTotals = $previousPublished || $currentPublished
            ? ['plan' => 10 * ((int) $previousPublished + (int) $currentPublished), 'actual' => $currentPublished ? 9 : 0]
            : null;
        foreach ([['period' => 'week'], ['period' => 'month'], ['period' => 'custom', 'from' => '2026-12-15', 'to' => '2026-12-16']] as $query) {
            $this->get(route('dashboard.overview', $query))->assertInertia(fn (Page $p) => $p
                ->where('reportDate', '2026-12-16')->where('totals', $rangeTotals));
        }
    }

    public function test_range_validation_and_section_grants_apply_to_overview_requests(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00 Europe/Moscow'));
        $this->get(route('dashboard.overview', ['period' => 'year']))->assertRedirect();
        $division = DataEntryAssignment::factory()->create()->division;
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        DB::table('dashboard_section_grants')->insert([
            ['division_id' => $division->id, 'section' => 'quality'],
            ['division_id' => $division->id, 'section' => 'safety'],
        ]);
        $this->actingAs($viewer, 'moonshine')->get(route('dashboard.overview', ['period' => 'year']))
            ->assertInertia(fn (Page $p) => $p->where('qualityCount', 32)->where('totals', null)->missing('attendanceHistory')->where('attendanceDetailUrl', null)
                ->where('ssz', null)->has('safety')->where('emergency', null)->where('attention', null));
        DB::table('dashboard_section_grants')->where('division_id', $division->id)->delete();
        $this->get(route('dashboard.overview', ['period' => 'year']))->assertInertia(fn (Page $p) => $p
            ->where('qualityCount', null)->has('qualityDays', 0)->where('qualityUrl', null)->where('safety', null));
        $url = fn (array $filters): string => route('dashboard.overview', $filters);
        $this->get($url(['period' => 'invalid']))->assertSessionHasErrors('period');
        $this->get($url(['period' => 'custom']))->assertSessionHasErrors('from');
        $this->get($url(['from' => '2026-11-03']))->assertSessionHasErrors('to');
        $this->get($url(['from' => '2026-11-03', 'to' => '2026-11-02']))
            ->assertSessionHasErrors(['to' => 'Дата окончания не может быть раньше даты начала.']);
        $this->get($url(['from' => '2026-01-01', 'to' => '2026-12-01']))
            ->assertSessionHasErrors(['to' => 'Конец периода не может быть позже текущей даты.']);
        $this->get($url(['from' => '2025-11-30', 'to' => '2026-11-30']))
            ->assertSessionHasErrors(['to' => 'Выберите период до одного календарного года.']);
        $this->get($url(['from' => '2025-12-01', 'to' => '2026-11-30']))
            ->assertInertia(fn (Page $p) => $p->where('from', '2025-12-01')->where('to', '2026-11-30'));
    }
}
