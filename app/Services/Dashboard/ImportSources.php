<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Jobs\CheckImportSource;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;
use ZipArchive;

class ImportSources
{
    public function __construct(
        private readonly ImportQueue $queue,
        private readonly ImportFiles $files,
        private readonly RegisterImportJournal $journal,
    ) {}

    public function environmentRestriction(string $source): ?string
    {
        return match (true) {
            ! isset(config('import_sources.sources')[$source]) => 'Неизвестный источник',
            ! config('import_sources.enabled') => 'SMB отключён в окружении',
            app()->isProduction() && ! config('import_sources.allow_production') => 'Нет допуска в Production',
            ! config("import_sources.sources.$source.enabled") => 'Источник запрещён в окружении',
            default => null,
        };
    }

    public function enabled(string $source): bool
    {
        return $this->environmentRestriction($source) === null && ($this->state($source)->first()->enabled ?? true);
    }

    public function configure(string $source, bool $enabled, int $interval, int $actorId): void
    {
        if ($this->environmentRestriction($source) !== null || $interval < 1 || $interval > 1440) {
            throw new InvalidArgumentException('Недопустимые настройки источника.');
        }

        DB::transaction(function () use ($source, $enabled, $interval, $actorId): void {
            DB::table('import_source_states')->insertOrIgnore(['source' => $source]);
            $state = $this->state($source);
            $previous = $state->lockForUpdate()->firstOrFail();
            $old = [
                'enabled' => (bool) ($previous->enabled ?? true),
                'interval_minutes' => $previous->interval_minutes ?? config("import_sources.sources.$source.interval"),
            ];
            $new = ['enabled' => $enabled, 'interval_minutes' => $interval];
            $state->update($new + ($enabled ? [] : [
                'check_job_uuid' => null, 'observation' => null,
                'diagnostic' => $previous->diagnostic === 'checking' ? 'cancelled' : $previous->diagnostic,
            ]));
            $this->audit($source, $actorId, 'settings', previous: $old, new: $new);
        }, 3);
    }

    /**
     * @param  array<string,bool|int|string>|null  $previous
     * @param  array<string,bool|int|string>|null  $new
     */
    public function audit(string $source, int $actorId, string $action, ?string $uuid = null, ?array $previous = null, ?array $new = null): void
    {
        DB::table('import_source_actions')->insert([
            'source' => $source, 'actor_id' => $actorId, 'action' => $action, 'job_uuid' => $uuid,
            'previous_settings' => $previous ? json_encode($previous, JSON_THROW_ON_ERROR) : null,
            'new_settings' => $new ? json_encode($new, JSON_THROW_ON_ERROR) : null,
            'created_at' => now(),
        ]);
    }

    public function enqueue(string $source, bool $due = false, bool $retry = false, bool $checkOnly = false, ?int $actorId = null): bool
    {
        if ($this->environmentRestriction($source) !== null) {
            return false;
        }

        return DB::transaction(function () use ($source, $due, $retry, $checkOnly, $actorId): bool {
            DB::table('import_source_states')->insertOrIgnore(['source' => $source]);
            $state = $this->state($source);
            $previous = $state->lockForUpdate()->firstOrFail();
            $interval = max(1, $previous->interval_minutes ?? config("import_sources.sources.$source.interval"));
            if (! ($previous->enabled ?? true)
                || ($due && $previous->last_queued_at > now()->subMinutes($interval)->toDateTimeString())
                || ($previous->check_job_uuid !== null && $this->queue->hasJob('integrations', $previous->check_job_uuid))) {
                return false;
            }

            $uuid = $this->queue->push('integrations', (new CheckImportSource($source, $retry, $checkOnly))->beforeCommit());
            $state->update(['check_job_uuid' => $uuid, 'last_queued_at' => $checkOnly ? $previous->last_queued_at : now()]);
            if ($actorId !== null) {
                $this->audit($source, $actorId, $checkOnly ? 'check' : ($retry ? 'retry' : 'import'), $uuid);
            }

            return true;
        }, 3);
    }

