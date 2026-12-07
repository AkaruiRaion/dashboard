<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class EngineRegister
{
    public const array AREAS = ['russia' => 'Россия', 'foreign' => 'Другие страны'];

    public function save(?int $id, ?int $revision, array $input, int $operatorId): ?int
    {
        return DB::transaction(function () use ($id, $revision, $input, $operatorId): ?int {
            $version = $this->lockRegister();
            $existing = $id === null ? null : DB::table('engine_register')->find($id);
            abort_if($id !== null && $existing === null, 404);
            if ($existing && (int) $existing->revision !== $revision) {
                return null;
            }

            $fields = RegisterWorkbook::fields('map');
            $input = Arr::only($input, array_keys($fields));
            $data = $this->validate([
                ...($existing ? $this->snapshot($existing) : []),
                ...$input,
                'engine' => $input['engine'] ?? null,
                'place' => $input['place'] ?? null,
            ]);
            if ($existing && $data === $this->snapshot($existing)) {
                return $id;
            }

            try {
                $id = $this->publish($existing, $data, 'manual', operatorId: $operatorId);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['engine' => 'Двигатель с таким наименованием уже есть в реестре.']);
            }
            $version->increment('revision');

            return $id;
        }, 3);
    }

    public function previewImport(array $rows, bool $replace, string $source, ?string $snapshotDate = null): array
    {
        return DB::transaction(function () use ($rows, $replace, $source, $snapshotDate): array {
            $version = $this->lockRegister();
            $changes = $this->planImport($rows, $replace);

            return [
                'token' => $this->importToken($version, $rows, $replace, $source, $snapshotDate),
                'counts' => $this->importCounts($changes),
                'changes' => array_map(fn (array $change): array => Arr::except($change, ['existing']), array_values(array_filter(
                    $changes, fn (array $change): bool => $change['status'] !== 'skipped',
                ))),
            ];
        }, 3);
    }

    public function import(array $rows, bool $replace, string $source, ?string $snapshotDate = null, ?int $operatorId = null, ?string $token = null, ?string $importId = null): array
    {
        return DB::transaction(function () use ($rows, $replace, $source, $snapshotDate, $operatorId, $token, $importId): array {
            $version = $this->lockRegister();
            if ($importId !== null) {
                $published = DB::table('engine_register_imports')->where('id', $importId)->where('operator_id', $operatorId)->value('counts');
                if ($published !== null) {
                    return json_decode($published, true, flags: JSON_THROW_ON_ERROR);
                }
            }
            if ($token !== null && ! hash_equals($this->importToken($version, $rows, $replace, $source, $snapshotDate), $token)) {
                throw ValidationException::withMessages(['workbook' => 'Книга или реестр изменились. Проверьте изменения заново.']);
            }

            Validator::validate(['date' => $snapshotDate, 'source' => $source], [
                'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
                'source' => ['required', 'string', 'max:255'],
            ]);
            $changes = $this->planImport($rows, $replace);
            $counts = $this->importCounts($changes);
            if ($counts['added'] + $counts['replaced'] + $counts['removed'] === 0) {
                return $counts;
            }
            $version->increment('revision');
            if ($importId !== null) {
                DB::table('engine_register_imports')->insert([
                    'id' => $importId, 'operator_id' => $operatorId,
                    'operator_name' => DB::table('moonshine_users')->where('id', $operatorId)->value('name'),
                    'source_file' => $source, 'snapshot_date' => $snapshotDate, 'full' => $replace,
                    'register_revision' => $version->value('revision'),
                    'counts' => json_encode($counts, JSON_THROW_ON_ERROR), 'published_at' => now(),
                ]);
            }
            foreach ($changes as $change) {
                if ($change['status'] === 'skipped') {
                    continue;
                }

                try {
                    $this->publish($change['existing'], $change['after'], 'xlsx', $source, $change['line'], $snapshotDate, $operatorId, $importId);
                } catch (UniqueConstraintViolationException) {
                    throw $this->workbookError($change['line'], 'Повтор наименования двигателя.');
                }
            }

            return $counts;
        }, 3);
    }

    public function imports(): LengthAwarePaginator
    {
        return DB::table('engine_register_imports')->orderByDesc('published_at')->orderByDesc('id')
            ->paginate(15, ['*'], 'imports_page')->appends(['import' => 1])
            ->through(function (stdClass $import): stdClass {
                $import->counts = json_decode($import->counts, true, flags: JSON_THROW_ON_ERROR);

                return $import;
            });
    }

    private function importCounts(array $changes): array
    {
        return array_replace(['added' => 0, 'skipped' => 0, 'replaced' => 0, 'removed' => 0], array_count_values(array_column($changes, 'status')));
    }

    public function history(stdClass $engine): array
    {
        $versions = DB::table('engine_register_versions')->where('engine_id', $engine->id)->orderByDesc('revision')
            ->get(['revision', 'snapshot', 'channel', 'source_file', 'source_row', 'snapshot_date', 'recorded_at']);

        return $versions->isEmpty()
            ? [Arr::except($this->baseline($engine), ['engine_id', 'operator_id'])]
            : $versions->map(fn (stdClass $version): array => [
                ...(array) $version, 'snapshot' => json_decode($version->snapshot, true, flags: JSON_THROW_ON_ERROR),
            ])->all();
    }

    private function lockRegister(): Builder
    {
        $query = DB::table('register_input_revisions')->where('dataset', 'map');
        (clone $query)->lockForUpdate()->firstOrFail();

        return $query;
    }

    private function importToken(Builder $version, array $rows, bool $replace, string $source, ?string $snapshotDate): string
    {
        return hash('sha256', json_encode([$version->value('revision'), $rows, $replace, $source, $snapshotDate], JSON_THROW_ON_ERROR));
    }

    private function planImport(array $rows, bool $replace): array
    {
        $fields = RegisterWorkbook::fields('map');
        $header = $rows[1] ?? null;
        unset($rows[1]);
        if ($header !== array_values($fields)) {
            throw $this->workbookError(null, 'Заполните хотя бы одну строку и сохраните заголовки шаблона.');
        }

        $changes = [];
        $seenNames = [];
        $seenIds = [];
        foreach ($rows as $line => $cells) {
            if (array_diff(array_keys($cells), range(0, count($fields) - 1))) {
                throw $this->workbookError($line, 'Лишние столбцы.');
            }
            $input = [];
            foreach (array_keys($fields) as $column => $key) {
                $input[$key] = $this->normalizeText($cells[$column] ?? null);
            }
            if (array_filter($input, fn ($value): bool => $value !== null) === []) {
                continue;
            }
            try {
                Validator::validate($input, ['engine' => $this->rules()['engine']], [], $fields);
                $existing = DB::table('engine_register')->where('engine', $input['engine'])->first();
                $name = Str::lower($input['engine']);
                if (isset($seenNames[$name]) || ($existing && isset($seenIds[$existing->id]))) {
                    throw ValidationException::withMessages(['engine' => 'Повтор наименования двигателя.']);
                }
                $seenNames[$name] = true;
                if ($existing) {
                    $seenIds[$existing->id] = true;
                }

                $data = $this->validate([
                    ...($existing ? $this->snapshot($existing) : []),
                    ...array_filter($input, fn ($value): bool => $value !== null),
                    'active' => true,
                ]);
                $changes[] = $this->change($existing, $data, $line);
            } catch (ValidationException $e) {
                throw $this->workbookError($line, collect($e->errors())->flatten()->first());
            }
        }

        if ($changes === []) {
            throw $this->workbookError(null, 'Заполните хотя бы одну строку с двигателем.');
        }

        if ($replace) {
            foreach (DB::table('engine_register')->where('active', true)->orderBy('id')->get() as $existing) {
                if (! isset($seenIds[$existing->id])) {
                    $changes[] = $this->change($existing, [...$this->snapshot($existing), 'active' => false], null);
                }
            }
        }

        return $changes;
    }

    private function change(?stdClass $existing, array $after, ?int $line): array
    {
        $before = $existing ? $this->snapshot($existing) : null;
        $status = match (true) {
            $existing === null => 'added',
            $before === $after => 'skipped',
            ! $after['active'] => 'removed',
            default => 'replaced',
        };

        return [
            'existing' => $existing, 'id' => $existing?->id, 'line' => $line, 'status' => $status,
            'before' => $before, 'after' => $after,
            'manual_changes' => $existing !== null && ($existing->import_revision !== null || $existing->source_row !== null)
                && $existing->revision > ($existing->import_revision ?? 1),
            'changed_fields' => array_keys(array_filter($after, fn ($value, $key): bool => $value !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH)),
        ];
    }

    private function publish(?stdClass $existing, array $data, string $channel, ?string $source = null, ?int $line = null, ?string $snapshotDate = null, ?int $operatorId = null, ?string $importId = null): int
    {
        $revision = ($existing->revision ?? 0) + 1;
        $attributes = [...$data, 'revision' => $revision];
        if ($channel === 'xlsx') {
            $attributes += ['import_file' => $source, 'source_row' => $line, 'import_revision' => $revision];
        }
        if ($existing) {
            $journal = DB::table('engine_register_versions');
            if (! (clone $journal)->where('engine_id', $existing->id)->where('revision', $existing->revision)->exists()) {
                $this->recordVersion($this->baseline($existing));
            }
            $id = $existing->id;
            DB::table('engine_register')->where('id', $id)->update($attributes);
        } else {
            $id = DB::table('engine_register')->insertGetId($attributes);
        }

        $this->recordVersion([
            'engine_id' => $id, 'revision' => $revision, 'snapshot' => $data, 'channel' => $channel,
            'operator_id' => $operatorId, 'source_file' => $source, 'source_row' => $line,
            'snapshot_date' => $snapshotDate, 'recorded_at' => now(), 'import_id' => $importId,
        ]);

        return $id;
    }

    private function recordVersion(array $version): void
    {
        $version['snapshot'] = json_encode($version['snapshot'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        DB::table('engine_register_versions')->insert($version);
    }

    private function baseline(stdClass $engine): array
    {
        return [
            'engine_id' => $engine->id, 'revision' => (int) $engine->revision, 'snapshot' => $this->snapshot($engine),
            'channel' => 'baseline', 'operator_id' => null, 'source_file' => $engine->import_file,
            'source_row' => $engine->source_row, 'snapshot_date' => null, 'recorded_at' => null,
        ];
    }

    private function snapshot(stdClass $engine): array
    {
        $fields = RegisterWorkbook::fields('map');
        $snapshot = Arr::only((array) $engine, array_keys($fields));
        $snapshot['runtime'] = $engine->runtime === null ? null : (int) $engine->runtime;
        $snapshot['active'] = (bool) $engine->active;

        return array_replace(array_fill_keys([...array_keys($fields), 'active'], null), $snapshot);
    }

    private function validate(array $data): array
    {
        $fields = RegisterWorkbook::fields('map');
        $data = array_map($this->normalizeText(...), array_replace(array_fill_keys(array_keys($fields), null), Arr::only($data, array_keys($fields))))
            + ['active' => $data['active'] ?? true];
        $data['area'] = array_search($data['area'], self::AREAS, true) ?: $data['area'];
        $data = Validator::validate($data, $this->rules(), [], $fields);
        $data['runtime'] = $data['runtime'] === null ? null : (int) $data['runtime'];

        return $data;
    }

    private function rules(): array
    {
        $required = ['required', 'string', 'max:255', 'not_regex:/^=/'];
        $optional = ['nullable', 'string', 'max:255', 'not_regex:/^=/'];

        return [
            'engine' => $required, 'place' => $required, 'runtime' => ['nullable', 'integer', 'between:0,4294967295'],
            'area' => ['nullable', 'required_with:region', 'in:russia,foreign'],
            'region' => [...$optional, 'required_with:area'], 'city' => $optional, 'address' => $optional, 'operator' => $optional,
            'active' => ['required', 'boolean'],
        ];
    }

    private function normalizeText(mixed $value): mixed
    {
        if (is_string($value)) {
            $value = Str::trim($value);
        }

        return $value === '' ? null : $value;
    }

    private function workbookError(?int $line, string $message): ValidationException
    {
        $location = $line === null ? '' : ", строка {$line}";

        return ValidationException::withMessages(['workbook' => 'Лист «Карта»'.$location.'. '.$message]);
    }
}
