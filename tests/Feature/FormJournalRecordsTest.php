<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\FanSchedulePage;
use App\MoonShine\Resources\DataEntry\AttendanceResource;
use App\MoonShine\Resources\DataEntry\EmergencyUpdateResource;
use App\MoonShine\Resources\DataEntry\FanFactResource;
use App\MoonShine\Resources\DataEntry\SafetyEventsResource;
use App\Services\Dashboard\AttendanceHistoryQuery;
use App\Services\Dashboard\EmergencyQuery;
use App\Services\Dashboard\FanScheduleWriter;
use App\Services\Dashboard\RegisterInput;
use App\Services\Dashboard\RegisterWorkbook;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\FormJournalRecords;
use App\Services\DataEntry\PublishedAttendance;
use Dom\HTMLDocument;
use Dom\XPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class FormJournalRecordsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sql_incident_without_report_can_be_found_corrected_and_removed_from_dashboard(): void
    {
        $this->withoutVite()->travelTo(now()->setDate(2026, 12, 9));
        $admin = MoonshineUser::factory()->create();
        $id = DB::table('entry_safety_events')->insertGetId([
            ...$this->incident('SQL-174'), 'position' => 0, 'historical_source' => null, 'source_label' => null,
        ]);
        $resource = app(SafetyEventsResource::class);
        $filters = ['q' => 'SQL-174', 'from' => '2026-12-01', 'to' => '2026-12-02', 'source' => 'unknown'];
        $list = $resource->getIndexPageUrl(['tab' => 'records', ...$filters]);
        $record = ['tab' => 'records', 'kind' => 'standalone', 'record' => $id, ...$filters];
        $edit = $resource->getIndexPageUrl($record);
        $dashboard = route('dashboard.safety', ['from' => '2026-12-01', 'to' => '2026-12-02']);
        $defaultTab = $this->actingAs($admin, 'moonshine')->get($resource->getIndexPageUrl())
            ->assertOk()->assertSeeText('Журнал заполнения')->assertSee('tabs-button', false);
        $this->assertMatchesRegularExpression("/tabs\(\s*'form-journal-filling',/", $defaultTab->getContent());
        $recordsTab = $this->get($list)->assertOk()->assertSeeText('SQL-174')->assertSeeText('Источник не указан');
        $this->assertMatchesRegularExpression("/tabs\(\s*'form-journal-records',/", $recordsTab->getContent());
        $show = $resource->getIndexPageUrl([...$record, 'action' => 'show'], fragment: 'journal-record');
        $this->get($show)->assertOk()->assertSeeText('Исходные обстоятельства')->assertDontSeeText('Фильтры записей')
            ->assertDontSee('name="version"', false);
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('safety.count', 1));

        $version = $this->version($this->get($edit)->assertOk());
        $url = $this->writeUrl('update', 'safety_events', 'standalone', $id, $filters);
        $this->from($edit)->put($url, ['version' => $version, 'description' => 'Исправлено по журналу'])
            ->assertRedirect($list)->assertSessionHasNoErrors();
        $this->putJson($url, ['version' => $version, 'description' => 'Устаревшая правка'])
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page
            ->where('safety.count', 1)->where('safety.timeline.0.description', 'Исправлено по журналу'));
        $history = $resource->getIndexPageUrl([...$record, 'action' => 'history']);
        $this->get($history)->assertOk()->assertSeeText($admin->name)->assertSeeText('Исправлено по журналу');
        $confirmation = $resource->getIndexPageUrl([...$record, 'action' => 'delete'], fragment: 'journal-record');
        $this->get($confirmation)->assertOk()->assertSeeText('SQL-174')->assertSeeText('2026-12-01')
            ->assertSeeText('Подтвердить удаление')->assertDontSeeText('Журнал заполнения');
        $this->deleteJson($this->writeUrl('destroy', 'safety_events', 'standalone', $id), [
            'version' => $this->token('safety_events', 'standalone', $id),
        ])->assertOk();
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('safety.count', 0));
        $this->assertDatabaseHas('form_journal_record_history', ['record_key' => 'standalone:'.$id, 'action' => 'delete', 'author_id' => $admin->id]);
    }

    public function test_publication_corrects_one_incident_preserves_the_draft_and_removes_last_row(): void
    {
        $this->withoutVite()->travelTo(now()->setDate(2026, 12, 9));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $save = route('moonshine.data-entry.save', $assignment);
        $payload = $this->payload(['rows' => ['events' => [$this->incident('P-17'), $this->incident('P-18')]]]);
        $reportId = $this->postJson($save, $payload)->assertOk()->json('id');
        $old = $this->publishedId('safety_events', 'event_number', 'P-17');
        $dashboard = route('dashboard.safety', ['from' => '2026-12-01', 'to' => '2026-12-02']);
        $this->get(app(SafetyEventsResource::class)->getIndexPageUrl(['tab' => 'records', 'q' => 'P-17']))
            ->assertOk()->assertSeeText('P-17')->assertDontSeeText('P-18');

        $working = app(DataEntryService::class)->payload(DataEntryReport::query()->findOrFail($reportId));
        $working['rows']['events'][1]['description'] = 'Неопубликованный черновик';
        $this->postJson($save, [...$payload, ...$working, 'intent' => 'draft', 'version' => 1])->assertOk();
        $url = $this->writeUrl('update', 'safety_events', 'published', $old);
        $edit = ['version' => $this->token('safety_events', 'published', $old), 'description' => 'Новая редакция'];
        $this->putJson($url, $edit)->assertOk();
        $this->putJson($url, $edit)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('safety.count', 2)
            ->where('safety.timeline.0.description', 'Исходные обстоятельства')->where('safety.timeline.1.description', 'Новая редакция'));
        $this->assertDatabaseHas('entry_safety_events', ['id' => $old, 'description' => 'Исходные обстоятельства']);
        $this->assertDatabaseHas('entry_safety_events', ['report_id' => $reportId, 'event_number' => 'P-18', 'description' => 'Неопубликованный черновик']);

        foreach (['P-17', 'P-18'] as $number) {
            $id = $this->publishedId('safety_events', 'event_number', $number);
            $this->deleteJson($this->writeUrl('destroy', 'safety_events', 'published', $id), [
                'version' => $this->token('safety_events', 'published', $id),
            ])->assertOk();
        }
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('safety.count', 0));
        $this->assertDatabaseMissing('entry_safety_events', ['report_id' => $reportId]);
        $this->assertDatabaseHas('entry_safety_events', ['id' => $old]);
        $this->assertSame(3, DB::table('form_journal_record_history')->where('form_key', 'safety_events')->count());
    }

    public function test_published_attendance_and_historical_attendance_updates_are_read_by_their_dashboards(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'attendance_daily']);
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $date = '2026-12-02';
        DB::table('entry_attendance')->insert([
            'report_date' => $date, 'division_id' => $assignment->division_id, 'plan' => 12, 'actual' => 9,
        ]);
        $read = fn () => app(PublishedAttendance::class)->period($date, $date)['totals'];
        $this->assertSame(['plan' => 12, 'actual' => 9], $read());
        $report = $this->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'values' => ['plan' => 12, 'actual' => 10, 'unexcused' => 1],
        ]))->assertOk()->json('id');
        $id = $this->publishedId('attendance_daily', 'plan', 12);
        $this->putJson($this->writeUrl('update', 'attendance_daily', 'published', $id), [
            'version' => $this->token('attendance_daily', 'published', $id), 'plan' => 13, 'actual' => 11,
        ])->assertOk();
        $this->assertSame(['plan' => 13, 'actual' => 11], $read());
        $this->assertDatabaseHas('entry_attendance', ['report_id' => $report, 'plan' => 13, 'actual' => 11]);
        $id = $this->publishedId('attendance_daily', 'plan', 13);
        $this->deleteJson($this->writeUrl('destroy', 'attendance_daily', 'published', $id), [
            'version' => $this->token('attendance_daily', 'published', $id),
        ])->assertOk();
        $this->assertNull($read());
        $this->assertDatabaseMissing('entry_attendance', ['report_id' => $report]);

        DB::table('attendance_history_meetings')->insert(['id' => 'journal-test-meeting', 'date' => $date, 'position' => 1, 'formal_reports' => 1]);
        $id = 'journal-test-fact';
        DB::table('attendance_history_facts')->insert(['id' => $id, 'meeting_id' => 'journal-test-meeting',
            'report_position' => 1, 'fact_position' => 1,
            'report' => json_encode(['unit_normalized' => 'Цех Ж', 'report_id' => 'ж']),
            'fact' => json_encode(['plan' => 30, 'fact' => 20, 'numeric_use' => true, 'source_file' => 'Архив.wav']),
        ]);
        $this->get(app(AttendanceResource::class)->getIndexPageUrl(['tab' => 'records', 'q' => 'Цех Ж']))
            ->assertOk()->assertSeeText('Архив.wav')->assertSeeText('30')->assertSeeText('20');
        $this->putJson($this->writeUrl('update', 'attendance_daily', 'archive', $id), [
            'version' => $this->token('attendance_daily', 'archive', $id), 'actual' => 25,
        ])->assertOk();
        $this->assertSame(25, app(AttendanceHistoryQuery::class)->summary($date, $date)['actual']);
        $this->deleteJson($this->writeUrl('destroy', 'attendance_daily', 'archive', $id), [
            'version' => $this->token('attendance_daily', 'archive', $id),
        ])->assertOk();
        $this->assertNull(app(AttendanceHistoryQuery::class)->summary($date, $date));
    }

    public function test_deleting_latest_incident_does_not_restore_an_earlier_copy_on_republication(): void
    {
        $this->withoutVite()->travelTo(now()->setDate(2026, 12, 9));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $save = route('moonshine.data-entry.save', $assignment);
        $input = $this->payload(['rows' => ['events' => [$this->incident('COPY-7')]]]);
        $earlier = $this->postJson($save, [...$input, 'report_date' => '2026-12-01'])->assertOk()->json('id');
        $this->postJson($save, $input)->assertOk();
        $dashboard = route('dashboard.safety', ['from' => '2026-12-01', 'to' => '2026-12-02']);
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('safety.count', 1));
        $id = $this->publishedId('safety_events', 'event_number', 'COPY-7', '2026-12-02');
        $this->deleteJson($this->writeUrl('destroy', 'safety_events', 'published', $id), [
            'version' => $this->token('safety_events', 'published', $id),
        ])->assertOk();
        $working = app(DataEntryService::class)->payload(DataEntryReport::query()->findOrFail($earlier));
        $this->postJson($save, [...$input, ...$working, 'report_date' => '2026-12-01', 'version' => 1])->assertOk();
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('safety.count', 0));
    }

    public function test_manually_registered_emergency_card_updates_only_its_registration_snapshot(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $payload = $this->payload(['rows' => ['tasks' => array_map(
            fn (string $number): array => ['number' => $number, 'issue_date' => '2026-12-02', 'division_id' => $assignment->division_id,
                'approved_by' => 'Утвердил', 'owner' => 'Ответственный', 'reason' => 'Сбой', 'description' => 'Задание', 'due_date' => '2026-12-03'],
            ['MAN-1', 'MAN-2']
        )]]);
        $save = route('moonshine.data-entry.save', $assignment);
        $id = $this->postJson($save, $payload)->assertOk()->json('id');
        $report = DataEntryReport::query()->findOrFail($id);
        $taskId = EmergencyTask::query()->where('number', 'MAN-1')->sole()->id;
        $this->putJson($this->writeUrl('update', 'emergency_updates', 'task', $taskId), [
            'version' => $this->token('emergency_updates', 'task', $taskId), 'description' => 'Исправленное задание',
        ])->assertOk();
        $this->assertSame(['Исправленное задание', 'Задание'], array_column($report->revisions()->first()->snapshot['registered_tasks'], 'description'));
        $draft = app(DataEntryService::class)->payload($report->refresh());
        $draft['rows']['tasks'][0]['executor_name'] = 'В черновике';
        $this->postJson($save, [...$payload, ...$draft, 'version' => 2, 'intent' => 'draft'])->assertOk();
        $this->putJson($this->writeUrl('update', 'emergency_updates', 'task', $taskId), [
            'version' => $this->token('emergency_updates', 'task', $taskId), 'owner' => 'Новый ответственный',
        ])->assertOk();
        $this->assertDatabaseHas('emergency_tasks', ['id' => $taskId, 'owner' => 'Новый ответственный', 'executor_name' => null]);
        $this->assertDatabaseHas('form_journal_record_history', ['record_key' => 'task:'.$taskId, 'action' => 'update']);
        $this->assertSame('В черновике', $report->revisions()->first()->snapshot['registered_tasks'][0]['executor_name']);
        $this->deleteJson($this->writeUrl('destroy', 'emergency_updates', 'task', $taskId), [
            'version' => $this->token('emergency_updates', 'task', $taskId),
        ])->assertOk();
        $this->assertSame(['MAN-2'], array_column($report->revisions()->first()->snapshot['registered_tasks'], 'number'));
        $this->assertSame(['MAN-1', 'MAN-2'], array_column($report->revisions()->where('version', 1)->first()->snapshot['registered_tasks'], 'number'));
        $working = app(DataEntryService::class)->payload($report->refresh());
        $this->postJson($save, [...$payload, ...$working, 'version' => 7])->assertOk();
        $this->assertSame(['MAN-2'], EmergencyTask::query()->whereIn('number', ['MAN-1', 'MAN-2'])->pluck('number')->all());
    }

    public function test_monthly_baseline_and_daily_fan_release_can_be_corrected_independently(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 9));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'fan_daily_fact']);
        $row = ['model' => 'F-31', 'planned_date' => '2026-12-01'];
        DB::table('fan_schedule_months')->insert(['month' => '2026-12']);
        DB::table('fan_schedule_rows')->insert([...$row, 'month' => '2026-12', 'plan' => 12, 'fact' => 3, 'actual_date' => '2026-12-01']);
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([
            'rows' => ['releases' => [['release_key' => '2026-12-01 | F-31', 'quantity' => 2]]],
        ]))->assertOk();
        $dashboard = route('dashboard.fans', ['month' => '2026-12']);
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('months.0.rows.0.fact', 5));
        $this->get(app(FanFactResource::class)->getIndexPageUrl(['tab' => 'records', 'q' => 'F-31']))
            ->assertOk()->assertSeeText('Исходный факт графика')->assertSeeText('Опубликованная форма');
        $baseline = app(FanSchedulePage::class)->baselineUrl($row['planned_date'], $row['model'], 'edit', ['q' => 'F-31']);
        $baselinePreview = app(FanSchedulePage::class)->baselineUrl($row['planned_date'], $row['model'], 'show', ['_fragment-load' => 'journal-record']);
        $this->get($baselinePreview)->assertOk()->assertSeeText('Исходный факт 3 шт.')->assertDontSee('name="version"', false);
        $version = $this->version($this->get($baseline)->assertOk()->assertSeeText('Месячный график · исходный факт'));
        $input = [...$row, 'version' => $version, 'fact' => 4, 'actual_date' => '2026-12-01'];
        $this->putJson(route('moonshine.fans.baseline'), $input)->assertOk();
        $this->putJson(route('moonshine.fans.baseline'), $input)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('months.0.rows.0.fact', 6));

        $id = $this->publishedId('fan_daily_fact', 'release_key', '2026-12-01 | F-31');
        $this->putJson($this->writeUrl('update', 'fan_daily_fact', 'published', $id), [
            'version' => $this->token('fan_daily_fact', 'published', $id), 'quantity' => 5,
        ])->assertOk();
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('months.0.rows.0.fact', 9));
        $this->assertDatabaseHas('entry_fan_facts', ['id' => $id, 'quantity' => 2]);
        $this->deleteJson(route('moonshine.fans.baseline'), [...$row,
            'version' => app(FormJournalRecords::class)->token(app(FanScheduleWriter::class)->baseline($row['planned_date'], $row['model'])),
        ])->assertOk();
        $this->get($dashboard)->assertInertia(fn (Page $page) => $page->where('months.0.rows.0.fact', 5)->where('months.0.rows.0.plan', 12));
    }

    public function test_emergency_import_cannot_restore_an_edited_or_deleted_card_and_linked_messages_are_preserved(): void
    {
        $this->withoutVite();
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        $input = [
            'number' => 'AZ-X-99', 'issue_date' => '2026-12-02', 'recipient' => 'Цех Д', 'summary' => 'Проверить привод',
            'description' => 'Задание целиком', 'source' => 'Документ Д', 'initial_state' => 'В работе',
            'positions_text' => "Привод | 1 | шт. | 2026-12-05\nВал | 2 | шт. | 2026-12-06",
        ];
        $import = app(RegisterInput::class);
        $division = Division::query()->create(['name' => 'Цех Д']);
        $fields = RegisterWorkbook::fields('emergency');
        $rows = [1 => array_values($fields), 2 => array_map(fn (string $key) => $input[$key] ?? null, array_keys($fields))];
        $import->import('emergency', $rows, false, 'Аварийные.xlsx');
        $task = EmergencyTask::query()->where('number', $input['number'])->firstOrFail();
        $task->update(['division_id' => $division->id]);
        $id = $task->id;
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'emergency_updates']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id]);
        DB::table('entry_emergency_updates')->insert(['report_id' => $report->id, 'task_id' => $id, 'position' => 0, 'position_number' => 1]);
        $list = app(EmergencyUpdateResource::class)->getIndexPageUrl(['tab' => 'records', 'q' => 'AZ-X-99', 'source' => 'excel']);
        $this->get($list)->assertOk()->assertSeeText('Аварийные.xlsx')->assertSeeText('AZ-X-99');
        $url = $this->writeUrl('update', 'emergency_updates', 'task', $id);
        $version = $this->token('emergency_updates', 'task', $id);
        $this->putJson($url, ['version' => $version, 'positions_text' => 'Другая позиция'])
            ->assertUnprocessable()->assertJsonValidationErrors('positions_text');
        $this->putJson($url, ['version' => $version, 'positions_text' => implode("\n", array_reverse(explode("\n", $input['positions_text'])))])
            ->assertUnprocessable()->assertJsonValidationErrors('positions_text');
        $this->putJson($url, ['version' => $version, 'number' => 'AZ-X-100'])->assertUnprocessable()
            ->assertJsonValidationErrors('rows.tasks.0.approved_by');
        $this->putJson($url, ['version' => $version, 'number' => 'AZ-X-100', 'description' => 'Проверить агрегат',
            'division_id' => $assignment->division_id, 'owner' => 'Иванов', 'approved_by' => 'Смирнов', 'reason' => 'Отказ', 'due_date' => '2026-12-03'])
            ->assertUnprocessable()->assertJsonValidationErrors('task');
        $this->assertSame('В работе', $task->fresh()->initial_state);
        $this->assertCount(2, $task->fresh()->positions);
        $this->putJson($url, ['version' => $version, 'number' => 'AZ-X-100', 'description' => 'Проверить агрегат',
            'division_id' => $task->division_id, 'owner' => 'Иванов', 'approved_by' => 'Смирнов', 'reason' => 'Отказ', 'due_date' => '2026-12-03'])->assertOk();
        $this->assertSame('Проверить агрегат', app(EmergencyQuery::class)->record($id)['summary']);
        $this->assertImportBlocked($import, $rows);
        $this->deleteJson($this->writeUrl('destroy', 'emergency_updates', 'task', $id), [
            'version' => $this->token('emergency_updates', 'task', $id),
        ])->assertOk();
        $this->assertImportBlocked($import, $rows);
        $this->getJson(route('dashboard.emergency.record', $id))->assertNotFound();
        $this->assertDatabaseHas('entry_emergency_updates', ['task_id' => $id, 'position_number' => 1]);
        $this->assertSoftDeleted($task);
    }

    public function test_moderator_can_read_filling_journal_but_cannot_access_records_or_write_directly(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        $id = DB::table('entry_safety_events')->insertGetId([...$this->incident('PRIVATE-1'), 'position' => 0]);
        $resource = app(SafetyEventsResource::class);
        $this->actingAs($user, 'moonshine')->get($resource->getIndexPageUrl())->assertOk()
            ->assertDontSee('form-journal-records', false)->assertDontSee('tab=records');
        $this->get($resource->getIndexPageUrl(['tab' => 'records']))->assertForbidden();
        $this->putJson($this->writeUrl('update', 'safety_events', 'standalone', $id))->assertForbidden();
        $this->deleteJson($this->writeUrl('destroy', 'safety_events', 'standalone', $id))->assertForbidden();
        $this->putJson(route('moonshine.fans.baseline'))->assertForbidden();
        $this->assertDatabaseEmpty('form_journal_record_history');
    }

    public function test_journal_paginates_matching_records_and_keeps_filters_on_page_links(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        DB::table('entry_safety_events')->insert(array_map(fn (int $number): array => [
            ...$this->incident('PAGE-'.$number), 'position' => 0, 'historical_division_id' => $assignment->division_id,
        ], range(101, 131)));
        $resource = app(SafetyEventsResource::class);
        $filters = ['tab' => 'records', 'q' => 'PAGE-', 'unit' => $assignment->division_id, 'source' => 'external'];
        $first = $resource->getIndexPageUrl($filters);
        $next = $resource->getIndexPageUrl([...$filters, 'records_page' => 2]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->get($first)
            ->assertOk()->assertSeeText('PAGE-131')->assertDontSeeText('PAGE-101')->assertSee($next);
        $this->get($next)->assertOk()->assertSeeText('PAGE-101')->assertDontSeeText('PAGE-131');
    }

    private function assertImportBlocked(RegisterInput $import, array $rows): void
    {
        try {
            $import->import('emergency', $rows, true, 'Повтор.xlsx');
            $this->fail('Повторная загрузка исправленной записи должна остановиться.');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('исправлено или удалено', $error->errors()['workbook'][0]);
        }
    }

    private function incident(string $number): array
    {
        return ['event_number' => $number, 'event_date' => '2026-12-01', 'description' => 'Исходные обстоятельства',
            'severity' => 'Травма', 'equipment' => 'Станок', 'causes' => 'Износ', 'measures' => 'Осмотр', 'source_label' => 'Акт осмотра'];
    }

    private function payload(array $fields): array
    {
        return ['report_date' => '2026-12-02', 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1, ...$fields];
    }

    private function writeUrl(string $action, string $form, string $kind, int|string $record, array $filters = []): string
    {
        return route('moonshine.form-journal.'.$action, [...compact('form', 'kind', 'record'), ...$filters]);
    }

    private function token(string $form, string $kind, int|string $id): string
    {
        $records = app(FormJournalRecords::class);

        return $records->token($records->record($form, $kind, (string) $id));
    }

    private function version(TestResponse $response): string
    {
        $input = new XPath(HTMLDocument::createFromString($response->getContent(), LIBXML_NOERROR));
        $version = $input->evaluate('string(//*[local-name()="input"][@name="version"]/@value)');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $version);

        return $version;
    }

    private function publishedId(string $form, string $field, string|int $value, string $date = '2026-12-02'): int
    {
        return app(FormJournalRecords::class)->published($form)->where('e.'.$field, $value)->where('r.report_date', $date)->value('e.id');
    }
}
