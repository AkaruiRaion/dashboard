<?php

namespace Tests\Feature;

use App\Models\DataEntry\AttendanceEntry;
use App\Models\DataEntry\SafetyEvent;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\DivisionFormAssignmentsPage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Resources\DataEntry\AttendanceResource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DataEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_delete_a_report_with_its_revisions_and_publications_from_the_journal(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $payload = $this->payload(['intent' => 'completed', 'values' => ['plan' => 10, 'actual' => 8, 'unexcused' => 1]]);
        $this->postJson($this->saveUrl($assignment), $payload)->assertSuccessful();
        $report = DataEntryReport::query()->sole();
        $this->postJson($this->saveUrl($assignment), [...$payload, 'version' => 1])->assertSuccessful();
        $this->postJson($this->saveUrl($assignment), [...$payload, 'report_date' => '2026-10-02'])->assertSuccessful();

        $delete = route('moonshine.data-entry.destroy', $report);
        $journal = app(ReportJournalPage::class)->entryUrl(['division_id' => $assignment->division_id, 'date' => $payload['report_date']]);
        $this->get($journal)->assertOk()->assertSee($delete, false)->assertSee('Удалить запись');
        $this->get(app(AttendanceResource::class)->getIndexPageUrl())->assertOk()->assertSee($delete, false);
        $this->deleteJson($delete, ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertDatabaseCount('form_versions', 3);
        $this->delete($delete, ['version' => 2])->assertRedirect($journal);
        $this->assertDatabaseMissing('data_entry_reports', ['id' => $report->id]);
        $this->assertDatabaseMissing('data_entry_revisions', ['report_id' => $report->id]);
        $this->assertDatabaseCount('form_versions', 1);
        $this->assertDatabaseCount('published_report_forms', 1);
        $this->assertDatabaseCount('entry_attendance', 2);
        $this->assertSame('2026-10-02', DataEntryReport::query()->sole()->report_date->toDateString());
    }

    public function test_only_an_administrator_can_delete_even_a_draft_from_their_own_division(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user, ['values' => ['plan' => 10]]);
        $delete = route('moonshine.data-entry.destroy', $report);
        $this->actingAs($user, 'moonshine')->get(app(AttendanceResource::class)->getIndexPageUrl())
            ->assertOk()->assertDontSee($delete, false);
        $this->delete($delete, ['version' => 1])->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->viewer()->create(), 'moonshine')
            ->delete($delete, ['version' => 1])->assertForbidden();
        $this->assertDatabaseHas('entry_attendance', ['report_id' => $report->id]);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->delete($delete, ['version' => 1])->assertRedirect();
        $this->assertDatabaseCount('entry_attendance', 0);
    }

    public function test_guest_cannot_save_a_report(): void
    {
        $assignment = DataEntryAssignment::factory()->create();

        $this->post($this->saveUrl($assignment), $this->payload())
            ->assertRedirect(route('moonshine.login'));

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_user_without_a_division_cannot_save_a_report(): void
    {
        $user = $this->ordinaryUser();
        $assignment = DataEntryAssignment::factory()->create();

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_user_cannot_write_another_divisions_report_by_forging_the_division(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $otherDivision = Division::query()->create(['name' => 'Другое подразделение']);
        $user = $this->ordinaryUser($otherDivision);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'division_id' => $otherDivision->id,
        ]))->assertForbidden();

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_user_cannot_save_a_disabled_form_assignment(): void
    {
        $assignment = DataEntryAssignment::factory()->inactive()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_incomplete_draft_is_saved_with_author_and_revision(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'values' => ['plan' => 120],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $report = DataEntryReport::query()->sole();
        $this->assertDatabaseHas('data_entry_reports', [
            'id' => $report->id, 'assignment_id' => $assignment->id, 'status' => 'draft',
            'version' => 1, 'created_by' => $user->id, 'updated_by' => $user->id,
            'completed_at' => null,
        ]);
        $this->assertSame(120, AttendanceEntry::query()->sole()->plan);
        $this->assertSame('2026-10-01', $report->report_date->toDateString());
        $this->assertDatabaseHas('data_entry_revisions', [
            'report_id' => $report->id, 'version' => 1, 'status' => 'draft', 'user_id' => $user->id,
        ]);
    }

    public function test_completed_report_is_immediately_saved_without_moderation(): void
    {
        $this->freezeSecond();
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'values' => ['plan' => 10, 'actual' => 8, 'unexcused' => 1, 'comment' => 'Проверено'],
        ]))->assertSuccessful()->assertJsonPath('status', 'completed')->assertJsonPath('version', 1);

        $report = DataEntryReport::query()->sole();
        $this->assertSame('completed', $report->status);
        $this->assertTrue($report->completed_at->equalTo(now()));
        $this->assertSame(['plan' => 10, 'actual' => 8, 'absent' => 2, 'unexcused' => 1], AttendanceEntry::query()->where('report_id', $report->id)->sole()->only(['plan', 'actual', 'absent', 'unexcused']));
        $this->assertSame('Проверено', $report->revisions->sole()->snapshot['values']['comment']);
    }

    public function test_completed_report_can_be_corrected_as_a_draft_with_a_new_revision(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user, [
            'status' => 'completed', 'completed_at' => now(),
            'values' => ['plan' => 10, 'actual' => 8, 'absent' => 2, 'unexcused' => 1],
        ]);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'version' => 1, 'values' => ['plan' => 11],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('data_entry_reports', 1);
        $this->assertDatabaseHas('data_entry_reports', [
            'id' => $report->id, 'status' => 'draft', 'version' => 2, 'completed_at' => null,
        ]);
        $this->assertSame(11, AttendanceEntry::query()->sole()->plan);
        $this->assertDatabaseHas('data_entry_revisions', [
            'report_id' => $report->id, 'version' => 2, 'status' => 'draft', 'user_id' => $user->id,
        ]);
    }

    public function test_stale_form_does_not_overwrite_saved_values_or_create_a_revision(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user, ['values' => ['plan' => 10]]);
        $before = $report->fresh()->getAttributes();

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'version' => 0, 'values' => ['plan' => 999],
        ]))->assertUnprocessable()->assertJsonValidationErrors('version');

        $this->assertSame($before, $report->fresh()->getAttributes());
        $this->assertSame(10, AttendanceEntry::query()->sole()->plan);
        $this->assertDatabaseCount('data_entry_reports', 1);
        $this->assertDatabaseCount('data_entry_revisions', 0);
    }

    public function test_same_assignment_can_have_an_independent_report_for_another_date(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $this->report($assignment, $user);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'report_date' => '2026-10-02',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('data_entry_reports', 2);
    }

    public function test_missing_required_values_cannot_be_marked_completed(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed',
        ]))->assertUnprocessable()->assertJsonValidationErrors([
            'values.plan', 'values.actual', 'values.unexcused',
        ]);

        $this->assertDatabaseCount('data_entry_reports', 0);
        $this->assertDatabaseCount('data_entry_revisions', 0);
    }

    #[DataProvider('invalidAttendance')]
    public function test_invalid_attendance_is_rejected_without_saving(array $values, string $error): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'values' => $values,
        ]))->assertUnprocessable()->assertJsonValidationErrors($error);

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidAttendance(): array
    {
        return [
            'actual exceeds plan' => [['plan' => 10, 'actual' => 11, 'absent' => 0, 'unexcused' => 0], 'values.actual'],
            'unexcused exceeds absent' => [['plan' => 10, 'actual' => 9, 'absent' => 1, 'unexcused' => 2], 'values.unexcused'],
            'negative headcount' => [['plan' => -1, 'actual' => 0, 'unexcused' => 0], 'values.plan'],
            'zero plan' => [['plan' => 0, 'actual' => 0, 'absent' => 0, 'unexcused' => 0], 'values.plan'],
            'absence balance' => [['plan' => 10, 'actual' => 8, 'absent' => 1, 'unexcused' => 1], 'values.absent'],
            'fractional headcount' => [['plan' => 10.5, 'actual' => 9, 'absent' => 1, 'unexcused' => 0], 'values.plan'],
            'non numeric headcount' => [['plan' => 'many', 'actual' => 9, 'absent' => 1, 'unexcused' => 0], 'values.plan'],
        ];
    }

    public function test_draft_still_rejects_invalid_numeric_values(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'values' => ['plan' => -1],
        ]))->assertUnprocessable()->assertJsonValidationErrors('values.plan');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_safety_journal_does_not_accept_empty_confirmations(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed',
            'no_events' => ['events' => true],
        ]))->assertRedirect()->assertSessionHasErrors('rows.events');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_every_empty_table_requires_its_own_no_events_mark_before_completion(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed',
            'no_events' => [],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.events');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_completed_report_saves_typed_rows_and_revision_snapshot(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);
        $row = ['severity' => 'Лёгкая', 'equipment' => 'Станок', 'causes' => 'Износ', 'measures' => 'Заменить деталь', 'source_label' => 'Акт осмотра', 'event_number' => 'Заказ 12', 'event_date' => '2026-10-01', 'description' => 'Проверка'];

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'rows' => ['events' => [$row]],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $report = DataEntryReport::query()->sole();
        $entry = SafetyEvent::query()->where('report_id', $report->id)->sole();
        $this->assertDatabaseHas('entry_safety_events', ['report_id' => $report->id, ...$row]);
        $this->assertSame('completed', $report->status);
        $this->assertEquals(['_row_id' => $entry->id, ...$row], array_filter($report->revisions->sole()->snapshot['rows']['events'][0], fn ($value) => $value !== null));
    }

    #[DataProvider('invalidTableValues')]
    public function test_invalid_table_values_are_rejected(string $formKey, string $tableKey, array $row, string $error): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => $formKey]);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'rows' => [$tableKey => [$row]],
        ]))->assertUnprocessable()->assertJsonValidationErrors($error);

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: string}>
     */
    public static function invalidTableValues(): array
    {
        return [
            'invalid date' => ['safety_events', 'events', ['event_date' => 'invalid'], 'rows.events.0.event_date'],
        ];
    }

    public function test_admin_can_assign_and_disable_forms_without_deleting_existing_reports(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();
        $report = $this->report($assignment, $admin);

        $this->actingAs($admin, 'moonshine')->put(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['fan_daily_fact'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('data_entry_assignments', ['id' => $assignment->id, 'is_active' => false]);
        $this->assertDatabaseHas('data_entry_assignments', [
            'division_id' => $assignment->division_id, 'form_key' => 'fan_daily_fact', 'is_active' => true,
        ]);
        $this->assertModelExists($report);
    }

    public function test_retired_forms_cannot_be_assigned_or_saved_and_archived_reports_remain_readable(): void
    {
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine');
        foreach (['ssz_plan', 'ssz_fact', 'quality_act_link'] as $key) {
            $assignment = DataEntryAssignment::factory()->create(['form_key' => $key]);
            $report = $this->report($assignment, $admin);
            $this->putJson(route('moonshine.data-entry.assignments'), ['division_id' => $assignment->division_id, 'forms' => [$key]])
                ->assertUnprocessable()->assertJsonValidationErrors('forms.0');
            $this->postJson($this->saveUrl($assignment), $this->payload())->assertNotFound();
            $this->get(app(ReportJournalPage::class)->entryUrl(['archive' => $report->id, 'division_id' => $assignment->division_id]))
                ->assertOk()->assertSee(config("data_entry.archived_forms.$key.title"));
            $this->delete(route('moonshine.data-entry.destroy', $report), ['version' => $report->version])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertModelMissing($report);
        }
    }

    public function test_non_admin_cannot_change_form_assignments(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->put(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['fan_daily_fact'],
        ])->assertForbidden();

        $this->assertDatabaseHas('data_entry_assignments', ['id' => $assignment->id, 'is_active' => true]);
        $this->assertDatabaseCount('data_entry_assignments', 1);
    }

    public function test_unknown_form_assignment_is_rejected_without_disabling_current_assignments(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();

        $this->actingAs($admin, 'moonshine')->putJson(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['nonexistent-form'],
        ])->assertUnprocessable()->assertJsonValidationErrors('forms.0');

        $this->assertDatabaseHas('data_entry_assignments', ['id' => $assignment->id, 'is_active' => true]);
        $this->assertDatabaseCount('data_entry_assignments', 1);
    }

    public function test_legacy_form_cannot_be_opened_saved_or_assigned(): void
    {
        $legacy = DataEntryAssignment::factory()->create(['form_key' => 'equipment']);
        $user = $this->ordinaryUser($legacy->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($legacy), $this->payload())
            ->assertNotFound();
        $this->get($this->pageUrl())->assertOk()->assertDontSee($this->saveUrl($legacy), false);
        $this->assertDatabaseCount('data_entry_reports', 0);

        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine')->putJson(route('moonshine.data-entry.assignments'), [
            'division_id' => $legacy->division_id, 'forms' => ['equipment'],
        ])->assertUnprocessable()->assertJsonValidationErrors('forms.0');
    }

    public function test_attachments_and_comments_are_rejected_without_saving(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'attachments' => [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')],
            'note' => 'Старый комментарий',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['attachments', 'note']);

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_data_entry_page_shows_only_assigned_forms_and_does_not_create_empty_reports(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->get($this->pageUrl())
            ->assertSee('Явочная численность')->assertSee('Не заполнено')
            ->assertDontSee('Журнал происшествий');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_data_entry_page_does_not_expose_reports_from_another_division(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $foreign = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $foreignUser = $this->ordinaryUser($foreign->division);
        $this->report($foreign, $foreignUser);

        $this->actingAs($user, 'moonshine')->get($this->pageUrl([
            'division_id' => $foreign->division_id, 'form' => $foreign->id,
        ]))->assertForbidden();
    }

    public function test_user_cannot_forge_report_status_author_or_assignment(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $other = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'assignment_id' => $other->id, 'status' => 'completed',
            'created_by' => 999, 'updated_by' => 999, 'completed_at' => '2026-10-01 10:00:00',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('data_entry_reports', [
            'assignment_id' => $assignment->id, 'status' => 'draft',
            'created_by' => $user->id, 'updated_by' => $user->id, 'completed_at' => null,
        ]);
        $this->assertDatabaseCount('data_entry_reports', 1);
    }

    #[DataProvider('invalidPayloads')]
    public function test_unexpected_or_malformed_payload_is_rejected(array $overrides, string $error): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload($overrides))
            ->assertUnprocessable()->assertJsonValidationErrors($error);

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'unsupported moderation status' => [['intent' => 'accepted'], 'intent'],
            'invalid date' => [['report_date' => '2026-02-30'], 'report_date'],
            'negative version' => [['version' => -1], 'version'],
            'injected calculated value' => [['values' => ['delta' => 500]], 'values'],
            'unknown table' => [['rows' => ['secret' => [['amount' => 1]]]], 'rows'],
            'unknown no events table' => [['no_events' => ['secret' => true]], 'no_events'],
        ];
    }

    public function test_no_events_mark_cannot_hide_existing_rows(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'rows' => ['events' => [['event_number' => 'Изделие']]], 'no_events' => ['events' => true],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.events');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_page_restores_saved_report_when_assignment_and_report_ids_differ(): void
    {
        DataEntryAssignment::factory()->create();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user);
        SafetyEvent::query()->create([
            'report_id' => $report->id, 'position' => 0, 'event_number' => 'НК-86',
        ]);

        $response = $this->actingAs($user, 'moonshine')->get($this->pageUrl());

        $response->assertOk()->assertSee('НК-86')->assertSee('Черновик')
            ->assertSee('data-entry-column="event_number"', false)
            ->assertSee('value="draft"', false)->assertSee('value="completed"', false)
            ->assertDontSee('name="note"', false)->assertDontSee('name="attachments[]"', false);
        $this->assertNotSame($assignment->id, $report->id);
    }

    public function test_moonshine_one_based_row_indexes_are_normalized_in_saved_order(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'rows' => ['events' => [1 => ['event_number' => 'Первое изделие'], 3 => ['event_number' => 'Второе изделие']]],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $rows = SafetyEvent::query()->whereNotNull('report_id')->orderBy('position')->get();
        $this->assertSame([0, 1], $rows->pluck('position')->all());
        $this->assertSame(['Первое изделие', 'Второе изделие'], $rows->pluck('event_number')->all());
    }

    public function test_named_row_indexes_are_rejected(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'rows' => ['events' => ['foo' => ['event_number' => 'Изделие']]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.events');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_truncated_form_payload_is_rejected_without_saving(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $payload = $this->payload();
        unset($payload['payload_complete']);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('payload_complete');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_admin_uses_a_separate_assignment_page_and_keeps_data_entry_forms(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();

        $response = $this->actingAs($admin, 'moonshine')->get($this->pageUrl(['division_id' => $assignment->division_id]));

        $response->assertOk()->assertDontSee('Сохранить назначения');
        $this->get(app(DivisionFormAssignmentsPage::class)->divisionUrl($assignment->division_id))
            ->assertOk()->assertSee('Сохранить назначения')
            ->assertSee('name="_method"', false)->assertSee('value="PUT"', false);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//input[@name="entries['.$assignment->id.'][payload_complete]" and @value="1"]')->length);
    }

    private function ordinaryUser(?Division $division = null): MoonshineUser
    {
        return MoonshineUser::factory()->moderator()->create([
            'division_id' => $division?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function report(DataEntryAssignment $assignment, MoonshineUser $user, array $attributes = []): DataEntryReport
    {
        $values = $attributes['values'] ?? [];
        unset($attributes['values']);
        $report = DataEntryReport::factory()->create(array_replace([
            'assignment_id' => $assignment->id, 'report_date' => '2026-10-01',
            'status' => 'draft', 'version' => 1, 'no_events' => [],
            'created_by' => $user->id, 'updated_by' => $user->id,
        ], $attributes));
        if ($values !== []) {
            AttendanceEntry::query()->create(['report_id' => $report->id, ...$values]);
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'report_date' => '2026-10-01', 'version' => 0, 'intent' => 'draft',
            'values' => [], 'rows' => [], 'no_events' => [], 'payload_complete' => 1,
        ], $overrides);
    }

    private function saveUrl(DataEntryAssignment $assignment): string
    {
        return route('moonshine.data-entry.save', $assignment);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function pageUrl(array $query = []): string
    {
        return app(DataEntryPage::class)->getUrl().'?'.http_build_query(array_replace([
            'date' => '2026-10-01',
        ], $query));
    }
}
