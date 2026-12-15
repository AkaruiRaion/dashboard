<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Jobs\ProcessImportRun;
use App\Jobs\SyncQualityMssql;
use App\Models\MoonshineUser;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use stdClass;

class QualityMssqlSync
{
    public const string SOURCE = QualityPositionRegister::MSSQL_SOURCE;

    public const string ZONE = 'Europe/Moscow';

    public function __construct(
        private readonly ImportSources $sources,
        private readonly ImportQueue $queue,
        private readonly RegisterImportJournal $journal,
        private readonly ImportFiles $files,
        private readonly QualityPositionRegister $register,
    ) {}

    public function environmentRestriction(): ?string
    {
        return match (true) {
            ! config('import_sources.quality_mssql.enabled') => 'MSSQL отключён в окружении',
            app()->isProduction() && ! config('import_sources.quality_mssql.allow_production') => 'Нет допуска в Production',
            default => null,
        };
    }

    public function configure(bool $enabled, string $time, int $actorId): void
    {
        abort_if($this->environmentRestriction() !== null, 403);
        DB::transaction(function () use ($enabled, $time, $actorId): void {
            $state = $this->state()->lockForUpdate()->firstOrFail();
            $old = ['enabled' => (bool) ($state->enabled ?? true), 'daily_time' => $this->dailyTime($state)];
            $new = ['enabled' => $enabled, 'daily_time' => $time];
            $this->state()->update($new);
            $run = $this->currentRun($state, pending: true);
            if (! $enabled && $run !== null) {
                $this->fail($run, 'cancelled', 'Синхронизация отменена при отключении источника.');
            }
            $this->sources->audit(self::SOURCE, $actorId, 'settings', previous: $old, new: $new);
        }, 3);
    }

