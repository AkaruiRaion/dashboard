<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\DataEntry\ReportingCalendar;
use App\Services\DataEntry\ReportWindowLock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class DailyReportClosureTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const FRIDAY = '2026-11-06';

    private const VALUES = ['plan' => 10, 'actual' => 8, 'absent' => 2, 'unexcused' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->at(self::FRIDAY.' 12:00');
        config(['data_entry.launch_date' => self::FRIDAY]);
        foreach (['2026-11-05', self::FRIDAY, '2026-11-09', '2026-11-10', '2026-11-11'] as $date) {
            DB::table('enterprise_calendar_days')->insert(['date' => $date, 'working' => true]);
        }
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
    }

    public function test_closure_publishes_only_whole_forms_and_never_replaces_a_completed_version_with_a_draft(): void
    {
        $published = DataEntryAssignment::factory()->create();
        $partial = DataEntryAssignment::factory()->create();
        $empty = DataEntryAssignment::factory()->create();
        $other = DataEntryAssignment::factory()->create(['division_id' => $partial->division_id, 'form_key' => 'equipment_daily_division']);
        $id = $this->save($published, self::VALUES)->assertOk()->json('id');
        $this->publish($published, "$id:1")->assertOk();
        $this->save($published, ['plan' => 100], 1)->assertOk();
        DataEntryAssignment::factory()->create(['division_id' => $published->division_id, 'form_key' => 'equipment_daily_division']);
        $this->save($partial, self::VALUES)->assertOk();
        $this->save($other, [])->assertOk();
        $this->save($empty, ['plan' => 18])->assertOk();

        $this->at('2026-11-09 09:00:59.999999');
        $this->closeReports();
        $this->assertDatabaseMissing('daily_reports', ['closure_status' => 'completed']);
        $this->at('2026-11-09 09:01:00');
        $this->closeReports();
        $this->closeReports();
        $this->assertDatabaseHas('daily_reports', ['division_id' => $published->division_id, 'closure_status' => 'completed', 'eligible_forms' => 1, 'expected_forms' => 1]);
        $this->assertDatabaseHas('daily_reports', ['division_id' => $partial->division_id, 'closure_status' => 'incomplete', 'eligible_forms' => 1, 'expected_forms' => 2]);
        $this->assertDatabaseHas('daily_reports', ['division_id' => $empty->division_id, 'closure_status' => 'incomplete', 'eligible_forms' => 0, 'expected_forms' => 1]);
        $this->assertDatabaseCount('daily_report_versions', 3);
        $this->assertDatabaseCount('published_report_forms', 2);
        $this->assertDatabaseCount('daily_report_requirements', 4);
        $this->assertDatabaseHas('daily_report_requirements', ['assignment_id' => $other->id, 'form_key' => 'equipment_daily_division']);
        $this->get(route('dashboard.attendance', ['period' => 'today']))->assertInertia(fn (Page $page) => $page->where('totals.plan', 20)->where('totals.actual', 16)
            ->where('expected', 3)->has('reportStatuses', 2));
        $this->get(route('dashboard.attendance', ['period' => 'today', 'division' => $empty->division_id]))
            ->assertInertia(fn (Page $page) => $page->where('totals', null)->where('reportStatuses.0.eligible', 0)->where('reportStatuses.0.required', 1));
        $this->get('/')->assertInertia(fn (Page $page) => $page->has('reportStatuses', 2)->where('represented', 2));
    }

    public function test_closure_waits_for_every_pre_cutoff_request_and_other_departments_close_independently(): void
    {
        $first = DataEntryAssignment::factory()->create();
        $other = DataEntryAssignment::factory()->create();
        $cutoff = app(ReportingCalendar::class)->cutoff(self::FRIDAY);
        $scope = app(ReportWindowLock::class)->prepare($first->division_id, self::FRIDAY, $cutoff);
        $file = storage_path('framework/report-windows/'.$scope);
        $draft = fopen($file, 'rb');
        $completion = fopen($file, 'rb');
        try {
            $this->assertTrue(flock($draft, LOCK_SH));
            $this->assertTrue(flock($completion, LOCK_SH));
            $this->at('2026-11-09 09:01:00');
            $token = $this->getJson(route('dashboard.changes'))->assertOk()->json('token');
            $this->closeReports();
            $this->assertDatabaseMissing('daily_reports', ['division_id' => $first->division_id]);
            $this->assertDatabaseHas('daily_reports', ['division_id' => $other->division_id, 'closure_status' => 'overdue']);
            $this->assertDatabaseCount('daily_report_versions', 0);
            $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
            $this->get(route('dashboard.attendance', ['period' => 'today', 'division' => $other->division_id]))
                ->assertInertia(fn (Page $page) => $page->where('totals', null)->where('division', (string) $other->division_id)->where('reportStatuses.0.status', 'overdue'));

            $id = $this->fromIngress($scope, $cutoff, fn (): TestResponse => $this->save($first, self::VALUES))->assertOk()->json('id');
            flock($draft, LOCK_UN);
            $this->closeReports();
            $this->assertDatabaseMissing('daily_reports', ['division_id' => $first->division_id]);
            $this->fromIngress($scope, $cutoff, fn (): TestResponse => $this->publish($first, "$id:1"))->assertOk();
        } finally {
            fclose($completion);
            fclose($draft);
        }
        $this->closeReports();
        $this->assertDatabaseHas('daily_reports', ['division_id' => $first->division_id, 'closure_status' => 'completed']);
        $this->save($first, self::VALUES, 1)->assertServiceUnavailable();
        $this->assertDatabaseCount('data_entry_revisions', 1);
    }

    public function test_failed_queued_edits_leave_the_last_successful_draft_for_closure(): void
    {
        $form = DataEntryAssignment::factory()->create();
        $id = $this->save($form, self::VALUES)->assertOk()->json('id');
        $cutoff = app(ReportingCalendar::class)->cutoff(self::FRIDAY);
        $scope = app(ReportWindowLock::class)->prepare($form->division_id, self::FRIDAY, $cutoff);
        $queued = fopen(storage_path('framework/report-windows/'.$scope), 'rb');
        try {
            $this->assertTrue(flock($queued, LOCK_SH));
            $this->at('2026-11-09 09:01');
            $this->closeReports();
            $this->assertDatabaseCount('daily_reports', 0);
            $this->fromIngress($scope, $cutoff, fn (): TestResponse => $this->save($form, [...self::VALUES, 'actual' => 9], 1))
                ->assertUnprocessable()->assertJsonValidationErrors('values.absent');
            $this->fromIngress($scope, $cutoff, fn (): TestResponse => $this->publish($form, "$id:0"))->assertUnprocessable();
        } finally {
            fclose($queued);
        }
        $this->closeReports();
        $this->assertDatabaseHas('daily_reports', ['closure_status' => 'incomplete', 'eligible_forms' => 1]);
        $this->assertDatabaseHas('entry_attendance', ['report_id' => null, 'actual' => 8]);
    }

    public function test_deadline_rejects_both_actions_and_http_headers_cannot_override_the_server_clock_or_scope(): void
    {
        $form = DataEntryAssignment::factory()->create();
        $id = $this->save($form, self::VALUES)->assertOk()->json('id');
        $this->at('2026-11-09 09:00:00');
        $this->withHeaders(['Dashboard-Received-At' => (string) (now()->timestamp - 1)]);
        $this->save($form, self::VALUES, 1)->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->publish($form, "$id:1")->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp - 1, 'DASHBOARD_REPORT_WINDOW' => '999.2026-11-06.0']);
        $this->save($form, self::VALUES, 1)->assertServiceUnavailable();
        $this->assertDatabaseCount('data_entry_revisions', 1);
    }

    public function test_delayed_run_uses_date_specific_monthly_snapshots_and_does_not_backdate_new_assignments(): void
    {
        $monthly = DataEntryAssignment::factory()->create(['form_key' => 'labor_monthly']);
        $reference = DB::table('nomen_divisions')->insertGetId(['name' => 'Участок']);
        $monthlyRow = fn (string $day, int $version, int $hours): array => [
            'report_date' => $day, 'version' => $version, 'intent' => 'draft', 'payload_complete' => 1,
            'rows' => ['divisions' => [['nomen_division_id' => $reference, 'planned_hours' => $hours]]],
        ];
        $url = route('moonshine.data-entry.save', $monthly);
        $this->postJson($url, $monthlyRow(self::FRIDAY, 0, 17))->assertOk();
        $this->at('2026-11-09 12:00');
        $this->postJson($url, $monthlyRow('2026-11-09', 1, 25))->assertOk();
        DataEntryAssignment::factory()->create(['division_id' => $monthly->division_id, 'form_key' => 'attendance_daily']);
        $this->at('2026-11-11 10:00');
        $this->closeReports();
        $this->assertDatabaseCount('daily_reports', 3);
        $this->assertDatabaseHas('daily_reports', ['report_date' => self::FRIDAY, 'expected_forms' => 1, 'eligible_forms' => 1]);
        $this->assertDatabaseHas('daily_reports', ['report_date' => '2026-11-09', 'expected_forms' => 2, 'eligible_forms' => 1]);
        $this->assertDatabaseHas('daily_reports', ['report_date' => '2026-11-10', 'closure_status' => 'overdue']);
        $this->assertDatabaseHas('entry_labor_monthly_plans', ['report_id' => null, 'planned_hours' => 17]);
        $this->assertDatabaseHas('entry_labor_monthly_plans', ['report_id' => null, 'planned_hours' => 25]);
        $this->get(route('dashboard.attendance', ['from' => self::FRIDAY, 'to' => '2026-11-10']))
            ->assertInertia(fn (Page $page) => $page->where('expected', 2)->has('reportStatuses', 2));
    }

    public function test_next_years_first_workday_closes_december_and_excludes_weekend_assignments(): void
    {
        config(['data_entry.launch_date' => '2026-12-30']);
        foreach (['2026-12-29', '2026-12-30', '2027-01-11', '2027-01-12'] as $date) {
            DB::table('enterprise_calendar_days')->insert(['date' => $date, 'working' => true]);
        }
        $this->at('2026-12-29 14:00');
        $existing = DataEntryAssignment::factory()->create();
        $this->at('2027-01-09 14:00');
        $weekend = DataEntryAssignment::factory()->create();
        $this->at('2027-01-11 09:00:59');
        $this->closeReports();
        $this->assertDatabaseCount('daily_reports', 0);
        $this->at('2027-01-12 09:01');
        $this->closeReports();
        $this->assertDatabaseCount('daily_reports', 3);
        $this->assertDatabaseHas('daily_reports', ['division_id' => $existing->division_id, 'report_date' => '2026-12-30',
            'cutoff_at' => '2027-01-11 06:00:00', 'closure_status' => 'overdue']);
        $this->assertDatabaseHas('daily_reports', ['division_id' => $weekend->division_id, 'report_date' => '2027-01-11']);
        $this->assertDatabaseMissing('daily_reports', ['division_id' => $weekend->division_id, 'report_date' => '2026-12-30']);
    }

    private function save(DataEntryAssignment $form, array $values, int $version = 0): TestResponse
    {
        return $this->postJson(route('moonshine.data-entry.save', $form), [
            'report_date' => self::FRIDAY, 'version' => $version, 'intent' => 'draft', 'payload_complete' => 1, 'values' => $values,
        ]);
    }

    private function fromIngress(string $scope, CarbonImmutable $cutoff, \Closure $action): TestResponse
    {
        $id = bin2hex(random_bytes(16));
        $path = storage_path('framework/report-windows/'.$scope.'.'.$id.'.pending');
        $ticket = fopen($path, 'xb');
        try {
            $this->assertTrue(flock($ticket, LOCK_EX));
            $this->withServerVariables(['DASHBOARD_REPORT_WINDOW' => $scope, 'DASHBOARD_REQUEST_ID' => $id, 'DASHBOARD_RECEIVED_AT' => $cutoff->timestamp - 0.001]);

            return $action();
        } finally {
            fclose($ticket);
            unlink($path);
        }
    }

    private function publish(DataEntryAssignment $form, string $version): TestResponse
    {
        return $this->postJson(route('moonshine.data-entry.publish'), [
            'report_date' => self::FRIDAY, 'division_id' => $form->division_id, 'forms' => [$form->id => $version],
        ]);
    }

    private function at(string $localTime): void
    {
        $instant = CarbonImmutable::parse($localTime, ReportingCalendar::ZONE);
        $this->travelTo($instant);
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => $instant->getTimestampMs() / 1000]);
    }

    private function closeReports(): void
    {
        $this->artisan('dashboard:close-reports')->assertSuccessful();
    }
}
