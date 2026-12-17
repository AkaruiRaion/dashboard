<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Resources\DataEntry\EmergencyUpdateResource;
use Carbon\CarbonImmutable;
use Database\Seeders\EmergencyTaskSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class EmergencyDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_partial_draft_reopens_and_only_completed_tasks_enter_the_register(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]), 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $date = now('Europe/Moscow')->toDateString();
        $input = ['report_date' => $date, 'version' => 0, 'intent' => 'draft',
            'rows' => ['tasks' => [['number' => 'DRAFT-12']]], 'modal_rows' => 1, 'payload_complete' => 1, 'row_editors' => ['tasks' => 1]];
        $this->post($url, $input)->assertSessionHasNoErrors();
        $revision = DB::table('data_entry_reports')->sole()->version;
        $this->get(app(DataEntryPage::class)->entryUrl(['date' => $date]))->assertOk()->assertSee('DRAFT-12')->assertSee((string) $revision);
        $this->assertDatabaseMissing('emergency_tasks', ['number' => 'DRAFT-12']);
        $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('version');
        $input['intent'] = 'completed';
        $input['version'] = $revision;
        $this->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors(['rows.tasks.0.issue_date', 'rows.tasks.0.approved_by', 'rows.tasks.0.division_id',
            'rows.tasks.0.owner', 'rows.tasks.0.reason', 'rows.tasks.0.description', 'rows.tasks.0.due_date']);
        $this->assertDatabaseHas('data_entry_reports', ['status' => 'draft']);
        $input['rows']['tasks'][0] += ['issue_date' => $date, 'division_id' => $assignment->division_id, 'approved_by' => 'Орлов',
            'owner' => 'Смирнов', 'reason' => 'Сбой', 'due_date' => $date, 'description' => 'Осмотр'];
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('emergency_tasks', ['number' => 'DRAFT-12']);
        $this->assertDatabaseHas('data_entry_reports', ['status' => 'completed', 'version' => 2]);
        $this->assertDatabaseCount('data_entry_revisions', 2);
        $input['rows']['tasks'][0]['task_id'] = EmergencyTask::where('number', 'DRAFT-12')->value('id');
        $input['rows']['tasks'][0]['description'] = 'Повторный осмотр';
        $this->post($url, [...$input, 'version' => 2, 'intent' => 'draft'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('emergency_tasks', ['number' => 'DRAFT-12', 'description' => 'Осмотр']);
        $this->post($url, [...$input, 'version' => 3])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('emergency_tasks', ['number' => 'DRAFT-12', 'description' => 'Повторный осмотр']);
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine')->get(app(DataEntryPage::class)->entryUrl(['division_id' => $assignment->division_id, 'date' => $date]))
            ->assertOk()->assertSee('DRAFT-12')->assertSee('id="emergency-entry"', false)->assertDontSee('Зарегистрированные задания');
        $journal = app(ReportJournalPage::class)->entryUrl(['division_id' => $assignment->division_id, 'archive' => DB::table('data_entry_reports')->value('id')]);
        $this->actingAs($admin, 'moonshine')->get($journal)->assertOk()->assertSee('DRAFT-12')->assertSee('Версия 2');
        $this->delete(route('moonshine.data-entry.destroy', DB::table('data_entry_reports')->sole()->id), ['version' => 4])
            ->assertRedirect()->assertSessionHasErrors('report');
        $this->assertDatabaseHas('emergency_tasks', ['number' => 'DRAFT-12', 'executor_name' => null, 'monthly_plan' => null]);
        $this->assertDatabaseCount('data_entry_revisions', 4);
    }

    public function test_archive_filters_date_drilldown_and_card_preserve_positions_without_source(): void
    {
        $this->withoutVite()->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->assertDatabaseCount('emergency_tasks', 0);
        $this->seed(EmergencyTaskSeeder::class);
        $this->assertDatabaseCount('emergency_tasks', 9);
        $period = ['from' => '2026-10-01', 'to' => '2026-10-31'];
        $url = fn (array $filters = []): string => route('dashboard.emergency', [...$period, ...$filters]);
        $this->get($url())->assertInertia(fn (Page $p) => $p->component('Emergency', false)
            ->missing('registerUrl')->where('emergency.count', 9)->has('emergency.days', 5)->has('emergency.recipients', 4)->missing('emergency.sources'));
        $this->get($url(['day' => '2026-10-22']))->assertInertia(fn (Page $p) => $p->where('emergency.count', 4)->has('emergency.days', 5));
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00 Europe/Moscow'));
        $this->get(route('dashboard.emergency', ['period' => 'month', 'recipient' => '10']))
            ->assertInertia(fn (Page $p) => $p->where('period', 'month')->where('from', '2026-10-01')->where('to', '2026-10-31')
                ->where('recipient', '10')->where('emergency.count', 4));
        $this->get($url(['search' => '138']))->assertInertia(fn (Page $p) => $p->where('emergency.count', 1)->where('emergency.rows.0.preliminary', true));
        $this->get($url(['state' => 'Выполнено']))->assertInertia(fn (Page $p) => $p->where('emergency.count', 0)->has('emergency.rows', 0));
        $id = EmergencyTask::query()->where('number', '138')->value('id');
        $this->getJson(route('dashboard.emergency.record', $id))->assertOk()
            ->assertJsonCount(4, 'positions')->assertJsonPath('positions.0.qty', null)
            ->assertJsonMissingPath('source')->assertJsonCount(0, 'updates');
        $this->getJson(route('dashboard.emergency.record', 999999))->assertNotFound();
        $this->getJson($url(['day' => '2026-11-01']))->assertUnprocessable()->assertJsonValidationErrors('day');
        $this->getJson($url(['from' => '2025-01-01']))->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_section_permission_controls_page_card_detail_and_polling_independently_of_assignment(): void
    {
        $this->seed(EmergencyTaskSeeder::class);
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-10-23 12:00 Europe/Moscow'));
        DB::table('enterprise_calendar_days')->insert(['date' => '2026-10-22', 'working' => true]);
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $assignment->division_id]);
        $url = route('dashboard.emergency');
        $detail = route('dashboard.emergency.record', EmergencyTask::query()->value('id'));
        $this->get($url)->assertRedirect(route('moonshine.login'));
        $this->actingAs($viewer, 'moonshine')->get($url)->assertRedirect(route('dashboard.overview'));
        $this->getJson($detail)->assertForbidden();
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('emergencyUrl', null)->where('emergency', null));
        DB::table('dashboard_section_grants')->insert(['division_id' => $assignment->division_id, 'section' => 'emergency']);
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('emergencyUrl', $url)
            ->where('emergencyDate', '2026-10-22')->where('emergency.count', 4));
        $this->get($url)->assertInertia(fn (Page $p) => $p->where('emergency.count', 4));
        $this->getJson($detail)->assertOk()->assertJsonPath('updateUrl', null);
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('emergency', true)->json('token');
        DB::table('dashboard_section_grants')->where('section', 'emergency')->delete();
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->assertJsonPath('emergency', false)->json('token'));
        $this->getJson($detail)->assertForbidden();
    }

    public function test_moderator_registers_only_for_assigned_division_and_cannot_change_archive_mapping(): void
    {
        $this->seed(EmergencyTaskSeeder::class);
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $other = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        $payload = ['report_date' => '2026-11-26', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1,
            'rows' => ['tasks' => [['number' => 'NEW-1', 'issue_date' => '2026-11-26', 'division_id' => $other->division_id,
                'owner' => 'Ответственный', 'reason' => 'Авария', 'description' => '<script>alert(1)</script>', 'approved_by' => 'Иванов',
                'due_date' => '2026-11-27']]]];
        $url = route('moonshine.data-entry.save', $assignment);
        $page = app(DataEntryPage::class)->getUrl();
        $this->post($url, $payload)->assertRedirect(route('moonshine.login'));
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $assignment->division_id]), 'moonshine')
            ->postJson($url, $payload)->assertForbidden();
        $entry = $this->actingAs($moderator, 'moonshine')->get($page)->assertOk();
        $html = new \DOMDocument;
        @$html->loadHTML($entry->getContent());
        $editor = (new \DOMXPath($html))->query('//*[@data-entry-rows]')->item(0);
        $this->assertNotNull($editor);
        $config = json_decode($editor->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('entries['.$assignment->id.'][rows][tasks]', $config['inputName']);
        $this->assertArrayNotHasKey('division_id', $config['defaults']);
        $this->assertSame([], $config['rows']);
        $this->postJson(route('moonshine.data-entry.save', $assignment), [])->assertUnprocessable();
        $this->postJson(route('moonshine.data-entry.save', $other), $payload)->assertForbidden();
        $this->post(route('moonshine.emergency.store'), $payload)->assertRedirect($page.'#emergency-entry')->assertSessionHasErrors('tasks');
        $row = $payload['rows']['tasks'][0];
        $this->postJson($url, [...$payload, 'rows' => ['tasks' => [[...$row, 'number' => '']]]])
            ->assertUnprocessable()->assertJsonValidationErrors('rows.tasks.0.number');
        $this->postJson($url, [...$payload, 'rows' => ['tasks' => [[...$row, 'division_id' => 999999]]]])->assertUnprocessable();
        $this->postJson($url, [...$payload, 'rows' => ['tasks' => [[...$row, 'task_id' => EmergencyTask::query()->value('id')]]]])->assertUnprocessable();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $task = EmergencyTask::query()->where('number', 'NEW-1')->firstOrFail();
        $this->assertSame($other->division_id, $task->division_id);
        $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-11-26']))->assertSee('Добавить задание')->assertDontSee('<script>alert(1)</script>', false);
        $this->postJson($url, [...$payload, 'report_date' => '2026-11-27', 'rows' => ['tasks' => [[...$row, 'number' => 'NEW-2'], $row]]])
            ->assertUnprocessable()->assertJsonValidationErrors('number');
        $this->assertDatabaseMissing('emergency_tasks', ['number' => 'NEW-2']);
        $this->putJson(route('moonshine.emergency.map', $task->id), ['division_id' => $other->division_id])->assertForbidden();
        $assignment->update(['is_active' => false]);
        $this->get($page)->assertOk()->assertDontSee('Добавить задание');
        $this->postJson($url, [...$payload, 'number' => 'NEW-2'])->assertForbidden();
    }

    public function test_assignment_publishes_all_fields_historical_dates_and_independent_names_to_journal_and_dashboard(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $division = Division::query()->create(['name' => 'ПДО']);
        $recipient = Division::query()->create(['name' => 'Цех получателя']);
        $this->actingAs($admin, 'moonshine')->putJson(route('moonshine.data-entry.assignments'), [
            'division_id' => $division->id, 'forms' => ['emergency_updates'],
        ])->assertOk();
        $assignment = DataEntryAssignment::query()->where('division_id', $division->id)->sole();
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $this->actingAs($user, 'moonshine');
        $this->get(app(DataEntryPage::class)->getUrl())->assertOk()->assertSeeText('Как у ответственного');
        $date = '2026-11-25';
        $row = ['number' => '00А-12', 'issue_date' => $date, 'approved_by' => 'Петров', 'division_id' => $recipient->id,
            'owner' => 'Котов', 'reason' => 'Нет детали', 'description' => 'Передать деталь', 'due_date' => '2026-11-30',
            'monthly_plan' => '0', 'quarterly_plan' => 0, 'product' => 'Мотор', 'part' => 'Вал', 'lead_name' => 'Ведущий А',
            'executor_name' => 'Сидоров', 'executor_phone' => '+7 (001) 000-01 доб. 03', 'shop_head' => 'Волков',
            'alternative_review' => "Строка 1\nСтрока 2", 'completion_report' => "Доклад\nДежурному"];
        $filters = ['from' => $date, 'to' => $date, 'period' => 'custom'];
        config(['data_entry.launch_date' => '2026-12-01']);
        $this->travelTo(CarbonImmutable::parse('2026-12-05 15:00 Europe/Moscow'));
        $token = $this->actingAs($admin, 'moonshine')->getJson(route('dashboard.changes'))->json('token');
        $this->actingAs($user, 'moonshine');
        $this->postJson(route('moonshine.data-entry.save', $assignment), [
            'report_date' => '2026-12-05', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1,
            'rows' => ['tasks' => [$row, [...$row, 'number' => '00А-13', 'executor_name' => '', 'monthly_plan' => '']]],
        ])->assertOk();
        $task = EmergencyTask::query()->where('number', '00А-12')->sole();
        $this->assertDatabaseHas('emergency_tasks', [...$row, 'author_id' => $user->id, 'recipient' => $recipient->name]);
        $this->assertDatabaseHas('emergency_tasks', ['number' => '00А-13', 'executor_name' => null, 'monthly_plan' => null]);
        $this->getJson(route('dashboard.emergency.record', $task))->assertForbidden();
        $this->actingAs($admin, 'moonshine');
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->getJson(route('dashboard.emergency.record', $task))->assertOk()->assertJson([...$row, 'monthly_plan' => 0]);
        $this->get(route('dashboard.emergency', [...$filters, 'search' => 'Сидоров']))->assertInertia(fn (Page $page) => $page
            ->where('emergency.count', 1)->where('emergency.rows.0.number', '00А-12')->missing('emergency.rows.0.executor_phone'));
        $this->get(route('dashboard.overview', $filters))->assertInertia(fn (Page $page) => $page->where('emergency.count', 2));
        $resource = app(EmergencyUpdateResource::class);
        $this->get($resource->getIndexPageUrl(['tab' => 'records', 'q' => 'Сидоров']))->assertOk()
            ->assertSeeText('00А-12')->assertSeeText($user->name)->assertSeeText('Опубликовано')->assertDontSeeText('00А-13');
        $this->get($resource->getIndexPageUrl(['tab' => 'records', 'kind' => 'task', 'record' => $task->id, 'action' => 'show']))
            ->assertOk()->assertSeeText('Тел. Исполнитель')->assertSeeText($row['executor_phone'])->assertSeeText('25.11.2026');
    }

    public function test_admin_can_map_archive_without_guessing_recipient_and_grant_new_section(): void
    {
        $this->seed(EmergencyTaskSeeder::class);
        $this->withoutVite()->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $task = EmergencyTask::query()->where('number', '138')->firstOrFail();
        $this->assertNull($task->division_id);
        $this->put(route('moonshine.emergency.map', $task->id), ['division_id' => $assignment->division_id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($assignment->division_id, $task->fresh()->division_id);
        $this->put(route('moonshine.dashboard.grants'), ['division_id' => $assignment->division_id, 'section' => 'emergency', 'emergency' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('dashboard_section_grants', ['division_id' => $assignment->division_id, 'section' => 'emergency']);
    }

    public function test_daily_messages_publish_atomically_preserve_previous_version_and_do_not_add_documents(): void
    {
        $this->withoutVite();
        $date = '2026-11-26';
        $this->travelTo(CarbonImmutable::parse($date.' 12:00 Europe/Moscow'));
        config(['data_entry.launch_date' => $date, 'data_entry.emergency_updates_enabled' => true]);
        DB::table('enterprise_calendar_days')->insert([['date' => $date, 'working' => true], ['date' => '2026-11-27', 'working' => true]]);
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $task = EmergencyTask::factory()->create(['division_id' => $assignment->division_id, 'issue_date' => '2026-11-25', 'due_date' => '2026-11-27',
            'positions' => [['object' => 'Материал', 'qty' => 10, 'unit' => 'м', 'due' => '2026-11-27']]]);
        $other = EmergencyTask::factory()->create();
        $future = EmergencyTask::factory()->create(['division_id' => $assignment->division_id, 'issue_date' => '2026-11-27']);
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        DB::table('dashboard_section_grants')->insert(['division_id' => $assignment->division_id, 'section' => 'emergency']);
        $this->actingAs($moderator, 'moonshine')->withServerVariables(['DASHBOARD_RECEIVED_AT' => now()->timestamp]);
        $this->get(app(DataEntryPage::class)->entryUrl(['division_id' => $assignment->division_id, 'date' => $date]))
            ->assertOk()->assertSee($task->number)->assertDontSee($other->number)->assertDontSee($future->number);
        $save = route('moonshine.data-entry.save', $assignment);
        $detail = route('dashboard.emergency.record', $task->id);
        $base = ['report_date' => $date, 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1];
        $row = ['task_id' => $task->id, 'state' => 'В работе', 'basis' => 'Доклад ответственного', 'cumulative' => 0,
            'new_due_date' => '2026-11-28', 'due_basis' => 'Указание руководителя'];
        foreach ([$other->id, $future->id] as $id) {
            $this->postJson($save, [...$base, 'rows' => ['updates' => [[...$row, 'task_id' => $id]]]])->assertUnprocessable()->assertJsonValidationErrors('rows.updates.0.task_id');
        }
        $this->postJson($save, [...$base, 'rows' => ['updates' => [$row, $row]]])->assertUnprocessable();
        $this->postJson($save, [...$base, 'rows' => ['updates' => [[...$row, 'position_number' => 2]]]])->assertUnprocessable()->assertJsonValidationErrors('rows.updates.0.position_number');
        $this->postJson($save, [...$base, 'rows' => ['updates' => [[...$row, 'due_basis' => '']]]])->assertUnprocessable()->assertJsonValidationErrors('rows.updates.0.due_basis');
        $this->postJson($save, [...$base, 'rows' => ['updates' => [[...$row, 'state' => 'Выполнено']]]])->assertUnprocessable()->assertJsonValidationErrors('rows.updates.0.actual_date');
        $this->postJson($save, [...$base, 'rows' => ['updates' => [[...$row, 'actual_date' => '2026-11-27']]]])->assertUnprocessable()->assertJsonValidationErrors('rows.updates.0.actual_date');
        $this->getJson($detail)->assertJsonPath('state', 'Нет сведений')->assertJsonCount(0, 'updates');
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $id = $this->postJson($save, [...$base, 'rows' => ['updates' => [$row]]])->assertOk()->json('id');
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->getJson($detail)->assertJsonPath('state', 'В работе')->assertJsonPath('due_date', '2026-11-28')->assertJsonCount(1, 'updates');
        $correction = [...$row, 'state' => 'Выполнено', 'actual_date' => $date, 'cumulative' => 10];
        $this->postJson($save, [...$base, 'version' => 1, 'intent' => 'draft', 'rows' => ['updates' => [$correction]]])->assertOk();
        $this->getJson($detail)->assertJsonPath('state', 'В работе')->assertJsonCount(1, 'updates');
        $this->postJson($save, [...$base, 'version' => 2, 'rows' => ['updates' => [$correction]]])->assertOk();
        $this->getJson($detail)->assertJsonPath('state', 'Выполнено')->assertJsonCount(1, 'updates')->assertJsonPath('updates.0.report_date', $date);
        $previous = '2026-11-25';
        $this->getJson(route('dashboard.emergency.record', ['id' => $task->id, 'through' => $previous]))
            ->assertOk()->assertJsonPath('state', 'Нет сведений')->assertJsonPath('due_date', '2026-11-27')->assertJsonCount(0, 'updates');
        foreach (['attention', 'quality', 'ssz'] as $section) {
            DB::table('dashboard_section_grants')->insert(['division_id' => $assignment->division_id, 'section' => $section]);
        }
        $this->getJson(route('dashboard.deviations.record', ['kind' => 'emergency', 'id' => $task->id, 'through' => $previous]))
            ->assertOk()->assertJsonPath('state', 'Нет сведений')->assertJsonCount(0, 'updates');
        foreach ([$previous => 'Открыто', $date => 'Закрыто'] as $through => $expectedStatus) {
            $issues = $this->get(route('dashboard.deviations', ['from' => $previous, 'to' => $through]))->inertiaProps('rows');
            $this->assertSame($expectedStatus, collect($issues)->where('kind', 'emergency')->firstWhere('id', $task->id)['status']);
        }
        $this->get(route('dashboard.emergency', ['from' => $previous, 'to' => $date, 'state' => 'Выполнено']))
            ->assertInertia(fn (Page $p) => $p->where('emergency.count', 1));
        $this->assertDatabaseCount('emergency_tasks', 3);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->putJson(route('moonshine.emergency.map', $task->id), ['division_id' => null])->assertUnprocessable();
        $this->assertSame($assignment->division_id, $task->fresh()->division_id);
    }
}
