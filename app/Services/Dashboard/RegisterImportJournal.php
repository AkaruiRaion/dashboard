<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Jobs\ProcessImportRun;
use App\Models\MoonshineUser;
use Closure;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

class RegisterImportJournal
{
    public const string EQUIPMENT_SOURCE = 'ogmeh-equipment';

    public const string KPI_SOURCE = 'kpi';

    public const string KPI_FOLDER_SOURCE = 'kpi-folder';

    public const string OPIM_SOURCE = 'opim';

    public const string OPIM_PARAMETERS = 'parameters';

    public const string SSZ_SOURCE = 'ssz';

    public function beginCashFlow(string $format, ?string $filename, int $operatorId, string $operatorName): int
    {
        return $this->begin('cash-flow', 'cash-flow-'.$format, 'manual', $this->filename($filename), $operatorId, $operatorName);
    }

    public function validateCashFlow(int $id, ?string $path, ?string $filename, int $year, string $mode): void
    {
        $this->validateFile($id, 'cash-flow', $path, $filename, $year, $mode);
    }

    public function finishCashFlow(int $id, string $status, ?string $revision): void
    {
        $this->finish($id, [], $status, 'completed', $revision);
    }

    public function beginQuality(string $source, string $from, string $to, bool $checkOnly, ?int $actorId, ?string $actorName): int
    {
        $id = $this->begin('quality', $source, $actorId === null ? 'automatic' : 'manual', null, $actorId, $actorName, Str::uuid()->toString());
        $this->advance($id, 'registered', [
            'period_from' => $from, 'period_to' => $to, 'mode' => $checkOnly ? 'check' : 'skip',
            'report_year' => substr($from, 0, 4) === substr($to, 0, 4) ? (int) substr($from, 0, 4) : null,
        ]);

        return $id;
    }

    public function finishQuality(int $id, array $items, int $received, string $status, string $stage): void
    {
        $this->advance($id, $stage, ['row_count' => $received, 'activity_at' => now()]);
        $this->finish($id, $items, $status, $stage, null);
    }

    public function __construct(
        private readonly RegisterInput $register,
        private readonly ServiceKpiWorkbook $kpiWorkbook,
        private readonly OpimRegister $opimRegister,
        private readonly OpimPublication $publication,
        private readonly ImportQueue $queue,
        private readonly ImportFiles $files,
        private readonly SszRegister $sszRegister,
    ) {}

    /**
     * The caller supplies a readable local copy and the initiator's display name.
     *
     * @return array{id: int, counts: ?array, errors: array}
     */
    public function equipment(
        ?string $path,
        ?string $filename,
        mixed $year,
        mixed $mode = 'skip',
        string $source = self::EQUIPMENT_SOURCE,
        string $trigger = 'manual',
        ?int $operatorId = null,
        ?string $operatorName = null,
        ?string $preparedInput = null,
    ): array {
        return $this->submit('equipment', $path, $filename, $year, $mode, $source, $trigger, $operatorId, $operatorName, $preparedInput);
    }

    /** @return array{id: int, counts: ?array, errors: array} */
    public function kpi(
        ?string $path,
        ?string $filename,
        mixed $year,
        mixed $mode = 'skip',
        string $source = self::KPI_SOURCE,
        string $trigger = 'manual',
        ?int $operatorId = null,
        ?string $operatorName = null,
        ?string $preparedInput = null,
    ): array {
        return $this->submit('kpi', $path, $filename, $year, $mode, $source, $trigger, $operatorId, $operatorName, $preparedInput);
    }

    /**
     * Accepts a readable local XLSX. System callers can use the defaults.
     *
     * @return array{id:int, ssz_run:int, counts:?array, errors:array}
     */
    public function ssz(
        string $path, ?string $filename = null, string $trigger = 'automatic', ?int $operatorId = null, ?string $operatorName = null,
        ?string $preparedInput = null,
    ): array {
        $result = $this->submit('ssz', $path, $filename ?? basename($path), null, 'skip', self::SSZ_SOURCE, $trigger,
            $operatorId, $operatorName ?? ($trigger === 'automatic' ? 'Система' : null), $preparedInput);

        return $result + ['ssz_run' => DB::table('ssz_import_runs')->where('register_import_run_id', $result['id'])->value('id')];
    }

