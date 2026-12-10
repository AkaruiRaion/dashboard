<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QualityPositionRegister
{
    public const string MANUAL_SOURCE_PREFIX = 'quality:manual:';

    public const string IMPORT_SOURCE_PREFIX = 'quality:import:';

    public static function sourceLabel(object $record): string
    {
        return match (true) {
            filled($record->source_file) => $record->source_file,
            str_starts_with($record->source_key, self::MANUAL_SOURCE_PREFIX) => 'Ручной ввод',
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
            $units = DB::table('divisions')->whereIn('id', array_column($positions, 'division_id'))->pluck('name', 'id');
            foreach ($positions as $position) {
                $unit = $units[$position['division_id']] ?? throw ValidationException::withMessages(['rows.positions' => 'Подразделение позиции больше не существует.']);
                $data = [
                    ...Arr::except($position, ['_row_id', 'division_id']), 'unit' => $unit, 'reported_date' => $date,
                    'source_key' => self::MANUAL_SOURCE_PREFIX.$report->id.':'.$position['_row_id'],
                ];
                $id = DB::table('quality_act_records')->insertGetId($data);
                $this->revision($id, 1, $data, $user);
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
            $record = DB::table('quality_act_records')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            if ((int) $record->version !== $version) {
                throw ValidationException::withMessages(['version' => 'Позиция уже изменена. Откройте актуальную редакцию.']);
            }
            $changes = $input === null ? ['deleted_at' => now()->toDateTimeString()] : $this->validate($record, $input);
            if ($version === 1 && ! DB::table('quality_position_revisions')->where('record_id', $id)->where('version', 1)->exists()) {
                $this->revision($id, 1, (array) $record, null);
            }
            $changes['version'] = $version + 1;
            DB::table('quality_act_records')->where('id', $id)->update($changes);
            $this->revision($id, $version + 1, array_replace((array) $record, $changes), $user);
        }, attempts: 3);
    }

    private function validate(object $record, array $input): array
    {
        $fields = $this->fields($record);
        $rules = [];
        foreach ($fields as $key => $field) {
            $rules[$key] = [$field['required'] ? 'required' : 'nullable', ...match ($field['type']) {
                'date' => ['date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:'.($record->reported_date ?? now(ReportingCalendar::ZONE)->toDateString())],
                'number' => ['integer', 'between:0,1000000000'],
                'textarea' => ['string', 'max:5000'],
                default => ['string', 'max:255'],
            }];
        }

        return Validator::make($input, $rules, [], Arr::map($fields, fn (array $field): string => $field['label']))->validate();
    }

    private function revision(int $id, int $version, array $data, ?MoonshineUser $author): void
    {
        DB::table('quality_position_revisions')->insert([
            'record_id' => $id, 'version' => $version, 'author_id' => $author?->id, 'author_name' => $author?->name,
            'snapshot' => json_encode($data, JSON_THROW_ON_ERROR), 'published_at' => $author ? now() : null,
        ]);
    }
}
