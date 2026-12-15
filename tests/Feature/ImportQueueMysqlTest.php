<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\Services\Dashboard\ImportSources;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\QualityMssqlSync;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\RegisterWorkbook;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Symfony\Component\Process\Process;
use Tests\BuildsOpimWorkbook;
use Tests\BuildsSszWorkbook;
use Tests\TestCase;

class ImportQueueMysqlTest extends TestCase
{
    use BuildsOpimWorkbook, BuildsSszWorkbook;

    private MoonshineUser $user;

    private string $path;

    public function test_two_quality_requests_compete_for_one_run_and_keep_smb_queue_independent(): void
    {
        config(['import_sources.quality_mssql.enabled' => true, 'import_sources.enabled' => true,
            'import_sources.sources.equipment.enabled' => true]);
        $code = <<<'PHP'
            config(['import_sources.quality_mssql.enabled' => true]);
            $queued = app(\App\Services\Dashboard\QualityMssqlSync::class)->enqueue('import', '2097-01-01', '2097-01-10');
            echo $queued ? 'queued' : 'busy';
            PHP;
        $first = $this->process($code);
        $second = $this->process($code);
        try {
            DB::beginTransaction();
            DB::table('import_source_states')->where('source', QualityMssqlSync::SOURCE)->lockForUpdate()->firstOrFail();
            $first->start();
            $second->start();
            $this->assertTrue(app(ImportSources::class)->enqueue('equipment', checkOnly: true));
            DB::commit();
            $this->assertSame(0, $first->wait(), $first->getErrorOutput());
            $this->assertSame(0, $second->wait(), $second->getErrorOutput());
            $this->assertEqualsCanonicalizing(['queued', 'busy'], [$first->getOutput(), $second->getOutput()]);
            $this->assertDatabaseCount('jobs', 2);
            $this->assertDatabaseCount('register_import_runs', 1);
        } finally {
            $first->stop();
            $second->stop();
            DB::rollBack(0);
            DB::table('import_source_states')->where('source', QualityMssqlSync::SOURCE)->update([
                'check_job_uuid' => null, 'run_ids' => null, 'diagnostic' => null, 'last_queued_at' => null,
            ]);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $schema = getenv('IMPORT_QUEUE_SCHEMA');
        if (! is_string($schema) || ! str_starts_with($schema, 'imports_test_')) {
            $this->markTestSkipped('Требуется отдельная схема MySQL для очереди.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame($schema, DB::scalar('SELECT DATABASE()'));
        $this->assertSame($schema, getenv('DB_DATABASE'));
        $this->assertSame('mysql', getenv('DB_CONNECTION'));
        $this->assertTrue(config('queue.equipment_async'));
        $this->assertSame($schema, basename(storage_path()));
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->assertDatabaseMissing('equipment_repair_archive', ['year' => 2097]);
        $this->assertDatabaseMissing('service_kpi_registers', ['year' => 2097]);
        $this->assertDatabaseMissing('opim_registers', ['id' => 4194]);
        $this->assertDatabaseMissing('opim_registers', ['id' => 4195]);
        $this->user = MoonshineUser::factory()->create();
        $this->path = storage_path('framework/cache/queue.xlsx');
        $this->book(12);
    }

    protected function tearDown(): void
    {
        if (isset($this->user)) {
            DB::rollBack(0);
            DB::table('jobs')->where('queue', 'integrations')->delete();
            DB::table('import_source_actions')->where('actor_id', $this->user->id)->delete();
            DB::table('import_source_states')->where('source', 'equipment')->delete();
            DB::table('jobs')->where('queue', 'imports')->delete();
            DB::table('failed_jobs')->whereIn('uuid', DB::table('register_import_runs')->select('job_uuid'))->delete();
            DB::table('equipment_repair_versions')->whereIn('source_key', DB::table('equipment_repair_archive')->where('year', 2097)->select('source_key'))->delete();
            DB::table('equipment_repair_archive')->where('year', 2097)->delete();
            DB::table('service_kpi_month_versions')->where('year', 2097)->delete();
            DB::table('service_kpi_registers')->where('year', 2097)->delete();
            DB::table('service_kpi_indicators')->where('code', 'Dit_Queue_Mysql')->delete();
            DB::table('opim_registers')->whereIn('id', [4194, 4195])->delete();
            DB::table('register_import_items')->whereIn('run_id', DB::table('register_import_runs')->where('report_year', 2097)->select('id'))->delete();
            DB::table('register_import_runs')->where('report_year', 2097)->delete();
            $sszRuns = DB::table('ssz_import_runs')->whereNotNull('register_import_run_id');
            DB::table('ssz_import_sheets')->whereIn('run_id', (clone $sszRuns)->select('id'))->delete();
            $sszRuns->delete();
            DB::table('ssz_rows')->whereBetween('report_date', ['2097-01-01', '2097-12-31'])->delete();
            DB::table('register_import_items')->whereIn('run_id', DB::table('register_import_runs')->where('dataset', 'ssz')->select('id'))->delete();
            DB::table('register_import_runs')->where('dataset', 'ssz')->delete();
            $this->user->delete();
            unlink($this->path);
        }
        $this->removeOpimBooks();
        parent::tearDown();
    }

    public function test_a_live_worker_sees_a_changed_interval_and_a_concurrent_stop_invalidates_queued_checks(): void
    {
        config(['import_sources.enabled' => true, 'import_sources.sources.equipment.enabled' => true]);
        $sources = app(ImportSources::class);
        $this->assertTrue($sources->enqueue('equipment', checkOnly: true));
        $worker = $this->process(<<<'PHP'
            config(['import_sources.enabled' => true,
                'import_sources.sources.equipment.enabled' => true,
                'import_sources.sources.equipment.directory' => dirname($argv[1]),
                'import_sources.sources.equipment.filename' => basename($argv[1]),
                'import_sources.sources.equipment.ready' => 'rename',
                'import_sources.sources.equipment.interval' => 60,
                'import_sources.sources.equipment.stable' => true,
            ]);
            exit($kernel->call('queue:work', ['connection' => 'database', '--queue' => 'integrations',
                '--max-jobs' => 3, '--sleep' => 1, '--no-interaction' => true]));
            PHP, $this->path);
        $worker->start();
        try {
            $this->waitForChecks($worker);
            $this->assertSame('waiting_for_stability', $sources->status('equipment')['diagnostic']);
            DB::table('import_source_states')->where('source', 'equipment')->update(['observed_at' => now()->subMinutes(2)]);
            $sources->configure('equipment', true, 1, $this->user->id);
            $this->assertTrue($sources->enqueue('equipment', checkOnly: true));
            $this->waitForChecks($worker);
            $this->assertSame('verified', $sources->status('equipment')['diagnostic']);

            DB::transaction(function () use ($sources): void {
                $this->assertTrue($sources->enqueue('equipment'));
                $sources->configure('equipment', false, 1, $this->user->id);
            });
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            $this->assertDatabaseEmpty('register_import_runs');
            $this->assertDatabaseEmpty('jobs');
            $this->assertSame('verified', $sources->status('equipment')['diagnostic']);
        } finally {
            $worker->stop();
        }
    }

    private function waitForChecks(Process $worker): void
    {
        $deadline = microtime(true) + 10;
        while ($worker->isRunning() && DB::table('jobs')->where('queue', 'integrations')->exists() && microtime(true) < $deadline) {
            usleep(30000);
        }
        $this->assertDatabaseEmpty('jobs');
        $this->assertTrue($worker->isRunning(), $worker->getErrorOutput());
    }

    public function test_enqueue_waiting_on_an_uncommitted_stop_observes_the_disabled_source(): void
    {
        config(['import_sources.enabled' => true, 'import_sources.sources.equipment.enabled' => true]);
        $sources = app(ImportSources::class);
        $sources->configure('equipment', true, 15, $this->user->id);
        $scheduler = $this->process(<<<'PHP'
            config(['import_sources.enabled' => true, 'import_sources.sources.equipment.enabled' => true]);
            exit(app(App\Services\Dashboard\ImportSources::class)->enqueue('equipment', due: true) ? 1 : 0);
            PHP);

        DB::beginTransaction();
        try {
            $sources->configure('equipment', false, 15, $this->user->id);
            $scheduler->start();
            $deadline = microtime(true) + 10;
            do {
                $blocked = DB::scalar("SELECT COUNT(*) FROM information_schema.processlist
                    WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND INFO LIKE '%import_source_states%'");
                if ($blocked) {
                    break;
                }
                usleep(20000);
            } while ($scheduler->isRunning() && microtime(true) < $deadline);
            DB::commit();
            $this->assertSame(0, $scheduler->wait(), $scheduler->getErrorOutput().$scheduler->getOutput());
            $this->assertSame(1, (int) $blocked);
            $this->assertDatabaseEmpty('jobs');
        } finally {
            DB::rollBack(0);
            $scheduler->stop();
        }
    }

    public function test_smb_queue_hands_off_a_local_copy_to_an_independent_import_worker(): void
    {
        config(['import_sources.enabled' => true, 'import_sources.sources.equipment.enabled' => true]);
        $sources = app(ImportSources::class);
        $this->assertTrue($sources->enqueue('equipment'));
        $this->assertFalse($sources->enqueue('equipment'));
        $this->submit();

        $this->process(<<<'PHP'
            config(['import_sources.enabled' => true,
                'import_sources.sources.equipment.enabled' => true,
                'import_sources.sources.equipment.directory' => dirname($argv[1]),
                'import_sources.sources.equipment.filename' => basename($argv[1]),
                'import_sources.sources.equipment.year' => 2097,
                'import_sources.sources.equipment.ready' => 'rename',
                'import_sources.sources.equipment.stable' => false,
                'queue.equipment_async' => false,
            ]);
            exit(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'integrations', '--once' => true]));
            PHP, $this->path)->mustRun();

        $run = DB::table('register_import_runs')->where('trigger', 'automatic')->sole();
        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'queued']);
        $this->assertNull($sources->status('equipment')['last_synchronized_at']);
        Storage::disk('local')->assertExists($run->input_path);
        $this->assertTrue(rename($this->path, $this->path.'.offline'));
        try {
            $register = DB::table('register_input_revisions')->where('dataset', 'equipment');
            $this->runBlockedWorkers($register, [$this->worker(), $this->worker()], [0, 0]);
        } finally {
            rename($this->path.'.offline', $this->path);
        }

        $this->assertSame('succeeded', $sources->status('equipment')['result']);
        $this->assertSame(1, DB::table('equipment_repair_archive')->where('year', 2097)->count());
        $this->assertDatabaseCount('jobs', 0);
        Storage::disk('local')->assertMissing($run->input_path);
    }