    private function submit(
        string $dataset,
        ?string $path,
        ?string $filename,
        mixed $year,
        mixed $mode,
        string $source,
        string $trigger,
        ?int $operatorId,
        ?string $operatorName,
        ?string $preparedInput,
    ): array {
        $preparedInput = $trigger === 'automatic' ? $preparedInput : null;
        $async = $preparedInput !== null || $this->queue->enabled($dataset);
        if ($dataset !== 'ssz' && ! $async && ! Schema::hasColumn('register_import_runs', 'operation_id')) {
            return $this->import($dataset, $path, $filename, $year, $mode, $source, $trigger, $operatorId, $operatorName);
        }

        $filename = $this->filename($filename);
        $result = DB::transaction(function () use ($dataset, $path, $filename, $year, $mode, $source, $trigger, $operatorId, $operatorName, $async, $preparedInput): array {
            $id = $this->begin($dataset, $source, $trigger, $filename, $operatorId, $operatorName, Str::uuid()->toString());
            $query = DB::table('register_import_runs')->where('id', $id);
            if ($dataset === 'ssz') {
                DB::table('ssz_import_runs')->insert([
                    'register_import_run_id' => $id, 'source_file' => $filename, 'operator_id' => $operatorId,
                    'operator_name' => $operatorName ?? '—', 'started_at' => now(),
                ]);
            }
            try {
                $this->validateFile($id, $dataset, $path, $filename, $year, $mode);
                $copy = $this->files->prepare($path, $query->firstOrFail(), $preparedInput);
                $query->update(['input_path' => $copy]);
            } catch (ValidationException $error) {
                if ($dataset === 'ssz') {
                    return $this->finishSsz($query->firstOrFail(), 'registered', $error->getMessage(), 'validation');
                }

                return $this->reject($id, $error, 'registered');
            }

            if ($async) {
                $this->queue->enqueue($id);
            }

            return ['id' => $id, 'counts' => null, 'errors' => []];
        });

        return $async || $result['errors'] ? $result : $this->process($result['id'], null);
    }

    private function pending(int $id, ?string $uuid): Builder
    {
        return DB::table('register_import_runs')->where('id', $id)->whereNotNull('operation_id')
            ->where('job_uuid', $uuid)->whereIn('status', ['queued', 'running', 'retrying']);
    }

    /** @return array{id:int, counts:?array, errors:array} */
    public function process(int $id, ?string $uuid): array
    {
        if ($uuid !== null && $this->isQualityRun($id)) {
            app(QualityMssqlSync::class)->publish($id, $uuid);

            return ['id' => $id, 'counts' => null, 'errors' => []];
        }
        $stage = 'validated';
        $pending = $this->pending($id, $uuid);
        try {
            $claimed = DB::transaction(function () use ($pending, $stage): ?stdClass {
                $run = (clone $pending)->where('attempts', '<', ProcessImportRun::ATTEMPTS)->lockForUpdate()->first();
                if ($run !== null) {
                    $pending->increment('attempts', 1, ['status' => 'running', 'stage' => $stage, 'activity_at' => now()]);
                    $run->attempts++;
                }

                return $run;
            }, 3);
            if (! $claimed) {
                return $pending->exists() ? $this->failRun($id, $uuid) : $this->result($id);
            }
            if ($claimed->dataset === 'ssz') {
                $pending->where('attempts', $claimed->attempts);

                return $this->processSsz($claimed, $pending, $stage);
            }

            return DB::transaction(function () use ($pending, $id, &$stage): array {
                $run = $pending->lockForUpdate()->first();
                if (! $run) {
                    return $this->result($id);
                }

                if ($run->dataset === 'opim') {
                    $result = $this->processOpim($run, $stage, fn () => $this->files->verifiedPath($run));
                } else {
                    try {
                        $this->authorize($run);
                        $path = $this->files->verifiedPath($run);
                        $result = $this->publish($run, $path, $stage);
                    } catch (ValidationException $error) {
                        $result = $this->reject($id, $error, $stage, $run->dataset === 'kpi' ? $run->report_year : null);
                    }
                }
                $this->releaseAfterCommit($run);

                return $result;
            });
        } catch (Throwable $error) {
            if ($uuid === null) {
                report($error);

                return $this->failRun($id, null, $stage);
            }
            $pending->update(['status' => 'retrying', 'stage' => $stage, 'activity_at' => now()]);
            throw $error;
        }
    }

