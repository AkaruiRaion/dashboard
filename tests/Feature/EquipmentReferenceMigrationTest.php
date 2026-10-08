<?php

namespace Tests\Feature;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\NomenDivision;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EquipmentReferenceMigrationTest extends TestCase
{
    public function test_upgrade_preserves_history_and_assignments_and_only_maps_unambiguous_divisions(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $path = database_path('migrations/2026_10_08_110939_make_equipment_reference_report_tabular.php');
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $item): bool => $item !== $path && ! str_ends_with($item, '2026_10_08_113034_use_nomen_divisions_for_equipment.php')));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--force' => true])->assertSuccessful();
        $owner = Division::query()->create(['name' => 'Ответственный']);
        $target = Division::query()->create(['name' => 'Цех 18']);
        $nomen = NomenDivision::query()->create(['name' => 'Цех 18']);
        $unknown = NomenDivision::query()->create(['name' => 'Другое название']);
        $assignment = DataEntryAssignment::factory()->create(['division_id' => $owner->id, 'form_key' => 'equipment_daily']);
        $ids = [];
        foreach ([null, $nomen->id, $unknown->id] as $index => $nomenId) {
            $report = DataEntryReport::factory()->create(['assignment_id' => $assignment->id, 'report_date' => '2026-10-0'.($index + 1), 'status' => 'completed']);
            $ids[] = DB::table('entry_equipment_daily')->insertGetId(['report_id' => $report->id, 'nomen_division_id' => $nomenId, 'total' => 100 + $index, 'planned_repair' => 1, 'unplanned_repair' => 2]);
            $report->revisions()->create(['version' => 1, 'status' => 'completed', 'snapshot' => ['values' => ['total' => 100 + $index]]]);
        }
        $reports = DB::table('data_entry_reports')->get()->toJson();
        $revisions = DB::table('data_entry_revisions')->get()->toJson();
        $assignments = DB::table('data_entry_assignments')->get()->toJson();

        (require $path)->up();

        $this->assertSame($reports, DB::table('data_entry_reports')->get()->toJson());
        $this->assertSame($revisions, DB::table('data_entry_revisions')->get()->toJson());
        $this->assertSame($assignments, DB::table('data_entry_assignments')->get()->toJson());
        $this->assertDatabaseHas('entry_equipment_daily', ['id' => $ids[0], 'division_id' => $owner->id, 'total' => 100]);
        $this->assertDatabaseHas('entry_equipment_daily', ['id' => $ids[1], 'division_id' => $target->id, 'nomen_division_id' => $nomen->id]);
        $this->assertDatabaseHas('entry_equipment_daily', ['id' => $ids[2], 'division_id' => null, 'nomen_division_id' => $unknown->id]);
        DB::table('entry_equipment_daily')->insert(['report_id' => $report->id, 'division_id' => $target->id, 'position' => 1, 'total' => 200]);
        $this->assertDatabaseCount('entry_equipment_daily', 4);
        $dailyAssignment = DataEntryAssignment::factory()->create(['division_id' => $target->id, 'form_key' => 'equipment_daily_division']);
        $dailyReport = DataEntryReport::factory()->create(['assignment_id' => $dailyAssignment->id]);
        DB::table('entry_equipment_divisions')->insert(['report_id' => $dailyReport->id, 'total' => 20, 'repair' => 1, 'idle' => 2]);

        (require database_path('migrations/2026_10_08_113034_use_nomen_divisions_for_equipment.php'))->up();

        $this->assertDatabaseHas('entry_equipment_divisions', ['report_id' => $dailyReport->id, 'nomen_division_id' => $nomen->id, 'total' => 20]);
        $this->assertDatabaseHas('entry_equipment_daily', ['id' => $ids[0], 'nomen_division_id' => null, 'total' => 100]);
        $this->assertDatabaseHas('entry_equipment_daily', ['id' => $ids[1], 'nomen_division_id' => $nomen->id]);
        $this->assertDatabaseHas('entry_equipment_daily', ['id' => $ids[2], 'nomen_division_id' => $unknown->id]);
        $this->assertDatabaseHas('entry_equipment_daily', ['report_id' => $report->id, 'nomen_division_id' => $nomen->id, 'total' => 200]);

    }
}