    public function test_existing_sync_publication_survives_the_queue_migration(): void
    {
        $migration = require database_path('migrations/2026_12_14_135128_add_execution_to_register_import_runs_table.php');
        $migration->down();
        try {
            config(['queue.equipment_async' => false]);
            $published = $this->submit();
            $this->assertSame('succeeded', $published->status);
            $item = DB::table('register_import_items')->sole();
        } finally {
            $migration->up();
        }

        $this->assertDatabaseHas('register_import_runs', [
            'id' => $published->id, 'operation_id' => null, 'status' => 'succeeded', 'revision' => $published->revision,
        ]);
        $this->assertDatabaseHas('register_import_items', [
            'id' => $item->id, 'run_id' => $published->id, 'history_revision' => $published->revision,
        ]);
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_rollback_after_queue_insert_leaves_neither_record(): void
    {
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'update `register_import_runs` set `job_uuid`')) {
                throw new RuntimeException('rollback after enqueue');
            }
        });
        try {
            $this->submit();
            $this->fail('Expected rollback');
        } catch (RuntimeException $exception) {
            $this->assertSame('rollback after enqueue', $exception->getMessage());
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('register_import_runs', 0);
        Storage::disk('local')->assertDirectoryEmpty('imports');
    }

    #[TestWith(['equipment'])]
    #[TestWith(['kpi'])]
    public function test_parallel_identical_books_and_worker_exit_before_ack_publish_once(string $dataset): void
    {
        if ($dataset === 'kpi') {
            config(['queue.kpi_async' => true]);
            $this->kpiBook(70);
        }
        $revision = DB::table('register_input_revisions')->where('dataset', $dataset);
        $before = $revision->value('revision');
        $submit = <<<'PHP'
            [$script, $dataset, $trigger, $path, $operator] = $argv;
            $result = app(App\Services\Dashboard\RegisterImportJournal::class)->{$dataset}(
                $path, 'queue.xlsx', 2097, trigger: $trigger, operatorId: $trigger === 'automatic' ? null : (int) $operator,
            );
            exit($result['errors'] ? 11 : 0);
            PHP;
        $uploads = [];
        foreach (['manual', 'automatic'] as $trigger) {
            $process = $this->process($submit, $dataset, $trigger, $this->path, (string) $this->user->id);
            $process->start();
            $uploads[] = $process;
        }
        foreach ($uploads as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
        }
        $this->assertDatabaseCount('jobs', 2);
        DB::beginTransaction();
        $revision->lockForUpdate()->sole();
        $workers = [$this->worker('exit'), $this->worker()];
        try {
            foreach ($workers as $worker) {
                $worker->start();
            }
            $deadline = microtime(true) + 15;
            do {
                $blocked = (int) DB::scalar("SELECT COUNT(*) FROM information_schema.processlist
                    WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND INFO LIKE '%register_input_revisions%for update%'");
                if ($blocked === 2) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            DB::commit();
            foreach ($workers as $index => $worker) {
                $this->assertSame($index ? 0 : 77, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
            $this->assertSame(2, $blocked);
        } finally {
            DB::rollBack(0);
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }

        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(2, DB::table('register_import_runs')->where('status', 'succeeded')->count());
        DB::table('jobs')->update(['reserved_at' => time() - 800]);
        $this->worker()->mustRun();
        $this->assertDatabaseCount('jobs', 0);
        if ($dataset === 'kpi') {
            $published = DB::table('service_kpi_month_versions')->where('year', 2097)->orderBy('month')->get();
            $this->assertSame([1, 3], $published->pluck('month')->all());
            $this->assertSame(1, $published->pluck('revision')->unique()->count());
            $this->assertSame(1, $published->pluck('run_id')->unique()->count());
            $this->assertDatabaseHas('service_kpi_registers', ['year' => 2097, 'revision' => $published[0]->revision]);
            $this->assertSame(['added', 'added', 'skipped', 'skipped'], DB::table('register_import_items')->orderBy('result')->pluck('result')->all());
            $this->assertSame([1, 1], DB::table('register_import_runs')->orderBy('id')->pluck('attempts')->all());

            return;
        }
        $this->assertSame($before + 1, $revision->value('revision'));
        $this->assertSame(1, DB::table('equipment_repair_archive')->where('year', 2097)->count());
        $this->assertSame(['added', 'skipped'], DB::table('register_import_items')->orderBy('result')->pluck('result')->all());
        $this->assertDatabaseCount('equipment_repair_versions', 0);
    }

    public function test_kpi_finalization_failure_rolls_back_and_a_lost_job_can_resume_publication(): void
    {
        config(['queue.kpi_async' => true]);
        $this->kpiBook(70);
        $original = $this->submit('kpi');
        $this->worker()->mustRun();
        $original = DB::table('register_import_runs')->find($original->id);
        $this->assertSame('succeeded', $original->status);
        $this->kpiBook(0, addIndicator: true);
        $replacement = $this->submit('kpi');

        $this->worker('fail')->mustRun();
        $this->assertDatabaseHas('register_import_runs', ['id' => $replacement->id, 'status' => 'retrying', 'attempts' => 1]);
        $this->assertDatabaseHas('service_kpi_registers', ['year' => 2097, 'revision' => $original->revision]);
        $this->assertDatabaseCount('service_kpi_month_versions', 2);
        $this->assertDatabaseMissing('service_kpi_indicators', ['code' => 'Dit_Queue_Mysql']);
        $this->assertDatabaseMissing('register_import_items', ['run_id' => $replacement->id]);
        Storage::disk('local')->assertExists($replacement->input_path);
        $this->makeAvailable(30);

        DB::table('jobs')->delete();
        DB::table('register_import_runs')->where('id', $replacement->id)->update(['activity_at' => now()->subHour()]);
        config(['queue.kpi_async' => false]);
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotSame($replacement->job_uuid, DB::table('register_import_runs')->where('id', $replacement->id)->value('job_uuid'));
        $this->worker()->mustRun();

        $this->assertDatabaseHas('register_import_runs', ['id' => $replacement->id, 'operation_id' => $replacement->operation_id, 'status' => 'succeeded', 'attempts' => 2]);
        $this->assertDatabaseHas('service_kpi_indicators', ['code' => 'Dit_Queue_Mysql']);
        $this->assertDatabaseCount('service_kpi_month_versions', 4);
        $published = DB::table('service_kpi_month_versions')->where('run_id', $replacement->id)->orderBy('month')->get();
        $this->assertSame([1, 3], $published->pluck('month')->all());
        $this->assertSame(1, $published->pluck('revision')->unique()->count());
        $this->assertNotSame($original->revision, $published[0]->revision);
        $this->assertSame([0.0], json_decode($published[0]->snapshot, true, flags: JSON_THROW_ON_ERROR)['services'][0]['rows'][0]['values']);
        Storage::disk('local')->assertMissing($replacement->input_path);
    }

    public function test_concurrent_manual_and_system_opim_workers_publish_once_even_after_exit_before_ack(): void
    {
        config(['queue.opim_async' => true]);
        $register = app(OpimRegister::class);
        $register->annual('gazprom', 2097, '2097-10-16');
        $path = $this->opimBook(['D6' => 'Двигатель очереди', 'Q6' => 0], year: 2097);
        $submit = <<<'PHP'
            [$script, $trigger, $path, $operator] = $argv;
            $result = app(App\Services\Dashboard\RegisterImportJournal::class)->opim(
                $path, 'queue.xlsx', 2097, kinds: ['gazprom'], trigger: $trigger,
                operatorId: $trigger === 'automatic' ? null : (int) $operator,
            );
            exit($result['gazprom']['errors'] ? 11 : 0);
            PHP;
        $uploads = [];
        foreach (['manual', 'automatic'] as $trigger) {
            $upload = $this->process($submit, $trigger, $path, (string) $this->user->id);
            $upload->start();
            $uploads[] = $upload;
        }
        foreach ($uploads as $upload) {
            $this->assertSame(0, $upload->wait(), $upload->getErrorOutput().$upload->getOutput());
        }
        $this->assertDatabaseCount('jobs', 2);
        $this->runBlockedOpimWorkers([4194], [$this->worker('exit'), $this->worker()], [77, 0]);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(2, DB::table('register_import_runs')->where('status', 'succeeded')->count());
        DB::table('jobs')->update(['reserved_at' => time() - 800]);
        $this->worker()->mustRun();

        $this->assertDatabaseCount('jobs', 0);
        $sheet = $register->sheet(4194);
        $this->assertSame(1, $sheet['revision']);
        $this->assertCount(1, $sheet['rows']);
        $this->assertSame(0, $sheet['rows'][0]['base']);
        $this->assertSame(['added', 'skipped'], DB::table('register_import_items')->orderBy('result')->pluck('result')->all());
        $this->assertSame([1, 1], DB::table('register_import_runs')->orderBy('id')->pluck('attempts')->all());
    }

    public function test_opim_shared_copy_survives_partial_success_and_lost_retry(): void
    {
        config(['queue.opim_async' => true]);
        $journal = app(RegisterImportJournal::class);
        $register = app(OpimRegister::class);
        $register->annual('gazprom', 2097, '2097-10-16');
        $register->annual('operators', 2097, '2097-10-16');
        $disk = Storage::disk('local');
        $path = $this->opimBook(['D6' => 'Двигатель ГТД'], ['B5' => 'Двигатель НО'], year: 2097);
        $runs = $journal->opim($path, 'queue.xlsx', 2097, operatorId: $this->user->id);
        $gas = DB::table('register_import_runs')->find($runs['gazprom']['id']);
        $operators = $runs['operators']['id'];
        $this->assertDatabaseHas('register_import_runs', ['id' => $operators, 'input_path' => $gas->input_path]);
        $this->runBlockedOpimWorkers([4194, 4195], [$this->worker('fail', $gas->id), $this->worker('fail', $gas->id)], [0, 0]);

        $this->assertDatabaseHas('register_import_runs', ['id' => $operators, 'status' => 'succeeded', 'attempts' => 1]);
        $this->assertDatabaseHas('register_import_runs', ['id' => $gas->id, 'status' => 'retrying', 'attempts' => 1]);
        $this->assertDatabaseHas('register_import_items', ['run_id' => $gas->id, 'result' => RegisterImportJournal::OPIM_PARAMETERS]);
        $this->assertDatabaseMissing('register_import_items', ['run_id' => $gas->id, 'result' => 'added']);
        $this->assertSame(0, $register->sheet(4194)['revision']);
        $this->assertSame(1, $register->sheet(4195)['revision']);
        $disk->assertExists($gas->input_path);
        $this->makeAvailable(30);

        DB::table('jobs')->delete();
        DB::table('register_import_runs')->where('id', $gas->id)->update(['activity_at' => now()->subHour()]);
        config(['queue.opim_async' => false]);
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNotSame($gas->job_uuid, DB::table('register_import_runs')->where('id', $gas->id)->value('job_uuid'));
        $this->worker()->mustRun();
        $this->assertDatabaseHas('register_import_runs', ['id' => $gas->id, 'operation_id' => $gas->operation_id, 'status' => 'succeeded', 'attempts' => 2]);
        $this->assertDatabaseHas('register_import_runs', ['id' => $operators, 'status' => 'succeeded', 'attempts' => 1]);
        $this->assertSame(1, $register->sheet(4194)['revision']);
        $disk->assertMissing($gas->input_path);

        config(['queue.opim_async' => true]);
        $revoked = $journal->opim($path, 'queue.xlsx', 2097, operatorId: $this->user->id);
        $revokedCopy = DB::table('register_import_runs')->where('id', $revoked['gazprom']['id'])->value('input_path');
        $this->user->update(['moonshine_user_role_id' => MoonshineUser::ROLE_VIEWER]);
        $this->worker()->mustRun();
        $this->worker()->mustRun();
        $this->assertSame(2, DB::table('register_import_runs')->whereIn('id', array_column($revoked, 'id'))->where('status', 'failed')->where('attempts', 1)->count());
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, $register->sheet(4195)['revision']);
        $disk->assertMissing($revokedCopy);
    }

    public function test_opim_registration_rolls_back_both_attempts_when_second_enqueue_fails(): void
    {
        config(['queue.opim_async' => true]);
        $path = $this->opimBook(['D6' => 'Двигатель очереди'], ['B5' => 'Двигатель очереди'], year: 2097);
        $inserts = 0;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$inserts): void {
            if (str_starts_with($sql, 'insert into `jobs`') && ++$inserts === 2) {
                throw new RuntimeException('Simulated second enqueue failure');
            }
        });
        $this->assertThrows(fn () => app(RegisterImportJournal::class)->opim($path, 'queue.xlsx', 2097, operatorId: $this->user->id), RuntimeException::class, 'Simulated second enqueue failure');
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->assertDatabaseCount('register_import_items', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame([], Storage::disk('local')->files('imports'));
    }

    /** @param list<Process> $workers */
    private function runBlockedOpimWorkers(array $registers, array $workers, array $exitCodes): void
    {
        $this->runBlockedWorkers(DB::table('opim_registers')->whereIn('id', $registers), $workers, $exitCodes);
    }

    /** @param list<Process> $workers */
    private function runBlockedWorkers(Builder $register, array $workers, array $exitCodes): void
    {
        DB::beginTransaction();
        try {
            $register->lockForUpdate()->get();
            foreach ($workers as $worker) {
                $worker->start();
            }
            $deadline = microtime(true) + 10;
            do {
                $blocked = (int) DB::scalar('SELECT COUNT(*) FROM information_schema.processlist
                    WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND INFO LIKE ?', ["%{$register->from}%for update%"]);
                if ($blocked === count($workers)) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            DB::commit();
            foreach ($workers as $index => $worker) {
                $this->assertSame($exitCodes[$index], $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
            }
            $this->assertSame(count($workers), $blocked);
        } finally {
            DB::rollBack(0);
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }
    }

    public function test_parallel_ssz_workers_publish_overlapping_days_once(): void
    {
        config(['queue.ssz_async' => true]);
        $register = DB::table('register_input_revisions')->where('dataset', 'ssz');
        $revision = $register->value('revision');
        $this->sszBook($this->path, ['01.01' => ['T5' => 0], '02.01' => ['T5' => 1]], 2097);
        $submit = <<<'PHP'
            [$script, $trigger, $path, $operator] = $argv;
            $result = app(App\Services\Dashboard\RegisterImportJournal::class)->ssz(
                $path, trigger: $trigger, operatorId: $trigger === 'manual' ? (int) $operator : null,
            );
            exit($result['errors'] ? 11 : 0);
            PHP;
        $manual = $this->process($submit, 'manual', $this->path, (string) $this->user->id);
        $automatic = $this->process($submit, 'automatic', $this->path, '');
        $manual->start();
        $automatic->start();
        foreach ([$manual, $automatic] as $upload) {
            $this->assertSame(0, $upload->wait(), $upload->getErrorOutput().$upload->getOutput());
        }
        $this->assertSame(1, DB::table('register_import_runs')->distinct()->count('sha256'));
        $this->sszBook($this->path, ['02.01' => ['T5' => 2], '03.01' => ['T5' => 3]], 2097);
        app(RegisterImportJournal::class)->ssz($this->path);
        $this->assertDatabaseCount('jobs', 3);

        $this->runBlockedWorkers($register, [$this->worker(), $this->worker(), $this->worker()], [0, 0, 0]);

        $this->assertSame(3, DB::table('register_import_runs')->where('status', 'succeeded')->count());
        $this->assertSame(['published' => 3, 'skipped' => 3],
            DB::table('ssz_import_sheets')->selectRaw('status, COUNT(*) AS quantity')->groupBy('status')->orderBy('status')->pluck('quantity', 'status')->all());
        $this->assertSame(3, DB::table('ssz_import_sheets')->distinct()->count('register_revision'));
        $this->assertSame($revision + 3, $register->value('revision'));
        $this->assertDatabaseCount('ssz_import_runs', 3);
        $this->assertSame(42, DB::table('ssz_rows')->whereYear('report_date', 2097)->count());
        $this->assertDatabaseCount('jobs', 0);
        Storage::disk('local')->assertDirectoryEmpty('imports');
    }

    public function test_ssz_resumes_after_intermediate_commit_and_ignores_a_stale_delivery_after_completion(): void
    {
        config(['queue.ssz_async' => true]);
        $this->sszBook($this->path, ['01.01' => ['A1' => 'Нет даты'], '02.01' => ['T5' => 0], '03.01' => ['T5' => 1]], 2097);
        $submission = app(RegisterImportJournal::class)->ssz($this->path);
        $run = DB::table('register_import_runs')->find($submission['id']);
        $payload = DB::table('jobs')->sole()->payload;
        $worker = $this->worker('ssz-exit');
        $this->assertSame(77, $worker->run(), $worker->getErrorOutput().$worker->getOutput());
        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'running', 'row_count' => 3, 'finished_at' => null]);
        $this->assertDatabaseHas('ssz_import_sheets', ['sheet_index' => 1, 'status' => 'rejected', 'report_date' => null]);
        $this->assertDatabaseHas('ssz_import_sheets', ['sheet_index' => 2, 'status' => 'published']);
        $this->assertDatabaseMissing('ssz_import_sheets', ['sheet_index' => 3]);
        $this->assertSame(14, DB::table('ssz_rows')->whereYear('report_date', 2097)->count());
        Storage::disk('local')->assertExists($run->input_path);
        DB::table('jobs')->update(['reserved_at' => time() - 800]);

        $this->worker()->mustRun();
        Queue::connection('database')->pushRaw($payload, 'imports');
        $this->worker()->mustRun();

        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'operation_id' => $run->operation_id, 'attempts' => 2, 'status' => 'partial']);
        $this->assertDatabaseCount('ssz_import_runs', 1);
        $this->assertSame(['rejected', 'published', 'published'], DB::table('ssz_import_sheets')->orderBy('sheet_index')->pluck('status')->all());
        $this->assertSame(28, DB::table('ssz_rows')->whereYear('report_date', 2097)->count());
        Storage::disk('local')->assertMissing($run->input_path);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_ssz_result_write_failure_rolls_back_only_that_day(bool $exhausted): void
    {
        config(['queue.ssz_async' => true]);
        $this->sszBook($this->path, ['01.01' => [], '02.01' => ['T5' => 0], '03.01' => ['T5' => 1], '04.01' => ['T5' => 2]], 2097);
        $submission = app(RegisterImportJournal::class)->ssz($this->path);
        $run = DB::table('register_import_runs')->find($submission['id']);
        $disk = Storage::disk('local');
        $this->worker('ssz-fail')->mustRun();
        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'retrying', 'attempts' => 1]);
        $this->assertDatabaseHas('ssz_import_sheets', ['sheet_index' => 2, 'status' => 'published']);
        $this->assertDatabaseMissing('ssz_import_sheets', ['sheet_index' => 3]);
        $this->assertDatabaseMissing('ssz_rows', ['report_date' => '2097-01-03']);
        $this->makeAvailable(30);
        $disk->assertExists($run->input_path);

        if ($exhausted) {
            $this->worker('ssz-fail')->mustRun();
            $this->makeAvailable(120);
            $this->worker('ssz-fail')->mustRun();
            $this->assertDatabaseHas('failed_jobs', ['uuid' => $run->job_uuid]);
            $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'partial', 'attempts' => 3]);
            $this->assertSame(['empty', 'published'], DB::table('ssz_import_sheets')->orderBy('sheet_index')->pluck('status')->all());
            $this->assertSame(14, DB::table('ssz_rows')->whereYear('report_date', 2097)->count());
        } else {
            DB::table('jobs')->delete();
            DB::table('register_import_runs')->where('id', $run->id)->update(['activity_at' => now()->subHour()]);
            touch($disk->path($run->input_path), time() - 172800);
            $this->artisan('dashboard:maintain-imports')->assertSuccessful();
            $disk->assertExists($run->input_path);
            $this->assertNotSame($run->job_uuid, DB::table('register_import_runs')->find($run->id)->job_uuid);
            $this->worker()->mustRun();
            $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'operation_id' => $run->operation_id, 'status' => 'succeeded', 'attempts' => 2]);
            $this->assertSame(['empty', 'published', 'published', 'published'], DB::table('ssz_import_sheets')->orderBy('sheet_index')->pluck('status')->all());
            $this->assertSame(42, DB::table('ssz_rows')->whereYear('report_date', 2097)->count());
        }
        $disk->assertMissing($run->input_path);
        $this->assertDatabaseCount('ssz_import_runs', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_failed_publication_rolls_back_history_and_retries_until_success_or_exhaustion(): void
    {
        $this->submit();
        $this->worker()->mustRun();
        $this->book(33);
        $replacement = $this->submit();
        $this->worker('fail')->mustRun();
        $this->assertDatabaseHas('register_import_runs', ['id' => $replacement->id, 'status' => 'retrying']);
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 12]);
        $this->assertDatabaseCount('equipment_repair_versions', 0);
        $this->assertDatabaseMissing('register_import_items', ['run_id' => $replacement->id]);
        Storage::disk('local')->assertExists($replacement->input_path);
        $this->makeAvailable(30);
        $this->worker()->mustRun();
        $this->assertDatabaseHas('register_import_runs', ['id' => $replacement->id, 'attempts' => 2, 'status' => 'succeeded']);
        $this->assertDatabaseCount('equipment_repair_versions', 1);

        $this->book(44);
        $failed = $this->submit();
        foreach ([30, 120, null] as $delay) {
            $this->worker('fail')->mustRun();
            if ($delay) {
                $this->makeAvailable($delay);
            }
        }
        $this->assertDatabaseHas('failed_jobs', ['uuid' => $failed->job_uuid, 'queue' => 'imports']);
        $this->assertDatabaseHas('register_import_runs', ['id' => $failed->id, 'attempts' => 3, 'status' => 'failed']);
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 33]);
        $this->assertDatabaseCount('equipment_repair_versions', 1);
        $this->assertDatabaseCount('register_import_items', 3);
        Storage::disk('local')->assertMissing($failed->input_path);
    }

    public function test_lost_delivery_is_recovered_and_permanent_failures_are_not_retried(): void
    {
        $lost = $this->submit();
        DB::table('register_import_runs')->where('id', $lost->id)->update(['activity_at' => now()->subHour(), 'status' => 'running']);
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertSame($lost->job_uuid, DB::table('register_import_runs')->sole()->job_uuid);
        DB::table('jobs')->delete();
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->worker()->mustRun();
        $this->assertDatabaseHas('register_import_runs', ['operation_id' => $lost->operation_id, 'status' => 'succeeded']);
        $this->book(55);
        $disk = Storage::disk('local');
        $disk->delete($this->submit()->input_path);
        $bad = $this->submit();
        $disk->put($bad->input_path, str_repeat('X', $bad->file_size));
        $this->submit();
        $this->worker()->mustRun();
        $this->worker()->mustRun();
        $this->user->update(['moonshine_user_role_id' => MoonshineUser::ROLE_VIEWER]);
        $this->worker()->mustRun();
        $this->assertSame(3, DB::table('register_import_runs')->where('status', 'failed')->where('attempts', 1)->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2097, 'park' => 12]);
        $this->assertDatabaseCount('equipment_repair_versions', 0);
    }

    private function makeAvailable(int $delay): void
    {
        $job = DB::table('jobs')->sole();
        $this->assertSame($delay, $job->available_at - $job->created_at);
        DB::table('jobs')->where('id', $job->id)->update(['available_at' => time() - 1]);
    }

    private function book(int $park): void
    {
        (new RegisterWorkbook('equipment'))->write($this->path, [
            RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER, ['Январь', '999', $park, 1, 0, 0],
        ]);
    }

    private function kpiBook(int $value, bool $addIndicator = false): void
    {
        $indicator = DB::table('service_kpi_indicators')->where('code_key', 'dit_01')->sole();
        $group = DB::table('service_kpi_groups')->where('id', $indicator->group_id)->sole();
        $rows = [
            [ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь', 'Март'], [$group->name],
            [$indicator->code, $indicator->name, $value, $value],
        ];
        if ($addIndicator) {
            $rows[] = ['Dit_Queue_Mysql', 'Новый факт', 1];
        }
        app(ServiceKpiWorkbook::class)->write($this->path, $rows);
    }

    private function submit(string $dataset = 'equipment'): stdClass
    {
        $result = app(RegisterImportJournal::class)->{$dataset}($this->path, 'queue.xlsx', 2097, 'replace', operatorId: $this->user->id);

        return DB::table('register_import_runs')->find($result['id']);
    }

    private function process(string $code, string ...$arguments): Process
    {
        $bootstrap = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();
            if (DB::scalar('SELECT DATABASE()') !== getenv('IMPORT_QUEUE_SCHEMA') || basename(storage_path()) !== getenv('IMPORT_QUEUE_SCHEMA')) {
                exit(10);
            }
            PHP;

        return new Process([PHP_BINARY, '-r', $bootstrap."\n".$code, ...$arguments], base_path(), [
            'APP_ENV' => 'testing', 'KPI_IMPORT_ASYNC' => config('queue.kpi_async') ? 'true' : 'false',
            'OPIM_IMPORT_ASYNC' => config('queue.opim_async') ? 'true' : 'false',
            'SSZ_IMPORT_ASYNC' => config('queue.ssz_async') ? 'true' : 'false',
        ], timeout: 30);
    }

    private function worker(string $fault = '', ?int $runId = null): Process
    {
        $code = <<<'PHP'
            $exitAfterSheet = false;
            Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitted::class,
                static function () use (&$exitAfterSheet): void {
                    if ($exitAfterSheet) {
                        exit(77);
                    }
                });
            DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($argv, &$exitAfterSheet): void {
                if (str_starts_with($sql, 'insert into `ssz_import_sheets`')) {
                    $exitAfterSheet = $argv[1] === 'ssz-exit' && $bindings[1] === 2;
                    if ($argv[1] === 'ssz-fail' && $bindings[1] === 3) {
                        throw new RuntimeException('Simulated sheet result write failure');
                    }
                }
                if ($argv[1] === 'exit' && str_starts_with($sql, 'delete from `jobs`')) {
                    exit(77);
                }
                if ($argv[1] === 'fail' && str_contains($sql, '`finished_at` =') && in_array('succeeded', $bindings, true)
                    && ($argv[2] === '' || (int) $argv[2] === end($bindings))) {
                    throw new RuntimeException('Simulated journal failure');
                }
            });
            exit($kernel->call('queue:work', ['connection' => 'database', '--queue' => 'imports', '--once' => true, '--no-interaction' => true]));
            PHP;

        return $this->process($code, $fault, (string) $runId);
    }
}