    /** @return array{id:int, counts:array, errors:array} */
    private function publish(stdClass $run, string $path, string &$stage): array
    {
        $isKpi = $run->dataset === 'kpi';
        $book = $isKpi
            ? $this->kpiWorkbook->read($path)
            : (new RegisterWorkbook('equipment'))->readEquipment($path, $run->report_year);

        $this->advance($run->id, 'read', isset($run->operation_id) ? [
            'row_count' => max(0, count($isKpi ? $book : $book['rows']) - 1), 'activity_at' => now(),
        ] : []);
        $stage = 'read';

        $record = function (iterable $items, string|int|null $revision) use ($run): void {
            $this->finish($run->id, $items, 'succeeded', 'completed', $revision);
        };
        $replace = $run->mode === 'replace';
        $counts = $isKpi
            ? $this->kpiWorkbook->publishRows($run->report_year, $run->filename, $book, $replace, $run->id, $record, automatic: $run->trigger === 'automatic')
            : $this->register->import('equipment', $book['rows'], $replace && $run->trigger === 'manual', $run->filename, $book['sheet'], $record);

        return ['id' => $run->id, 'counts' => $counts, 'errors' => []];
    }

    private function authorize(stdClass $run): void
    {
        $allowed = match ($run->trigger) {
            'manual' => MoonshineUser::query()->sharedLock()->find($run->operator_id)?->isSuperUser(),
            'automatic' => $run->operator_id === null && match ($run->dataset) {
                'equipment' => $run->source === self::EQUIPMENT_SOURCE,
                'kpi' => in_array($run->source, [self::KPI_SOURCE, self::KPI_FOLDER_SOURCE], true),
                'opim' => $run->source === self::OPIM_SOURCE && $run->mode === 'skip',
                'ssz' => $run->source === self::SSZ_SOURCE && $run->mode === 'skip',
                default => false,
            },
            default => false,
        };
        if (! in_array($run->dataset, ['equipment', 'kpi', 'opim', 'ssz'], true) || ! $allowed) {
            throw ValidationException::withMessages(['workbook' => 'Нет прав на выполнение импорта.']);
        }
    }

    private function releaseAfterCommit(stdClass $run): void
    {
        if ($run->input_path !== null) {
            DB::afterCommit(fn () => rescue(fn () => $this->files->release($run->input_path)));
        }
    }

    private function result(int $id): array
    {
        $items = DB::table('register_import_items')->where('run_id', $id);
        $run = DB::table('register_import_runs')->find($id);
        if ($run?->dataset === 'ssz') {
            $counts = $this->sszRegister->sheets($id)->selectRaw('status, COUNT(*) AS quantity')->groupBy('status')
                ->pluck('quantity', 'status')->map(static fn (int|string $quantity): int => (int) $quantity)->all();
            $errors = $items->where('result', 'rejected')->pluck('message')->all();

            return ['id' => $id, 'status' => $run->status, 'counts' => $counts + array_fill_keys(['published', 'skipped', 'empty', 'rejected'], 0),
                'errors' => $errors ? ['workbook' => $errors] : []];
        }
        if ($run?->dataset === 'opim') {
            $details = $this->opimDetails($id);
            $counts = $run->status === 'succeeded' ? ['added' => 0, 'skipped' => 0, 'replaced' => 0] : null;
            if ($counts !== null) {
                $quantities = (clone $items)->whereNotNull('row_number')->selectRaw('result, COUNT(*) AS quantity')->groupBy('result')->pluck('quantity', 'result')->all();
                $counts = array_replace($counts, array_map(intval(...), $quantities));
            }
            $errors = $run->status === 'failed' ? ['workbook' => $items->where('result', 'rejected')->pluck('message')->all()] : [];

            return ['id' => $id, 'status' => $run->status, 'stage' => $run->stage, 'attempts' => $run->attempts ?? 0,
                'year' => $run->report_year, 'mode' => $run->mode, 'counts' => $counts, 'errors' => $errors, 'details' => $details];
        }
        if ($run?->dataset === 'kpi' && $run->status === 'succeeded') {
            $counts = ['added' => [], 'updated' => [], 'skipped' => [], 'empty' => [], 'revisions' => []];
            $months = $items->selectRaw('month, MAX(history_revision) AS revision')
                ->selectRaw("MAX(CASE WHEN reason = 'new_period' THEN 1 ELSE 0 END) AS is_new")
                ->selectRaw("MAX(CASE WHEN reason <> 'empty_cell' THEN 1 ELSE 0 END) AS has_input")
                ->groupBy('month')->orderByRaw('MIN(id)')->get();
            foreach ($months as $month) {
                $outcome = match (true) {
                    $month->revision !== null => $month->is_new ? 'added' : 'updated',
                    (bool) $month->has_input => 'skipped',
                    default => 'empty',
                };
                $counts[$outcome][] = ServiceKpiRegister::MONTHS[$month->month - 1];
                if ($month->revision !== null) {
                    $counts['revisions'][$month->month] = $month->revision;
                }
            }

            return ['id' => $id, 'counts' => $counts, 'errors' => []];
        }
        $counts = (clone $items)->selectRaw('result, COUNT(*) AS quantity')->groupBy('result')->pluck('quantity', 'result')->all();
        $messages = isset($counts['rejected']) ? $items->where('result', 'rejected')->pluck('message')->all() : [];

        return ['id' => $id, 'counts' => $messages ? null : $counts + ['added' => 0, 'replaced' => 0, 'skipped' => 0],
            'errors' => $messages ? ['workbook' => $messages] : []];
    }

