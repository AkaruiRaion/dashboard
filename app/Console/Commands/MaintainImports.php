<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Dashboard\ImportFiles;
use App\Services\Dashboard\ImportQueue;
use App\Services\Dashboard\ImportSources;
use App\Services\Dashboard\QualityMssqlSync;
use App\Services\Dashboard\RegisterImportJournal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MaintainImports extends Command
{
    protected $signature = 'dashboard:maintain-imports';

    protected $description = 'Восстановить потерянные задания импорта и удалить неиспользуемые копии';

    public function handle(ImportQueue $queue, RegisterImportJournal $journal, ImportFiles $files, ImportSources $sources, QualityMssqlSync $quality): int
    {
        if (! Schema::hasColumn('register_import_runs', 'operation_id')) {
            return self::SUCCESS;
        }

        $queue->recover($journal);
        $files->prune();
        if (Schema::hasTable('import_source_states')) {
            $quality->recover();
            foreach (DB::table('import_source_states')->where('source', '<>', QualityMssqlSync::SOURCE)->whereNotNull('run_ids')->pluck('source') as $source) {
                $sources->status($source);
            }
        }

        return self::SUCCESS;
    }
}
