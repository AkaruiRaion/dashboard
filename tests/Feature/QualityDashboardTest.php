<?php

declare(strict_types=1);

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

class QualityDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_matches_the_register_and_preserves_codes_repeated_numbers_and_empty_selections(): void
    {
        $this->withoutVite()->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $period = ['from' => '2026-01-01', 'to' => '2026-10-31'];
        $url = fn (array $filters = []): string => route('dashboard.quality', [...$period, ...$filters]);
        $this->get($url())->assertInertia(fn (Page $p) => $p->component('Quality', false)->where('quality.count', 23)
            ->where('quality.quantity', 82)->has('quality.rows', 23)->has('units', 6));
        $this->get($url(['unit' => 'Цех 1']))->assertInertia(fn (Page $p) => $p->where('quality.count', 3)
            ->where('quality.quantity', 48)->where('quality.rows.0.unit_label', 'Цех 1'));
        $this->get($url(['search' => 'вентилят 294']))->assertInertia(fn (Page $p) => $p->where('quality.count', 2)->where('quality.quantity', 3));
        $this->get($url(['unit' => 'Цех 17', 'search' => 'нет совпадений']))->assertInertia(fn (Page $p) => $p
            ->where('quality.count', null)->where('quality.quantity', null)->has('quality.rows', 0));
        $this->assertSame(3, DB::table('quality_act_records')->where('act_number', '1')->count());
        $id = DB::table('quality_act_records')->where('source_key', 'quality:25')->value('id');
        $this->getJson(route('dashboard.quality.record', $id))->assertOk()->assertJsonPath('act_number', '167')
            ->assertJsonPath('sheet', 'P')->assertJsonPath('source_row', 25)->assertJsonPath('culprit', '299')->assertJsonPath('deviation_code', '03')->assertJsonPath('operation', '0');

        DB::table('quality_act_records')->where('id', $id)->update(['quantity' => 0]);
        $last = ['from' => '2026-10-02', 'to' => '2026-10-02'];
        $this->get($url($last))->assertInertia(fn (Page $p) => $p->where('quality.count', 1)->where('quality.quantity', 0));
        DB::table('quality_act_records')->where('id', $id)->update(['quantity' => null]);
        $this->get($url($last))->assertInertia(fn (Page $p) => $p->where('quality.count', 1)->where('quality.quantity', null));
    }

    public function test_view_grant_applies_to_overview_cross_section_card_detail_and_refresh(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00 Europe/Moscow'));
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-10-02', 'working' => true]);
        $admin = MoonshineUser::factory()->create();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_act_link']);
        $viewer = MoonshineUser::factory()->create(['division_id' => $assignment->division_id,
            'moonshine_user_role_id' => MoonshineUserRoleFactory::new()->create()->id]);
        $grant = ['division_id' => $assignment->division_id, 'section' => 'quality', 'quality' => 1];
        DB::table('dashboard_section_grants')->insert(['division_id' => $assignment->division_id, 'section' => 'ssz']);
        $id = DB::table('quality_act_records')->value('id');
        $url = route('dashboard.quality');
        $detail = route('dashboard.quality.record', $id);
        $this->get($url)->assertRedirect();
        $this->actingAs($viewer, 'moonshine')->get($url)->assertRedirect(route('dashboard.overview'));
        $this->getJson($detail)->assertForbidden();
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('qualityUrl', null)->where('qualityCount', null));
        $this->get(route('dashboard.ssz'))->assertInertia(fn (Page $p) => $p->where('qualityCount', null)->where('qualityUrl', null));
        $this->put(route('moonshine.dashboard.grants'), $grant)->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), $grant)->assertRedirect();
        $this->actingAs($viewer, 'moonshine')->get('/')->assertInertia(fn (Page $p) => $p->where('qualityUrl', $url)
            ->where('qualityCount', 1)->where('qualityDate', '2026-10-02'));
        $this->get(route('dashboard.ssz'))->assertInertia(fn (Page $p) => $p->where('qualityCount', 1));
        $this->get($url)->assertInertia(fn (Page $p) => $p->where('from', '2026-10-02')->where('quality.count', 1));
        $this->getJson($detail)->assertOk();
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('quality', true)->json('token');
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), [...$grant, 'quality' => 0])->assertRedirect();
        $poll = $this->actingAs($viewer, 'moonshine')->getJson(route('dashboard.changes'))->assertJsonPath('quality', false);
        $this->assertNotSame($token, $poll->json('token'));
        $this->getJson($detail)->assertForbidden();
        $this->get($url)->assertRedirect(route('dashboard.overview'));
    }

    public function test_daily_report_links_one_existing_record_without_creating_another_quality_event(): void
    {
        $this->withoutVite();
        $date = '2026-09-16';
        $this->travelTo(CarbonImmutable::parse($date.' 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => $date]);
        DB::table('enterprise_calendar_days')->insert([['date' => $date, 'working' => true], ['date' => '2026-09-17', 'working' => true]]);
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_act_link']);
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => $assignment->division_id]), 'moonshine')
            ->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $this->get(app(DataEntryPage::class)->entryUrl(['division_id' => $assignment->division_id, 'date' => $date]))
            ->assertOk()->assertSee('Связать существующую запись')->assertSee('К25У160005')->assertDontSee('МСТ-18С');
        $ids = DB::table('quality_act_records')->orderBy('id')->pluck('id', 'source_key');
        $row = ['record_id' => $ids['quality:3']];
        $save = route('moonshine.data-entry.save', $assignment);
        $base = ['report_date' => $date, 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1];
        $this->postJson($save, [...$base, 'rows' => ['acts' => [['record_id' => $ids['quality:25']]]]])->assertUnprocessable();
        $this->postJson($save, [...$base, 'rows' => ['acts' => [$row, $row]]])->assertUnprocessable();
        $this->postJson($save, $base)->assertUnprocessable();
        $reportId = $this->postJson($save, [...$base, 'rows' => ['acts' => [$row]]])->assertOk()->json('id');
        $publish = fn (int $version) => $this->postJson(route('moonshine.data-entry.publish'), ['report_date' => $date,
            'division_id' => $assignment->division_id, 'forms' => [$assignment->id => "$reportId:$version"]])->assertOk();
        $detail = route('dashboard.quality.record', $row['record_id']);
        $this->getJson($detail)->assertOk()->assertJsonCount(0, 'mentions');
        $publish(1);
        $this->getJson($detail)->assertOk()->assertJsonCount(1, 'mentions')->assertJsonPath('mentions.0.report_date', $date);
        $this->postJson($save, [...$base, 'version' => 1, 'no_events' => ['acts' => 1]])->assertOk();
        $this->getJson($detail)->assertJsonCount(1, 'mentions');
        $publish(2);
        $this->getJson($detail)->assertJsonCount(0, 'mentions');
        $this->assertDatabaseCount('quality_act_records', 23);
    }
}