    public function check(string $source, string $uuid, bool $retry, bool $checkOnly = false): bool
    {
        $state = $this->state($source)->where('check_job_uuid', $uuid);
        if (! $this->enabled($source) || ! $state->exists()) {
            return true;
        }

        try {
            return $this->withSourceLock($source, function () use ($source, $uuid, $retry, $checkOnly, $state): void {
                $status = $this->status($source, persist: ! $checkOnly);
                if (! $status['enabled'] || $status['check_job_uuid'] !== $uuid) {
                    return;
                }
                $state->update(['last_checked_at' => now(), 'diagnostic' => 'checking']);
                if (! $checkOnly && $status['result'] === 'pending') {
                    $state->update(['diagnostic' => 'import_pending']);

                    return;
                }

                $diagnostic = $this->poll($source, $state, $retry, $checkOnly, $status['interval']);
                $state->update(['diagnostic' => $diagnostic]);
            });
        } catch (Throwable $error) {
            $state->update(['diagnostic' => 'technical_error']);

            throw $error;
        }
    }

    public function withSourceLock(string $source, Closure $operation): bool
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('import-source-locks');
        $lock = @fopen($disk->path('import-source-locks/'.$source.'.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('Не удалось открыть блокировку источника.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            $operation();

            return true;
        } finally {
            fclose($lock);
        }
    }

    public function failCheck(string $source, string $uuid): void
    {
        $this->state($source)->where('check_job_uuid', $uuid)->where('diagnostic', 'checking')
            ->update(['diagnostic' => 'technical_error']);
    }

    public function status(string $source, bool $persist = true): array
    {
        return DB::transaction(function () use ($source, $persist): array {
            $query = $this->state($source);
            $state = $persist ? $query->lockForUpdate()->first() : $query->first();
            $ids = json_decode($state->run_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $runs = DB::table('register_import_runs')->whereIn('id', $ids)->get(['id', 'status', 'finished_at']);
            $result = match (true) {
                ! $ids => null,
                $runs->contains(fn (stdClass $run): bool => $run->finished_at === null) => 'pending',
                $runs->count() === count($ids) && $runs->every(fn (stdClass $run): bool => $run->status === 'succeeded') => 'succeeded',
                $runs->contains(fn (stdClass $run): bool => in_array($run->status, ['succeeded', 'partial'], true)) => 'partial',
                default => 'failed',
            };
            $synchronized = $state->last_synchronized_at ?? null;
            if ($result === 'succeeded' && $runs->max('finished_at') > $synchronized) {
                $synchronized = $runs->max('finished_at');
                if ($persist) {
                    $query->update(['last_synchronized_at' => $synchronized]);
                }
            }

            return [
                'enabled' => $this->environmentRestriction($source) === null && ($state->enabled ?? true),
                'interval' => $state->interval_minutes ?? config("import_sources.sources.$source.interval"),
                'check_job_uuid' => $state->check_job_uuid ?? null,
                'processing' => $runs->contains('status', 'running'),
                'last_queued_at' => $state->last_queued_at ?? null,
                'last_checked_at' => $state->last_checked_at ?? null,
                'last_received_at' => $state->last_received_at ?? null,
                'last_synchronized_at' => $synchronized,
                'sha256' => $state->last_sha256 ?? null,
                'diagnostic' => $state->diagnostic ?? null,
                'result' => $result,
                'runs' => $ids,
            ];
        }, 3);
    }

    private function poll(string $source, Builder $state, bool $retry, bool $checkOnly, int $interval): string
    {
        $config = config("import_sources.sources.$source");
        $filename = $config['filename'];
        $directory = $config['directory'];
        $year = $source === 'ssz' ? null : ($config['year'] ?? now('Europe/Moscow')->year);
        $limit = $config['max_bytes'];
        if (! is_string($directory) || ! preg_match('~^(?:/(?!/)|[A-Za-z]:[/\\\\])~', $directory)
            || str_contains($directory, "\0") || ! is_string($filename) || preg_match('~[/\\\\:\x00-\x1f]~', $filename)
            || str_starts_with($filename, '~$') || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'xlsx'
            || $config['format'] !== ($source === 'opim' ? 'original' : 'xlsx') || $config['mode'] !== 'skip'
            || ($year !== null && filter_var($year, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9998]]) === false)
            || $limit < 1 || $limit > ImportFiles::maxBytes($source) || $interval < 1
            || ! in_array($config['ready'], ['rename', 'marker'], true)) {
            return 'invalid_configuration';
        }
        $year = $year === null ? null : (int) $year;

