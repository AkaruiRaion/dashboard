<?php

namespace Tests\Feature;

use App\Models\DataEntry\AttendanceEntry;
use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyDataEntryCleanupTest extends TestCase
{
    public function test_cleanup_removes_legacy_storage_and_preserves_current_reports_and_history(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $cleanupPath = database_path('migrations/2026_10_07_082113_remove_legacy_json_data_entry_storage.php');
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => $path !== $cleanupPath));
        $this->artisan('migrate', ['--path' => $paths, '--realpath' => true, '--force' => true])->assertSuccessful();

        $legacy = DataEntryAssignment::factory()->create(['form_key' => 'equipment']);
        $legacyReport = DataEntryReport::factory()->create(['assignment_id' => $legacy->id]);
        DB::table('data_entry_reports')->where('id', $legacyReport->id)->update(['values' => '{"old":10}', 'note' => 'Test']);
        DB::table('data_entry_rows')->insert([
            'report_id' => $legacyReport->id, 'table_key' => 'repairs', 'position' => 0, 'data' => '{"plan":43}',
        ]);
        $legacyReport->revisions()->create(['version' => 1, 'status' => 'draft', 'snapshot' => ['values' => ['old' => 10]]]);
        $assignment = DataEntryAssignment::factory()->inactive()->create();
        $report = DataEntryReport::factory()->completed()->create(['assignment_id' => $assignment->id]);
        $entry = AttendanceEntry::query()->create(['report_id' => $report->id, 'plan' => 10, 'actual' => 8, 'unexcused' => 1]);
        $entry->refresh();
        $revision = $report->revisions()->create([
            'version' => 1, 'status' => 'completed', 'snapshot' => ['values' => ['plan' => 10, 'actual' => 8, 'unexcused' => 1]],
        ]);
        $before = $report->only(['id', 'assignment_id', 'report_date', 'status', 'version', 'created_by', 'updated_by', 'completed_at']);

        (require $cleanupPath)->up();

        $this->assertModelMissing($legacy);
        $this->assertModelMissing($legacyReport);
        $this->assertDatabaseMissing('data_entry_revisions', ['report_id' => $legacyReport->id]);
        $this->assertModelExists($assignment);
        $this->assertFalse($assignment->fresh()->is_active);
        $this->assertEquals($before, $report->fresh()->only(array_keys($before)));
        $this->assertSame($entry->getAttributes(), $entry->fresh()->getAttributes());
        $this->assertSame($revision->snapshot, $revision->fresh()->snapshot);
        $this->assertFalse(Schema::hasTable('data_entry_rows'));
        $this->assertFalse(Schema::hasTable('data_entry_attachments'));
        $this->assertFalse(Schema::hasColumn('data_entry_reports', 'values'));
        $this->assertFalse(Schema::hasColumn('data_entry_reports', 'note'));
    }
}
