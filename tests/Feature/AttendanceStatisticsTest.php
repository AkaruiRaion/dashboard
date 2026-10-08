<?php

namespace Tests\Feature;

use App\Models\DataEntry\AttendanceEntry;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\AttendanceEntryStatisticsPage;
use App\Services\DataEntry\AttendanceStatisticsService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AttendanceStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get($this->url())->assertRedirect(route('moonshine.login'));
    }

    public function test_all_divisions_are_visible_and_rate_is_weighted_by_plan(): void
    {
        $first = $this->entry('2026-10-01', 100, 90, 3);
        $second = $this->entry('2026-10-01', 10, 3, 2);
        $second->report->assignment->update(['is_active' => false]);
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Просмотр статистики']);
        $this->actingAs(MoonshineUser::factory()->create(['moonshine_user_role_id' => $role->id, 'division_id' => $first->report->assignment->division_id]), 'moonshine');

        $response = $this->get($this->url(['month' => '2026-10']))->assertOk()->assertSee('84,5%')->assertSee('чел.-дн.')
            ->assertSee($second->report->assignment->division->name)->assertSee('По подразделениям')->assertSee('По дням');
        $data = $this->chartData($response->getContent());
        $this->assertSame(['plan' => 110, 'actual' => 93, 'absent' => 17, 'unexcused' => 5, 'other' => 12, 'rate' => 84.5, 'reports' => 2], $data['totals']);
        $this->assertCount(31, $data['days']);
        $this->assertNull($data['days'][1]['actual']);
        $this->assertSame(0, $data['days'][1]['reports']);
        $this->assertSame(30, $data['divisions'][0]['rate']);
    }

    public function test_drafts_incomplete_entries_and_other_forms_do_not_change_totals(): void
    {
        $this->entry('2026-10-01', 100, 90, 3);
        $this->entry('2026-10-01', 500, 450, 0, 'draft');
        $invalid = $this->entry('2026-10-01', 10, 5, 0);
        $invalid->update(['actual' => null]);
        $this->entry('2026-10-01', 10, 20, 0);
        $this->entry('2026-10-01', 10, 9, 2);
        $other = $this->entry('2026-10-01', 1000, 999, 0);
        $other->report->assignment->update(['form_key' => 'equipment_daily']);
        $this->entry('2026-09-30', 1000, 999, 0);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $response = $this->get($this->url(['period' => 'day', 'date' => '2026-10-01']))->assertOk()
            ->assertSee('Черновиков вне расчёта:')->assertSee('Отчётов с неполными или противоречивыми показателями вне расчёта:');
        $data = $this->chartData($response->getContent());
        $this->assertSame(100, $data['totals']['plan']);
        $this->assertSame(1, $data['totals']['reports']);
        $this->assertCount(1, $data['days']);
    }

    public function test_division_and_day_links_preserve_the_other_filter(): void
    {
        $entry = $this->entry('2026-10-02', 12, 10, 1);
        $this->entry('2026-10-02', 1000, 999, 0);
        $divisionId = $entry->report->assignment->division_id;
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $response = $this->get($this->url(['period' => 'range', 'from' => '2026-10-01', 'to' => '2026-10-03', 'division_id' => $divisionId]))->assertOk();
        $data = $this->chartData($response->getContent());
        $this->assertSame(12, $data['totals']['plan']);
        parse_str(parse_url($data['days'][1]['url'], PHP_URL_QUERY), $dayQuery);
        $this->assertSame('2026-10-02', $dayQuery['date']);
        $this->assertSame((string) $divisionId, $dayQuery['division_id']);
        $this->assertSame('day', $dayQuery['period']);
        parse_str(parse_url($data['divisions'][0]['url'], PHP_URL_QUERY), $divisionQuery);
        $this->assertSame('2026-10-01', $divisionQuery['from']);
        $this->assertSame('2026-10-03', $divisionQuery['to']);
        $this->get($data['days'][1]['url'])->assertOk()->assertSee('Явка за день');
    }

    public function test_zero_plan_is_not_a_hundred_percent_attendance_and_missing_days_remain_null(): void
    {
        $this->entry('2026-10-01', 0, 0, 0);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $response = $this->get($this->url(['month' => '2026-10']))->assertOk()->assertSee('План равен нулю');
        $data = $this->chartData($response->getContent());
        $this->assertNull($data['totals']['rate']);
        $this->assertSame(0, $data['days'][0]['actual']);
        $this->assertNull($data['days'][1]['actual']);
        $this->assertSame([], $data['divisions']);
    }

    public function test_empty_period_shows_explanation_instead_of_zero_attendance(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get($this->url())->assertOk()->assertSee('За этот период пока нет заполненных данных')
            ->assertDontSee('data-attendance-chart-data', false)->assertDontSee('100,0%');
    }

    public function test_division_names_are_escaped_in_html_and_chart_json(): void
    {
        $entry = $this->entry('2026-10-01', 10, 10, 0);
        $name = '</script><script>alert("attendance")</script>';
        $entry->report->assignment->division->update(['name' => $name]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $response = $this->get($this->url(['month' => '2026-10']))->assertOk()->assertSee($name)->assertDontSee($name, false);
        $this->assertSame($name, $this->chartData($response->getContent())['divisions'][0]['name']);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_show_error_without_rendering_charts(array $query): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get($this->url($query))->assertOk()->assertSee('alert')->assertDontSee('data-attendance-dashboard', false);
    }

    public static function invalidFilters(): array
    {
        return [
            'unknown period' => [['period' => 'year']],
            'invalid day' => [['period' => 'day', 'date' => '2026-02-30']],
            'invalid month' => [['month' => '2026-13']],
            'reversed range' => [['period' => 'range', 'from' => '2026-10-03', 'to' => '2026-10-01']],
            'oversized range' => [['period' => 'range', 'from' => '2025-01-01', 'to' => '2026-01-02']],
            'unknown division' => [['division_id' => 99999]],
        ];
    }

    public function test_default_period_and_leap_month_are_resolved_correctly(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 7));
        $service = app(AttendanceStatisticsService::class);
        $this->assertSame('2026-10-01', $service->filters([])['from']);
        $this->assertSame('2026-10-31', $service->filters([])['to']);
        $this->assertSame('2024-02-29', $service->filters(['month' => '2024-02'])['to']);
    }

    public function test_both_period_boundaries_are_included_and_adjacent_days_are_excluded(): void
    {
        $this->entry('2026-09-30', 1000, 999, 0);
        $this->entry('2026-10-01', 10, 9, 0);
        $this->entry('2026-10-31', 20, 18, 1);
        $this->entry('2026-11-01', 1000, 999, 0);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $response = $this->get($this->url(['month' => '2026-10']))->assertOk();
        $data = $this->chartData($response->getContent());
        $this->assertSame(30, $data['totals']['plan']);
        $this->assertSame(27, $data['totals']['actual']);
        $this->assertSame(9, $data['days'][0]['actual']);
        $this->assertSame(18, $data['days'][30]['actual']);
    }

    private function entry(string $date, int $plan, int $actual, int $unexcused, string $status = 'completed'): AttendanceEntry
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'attendance_daily']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id, 'report_date' => $date, 'status' => $status]);

        return AttendanceEntry::query()->create(['report_id' => $report->id, 'plan' => $plan, 'actual' => $actual, 'unexcused' => $unexcused]);
    }

    private function url(array $query = []): string
    {
        return app(AttendanceEntryStatisticsPage::class)->statisticsUrl($query);
    }

    private function chartData(string $html): array
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $node = (new \DOMXPath($dom))->query('//script[@data-attendance-chart-data]')->item(0);
        $this->assertNotNull($node);

        return json_decode($node->textContent, true, flags: JSON_THROW_ON_ERROR);
    }
}
