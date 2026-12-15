<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Dashboard\ImportSources;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class CheckImportSources extends Command
{
    protected $signature = 'dashboard:import-source {source?} {--due} {--status} {--retry}';

    protected $description = 'Поставить проверку SMB-источника или вывести его состояние';

    public function handle(ImportSources $sources): int
    {
        $codes = array_keys(config('import_sources.sources'));
        $source = $this->argument('source');
        if (($source !== null && ! in_array($source, $codes, true))
            || ($this->option('retry') && ($this->option('due') || $this->option('status')))
            || ($this->option('due') && $this->option('status'))
            || ($source === null && ! $this->option('due') && ! $this->option('status'))) {
            $this->error('Укажите equipment, kpi, opim или ssz. Доступны --status и --retry.');

            return self::FAILURE;
        }
        if (! Schema::hasTable('import_source_states')) {
            $this->error('Выполните миграцию состояния SMB-источников.');

            return self::FAILURE;
        }
        foreach ($source === null ? $codes : [$source] as $code) {
            if ($this->option('status')) {
                $this->line(json_encode(['source' => $code] + $sources->status($code), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            } elseif ($sources->enqueue($code, $this->option('due'), $this->option('retry'))) {
                $this->info("$code — проверка поставлена в очередь.");
            } elseif (! $this->option('due')) {
                $this->line("$code — источник выключен или проверка уже поставлена.");
            }
        }

        return self::SUCCESS;
    }
}
