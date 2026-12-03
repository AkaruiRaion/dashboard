<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\CashFlowImportPage;
use App\Services\Dashboard\CashFlowImport;
use App\Services\Dashboard\CashFlowWorkbook;
use Database\Seeders\CashFlowArchiveSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class CashFlowDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_has_month_end_balances_and_month_specific_article_hierarchy(): void
    {
        $this->withoutVite();
        $this->seed(CashFlowArchiveSeeder::class);
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine');
        $this->get(route('dashboard.cash-flow'))->assertInertia(fn (Page $p) => $p->component('CashFlow', false)
            ->where('cashFlow.year', 2026)->has('cashFlow.articles', 270)->where('cashFlow.months.0.balance', 11.5325)
            ->where('cashFlow.months.1.date', '2026-02-01')->where('cashFlow.months.1.inflow', 0.638)
            ->where('cashFlow.months.10.outflow', 2.746)->where('cashFlow.articles.66.values.0', 0.99999)
            ->where('cashFlow.articles.66.children.0.0', 6));
        $this->get(route('dashboard.finance'))->assertInertia(fn (Page $p) => $p->component('Finance', false)->has('cashFlow.articles', 0)->missing('cashFlow.months.0.banks'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('cashFlowUrl', route('dashboard.cash-flow'))->has('cashFlow.articles', 0));
    }

    public function test_viewing_and_import_assignment_are_independent(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $admin = MoonshineUser::factory()->create();
        $moderator = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $viewer = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $page = app(CashFlowImportPage::class)->getUrl();
        $download = route('dashboard.cash-flow.workbook', ['year' => 2026]);
        $this->get(route('dashboard.finance'))->assertRedirect();
        $this->actingAs($moderator, 'moonshine')->get(route('dashboard.cash-flow'))->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('cashFlow', null)->where('cashFlowUrl', null));
        $this->get($download)->assertForbidden();
        $this->post(route('moonshine.cash-flow.import'))->assertForbidden();
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'cash_flow']);
        $this->get(route('dashboard.cash-flow'))->assertInertia(fn (Page $p) => $p->where('importUrl', null));
        $this->get($page)->assertForbidden();
        $assignment = ['division_id' => $division->id, 'enabled' => 1];
        $this->put(route('moonshine.cash-flow.assign'), $assignment)->assertForbidden();
        $this->actingAs($admin, 'moonshine')->put(route('moonshine.cash-flow.assign'), $assignment)->assertSessionHasNoErrors();
        $this->actingAs($moderator, 'moonshine')->get($page)->assertOk()->assertSee('Импортировать и опубликовать');
        $this->actingAs($viewer, 'moonshine')->post(route('moonshine.cash-flow.import'))->assertForbidden();
    }

    public function test_full_workbook_import_recalculates_groups_and_rejects_duplicate_rows_atomically(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $division->forceFill(['cash_flow_import' => true])->save();
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]), 'moonshine');
        $download = $this->get(route('dashboard.cash-flow.workbook', ['year' => 2027]))->assertDownload();
        $path = $download->baseResponse->getFile()->getPathname();
        $workbook = app(CashFlowWorkbook::class);
        try {
            $rows = app(CashFlowImport::class)->sheet(2027);
            $this->assertCount(count($rows), $workbook->read($path));
            $rows[1][4] = 15.25;
            $rows[2][4] = 0;
            $rows[3][4] = 7.5;
            foreach ($rows as &$row) {
                if ($row[0] === 'Приход · статьи' && $row[1] === '7') {
                    $row[4] = 15.25;
                }
            }
            unset($row);
            $submit = function (array $input, string $mode = 'replace') use ($path, $workbook) {
                $workbook->write($path, $input);

                return $this->post(route('moonshine.cash-flow.import'), ['year' => 2027, 'mode' => $mode,
                    'workbook' => new UploadedFile($path, 'ДДС.xlsx', test: true)]);
            };
            $submit($rows)->assertSessionHasNoErrors();
            $record = DB::table('cash_flow_statements')->where('year', 2027)->first();
            $periods = json_decode($record->periods, true);
            $this->assertSame('2027-02-01', $periods[1]['date']);
            $this->assertEquals(0, $periods[1]['outflow']);
            $this->assertNull($periods[2]['outflow']);
            $this->assertSame(7.5, $periods[1]['accounts'][0]['amounts'][0]);
            $this->assertSame(15.25, json_decode($record->articles, true)[66]['values'][0]);
            $submit([...$rows, $rows[1]])->assertSessionHasErrors('workbook');
            $this->assertDatabaseHas('cash_flow_statements', ['year' => 2027, 'revision' => $record->revision]);
            $this->assertDatabaseCount('cash_flow_statements', 2);
            $rows[2][4] = 9;
            $rows[1][5] = 12;
            $rows[2][5] = 3;
            $submit($rows, 'skip')->assertSessionHasNoErrors();
            $periods = json_decode(DB::table('cash_flow_statements')->where('year', 2027)->value('periods'), true);
            $this->assertEquals(0, $periods[1]['outflow']);
            $this->assertEquals(3, $periods[2]['outflow']);
        } finally {
            unlink($path);
        }
    }
}