    public function failRun(int $id, ?string $uuid, ?string $stage = null): array
    {
        if ($uuid !== null && $this->isQualityRun($id)) {
            app(QualityMssqlSync::class)->recordFailure($id, $uuid, 'quality_job_error', 'Не удалось завершить публикацию качества.');

            return ['id' => $id, 'counts' => null, 'errors' => []];
        }

        return DB::transaction(function () use ($id, $uuid, $stage): array {
            $run = $this->pending($id, $uuid)->lockForUpdate()->first();
            if (! $run) {
                return $this->result($id);
            }

            $stage ??= $run->stage;
            $message = $this->processingError($run->dataset, $stage);
            if ($run->dataset === 'ssz') {
                return $this->finishSsz($run, $stage, $message, 'processing');
            }
            if ($run->dataset === 'opim') {
                $result = $this->rejectOpim($id, ValidationException::withMessages(['workbook' => $message]), $stage,
                    $this->opimDetails($id), $run->report_year, 'processing');
                $this->releaseAfterCommit($run);

                return $result;
            }
            $this->finish($id, [['result' => 'rejected', 'reason' => 'processing', 'message' => $message]], 'failed', $stage, null);
            $this->releaseAfterCommit($run);

            return ['id' => $id, 'counts' => null, 'errors' => ['workbook' => [$message]]];
        }, 3);
    }

    private function isQualityRun(int $id): bool
    {
        return DB::table('register_import_runs')->where('id', $id)->where('source', QualityMssqlSync::SOURCE)->exists();
    }

    private function reject(int $id, ValidationException $error, string $stage, ?int $year = null): array
    {
        $errors = $error->errors();
        $item = [
            'year' => $year,
            ...($error instanceof RegisterImportValidationException ? $error->location : []),
            'result' => 'rejected', 'reason' => 'validation',
            'message' => Str::limit(implode(' ', array_merge(...array_values($errors))), 1000),
        ];
        $this->finish($id, [$item], 'failed', $stage, null);

        return ['id' => $id, 'counts' => null, 'errors' => $errors];
    }

    private function processSsz(stdClass $run, Builder $pending, string &$stage): array
    {
        $error = null;
        try {
            $this->authorize($run);
            $path = $this->files->verifiedPath($run);
            $sszRun = DB::table('ssz_import_runs')->where('register_import_run_id', $run->id)->firstOrFail(['id']);
            $guard = function (?int $total = null) use ($pending, &$stage): bool {
                $current = (clone $pending)->lockForUpdate()->first();
                if ($current === null) {
                    return false;
                }
                $this->authorize($current);
                $progress = ['activity_at' => now()];
                if ($total !== null) {
                    $stage = 'read';
                    $progress += ['stage' => $stage, 'row_count' => $total];
                }
                $pending->update($progress);

                return true;
            };
            $this->sszRegister->import($path, $run->filename, $sszRun->id, $guard);
        } catch (ValidationException $exception) {
            $error = $exception->getMessage();
        }

        return DB::transaction(function () use ($run, $pending, $stage, $error): array {
            $current = $pending->lockForUpdate()->first();

            return $current ? $this->finishSsz($current, $stage, $error, 'validation') : $this->result($run->id);
        }, 3);
    }

