<?php

namespace Tests\Feature;

use App\Models\DataEntry\AttendanceEntry;
use App\Models\DataEntry\QualityDefect;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\AttendanceEntryStatisticsPage;
use App\MoonShine\Pages\EquipmentStatisticsPage;
use App\MoonShine\Pages\QualityStatisticsPage;
use App\Services\DataEntry\DashboardStatisticsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class DashboardStatisticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_presets_use_moscow_calendar_and_custom_filters_support_leap_year(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-11 22:00:00', 'UTC'));
        config(['data_entry.timezone' => 'Europe/Moscow']);
        $service = app(DashboardStatisticsService::class);
        foreach (['today' => '2026-10-12', 'month' => '2026-10-01', 'quarter' => '2026-10-01', 'year' => '2026-01-01'] as $preset => $from) {
            $filters = $service->filters(['preset' => $preset]);
            $this->assertSame($from, $filters['from']);
            $this->assertSame('2026-10-12', $filters['to']);
        }
        $month = $service->filters(['preset' => 'custom', 'period' => 'month', 'month' => '2024-02']);
        $this->assertSame('2024-02-29', $month['to']);
        $year = $service->filters(['preset' => 'custom', 'period' => 'range', 'from' => '2024-01-01', 'to' => '2024-12-31']);
        $this->assertSame('2024-12-31', $year['to']);
    }

    public function test_dashboard_uses_completed_reports_weighted_attendance_and_matching_detail_links(): void
    {
        foreach ([[100, 90], [10, 5]] as [$plan, $actual]) {
            $report = $this->report('attendance_daily', 'completed');
            AttendanceEntry::query()->create(['report_id' => $report->id, 'plan' => $plan, 'actual' => $actual, 'unexcused' => 1]);
        }
        $draft = $this->report('attendance_daily', 'draft');
        AttendanceEntry::query()->create(['report_id' => $draft->id, 'plan' => 999, 'actual' => 999, 'unexcused' => 0]);
        foreach (['completed', 'draft'] as $status) {
            $report = $this->report('quality_daily', $status);
            QualityDefect::query()->create(['report_id' => $report->id, 'quantity' => 100, 'name' => 'Деталь']);
        }
        $query = ['preset' => 'custom', 'period' => 'day', 'date' => '2026-10-10'];
        $service = app(DashboardStatisticsService::class);
        $summary = $service->summary($service->filters($query));
        $this->assertSame(86.4, $summary['attendance']['totals']['rate']);
        $this->assertSame(95, $summary['attendance']['totals']['actual']);
        $this->assertSame(1, $summary['quality']['total']);
        $this->assertSame(1, $summary['quality']['reports']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $response = $this->get(route('moonshine.index', $query))->assertOk()
            ->assertSee('86,4%')->assertSee('Подробный фильтр')->assertSee('Квартал')->assertSee('Охрана труда');
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        foreach (['Подробнее о явке', 'Подробнее о качестве'] as $label) {
            $href = $xpath->query('//a[contains(., "'.$label.'")]')->item(0)->getAttribute('href');
            parse_str(parse_url($href, PHP_URL_QUERY), $parameters);
            $this->assertSame('2026-10-10', $parameters['from']);
            $this->assertSame('2026-10-10', $parameters['to']);
            $this->get($href)->assertOk();
        }
    }

    public function test_invalid_filters_show_error_and_empty_period_does_not_claim_good_quality(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(route('moonshine.index'))->assertOk()->assertSee('Отсутствие данных не означает отсутствие проблем.');
        foreach ([
            ['preset' => 'wrong'],
            ['preset' => ['year']],
            ['preset' => 'custom', 'period' => 'day', 'date' => '2026-02-30'],
            ['preset' => 'custom', 'period' => 'range', 'from' => '2026-10-10', 'to' => '2026-10-01'],
            ['preset' => 'custom', 'period' => 'range', 'from' => '2024-01-01', 'to' => '2026-01-01'],
        ] as $query) {
            $this->get(route('moonshine.index', $query))->assertOk()->assertDontSee('Подробнее о явке')->assertSee('Подробный фильтр');
        }
    }

    public function test_statistics_shortcuts_keep_context_and_use_moscow_dates(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-11 22:00:00', 'UTC'));
        config(['data_entry.timezone' => 'Europe/Moscow']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $division = DataEntryAssignment::factory()->create()->division;
        $source = DataEntryAssignment::factory()->create(['form_key' => 'equipment_daily']);
        $cases = [
            [app(AttendanceEntryStatisticsPage::class)->getUrl(), ['division_id' => $division->id], 'Квартал', ['period' => 'range', 'from' => '2026-10-01', 'to' => '2026-11-12']],
            [app(QualityStatisticsPage::class)->getUrl(), ['status' => 'completed', 'view' => 'calendar'], 'Год', ['period' => 'range', 'from' => '2026-01-01', 'to' => '2026-11-12']],
            [app(EquipmentStatisticsPage::class)->getUrl(), ['source_id' => $source->id], 'Вчера', ['date' => '2026-11-11']],
        ];
        foreach ($cases as [$url, $context, $label, $expected]) {
            $response = $this->get($url.'?'.http_build_query($context))->assertOk()->assertSee('Подробный фильтр');
            $dom = new \DOMDocument;
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
            $link = (new \DOMXPath($dom))->query('//a[normalize-space(.)="'.$label.'"]')->item(0);
            $this->assertNotNull($link);
            parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
            $this->assertSame($expected, array_intersect_key($query, $expected));
            foreach ($context as $key => $value) {
                $this->assertSame((string) $value, $query[$key]);
            }
            $this->get($link->getAttribute('href'))->assertOk();
        }
    }

    private function report(string $form, string $status): DataEntryReport
    {
        return DataEntryReport::factory()->create([
            'assignment_id' => DataEntryAssignment::factory()->create(['form_key' => $form])->id,
            'report_date' => '2026-10-10', 'status' => $status,
        ]);
    }
}
