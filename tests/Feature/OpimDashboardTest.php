<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use App\MoonShine\Pages\OpimRegistersPage;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\OpimWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class OpimDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_both_registers_are_visible_only_with_the_section_grant(): void
    {
        $this->withoutVite();
        $url = route('dashboard.opim');
        $this->get($url)->assertRedirect(route('moonshine.login'));
        $division = DataEntryAssignment::factory()->create()->division;
        $user = MoonshineUser::factory()->viewer()->create(['division_id' => $division->id]);
        $this->actingAs($user, 'moonshine')->get($url)->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('opim', null)->where('opimUrl', null));
        $this->get(route('dashboard.opim.workbook', 1))->assertForbidden();
        DB::table('dashboard_section_grants')->insert(['division_id' => $division->id, 'section' => 'opim']);
        $this->get($url)->assertInertia(fn (Page $p) => $p->component('Opim', false)->has('sheets', 2)
            ->has('sheets.0.rows', 32)->has('sheets.1.rows', 45)->has('sheets.0.fields', 21)->has('sheets.1.fields', 16)
            ->where('sheets.0.asOf', '2026-11-10')->where('sheets.0.rows.0.base', 6600)->where('sheets.0.editUrl', null));
        $this->get('/')->assertInertia(fn (Page $p) => $p->where('opimUrl', $url)->has('opim.1.rows', 45));
        $this->getJson(route('dashboard.changes'))->assertJsonPath('opim', true);
        $this->post(route('moonshine.opim.save', 1))->assertForbidden();
    }

    public function test_entry_assignment_allows_saving_a_position_and_rejects_stale_and_duplicate_changes(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division;
        $user = MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]);
        $assign = ['division_id' => $division->id, 'opim_entry' => 1, 'opim_import' => 0];
        $this->actingAs($user, 'moonshine')->put(route('moonshine.opim.assign'), $assign)->assertForbidden();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')->put(route('moonshine.opim.assign'), $assign)->assertSessionHasNoErrors();
        $this->actingAs($user, 'moonshine')->get(app(OpimRegistersPage::class)->getUrl())->assertOk()->assertSee('Добавить позицию');
        $this->get(app(OpimRegistersPage::class)->getUrl().'?mode=import')->assertNotFound();
        $this->get(route('dashboard.opim'))->assertRedirect(route('dashboard.overview'));
        $store = route('moonshine.opim.save', 2);
        $values = ['engine' => 'ТЕСТ-3', 'currency' => 'RUB', 'base' => '10,55', 'plan' => 'май 2026', 'fact' => '31.05.2026'];
        $payload = ['as_of' => '2026-12-01', 'revision' => 1, 'values' => $values];
        $this->post($store, $payload)->assertSessionHasNoErrors();
        $register = app(OpimRegister::class);
        $row = $register->sheet(2)['rows'][45];
        $this->assertSame(1055, $row['base']);
        $this->assertSame(1287, $row['vat']);
        $this->post($store, [...$payload, 'position' => $row['id']])->assertSessionHasErrors('revision');
        $this->post($store, [...$payload, 'revision' => 2])->assertSessionHasErrors('engine');
        $edit = [...$payload, 'position' => $row['id'], 'revision' => 2, 'values' => [...$values, 'currency' => 'USD', 'vat' => '12.30', 'timing' => 'Ранее плана']];
        $this->post($store, $edit)->assertSessionHasNoErrors();
        $updated = $register->sheet(2)['rows'][45];
        $this->assertSame(1230, $updated['vat']);
        $this->assertSame('manual', $updated['vatMode']);
        $this->assertSame('early', $updated['timingOverride314']);
        $this->assertSame(1, $register->sheet(1)['revision']);
    }

    public function test_excel_import_skips_known_engines_rolls_back_invalid_batches_and_round_trips_both_layouts(): void
    {
        $division = DataEntryAssignment::factory()->create()->division;
        DB::table('divisions')->where('id', $division->id)->update(['opim_import' => true]);
        $this->actingAs(MoonshineUser::factory()->moderator()->create(['division_id' => $division->id]), 'moonshine');
        $this->get(app(OpimRegistersPage::class)->getUrl().'?mode=entry')->assertForbidden();
        $this->get(app(OpimRegistersPage::class)->getUrl().'?mode=import')->assertNotFound();
        $this->post(route('moonshine.opim.save', 1))->assertForbidden();
        $register = app(OpimRegister::class);
        $path = tempnam(storage_path('framework/cache'), 'opim-test-');
        try {
            foreach ([1, 2] as $id) {
                $sheet = $register->sheet($id);
                $book = new OpimWorkbook($sheet);
                $response = $this->get(route('dashboard.opim.workbook', $id))->assertDownload();
                $download = $response->baseResponse->getFile()->getPathname();
                try {
                    $this->assertCount(count($sheet['rows']), $book->positions($download));
                } finally {
                    unlink($download);
                }
            }

            $sheet = $register->sheet(1);
            $book = new OpimWorkbook($sheet);
            $headers = array_column($sheet['fields'], 1);
            $keys = array_flip(array_column($sheet['fields'], 0));
            $new = [$keys['engine'] => 'Новый двигатель', $keys['base'] => '0,50', $keys['plan'] => 'июнь 2026'];
            $known = [$keys['engine'] => $sheet['rows'][0]['engine'], $keys['base'] => 123456];
            $publish = function (array $rows, bool $replace = false) use ($book, $headers, $path, $register): array {
                $book->write($path, [$headers, ...$rows]);

                return $register->append(1, '2026-12-01', $book->positions($path), $replace);
            };
            $this->assertThrows(fn () => $publish([$new, [$keys['engine'] => 'Ошибка', $keys['fact'] => '31.02.2026']]), ValidationException::class);
            $this->assertSame(1, $register->sheet(1)['revision']);
            $this->assertSame(['added' => 1, 'skipped' => 2, 'replaced' => 0], $publish([$known, $new, $new]));
            $this->assertSame(['added' => 0, 'skipped' => 1, 'replaced' => 0], $publish([$new]));
            $result = $register->sheet(1);
            $this->assertSame(2, $result['revision']);
            $this->assertSame($sheet['rows'][0], $result['rows'][0]);
            $this->assertSame(61, $result['rows'][32]['vat']);
            $this->assertCount(45, $register->sheet(2)['rows']);
            $publish([$known], replace: true);
            $this->assertSame($sheet['rows'][0]['id'], $register->sheet(1)['rows'][0]['id']);
            $this->assertSame(12345600, $register->sheet(1)['rows'][0]['base']);
        } finally {
            unlink($path);
        }
    }
}