    private function finishSsz(stdClass $run, string $stage, ?string $error, string $reason): array
    {
        $summary = $this->sszRegister->sheets($run->id)->selectRaw('status, COUNT(*) AS quantity, MAX(register_revision) AS revision')
            ->groupBy('status')->get()->keyBy('status');
        if ($reason === 'processing' && $run->row_count !== null && $summary->sum('quantity') === (int) $run->row_count) {
            $error = null;
        }
        $published = $summary->get('published');
        $failed = $error !== null || $summary->has('rejected');
        $status = $failed ? ($published ? 'partial' : 'failed') : 'succeeded';
        $items = $error === null ? [] : [['result' => 'rejected', 'reason' => $reason, 'message' => Str::limit($error, 1000)]];
        $this->finish($run->id, $items, $status, $error === null ? 'completed' : $stage, $published?->revision);
        DB::table('ssz_import_runs')->where('register_import_run_id', $run->id)->update(['finished_at' => now()]);
        $this->releaseAfterCommit($run);

        return $this->result($run->id);
    }

    /**
     * Accepts a readable local XLSX. System callers may specify a year or use the Moscow calendar year.
     *
     * @return array<string,array>
     */
    public function opim(
        ?string $path, ?string $filename, mixed $year = null, mixed $format = 'original',
        array $kinds = ['gazprom', 'operators'], mixed $mode = 'skip', string $source = self::OPIM_SOURCE,
        string $trigger = 'manual', ?int $operatorId = null, ?string $operatorName = null, mixed $asOf = null,
        ?int $sheetId = null, ?string $preparedInput = null,
    ): array {
        $filename = $this->filename($filename);
        $runs = [];
        foreach ($kinds as $kind) {
            if (! is_string($kind) || ! isset(OpimRegister::SOURCES[$kind]) || array_key_exists($kind, $runs)) {
                throw ValidationException::withMessages(['kind' => 'Проверьте выбор справок.']);
            }
            $runs[$kind] = null;
        }
        if (! $runs) {
            throw ValidationException::withMessages(['kind' => 'Выберите справку.']);
        }
        if ($trigger === 'automatic') {
            $year ??= now('Europe/Moscow')->year;
            $mode = 'skip';
        }

        $preparedInput = $trigger === 'automatic' ? $preparedInput : null;
        $async = $preparedInput !== null || $this->queue->enabled('opim');
        $tracked = $async || Schema::hasColumn('register_import_runs', 'operation_id');
        $runs = DB::transaction(function () use ($path, $filename, $year, $format, $runs, $mode, $source, $trigger, $operatorId, $operatorName, $asOf, $sheetId, $async, $tracked, $preparedInput): array {
            foreach ($runs as $kind => $_) {
                $runs[$kind] = $this->begin('opim', $source, $trigger, $filename, $operatorId, $operatorName, $tracked ? Str::uuid()->toString() : null);
            }

            $ready = [];
            foreach ($runs as $kind => $id) {
                $details = ['kind' => $kind, 'format' => is_string($format) ? Str::limit($format, 30, '') : null,
                    'related' => array_values(array_diff($runs, [$id]))[0] ?? null, 'sheetId' => $format === 'project' ? $sheetId : null,
                    'asOf' => $format === 'project' && is_string($asOf) ? Str::limit($asOf, 10, '') : null];
                $reportYear = null;
                $stage = 'registered';
                try {
                    $reportYear = $this->validateFile($id, 'opim', $path, $filename, $year, $mode);
                    $stage = 'validated';
                    Validator::make(['format' => $format, 'as_of' => $asOf], [
                        'format' => ['required', count($runs) > 1 || $trigger === 'automatic' ? 'in:original' : 'in:original,project'],
                        'as_of' => ['exclude_unless:format,project', 'required', 'date_format:Y-m-d'],
                    ], ['format.*' => 'Выберите оригинал или проектный шаблон одной справки.', 'as_of.*' => 'Укажите дату состояния справки.'])->validate();
                    $details['sheet'] = ($format === 'original' ? OpimRegister::SOURCES : OpimRegister::NAMES)[$kind].' '.$reportYear;
                    // Keep the worker parameters in the journal until the first outcome takes their place.
                    DB::table('register_import_items')->insert([
                        'run_id' => $id, 'year' => $reportYear, 'sheet' => $details['sheet'],
                        'result' => self::OPIM_PARAMETERS, 'details' => self::encodeDetails($details),
                    ]);
                    $ready[] = $id;
                } catch (ValidationException $error) {
                    $this->rejectOpim($id, $error, $stage, $details, $reportYear);
                }
            }

            if ($tracked && $ready) {
                $first = DB::table('register_import_runs')->find($ready[0]);
                try {
                    $copy = $this->files->prepare($path, $first, $preparedInput);
                    DB::table('register_import_runs')->whereIn('id', $ready)->update(['input_path' => $copy]);
                } catch (ValidationException $error) {
                    foreach ($ready as $id) {
                        $this->rejectOpim($id, $error, 'validated', $this->opimDetails($id), $first->report_year);
                    }
                    $this->releaseAfterCommit($first);

                    return $runs;
                }
                if ($async) {
                    foreach ($ready as $id) {
                        $this->queue->enqueue($id);
                    }
                }
            }

            return $runs;
        });

        return array_map(function (int $id) use ($async, $tracked, $path): array {
            $run = DB::table('register_import_runs')->find($id);
            if ($async || $run->finished_at !== null) {
                return $this->result($id);
            }
            if ($tracked) {
                return $this->process($id, null);
            }

            $stage = 'validated';
            try {
                return DB::transaction(function () use ($run, &$stage, $path): array {
                    return $this->processOpim($run, $stage, fn () => $path);
                });
            } catch (Throwable $error) {
                report($error);

                return DB::transaction(fn () => $this->rejectOpim($id,
                    ValidationException::withMessages(['workbook' => $this->processingError('opim', $stage)]),
                    $stage, $this->opimDetails($id), $run->report_year, 'processing'));
            }
        }, $runs);
    }

