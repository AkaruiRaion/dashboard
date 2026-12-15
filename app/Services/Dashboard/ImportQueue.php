<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Jobs\ProcessImportRun;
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
        $queue = Queue::connection('database');
        $config = config('queue.connections.database');
        if (! $queue instanceof DatabaseQueue || $queue->getDatabase() !== DB::connection()
            || ($config['connection'] ?? DB::getDefaultConnection()) !== DB::getDefaultConnection()
            || $config['after_commit'] || $config['retry_after'] <= ProcessImportRun::TIMEOUT
            || DB::transactionLevel() === 0) {
            throw new LogicException('Проверьте подключение и таймаут очереди импортов.');
        }

        $jobId = $queue->pushOn('imports', (new ProcessImportRun($id))->beforeCommit());
        $payload = DB::table($config['table'])->where('id', $jobId)->firstOrFail(['payload'])->payload;
        $updated = DB::table('register_import_runs')->where('id', $id)->whereNull('finished_at')
            ->where('job_uuid', $previousUuid)->update([
                'job_uuid' => json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['uuid'],
                'queued_at' => now(), 'activity_at' => now(), 'status' => 'queued',
            ]);
        if (! $updated) {
            throw new LogicException('Задание уже поставлено или обработка завершена.');
        }
    }

    public function recover(RegisterImportJournal $journal): void
    {
        $stale = DB::table('register_import_runs')->whereNull('finished_at')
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
                    // DatabaseQueue changes the numeric id on release but preserves the payload UUID.
                    if (DB::table(config('queue.connections.database.table'))->where('queue', 'imports')
                        ->where('payload->uuid', $run->job_uuid)->exists()) {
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
