<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\DataEntry\DataEntryService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ModalRowsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_all_tables_have_independent_native_modals_and_preview_tables(): void
    {
        [$assignment, $user] = $this->context();
        DataEntryAssignment::factory()->create(['division_id' => $assignment->division_id, 'form_key' => 'fan_daily_fact']);
        $response = $this->actingAs($user, 'moonshine')->get($this->pageUrl())->assertOk()
            ->assertSee('Подтвердить')->assertSee('Отмена')
            ->assertSee('@click.prevent="beginEntryRow()"', false)
            ->assertSee('x-text="entryDisplay(entryRow,', false);
        $xpath = $this->xpath($response->getContent());
        $editors = $xpath->query('//*[@data-entry-rows]');
        $this->assertSame(2, $editors->length);
        $ids = [];
        foreach ($editors as $editor) {
            $config = json_decode($editor->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
            $ids[] = $config['modalName'];
            $this->assertSame(1, $xpath->query('.//table', $editor)->length);
            $this->assertSame(0, $xpath->query('.//table//input|.//table//select|.//table//textarea', $editor)->length);
            $inputs = $xpath->query('.//*[@data-entry-column]', $editor);
            $this->assertGreaterThan(0, $inputs->length);
            $labels = $xpath->query('.//*[@id="'.$config['editorId'].'"]//label', $editor);
            $this->assertSame($inputs->length, $labels->length);
            foreach ($labels as $label) {
                $this->assertNotSame('', trim($label->textContent));
            }
            foreach ($inputs as $input) {
                $this->assertSame($config['editorId'].'-detached', $input->getAttribute('form'));
            }
        }
        $this->assertCount(2, array_unique($ids));
        $scripts = $xpath->query('//script[contains(@src, "/assets/js/data-entry-rows.js")]');
        $this->assertSame(1, $scripts->length);
        $this->assertFalse($scripts->item(0)->hasAttribute('defer'));
        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public function test_validation_restores_confirmed_rows_and_ids_in_their_own_table(): void
    {
        [$assignment, $user, $report] = $this->savedContext();
        DataEntryAssignment::factory()->create(['division_id' => $assignment->division_id, 'form_key' => 'fan_daily_fact']);
        $rows = app(DataEntryService::class)->payload($report)['rows']['events'];
        $rows[0]['event_date'] = 'invalid';
        $this->actingAs($user, 'moonshine')->from($this->pageUrl())
            ->post(route('moonshine.data-entry.save', $assignment), ['entries' => [$assignment->id => $this->input([
                'version' => 1, 'rows' => ['events' => $rows],
            ])]])->assertSessionHasErrors('rows.events.0.event_date');
        $response = $this->get($this->pageUrl())->assertOk();
        $xpath = $this->xpath($response->getContent());
        $restored = 0;
        foreach ($xpath->query('//*[@data-entry-rows]') as $editor) {
            $config = json_decode($editor->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
            if ($config['inputName'] === 'entries['.$assignment->id.'][rows][events]') {
                $restored++;
                $this->assertSame('invalid', $config['rows'][0]['event_date']);
                $this->assertSame($rows[0]['_row_id'], $config['rows'][0]['_row_id']);
            } else {
                $this->assertSame([], $config['rows']);
            }
        }
        $this->assertSame(1, $restored);
        $this->assertDatabaseHas('entry_safety_events', ['report_id' => $report->id, 'event_date' => '2026-10-01']);
        $this->assertSame(1, $report->fresh()->version);
    }

    public function test_labels_reference_a_single_input_in_their_alpine_id_scope(): void
    {
        [$assignment, $user] = $this->context();
        foreach (array_diff(array_keys(config('data_entry.forms')), ['safety_events']) as $formKey) {
            DataEntryAssignment::factory()->create(['division_id' => $assignment->division_id, 'form_key' => $formKey]);
        }

        $response = $this->actingAs($user, 'moonshine')->get($this->pageUrl())->assertOk();
        $xpath = $this->xpath($response->getContent());
        $labels = $xpath->query('//label[@*[name()=":for"]]');
        $this->assertGreaterThan(0, $labels->length);
        foreach ($labels as $label) {
            $scope = $xpath->query('ancestor::*[@x-id][1]', $label)->item(0);
            $this->assertNotNull($scope, trim($label->textContent));
            $targets = [];
            foreach ($xpath->query('.//*[self::input[not(@type="hidden")] or self::select or self::textarea or self::button][@*[name()=":id"]]', $scope) as $input) {
                $inputScope = $xpath->query('ancestor-or-self::*[@x-id][1]', $input)->item(0);
                if ($inputScope?->isSameNode($scope)) {
                    $targets[] = $input;
                }
            }
            $this->assertCount(1, $targets, 'Label: '.trim($label->textContent).' Scope: '.$scope->getAttribute('x-id'));
            $this->assertSame(
                str_replace(["' + '", "'", '`'], '', $label->getAttribute(':for')),
                str_replace(["'", '`'], '', $targets[0]->getAttribute(':id')),
                trim($label->textContent),
            );
        }
    }

    public function test_uninitialized_editor_cannot_erase_existing_rows(): void
    {
        [$assignment, $user, $report] = $this->savedContext();
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), [
            'entries' => [$assignment->id => $this->input(['version' => 1, 'row_editors' => ['events' => 0]])],
        ])->assertUnprocessable()->assertJsonValidationErrors('row_editors.events');
        $this->assertSame(1, DB::table('entry_safety_events')->whereNotNull('report_id')->count());
        $this->assertSame(1, $report->fresh()->version);
        $this->assertCount(1, $report->fresh()->revisions);
    }

    public function test_empty_confirmation_cannot_erase_incident_draft(): void
    {
        [$assignment, $user, $report] = $this->savedContext();
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), [
            'entries' => [$assignment->id => $this->input(['version' => 1, 'intent' => 'completed', 'no_events' => ['events' => true]])],
        ])->assertUnprocessable()->assertJsonValidationErrors('rows.events');
        $this->assertSame(1, DB::table('entry_safety_events')->whereNotNull('report_id')->count());
        $this->assertSame(1, $report->fresh()->version);
    }

    public function test_row_text_is_escaped_in_initial_state_and_rendered_using_text_bindings(): void
    {
        [$assignment, $user] = $this->context();
        $attack = '"><script>alert("row")</script>';
        app(DataEntryService::class)->save($user, $assignment, $this->input(['rows' => ['events' => [['event_number' => $attack]]]]));
        $response = $this->actingAs($user, 'moonshine')->get($this->pageUrl())->assertOk()
            ->assertDontSee($attack, false)
            ->assertSee('x-text="entryDisplay(entryRow,', false);
        $editor = $this->xpath($response->getContent())->query('//*[@data-entry-rows]')->item(0);
        $config = json_decode($editor->getAttribute('data-entry-rows'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($attack, $config['rows'][0]['event_number']);
    }

    private function context(): array
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'safety_events']);
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $assignment->division_id]);

        return [$assignment, $user];
    }

    private function savedContext(): array
    {
        [$assignment, $user] = $this->context();
        $report = app(DataEntryService::class)->save($user, $assignment, $this->input([
            'rows' => ['events' => [['event_number' => 'КС-1', 'event_date' => '2026-10-01']]],
        ]));

        return [$assignment, $user, $report];
    }

    private function input(array $overrides = []): array
    {
        return array_replace([
            'report_date' => '2026-10-01', 'version' => 0, 'intent' => 'draft',
            'values' => [], 'rows' => [], 'no_events' => [], 'payload_complete' => 1,
            'modal_rows' => 1, 'row_editors' => ['events' => 1],
        ], $overrides);
    }

    private function pageUrl(): string
    {
        return app(DataEntryPage::class)->entryUrl(['date' => '2026-10-01']);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return new \DOMXPath($dom);
    }
}
