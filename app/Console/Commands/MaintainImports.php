<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Dashboard\ImportFiles;
use App\Services\Dashboard\ImportQueue;
use App\Services\Dashboard\RegisterImportJournal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class MaintainImports extends Command
{
    protected $signature = 'dashboard:maintain-imports';

    protected $description = 'Восстановить потерянные задания импорта и удалить неиспользуемые копии';

    public function handle(ImportQueue $queue, RegisterImportJournal $journal, ImportFiles $files): int
    {
        if (! Schema::hasColumn('register_import_runs', 'operation_id')) {
            return self::SUCCESS;
        }

        $queue->recover($journal);
        $files->prune();

        return self::SUCCESS;
    }
}
