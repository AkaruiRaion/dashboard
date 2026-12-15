<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Dashboard\ImportSources;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class CheckImportSource implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public array $backoff = [30, 60];

    public function __construct(
        public readonly string $source,
        public readonly bool $retry = false,
        public readonly bool $checkOnly = false,
    ) {}

    public function handle(ImportSources $sources): void
    {
        if (! $sources->check($this->source, $this->job->uuid(), $this->retry, $this->checkOnly ?? false)) {
            $this->release(60);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(ImportSources::class)->failCheck($this->source, $this->job->uuid());
    }
}
