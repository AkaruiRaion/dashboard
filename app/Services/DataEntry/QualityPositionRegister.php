<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\Services\Dashboard\QualityMssqlSource;
use Generator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QualityPositionRegister
{
    public const string MANUAL_SOURCE_PREFIX = 'quality:manual:';

    public const string IMPORT_SOURCE_PREFIX = 'quality:import:';

    public const string MSSQL_SOURCE = 'quality-mssql';

    public const string MSSQL_SOURCE_PREFIX = 'quality:import:mssql:';

    public const int MAX_QUANTITY = 1000000000;

    private const array MSSQL_IDENTITY = ['act_date', 'act_number', 'unit', 'part'];

    public static function sourceLabel(object $record): string
    {
        return match (true) {
            filled($record->source_file) => $record->source_file,
            str_starts_with($record->source_key, self::MANUAL_SOURCE_PREFIX) => 'Ручной ввод',
            str_starts_with($record->source_key, self::MSSQL_SOURCE_PREFIX) => 'Качество — MSSQL',
            str_starts_with($record->source_key, self::IMPORT_SOURCE_PREFIX) => 'Внешний источник',
            default => 'Источник не указан',
        };
    }

    /** @param list<array> $rows */
    public function snapshot(DataEntryReport $report, array $rows, MoonshineUser $user): array
    {
        $previous = $report->revisions()->first();
        $draft = $previous?->status === DataEntryReport::STATUS_DRAFT ? $previous->snapshot['rows']['positions'] : [];
        $existing = array_fill_keys(array_column($draft, '_row_id'), true);
        $date = $report->report_date->toDateString();
        $capacity = config('data_entry.forms.quality_positions.tables.positions.max_rows');
        $positions = [];
        foreach ($rows as $index => $row) {
            $id = $row['_row_id'] ?? null;
            if ($id !== null && ! isset($existing[$id])) {
                throw ValidationException::withMessages(["rows.positions.$index._row_id" => 'Можно изменить только строку текущего черновика.']);
            }
            if (isset($row['act_date']) && ($row['act_date'] > $date || $row['act_date'] < '1000-01-01')) {
                throw ValidationException::withMessages(["rows.positions.$index.act_date" => 'Укажите дату акта не позже даты внесения.']);
            }
            $positions[] = [...$row, '_row_id' => $id ?? (($report->version - 1) * $capacity + count($positions) + 1)];
        }

        if ($report->status === DataEntryReport::STATUS_COMPLETED) {
            $this->lockMssqlState();
            $units = DB::table('divisions')->whereIn('id', array_column($positions, 'division_id'))->pluck('name', 'id');
            $external = DB::table('quality_act_records')->whereNotNull('mssql_act_date')
                ->whereNull('deleted_at')->whereIn('act_date', array_column($positions, 'act_date'))
                ->lockForUpdate()->get(['act_date', 'act_number', 'unit', 'part'])
                ->keyBy(fn (object $record): string => $this->identity((array) $record));
            foreach ($positions as $position) {
                $unit = $units[$position['division_id']] ?? throw ValidationException::withMessages(['rows.positions' => 'Подразделение позиции больше не существует.']);
                $data = [
                    ...Arr::except($position, ['_row_id', 'division_id']), 'unit' => $unit, 'reported_date' => $date,
                    'source_key' => self::MANUAL_SOURCE_PREFIX.$report->id.':'.$position['_row_id'],
                ];
                if ($external->has($this->identity($data))) {
                    throw ValidationException::withMessages(['rows.positions' => 'Позиция пересекается с MSSQL по дате и номеру акта, цеху и детали. Передайте её на сверку.']);
                }
                $this->createPosition($data, $user);
            }
        }

        return ['values' => [], 'rows' => ['positions' => $positions], 'no_events' => []];
    }

    public function fields(object $position): array
    {
        $fields = config('data_entry.forms.quality_positions.tables.positions.fields');
        $fields['quantity']['required'] = str_starts_with($position->source_key, self::MANUAL_SOURCE_PREFIX);

        return Arr::except($fields, ['division_id']) + ['unit' => ['label' => 'Подразделение', 'type' => 'text', 'required' => true]];
    }

    public function correct(int $id, int $version, MoonshineUser $user, ?array $input): void
    {
        abort_unless($user->isSuperUser(), 403);
        DB::transaction(function () use ($id, $version, $user, $input): void {
            $this->lockMssqlState();
            $record = DB::table('quality_act_records')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            if ((int) $record->version !== $version) {
                throw ValidationException::withMessages(['version' => 'Позиция уже изменена. Откройте актуальную редакцию.']);
            }
            $changes = $input === null ? ['deleted_at' => now()->toDateTimeString()] : $this->validate($record, $input);
            if ($version === 1 && ! DB::table('quality_position_revisions')->where('record_id', $id)->where('version', 1)->exists()) {
                $this->revision($id, 1, (array) $record, null);
            }
            $this->updatePosition($record, $changes, $user);
        }, attempts: 3);
    }

    private function lockMssqlState(): void
    {
        DB::table('import_source_states')->where('source', self::MSSQL_SOURCE)->lockForUpdate()->first();
    }

    /** @param array<string,array> $rows Complete snapshot, keyed by source_key. The caller locks the source state in the publication transaction. */
    public function reconcileMssql(array $rows, string $from, string $to): Generator
    {
        $register = DB::table('quality_act_records');
        $overlaps = [];
        if ($rows) {
            $local = (clone $register)->whereBetween('act_date', [$from, $to])
                ->where('source_key', 'not like', self::MSSQL_SOURCE_PREFIX.'%')
                ->select('id', ...self::MSSQL_IDENTITY)->lockForUpdate();
            foreach ($local->lazyById() as $record) {
                $overlaps[$this->identity((array) $record)] = $record->id;
            }
        }

        $missing = [];
        $uncertain = [];
        $previous = (clone $register)->whereBetween('mssql_act_date', [$from, $to])
            ->select('id', 'source_key', 'mssql_act_date', 'mssql_identity', 'deleted_at')->lockForUpdate();
        foreach ($previous->lazyById() as $record) {
            if (isset($rows[$record->source_key])) {
                continue;
            }
            $original = json_decode($record->mssql_identity, true, flags: JSON_THROW_ON_ERROR);
            foreach ($this->actMatches($original) as $match) {
                $uncertain[$match] = $record->id;
            }
            if ($record->deleted_at === null) {
                $missing[] = $this->mssqlItem($record->source_key, $record->mssql_act_date)
                    + ['result' => 'missing', 'reason' => 'missing_from_source', 'message' => 'Ключ отсутствует в выгрузке. Позиция сохранена.', 'details' => ['position' => $record->id]];
            }
        }

        foreach (array_chunk($rows, 500, preserve_keys: true) as $batch) {
            $existing = (clone $register)->whereIn('source_key', array_keys($batch))->lockForUpdate()->get()->keyBy('source_key');
            foreach ($batch as $key => $incoming) {
                $record = $existing->get($key);
                $item = $this->mssqlItem($key, $incoming['act_date']);
                $contentHash = QualityMssqlSource::contentHash($incoming);
                $localId = $overlaps[$this->identity($incoming)] ?? null;
                if ($record?->deleted_at !== null) {
                    yield $item + ['result' => 'skipped', 'reason' => 'deleted', 'message' => 'Позиция удалена администратором.', 'details' => ['position' => $record->id]];
                } elseif ($record !== null) {
                    if ($record->mssql_content_hash === $contentHash) {
                        yield $item + ['result' => 'skipped', 'reason' => 'unchanged', 'details' => ['position' => $record->id]];
                    } else {
                        yield $item + ['result' => 'conflict', 'reason' => 'different', 'message' => 'Значения MSSQL изменились с первой загрузки. Текущая позиция сохранена.',
                            'details' => ['position' => $record->id, 'incoming' => $incoming, 'current' => array_intersect_key((array) $record, $incoming)]];
                    }
                } elseif ($localId !== null) {
                    yield $item + ['result' => 'conflict', 'reason' => 'local_match', 'message' => 'В реестре есть позиция с той же датой, номером акта, цехом и деталью.',
                        'details' => ['position' => $localId, 'incoming' => $incoming]];
                } else {
                    $candidate = null;
                    foreach ($this->actMatches($incoming) as $match) {
                        $candidate ??= $uncertain[$match] ?? null;
                    }
                    if ($candidate !== null) {
                        yield $item + ['result' => 'conflict', 'reason' => 'key_changed', 'message' => 'Сходная ранее загруженная позиция отсутствует в текущей выгрузке. Требуется сверка ключа.',
                            'details' => ['position' => $candidate, 'incoming' => $incoming]];
                    } else {
                        $id = $this->createPosition($incoming + [
                            'source_key' => $key, 'mssql_act_date' => $incoming['act_date'],
                            'mssql_identity' => json_encode(Arr::only($incoming, self::MSSQL_IDENTITY), JSON_THROW_ON_ERROR),
                            'mssql_content_hash' => $contentHash,
                        ]);
                        yield $item + ['result' => 'added', 'history_revision' => 1, 'details' => ['position' => $id]];
                    }
                }
            }
        }

        yield from $missing;
    }

    private function identity(array $row): string
    {
        return implode("\0", $this->actIdentity($row));
    }

    private function actIdentity(array $row): array
    {
        $act = mb_strtolower(trim($row['act_number']));
        if (ctype_digit($act)) {
            $act = ltrim($act, '0') ?: '0';
        }

        return [$row['act_date'], $act, mb_strtolower(Division::dashboardName($row['unit'])), mb_strtolower(trim($row['part']))];
    }

    private function actMatches(array $row): array
    {
        [$date, $act, $unit, $part] = $this->actIdentity($row);

        return ["act\0$date\0$act", "date\0$date\0$unit\0$part", "part\0$act\0$unit\0$part"];
    }

    private function mssqlItem(string $key, string $date): array
    {
        return ['source_key' => $key, 'item_key' => substr($key, strlen(self::MSSQL_SOURCE_PREFIX)),
            'year' => (int) substr($date, 0, 4), 'month' => (int) substr($date, 5, 2)];
    }

    private function createPosition(array $data, ?MoonshineUser $user = null): int
    {
        $id = DB::table('quality_act_records')->insertGetId($data);
        $this->revision($id, 1, $data, $user);

        return $id;
    }

    private function updatePosition(object $record, array $changes, MoonshineUser $user): void
    {
        $changes['version'] = $record->version + 1;
        DB::table('quality_act_records')->where('id', $record->id)->update($changes);
        $this->revision($record->id, $changes['version'], array_replace((array) $record, $changes), $user);
    }

    private function validate(object $record, array $input): array
    {
        $fields = $this->fields($record);
        $rules = [];
        foreach ($fields as $key => $field) {
            $rules[$key] = [$field['required'] ? 'required' : 'nullable', ...match ($field['type']) {
                'date' => ['date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.($record->reported_date ?? now(ReportingCalendar::ZONE)->toDateString())],
                'number' => ['integer', 'between:0,'.self::MAX_QUANTITY],
                'textarea' => ['string', 'max:5000'],
                default => ['string', 'max:255'],
            }];
        }

        return Validator::make($input, $rules, [], Arr::map($fields, fn (array $field): string => $field['label']))->validate();
    }

    private function revision(int $id, int $version, array $data, ?MoonshineUser $author): void
    {
        $system = $author === null && isset($data['mssql_content_hash']);
        DB::table('quality_position_revisions')->insert([
            'record_id' => $id, 'version' => $version, 'author_id' => $author?->id, 'author_name' => $system ? 'MSSQL' : $author?->name,
            'snapshot' => json_encode(Arr::except($data, ['mssql_identity', 'mssql_content_hash', 'mssql_act_date']), JSON_THROW_ON_ERROR),
            'published_at' => $author || $system ? now() : null,
        ]);
    }
}
