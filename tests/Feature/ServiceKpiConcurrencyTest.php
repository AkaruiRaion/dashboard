<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ServiceKpiConcurrencyTest extends TestCase
{
    public function test_simultaneous_identical_uploads_publish_one_revision_per_change(): void
    {
        $schema = getenv('KPI_CONCURRENCY_SCHEMA');
        if (! is_string($schema) || ! str_starts_with($schema, 'kpi_test_')) {
            $this->markTestSkipped('Для проверки требуется отдельная подготовленная схема MySQL.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame($schema, DB::connection()->getDatabaseName());
        $year = 2093;
        $this->assertDatabaseMissing('service_kpi_registers', ['year' => $year]);
        $this->assertDatabaseMissing('service_kpi_month_versions', ['year' => $year]);

        try {
            $this->race($year, false, 70);
            $this->assertSame(1, DB::table('service_kpi_month_versions')->where('year', $year)->count());
            $this->race($year, true, 80);
            $versions = DB::table('service_kpi_month_versions')->where('year', $year)->orderBy('version')->get();
            $this->assertSame([1, 2], $versions->pluck('version')->all());
            $this->assertDatabaseHas('service_kpi_registers', ['year' => $year, 'revision' => $versions[1]->revision]);
            $this->assertEquals([70, 80], $versions->map(fn (object $version): float => json_decode($version->snapshot, true, flags: JSON_THROW_ON_ERROR)['services'][0]['rows'][0]['values'][0])->all());
        } finally {
            DB::table('service_kpi_month_versions')->where('year', $year)->delete();
            DB::table('service_kpi_registers')->where('year', $year)->delete();
        }
    }

    private function race(int $year, bool $replace, int $value): void
    {
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            if (DB::connection()->getDatabaseName() !== getenv('KPI_CONCURRENCY_SCHEMA')) {
                exit(10);
            }
            $indicator = DB::table('service_kpi_indicators')->where('code_key', 'dit_01')->sole();
            $group = DB::table('service_kpi_groups')->where('id', $indicator->group_id)->sole();
            app(App\Services\Dashboard\ServiceKpiWorkbook::class)->publishRows((int) $argv[1], 'race.xlsx', [
                1 => [App\Services\Dashboard\ServiceKpiWorkbook::CODE_HEADER, 'Наименование', 'Январь'],
                [$group->name],
                [$indicator->code, $indicator->name, (int) $argv[3]],
            ], (bool) $argv[2]);
            PHP;
        $workers = [];
        DB::beginTransaction();
        try {
            DB::table('register_input_revisions')->where('dataset', 'kpi')->lockForUpdate()->sole();
            for ($i = 0; $i < 2; $i++) {
                $process = new Process([PHP_BINARY, '-r', $worker, (string) $year, $replace ? '1' : '0', (string) $value], base_path(), ['APP_ENV' => 'testing'], timeout: 15);
                $process->disableOutput();
                $process->start();
                $workers[] = $process;
            }
            $deadline = microtime(true) + 10;
            do {
                $ready = (int) DB::scalar(<<<'SQL'
                    SELECT COUNT(*) FROM information_schema.processlist
                    WHERE DB = DATABASE() AND ID <> CONNECTION_ID()
                    AND INFO LIKE '%register_input_revisions%for update%'
                    SQL);
                if ($ready === count($workers)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertSame(count($workers), $ready, 'Оба импорта должны ждать блокировку KPI.');
            DB::commit();

            foreach ($workers as $process) {
                $this->assertSame(0, $process->wait());
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $process) {
                $process->stop();
            }
        }
    }
}