        clearstatcache(true);
        $root = realpath($directory);
        if ($root === false || ! is_dir($root) || ! is_readable($root)) {
            $state->update(['observation' => null]);

            return 'directory_unavailable';
        }
        $file = rtrim($root, '/\\').DIRECTORY_SEPARATOR.$filename;
        $before = $this->snapshot($file);
        $marker = $config['ready'] === 'marker' ? $this->marker($file.'.ready') : null;
        if ($before === null || ($config['ready'] === 'marker' && $marker === null)) {
            $state->update(['observation' => null]);

            return $before === null ? 'file_unavailable' : 'not_ready';
        }
        if ($before['size'] > $limit) {
            return 'too_large';
        }

        $observation = hash('sha256', json_encode([$file, $before, $marker, $config['ready']], JSON_THROW_ON_ERROR));
        if ($config['stable']) {
            $previous = $state->first(['observation', 'observed_at']);
            if ($previous?->observation !== $observation) {
                $state->update(['observation' => $observation, 'observed_at' => now()]);

                return 'waiting_for_stability';
            }
            if (Carbon::parse($previous->observed_at)->addMinutes($interval)->isFuture()) {
                return 'waiting_for_stability';
            }
        }

        $copy = 'imports/'.Str::uuid().'.xlsx';
        try {
            $input = @fopen($file, 'rb');
            if ($input === false) {
                throw new RuntimeException('Не удалось открыть книгу источника.');
            }
            try {
                if ($this->metadata(fstat($input)) !== $before) {
                    $state->update(['observation' => null]);

                    return 'file_changed';
                }
                $size = $this->files->stage($copy, $input, $limit);
                $after = $this->metadata(fstat($input));
            } finally {
                fclose($input);
            }
            if ($size !== $before['size'] || $after !== $before || $this->snapshot($file) !== $before
                || ($marker !== null && $this->marker($file.'.ready') !== $marker)) {
                $state->update(['observation' => null]);

                return 'file_changed';
            }

            $local = Storage::disk('local')->path($copy);
            $sha = @hash_file('sha256', $local);
            if ($sha === false) {
                throw new RuntimeException('Не удалось проверить приватную копию книги.');
            }
            if ($marker !== null && ! hash_equals($marker, $sha)) {
                $state->update(['observation' => null]);

                return 'not_ready';
            }
            if (! $this->validWorkbook($local)) {
                return 'invalid_workbook';
            }

            $state->update(['last_received_at' => now(), 'last_sha256' => $sha]);
            if ($checkOnly) {
                return 'verified';
            }

            return $this->register($source, $state, $config, $year, $sha, $copy, $local, $retry);
        } finally {
            rescue(fn () => $this->files->release($copy), report: false);
        }
    }

    private function snapshot(string $file): ?array
    {
        clearstatcache(true, $file);

        return $this->metadata(@lstat($file));
    }

    private function metadata(array|false $stat): ?array
    {
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }

        return array_intersect_key($stat, array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']));
    }

    private function marker(string $path): ?string
    {
        $before = $this->snapshot($path);
        if ($before === null || $before['size'] > 66 || ($stream = @fopen($path, 'rb')) === false) {
            return null;
        }
        try {
            if ($this->metadata(fstat($stream)) !== $before) {
                return null;
            }
            $contents = @stream_get_contents($stream, 67);
        } finally {
            fclose($stream);
        }

        return is_string($contents) && preg_match('/\A[0-9a-f]{64}(?:\r?\n)?\z/i', $contents)
            && $this->snapshot($path) === $before ? strtolower(rtrim($contents, "\r\n")) : null;
    }

    private function validWorkbook(string $path): bool
    {
        $zip = new ZipArchive;
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        try {
            if (! $zip->statName('[Content_Types].xml') || ! $zip->statName('xl/workbook.xml')
                || ! $zip->statName('xl/_rels/workbook.xml.rels')) {
                return false;
            }

            $remaining = 256 * 1024 * 1024;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                if (! $entry || ($remaining -= $entry['size']) < 0) {
                    return false;
                }
                if (str_ends_with($entry['name'], '/') && $entry['size'] === 0) {
                    continue;
                }
                $stream = @$zip->getStreamIndex($index);
                if ($stream === false) {
                    return false;
                }
                try {
                    $crc = hash_init('crc32b');
                    if (@hash_update_stream($crc, $stream, $entry['size'] + 1) !== $entry['size']
                        || hash_final($crc) !== sprintf('%08x', $entry['crc'])) {
                        return false;
                    }
                } finally {
                    fclose($stream);
                }
            }

            return true;
        } finally {
            $zip->close();
        }
    }

    private function register(string $source, Builder $state, array $config, ?int $year, string $sha, string $copy, string $local, bool $retry): string
    {
        return DB::transaction(function () use ($source, $state, $config, $year, $sha, $copy, $local, $retry): string {
            $current = $state->lockForUpdate()->first();
            if (! $current || ! ($current->enabled ?? true) || $this->environmentRestriction($source) !== null) {
                return 'superseded';
            }

            $kinds = $source === 'opim' ? ['gazprom', 'operators'] : [$source];
            $versions = $ids = [];
            foreach ($kinds as $kind) {
                $version = hash('sha256', json_encode([$source, $sha, $year, $config['format'], $config['mode'], $kind], JSON_THROW_ON_ERROR));
                $previous = DB::table('register_import_runs')->where('source_version', $version)->latest('id')->first(['id', 'status']);
                if ($previous && (! $retry || ! in_array($previous->status, ['failed', 'partial'], true))) {
                    $ids[$kind] = $previous->id;
                } else {
                    $versions[$kind] = $version;
                }
            }

            if ($versions) {
                $filename = $config['filename'];
                $runs = match ($source) {
                    'equipment' => [$source => $this->journal->equipment($local, $filename, $year, $config['mode'], trigger: 'automatic', operatorName: 'SMB', preparedInput: $copy)],
                    'kpi' => [$source => $this->journal->kpi($local, $filename, $year, $config['mode'], RegisterImportJournal::KPI_FOLDER_SOURCE, 'automatic', operatorName: 'SMB', preparedInput: $copy)],
                    'opim' => $this->journal->opim($local, $filename, $year, $config['format'], array_keys($versions), $config['mode'], trigger: 'automatic', operatorName: 'SMB', preparedInput: $copy),
                    'ssz' => [$source => $this->journal->ssz($local, $filename, operatorName: 'SMB', preparedInput: $copy)],
                };
                foreach ($runs as $kind => $run) {
                    $ids[$kind] = $run['id'];
                    DB::table('register_import_runs')->where('id', $run['id'])->update(['source_version' => $versions[$kind]]);
                }
            }
            $state->update(['run_ids' => json_encode($ids, JSON_THROW_ON_ERROR)]);

            return $versions ? 'registered' : 'unchanged';
        }, 3);
    }

    private function state(string $source): Builder
    {
        return DB::table('import_source_states')->where('source', $source);
    }
}
