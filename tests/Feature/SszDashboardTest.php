<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class SszDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_grants_control_the_page_overview_poll_and_source_rows(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $division = DataEntryAssignment::factory()->create()->division;
        $user = MoonshineUser::factory()->create(['division_id' => $division->id,
            'moonshine_user_role_id' => MoonshineUserRoleFactory::new()->create()->id]);
        $page = route('dashboard.ssz');
        $record = route('dashboard.ssz.record', ['id' => 'unknown']);
        $this->get($page)->assertRedirect();
        $this->actingAs($user, 'moonshine')->get($page)->assertRedirect(route('dashboard.overview'));
        $this->getJson($record)->assertForbidden();
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('ssz', null)->where('sszUrl', null));
        $this->put(route('moonshine.dashboard.grants'), ['division_id' => $division->id, 'section' => 'ssz', 'ssz' => 1])->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), ['division_id' => $division->id, 'section' => 'ssz', 'ssz' => 1])->assertRedirect();
        $this->actingAs($user, 'moonshine')->get($page)->assertInertia(fn (Page $p) => $p->component('Ssz', false)
            ->where('ssz.totals.plan', null)->has('ssz.records', 0)->missing('fans')->where('attendanceUrl', null)->where('safetyUrl', null));
        $this->getJson($record)->assertNotFound();
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('ssz', true)->json('token');
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), ['division_id' => $division->id, 'section' => 'ssz', 'ssz' => 0])->assertRedirect();
        $poll = $this->actingAs($user, 'moonshine')->getJson(route('dashboard.changes'))->assertJsonPath('ssz', false);
        $this->assertNotSame($token, $poll->json('token'));
        $this->get($page)->assertRedirect(route('dashboard.overview'));
        $this->getJson($record)->assertForbidden();
    }

    public function test_archive_matches_source_totals_filters_and_separate_historical_period(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        DB::table('ssz_rows')->insert(['id' => 'ssz:563:5', 'report_date' => '2026-10-13', 'unit' => '1', 'canonical_unit' => 'Цех 1',
            'is_total' => false, 'sheet' => '13.10', 'row_number' => 5, 'plan' => 15, 'fact' => 14,
            'source_row' => json_encode(['id' => 'ssz:563:5', 'plan' => 15, 'fact' => 14])]);
        $this->artisan('dashboard:import-ssz-archive')->assertSuccessful();
        $this->artisan('dashboard:import-ssz-archive')->assertSuccessful();
        $this->assertDatabaseCount('ssz_rows', 2686);
        $this->assertDatabaseHas('ssz_rows', ['id' => 'ssz:563:5', 'superseded' => true]);
        $this->assertDatabaseHas('ssz_rows', ['id' => 'ssz:398:15', 'canonical_unit' => 'Участок 27', 'plan' => 1, 'fact' => 1]);
        $this->getJson(route('dashboard.ssz.record', ['id' => 'ssz:398:15']))->assertOk()->assertJsonPath('fact', 1);
        $this->getJson(route('dashboard.ssz.record', ['id' => 'ssz:563:5']))->assertOk()->assertJsonPath('fact', 14);
        $this->get(route('dashboard.ssz', ['unit' => 'Участок 27', 'period' => 'year']))->assertSessionHasErrors('unit');
        $this->get(route('dashboard.ssz', ['unit' => 'Цех 27', 'period' => 'year']))->assertSessionHasErrors('unit');
        $this->get('/')->assertInertia(fn (Page $p) => $p->missing('sszWorkshopUrl'));
        $this->get('/dashboard/ssz/workshop-18')->assertNotFound();
        $this->get(route('dashboard.ssz', ['from' => '2026-01-01', 'to' => '2026-11-20']))->assertInertia(fn (Page $p) => $p
            ->missing('unitNames.Участок 27')->missing('unitNames.Цех 27')
            ->has('source.files', 3)->where('source.to', '2026-11-20')->has('ssz.records', 2303)->has('ssz.days', 191)->has('ssz.summaries', 191)
            ->where('ssz.totals.plan', 78147)->where('ssz.totals.fact', 78104));
        $this->get(route('dashboard.ssz', ['from' => '2026-10-13', 'to' => '2026-10-13']))->assertInertia(fn (Page $p) => $p
            ->has('ssz.records', 12)->where('ssz.totals.plan', 468)->where('ssz.totals.fact', 468));
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-11-09', 'working' => true]);
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('sszDate', '2026-11-09')->where('ssz.totals.plan', 255)
            ->has('ssz.history', 0)->where('ssz.totals.fact', 255));
        $filters = ['from' => '2026-04-08', 'to' => '2026-04-08'];
        $url = fn (array $more = []): string => route('dashboard.ssz', [...$filters, ...$more]);
        $this->get($url())->assertInertia(fn (Page $p) => $p->where('ssz.totals.plan', 372)->where('ssz.totals.fact', 372)
            ->has('ssz.summaries', 1)->where('ssz.summaries.0.plan', 372)->where('ssz.summaries.0.fact', 372)
            ->has('ssz.cells', 12)->has('ssz.records', 12)->missing('fans'));
        $this->get($url(['unit' => 'Цех 1', 'category' => 'Изготовление']))->assertInertia(fn (Page $p) => $p
            ->where('ssz.totals.plan', 23)->where('ssz.totals.fact', 23)->has('ssz.records', 1)->has('ssz.summaries', 0)->missing('fans'));
        $this->getJson(route('dashboard.ssz.record', ['id' => 'ssz:507:15']))->assertOk()->assertJsonPath('sourcePercent.error', '#DIV/0!');
        $this->get($url(['category' => 'unknown']))->assertSessionHasErrors('category');
    }

    public function test_plan_and_fact_from_assigned_forms_meet_only_after_their_daily_reports_are_published(): void
    {
        // Recreate reports published with the former catalogue.
        config(['data_entry.forms' => config('data_entry.forms') + config('data_entry.archived_forms')]);
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-10']);
        DB::table('enterprise_calendar_days')->insert([['date' => '2026-11-10', 'working' => true], ['date' => '2026-11-11', 'working' => true]]);
        $plan = DataEntryAssignment::factory()->create(['form_key' => 'ssz_plan']);
        $fact = DataEntryAssignment::factory()->create(['form_key' => 'ssz_fact']);
        $fact->division->update(['name' => 'Цех № 18']);
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine')->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $day = '2026-11-10';
        $url = route('dashboard.ssz', ['from' => $day, 'to' => $day, 'unit' => 'Цех 18']);
        $base = ['report_date' => $day, 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1];
        $shop = ['target_division_id' => $fact->division_id, 'plan' => 10000, 'fan' => 3];
        $planUrl = route('moonshine.data-entry.save', $plan);
        $factUrl = route('moonshine.data-entry.save', $fact);
        $this->postJson($planUrl, [...$base, 'rows' => ['shops' => [[...$shop, 'plan' => 0]]]])->assertUnprocessable();
        $this->postJson($planUrl, [...$base, 'rows' => ['shops' => [$shop, $shop]]])->assertUnprocessable();
        $planId = $this->postJson($planUrl, [...$base, 'rows' => ['shops' => [$shop]]])->assertOk()->json('id');
        $this->postJson($factUrl, [...$base, 'values' => ['plan' => 123, 'fact' => 456]])->assertUnprocessable();
        $values = ['fact' => 9999, 'fan' => 0, 'correction' => -1, 'correction_reason' => 'Корректировка цеха'];
        $entry = app(DataEntryPage::class);
        $this->get($entry->entryUrl(['division_id' => $fact->division_id, 'date' => $day]))
            ->assertOk()->assertSee('План ПДО')->assertSee('План по категориям')->assertSee('10000');
        $this->get($url)->assertInertia(fn (Page $p) => $p->where('ssz.records.0.plan', 10000)->where('ssz.records.0.fact', null)->where('ssz.totals.plan', null));
        $this->postJson($factUrl, [...$base, 'values' => $values])->assertOk();
        $this->get($entry->entryUrl(['division_id' => $plan->division_id, 'date' => $day]))
            ->assertOk()->assertSee('Свод ПДО')->assertSee('9999');
        $this->get($url)->assertInertia(fn (Page $p) => $p->has('ssz.records', 1)->where('ssz.totals.plan', 10000)
            ->where('ssz.totals.fact', 9999)->where('ssz.records.0.sheet', 'Дневной отчёт'));
        $this->get($url.'&category='.rawurlencode('Вентилятор'))->assertInertia(fn (Page $p) => $p->where('ssz.totals.plan', 3)->where('ssz.totals.fact', 0));
        $record = DB::table('entry_ssz_plans')->whereNotNull('form_version_id')->value('id');
        $this->getJson(route('dashboard.ssz.record', ['id' => "daily:$day:$fact->division_id:$record"]))->assertOk()->assertJsonPath('correctionReason', 'Корректировка цеха');
        $this->postJson($factUrl, [...$base, 'version' => 1, 'values' => [...$values, 'fact' => 10000]])->assertOk();
        $this->get($url)->assertInertia(fn (Page $p) => $p->has('ssz.records', 1)->where('ssz.totals.fact', 10000));
    }

    public function test_aliases_zero_and_partial_pairs_keep_their_meaning(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $rows = [
            ['a', '2026-05-01', 'ЗМЗ', 10, null], ['b', '2026-05-01', 'змз', null, 0],
            ['c', '2026-05-02', 'ЗМЗ', 10, null],
            ['d', '2026-05-03', 'ЗМЗ', 10, 9], ['e', '2026-05-03', 'змз', 10, 8],
            ['f', '2026-05-04', 'ЗМЗ', 0, 0], ['g', '2026-05-05', 'ЗМЗ', null, null],
        ];
        foreach ($rows as [$id, $date, $unit, $plan, $fact]) {
            DB::table('ssz_rows')->insert(['id' => $id, 'report_date' => $date, 'unit' => $unit, 'canonical_unit' => 'ЗМЗ',
                'is_total' => false, 'plan' => $plan, 'fact' => $fact, 'sheet' => $date, 'row_number' => 1,
                'source_row' => json_encode(['note' => '', 'correctionReason' => ''])]);
        }
        $this->get(route('dashboard.ssz', ['from' => '2026-05-01', 'to' => '2026-05-05']))->assertInertia(fn (Page $p) => $p
            ->has('ssz.records', 7)->has('ssz.cells', 4)->has('ssz.units', 1)
            ->where('ssz.days.0.fact', 0)->where('ssz.days.0.plan', 10)->where('ssz.days.1.fact', null)
            ->where('ssz.cells.2.conflict', true)->where('ssz.days.3.plan', 0)->where('ssz.totals.plan', null)->where('ssz.totals.invalid', 2));
    }
}
