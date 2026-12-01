<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\AttendanceEntryStatisticsPage;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\EquipmentStatisticsPage;
use App\MoonShine\Pages\QualityStatisticsPage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class DashboardPublicationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_attendance_filters_can_select_historical_dates_and_normalize_department_names(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-30']);
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-11-27', 'working' => true]);
        $assignment = DataEntryAssignment::factory()->create();
        $assignment->division->update(['name' => 'Цех № 18']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->get(route('dashboard.attendance'))->assertInertia(fn (Page $page) => $page
            ->where('period', 'year')->where('from', '2026-01-01')->where('to', '2026-11-30'));
        $this->get(route('dashboard.attendance', ['period' => 'today']))->assertInertia(fn (Page $page) => $page
            ->where('from', '2026-11-27')->where('to', '2026-11-27')->where('totals', null));
        $this->get(route('dashboard.attendance', ['from' => '2026-09-01', 'to' => '2026-09-30', 'division' => $assignment->division_id]))
            ->assertInertia(fn (Page $page) => $page->where('archiveDivision', 'Цех 18')->where('from', '2026-09-01')->where('to', '2026-09-30'));
    }

    public function test_only_the_completed_daily_publication_is_visible_after_draft_corrections(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-06']);
        DB::table('enterprise_calendar_days')->insert([
            ['date' => '2026-11-06', 'working' => true],
            ['date' => '2026-11-09', 'working' => true],
        ]);
        $assignment = DataEntryAssignment::factory()->create();
        $user = MoonshineUser::factory()->create(['division_id' => $assignment->division_id]);
        $this->actingAs($user, 'moonshine')->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $request = ['report_date' => '2026-11-06', 'payload_complete' => 1, 'intent' => 'draft', 'version' => 0,
            'values' => ['plan' => 10, 'actual' => 8, 'absent' => 2, 'unexcused' => 1]];
        $save = route('moonshine.data-entry.save', $assignment);
        $id = $this->postJson($save, $request)->assertOk()->json('id');
        $this->get(app(DataEntryPage::class)->entryUrl(['division_id' => $assignment->division_id, 'date' => '2026-11-06']))
            ->assertOk()->assertSee('Подтвердить все формы и завершить отчёт')
            ->assertSee('name="forms['.$assignment->id.']"', false)->assertSee('value="'.$id.':1"', false);
        $url = route('dashboard.attendance', ['from' => '2026-11-06', 'to' => '2026-11-06']);
        $this->get($url)->assertInertia(fn (Page $page) => $page->component('Attendance', false)->where('totals', null));
        $publish = ['report_date' => '2026-11-06', 'division_id' => $assignment->division_id, 'forms' => [$assignment->id => "$id:1"]];
        $this->postJson(route('moonshine.data-entry.publish'), $publish)->assertOk();
        $this->postJson(route('moonshine.data-entry.publish'), $publish)->assertOk();
        $this->assertDatabaseCount('daily_report_versions', 1);
        $request['version'] = 1;
        $request['values']['actual'] = 9;
        $request['values']['absent'] = 1;
        $this->postJson($save, $request)->assertOk();
        $this->postJson(route('moonshine.data-entry.publish'), $publish)->assertUnprocessable();
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('totals.actual', 8)->where('expected', 1));
        $publish['forms'][$assignment->id] = "$id:2";
        $this->postJson(route('moonshine.data-entry.publish'), $publish)->assertOk();
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('totals.actual', 9)->has('rows', 1));
        $this->assertDatabaseCount('form_versions', 2);

        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => CarbonImmutable::parse('2026-11-09 09:00 Europe/Moscow')->timestamp])
            ->postJson(route('moonshine.data-entry.publish'), $publish)->assertUnprocessable()->assertJsonValidationErrors('report_date');
    }

    public function test_another_required_form_blocks_the_entire_publication_until_it_is_ready(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-09 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-09']);
        DB::table('enterprise_calendar_days')->insert([
            ['date' => '2026-11-09', 'working' => true], ['date' => '2026-11-10', 'working' => true],
        ]);
        $attendance = DataEntryAssignment::factory()->create();
        $user = MoonshineUser::factory()->create(['division_id' => $attendance->division_id]);
        $this->actingAs($user, 'moonshine')->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $draft = ['report_date' => '2026-11-09', 'version' => 0, 'intent' => 'draft', 'payload_complete' => 1];
        $id = $this->postJson(route('moonshine.data-entry.save', $attendance), [
            ...$draft, 'values' => ['plan' => 1, 'actual' => 0, 'absent' => 1, 'unexcused' => 0],
        ])->assertOk()->json('id');
        DataEntryAssignment::factory()->create(['division_id' => $attendance->division_id, 'form_key' => 'injury_free_days']);
        $second = DataEntryAssignment::factory()->create(['division_id' => $attendance->division_id, 'form_key' => 'safety_events']);
        $submission = ['report_date' => '2026-11-09', 'division_id' => $attendance->division_id, 'forms' => [$attendance->id => "$id:1"]];
        $this->postJson(route('moonshine.data-entry.publish'), $submission)->assertUnprocessable();
        $this->assertDatabaseCount('form_versions', 0);
        $this->assertDatabaseCount('daily_report_versions', 0);
        $secondId = $this->postJson(route('moonshine.data-entry.save', $second), [...$draft, 'rows' => ['events' => [[
            'event_number' => 'Ж-15', 'event_date' => '2026-11-09', 'description' => 'Событие цеха',
        ]]]])->assertOk()->json('id');
        $submission['forms'][$second->id] = "$secondId:1";
        $this->postJson(route('moonshine.data-entry.publish'), $submission)->assertOk();
        $this->assertDatabaseCount('published_report_forms', 2);
        $this->assertDatabaseHas('entry_safety_events', ['report_id' => null, 'event_number' => 'Ж-15']);
    }

    public function test_calendar_records_explicit_working_days_once_per_year_and_only_admin_can_fill_it(): void
    {
        $url = route('moonshine.dashboard.calendar');
        $input = ['year' => 2028, 'working_dates' => '2028-02-29 2028-03-04'];
        $admin = MoonshineUser::factory()->create();
        $role = MoonshineUserRoleFactory::new()->create();
        $user = MoonshineUser::factory()->create(['moonshine_user_role_id' => $role->id]);
        $this->actingAs($user, 'moonshine')->post($url, $input)->assertForbidden();
        $this->actingAs($admin, 'moonshine')->postJson($url, [...$input, 'working_dates' => '2028-02-30'])
            ->assertUnprocessable()->assertJsonValidationErrors('working_dates');
        $this->post($url, $input)->assertRedirect();
        $this->assertDatabaseCount('enterprise_calendar_days', 366);
        $this->assertDatabaseHas('enterprise_calendar_days', ['date' => '2028-03-04', 'working' => true]);
        $this->assertDatabaseHas('enterprise_calendar_days', ['date' => '2028-03-03', 'working' => false]);
        $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('year');
    }

    public function test_archive_import_is_repeatable_and_attendance_only_exposes_its_own_facts(): void
    {
        $this->artisan('dashboard:import-selector-archive')->assertSuccessful();
        $this->artisan('dashboard:import-selector-archive')->assertSuccessful();
        $this->assertDatabaseCount('selector_reports', 755);
        $this->assertDatabaseCount('selector_facts', 1046);
        $response = $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->getJson(route('dashboard.attendance.archive'))->assertOk()
            ->assertJsonCount(15, 'meetings')->assertJsonCount(322, 'facts');
        $facts = collect($response->json('facts'));
        $this->assertCount(314, $facts->where('safe', true));
        $this->assertSame(['Явочная численность'], $facts->pluck('topic')->unique()->values()->all());
        $uncertain = $facts->firstWhere('fact_id', 'fact:2026-09-01:020:001');
        $this->assertTrue($uncertain['safe']);
        $this->assertContains('attendance_arithmetic_conflict', $uncertain['quality_flags']);
        $this->assertNotEmpty($uncertain['source_text']);
        $newUncertain = $facts->firstWhere('fact_id', 'fact:2026-10-27:028:001');
        $this->assertFalse($newUncertain['safe']);
        $shop = $facts->firstWhere('report_division', 'Цех 18');
        $this->assertSame('Цех № 18 — Цех сборочный', $shop['unit_title']);
        $this->assertArrayHasKey('report_role', $shop);
        $this->assertSame('04:22', $facts->firstWhere('fact_id', 'fact:2026-10-30:006:001')['block_timecode']);
    }

    public function test_attendance_presets_use_moscow_dates_and_custom_ranges_can_cross_years(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-01-04 00:15 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-01-01']);
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-12-30', 'working' => true]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        foreach (['today' => ['2026-12-30', '2026-12-30'], 'week' => ['2026-12-29', '2027-01-04'],
            'month' => ['2027-01-01', '2027-01-04'], 'quarter' => ['2027-01-01', '2027-01-04'],
            'year' => ['2027-01-01', '2027-01-04']] as $period => [$from, $to]) {
            $this->get(route('dashboard.attendance', ['period' => $period]))
                ->assertInertia(fn (Page $page) => $page->where('period', $period)->where('from', $from)->where('to', $to));
        }
        $this->get(route('dashboard.attendance', ['from' => '2023-07-01', 'to' => '2024-06-30']))
            ->assertInertia(fn (Page $page) => $page->where('period', 'custom')->where('expectedDays', 0));
        $this->get(route('dashboard.attendance', ['from' => '2023-07-01', 'to' => '2024-07-01']))->assertSessionHasErrors('to');
    }

    public function test_assignment_does_not_grant_view_access_and_revocation_removes_access(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create();
        MoonshineUser::factory()->create();
        $role = MoonshineUserRoleFactory::new()->create();
        $user = MoonshineUser::factory()->create(['division_id' => $assignment->division_id, 'moonshine_user_role_id' => $role->id]);
        $this->actingAs($user, 'moonshine')->get(route('dashboard.attendance'))->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('attendanceUrl', null));
        $key = ['division_id' => $assignment->division_id, 'section' => 'attendance'];
        DB::table('dashboard_section_grants')->insert($key);
        $this->get(route('dashboard.attendance'))->assertInertia(fn (Page $page) => $page->component('Attendance', false)->has('rows', 0));
        DB::table('dashboard_section_grants')->where($key)->delete();
        $this->get(route('dashboard.attendance'))->assertRedirect(route('dashboard.overview'));
        $this->getJson(route('dashboard.attendance.archive'))->assertForbidden();
        $this->get(route('moonshine.index'))->assertForbidden();
        foreach ([AttendanceEntryStatisticsPage::class, QualityStatisticsPage::class, EquipmentStatisticsPage::class] as $legacy) {
            $this->get(app($legacy)->getUrl())->assertForbidden();
        }
        $this->put(route('moonshine.dashboard.grants'), ['division_id' => $assignment->division_id, 'attendance' => 1])->assertForbidden();
    }
}
