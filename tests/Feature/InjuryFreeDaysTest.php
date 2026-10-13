<?php

namespace Tests\Feature;

use App\Models\DataEntry\InjuryFreeEntry;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\InjuryFreeDaysResource;
use App\Services\DataEntry\InjuryFreeDaysService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InjuryFreeDaysTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['data_entry.timezone' => 'Europe/Moscow']);
        $this->travelTo(CarbonImmutable::parse('2026-10-12 12:00:00', 'Europe/Moscow'));
    }

    public function test_home_requires_login_and_shows_empty_state_instead_of_zero(): void
    {
        $this->get(route('moonshine.index'))->assertRedirect(route('moonshine.login'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get(route('moonshine.index'))->assertOk()->assertSee('Дней с последней травмы')->assertSee('Показатель ещё не заполнен');
        $this->assertNull(app(InjuryFreeDaysService::class)->summary()['days']);
    }

    public function test_assigned_form_saves_counter_and_carries_adjusted_value_without_writing_daily_reports(): void
    {
        [$assignment, $user] = $this->responsible();
        $this->actingAs($user, 'moonshine');
        $url = route('moonshine.data-entry.save', $assignment);
        $this->postJson($url, $this->input('2026-10-10', 40))->assertOk();
        $report = DataEntryReport::query()->sole();
        $this->assertDatabaseHas('entry_injury_free_days', ['report_id' => $report->id, 'days' => 40]);
        $this->assertCount(1, $report->revisions);
        $this->get(app(InjuryFreeDaysResource::class)->getIndexPageUrl())->assertOk();
        $response = $this->get(app(DataEntryPage::class)->entryUrl(['date' => '2026-10-12']))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
        $xpath = new \DOMXPath($dom);
        $input = $xpath->query('//input[@name="entries['.$assignment->id.'][values][days]"]')->item(0);
        $this->assertSame('42', $input->getAttribute('value'));
        $this->assertDatabaseCount('data_entry_reports', 1);
        $this->assertSame(42, app(InjuryFreeDaysService::class)->summary()['days']);
        $this->postJson($url, $this->input('2026-10-12', 42))->assertOk();
        $this->assertDatabaseCount('data_entry_reports', 2);
        $this->assertDatabaseHas('entry_injury_free_days', ['report_id' => $report->id, 'days' => 40]);
    }

    public function test_counter_is_global_and_zero_resets_it_then_increments_at_moscow_midnight(): void
    {
        [$assignment, $user] = $this->responsible();
        $this->actingAs($user, 'moonshine');
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->input('2026-10-10', 50))->assertOk();
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->input('2026-10-12', 0))->assertOk();
        $this->actingAs(MoonshineUser::factory()->create(['division_id' => null]), 'moonshine');
        $this->get(route('moonshine.index'))->assertOk()->assertSee('Охрана труда — всё предприятие')->assertSee('12.10.2026');
        $service = app(InjuryFreeDaysService::class);
        $this->assertSame(0, $service->summary()['days']);
        $this->travelTo(CarbonImmutable::parse('2026-10-12 20:59:59', 'UTC'));
        $this->assertSame(0, $service->summary()['days']);
        $this->travelTo(CarbonImmutable::parse('2026-10-12 21:00:00', 'UTC'));
        $this->assertSame(1, $service->summary()['days']);
        $this->assertDatabaseCount('data_entry_reports', 2);
    }

    public function test_drafts_future_reports_and_other_forms_do_not_replace_confirmed_value(): void
    {
        $entry = InjuryFreeEntry::factory()->create(['days' => 20]);
        $entry->report->update(['report_date' => '2026-10-01']);
        foreach ([['2026-10-11', 'draft', 'injury_free_days'], ['2026-10-13', 'completed', 'injury_free_days'], ['2026-10-12', 'completed', 'attendance_daily']] as [$date, $status, $form]) {
            $other = InjuryFreeEntry::factory()->create(['days' => 900]);
            $other->report->update(['report_date' => $date, 'status' => $status]);
            $other->report->assignment->update(['form_key' => $form]);
        }
        $this->assertSame(31, app(InjuryFreeDaysService::class)->summary()['days']);
        $entry->report->assignment->update(['is_active' => false]);
        $this->assertSame(31, app(InjuryFreeDaysService::class)->summary()['days']);
    }

    #[DataProvider('invalidCounters')]
    public function test_invalid_values_do_not_create_reports(mixed $days, string $date, string $error): void
    {
        [$assignment, $user] = $this->responsible();
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $assignment), $this->input($date, $days))
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertDatabaseCount('data_entry_reports', 0);
    }

    public static function invalidCounters(): array
    {
        return [
            'negative' => [-1, '2026-10-12', 'values.days'],
            'fractional' => [2.5, '2026-10-12', 'values.days'],
            'missing' => [null, '2026-10-12', 'values.days'],
            'future date' => [10, '2026-10-13', 'report_date'],
        ];
    }

    public function test_foreign_assignments_and_stale_updates_are_rejected(): void
    {
        [$assignment, $user] = $this->responsible();
        $foreign = DataEntryAssignment::factory()->create(['form_key' => 'injury_free_days']);
        $this->actingAs($user, 'moonshine')->postJson(route('moonshine.data-entry.save', $foreign), $this->input('2026-10-12', 1))->assertForbidden();
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->input('2026-10-12', 10))->assertOk();
        $this->postJson(route('moonshine.data-entry.save', $assignment), $this->input('2026-10-12', 0))
            ->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(10, app(InjuryFreeDaysService::class)->summary()['days']);
    }

    private function responsible(): array
    {
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'injury_free_days']);
        $role = MoonshineUserRoleFactory::new()->create(['name' => 'Охрана труда']);
        $user = MoonshineUser::factory()->create(['division_id' => $assignment->division_id, 'moonshine_user_role_id' => $role->id]);

        return [$assignment, $user];
    }

    private function input(string $date, mixed $days): array
    {
        return ['report_date' => $date, 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1, 'values' => ['days' => $days]];
    }
}
