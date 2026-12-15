<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\QualityMssqlSync;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReleaseInitializationTest extends TestCase
{
    public function test_a_clean_release_preserves_reference_data_and_opens_without_integrations(): void
    {
        $default = DB::getDefaultConnection();
        config([
            'database.connections.release' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
            'dashboard.load_prototype_data' => false,
            'import_sources.enabled' => false,
            'import_sources.quality_mssql.enabled' => false,
            'ldap.enabled' => false,
        ]);
        DB::setDefaultConnection('release');

        try {
            $this->artisan('migrate', ['--database' => 'release'])->assertSuccessful();
            for ($run = 0; $run < 2; $run++) {
                $this->artisan('db:seed', ['--database' => 'release', '--class' => 'ReleaseReferenceSeeder'])->assertSuccessful();
            }
            $this->assertDatabaseCount('divisions', 23);
            $this->assertDatabaseCount('equipment_divisions', 13);
            $this->assertDatabaseCount('moonshine_user_roles', 3);
            $this->assertDatabaseCount('register_input_revisions', 5);
            $this->assertDatabaseCount('service_kpi_groups', 57);
            $this->assertDatabaseCount('service_kpi_indicators', 167);
            $this->assertDatabaseCount('cash_flow_statements', 1);
            $this->assertSame([[], []], app(OpimRegister::class)->sheets()->pluck('rows')->all());
            $this->assertSame([null, null], app(OpimRegister::class)->sheets()->pluck('asOf')->all());

            foreach ([
                'users', 'moonshine_users', 'sessions', 'jobs', 'failed_jobs', 'register_import_runs', 'import_source_actions',
                'data_entry_assignments', 'dashboard_section_grants', 'entry_safety_events', 'emergency_tasks', 'quality_act_records',
                'attendance_history_facts', 'attendance_history_meetings', 'meeting_report_revisions', 'equipment_repair_archive',
                'service_kpi_registers', 'engine_register', 'fan_schedule_months', 'fan_schedule_rows', 'ssz_rows',
            ] as $table) {
                $this->assertDatabaseEmpty($table);
            }

            $this->assertDatabaseCount('import_source_states', 1);
            $this->assertDatabaseHas('import_source_states', ['source' => QualityMssqlSync::SOURCE, 'check_job_uuid' => null]);
            $this->artisan('dashboard:import-source', ['--due' => true])->assertSuccessful();
            $this->artisan('dashboard:queue-quality-sync')->assertSuccessful();
            $this->assertDatabaseEmpty('jobs');
            $this->withoutVite()->get(route('moonshine.login'))->assertOk();
            $admin = MoonshineUser::factory()->create();
            $this->post(route('moonshine.authenticate'), ['username' => $admin->login, 'password' => 'password'])
                ->assertRedirect(route('dashboard.overview'));
            foreach (['overview', 'attendance', 'reports', 'ssz', 'equipment', 'kpi', 'cash-flow', 'quality', 'safety', 'emergency', 'fans', 'opim', 'map'] as $page) {
                $this->get(route("dashboard.$page"))->assertOk();
            }
        } finally {
            DB::purge('release');
            DB::setDefaultConnection($default);
        }
    }
}