    public function enqueue(string $action, ?string $from = null, ?string $to = null, ?MoonshineUser $actor = null): bool
    {
        if ($this->environmentRestriction() !== null) {
            return false;
        }

        return DB::transaction(function () use ($action, $from, $to, $actor): bool {
            $state = $this->state()->lockForUpdate()->firstOrFail();
            $now = now(self::ZONE);
            $today = $now->toDateString();
            $due = $action === 'due';
            $checkOnly = $action === 'check';
            if (! ($state->enabled ?? true) || $this->currentRun($state, pending: true) !== null
                || ($due && ($state->last_scheduled_date === $today || $now->format('H:i') < $this->dailyTime($state)))) {
                return false;
            }
            if ($action === 'retry') {
                $previous = $this->latestSync($state);
                if (! in_array($previous?->status, ['failed', 'partial'], true)) {
                    return false;
                }
                $from = $previous->period_from;
                $to = $previous->period_to;
            } elseif ($due || ($checkOnly && $from === null && $to === null)) {
                $from = $now->copy()->startOfYear()->toDateString();
                $to = $today;
            }
            Validator::make(compact('from', 'to'), [
                'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
                'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:9998-12-31'],
            ], ['from.*' => 'Укажите начало периода (с 1900 года).', 'to.*' => 'Укажите окончание периода не раньше его начала.'])->validate();

            $id = $this->journal->beginQuality(self::SOURCE, $from, $to, $checkOnly, $actor?->id, $actor?->name);
            $uuid = $this->queueFetch($id);
            $this->state()->update([
                'check_job_uuid' => $uuid, 'diagnostic' => 'quality_queued',
                ...($checkOnly ? [] : ['last_queued_at' => now(), 'run_ids' => json_encode([$id], JSON_THROW_ON_ERROR)]),
                ...($due ? ['last_scheduled_date' => $today] : []),
            ]);
            if ($actor !== null) {
                $this->sources->audit(self::SOURCE, $actor->id, $action, $uuid);
            }

            return true;
        }, 3);
    }

    public function process(int $id, string $uuid, QualityMssqlSource $source, bool $lastAttempt): bool
    {
        return $this->sources->withSourceLock(self::SOURCE, function () use ($id, $uuid, $source, $lastAttempt): void {
            $run = DB::transaction(function () use ($id, $uuid): ?stdClass {
                $run = $this->activeRun($id, $uuid);
                if ($run?->stage === 'registered') {
                    $this->runs()->where('id', $id)->increment('attempts', 1, ['status' => 'running', 'activity_at' => now()]);
                    $this->state()->update(['last_checked_at' => now(), 'diagnostic' => 'quality_checking']);

                    return $run;
                }

                return null;
            }, 3);
            if ($run === null) {
                return;
            }

            $received = 0;
            try {
                $rows = $source->fetch($run->period_from, $run->period_to, $received);
            } catch (RegisterImportValidationException $error) {
                $this->recordFailure($id, $uuid, 'quality_invalid', $error->getMessage(), $received, $error->location['row_number']);

                return;
            } catch (RuntimeException $error) {
                if ($lastAttempt) {
                    $this->recordFailure($id, $uuid, 'quality_fetch_error', $error->getMessage(), $received);

                    throw $error;
                }
                if (DB::transaction(function () use ($id, $uuid, $received): bool {
                    if ($this->activeRun($id, $uuid) === null) {
                        return false;
                    }
                    $this->runs()->where('id', $id)->update(['status' => 'retrying', 'activity_at' => now(), 'row_count' => $received]);
                    $this->state()->update(['diagnostic' => 'quality_retrying']);

                    return true;
                }, 3)) {
                    throw $error;
                }

                return;
            }

            DB::transaction(function () use ($id, $uuid, $rows, $received): void {
                $run = $this->activeRun($id, $uuid);
                if ($run === null) {
                    return;
                }
                if ($run->mode === 'check') {
                    $this->journal->finishQuality($id, [], $received, 'succeeded', 'completed');
                    $this->state()->update(['last_received_at' => now(), 'diagnostic' => 'quality_verified']);

                    return;
                }

                $this->runs()->where('id', $id)->update($this->files->qualitySnapshot($run, $rows)
                    + ['stage' => 'read', 'row_count' => $received, 'attempts' => 0]);
                $this->queue->enqueue($id, $uuid);
                $this->state()->update([
                    'check_job_uuid' => $this->runs()->where('id', $id)->value('job_uuid'),
                    'last_received_at' => now(), 'diagnostic' => 'quality_received',
                ]);
            }, 3);
        });
    }

    public function publish(int $id, string $uuid): void
    {
        DB::transaction(function () use ($id, $uuid): void {
            $run = $this->activeRun($id, $uuid);
            if ($run?->stage !== 'read') {
                return;
            }
            try {
                $path = $this->files->verifiedPath($run);
            } catch (ValidationException $error) {
                $this->fail($run, 'quality_snapshot_error', $error->getMessage());

                return;
            }
            $rows = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $items = iterator_to_array($this->register->reconcileMssql($rows, $run->period_from, $run->period_to), false);
            $counts = array_count_values(array_column($items, 'result'));
            $partial = ! $rows || isset($counts['conflict']) || isset($counts['missing']);
            if (! $rows) {
                $items[] = ['result' => 'skipped', 'reason' => 'empty_snapshot', 'message' => 'P_GETBRAK вернула пустой результат. Позиции сохранены.'];
            }
            $this->journal->finishQuality($id, $items, $run->row_count, $partial ? 'partial' : 'succeeded', 'completed');
            $this->state()->update([
                'diagnostic' => $partial ? ($rows ? 'quality_partial' : 'quality_empty') : (isset($counts['added']) ? 'quality_published' : 'quality_unchanged'),
                ...($partial ? [] : ['last_synchronized_at' => now()]),
            ]);
            $this->releaseSnapshot($run);
        }, 3);
    }

    private function activeRun(int $id, string $uuid): ?stdClass
    {
        $state = $this->state()->lockForUpdate()->firstOrFail();
        $run = $this->runs()->where('id', $id)->where('job_uuid', $uuid)->whereNull('finished_at')->lockForUpdate()->first();
        if ($run === null || $state->check_job_uuid !== $uuid) {
            return null;
        }
        if ($this->environmentRestriction() !== null || ! ($state->enabled ?? true)) {
            $this->fail($run, 'cancelled', 'Синхронизация отключена.');

            return null;
        }
        if ($run->trigger === 'manual' && ! MoonshineUser::find($run->operator_id)?->isSuperUser()) {
            $this->fail($run, 'cancelled', 'У инициатора больше нет права управлять синхронизацией.');

            return null;
        }
        if ($run->mode === 'skip' && $this->runs()->where('id', '>', $id)->where('mode', 'skip')
            ->where('stage', 'completed')->whereIn('status', ['partial', 'succeeded'])->exists()) {
            $this->fail($run, 'quality_stale', 'Более новая выгрузка уже принята.');

            return null;
        }

        return $run;
    }

    public function recordFailure(int $id, string $uuid, string $diagnostic, string $message, ?int $received = null, ?int $row = null): void
    {
        DB::transaction(function () use ($id, $uuid, $diagnostic, $message, $received, $row): void {
            $run = $this->activeRun($id, $uuid);
            if ($run !== null) {
                $this->fail($run, $diagnostic, $message, $received, $row);
            }
        }, 3);
    }

    private function fail(stdClass $run, string $diagnostic, string $message, ?int $received = null, ?int $row = null): void
    {
        $this->journal->finishQuality($run->id, [[
            'result' => 'rejected', 'reason' => $diagnostic, 'message' => $message, 'row_number' => $row,
        ]], $received ?? $run->row_count ?? 0, 'failed', $run->stage);
        $this->state()->update(['diagnostic' => $diagnostic]);
        $this->releaseSnapshot($run);
    }

    private function releaseSnapshot(stdClass $run): void
    {
        if ($run->input_path !== null) {
            DB::afterCommit(fn () => rescue(fn () => $this->files->release($run->input_path)));
        }
    }

    private function queueFetch(int $id): string
    {
        $uuid = $this->queue->push('integrations', (new SyncQualityMssql($id))->beforeCommit());
        $this->runs()->where('id', $id)->update(['job_uuid' => $uuid, 'status' => 'queued', 'queued_at' => now(), 'activity_at' => now()]);

        return $uuid;
    }

    public function recover(): void
    {
        DB::transaction(function (): void {
            $state = $this->state()->lockForUpdate()->first();
            $run = $state ? $this->currentRun($state, pending: true) : null;
            $publishing = $run?->stage === 'read';
            if ($run === null || $run->activity_at >= now()->subSeconds(config('queue.connections.database.retry_after'))->toDateTimeString()
                || $this->queue->hasJob($publishing ? 'imports' : 'integrations', $run->job_uuid)) {
                return;
            }
            if ($run->attempts >= ProcessImportRun::ATTEMPTS
                || DB::table(config('queue.failed.table'))->where('uuid', $run->job_uuid)->exists()) {
                $this->fail($run, 'quality_job_lost', 'Задание синхронизации потеряно. Повторите выгрузку за тот же период.');

                return;
            }
            if ($publishing) {
                $this->runs()->where('id', $run->id)->increment('attempts');
                $this->queue->enqueue($run->id, $run->job_uuid);
                $uuid = $this->runs()->where('id', $run->id)->value('job_uuid');
            } else {
                $uuid = $this->queueFetch($run->id);
            }
            $this->state()->update(['check_job_uuid' => $uuid]);
        }, 3);
    }

    public function status(): array
    {
        $state = $this->state()->first();
        $run = $state ? $this->currentRun($state) : null;
        $sync = $state ? $this->latestSync($state) : null;
        $snapshot = $sync ? $this->runs()->where('mode', 'skip')->whereNotNull('sha256')->latest('id')->first(['period_from', 'period_to']) : null;
        $restriction = $this->environmentRestriction();

        return [
            'enabled' => $restriction === null && ($state->enabled ?? true),
            'busy' => $run !== null && $run->finished_at === null,
            'time' => $this->dailyTime($state),
            'diagnostic' => $state->diagnostic ?? null,
            'last_checked_at' => $state->last_checked_at ?? null,
            'last_synchronized_at' => $state->last_synchronized_at ?? null,
            'restriction' => $restriction, 'run' => $run, 'sync' => $sync, 'snapshot' => $snapshot,
            'message' => $run?->status === 'failed' ? DB::table('register_import_items')->where('run_id', $run->id)->value('message') : null,
        ];
    }

    private function currentRun(stdClass $state, bool $pending = false): ?stdClass
    {
        if ($state->check_job_uuid === null) {
            return null;
        }

        return $this->runs()->where('job_uuid', $state->check_job_uuid)->when($pending, fn (Builder $run) => $run->whereNull('finished_at'))->first();
    }

    private function latestSync(stdClass $state): ?stdClass
    {
        $ids = json_decode($state->run_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR);

        return $ids ? $this->runs()->find($ids[0]) : null;
    }

    private function dailyTime(?stdClass $state): string
    {
        return $state->daily_time ?? config('import_sources.quality_mssql.daily_time');
    }

    private function state(): Builder
    {
        return DB::table('import_source_states')->where('source', self::SOURCE);
    }

    private function runs(): Builder
    {
        return DB::table('register_import_runs')->where('source', self::SOURCE);
    }
}
