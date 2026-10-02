<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryAttachment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DataEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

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
            'values' => ['plan' => 120], 'note' => 'Данные явки уточняются',
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $report = DataEntryReport::query()->sole();
        $this->assertDatabaseHas('data_entry_reports', [
            'id' => $report->id, 'assignment_id' => $assignment->id, 'status' => 'draft',
            'version' => 1, 'created_by' => $user->id, 'updated_by' => $user->id,
            'note' => 'Данные явки уточняются', 'completed_at' => null,
        ]);
        $this->assertSame(120, $report->values['plan']);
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
            'intent' => 'completed', 'values' => ['plan' => 10, 'actual' => 8, 'unexcused' => 1],
        ]))->assertSuccessful()->assertJsonPath('status', 'completed')->assertJsonPath('version', 1);

        $report = DataEntryReport::query()->sole();
        $this->assertSame('completed', $report->status);
        $this->assertTrue($report->completed_at->equalTo(now()));
        $this->assertSame(['plan' => 10, 'actual' => 8, 'unexcused' => 1], $report->values);
        $this->assertSame('completed', $report->revisions->sole()->status);
    }

    public function test_completed_report_can_be_corrected_as_a_draft_with_a_new_revision(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user, [
            'status' => 'completed', 'completed_at' => now(),
            'values' => ['plan' => 10, 'actual' => 8, 'unexcused' => 1],
        ]);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'version' => 1, 'values' => ['plan' => 11],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseCount('data_entry_reports', 1);
        $this->assertDatabaseHas('data_entry_reports', [
            'id' => $report->id, 'status' => 'draft', 'version' => 2, 'completed_at' => null,
        ]);
        $this->assertSame(11, $report->fresh()->values['plan']);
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
            'actual exceeds plan' => [['plan' => 10, 'actual' => 11, 'unexcused' => 0], 'values.actual'],
            'unexcused exceeds absent' => [['plan' => 10, 'actual' => 9, 'unexcused' => 2], 'values.unexcused'],
            'negative headcount' => [['plan' => -1, 'actual' => 0, 'unexcused' => 0], 'values.plan'],
            'fractional headcount' => [['plan' => 10.5, 'actual' => 9, 'unexcused' => 0], 'values.plan'],
            'non numeric headcount' => [['plan' => 'many', 'actual' => 9, 'unexcused' => 0], 'values.plan'],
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

    public function test_tables_can_be_completed_with_explicit_no_events_marks(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'values' => ['responsible' => 'Иванов', 'shift' => 'За сутки'],
            'no_events' => ['defects' => true, 'removals' => true, 'claims' => true],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $report = DataEntryReport::query()->sole();
        $this->assertSame('completed', $report->status);
        $this->assertSame(['defects' => true, 'removals' => true, 'claims' => true], $report->no_events);
        $this->assertDatabaseCount('data_entry_rows', 0);
    }

    public function test_every_empty_table_requires_its_own_no_events_mark_before_completion(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'values' => ['responsible' => 'Иванов', 'shift' => 'За сутки'],
            'no_events' => ['defects' => true, 'removals' => true],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.claims');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_plan_shortfall_requires_reason_and_recovery_deadline(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'values' => ['responsible' => 'Петров', 'shift' => 'За сутки'],
            'rows' => ['plan' => [['item' => 'Двигатель', 'plan' => 10, 'fact' => 8]]],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['rows.plan.0.reason', 'rows.plan.0.deadline']);

        $this->assertDatabaseCount('data_entry_reports', 0);
        $this->assertDatabaseCount('data_entry_rows', 0);
    }

    public function test_completed_plan_saves_typed_rows_and_revision_snapshot(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $user = $this->ordinaryUser($assignment->division);
        $row = [
            'item' => 'Двигатель', 'plan' => 10, 'fact' => 8,
            'reason' => 'Ожидание комплектующих', 'deadline' => '2026-10-05',
        ];

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'intent' => 'completed', 'values' => ['responsible' => 'Петров', 'shift' => 'За сутки'],
            'rows' => ['plan' => [$row]],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $report = DataEntryReport::query()->sole();
        $this->assertSame($row, $report->rows->sole()->data);
        $this->assertSame('plan', $report->rows->sole()->table_key);
        $this->assertSame('completed', $report->status);
        $this->assertSame($row, $report->revisions->sole()->snapshot['rows']['plan'][0]);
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
            'percentage above 100' => ['schedules', 'schedule', ['plan' => 101], 'rows.schedule.0.plan'],
            'negative decimal' => ['purchases', 'supplies', ['plan' => -0.1], 'rows.supplies.0.plan'],
            'unknown select choice' => ['trials', 'engines', ['state' => 'approved'], 'rows.engines.0.state'],
            'finish before start' => ['research', 'research', ['start' => '2026-10-05', 'deadline' => '2026-10-04'], 'rows.research.0.deadline'],
        ];
    }

    public function test_admin_can_assign_and_disable_forms_without_deleting_existing_reports(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();
        $report = $this->report($assignment, $admin);

        $this->actingAs($admin, 'moonshine')->put(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['production'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('data_entry_assignments', ['id' => $assignment->id, 'is_active' => false]);
        $this->assertDatabaseHas('data_entry_assignments', [
            'division_id' => $assignment->division_id, 'form_key' => 'production', 'is_active' => true,
        ]);
        $this->assertModelExists($report);
    }

    public function test_non_admin_cannot_change_form_assignments(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->put(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['production'],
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

    public function test_upload_is_stored_on_private_disk_and_linked_to_the_saved_report(): void
    {
        Storage::fake('local');
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'attachments' => [UploadedFile::fake()->create('report.pdf', 10, 'application/pdf')],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $attachment = DataEntryAttachment::query()->sole();
        $this->assertSame('local', $attachment->disk);
        $this->assertSame('report.pdf', $attachment->original_name);
        $this->assertSame($user->id, $attachment->uploaded_by);
        $this->assertSame(DataEntryReport::query()->sole()->id, $attachment->report_id);
        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_user_cannot_download_another_divisions_attachment(): void
    {
        Storage::fake('local');
        $assignment = DataEntryAssignment::factory()->create();
        $owner = $this->ordinaryUser($assignment->division);
        $attachment = $this->attachment($this->report($assignment, $owner), $owner);
        Storage::disk('local')->put($attachment->path, 'private');
        $otherDivision = Division::query()->create(['name' => 'Другой цех']);
        $user = $this->ordinaryUser($otherDivision);

        $this->actingAs($user, 'moonshine')->get(route('moonshine.data-entry.attachment', $attachment))
            ->assertForbidden();

        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_authorized_user_can_download_own_divisions_attachment(): void
    {
        Storage::fake('local');
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $attachment = $this->attachment($this->report($assignment, $user), $user);
        Storage::disk('local')->put($attachment->path, 'private');

        $this->actingAs($user, 'moonshine')->get(route('moonshine.data-entry.attachment', $attachment))
            ->assertDownload('report.pdf');

        Storage::disk('local')->assertExists($attachment->path);
    }

    public function test_data_entry_page_shows_only_assigned_forms_and_does_not_create_empty_reports(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        DataEntryAssignment::factory()->create(['form_key' => 'research']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->get($this->pageUrl())
            ->assertSee('Явочная численность')->assertSee('Не заполнено')
            ->assertDontSee('Двигатели на исследовании ЛНиК');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_data_entry_page_does_not_expose_reports_from_another_division(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $user = $this->ordinaryUser($assignment->division);
        $foreign = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $foreignUser = $this->ordinaryUser($foreign->division);
        $this->report($foreign, $foreignUser, ['note' => 'Конфиденциальный отчёт другого цеха']);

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
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'rows' => ['plan' => [['item' => 'Изделие']]], 'no_events' => ['plan' => true],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.plan');

        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_page_restores_saved_report_when_assignment_and_report_ids_differ(): void
    {
        DataEntryAssignment::factory()->create();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user, [
            'values' => ['responsible' => 'Петров', 'shift' => 'За сутки'],
            'note' => '<script>alert("note")</script>',
        ]);
        $report->rows()->create([
            'table_key' => 'plan', 'position' => 0, 'data' => ['item' => 'НК-86', 'plan' => 12, 'fact' => 12],
        ]);
        $this->attachment($report, $user);
        $report->revisions()->create([
            'version' => 1, 'status' => 'draft', 'user_id' => $user->id, 'snapshot' => ['note' => 'Версия'],
        ]);

        $response = $this->actingAs($user, 'moonshine')->get($this->pageUrl(['form' => $assignment->id]));

        $response->assertSee('Петров')->assertSee('НК-86')->assertSee('report.pdf')
            ->assertDontSee('История сохранений')->assertSee('Черновик')
            ->assertSee('data-entry-column="item"', false)
            ->assertSee('value="draft"', false)->assertSee('value="completed"', false)
            ->assertDontSee('name="note"', false)->assertDontSee('name="attachments[]"', false)
            ->assertDontSee('<script>alert("note")</script>', false);
        $this->assertNotSame($assignment->id, $report->id);
    }

    #[DataProvider('allFormEditors')]
    public function test_each_configured_editor_renders_native_moonshine_fields(string $formKey, string $inputName): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => $formKey]);
        $user = $this->ordinaryUser($assignment->division);
        $report = $this->report($assignment, $user);
        foreach (config('data_entry.forms.'.$formKey.'.tables') as $key => $table) {
            $report->rows()->create(['table_key' => $key, 'position' => 0, 'data' => []]);
        }

        $response = $this->actingAs($user, 'moonshine')->get($this->pageUrl(['form' => $assignment->id]));
        if (str_starts_with($inputName, 'rows[')) {
            preg_match('/\\[([^\\]]+)\\]$/', $inputName, $matches);
            $response->assertSee('data-entry-column="'.$matches[1].'"', false)
                ->assertSee('Подтвердить')->assertSee('Добавить строку');
        } else {
            $inputName = preg_replace('/^([^\\[]+)/', 'entries['.$assignment->id.'][$1]', $inputName);
            $response->assertSee('name="'.$inputName.'"', false);
        }
        $response->assertSee('Сохранить черновик');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function allFormEditors(): array
    {
        return [
            'attendance' => ['attendance', 'values[plan]'],
            'quality' => ['quality', 'rows[defects][${index0}][product]'],
            'production' => ['production', 'rows[plan][${index0}][item]'],
            'availability' => ['availability', 'rows[resources][${index0}][item]'],
            'trials' => ['trials', 'rows[engines][${index0}][engine]'],
            'emergency' => ['emergency', 'rows[tasks][${index0}][number]'],
            'technical' => ['technical', 'rows[issues][${index0}][number]'],
            'schedules' => ['schedules', 'rows[schedule][${index0}][item]'],
            'research' => ['research', 'rows[research][${index0}][engine]'],
            'equipment' => ['equipment', 'rows[repairs][${index0}][item]'],
            'purchases' => ['purchases', 'rows[supplies][${index0}][item]'],
            'nomenclature' => ['nomenclature', 'rows[nomenclature][${index0}][item]'],
            'sales' => ['sales', 'rows[sales][${index0}][item]'],
            'service' => ['service', 'rows[service][${index0}][item]'],
        ];
    }

    public function test_moonshine_one_based_row_indexes_are_normalized_in_saved_order(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->post($this->saveUrl($assignment), $this->payload([
            'rows' => ['plan' => [1 => ['item' => 'Первое изделие'], 3 => ['item' => 'Второе изделие']]],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $rows = DataEntryReport::query()->sole()->rows;
        $this->assertSame([0, 1], $rows->pluck('position')->all());
        $this->assertSame(['Первое изделие', 'Второе изделие'], $rows->pluck('data.item')->all());
    }

    public function test_named_row_indexes_are_rejected(): void
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'production']);
        $user = $this->ordinaryUser($assignment->division);

        $this->actingAs($user, 'moonshine')->postJson($this->saveUrl($assignment), $this->payload([
            'rows' => ['plan' => ['foo' => ['item' => 'Изделие']]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('rows.plan');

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

    public function test_admin_can_open_assignment_controls_on_the_same_data_entry_page(): void
    {
        $assignment = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();

        $response = $this->actingAs($admin, 'moonshine')->get($this->pageUrl(['division_id' => $assignment->division_id]));

        $response->assertSee('Назначение форм')->assertSee('Сохранить назначения')
            ->assertSee('name="_method"', false)->assertSee('value="PUT"', false);
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//input[@name="entries['.$assignment->id.'][payload_complete]" and @value="1"]')->length);
    }

    private function ordinaryUser(?Division $division = null): MoonshineUser
    {
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Внесение данных']);

        return MoonshineUser::factory()->create([
            'moonshine_user_role_id' => $role->id, 'division_id' => $division?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function report(DataEntryAssignment $assignment, MoonshineUser $user, array $attributes = []): DataEntryReport
    {
        return DataEntryReport::factory()->create(array_replace([
            'assignment_id' => $assignment->id, 'report_date' => '2026-10-01',
            'status' => 'draft', 'version' => 1, 'values' => [], 'no_events' => [],
            'created_by' => $user->id, 'updated_by' => $user->id,
        ], $attributes));
    }

    private function attachment(DataEntryReport $report, MoonshineUser $user): DataEntryAttachment
    {
        return $report->attachments()->create([
            'uploaded_by' => $user->id, 'disk' => 'local', 'path' => 'data-entry/report.pdf',
            'original_name' => 'report.pdf', 'mime_type' => 'application/pdf', 'size' => 7,
        ]);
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
