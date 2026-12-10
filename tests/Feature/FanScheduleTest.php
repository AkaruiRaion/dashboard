<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\FanSchedulePage;
use App\Services\Dashboard\FanScheduleQuery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class FanScheduleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_schedule_is_independently_granted_and_preserves_partial_month_actuals(): void
    {
        $this->withoutVite();
        $url = route('dashboard.fans');
        $this->get($url)->assertRedirect(route('moonshine.login'));
        $division = DataEntryAssignment::factory()->create()->division;
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine');
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'ssz']);
        $this->get($url)->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('fanMonth', null)->where('fansUrl', null));
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'fans']);
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('fansUrl', $url)->where('fanMonth.month', '2026-11')->has('fanMonth.rows', 5));
        $this->get($url.'?month=2026-10')->assertInertia(fn (Page $p) => $p->component('Fans', false)
            ->where('month', '2026-10')->where('months.0.asOf', '2026-11-20')->has('months.1.rows', 6)
            ->where('months.0.rows', fn ($rows): bool => $rows->sum('plan') === 23 && $rows->sum('fact') === 15 && $rows->whereNull('fact')->count() === 2)
            ->where('months.1.rows', fn ($rows): bool => $rows->sum('plan') === 23 && $rows->sum('fact') === 23));
        $this->get($url.'?month=2050-07')->assertSessionHasErrors('month');
        $this->getJson(route('dashboard.changes'))->assertJsonPath('fans', true);
    }

    public function test_a_moderator_can_plan_then_complete_a_release_with_the_assigned_form(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'fans']);
        $url = route('moonshine.fans.save');
        $page = app(FanSchedulePage::class)->getUrl();
        $row = ['model' => 'Т-01', 'planned_date' => '2027-01-08', 'plan' => 3];
        $this->actingAs($moderator, 'moonshine')->post($url, $row)->assertForbidden();
        $this->get($page)->assertForbidden();
        $assign = ['division_id' => $division->id, 'fan_schedule_entry' => 1];
        $this->put(route('moonshine.fans.assign'), $assign)->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->put(route('moonshine.fans.assign'), $assign)->assertSessionHasNoErrors();
        $this->actingAs($moderator, 'moonshine')->get($page)->assertOk()
            ->assertSeeInOrder(['<!-- Breadcrumbs -->', 'График вентиляторов', '<!-- END: Breadcrumbs -->'], false)
            ->assertSee('Сохранить месячный план')->assertDontSee('Импортировать график');
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $plan = ['month' => '2027-01', 'revision' => 0, 'rows' => [$row], 'complete' => 1];
        $this->post($url, $plan)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fan_schedule_rows', [...$row, 'fact' => null]);
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->post($url, $plan)->assertSessionHasErrors('revision');
        $this->post($url, [...$plan, 'revision' => 1, 'rows' => [[...$row, 'fact' => 3]]])->assertSessionHasErrors('rows.0');
        $assignment = DataEntryAssignment::factory()->create(['division_id' => $division->id, 'form_key' => 'fan_daily_fact']);
        $input = ['version' => 0, 'report_date' => '2027-01-07', 'intent' => 'draft', 'payload_complete' => 1,
            'rows' => ['releases' => [['release_key' => '2027-01-08 | Т-01', 'quantity' => 2]]]];
        $save = route('moonshine.data-entry.save', $assignment);
        $this->postJson($save, $input)->assertOk();
        $read = fn () => app(FanScheduleQuery::class)->months(true)->first()['rows']->first()->fact;
        $this->assertNull($read());
        $this->postJson($save, [...$input, 'version' => 1, 'intent' => 'completed'])->assertOk();
        $this->assertSame(2, $read());
        $this->postJson($save, [...$input, 'version' => 2, 'intent' => 'completed'])->assertOk();
        $this->assertSame(2, $read());
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine')->post($url, $row)->assertForbidden();
    }

    public function test_monthly_plan_shows_existing_releases_and_can_add_the_same_model_on_another_date(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $page = app(FanSchedulePage::class)->getUrl().'?month=2026-10';
        $this->get($page)->assertOk()->assertSee('8А-6311-00')->assertSee('Ещё дата')
            ->assertSee(app(FanSchedulePage::class)->getUrl().'?month=2026-09')
            ->assertSee(app(FanSchedulePage::class)->getUrl().'?month=2026-11')
            ->assertSee('Итого за месяц')->assertSee('max="2026-10-31"', false)->assertDontSee('Импортировать график');
        $this->assertFalse(Route::has('moonshine.fans.import'));
        $this->assertFalse(Route::has('moonshine.fans.template'));

        $first = ['model' => '8А-6311-00', 'planned_date' => '2026-10-05', 'plan' => 8];
        $next = [...$first, 'planned_date' => '2026-10-30', 'plan' => 2];
        $payload = ['month' => '2026-10', 'revision' => 0, 'complete' => 1, 'rows' => [$first, $next]];
        $this->post(route('moonshine.fans.save'), $payload)->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fan_schedule_rows', [...$first, 'fact' => 5]);
        $this->assertDatabaseHas('fan_schedule_rows', [...$next, 'fact' => null]);
        $this->assertDatabaseCount('fan_schedule_rows', 12);
    }

    public function test_invalid_plan_identifies_the_row_and_keeps_unsaved_entries(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $page = app(FanSchedulePage::class)->getUrl().'?month=2028-02';
        $first = ['model' => 'В-01', 'planned_date' => '2028-02-29', 'plan' => 4];
        $payload = ['month' => '2028-02', 'revision' => 0, 'complete' => 1, 'rows' => [$first, $first]];
        $this->from($page)->post(route('moonshine.fans.save'), $payload)->assertRedirect($page);
        $this->get($page)->assertOk()->assertSee('уже запланировано')->assertSee('value="В-01"', false);
        $payload['rows'][1]['planned_date'] = '2028-03-01';
        $this->post(route('moonshine.fans.save'), $payload)->assertSessionHasErrors('rows.1.planned_date');
        $this->assertDatabaseMissing('fan_schedule_months', ['month' => '2028-02']);
    }
}
