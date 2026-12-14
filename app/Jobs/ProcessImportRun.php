<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Dashboard\RegisterImportJournal;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessImportRun implements ShouldQueue
{
    use Queueable;

    public const int TIMEOUT = 600;

    public const int ATTEMPTS = 3;

    public int $timeout = self::TIMEOUT;

    public int $tries = self::ATTEMPTS;

    public array $backoff = [30, 120];

    public function __construct(public readonly int $runId) {}

    public function handle(RegisterImportJournal $journal): void
    {
        $journal->process($this->runId, $this->job->uuid());
    }

    public function failed(?Throwable $exception): void
    {
        app(RegisterImportJournal::class)->failRun($this->runId, $this->job->uuid());
    }
}
