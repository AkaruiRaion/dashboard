<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\FanSchedulePage;
use App\Services\Dashboard\FanScheduleQuery;
use App\Services\Dashboard\FanScheduleWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class FanScheduleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_schedule_is_independently_granted_and_preserves_partial_month_actuals(): void
    {
        $this->withoutVite();
        $url = route('dashboard.fans');
        $this->get($url)->assertRedirect(route('moonshine.login'));
        $division = DataEntryAssignment::factory()->create()->division;
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine');
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'ssz']);
        $this->get($url)->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('fanMonth', null)->where('fansUrl', null));
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'fans']);
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('fansUrl', $url)->where('fanMonth.month', '2026-11')->has('fanMonth.rows', 5));
        $this->get($url.'?month=2026-10')->assertInertia(fn (Page $p) => $p->component('Fans', false)
            ->where('month', '2026-10')->where('months.0.asOf', '2026-11-20')->has('months.1.rows', 6)
            ->where('months.0.rows', fn ($rows): bool => $rows->sum('plan') === 23 && $rows->sum('fact') === 15 && $rows->whereNull('fact')->count() === 2)
            ->where('months.1.rows', fn ($rows): bool => $rows->sum('plan') === 23 && $rows->sum('fact') === 23));
        $this->get($url.'?month=2050-07')->assertSessionHasErrors('month');
        $this->getJson(route('dashboard.changes'))->assertJsonPath('fans', true);
    }

    public function test_a_moderator_can_plan_then_complete_a_release_with_the_assigned_form(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'fans']);
        $url = route('moonshine.fans.save');
        $page = app(FanSchedulePage::class)->getUrl();
        $row = ['model' => 'Т-01', 'planned_date' => '2027-01-08', 'plan' => 3];
        $this->actingAs($moderator, 'moonshine')->post($url, $row)->assertForbidden();
        $this->get($page)->assertForbidden();
        $assign = ['division_id' => $division->id, 'fan_schedule_entry' => 1, 'fan_schedule_import' => 0];
        $this->put(route('moonshine.fans.assign'), $assign)->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->put(route('moonshine.fans.assign'), $assign)->assertSessionHasNoErrors();
        $this->actingAs($moderator, 'moonshine')->get($page)->assertOk()->assertSee('Сохранить месячный план')->assertDontSee('Импортировать график');
        $this->post(route('moonshine.fans.import'))->assertForbidden();
        $this->get(route('moonshine.fans.template'))->assertForbidden();
        $token = $this->getJson(route('dashboard.changes'))->json('token');
        $plan = ['month' => '2027-01', 'revision' => 0, 'rows' => [$row], 'complete' => 1];
        $this->post($url, $plan)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fan_schedule_rows', [...$row, 'fact' => null]);
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->json('token'));
        $this->post($url, $plan)->assertSessionHasErrors('revision');
        $this->post($url, [...$plan, 'revision' => 1, 'rows' => [[...$row, 'fact' => 3]]])->assertSessionHasErrors('rows.0');
        $assignment = DataEntryAssignment::factory()->create(['division_id' => $division->id, 'form_key' => 'fan_daily_fact']);
        $input = ['version' => 0, 'report_date' => '2027-01-07', 'intent' => 'draft', 'payload_complete' => 1,
            'rows' => ['releases' => [['release_key' => '2027-01-08 | Т-01', 'quantity' => 2]]]];
        $save = route('moonshine.data-entry.save', $assignment);
        $this->postJson($save, $input)->assertOk();
        $read = fn () => app(FanScheduleQuery::class)->months(true)->first()['rows']->first()->fact;
        $this->assertNull($read());
        $this->postJson($save, [...$input, 'version' => 1, 'intent' => 'completed'])->assertOk();
        $this->assertSame(2, $read());
        $this->postJson($save, [...$input, 'version' => 2, 'intent' => 'completed'])->assertOk();
        $this->assertSame(2, $read());
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]), 'moonshine')->post($url, $row)->assertForbidden();
    }

    public function test_excel_import_skips_duplicate_releases_and_rejects_an_invalid_batch_atomically(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $division->forceFill(['fan_schedule_import' => true])->save();
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]), 'moonshine');
        $this->get(app(FanSchedulePage::class)->getUrl())->assertOk()->assertSee('Импортировать график')->assertDontSee('Сохранить выпуск');
        $this->post(route('moonshine.fans.save'))->assertForbidden();
        $download = $this->get(route('moonshine.fans.template'))->assertDownload();
        $path = $download->baseResponse->getFile()->getPathname();
        $workbook = app(FanScheduleWorkbook::class);
        try {
            [$headers] = $workbook->read($path);
            $this->assertSame(FanScheduleWorkbook::HEADERS, $headers);
            $submit = function (array $rows, string $mode = 'skip') use ($headers, $path, $workbook) {
                $workbook->write($path, [$headers, ...$rows]);

                return $this->post(route('moonshine.fans.import'), ['mode' => $mode, 'workbook' => new UploadedFile($path, 'График.xlsx', test: true)]);
            };
            $new = ['А-2', 46357, 4, 0];
            $existing = ['8А-6311-00', '05.10.2026', 99];
            $submit([$new, ['А-3', '08.12.2026', -1]])->assertSessionHasErrors('workbook');
            $this->assertDatabaseCount('fan_schedule_rows', 11);
            $submit([$new, $existing, $new])->assertSessionHasNoErrors()->assertSessionHas('fans_status', 'Добавлено записей: 1. Пропущено дублей: 2.');
            $this->assertDatabaseHas('fan_schedule_rows', ['model' => 'А-2', 'planned_date' => '2026-12-01', 'fact' => 0, 'actual_date' => null]);
            $this->assertDatabaseHas('fan_schedule_rows', ['model' => $existing[0], 'planned_date' => '2026-10-05', 'plan' => 5]);
            $submit([$new])->assertSessionHas('fans_status', 'Добавлено записей: 0. Пропущено дублей: 1.');
            $submit([$existing], 'replace')->assertSessionHasNoErrors();
            $this->assertDatabaseHas('fan_schedule_rows', ['model' => $existing[0], 'planned_date' => '2026-10-05', 'plan' => 99]);
        } finally {
            unlink($path);
        }
    }
}