    /** @return array<string,array> */
    public function opimResults(int $id): array
    {
        DB::table('register_import_runs')->where('dataset', 'opim')->where('id', $id)->firstOrFail(['id']);
        $result = $this->result($id);
        $results = [($result['details']['kind'] ?? 'opim') => $result];
        if ($related = $result['details']['related'] ?? null) {
            $other = $this->result($related);
            $results[$other['details']['kind'] ?? 'related'] = $other;
        }

        return $results;
    }

    private function opimDetails(int $id): array
    {
        return json_decode(DB::table('register_import_items')->where('run_id', $id)->orderBy('id')->value('details') ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    private function processOpim(stdClass $run, string &$stage, Closure $path): array
    {
        $details = $this->opimDetails($run->id);
        try {
            $this->authorize($run);
            $file = $path();
            $kind = $details['kind'];
            $year = $run->report_year;
            $original = $details['format'] === 'original';
            $sheet = $this->opimRegister->annual($kind, $year);
            $details += ['registerId' => $sheet['id'], 'beforeDate' => $sheet['asOf']];
            if ($original) {
                $book = (new OpimOriginalWorkbook($kind, $year))->positions($file);
            } else {
                if ($details['sheetId'] !== null && $details['sheetId'] !== $sheet['id']) {
                    throw ValidationException::withMessages(['workbook' => 'Выбранная справка не совпадает с проектным шаблоном.']);
                }
                $template = new OpimWorkbook($sheet);
                $book = ['sheet' => $sheet['name'], 'asOf' => $details['asOf'], 'rows' => $template->positions($file), 'blocks' => [], 'columns' => $template->columns()];
            }
            $details['sheet'] = $book['sheet'];
            $details['inputDate'] = $book['asOf'];
            $details['blocks'] = $book['blocks'];
            $this->advance($run->id, 'read', isset($run->operation_id) ? ['row_count' => count($book['rows']), 'activity_at' => now()] : []);
            $stage = 'read';

            $record = function (array $items, int $revision) use ($run, $details): void {
                $items[0]['details']['mixed'] = $items[0]['details']['mixed'] || ! empty($items[0]['details']['missing']);
                foreach ($items as &$item) {
                    $item['details'] += $details;
                }
                unset($item);
                $this->finishOpim($run->id, $items, 'succeeded', 'completed', $revision);
            };
            $duplicate = $run->trigger === 'automatic' ? fn (int $revision): ?int => $this->previousOpimRun($run, $details, $revision) : null;
            $this->publication->publish($kind, $year, $book, $run->mode === 'replace', $original, $record, $duplicate);

            return $this->result($run->id);
        } catch (ValidationException $error) {
            return $this->rejectOpim($run->id, $error, $stage, $details, $run->report_year);
        }
    }

    private function previousOpimRun(stdClass $run, array $details, int $revision): ?int
    {
        return DB::table('register_import_runs as previous')->where([
            'previous.dataset' => 'opim', 'previous.source' => $run->source, 'previous.trigger' => 'automatic',
            'previous.report_year' => $run->report_year, 'previous.mode' => $run->mode, 'previous.sha256' => $run->sha256,
            'previous.status' => 'succeeded', 'previous.revision' => (string) $revision,
        ])->whereExists(fn (Builder $items) => $items->selectRaw('1')->from('register_import_items')
            ->whereColumn('run_id', 'previous.id')->where('details->kind', $details['kind'])->where('details->format', $details['format']))
            ->orderByDesc('previous.id')->value('previous.id');
    }

    private function rejectOpim(int $id, ValidationException $error, string $stage, array $details, ?int $year, ?string $reason = null): array
    {
        $location = $error instanceof RegisterImportValidationException ? $error->location : [];
        $details += $location['details'] ?? [];
        unset($location['details']);
        $item = $location + ['year' => $year, 'sheet' => $details['sheet'] ?? null, 'result' => 'rejected',
            'reason' => $reason ?? ($stage === 'validated' ? 'structure' : 'validation'),
            'details' => $details, 'message' => Str::limit(implode(' ', collect($error->errors())->flatten()->all()), 1000)];
        $this->finishOpim($id, [$item], 'failed', $stage, null);

        return $this->result($id);
    }

    private function finishOpim(int $id, array $items, string $status, string $stage, ?int $revision): void
    {
        DB::table('register_import_items')->where('run_id', $id)->where('result', self::OPIM_PARAMETERS)->delete();
        $this->finish($id, $items, $status, $stage, $revision);
    }

    private function import(
        string $dataset,
        ?string $path,
        ?string $filename,
        mixed $year,
        mixed $mode,
        string $source,
        string $trigger,
        ?int $operatorId,
        ?string $operatorName,
    ): array {
        $filename = $this->filename($filename);
        $run = $this->begin($dataset, $source, $trigger, $filename, $operatorId, $operatorName);
        $stage = 'registered';

        try {
            $year = $this->validateFile($run, $dataset, $path, $filename, $year, $mode);
            $stage = 'validated';

            return $this->publish(DB::table('register_import_runs')->find($run), $path, $stage);
        } catch (ValidationException $exception) {
            return DB::transaction(fn () => $this->reject($run, $exception, $stage,
                $dataset === 'kpi' && is_int($year) ? $year : null), 3);
        } catch (Throwable $exception) {
            report($exception);
            $message = $this->processingError($dataset, $stage);
            $errors = ['workbook' => [$message]];
            $item = ['result' => 'rejected', 'reason' => 'processing', 'message' => $message];
        }

        DB::transaction(fn () => $this->finish($run, [$item], 'failed', $stage, null), 3);

        return ['id' => $run, 'counts' => null, 'errors' => $errors];
    }

    private function processingError(string $dataset, string $stage): string
    {
        if ($dataset === 'opim') {
            return 'Не удалось обработать справку ОПиМ. Изменения попытки отменены.';
        }

        return $dataset === 'kpi' && $stage === 'read'
            ? 'Не удалось завершить публикацию KPI. Изменения этой попытки отменены.'
            : 'Не удалось обработать книгу. Проверьте состояние попытки перед повторной загрузкой.';
    }

    private function filename(?string $filename): ?string
    {
        return $filename === null ? null : Str::limit(preg_replace('/\p{C}/u', '', basename(str_replace('\\', '/', $filename))) ?? '', 255, '');
    }

    private function begin(string $dataset, string $source, string $trigger, ?string $filename, ?int $operatorId, ?string $operatorName, ?string $operationId = null): int
    {
        return DB::table('register_import_runs')->insertGetId([
            'dataset' => $dataset, 'source' => $source, 'trigger' => $trigger, 'filename' => $filename,
            'filename_search' => $filename === null ? null : mb_strtolower($filename),
            'operator_id' => $operatorId, 'operator_name' => $operatorName,
            'started_at' => now(), 'status' => 'running', 'stage' => 'registered',
            ...($operationId ? ['operation_id' => $operationId, 'activity_at' => now()] : []),
        ]);
    }

    private function validateFile(int $run, string $dataset, ?string $path, ?string $filename, mixed $year, mixed $mode): ?int
    {
        $size = $path !== null && is_file($path) && is_readable($path) ? filesize($path) : false;
        $hash = $size !== false ? hash_file('sha256', $path) : false;
        $context = Validator::make(['year' => $year, 'mode' => $mode], [
            'year' => [in_array($dataset, ['equipment', 'ssz'], true) ? 'nullable' : 'required', 'integer', 'between:1900,9998'],
            'mode' => ['required', 'in:skip,replace'],
        ], [
            'year.required' => 'Укажите отчётный год.',
            'year.integer' => 'Укажите отчётный год целым числом.',
            'year.between' => 'Укажите отчётный год от 1900 до 9998.',
            'mode.*' => 'Выберите режим пропуска или замены.',
        ]);
        $errors = $context->errors();
        $year = $errors->has('year') || $year === null ? null : (int) $year;
        DB::table('register_import_runs')->where('id', $run)->update([
            'file_size' => $size === false ? null : $size, 'sha256' => $hash === false ? null : $hash,
            'report_year' => $year, 'mode' => $errors->has('mode') ? null : $mode,
        ]);
        $context->validate();

        if ($size === false || $hash === false) {
            throw ValidationException::withMessages(['workbook' => 'Файл не получен или недоступен. Выберите книгу XLSX и проверьте размер загрузки.']);
        }
        if (strtolower(pathinfo($filename ?? '', PATHINFO_EXTENSION)) !== 'xlsx') {
            throw ValidationException::withMessages(['workbook' => 'Выберите книгу Excel в формате XLSX.']);
        }
        if ($size > ImportFiles::maxBytes($dataset)) {
            throw ValidationException::withMessages(['workbook' => ImportFiles::sizeError($dataset)]);
        }
        $this->advance($run, 'validated');

        return $year;
    }

    private function advance(int $run, string $stage, array $progress = []): void
    {
        DB::table('register_import_runs')->where('id', $run)->update(['stage' => $stage, ...$progress]);
    }

    private function finish(int $run, iterable $items, string $status, string $stage, string|int|null $revision): void
    {
        $this->appendItems($run, $items);
        DB::table('register_import_runs')->where('id', $run)->update([
            'status' => $status, 'stage' => $stage, 'revision' => $revision, 'finished_at' => now(),
        ]);
    }

    public function appendItems(int $run, iterable $items): void
    {
        $defaults = array_fill_keys(['year', 'month', 'item_key', 'source_key', 'sheet', 'row_number', 'cell', 'reason', 'message', 'history_revision', 'details'], null);
        $rows = LazyCollection::make(function () use ($items): Generator {
            yield from $items;
        });
        foreach ($rows->chunk(50) as $chunk) {
            DB::table('register_import_items')->insert(array_map(static fn (array $item): array => [
                ...$defaults, ...$item, 'run_id' => $run,
                'sheet' => isset($item['sheet']) ? Str::limit($item['sheet'], 255, '') : null,
                'details' => isset($item['details']) ? self::encodeDetails($item['details']) : null,
            ], $chunk->all()));
        }
    }

    private static function encodeDetails(array $details): string
    {
        if (! isset($details['kind']) && preg_match('/\(([0-9]{3}(?: и [0-9]{3})*)\)\z/u', $details['group'] ?? '', $codes)) {
            $details['divisions'] = explode(' и ', $codes[1]);
        }

        return json_encode($details, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
