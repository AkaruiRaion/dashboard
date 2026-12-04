<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\DataEntry\ReportingCalendar;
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

    private function save(DataEntryAssignment $form, array $values, int $version = 0): TestResponse
    {
        return $this->postJson(route('moonshine.data-entry.save', $form), [
            'report_date' => self::FRIDAY, 'version' => $version, 'intent' => 'draft', 'payload_complete' => 1, 'values' => $values,
        ]);
    }

    private function at(string $localTime): void
    {
        $instant = CarbonImmutable::parse($localTime, ReportingCalendar::ZONE);
        $this->travelTo($instant);
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => $instant->getTimestampMs() / 1000]);
    }
}
