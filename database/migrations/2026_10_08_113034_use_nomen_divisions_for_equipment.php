<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_equipment_divisions', function (Blueprint $table): void {
            $table->foreignId('nomen_division_id')->nullable()->constrained('nomen_divisions')->restrictOnDelete();
        });
        $names = DB::table('nomen_divisions')->get()->groupBy(fn (object $row): string => mb_strtolower(trim($row->name)));
        $divisions = DB::table('divisions')->pluck('name', 'id');
        foreach (['entry_equipment_daily', 'entry_equipment_divisions'] as $table) {
            $query = DB::table($table.' as e')->join('data_entry_reports as r', 'r.id', '=', 'e.report_id')
                ->join('data_entry_assignments as a', 'a.id', '=', 'r.assignment_id')
                ->whereNull('e.nomen_division_id')->select('e.id', 'e.report_id')
                ->addSelect($table === 'entry_equipment_daily' ? 'e.division_id' : 'a.division_id');
            $query->orderBy('e.id')->chunk(100, function ($rows) use ($names, $divisions, $table): void {
                foreach ($rows as $row) {
                    $matches = $names->get(mb_strtolower(trim($divisions[$row->division_id] ?? '')));
                    if ($matches?->count() === 1) {
                        $id = $matches->first()->id;
                        if ($table === 'entry_equipment_daily' && DB::table($table)->where('report_id', $row->report_id)->where('nomen_division_id', $id)->exists()) {
                            continue;
                        }
                        DB::table($table)->where('id', $row->id)->update(['nomen_division_id' => $id]);
                    }
                }
            });
        }
        Schema::table('entry_equipment_daily', function (Blueprint $table): void {
            $table->dropUnique('equipment_report_division_unique');
            $table->unique(['report_id', 'nomen_division_id'], 'equipment_report_nomen_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Используйте корректирующую миграцию: откат может потерять выбранные номенклатурные подразделения.');
    }
};
