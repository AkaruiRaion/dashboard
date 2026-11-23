<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class SafetyDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_history_uses_occurrence_date_and_safety_access_is_independent(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $division = DataEntryAssignment::factory()->create()->division;
        $division->update(['name' => 'Цех 2']);
        $user = MoonshineUser::factory()->create(['division_id' => $division->id,
            'moonshine_user_role_id' => MoonshineUserRoleFactory::new()->create()->id]);
        $grant = ['division_id' => $division->id, 'section' => 'safety', 'safety' => 1];
        $url = route('dashboard.safety', ['from' => '2025-12-01', 'to' => '2025-12-31', 'division' => $division->id]);
        $this->actingAs($user, 'moonshine')->get($url)->assertRedirect(route('dashboard.overview'));
        $this->put(route('moonshine.dashboard.grants'), $grant)->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), $grant)->assertRedirect();
        $this->actingAs($user, 'moonshine')->get('/')->assertInertia(fn (Page $p) => $p->where('safetyUrl', route('dashboard.safety'))->where('attendanceUrl', null));
        $this->get($url)->assertInertia(fn (Page $p) => $p->component('Safety', false)
            ->where('safety.days', 26)->where('safety.count', 1)->has('safety.timeline', 1)
            ->where('safety.events.0.document_date', '2025-12-25')->where('safety.events.0.document_number', '2'));
        $this->get(route('dashboard.safety', ['from' => '2025-12-24', 'to' => '2025-12-26']))->assertInertia(fn (Page $p) => $p
            ->where('safety.count', null)->has('safety.timeline', 0)->has('safety.events', 1));
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.dashboard.grants'), [...$grant, 'safety' => 0])->assertRedirect();
        $this->actingAs($user, 'moonshine')->getJson(route('dashboard.changes'))->assertJsonPath('safety', false);
        $this->get($url)->assertRedirect(route('dashboard.overview'));
    }

    public function test_publication_replaces_the_same_event_and_preserves_the_earlier_period(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-10']);
        DB::table('enterprise_calendar_days')->insert(array_map(fn ($date) => ['date' => $date, 'working' => true], ['2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13']));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => $assignment->division_id]), 'moonshine');
        $save = route('moonshine.data-entry.save', $assignment);
        $period = fn (string $day): string => route('dashboard.safety', ['from' => $day, 'to' => $day, 'division' => $assignment->division_id]);
        $publish = function (string $day, int $id, int $version) use ($assignment): void {
            $this->postJson(route('moonshine.data-entry.publish'), ['division_id' => $assignment->division_id, 'report_date' => $day,
                'forms' => [$assignment->id => "$id:$version"]])->assertOk();
        };
        $input = ['report_date' => '2026-11-10', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1];
        $event = ['event_number' => 'A-01', 'event_date' => '2026-11-10', 'description' => 'Первичное сообщение'];
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $this->postJson($save, [...$input, 'rows' => ['events' => [$event, $event]]])->assertUnprocessable();
        $this->postJson($save, [...$input, 'rows' => ['events' => [[...$event, 'document_date' => '2026-11-11']]]])->assertUnprocessable();
        $id = $this->postJson($save, [...$input, 'rows' => ['events' => [$event]]])->assertOk()->json('id');
        $this->get($period('2026-11-10'))->assertInertia(fn (Page $p) => $p->where('safety.count', null)->has('safety.events', 0));
        $publish('2026-11-10', $id, 1);
        $this->get($period('2026-11-10'))->assertInertia(fn (Page $p) => $p->where('safety.days', 0)->where('safety.count', 1));
        $this->travelTo(CarbonImmutable::parse('2026-11-11 12:00 Europe/Moscow'));
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $updated = [...$event, 'document_number' => '3', 'document_date' => '2026-11-11'];
        $id = $this->postJson($save, [...$input, 'report_date' => '2026-11-11', 'rows' => ['events' => [$updated]]])->assertOk()->json('id');
        $publish('2026-11-11', $id, 1);
        $this->get($period('2026-11-11'))->assertInertia(fn (Page $p) => $p->where('safety.days', 1)
            ->where('safety.count', 0)->has('safety.events', 1)->where('safety.events.0.document_number', '3'));
        $this->get($period('2026-11-10'))->assertInertia(fn (Page $p) => $p->where('safety.events.0.document_number', null));
        $this->travelTo(CarbonImmutable::parse('2026-11-12 12:00 Europe/Moscow'));
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $id = $this->postJson($save, [...$input, 'report_date' => '2026-11-12', 'no_events' => ['events' => 1]])->assertOk()->json('id');
        $publish('2026-11-12', $id, 1);
        $this->get($period('2026-11-12'))->assertInertia(fn (Page $p) => $p->where('safety.count', 0)->where('safety.reportCount', 1)->where('safety.days', 2));
    }
}
