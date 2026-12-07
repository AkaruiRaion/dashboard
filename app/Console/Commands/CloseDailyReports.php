<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DataEntry\AttendanceClosure;
use Illuminate\Console\Command;

class CloseDailyReports extends Command
{
    protected $signature = 'dashboard:close-daily-reports';

    protected $description = 'Закрыть суточную явку по календарю предприятия';

    public function handle(AttendanceClosure $attendance): int
    {
        $this->info('Закрыто форм явки: '.$attendance->closeDue());

        return self::SUCCESS;
    }
}
