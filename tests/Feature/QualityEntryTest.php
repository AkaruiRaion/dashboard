<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
use App\Services\DataEntry\DataEntryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class QualityEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_quality_form_journal_opens_drafts_and_keeps_all_published_batches_read_only(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-05 10:00 Europe/Moscow'));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $otherAssignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $admin = MoonshineUser::factory()->create();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        $resource = app(QualityPositionsResource::class);
        $journal = $resource->getIndexPageUrl();
        $otherReport = $this->actingAs($admin, 'moonshine')->postJson(route('moonshine.data-entry.save', $otherAssignment),
            $this->payload([['act_number' => 'Другой черновик']], 0, 'draft'))->assertOk()->json('id');
        $this->actingAs($moderator, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $row = $this->position($assignment->division_id);
        $report = $this->postJson($url, $this->payload([$row], 0, 'draft'))->assertOk()->json('id');

        $this->get(app(DataEntryPage::class)->getUrl())
            ->assertSeeText('Журнал этой формы')->assertSee($journal)->assertSee('quality-position-modal', false)
            ->assertSeeText('Добавить позицию акта')->assertSeeInOrder(['Дата акта', 'Номер акта', 'Дополнительные сведения', 'Причина']);
        $this->get($journal)->assertSeeText('Черновик')->assertDontSeeText($otherAssignment->division->name);
        $this->get($resource->getFormPageUrl($otherReport))->assertNotFound();
        $this->get($resource->getFormPageUrl($report))->assertSeeText('Сохранить черновик');
        $this->postJson($url, $this->payload([$row], 1))->assertOk();
        $this->postJson($url, $this->payload([[...$row, 'act_number' => 'УТК-57']], 2))->assertOk();

        $this->get($journal)->assertSeeText('Заполнено')->assertDontSeeText('Опубликованные позиции');
        $this->get($resource->getFormPageUrl($report))
            ->assertSeeText('УТК-55')->assertSeeText('УТК-57')->assertDontSeeText('Опубликовать позиции');
        $this->actingAs($admin, 'moonshine')->get($journal)->assertDontSee(route('moonshine.data-entry.destroy', $report))
            ->assertSee(route('moonshine.data-entry.destroy', $otherReport));
    }

    public function test_assigned_department_can_publish_new_positions_on_a_nonworking_day_without_reopening_saved_rows(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-05 08:15 Europe/Moscow'));
        config(['data_entry.launch_date' => '2026-12-01']);
        $department = DataEntryAssignment::factory()->create();
        $admin = MoonshineUser::factory()->create();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $department->division_id]);
        $this->actingAs($admin, 'moonshine')->putJson(route('moonshine.data-entry.assignments'), [
            'division_id' => $department->division_id, 'forms' => ['quality_positions'],
        ])->assertOk();
        $assignment = DataEntryAssignment::query()->where('division_id', $department->division_id)->where('form_key', 'quality_positions')->firstOrFail();
        DB::table('dashboard_section_grants')->insert(['division_id' => $department->division_id, 'section' => 'quality']);
        $context = app(DataEntryService::class)->context($admin, ['division_id' => $department->division_id, 'date' => '2026-12-05'], monitoring: true);
        $this->assertSame(0, $context['stats']['total']);

        $this->actingAs($moderator, 'moonshine')->get(app(DataEntryPage::class)->getUrl())
            ->assertSeeText('Позиции актов брака')->assertSeeText('Опубликовать позиции');
        $unrelated = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $this->postJson(route('moonshine.data-entry.save', $unrelated), $this->payload([], 0))->assertForbidden();
        $request = route('moonshine.data-entry.save', $assignment);
        $row = $this->position($department->division_id);
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $reportId = $this->postJson($request, $this->payload([$row, [...$row, 'quantity' => 4]], 0, 'draft'))
            ->assertOk()->assertJsonPath('version', 1)->json('id');
        $draft = DataEntryReport::query()->findOrFail($reportId)->revisions()->first()->snapshot['rows']['positions'];
        $this->assertNotSame($draft[0]['_row_id'], $draft[1]['_row_id']);
        $this->assertDatabaseMissing('quality_act_records', ['act_number' => 'УТК-55']);
        $this->assertSame($token, $this->getJson(route('dashboard.changes'))->json('token'));

        $publish = $this->payload($draft, 1);
        $this->postJson($request, $publish)->assertOk()->assertJsonPath('status', 'completed');
        $this->postJson($request, $publish)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->postJson($request, $this->payload($draft, 2))->assertUnprocessable()->assertJsonValidationErrors('rows.positions.0._row_id');
        $positions = DB::table('quality_act_records')->where('act_number', 'УТК-55')->orderBy('id')->get();
        $this->assertCount(2, $positions);
        $this->assertDatabaseHas('quality_act_records', ['id' => $positions[0]->id, 'quantity' => 0, 'source_file' => null, 'sheet' => null,
            'source_row' => null, 'act_date' => '2026-12-04', 'reported_date' => '2026-12-05']);
        $this->assertDatabaseHas('quality_position_revisions', ['record_id' => $positions[1]->id, 'version' => 1, 'author_id' => $moderator->id]);
        $this->assertDatabaseMissing('daily_reports', ['division_id' => $department->division_id, 'report_date' => '2026-12-05']);
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->postJson($request, $this->payload([[...$row, 'act_number' => 'УТК-56']], 2))->assertOk();
        $this->assertDatabaseHas('quality_act_records', ['act_number' => 'УТК-56']);
        $this->travelTo(CarbonImmutable::parse('2026-12-06 09:30 Europe/Moscow'));
        $this->postJson($request, $this->payload([$row], 3))->assertForbidden();
    }

    #[TestWith(['act_date'])]
    #[TestWith(['act_number'])]
    #[TestWith(['division_id'])]
    #[TestWith(['part'])]
    #[TestWith(['quantity'])]
    public function test_draft_allows_incomplete_rows_but_publication_requires_all_five_fields(string $missing): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00 Europe/Moscow'));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $row = $this->position($assignment->division_id);
        unset($row[$missing]);
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]), 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload([$row], 0, 'draft'))->assertOk();

        $this->postJson($url, $this->payload([$row], 1))->assertUnprocessable()->assertJsonValidationErrors('rows.positions.0.'.$missing);

        $this->assertDatabaseEmpty('quality_position_revisions');
    }

    public function test_empty_day_requires_no_publication_and_keeps_quality_empty(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-05 12:00 Europe/Moscow'));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');

        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([], 0))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.positions');

        $this->assertDatabaseEmpty('quality_position_revisions');
        $this->get(route('dashboard.quality', ['from' => '2026-12-05', 'to' => '2026-12-05']))
            ->assertInertia(fn (Page $page) => $page->has('quality.rows', 0)->where('quality.count', null));
    }

    public function test_admin_corrects_and_removes_one_position_without_affecting_the_other(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-05 12:00 Europe/Moscow'));
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'quality_positions']);
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);
        $admin = MoonshineUser::factory()->create();
        $row = $this->position($assignment->division_id);
        $reportId = $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->payload([$row, [...$row, 'quantity' => 4]], 0))->assertOk()->json('id');
        [$first, $second] = DB::table('quality_act_records')->where('act_number', 'УТК-55')->orderBy('id')->pluck('id')->all();
        $edit = route('moonshine.quality-positions.update', $first);
        $delete = route('moonshine.quality-positions.destroy', $first);
        $resource = app(QualityPositionsResource::class);
        $params = ['tab' => 'records', 'number' => 'УТК-55'];
        $journal = $resource->getIndexPageUrl($params);
        $form = $resource->getIndexPageUrl(['position' => $first]);
        $firstLink = $resource->getIndexPageUrl([...$params, 'position' => $first]);
        $secondForm = $resource->getIndexPageUrl([...$params, 'position' => $second]);
        $this->get($form)->assertForbidden();
        $this->putJson($edit)->assertForbidden();
        $this->deleteJson($delete)->assertForbidden();
        $this->actingAs($admin, 'moonshine')->get($journal)
            ->assertSeeText('Опубликованные позиции')->assertSee($firstLink)->assertSee($secondForm)
            ->assertDontSeeText('Реестр позиций брака');
        $this->get($form)->assertSeeText('Опубликовать исправление')->assertSee($edit)->assertSee($delete);
        $this->get(app(ReportJournalPage::class)->entryUrl(['division_id' => $assignment->division_id, 'date' => '2026-12-05']))
            ->assertSeeText('Позиции актов брака')->assertDontSee(route('moonshine.data-entry.destroy', $reportId));
        $this->deleteJson(route('moonshine.data-entry.destroy', $reportId), ['version' => 1])
            ->assertUnprocessable()->assertJsonValidationErrors('report');
        $period = ['from' => '2026-12-04', 'to' => '2026-12-04'];
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $update = [...$row, 'unit' => $assignment->division->name, 'quantity' => 3, 'cause' => 'Исправленная причина', 'version' => 1];

        $this->putJson($edit, $update)->assertOk();

        $this->putJson($edit, $update)->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->getJson(route('dashboard.quality.record', $first))->assertOk()->assertJsonPath('quantity', 3)->assertJsonPath('version', 2);
        $this->get(route('dashboard.quality', $period))->assertInertia(fn (Page $page) => $page->where('quality.count', 2)->where('quality.quantity', 7));
        $this->get(route('dashboard.deviations', $period))->assertInertia(fn (Page $page) => $page
            ->where('rows.0.problem', 'Исправленная причина')->where('rows.0.version', 2));
        $updatedToken = $this->getJson(route('dashboard.changes'))->json('token');
        $this->assertNotSame($token, $updatedToken);

        $this->deleteJson($delete, ['version' => 2])->assertOk();

        $this->get($journal)->assertSee($secondForm)->assertSeeText('Удалённые позиции');
        $this->get($form)->assertNotFound();
        $this->getJson(route('dashboard.quality.record', $first))->assertNotFound();
        $this->getJson(route('dashboard.quality.record', $second))->assertOk()->assertJsonPath('quantity', 4);
        $rows = $this->get(route('dashboard.deviations', $period))->assertInertia(fn (Page $page) => $page->has('rows'))->inertiaProps('rows');
        $this->assertSame([$second], collect($rows)->where('kind', 'quality')->pluck('id')->all());
        $this->get(route('dashboard.overview', $period))->assertInertia(fn (Page $page) => $page->where('qualityCount', 1));
        $this->assertNotSame($updatedToken, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->assertDatabaseHas('quality_position_revisions', ['record_id' => $first, 'version' => 3, 'author_id' => $admin->id]);
    }

    public function test_correcting_an_archived_position_keeps_its_original_provenance_and_unknown_quantity(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00 Europe/Moscow'));
        $admin = MoonshineUser::factory()->create();
        $original = [
            'source_key' => 'quality:archive:test', 'source_file' => 'Архив.xls', 'sheet' => 'P', 'source_row' => 9,
            'act_date' => '2026-11-08', 'act_number' => '298', 'unit' => '18', 'part' => 'ПП-2', 'quantity' => null,
        ];
        $id = DB::table('quality_act_records')->insertGetId($original);

        $this->actingAs($admin, 'moonshine')->putJson(route('moonshine.quality-positions.update', $id), [
            ...$original, 'part' => 'ПП-3', 'version' => 1,
        ])->assertOk();

        $this->getJson(route('dashboard.quality.record', $id))->assertOk()->assertJsonPath('source_file', 'Архив.xls')
            ->assertJsonPath('source_row', 9)->assertJsonPath('quantity', null)->assertJsonPath('part', 'ПП-3');
        $first = DB::table('quality_position_revisions')->where(['record_id' => $id, 'version' => 1])->firstOrFail();
        $this->assertNull($first->author_id);
        $this->assertSame('ПП-2', json_decode($first->snapshot, true, flags: JSON_THROW_ON_ERROR)['part']);
    }

    public function test_admin_manages_an_imported_position_from_the_journal_without_a_form_assignment(): void
    {
        $this->withoutVite()->travelTo(CarbonImmutable::parse('2026-12-05 12:00 Europe/Moscow'));
        $admin = MoonshineUser::factory()->create();
        $imported = [
            'source_key' => 'quality:import:8742', 'reported_date' => '2026-12-05',
            'act_date' => '2026-12-04', 'act_number' => 'ИМП-8742', 'unit' => '18', 'part' => 'Д-4',
        ];
        $id = DB::table('quality_act_records')->insertGetId($imported);
        $resource = app(QualityPositionsResource::class);
        $journal = $resource->getIndexPageUrl(['tab' => 'records']);
        $form = $resource->getIndexPageUrl(['position' => $id]);
        $update = route('moonshine.quality-positions.update', $id);
        $delete = route('moonshine.quality-positions.destroy', $id);
        $this->actingAs($admin, 'moonshine');

        $this->get($resource->getIndexPageUrl(['tab' => 'records', 'q' => $imported['act_number']]))
            ->assertSee('aria-label="Исправить"', false)->assertSeeText('ИМП-8742')->assertSeeText('Внешний источник');
        $this->get($resource->getIndexPageUrl(['tab' => 'records', 'position' => $id, 'action' => 'show'], fragment: 'journal-record'))
            ->assertOk()->assertSeeText('Д-4')->assertDontSee('name="version"', false);
        $this->get($form)->assertSee($update)->assertSee($delete);

        $this->from($form)->put($update, [...$imported, 'part' => 'Д-5', 'quantity' => '', 'version' => 1])
            ->assertRedirect($journal)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('quality_act_records', ['id' => $id, 'source_key' => $imported['source_key'], 'version' => 2, 'part' => 'Д-5', 'quantity' => null]);
        $this->assertDatabaseHas('quality_position_revisions', ['record_id' => $id, 'version' => 1, 'author_id' => null]);

        $this->from($form)->delete($delete, ['version' => 2])->assertRedirect($journal);
        $this->get($journal)->assertSeeText('Удалённые позиции');
        $this->assertDatabaseHas('quality_position_revisions', ['record_id' => $id, 'version' => 3, 'author_id' => $admin->id]);
    }

    private function position(int $divisionId): array
    {
        return ['act_date' => '2026-12-04', 'act_number' => 'УТК-55', 'division_id' => $divisionId, 'part' => 'Д-18', 'quantity' => 0];
    }

    /** @param list<array> $rows */
    private function payload(array $rows, int $version, string $intent = 'completed'): array
    {
        return ['report_date' => '2026-12-05', 'version' => $version, 'intent' => $intent, 'payload_complete' => 1, 'rows' => ['positions' => $rows]];
    }
}
