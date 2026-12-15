<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Jobs\CheckImportSource;
use App\Jobs\ProcessImportRun;
use App\Jobs\SyncQualityMssql;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;

class ImportQueue
{
    public function enabled(string $dataset): bool
    {
        return match ($dataset) {
            'equipment' => config('queue.equipment_async'),
            'kpi' => config('queue.kpi_async'),
            'opim' => config('queue.opim_async'),
            'ssz' => config('queue.ssz_async'),
            default => false,
        };
    }

    public function enqueue(int $id, ?string $previousUuid = null): void
    {
        $uuid = $this->push('imports', (new ProcessImportRun($id))->beforeCommit());
        $updated = DB::table('register_import_runs')->where('id', $id)->whereNull('finished_at')
            ->where('job_uuid', $previousUuid)->update([
                'job_uuid' => $uuid,
                'queued_at' => now(), 'activity_at' => now(), 'status' => 'queued',
            ]);
        if (! $updated) {
            throw new LogicException('Задание уже поставлено или обработка завершена.');
        }
    }

    public function push(string $queueName, ProcessImportRun|CheckImportSource|SyncQualityMssql $job): string
    {
        $queue = Queue::connection('database');
        $config = config('queue.connections.database');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection()
            || ($config['connection'] ?? DB::getDefaultConnection()) !== DB::getDefaultConnection()
            || $config['after_commit'] || $config['retry_after'] <= $job->timeout
            || DB::transactionLevel() === 0) {
            throw new LogicException('Проверьте подключение и таймаут очереди импортов.');
        }

        $jobId = $queue->pushOn($queueName, $job);
        $payload = DB::table($config['table'])->where('id', $jobId)->firstOrFail(['payload'])->payload;

        return json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['uuid'];
    }

    public function hasJob(string $queue, string $uuid): bool
    {
        // DatabaseQueue changes the numeric id on release but preserves the payload UUID.
        return DB::table(config('queue.connections.database.table'))->where('queue', $queue)
            ->where('payload->uuid', $uuid)->exists();
    }

    public function recover(RegisterImportJournal $journal): void
    {
        $stale = DB::table('register_import_runs')->whereNull('finished_at')->where('dataset', '<>', 'quality')
            ->whereNotNull('operation_id')->where('activity_at', '<', now()->subSeconds(config('queue.connections.database.retry_after')));
        foreach ((clone $stale)->select('id')->lazyById() as $candidate) {
            DB::transaction(function () use ($stale, $candidate, $journal): void {
                $run = (clone $stale)->lockForUpdate()->find($candidate->id);
                if (! $run) {
                    return;
                }
                if ($run->job_uuid === null && ! $this->enabled($run->dataset)) {
                    $journal->failRun($run->id, null);

                    return;
                }
                if ($run->job_uuid !== null) {
                    if ($this->hasJob('imports', $run->job_uuid)) {
                        return;
                    }
                    if (DB::table(config('queue.failed.table'))->where('uuid', $run->job_uuid)->exists()) {
                        $journal->failRun($run->id, $run->job_uuid);

                        return;
                    }
                }
                if ($run->attempts >= ProcessImportRun::ATTEMPTS) {
                    $journal->failRun($run->id, $run->job_uuid);

                    return;
                }
                $this->enqueue($run->id, $run->job_uuid);
            }, 3);
        }
    }
}
