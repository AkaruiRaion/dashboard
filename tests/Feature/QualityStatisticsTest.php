<?php

namespace Tests\Feature;

use App\Models\DataEntry\AcceptanceStoppage;
use App\Models\DataEntry\EngineWithdrawal;
use App\Models\DataEntry\QualityDefect;
use App\Models\DataEntry\QualityMeasureBalance;
use App\Models\DataEntry\QualityRemoval;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\QualityStatisticsPage;
use App\Services\DataEntry\QualityStatisticsService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QualityStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_cannot_open_statistics(): void
    {
        $this->get($this->url())->assertRedirect();
    }

    public function test_calendar_counts_rows_from_all_divisions_and_marks_empty_days_green(): void
    {
        $first = $this->report('2026-10-02');
        $second = $this->report('2026-10-02', 'draft');
        QualityDefect::query()->create(['report_id' => $first->id, 'name' => 'Корпус', 'quantity' => 100]);
        QualityRemoval::query()->create(['report_id' => $second->id, 'engine_number' => 'Д-2', 'removed_at' => '2025-01-01']);
        $first->assignment->update(['is_active' => false]);
        $unrelated = DataEntryReport::factory()->create(['report_date' => '2026-10-02']);
        QualityDefect::query()->create(['report_id' => $unrelated->id, 'name' => 'Другая форма']);
        $this->report('2026-10-03');
        $outside = $this->report('2026-09-30');
        QualityDefect::query()->create(['report_id' => $outside->id, 'name' => 'Вне периода']);

        $this->signIn();
        $response = $this->get($this->url(['month' => '2026-10']))->assertOk();
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(31, $xpath->query('//*[@data-quality-date]')->length);
        $red = $xpath->query('//*[@data-quality-date="2026-10-02"]')->item(0);
        $this->assertSame('2', $red->getAttribute('data-quality-count'));
        $this->assertStringContainsString('quality-calendar-recorded', $red->getAttribute('class'));
        foreach (['2026-10-01', '2026-10-03'] as $date) {
            $green = $xpath->query('//*[@data-quality-date="'.$date.'"]')->item(0);
            $this->assertSame('0', $green->getAttribute('data-quality-count'));
            $this->assertStringContainsString('quality-calendar-clear', $green->getAttribute('class'));
        }
        $this->assertSame(0, $xpath->query('//*[@data-quality-table]')->length);
    }

    public function test_clicking_a_day_preserves_range_and_shows_only_nonempty_tables_for_that_day(): void
    {
        $report = $this->report('2026-10-02');
        QualityDefect::query()->create(['report_id' => $report->id, 'name' => 'Корпус выбранного дня']);
        AcceptanceStoppage::query()->create(['report_id' => $report->id, 'reason' => 'Приёмка остановлена']);
        $other = $this->report('2026-10-03');
        QualityRemoval::query()->create(['report_id' => $other->id, 'engine_number' => 'Другой-день']);
        $this->signIn();
        $calendar = $this->get($this->url(['period' => 'range', 'from' => '2026-09-30', 'to' => '2026-10-04', 'status' => 'completed']));
        $link = $this->xpath($calendar->getContent())->query('//*[@data-quality-date="2026-10-02"]')->item(0)->getAttribute('href');
        parse_str(parse_url($link, PHP_URL_QUERY), $query);
        $this->assertSame('2026-09-30', $query['from']);
        $this->assertSame('2026-10-04', $query['to']);
        $this->assertSame('completed', $query['status']);

        $response = $this->get($link)->assertOk()->assertSee('Корпус выбранного дня')->assertSee('Приёмка остановлена')
            ->assertDontSee('Другой-день')->assertSee('Вернуться к календарю');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(2, $xpath->query('//*[@data-quality-table]')->length);
        $this->assertSame(5, $xpath->query('//*[@data-quality-date]')->length);
    }

    public function test_day_defaults_to_native_tables_and_escapes_entered_text(): void
    {
        $report = $this->report('2026-10-02');
        $text = '<script>alert("quality")</script>';
        EngineWithdrawal::query()->create(['report_id' => $report->id, 'reason' => $text]);
        QualityMeasureBalance::query()->create(['report_id' => $report->id, 'unfulfilled' => 0]);
        $this->signIn();

        $response = $this->get($this->url(['period' => 'day', 'date' => '2026-10-02']))->assertOk()
            ->assertSee($text)->assertDontSee($text, false)->assertDontSee('data-quality-calendar', false);
        $this->assertSame(2, $this->xpath($response->getContent())->query('//*[@data-quality-table]//table')->length);
    }

    public function test_status_filter_excludes_draft_rows_and_empty_report_does_not_count_as_a_record(): void
    {
        $report = $this->report('2026-10-02', 'draft');
        QualityDefect::query()->create(['report_id' => $report->id]);
        $this->report('2026-10-03');
        $service = app(QualityStatisticsService::class);

        $all = $service->summary($service->filters(['month' => '2026-10']));
        $completed = $service->summary($service->filters(['month' => '2026-10', 'status' => 'completed']));
        $drafts = $service->summary($service->filters(['month' => '2026-10', 'status' => 'draft']));

        $this->assertSame(1, $all['total']);
        $this->assertSame(0, $completed['total']);
        $this->assertSame(1, $drafts['total']);
        $this->assertSame(30, $all['without_records']);
    }

    public function test_empty_day_shows_a_clear_message_without_empty_tables(): void
    {
        $this->signIn();

        $this->get($this->url(['period' => 'day', 'date' => '2026-10-02']))->assertOk()
            ->assertSee('За выбранные даты записей по качеству нет.')->assertDontSee('data-quality-table', false);
    }

    public function test_display_can_be_overridden_and_range_tables_include_both_boundaries(): void
    {
        foreach (['2026-10-01', '2026-10-03'] as $date) {
            $report = $this->report($date);
            QualityDefect::query()->create(['report_id' => $report->id, 'name' => 'Запись-'.$date]);
        }
        $this->signIn();

        $this->get($this->url(['period' => 'range', 'from' => '2026-10-01', 'to' => '2026-10-03', 'view' => 'tables']))
            ->assertOk()->assertSee('Запись-2026-10-01')->assertSee('Запись-2026-10-03')->assertDontSee('data-quality-calendar', false);
        $calendar = $this->get($this->url(['period' => 'day', 'date' => '2026-10-02', 'view' => 'calendar']))->assertOk();
        $this->assertSame(1, $this->xpath($calendar->getContent())->query('//*[@data-quality-date]')->length);
    }

    public function test_leap_month_and_cross_year_range_include_every_day(): void
    {
        $service = app(QualityStatisticsService::class);
        $leap = $service->summary($service->filters(['month' => '2024-02']));
        $range = $service->summary($service->filters(['period' => 'range', 'from' => '2025-12-31', 'to' => '2026-01-02']));

        $this->assertCount(29, $leap['days']);
        $this->assertArrayHasKey('2024-02-29', $leap['days']);
        $month = $service->calendarMonths($leap['days'])[0];
        $this->assertSame([null, null, null], array_slice($month['cells'], 0, 3));
        $this->assertSame('2024-02-01', $month['cells'][3]['date']);
        $this->assertSame(['2025-12-31', '2026-01-01', '2026-01-02'], array_keys($range['days']));
        $this->assertCount(2, $service->calendarMonths($range['days']));
    }

    public static function invalidFilters(): array
    {
        return [
            'invalid date' => [['period' => 'day', 'date' => '2026-02-30']],
            'reversed range' => [['period' => 'range', 'from' => '2026-10-03', 'to' => '2026-10-01']],
            'excessive range' => [['period' => 'range', 'from' => '2024-01-01', 'to' => '2026-01-01']],
            'day outside range' => [['month' => '2026-10', 'day' => '2026-11-01']],
            'invalid view' => [['view' => '<script>bad</script>']],
            'array date' => [['period' => 'day', 'date' => ['bad']]],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_show_errors_without_loading_statistics(array $query): void
    {
        $this->signIn();

        $this->get($this->url($query))->assertOk()->assertSee('alert-error', false)
            ->assertDontSee('data-quality-calendar', false)->assertDontSee('data-quality-table', false);
    }

    public function test_pagination_preserves_calendar_and_selected_day(): void
    {
        $report = $this->report('2026-10-02');
        foreach (range(1, 21) as $number) {
            QualityDefect::query()->create(['report_id' => $report->id, 'name' => 'Дефект-'.$number, 'position' => $number]);
        }
        $this->signIn();
        $query = ['period' => 'range', 'from' => '2026-10-01', 'to' => '2026-10-05', 'day' => '2026-10-02'];
        $response = $this->get($this->url($query))->assertOk();
        $links = $this->xpath($response->getContent())->query('//a[contains(@href,"defects_page=2")]');
        $this->assertGreaterThan(0, $links->length);
        $link = $links->item(0)->getAttribute('href');
        parse_str(parse_url($link, PHP_URL_QUERY), $parameters);
        $this->assertSame('2026-10-05', $parameters['to']);
        $this->assertSame('2026-10-02', $parameters['day']);

        $this->get($link)->assertOk()->assertSee('Дефект-21')->assertDontSee('Дефект-20');
    }

    private function signIn(): void
    {
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Наблюдатель']);
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => null, 'moonshine_user_role_id' => $role->id]), 'moonshine');
    }

    private function report(string $date, string $status = 'completed'): DataEntryReport
    {
        return DataEntryReport::factory()->create([
            'assignment_id' => DataEntryAssignment::factory()->create(['form_key' => 'quality_daily'])->id,
            'report_date' => $date, 'status' => $status,
        ]);
    }

    private function url(array $query = []): string
    {
        return app(QualityStatisticsPage::class)->statisticsUrl($query);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
