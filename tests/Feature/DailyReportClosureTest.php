<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\DataEntry\PublishedAttendance;
use App\Services\DataEntry\ReportingCalendar;
use App\Services\DataEntry\ReportWindowLock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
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

    public function test_deadline_rejects_both_actions_and_http_headers_cannot_override_the_server_clock_or_scope(): void
    {
        $form = DataEntryAssignment::factory()->create();
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $form->division_id]), 'moonshine');
        $id = $this->save($form, self::VALUES)->assertOk()->json('id');
        $this->at('2026-11-09 09:00:00');
        $this->withHeaders(['Dashboard-Received-At' => (string) (now()->timestamp - 1)]);
        $this->save($form, self::VALUES, 1)->assertUnprocessable()->assertJsonValidationErrors('report_date');
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp - 1, 'DASHBOARD_REPORT_WINDOW' => '999.2026-11-06.0']);
        $this->save($form, self::VALUES, 1)->assertServiceUnavailable();
        $this->assertDatabaseCount('data_entry_revisions', 1);
    }

    public function test_due_day_publishes_only_the_latest_complete_draft_once(): void
    {
        $form = DataEntryAssignment::factory()->create();
        $this->save($form, self::VALUES)->assertOk();
        $this->save($form, ['plan' => 12, 'actual' => 11, 'unexcused' => 0], 1)->assertOk();

        $this->at('2026-11-09 09:00:59');
        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();
        $this->assertDatabaseCount('daily_reports', 0);

        $this->at('2026-11-09 09:01:00');
        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();
        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();

        $this->assertDatabaseHas('daily_reports', ['division_id' => $form->division_id, 'report_date' => self::FRIDAY,
            'closure_status' => 'completed', 'cutoff_at' => '2026-11-09 06:00:00', 'closed_at' => '2026-11-09 06:01:00']);
        $this->assertDatabaseHas('data_entry_reports', ['assignment_id' => $form->id, 'status' => 'completed', 'version' => 3]);
        $this->assertDatabaseHas('data_entry_revisions', ['version' => 3, 'status' => 'completed', 'user_id' => null]);
        $this->assertDatabaseHas('daily_report_versions', ['published_by' => null]);
        $this->assertDatabaseCount('daily_report_versions', 1);
        $this->assertDatabaseCount('daily_report_requirements', 1);

        $summary = app(PublishedAttendance::class)->period(self::FRIDAY, self::FRIDAY);
        $this->assertSame(['plan' => 12, 'actual' => 11], $summary['totals']);
        $this->assertSame(0, $summary['rows']->sole()->unexcused);
        $this->assertNull($summary['rows']->sole()->comment);
    }

    public function test_incomplete_draft_and_missing_form_are_closed_with_distinct_statuses(): void
    {
        [$draft, $missing] = DataEntryAssignment::factory()->count(2)->create()->all();
        DataEntryAssignment::factory()->inactive()->create();
        $this->save($draft, ['plan' => 10, 'actual' => 8])->assertOk();
        $this->at('2026-11-09 10:00');
        DataEntryAssignment::factory()->create();

        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();

        $summary = app(PublishedAttendance::class)->period(self::FRIDAY, self::FRIDAY);
        $this->assertSame(2, $summary['expected']);
        $this->assertSame([$draft->division_id => 'incomplete', $missing->division_id => 'overdue'],
            collect($summary['reportStatuses'])->pluck('status', 'division_id')->sortKeys()->all());
        $this->assertNull($summary['totals']);
        $this->assertDatabaseHas('data_entry_reports', ['assignment_id' => $draft->id, 'status' => 'draft', 'version' => 1]);
        $this->assertDatabaseCount('daily_report_versions', 0);
        $this->assertDatabaseCount('data_entry_revisions', 1);
    }

    public function test_manual_publication_has_priority_over_an_admin_draft_at_closure(): void
    {
        $form = DataEntryAssignment::factory()->create();
        $admin = auth('moonshine')->user();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $form->division_id]);
        $this->actingAs($moderator, 'moonshine');
        $this->save($form, self::VALUES, intent: 'completed')->assertOk();
        $this->save($form, ['plan' => 20, 'actual' => 19, 'unexcused' => 0], 1)->assertForbidden();
        $this->actingAs($admin, 'moonshine');
        $this->save($form, ['plan' => 20, 'actual' => 19, 'unexcused' => 0], 1)->assertOk();
        $this->at('2026-11-09 09:01');

        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();

        $this->assertDatabaseHas('daily_reports', ['division_id' => $form->division_id, 'closure_status' => 'completed']);
        $this->assertDatabaseCount('daily_report_versions', 1);
        $this->assertDatabaseHas('data_entry_reports', ['assignment_id' => $form->id, 'status' => 'draft', 'version' => 2]);
        $this->assertSame(['plan' => 10, 'actual' => 8], app(PublishedAttendance::class)->period(self::FRIDAY, self::FRIDAY)['totals']);
    }

    public function test_closure_retries_a_day_still_locked_by_an_admitted_request(): void
    {
        $form = DataEntryAssignment::factory()->create();
        $other = DataEntryAssignment::factory()->create();
        $cutoff = app(ReportingCalendar::class)->cutoff(self::FRIDAY);
        $scope = app(ReportWindowLock::class)->prepare($form->division_id, self::FRIDAY, $cutoff);
        $handle = fopen(storage_path('framework/report-windows/'.$scope), 'rb');
        $this->assertTrue(flock($handle, LOCK_SH | LOCK_NB));
        $this->at('2026-11-09 09:01');

        try {
            $this->artisan('dashboard:close-daily-reports')->assertSuccessful();
            $this->assertDatabaseMissing('daily_reports', ['division_id' => $form->division_id]);
            $this->assertDatabaseHas('daily_reports', ['division_id' => $other->division_id, 'closure_status' => 'overdue']);
        } finally {
            fclose($handle);
        }

        $this->at('2026-11-09 09:02');
        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();
        $this->assertDatabaseHas('daily_reports', ['division_id' => $form->division_id, 'closure_status' => 'overdue']);
    }

    public function test_closure_waits_until_the_next_working_day_after_a_holiday(): void
    {
        $form = DataEntryAssignment::factory()->create();
        DB::table('enterprise_calendar_days')->where('date', '2026-11-09')->update(['working' => false]);
        $this->at('2026-11-09 10:00');
        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();
        $this->assertDatabaseCount('daily_reports', 0);

        $this->at('2026-11-10 09:01');
        $this->artisan('dashboard:close-daily-reports')->assertSuccessful();

        $this->assertDatabaseHas('daily_reports', ['division_id' => $form->division_id, 'report_date' => self::FRIDAY,
            'closure_status' => 'overdue', 'cutoff_at' => '2026-11-10 06:00:00']);
    }

    private function save(DataEntryAssignment $form, array $values, int $version = 0, string $intent = 'draft'): TestResponse
    {
        return $this->postJson(route('moonshine.data-entry.save', $form), [
            'report_date' => self::FRIDAY, 'version' => $version, 'intent' => $intent, 'payload_complete' => 1, 'values' => $values,
        ]);
    }

    private function at(string $localTime): void
    {
        $instant = CarbonImmutable::parse($localTime, ReportingCalendar::ZONE);
        $this->travelTo($instant);
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => $instant->getTimestampMs() / 1000]);
    }
}
