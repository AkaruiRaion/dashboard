<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Jobs\CheckImportSource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

    public function enabled(string $source): bool
    {
        return config('import_sources.enabled')
            && config("import_sources.sources.$source.enabled")
            && (! app()->isProduction() || config('import_sources.allow_production'));
    }

    public function enqueue(string $source, bool $due = false, bool $retry = false): bool
    {
        if (! $this->enabled($source)) {
            return false;
        }

        return DB::transaction(function () use ($source, $due, $retry): bool {
            DB::table('import_source_states')->insertOrIgnore(['source' => $source]);
            $state = $this->state($source);
            $previous = $state->lockForUpdate()->firstOrFail();
            $interval = max(1, config("import_sources.sources.$source.interval"));
            if (($due && $previous->last_queued_at > now()->subMinutes($interval)->toDateTimeString())
                || ($previous->check_job_uuid !== null && $this->queue->hasJob('integrations', $previous->check_job_uuid))) {
                return false;
            }

            $uuid = $this->queue->push('integrations', (new CheckImportSource($source, $retry))->beforeCommit());
            $state->update(['check_job_uuid' => $uuid, 'last_queued_at' => now()]);

            return true;
        }, 3);
    }

    public function check(string $source, string $uuid, bool $retry): bool
    {
        $state = $this->state($source)->where('check_job_uuid', $uuid);
        if (! $this->enabled($source) || ! $state->exists()) {
            return true;
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory('import-source-locks');
        $lock = @fopen($disk->path('import-source-locks/'.$source.'.lock'), 'c');
        if ($lock === false) {
            $state->update(['diagnostic' => 'technical_error']);

            throw new RuntimeException('Не удалось открыть блокировку источника.');
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }

            $state->update(['last_checked_at' => now(), 'diagnostic' => 'checking']);
            $status = $this->status($source);
            if ($status['result'] === 'pending') {
                $state->update(['diagnostic' => 'import_pending']);

                return true;
            }

            $diagnostic = $this->poll($source, $state, $retry);
            $state->update(['diagnostic' => $diagnostic]);
        } catch (Throwable $error) {
            $state->update(['diagnostic' => 'technical_error']);

            throw $error;
        } finally {
            fclose($lock);
        }

        return true;
    }

    public function failCheck(string $source, string $uuid): void
    {
        $this->state($source)->where('check_job_uuid', $uuid)->where('diagnostic', 'checking')
            ->update(['diagnostic' => 'technical_error']);
    }

    public function status(string $source): array
    {
        return DB::transaction(function () use ($source): array {
            $query = $this->state($source);
            $state = $query->lockForUpdate()->first();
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
                $query->update(['last_synchronized_at' => $synchronized]);
            }

            return [
                'enabled' => $this->enabled($source),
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

    private function poll(string $source, Builder $state, bool $retry): string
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
            || $limit < 1 || $limit > ImportFiles::maxBytes($source) || $config['interval'] < 1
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
            if (Carbon::parse($previous->observed_at)->addMinutes($config['interval'])->isFuture()) {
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
            if (! $state->lockForUpdate()->first()) {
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
