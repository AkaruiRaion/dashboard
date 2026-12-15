<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Dashboard\QualityMssqlSync;
use Illuminate\Console\Command;

class QueueQualitySync extends Command
{
    protected $signature = 'dashboard:queue-quality-sync';

    protected $description = 'Поставить плановую выгрузку качества из MSSQL в очередь';

    public function handle(QualityMssqlSync $sync): int
    {
        $sync->enqueue('due');

        return self::SUCCESS;
    }
}
