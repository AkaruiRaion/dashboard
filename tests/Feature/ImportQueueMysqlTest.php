<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use stdClass;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ImportQueueMysqlTest extends TestCase
{
    private MoonshineUser $user;

    private string $path;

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
        $this->user = MoonshineUser::factory()->create();
        $this->path = storage_path('framework/cache/queue.xlsx');
        $this->book(12);
    }

    protected function tearDown(): void
    {
        if (isset($this->user)) {
            DB::rollBack(0);
            DB::table('jobs')->where('queue', 'imports')->delete();
            DB::table('failed_jobs')->whereIn('uuid', DB::table('register_import_runs')->select('job_uuid'))->delete();
            DB::table('equipment_repair_versions')->whereIn('source_key', DB::table('equipment_repair_archive')->where('year', 2097)->select('source_key'))->delete();
            DB::table('equipment_repair_archive')->where('year', 2097)->delete();
            DB::table('register_import_items')->whereIn('run_id', DB::table('register_import_runs')->where('report_year', 2097)->select('id'))->delete();
            DB::table('register_import_runs')->where('report_year', 2097)->delete();
            $this->user->delete();
            unlink($this->path);
        }
        parent::tearDown();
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

    public function test_parallel_identical_books_and_worker_exit_before_ack_publish_once(): void
    {
        $revision = DB::table('register_input_revisions')->where('dataset', 'equipment');
        $before = $revision->value('revision');
        $submit = <<<'PHP'
            $automatic = $argv[1] === 'automatic';
            $result = app(App\Services\Dashboard\RegisterImportJournal::class)->equipment(
                $argv[2], 'queue.xlsx', 2097, trigger: $argv[1], operatorId: $automatic ? null : (int) $argv[3],
            );
            exit($result['errors'] ? 11 : 0);
            PHP;
        $uploads = [];
        foreach (['manual', 'automatic'] as $trigger) {
            $process = $this->process($submit, $trigger, $this->path, (string) $this->user->id);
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
        $this->assertSame($before + 1, $revision->value('revision'));
        $this->assertSame(1, DB::table('equipment_repair_archive')->where('year', 2097)->count());
        $this->assertSame(['added', 'skipped'], DB::table('register_import_items')->orderBy('result')->pluck('result')->all());
        $this->assertDatabaseCount('equipment_repair_versions', 0);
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

    private function submit(): stdClass
    {
        $result = app(RegisterImportJournal::class)->equipment($this->path, 'queue.xlsx', 2097, 'replace', operatorId: $this->user->id);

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

        return new Process([PHP_BINARY, '-r', $bootstrap."\n".$code, ...$arguments], base_path(), ['APP_ENV' => 'testing'], timeout: 30);
    }

    private function worker(string $fault = ''): Process
    {
        $code = <<<'PHP'
            DB::connection()->beforeExecuting(static function (string $sql, array $bindings) use ($argv): void {
                if ($argv[1] === 'exit' && str_starts_with($sql, 'delete from `jobs`')) {
                    exit(77);
                }
                if ($argv[1] === 'fail' && str_contains($sql, '`finished_at` =') && in_array('succeeded', $bindings, true)) {
                    throw new RuntimeException('Simulated journal failure');
                }
            });
            exit($kernel->call('queue:work', ['connection' => 'database', '--queue' => 'imports', '--once' => true, '--no-interaction' => true]));
            PHP;

        return $this->process($code, $fault);
    }
}
