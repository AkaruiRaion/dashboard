<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\DataEntry\DataEntryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class SafetyDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_assigned_moderator_can_register_an_incident_outside_the_reporting_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 17:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-01']);
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        $this->actingAs($user, 'moonshine')->get(app(DataEntryPage::class)->getUrl())
            ->assertOk()->assertSee('Добавить происшествие')->assertSee('Документ-основание')->assertDontSee('Отметьте отсутствие событий');
        $admin = MoonshineUser::factory()->create();
        $control = app(DataEntryService::class)->context($admin, ['division_id' => $assignment->division_id], true);
        $this->assertSame(0, $control['stats']['total']);
        $input = ['report_date' => '2026-11-15', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1,
            'rows' => ['events' => [['severity' => 'Лёгкая', 'equipment' => 'Станок', 'causes' => 'Износ', 'measures' => 'Заменить деталь', 'source_label' => 'Акт осмотра', 'event_number' => 'ОТ-1', 'event_date' => '2026-11-14', 'description' => 'Происшествие в цехе']]]];
        $this->postJson(route('moonshine.data-entry.save', $assignment), $input)->assertOk();
        $this->assertDatabaseHas('entry_safety_events', ['report_id' => null, 'severity' => 'Лёгкая', 'equipment' => 'Станок', 'causes' => 'Износ', 'measures' => 'Заменить деталь', 'source_label' => 'Акт осмотра', 'event_number' => 'ОТ-1']);
    }

    public function test_history_uses_occurrence_date_and_safety_access_is_independent(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-01-02 00:01 Europe/Moscow'));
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
            ->missing('safety.events.0.document_number')
            ->where('safety.events.0.source_label', 'Акт Н-1 № 2 от 25.12.2025')
            ->missing('safety.events.0.historical_source')->missing('safety.timeline.0.historical_source'));
        $this->get(route('dashboard.safety', ['from' => '2025-12-24', 'to' => '2025-12-26']))->assertInertia(fn (Page $p) => $p
            ->where('safety.count', 0)->has('safety.timeline', 0)->has('safety.events', 1));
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
        $input = ['report_date' => '2026-11-10', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1];
        $event = ['severity' => 'Лёгкая', 'equipment' => 'Станок', 'causes' => 'Износ', 'measures' => 'Заменить деталь', 'source_label' => 'Акт осмотра', 'event_number' => 'A-01', 'event_date' => '2026-11-10', 'description' => 'Первичное сообщение'];
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $this->postJson($save, [...$input, 'rows' => ['events' => [$event, $event]]])->assertUnprocessable();
        $this->postJson($save, [...$input, 'rows' => ['events' => [[...$event, 'document_date' => '2026-11-11']]]])->assertUnprocessable();
        $id = $this->postJson($save, [...$input, 'rows' => ['events' => [$event]]])->assertOk()->json('id');
        $this->get($period('2026-11-10'))->assertInertia(fn (Page $p) => $p->where('safety.days', 0)->where('safety.count', 1));
        $this->travelTo(CarbonImmutable::parse('2026-11-11 12:00 Europe/Moscow'));
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $updated = [...$event, 'source_label' => 'Акт расследования'];
        $id = $this->postJson($save, [...$input, 'report_date' => '2026-11-11', 'rows' => ['events' => [$updated]]])->assertOk()->json('id');
        $this->get($period('2026-11-11'))->assertInertia(fn (Page $p) => $p->where('safety.days', 1)
            ->where('safety.count', 0)->has('safety.events', 1)->where('safety.events.0.source_label', 'Акт расследования'));
        $this->get($period('2026-11-10'))->assertInertia(fn (Page $p) => $p->where('safety.events.0.source_label', 'Акт осмотра'));
        $this->travelTo(CarbonImmutable::parse('2026-11-12 12:00 Europe/Moscow'));
        $this->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $this->postJson($save, [...$input, 'report_date' => '2026-11-12', 'no_events' => ['events' => 1]])->assertUnprocessable();
        $this->get($period('2026-11-12'))->assertInertia(fn (Page $p) => $p->where('safety.count', 0)->where('safety.reportCount', 0)->where('safety.days', 2));
    }

    public function test_all_card_fields_are_published_together_and_draft_corrections_keep_the_visible_version(): void
    {
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-11-10']);
        DB::table('enterprise_calendar_days')->insert([
            ['date' => '2026-11-10', 'working' => true], ['date' => '2026-11-11', 'working' => true],
        ]);
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => $assignment->division_id]), 'moonshine')
            ->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $save = route('moonshine.data-entry.save', $assignment);
        $page = route('dashboard.safety', ['from' => '2026-11-10', 'to' => '2026-11-10', 'division' => $assignment->division_id]);
        $event = ['event_number' => 'OT-01', 'event_date' => '2026-11-10', 'description' => "Обстоятельства\nВторая строка",
            'severity' => 'Лёгкая травма', 'equipment' => 'Станок № 1', 'causes' => "Причина 1\nПричина 2",
            'measures' => "Проверить ограждение | 2026-11-12\nПроводить контроль | Постоянно",
            'source_label' => 'Журнал охраны труда'];
        $input = ['report_date' => '2026-11-10', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1,
            'rows' => ['events' => [$event, [...$event, 'event_number' => 'OT-02', 'description' => 'Второе событие за день']]]];
        $id = $this->postJson($save, $input)->assertOk()->json('id');
        $this->get($page)->assertInertia(fn (Page $p) => $p->where('safety.count', 2)->where('safety.days', 0)
            ->has('safety.timeline', 2)->has('safety.events', 2)
            ->where('safety.events.1.description', $event['description'])->where('safety.events.1.severity', $event['severity'])
            ->where('safety.events.1.equipment', $event['equipment'])->where('safety.events.1.causes', $event['causes'])
            ->where('safety.events.1.measures', $event['measures'])
            ->where('safety.events.1.source_label', 'Журнал охраны труда'));
        $token = $this->getJson(route('dashboard.changes'))->assertOk()->json('token');

        $input['version'] = 1;
        $input['intent'] = 'draft';
        $input['rows']['events'][0]['description'] = 'Уточнённые обстоятельства';
        $this->postJson($save, $input)->assertOk();
        $this->get($page)->assertInertia(fn (Page $p) => $p->where('safety.events.1.description', $event['description']));
        $this->getJson(route('dashboard.changes'))->assertJsonPath('token', $token);
        $this->postJson($save, [...$input, 'version' => 2, 'intent' => 'completed'])->assertOk();
        $this->get($page)->assertInertia(fn (Page $p) => $p->where('safety.count', 2)->has('safety.events', 2)
            ->where('safety.events.1.description', 'Уточнённые обстоятельства'));
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->assertOk()->json('token'));
    }
}
