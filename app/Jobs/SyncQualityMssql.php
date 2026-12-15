<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Dashboard\QualityMssqlSource;
use App\Services\Dashboard\QualityMssqlSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncQualityMssql implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public array $backoff = [30, 60];

    public function __construct(public readonly int $runId) {}

    public function handle(QualityMssqlSync $sync, QualityMssqlSource $source): void
    {
        if (! $sync->process($this->runId, $this->job->uuid(), $source, $this->attempts() >= $this->tries)) {
            $this->release(60);
        }
    }

    public function failed(?Throwable $error): void
    {
        app(QualityMssqlSync::class)->recordFailure($this->runId, $this->job->uuid(),
            'quality_job_error', 'Не удалось завершить синхронизацию качества.');
    }
}
