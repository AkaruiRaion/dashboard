<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\Services\DataEntry\EnterpriseCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MeetingReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith(['reports'])]
    #[TestWith(['attendance'])]
    #[TestWith(['ssz'])]
    public function test_revoking_any_required_grant_hides_reports_and_denies_an_open_page_reload(string $section): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $admin = MoonshineUser::factory()->create();
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $grants = route('moonshine.dashboard.grants');
        $reports = route('dashboard.reports');
        $this->get($reports)->assertRedirect();
        $this->actingAs($admin, 'moonshine');
        foreach (['reports', 'attendance', 'ssz'] as $required) {
            $this->put($grants, ['division_id' => $division->id, 'section' => $required, $required => 1])->assertSessionHasNoErrors();
        }

        $openPage = $this->actingAs($viewer, 'moonshine')->get($reports)
            ->assertInertia(fn (Page $page) => $page->component('Reports', false)->where('reportsUrl', $reports));
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('reports', true)->json('token');

        $this->actingAs($admin, 'moonshine')->put($grants, ['division_id' => $division->id, 'section' => $section, $section => 0])->assertSessionHasNoErrors();
        $this->actingAs($viewer, 'moonshine')->get($reports, [
            'X-Inertia' => 'true', 'X-Inertia-Version' => $openPage->viewData('page')['version'],
            'X-Inertia-Partial-Component' => 'Reports', 'X-Inertia-Partial-Data' => 'cards',
        ])->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('reportsUrl', null)->where('reportsOverview', null)
            ->missing('cards')->missing('archiveMeetings'));
        $state = $this->getJson(route('dashboard.changes'))->assertJsonPath('reports', false)
            ->assertJsonMissingPath('cards')->assertJsonMissingPath('archiveMeetings');
        $this->assertNotSame($token, $state->json('token'));
    }

    public function test_attendance_uses_the_meeting_date_and_refreshes_only_after_publication(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-09 08:15 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-06']);
        app(EnterpriseCalendar::class)->save(2026, ['2026-11-06', '2026-11-09', '2026-11-10']);
        $attendance = DataEntryAssignment::factory()->create();
        $attendance->division->update(['name' => 'Цех № 18']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $save = route('moonshine.data-entry.save', $attendance);
        $request = ['report_date' => '2026-11-09', 'payload_complete' => 1, 'values' => ['plan' => 10, 'actual' => 0, 'unexcused' => 0]];
        $this->postJson($save, [...$request, 'report_date' => '2026-11-06', 'version' => 0, 'intent' => 'completed'])->assertOk();
        $this->postJson($save, [...$request, 'version' => 0, 'intent' => 'draft', 'values' => ['plan' => 10]])->assertOk();
        $url = route('dashboard.reports');
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('meetingDate', '2026-11-09')->where('sszDate', '2026-11-06')
            ->where('cards.5.id', 'shop-18')->where('cards.5.attendance.fact', null));
        $token = $this->getJson(route('dashboard.changes'))->json('token');

        $this->postJson($save, [...$request, 'version' => 1, 'intent' => 'completed'])->assertOk();
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('cards.5.attendance.status', 'complete')
            ->where('cards.5.attendance.fact', 0)->where('cards.5.attendance.percent', 0)->where('cards.5.attendance.source', 'Цех № 18'));
        $newToken = $this->getJson(route('dashboard.changes'))->json('token');
        $this->assertNotSame($token, $newToken);

        $request['values']['actual'] = 7;
        $this->postJson($save, [...$request, 'version' => 2, 'intent' => 'completed'])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00 Europe/Moscow'));
        $this->get(route('dashboard.reports', ['date' => '2026-11-09']))->assertInertia(fn (Page $page) => $page
            ->where('cards.5.attendance.plan', 10)->where('cards.5.attendance.fact', 7)->where('cards.5.attendance.percent', 70));
        $this->assertNotSame($newToken, $this->getJson(route('dashboard.changes'))->json('token'));
    }

    public function test_reports_resolve_holidays_and_working_weekends_without_crossing_calendar_gaps(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 00:15 Europe/Moscow'));
        app(EnterpriseCalendar::class)->save(2026, ['2026-11-09', '2026-11-12', '2026-11-14', '2026-11-16']);
        DB::table('enterprise_calendar_days')->where('date', '2026-11-17')->delete();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        foreach (['2026-11-12' => '2026-11-09', '2026-11-16' => '2026-11-14', '2026-11-18' => null] as $meeting => $previous) {
            $this->get(route('dashboard.reports', ['date' => $meeting]))->assertInertia(fn (Page $page) => $page
                ->where('meetingDate', $meeting)->where('sszDate', $previous));
        }
        $this->getJson(route('dashboard.reports', ['date' => '2026-11-19']))->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    public function test_ssz_uses_weighted_totals_and_keeps_each_speakers_workshop_scope(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-09 12:00 Europe/Moscow'));
        app(EnterpriseCalendar::class)->save(2026, ['2026-11-06', '2026-11-09']);
        config(['meeting_reports.participants' => [
            'production' => ['division' => 'Производство ГПА', 'role' => 'Производство', 'ssz' => ['Цех 18', 'Цех 10', 'Цех 27']],
            'shop-speaker' => ['division' => 'Производство ГПА', 'role' => 'Цех', 'ssz' => ['Цех 18']],
            'partial' => ['division' => 'ПДО', 'ssz' => ['Цех 18', 'Цех 5', 'Цех 6', 'Цех 1']],
            'zero-plan' => ['division' => 'Цех 11', 'ssz' => ['Цех 11']],
        ]]);
        foreach ([
            ['Цех 18', 90, 45], ['Цех 10', 10, 0], ['Цех 5', 20, null], ['Цех 6', 20, 17], ['Цех 6', 20, 16], ['Цех 11', 0, 0],
        ] as $index => [$unit, $plan, $fact]) {
            DB::table('ssz_rows')->insert(['id' => 'meeting:'.$index, 'report_date' => '2026-11-06', 'unit' => $unit, 'canonical_unit' => $unit,
                'is_total' => false, 'plan' => $plan, 'fact' => $fact, 'sheet' => 'Сутки', 'row_number' => $index + 2,
                'source_row' => json_encode(['note' => '', 'correctionReason' => '', 'file' => 'ПДО.xlsx'], JSON_THROW_ON_ERROR)]);
        }

        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->get(route('dashboard.reports'))
            ->assertInertia(fn (Page $page) => $page->where('cards.0.ssz.plan', 100)->where('cards.0.ssz.fact', 45)->where('cards.0.ssz.percent', 45)
                ->has('cards.0.ssz.rows', 2)->where('cards.0.ssz.rows.1.percent', 0)->where('cards.0.ssz.rows.1.sources.0.file', 'ПДО.xlsx')
                ->where('cards.1.id', 'shop-speaker')->has('cards.1.ssz.rows', 1)->where('cards.1.ssz.percent', 50)
                ->where('cards.2.ssz.status', 'incomplete')->where('cards.2.ssz.percent', null)
                ->where('cards.2.ssz.rows.0.fact', 45)
                ->where('cards.2.ssz.rows.1.status', 'missing_fact')->where('cards.2.ssz.rows.1.plan', 20)
                ->where('cards.2.ssz.rows.2.status', 'conflict')->where('cards.2.ssz.rows.2.fact', null)
                ->where('cards.2.ssz.rows.3.status', 'no_data')
                ->where('cards.3.ssz.status', 'complete')->where('cards.3.ssz.fact', 0)->where('cards.3.ssz.percent', 100));

        $this->get(route('dashboard.reports', ['division' => 'Производство ГПА', 'role' => 'Цех']))
            ->assertInertia(fn (Page $page) => $page->where('filters.division', 'Производство ГПА')->where('filters.role', 'Цех')
                ->where('divisionOptions', ['Производство ГПА', 'ПДО', 'Цех 11'])->where('roleOptions', ['Производство', 'Цех'])
                ->has('cards', 1)->where('cards.0.id', 'shop-speaker')->where('cards.0.ssz.percent', 50));
        $this->get(route('dashboard.reports', ['division' => 'ПДО', 'role' => 'Цех']))
            ->assertInertia(fn (Page $page) => $page->has('cards', 0));
    }

    public function test_archive_dates_are_available_without_using_archive_facts_as_published_attendance(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-09-04 10:00 Europe/Moscow'));

        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->get(route('dashboard.reports', ['date' => '2026-09-01', 'division' => 'УТК']))
            ->assertInertia(fn (Page $page) => $page->where('archiveMeetings', [
                ['date' => '2026-09-01', 'formal_reports' => 23],
                ['date' => '2026-09-03', 'formal_reports' => 23],
                ['date' => '2026-09-04', 'formal_reports' => 23],
            ])
                ->where('meetingDate', '2026-09-01')->has('cards', 1)->where('cards.0.id', 'quality')
                ->where('cards.0.attendance.status', 'no_data')->where('cards.0.attendance.fact', null)->missing('facts'));
    }

    public function test_a_manual_ssz_correction_refreshes_a_historical_meeting_even_when_row_count_is_unchanged(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-12 12:00 Europe/Moscow'));
        app(EnterpriseCalendar::class)->save(2026, ['2026-11-06', '2026-11-09', '2026-11-12']);
        $id = 'xlsx:'.hash('sha256', '2026-11-06|Цех 18');
        DB::table('ssz_rows')->insert(['id' => $id, 'report_date' => '2026-11-06', 'unit' => 'Цех 18', 'canonical_unit' => 'Цех 18',
            'is_total' => false, 'plan' => 80, 'fact' => 36, 'sheet' => '06.11', 'row_number' => 14,
            'source_row' => json_encode(['plan' => 80, 'fact' => 36, 'note' => null, 'correctionReason' => null, 'file' => 'Исходный файл.xlsx'], JSON_THROW_ON_ERROR)]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = route('dashboard.reports', ['date' => '2026-11-09', 'division' => 'Цех 18']);
        $this->get($url)->assertInertia(fn (Page $page) => $page->where('sszDate', '2026-11-06')->where('cards.0.ssz.percent', 45));
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $rowCount = DB::table('ssz_rows')->count();

        $this->put(route('moonshine.ssz-import.update', $id), ['revision' => 1, 'field' => 'fact', 'value' => '48'])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('ssz_rows', $rowCount);
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->get($url)->assertInertia(fn (Page $page) => $page
            ->where('cards.0.ssz.fact', 48)->where('cards.0.ssz.percent', 60)
            ->where('cards.0.ssz.rows.0.sources.0.file', 'Исходный файл.xlsx')->where('cards.0.ssz.rows.0.sources.0.revision', 2));
    }
}
