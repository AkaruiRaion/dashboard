<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_equipment_daily', function (Blueprint $table): void {
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('division_id')->nullable()->constrained('divisions')->restrictOnDelete();
            $table->unique(['report_id', 'division_id'], 'equipment_report_division_unique');
            $table->index(['report_id', 'position'], 'equipment_report_position_index');
        });
        Schema::table('entry_equipment_daily', function (Blueprint $table): void {
            $table->dropUnique('entry_equipment_daily_report_id_unique');
        });

        $divisions = DB::table('divisions')->get()->groupBy(fn (object $division): string => mb_strtolower(trim($division->name)));
        $names = DB::table('nomen_divisions')->pluck('name', 'id');
        DB::table('entry_equipment_daily as entries')
            ->join('data_entry_reports as reports', 'reports.id', '=', 'entries.report_id')
            ->join('data_entry_assignments as assignments', 'assignments.id', '=', 'reports.assignment_id')
            ->select(['entries.id', 'entries.nomen_division_id', 'assignments.division_id as owner_id'])
            ->orderBy('entries.id')->chunk(100, function ($rows) use ($divisions, $names): void {
                foreach ($rows as $row) {
                    // Older reports without a selected workshop belonged to the reporting division.
                    $matches = $divisions->get(mb_strtolower(trim($names[$row->nomen_division_id] ?? '')));
                    $divisionId = $row->nomen_division_id === null ? $row->owner_id
                        : ($matches?->count() === 1 ? $matches->first()->id : null);
                    DB::table('entry_equipment_daily')->where('id', $row->id)->update(['division_id' => $divisionId]);
                }
            });
    }

    public function down(): void
    {
        if (DB::table('entry_equipment_daily')->exists()) {
            throw new RuntimeException('Откат удалит связь строк оборудования с подразделениями. Используйте корректирующую миграцию.');
        }
        Schema::table('entry_equipment_daily', function (Blueprint $table): void {
            $table->unique('report_id');
            $table->dropUnique('equipment_report_division_unique');
            $table->dropIndex('equipment_report_position_index');
            $table->dropConstrainedForeignId('division_id');
            $table->dropColumn('position');
        });
    }
};
