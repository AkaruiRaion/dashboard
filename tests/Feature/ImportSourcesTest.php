<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MoonshineUser;
use App\Services\Dashboard\ImportFiles;
use App\Services\Dashboard\ImportSources;
use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\RegisterWorkbook;
use App\Services\Dashboard\ServiceKpiWorkbook;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\BuildsOpimWorkbook;
use Tests\BuildsSszWorkbook;
use Tests\TestCase;

class ImportSourcesTest extends TestCase
{
    use BuildsOpimWorkbook, BuildsSszWorkbook, LazilyRefreshDatabase;

    private string $path;

    protected function tearDown(): void
    {
        $this->removeOpimBooks();
        parent::tearDown();
    }

    #[TestWith(['equipment', 1])]
    #[TestWith(['kpi', 1])]
    #[TestWith(['opim', 2])]
    #[TestWith(['ssz', 1])]
    public function test_new_books_are_queued_once_and_next_versions_preserve_manual_publications(string $source, int $attempts): void
    {
        $this->configure($source);
        $this->book($source, 1);
        $operator = MoonshineUser::factory()->create();
        config(["queue.{$source}_async" => true]);
        $this->artisan('dashboard:import-source', ['source' => $source, '--retry' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        config(["import_sources.sources.$source.enabled" => true]);

        $this->artisan('dashboard:import-source', ['source' => $source])->assertSuccessful();
        $this->artisan('dashboard:import-source', ['source' => $source])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->consume('integrations');

        $automatic = DB::table('register_import_runs')->where('trigger', 'automatic');
        $this->assertSame($attempts, (clone $automatic)->where('status', 'queued')->count());
        $this->assertSame(1, (clone $automatic)->distinct()->count('input_path'));
        $this->assertNull($this->state($source)['last_synchronized_at']);

        $journal = app(RegisterImportJournal::class);
        match ($source) {
            'equipment', 'kpi' => $journal->{$source}($this->path, 'manual.xlsx', 2027, operatorId: $operator->id),
            'opim' => $journal->opim($this->path, 'manual.xlsx', 2027, operatorId: $operator->id),
            'ssz' => $journal->ssz($this->path, 'manual.xlsx', 'manual', $operator->id),
        };
        // Apply the manual attempt before its automatic counterpart on the same book.
        DB::table('jobs')->where('id', '<=', DB::table('jobs')->orderBy('id')->skip($attempts - 1)->value('id'))
            ->update(['available_at' => time() + 60]);
        $this->consumeImports($attempts);
        DB::table('jobs')->update(['available_at' => time() - 1]);
        $this->consumeImports($attempts);
        $this->assertSame('succeeded', $this->state($source)['result']);
        $this->assertNotNull($this->state($source)['last_synchronized_at']);

        $this->poll($source);
        $this->assertSame($attempts, (clone $automatic)->count());
        $this->assertSame('unchanged', $this->state($source)['diagnostic']);

        $this->book($source, 2);
        $this->poll($source);
        $this->assertSame($attempts, (clone $automatic)->where('status', 'queued')->count());
        $this->consumeImports($attempts);

        $this->assertSame('succeeded', $this->state($source)['result']);
        $this->assertSame(2 * $attempts, $automatic->count());
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame([], Storage::disk('local')->files('imports'));
        match ($source) {
            'equipment' => $this->assertDatabaseHas('equipment_repair_archive', ['year' => 2027, 'unit' => '999', 'park' => 1]),
            'kpi' => $this->assertSame(1, DB::table('service_kpi_month_versions')->where('year', 2027)->count()),
            'opim' => $this->assertSame([1, 2], DB::table('opim_registers')->whereIn('id', [4054, 4055])->orderBy('revision')->pluck('revision')->all()),
            'ssz' => $this->assertSame(['published' => 2, 'skipped' => 2], DB::table('ssz_import_sheets')
                ->selectRaw('status, count(*) as count')->groupBy('status')->orderBy('status')->pluck('count', 'status')->all()),
        };
    }

    #[TestWith(['equipment'])]
    #[TestWith(['kpi'])]
    #[TestWith(['opim'])]
    #[TestWith(['ssz'])]
    public function test_missing_directories_and_files_without_the_correct_marker_do_not_queue_imports(string $source): void
    {
        $this->configure($source, ['enabled' => true, 'ready' => 'marker', 'stable' => true]);
        $this->freezeTime();
        $this->poll($source);
        $this->assertSame('directory_unavailable', $this->state($source)['diagnostic']);

        $this->book($source, 1);
        $this->poll($source);
        $this->assertSame('not_ready', $this->state($source)['diagnostic']);

        file_put_contents($this->path.'.ready', str_repeat('0', 64));
        $this->poll($source);
        $this->assertSame('waiting_for_stability', $this->state($source)['diagnostic']);
        $this->travel(60)->minutes();
        $this->poll($source);
        $this->assertSame('not_ready', $this->state($source)['diagnostic']);

        file_put_contents($this->path.'.ready', hash_file('sha256', $this->path)."\n");
        $this->poll($source);
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->travel(60)->minutes();
        $this->poll($source);
        $this->assertSame('registered', $this->state($source)['diagnostic']);
    }

    public function test_production_and_disabled_workers_cannot_process_queued_sources(): void
    {
        $this->configure('equipment', ['enabled' => true]);
        $this->book('equipment', 1);
        $this->app->instance('env', 'production');
        $this->artisan('dashboard:import-source', ['source' => 'equipment', '--retry' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);

        config(['import_sources.allow_production' => true]);
        $this->artisan('dashboard:import-source', ['source' => 'equipment'])->assertSuccessful();
        config(['import_sources.enabled' => false]);
        $this->consume('integrations');

        $this->assertDatabaseCount('register_import_runs', 0);
        $this->assertNull($this->state('equipment')['last_checked_at']);
    }

    #[TestWith(['equipment'])]
    #[TestWith(['kpi'])]
    #[TestWith(['opim'])]
    #[TestWith(['ssz'])]
    public function test_a_change_during_copy_is_detected_before_registration(string $source): void
    {
        $this->configure($source, ['enabled' => true]);
        $this->book($source, 1);
        $this->partialMock(ImportFiles::class)->shouldReceive('stage')->once()->andReturnUsing(function (string $copy, $stream, int $limit): int {
            $size = (new ImportFiles)->stage($copy, $stream, $limit);
            touch($this->path, time() + 60);

            return $size;
        });

        $this->poll($source);

        $this->assertSame('file_changed', $this->state($source)['diagnostic']);
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->assertSame([], Storage::disk('local')->files('imports'));
    }

    public function test_disabling_during_copy_prevents_registration_even_after_immediate_reenable(): void
    {
        $this->configure('equipment', ['enabled' => true]);
        $this->book('equipment', 1);
        $user = MoonshineUser::factory()->create();
        $this->partialMock(ImportFiles::class)->shouldReceive('stage')->once()->andReturnUsing(
            static function (string $copy, $stream, int $limit) use ($user): int {
                $size = (new ImportFiles)->stage($copy, $stream, $limit);
                $sources = app(ImportSources::class);
                $sources->configure('equipment', false, 10, $user->id);
                $sources->configure('equipment', true, 10, $user->id);

                return $size;
            }
        );

        $this->poll('equipment');
        $this->assertDatabaseEmpty('register_import_runs');
        $this->assertDatabaseEmpty('jobs');
        $this->assertSame([], Storage::disk('local')->files('imports'));
    }

    public function test_damaged_and_oversized_workbooks_are_rejected_before_registration(): void
    {
        $this->configure('ssz', ['enabled' => true, 'max_bytes' => 32]);
        mkdir(dirname($this->path));
        file_put_contents($this->path, str_repeat('0', 33));
        $this->poll('ssz');
        $this->assertSame('too_large', $this->state('ssz')['diagnostic']);

        file_put_contents($this->path, 'damaged');
        $this->poll('ssz');

        $this->assertSame('invalid_workbook', $this->state('ssz')['diagnostic']);
        $this->assertDatabaseCount('register_import_runs', 0);
    }

    public function test_smb_accepts_large_ssz_books_and_keeps_the_other_sources_at_8_mib(): void
    {
        $this->configure('ssz', ['enabled' => true]);
        $this->book('ssz', 1);
        $this->padSszBook($this->path, 12 * 1024 * 1024 + 900 * 1024);
        $this->poll('ssz');
        $this->consume('imports');
        $this->assertSame('succeeded', $this->state('ssz')['result']);

        config([
            'import_sources.sources.equipment.enabled' => true,
            'import_sources.sources.equipment.directory' => dirname($this->path),
            'import_sources.sources.equipment.filename' => basename($this->path),
            'import_sources.sources.equipment.ready' => 'rename',
        ]);
        $this->poll('equipment');
        $this->assertSame('too_large', $this->state('equipment')['diagnostic']);

        $this->padSszBook($this->path, 16 * 1024 * 1024);
        $this->poll('ssz');
        $this->assertSame('too_large', $this->state('ssz')['diagnostic']);
        $this->assertDatabaseCount('register_import_runs', 1);
    }

    public function test_registration_and_state_roll_back_together_and_a_lost_job_is_resumed(): void
    {
        $this->configure('equipment', ['enabled' => true]);
        $this->book('equipment', 1);
        $once = true;
        DB::connection()->beforeExecuting(static function (string $sql) use (&$once): void {
            if ($once && str_starts_with($sql, 'update "import_source_states" set "run_ids"')) {
                $once = false;
                throw new RuntimeException('Simulated registration failure');
            }
        });
        $this->artisan('dashboard:import-source', ['source' => 'equipment'])->assertSuccessful();
        $job = Queue::connection('database')->pop('integrations');
        try {
            $job->fire();
            $this->fail('Expected registration to roll back.');
        } catch (RuntimeException $error) {
            $this->assertSame('Simulated registration failure', $error->getMessage());
            $job->release(0);
        }
        $this->assertDatabaseCount('register_import_runs', 0);
        $this->assertSame('technical_error', $this->state('equipment')['diagnostic']);
        $this->assertSame([], Storage::disk('local')->files('imports'));

        $this->consume('integrations');
        $run = DB::table('register_import_runs')->sole();
        DB::table('jobs')->delete();
        DB::table('register_import_runs')->update(['activity_at' => now()->subHour()]);
        $this->artisan('dashboard:maintain-imports')->assertSuccessful();
        $this->consume('imports');

        $this->assertDatabaseHas('register_import_runs', ['id' => $run->id, 'status' => 'succeeded', 'attempts' => 1]);
        $this->assertSame('succeeded', $this->state('equipment')['result']);
    }

    public function test_only_the_failed_opim_sheet_is_retried_on_request(): void
    {
        $this->configure('opim', ['enabled' => true]);
        mkdir(dirname($this->path));
        copy($this->opimBook(gas: ['D6' => 'Газпром'], operators: ['B5' => 'Двигатель 1', 'B83' => 'двигатель 1']), $this->path);
        $this->poll('opim');
        $this->consumeImports(2);
        $first = $this->state('opim');
        $this->assertSame('partial', $first['result']);
        $this->assertNull($first['last_synchronized_at']);

        $this->poll('opim');
        $this->assertDatabaseCount('register_import_runs', 2);
        $this->poll('opim', retry: true);
        $second = $this->state('opim');

        $this->assertDatabaseCount('register_import_runs', 3);
        $this->assertSame('pending', $second['result']);
        $this->assertSame($first['runs']['gazprom'], $second['runs']['gazprom']);
        $this->assertNotSame($first['runs']['operators'], $second['runs']['operators']);
    }

    public function test_a_partial_ssz_run_leaves_the_new_day_published_and_does_not_repeat_by_itself(): void
    {
        $this->configure('ssz', ['enabled' => true]);
        mkdir(dirname($this->path));
        $this->sszBook($this->path, ['01.01' => ['T5' => 0], '02.01' => ['A1' => 'Дата отсутствует', 'T5' => 1]]);
        $this->poll('ssz');
        $this->consume('imports');

        $this->assertSame('partial', $this->state('ssz')['result']);
        $this->assertNull($this->state('ssz')['last_synchronized_at']);
        $this->assertSame(['published', 'rejected'], DB::table('ssz_import_sheets')->orderBy('sheet_index')->pluck('status')->all());

        $this->poll('ssz');
        $this->assertDatabaseCount('register_import_runs', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_the_scheduler_queues_only_due_enabled_sources_without_opening_the_directory(): void
    {
        $this->configure('ssz', ['enabled' => true]);
        $this->freezeTime();

        $this->artisan('dashboard:import-source', ['--due' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNull($this->state('ssz')['last_checked_at']);
        $this->consume('integrations');
        $this->artisan('dashboard:import-source', ['--due' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->travel(15)->minutes();
        $this->artisan('dashboard:import-source', ['--due' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
    }

    private function configure(string $source, array $settings = []): void
    {
        $disk = Storage::fake('local');
        $this->path = $disk->path('incoming/book.xlsx');
        config(['import_sources.enabled' => true]);
        foreach ($settings + ['directory' => dirname($this->path), 'filename' => 'book.xlsx', 'year' => 2027,
            'ready' => 'rename', 'stable' => false] as $name => $value) {
            config(["import_sources.sources.$source.$name" => $value]);
        }
    }

    private function book(string $source, int $version): void
    {
        if (! is_dir(dirname($this->path))) {
            mkdir(dirname($this->path));
        }
        if ($source === 'equipment') {
            (new RegisterWorkbook('equipment'))->write($this->path, [
                RegisterWorkbook::EQUIPMENT_MONTHLY_HEADER, ['Январь', '999', $version, 1, 0, 0],
            ]);
        } elseif ($source === 'kpi') {
            $indicator = DB::table('service_kpi_indicators')->where('code_key', 'dit_01')->sole();
            $group = DB::table('service_kpi_groups')->find($indicator->group_id);
            app(ServiceKpiWorkbook::class)->write($this->path, [
                [ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь'], [$group->name],
                [$indicator->code, $indicator->name, $version],
            ]);
        } elseif ($source === 'opim') {
            $gas = $version === 1 ? ['D6' => 'Газпром'] : ['D6' => 'Новый двигатель'];
            copy($this->opimBook(gas: $gas, operators: ['B5' => 'Двигатель 1']), $this->path);
        } else {
            $days = ['01.01' => ['T5' => $version]];
            $this->sszBook($this->path, $version === 1 ? $days : $days + ['02.01' => ['T5' => 0]]);
        }
    }

    private function poll(string $source, bool $retry = false): void
    {
        $this->artisan('dashboard:import-source', ['source' => $source, '--retry' => $retry])->assertSuccessful();
        $this->consume('integrations');
    }

    private function consumeImports(int $quantity): void
    {
        for ($index = 0; $index < $quantity; $index++) {
            $this->consume('imports');
        }
    }

    private function consume(string $queue): void
    {
        $job = Queue::connection('database')->pop($queue);
        $this->assertNotNull($job);
        $job->fire();
        if (! $job->isReleased()) {
            $job->delete();
        }
    }

    private function state(string $source): array
    {
        return app(ImportSources::class)->status($source);
    }
}
