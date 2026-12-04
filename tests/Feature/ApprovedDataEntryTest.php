<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Resources\DataEntry\AttendanceResource;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ApprovedDataEntryTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_all_assigned_forms_are_rendered_sequentially_without_catalogue_and_with_separate_old_input(): void
    {
        [$first, $user] = $this->assignment('attendance_daily');
        $second = DataEntryAssignment::factory()->create(['division_id' => $first->division_id, 'form_key' => 'safety_events']);
        $this->actingAs($user, 'moonshine');
        $url = app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']);
        $this->from($url)->post(route('moonshine.data-entry.save', $first), ['entries' => [$first->id => $this->payload([
            'intent' => 'completed', 'values' => ['plan' => 12, 'actual' => 99, 'absent' => 0, 'unexcused' => 0],
        ])]])->assertRedirect($url)->assertSessionHasErrors('values.actual');
        $response = $this->get($url)->assertOk()->assertDontSee('Перечень форм');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//input[@name="entries['.$first->id.'][values][plan]" and @value="12"]')->length);
        $editors = $xpath->query('//*[@data-entry-rows]');
        $this->assertSame(1, $editors->length);
        $config = json_decode($editors->item(0)->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([], $config['rows']);
        $this->assertSame(2, $xpath->query('//input[contains(@name, "[payload_complete]") and @value="1"]')->length);
        $this->assertSame(0, $xpath->query('//input[@type="file"]')->length);
        $this->assertSame(0, $xpath->query('//textarea[contains(@name, "[note]")]')->length);
        $this->assertLessThan(strpos($response->getContent(), 'id="entry-'.$second->id.'"'), strpos($response->getContent(), 'id="entry-'.$first->id.'"'));
    }

    public function test_rows_keep_ids_on_reordering_and_reject_ids_from_another_report(): void
    {
        [$assignment, $user] = $this->assignment('safety_events');
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload(['rows' => ['events' => [['event_number' => 'А'], ['event_number' => 'Б']]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $rows = app(DataEntryService::class)->payload($report)['rows']['events'];
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['events' => [3 => $rows[1], 5 => $rows[0]]]]))->assertOk();
        $this->assertSame([$rows[1]['_row_id'], $rows[0]['_row_id']], DB::table('entry_safety_events')->whereNotNull('report_id')->orderBy('position')->pluck('id')->all());

        $this->postJson($url, $this->payload(['report_date' => '2026-10-02', 'rows' => ['events' => [$rows[0]]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.events');
        $this->assertDatabaseCount('data_entry_reports', 1);
        $this->postJson($url, $this->payload(['version' => 1, 'rows' => ['events' => []]]))
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(2, DB::table('entry_safety_events')->whereNotNull('report_id')->count());
        $this->postJson($url, $this->payload(['version' => 2, 'rows' => ['events' => [$rows[0]]]]))->assertOk();
        $this->assertSame(1, DB::table('entry_safety_events')->whereNotNull('report_id')->count());
        $this->assertDatabaseHas('entry_safety_events', ['id' => $rows[0]['_row_id']]);
    }

    public function test_foreign_division_and_wrong_resource_are_inaccessible_and_native_writes_are_blocked(): void
    {
        [$own, $user] = $this->assignment('attendance_daily');
        $foreign = DataEntryAssignment::factory()->create(['form_key' => 'attendance_daily']);
        $report = DataEntryReport::factory()->create(['assignment_id' => $foreign->id]);
        $equipment = DataEntryAssignment::factory()->create(['division_id' => $own->division_id, 'form_key' => 'safety_events']);
        $wrongType = DataEntryReport::factory()->create(['assignment_id' => $equipment->id]);
        $this->actingAs($user, 'moonshine');
        $resource = app(AttendanceResource::class);
        $this->postJson(route('moonshine.data-entry.save', $foreign), $this->payload())->assertForbidden();
        $this->get($resource->getFormPageUrl($report->id))->assertNotFound();
        $this->get($resource->getFormPageUrl($wrongType->id))->assertNotFound();
        $this->post($resource->getRoute('crud.store'), ['assignment_id' => $own->id])->assertForbidden();
        $this->put($resource->getRoute('crud.update', $report->id), ['status' => 'completed'])->assertForbidden();
        $this->get(app(DataEntryPage::class)->entryUrl(['archive' => $report->id]))->assertForbidden();
        $this->assertDatabaseCount('data_entry_reports', 2);
    }

    public function test_native_add_page_and_all_forms_on_one_page_render(): void
    {
        [$first, $user] = $this->assignment('attendance_daily');
        $formKeys = array_keys(config('data_entry.forms'));
        foreach ($formKeys as $key) {
            DataEntryAssignment::query()->firstOrCreate(['division_id' => $first->division_id, 'form_key' => $key], ['is_active' => true]);
        }
        $this->actingAs($user, 'moonshine');
        $response = $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']))->assertOk()->assertDontSee('Перечень форм');
        $response->assertSee(config('data_entry.forms.emergency_updates.title'));
        $dailyFormKeys = $formKeys;
        $this->assertSame(count($dailyFormKeys), $this->xpath($response->getContent())->query('//input[contains(@name, "[payload_complete]")]')->length);
        $this->get(app(AttendanceResource::class)->getFormPageUrl())->assertOk();
    }

    private function assignment(string $key): array
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => $key]);
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);

        return [$assignment, $user];
    }

    public function test_near_full_attendance_keeps_its_precision_and_partial_drafts_have_no_rate(): void
    {
        [$assignment, $user] = $this->assignment('attendance_daily');
        $service = app(DataEntryService::class);
        $report = $service->save($user, $assignment, $this->payload(['intent' => 'completed', 'values' => ['plan' => 100000, 'actual' => 99999, 'absent' => 1, 'unexcused' => 0]]));
        $this->assertSame(99.999, $service->metrics($report)['Явка, %']);
        $report = $service->save($user, $assignment, $this->payload(['version' => 1, 'values' => ['plan' => 10]]));
        $this->assertSame([], $service->metrics($report));
        $this->assertDatabaseHas('entry_attendance', ['report_id' => $report->id, 'actual' => null, 'unexcused' => null]);
    }

    public function test_empty_safety_confirmation_is_rejected_and_archive_escapes_entered_text(): void
    {
        [$assignment, $user] = $this->assignment('safety_events');
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->payload(['intent' => 'completed', 'no_events' => ['events' => true]]))->assertUnprocessable();
        $this->assertSame(0, DB::table('entry_safety_events')->whereNotNull('report_id')->count());
        $this->postJson($url, $this->payload(['version' => 1, 'no_events' => ['events' => true], 'rows' => ['events' => [['event_number' => 'А']]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('rows.events');
        $attack = '<script>alert("test")</script>';
        $this->postJson($url, $this->payload(['version' => 0, 'rows' => ['events' => [['event_number' => $attack]]]]))->assertOk();
        $report = DataEntryReport::query()->sole();
        $url = app(ReportJournalPage::class)->entryUrl(['archive' => $report->id]);
        $this->get($url)->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->get($url)
            ->assertOk()->assertDontSee($attack, false);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'report_date' => '2026-10-01', 'version' => 0, 'intent' => 'draft',
            'values' => [], 'rows' => [], 'no_events' => [], 'payload_complete' => 1,
        ], $overrides);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
