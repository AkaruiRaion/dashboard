<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DataEntry\DailyReportClosure;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class CloseDailyReports extends Command
{
    protected $signature = 'dashboard:close-reports';

    protected $description = 'Закрыть отчёты с истёкшим сроком по календарю предприятия';

    public function handle(DailyReportClosure $reports): int
    {
        $failed = false;
        $closed = 0;
        foreach ($reports->due(CarbonImmutable::now()) as [$division, $date, $cutoff]) {
            try {
                if ($reports->close($division, $date, $cutoff)) {
                    $closed++;
                }
            } catch (Throwable $error) {
                report($error);
                $this->error("Ошибка закрытия: подразделение {$division}, дата {$date}.");
                $failed = true;
            }
        }
        $this->info("Закрыто отчётов: {$closed}.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
