<?php

namespace Tests\Feature;

use App\Models\DataEntry\InjuryFreeEntry;
use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\DataEntryPage;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Page;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class InjuryFreeDaysTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_counter_uses_the_latest_incident_as_of_the_selected_date(): void
    {
        $this->get(route('moonshine.index'))->assertRedirect(route('moonshine.login'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $url = fn (string $date): string => route('moonshine.index', ['preset' => 'custom', 'period' => 'day', 'date' => $date]);
        $this->get($url('2025-12-04'))->assertOk()->assertSee('На выбранную дату в журнале нет опубликованных происшествий.');
        InjuryFreeEntry::factory()->create(['days' => 950]);
        foreach (['2025-12-05' => 0, '2025-12-08' => 3, '2025-12-25' => 20] as $day => $days) {
            $this->get($url($day))->assertOk()->assertSee('Последнее происшествие · 05.12.2025')
                ->assertSee('<strong class="home-number">'.$days.'</strong>', false);
        }
        $this->assertDatabaseHas('entry_injury_free_days', ['days' => 950]);
    }

    public function test_the_retired_form_cannot_be_assigned_or_used_even_with_an_existing_assignment(): void
    {
        $this->withoutVite();
        $assignment = DataEntryAssignment::factory()->create(['form_key' => 'injury_free_days']);
        $admin = MoonshineUser::factory()->create();
        $this->actingAs($admin, 'moonshine')->putJson(route('moonshine.data-entry.assignments'), [
            'division_id' => $assignment->division_id, 'forms' => ['injury_free_days'],
        ])->assertUnprocessable()->assertJsonValidationErrors('forms.0');
        $user = MoonshineUser::factory()->create(['division_id' => $assignment->division_id,
            'moonshine_user_role_id' => MoonshineUserRoleFactory::new()->create()->id]);
        $this->actingAs($user, 'moonshine')->get('/')->assertInertia(fn (Page $p) => $p->where('entryUrl', null));
        $this->get(app(DataEntryPage::class)->entryUrl())->assertOk()->assertDontSee('Дни с последней травмы');
        $this->postJson(route('moonshine.data-entry.save', $assignment), ['report_date' => '2026-11-10',
            'values' => ['days' => 1], 'version' => 0, 'intent' => 'completed', 'payload_complete' => 1])->assertNotFound();
        $this->assertDatabaseCount('data_entry_reports', 0);
    }
}
