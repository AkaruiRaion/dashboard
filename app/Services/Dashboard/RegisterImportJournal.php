<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class RegisterImportJournal
{
    public const string EQUIPMENT_SOURCE = 'ogmeh-equipment';

    public const string KPI_SOURCE = 'kpi';

    public function __construct(private readonly RegisterInput $register, private readonly ServiceKpiWorkbook $kpiWorkbook, private readonly OpimRegister $opimRegister, private readonly OpimPublication $publication) {}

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
    ): array {
        return $this->import('equipment', $path, $filename, $year, $mode, $source, $trigger, $operatorId, $operatorName);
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
    ): array {
        return $this->import('kpi', $path, $filename, $year, $mode, $source, $trigger, $operatorId, $operatorName);
    }

    /** @return array<string,array{id:int,counts:?array,errors:array,details:array}> */
    public function opim(
        ?string $path, ?string $filename, mixed $year, mixed $format = 'original',
        array $kinds = ['gazprom', 'operators'], mixed $mode = 'skip', string $source = 'opim',
        string $trigger = 'manual', ?int $operatorId = null, ?string $operatorName = null, mixed $asOf = null,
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
        foreach ($runs as $kind => $_) {
            $runs[$kind] = $this->begin('opim', $source, $trigger, $filename, $operatorId, $operatorName);
        }
        $results = [];
        foreach ($runs as $kind => $id) {
            $details = ['kind' => $kind, 'format' => is_string($format) ? Str::limit($format, 30, '') : null,
                'related' => array_values(array_diff($runs, [$id]))[0] ?? null];
            $reportYear = null;
            $stage = 'registered';
            try {
                $reportYear = $this->validateFile($id, 'opim', $path, $filename, $year, $mode);
                $stage = 'validated';
                Validator::make(['format' => $format, 'as_of' => $asOf], [
                    'format' => ['required', count($runs) > 1 ? 'in:original' : 'in:original,project'],
                    'as_of' => ['exclude_unless:format,project', 'required', 'date_format:Y-m-d'],
                ], ['format.*' => 'Выберите оригинал или проектный шаблон одной справки.', 'as_of.*' => 'Укажите дату состояния справки.'])->validate();
                $original = $format === 'original';
                $sheet = $this->opimRegister->annual($kind, $reportYear);
                $details += ['registerId' => $sheet['id'], 'beforeDate' => $sheet['asOf'], 'sheet' => $original ? $sheet['source'] : $sheet['name']];
                if ($original) {
                    $book = (new OpimOriginalWorkbook($kind, $reportYear))->positions($path);
                } else {
                    $template = new OpimWorkbook($sheet);
                    $book = ['sheet' => $sheet['name'], 'asOf' => $asOf, 'rows' => $template->positions($path), 'blocks' => [], 'columns' => $template->columns()];
                }
                $details['sheet'] = $book['sheet'];
                $details['inputDate'] = $book['asOf'];
                $details['blocks'] = $book['blocks'];
                $this->advance($id, 'read');
                $stage = 'read';
                $record = function (array $items, int $revision) use ($id, &$details): void {
                    $summary = $items[0]['details'];
                    $details['published'] = $summary['published'];
                    $details['actualDate'] = $summary['actualDate'];
                    $details['mixed'] = $summary['mixed'] || ! empty($summary['missing']);
                    foreach ($items as &$item) {
                        $item['details'] += $details;
                    }
                    unset($item);
                    $this->finish($id, $items, 'succeeded', 'completed', $revision);
                };
                $counts = $this->publication->publish($kind, $reportYear, $book, $mode === 'replace', $original, $record);
                $results[$kind] = compact('id', 'counts', 'details') + ['errors' => []];

                continue;
            } catch (ValidationException $error) {
                $errors = $error->errors();
                $location = $error instanceof RegisterImportValidationException ? $error->location : [];
                $reason = $location['reason'] ?? ($stage === 'validated' ? 'structure' : 'validation');
            } catch (Throwable $error) {
                report($error);
                $errors = ['workbook' => ['Не удалось обработать справку ОПиМ. Изменения попытки отменены.']];
                $location = [];
                $reason = 'processing';
            }
            unset($details['published'],$details['actualDate'],$details['mixed']);
            $details += $location['details'] ?? [];
            unset($location['details']);
            $item = $location + ['year' => $reportYear ?? null, 'sheet' => $details['sheet'] ?? null, 'result' => 'rejected', 'reason' => $reason,
                'details' => $details, 'message' => Str::limit(implode(' ', collect($errors)->flatten()->all()), 1000)];
            DB::transaction(fn () => $this->finish($id, [$item], 'failed', $stage, null), 3);
            $results[$kind] = compact('id', 'errors', 'details') + ['counts' => null];
        }

        return $results;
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
            $book = $dataset === 'kpi' ? $this->kpiWorkbook->read($path) : (new RegisterWorkbook('equipment'))->readEquipment($path, $year);
            $this->advance($run, 'read');
            $stage = 'read';

            $recordImport = function (iterable $items, string|int|null $revision) use ($run): void {
                $this->finish($run, $items, 'succeeded', 'completed', $revision);
            };
            $counts = $dataset === 'kpi'
                ? $this->kpiWorkbook->publishRows($year, $filename, $book, $mode === 'replace', $run, $recordImport)
                : $this->register->import('equipment', $book['rows'], $mode === 'replace', $filename, $book['sheet'], $recordImport);

            return ['id' => $run, 'counts' => $counts, 'errors' => []];
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            $item = [
                ...($dataset === 'kpi' && is_int($year) ? ['year' => $year] : []),
                ...($exception instanceof RegisterImportValidationException ? $exception->location : []),
                'result' => 'rejected', 'reason' => 'validation',
                'message' => Str::limit(implode(' ', array_merge(...array_values($errors))), 1000),
            ];
        } catch (Throwable $exception) {
            report($exception);
            $message = $dataset === 'kpi' && $stage === 'read'
                ? 'Не удалось завершить публикацию KPI. Изменения этой попытки отменены.'
                : 'Не удалось обработать книгу. Проверьте состояние попытки перед повторной загрузкой.';
            $errors = ['workbook' => [$message]];
            $item = ['result' => 'rejected', 'reason' => 'processing', 'message' => $message];
        }

        DB::transaction(fn () => $this->finish($run, [$item], 'failed', $stage, null), 3);

        return ['id' => $run, 'counts' => null, 'errors' => $errors];
    }

    private function filename(?string $filename): ?string
    {
        return $filename === null ? null : Str::limit(preg_replace('/\p{C}/u', '', basename(str_replace('\\', '/', $filename))) ?? '', 255, '');
    }

    private function begin(string $dataset, string $source, string $trigger, ?string $filename, ?int $operatorId, ?string $operatorName): int
    {
        return DB::table('register_import_runs')->insertGetId([
            'dataset' => $dataset, 'source' => $source, 'trigger' => $trigger, 'filename' => $filename,
            'filename_search' => $filename === null ? null : mb_strtolower($filename),
            'operator_id' => $operatorId, 'operator_name' => $operatorName,
            'started_at' => now(), 'status' => 'running', 'stage' => 'registered',
        ]);
    }

    private function validateFile(int $run, string $dataset, ?string $path, ?string $filename, mixed $year, mixed $mode): ?int
    {
        $size = $path !== null && is_file($path) && is_readable($path) ? filesize($path) : false;
        $hash = $size !== false ? hash_file('sha256', $path) : false;
        $context = Validator::make(['year' => $year, 'mode' => $mode], [
            'year' => [$dataset === 'equipment' ? 'nullable' : 'required', 'integer', 'between:1900,9998'],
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
        if ($size > 8 * 1024 * 1024) {
            throw ValidationException::withMessages(['workbook' => 'Размер книги превышает 8 МиБ.']);
        }
        $this->advance($run, 'validated');

        return $year;
    }

    private function advance(int $run, string $stage): void
    {
        DB::table('register_import_runs')->where('id', $run)->update(['stage' => $stage]);
    }

    private function finish(int $run, iterable $items, string $status, string $stage, string|int|null $revision): void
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
        DB::table('register_import_runs')->where('id', $run)->update([
            'status' => $status, 'stage' => $stage, 'revision' => $revision, 'finished_at' => now(),
        ]);
    }

    private static function encodeDetails(array $details): string
    {
        if (! isset($details['kind']) && preg_match('/\(([0-9]{3}(?: и [0-9]{3})*)\)\z/u', $details['group'] ?? '', $codes)) {
            $details['divisions'] = explode(' и ', $codes[1]);
        }

        return json_encode($details, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
