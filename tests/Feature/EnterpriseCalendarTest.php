<?php

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\MoonShine\Pages\EnterpriseCalendarPage;
use App\Services\DataEntry\ReportingCalendar;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\Database\Factories\MoonshineUserRoleFactory;
use Tests\TestCase;

class EnterpriseCalendarTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_prepare_a_future_year_then_fill_a_past_year_using_the_weekday_template(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00 Europe/Moscow'));
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $page = app(EnterpriseCalendarPage::class);
        $this->get($page->getUrl())->assertOk()
            ->assertSeeInOrder(['<!-- Breadcrumbs -->', 'Календарь предприятия', '<!-- END: Breadcrumbs -->'], false)
            ->assertSeeText('2026 год')->assertSee($page->yearUrl(2027));

        $form = $this->calendarForm(2028);
        $this->assertSame(366, $form->query('//input[@name="working_dates[]"]')->length);
        $working = [];
        foreach ($form->query('//input[@name="working_dates[]" and @checked]') as $input) {
            $working[] = $input->getAttribute('value');
        }
        $this->assertCount(260, $working);
        $this->assertContains('2028-02-29', $working);
        $this->assertNotContains('2028-03-04', $working);
        $working = array_values(array_diff($working, ['2028-03-03']));
        $working[] = '2028-03-04';
        $save = route('moonshine.dashboard.calendar');
        $this->post($save, ['year' => 2028, 'working_dates' => $working])->assertRedirect($page->yearUrl(2028));
        $saved = $this->calendarForm(2028);
        $this->assertSame(366, $saved->query('//input[@type="checkbox" and @disabled and @name="working_dates[]"]')->length);
        $this->assertSame(1, $saved->query('//input[@value="2028-03-04" and @checked]')->length);
        $this->assertSame(0, $saved->query('//input[@value="2028-03-03" and @checked]')->length);
        $this->assertSame(0, $saved->query('//form[@method="post"]//button[@type="submit" and contains(., "2028")]')->length);

        $this->post($save, ['year' => 1999, 'working_dates' => ['1999-12-31']])->assertRedirect($page->yearUrl(1999));
        $this->get($page->yearUrl(1999))->assertOk()->assertSee($page->yearUrl(2028));
        $this->assertDatabaseCount('enterprise_calendar_days', 731);
        $this->assertDatabaseHas('enterprise_calendar_days', ['date' => '2028-03-04', 'working' => true]);
        $this->assertDatabaseHas('enterprise_calendar_days', ['date' => '1999-12-31', 'working' => true]);
    }

    public function test_partial_year_keeps_existing_dates_and_drives_the_cross_year_deadline(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        DB::table('enterprise_calendar_days')->insert([
            ['date' => '2027-12-31', 'working' => true],
            ['date' => '2028-01-03', 'working' => false],
            ['date' => '2028-01-04', 'working' => true],
        ]);
        $form = $this->calendarForm(2028);
        $this->assertSame(1, $form->query('//input[@value="2028-01-03" and @disabled and not(@checked)]')->length);
        $this->post(route('moonshine.dashboard.calendar'), ['year' => 2028, 'working_dates' => ['2028-01-03', '2028-01-05']])
            ->assertRedirect(app(EnterpriseCalendarPage::class)->yearUrl(2028));

        config(['data_entry.launch_date' => '2027-12-31']);
        $cutoff = app(ReportingCalendar::class)->cutoff('2027-12-31');
        $this->assertSame('2028-01-04 09:00 Europe/Moscow', $cutoff?->format('Y-m-d H:i e'));
        $this->assertDatabaseCount('enterprise_calendar_days', 367);
    }

    public function test_empty_or_foreign_dates_leave_the_year_unsaved_and_keep_the_selection_on_error(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $pageUrl = app(EnterpriseCalendarPage::class)->yearUrl(2027);
        $save = route('moonshine.dashboard.calendar');
        $this->from($pageUrl)->post($save, ['year' => 2027])->assertRedirect($pageUrl)->assertSessionHasErrors('working_dates');
        $this->assertSame(0, $this->calendarForm(2027)->query('//input[@name="working_dates[]" and @checked]')->length);
        $this->from($pageUrl)->post($save, ['year' => 2027, 'working_dates' => ['2027-03-06', '2028-02-29']])
            ->assertRedirect($pageUrl)->assertSessionHasErrors('working_dates');
        $this->assertSame(1, $this->calendarForm(2027)->query('//input[@value="2027-03-06" and @checked]')->length);
        $this->assertDatabaseCount('enterprise_calendar_days', 0);
    }

    public function test_calendar_page_requires_an_administrator_even_by_direct_link(): void
    {
        $url = app(EnterpriseCalendarPage::class)->yearUrl(2027);
        $this->get($url)->assertRedirect();
        MoonshineUser::factory()->create();
        $role = MoonshineUserRoleFactory::new()->create();
        $this->actingAs(MoonshineUser::factory()->create(['moonshine_user_role_id' => $role->id]), 'moonshine')
            ->get($url)->assertForbidden();
    }

    public function test_a_previously_saved_day_off_cannot_be_submitted_as_the_only_working_day(): void
    {
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        DB::table('enterprise_calendar_days')->insert(['date' => '2027-03-08', 'working' => false]);
        $this->postJson(route('moonshine.dashboard.calendar'), ['year' => 2027, 'working_dates' => ['2027-03-08']])
            ->assertUnprocessable()->assertJsonValidationErrors('working_dates');
        $this->assertDatabaseCount('enterprise_calendar_days', 1);
    }

    private function calendarForm(int $year): DOMXPath
    {
        $html = $this->get(app(EnterpriseCalendarPage::class)->yearUrl($year))->assertOk()->getContent();
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
