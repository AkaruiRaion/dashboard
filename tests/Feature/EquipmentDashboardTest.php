<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\MoonshineUser;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

class EquipmentDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_archive_matches_reported_months_and_preserves_absent_november_actuals(): void
    {
        $this->withoutVite();
        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get(route('dashboard.equipment'))->assertInertia(fn (Page $page) => $page->component('Equipment', false)
            ->where('equipment.year', 2026)->has('equipment.rows', 143)
            ->where('equipment.rows', function ($rows): bool {
                $rows = collect($rows);
                $complete = $rows->where('month', '<', 11);
                $november = $rows->where('month', 11);
                $this->assertSame([
                    1 => 'Цех 1', 2 => 'Цех 2', 4 => 'Уч.4', 5 => 'Цех 5', 6 => 'Цех 6', 9 => 'Цех 9', 10 => 'Цех 10',
                    11 => 'Цех 11', 17 => 'Цех 17', 18 => 'Цех 18', 138 => 'Цех 138', 143 => 'Энергохоз.', 272 => 'ИЦ',
                ], $rows->pluck('unit_label', 'unit')->sortKeys()->all());
                $this->assertSame(4430, $rows->unique('unit')->sum('park'));
                $this->assertSame(5155, $complete->sum('plan'));
                $this->assertSame(5155, $complete->sum('fact'));
                $this->assertSame(2554, $complete->sum('unplanned'));
                $this->assertSame(178, $november->sum('plan'));
                $this->assertSame(87, $november->sum('unplanned'));
                $this->assertCount(13, $november->whereNull('fact'));
                $this->assertSame(['2026-11-11'], $november->pluck('snapshot')->unique()->values()->all());

                return true;
            }));
        $this->get(route('dashboard.equipment', ['year' => 2025]))->assertInertia(fn (Page $page) => $page->has('equipment.rows', 0));
    }

    public function test_latest_month_names_a_division_without_a_catalog_entry_and_detail_keeps_each_original_name(): void
    {
        $this->withoutVite();
        foreach ([2 => 'Новый участок', 1 => 'Старый участок'] as $month => $name) {
            DB::table('equipment_repair_archive')->insert([
                'source_key' => '2028-'.$month.'-997', 'year' => 2028, 'month' => $month,
                'unit' => '997', 'unit_label' => $name, 'park' => 10, 'plan' => 1,
                'unplanned' => 0, 'source_row' => 1, 'source' => 'ОГМех',
            ]);
        }

        $this->actingAs(MoonshineUser::factory()->create(), 'moonshine')
            ->get(route('dashboard.equipment', ['year' => 2028]))
            ->assertInertia(fn (Page $page) => $page->has('equipment.rows', 2)
                ->where('equipment.rows.0.unit_label', 'Новый участок')
                ->where('equipment.rows.1.unit_label', 'Новый участок')
                ->where('equipment.rows.0.archive_label', 'Старый участок')
                ->where('equipment.rows.1.archive_label', 'Новый участок'));
    }

    public function test_equipment_grant_controls_overview_detail_and_refresh_for_the_division(): void
    {
        $this->withoutVite();
        $division = DataEntryAssignment::factory()->create()->division_id;
        $url = route('dashboard.equipment');
        $this->get($url)->assertRedirect(route('moonshine.login'));
        $this->actingAs(MoonshineUser::factory()->viewer()->create(['division_id' => $division]), 'moonshine');
        $this->get($url)->assertRedirect(route('dashboard.overview'));
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('equipment', null)->where('equipmentUrl', null));
        $token = $this->getJson(route('dashboard.changes'))->assertJsonPath('equipment', false)->json('token');
        DB::table('dashboard_section_grants')->insert(['division_id' => $division, 'section' => 'equipment']);
        $this->get($url)->assertOk();
        $this->get('/')->assertInertia(fn (Page $page) => $page->where('equipmentUrl', $url)->has('equipment.rows', 143));
        $this->assertNotSame($token, $this->getJson(route('dashboard.changes'))->assertJsonPath('equipment', true)->json('token'));
    }
}
