<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\MoonshineUser;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SszRegister
{
    private const TEXT_FIELDS = ['note' => 'Примечание', 'correction_reason' => 'Причина корректировки', 'oun' => 'ОУН'];

    public function __construct(private SszWorkbook $workbook, private PublishedSsz $published) {}

    public function import(string $path, string $source, int $run, Closure $guard): void
    {
        $completed = DB::table('ssz_import_sheets')->where('run_id', $run)->pluck('sheet_index');
        $days = $this->workbook->days($path, array_fill_keys($completed->all(), true),
            fn (int $total): bool => DB::transaction(fn (): bool => $guard($total), 3));
        foreach ($days as $index => $day) {
            $entry = ['run_id' => $run, 'sheet_index' => $index, 'report_date' => $day['date'],
                'sheet' => Str::limit($day['sheet'], 255, '')];
            $active = DB::transaction(function () use ($day, $entry, $source, $guard): bool {
                if (! $guard()) {
                    return false;
                }
                if (isset($day['error'])) {
                    DB::table('ssz_import_sheets')->insert($entry + ['status' => 'rejected', 'error' => $day['error']]);
                } else {
                    $this->publishDay($entry, $day['read'], $source);
                }

                return true;
            }, 3);
            if (! $active) {
                return;
            }
        }
    }

    public function sheets(int $run): Builder
    {
        return DB::table('ssz_import_sheets')->where('run_id', DB::table('ssz_import_runs')
            ->where('register_import_run_id', $run)->select('id'));
    }

    private function publishDay(array $entry, Closure $read, string $source): void
    {
        $revision = $this->lockRegister();
        $date = $entry['report_date'];
        $journal = DB::table('ssz_import_sheets');
        if (DB::table('ssz_rows')->where('report_date', $date)->where('superseded', false)->exists()
            || $this->published->rows($date, $date)->isNotEmpty()) {
            $journal->insert($entry + ['status' => 'skipped']);

            return;
        }

        try {
            ['rows' => $rows, 'diagnostic' => $diagnostic] = $read();
        } catch (ValidationException $error) {
            $journal->insert($entry + ['status' => 'rejected', 'error' => $error->getMessage()]);

            return;
        }
        $hasValues = collect($rows)->contains(fn (array $row): bool => ! $row['is_total']
            && collect(array_diff_key($row['fields'], self::TEXT_FIELDS))->contains(fn (?string $value): bool => $value !== null));
        if (! $hasValues) {
            $journal->insert($entry + ['status' => 'empty', 'error' => $diagnostic]);

            return;
        }

        DB::table('ssz_rows')->insert(array_map(fn (array $row): array => $this->rowAttributes($row, $date, $entry['sheet'], $source), $rows));
        $revision->increment('revision');
        $journal->insert($entry + ['status' => 'published', 'row_count' => count($rows) - 1, 'register_revision' => $revision->value('revision'),
            'error' => $diagnostic]);
    }

    private function rowAttributes(array $row, string $date, string $sheet, string $source): array
    {
        $id = 'xlsx:'.hash('sha256', $date.'|'.$row['unit']);
        $values = $row['fields'];
        $raw = ['id' => $id, 'date' => $date, 'unit' => $row['label'], 'source' => 'xlsx', 'sheet' => $sheet,
            'row' => $row['line'], 'file' => $source, 'sourcePercent' => null, 'categories' => []];
        foreach (array_keys(self::fields()) as $field) {
            $this->setValue($raw, $field, $values[$field]);
        }

        return ['id' => $id, 'report_date' => $date, 'unit' => $row['label'], 'canonical_unit' => $row['unit'],
            'is_total' => $row['is_total'], 'sheet' => $sheet, 'row_number' => $row['line'], 'plan' => $values['plan'], 'fact' => $values['fact'],
            'source_row' => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'superseded' => false];
    }

    public static function fields(): array
    {
        $fields = ['plan' => 'Общий план', 'fact' => 'Общий факт', 'correction' => 'Корректировка', ...self::TEXT_FIELDS];
        foreach (config('data_entry.ssz_categories') as $key => $label) {
            $fields['plan_'.$key] = 'План · '.$label;
            $fields['fact_'.$key] = 'Факт · '.$label;
        }

        return $fields;
    }

    public function rows(): Builder
    {
        return DB::table('ssz_rows')->where('id', 'like', 'xlsx:%')->where('is_total', false)->where('superseded', false);
    }

    public function correct(string $id, int $revision, string $field, ?string $value, MoonshineUser $user): void
    {
        Validator::validate(['field' => $field], ['field' => ['required', Rule::in(array_keys(self::fields()))]]);
        $rules = isset(self::TEXT_FIELDS[$field]) ? ['nullable', 'string', 'max:5000'] : [
            'nullable', 'numeric', 'decimal:0,4', 'max:999999999999.9999', $field === 'correction' ? 'min:-999999999999.9999' : 'min:0',
        ];
        Validator::validate(['value' => $value], ['value' => $rules], [], ['value' => self::fields()[$field]]);

        DB::transaction(function () use ($id, $revision, $field, $value, $user): void {
            $version = $this->lockRegister();
            $row = $this->rows()->where('id', $id);
            $record = (clone $row)->firstOrFail();
            if ((int) $record->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'Строка изменилась. Проверьте актуальные значения.']);
            }
            $raw = $this->snapshot($record);
            $previous = $this->getValue($raw, $field);
            $numeric = ! isset(self::TEXT_FIELDS[$field]);
            if ($numeric ? $this->decimal($previous) === $this->decimal($value) : $previous === $value) {
                return;
            }
            $this->setValue($raw, $field, $value);
            $row->update(['revision' => $revision + 1, 'plan' => $raw['plan'], 'fact' => $raw['fact'],
                'source_row' => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            DB::table('ssz_row_corrections')->insert(['ssz_row_id' => $id, 'revision' => $revision + 1, 'field' => $field,
                'previous_value' => $previous, 'value' => $value, 'operator_id' => $user->id, 'operator_name' => $user->name, 'published_at' => now()]);
            $version->increment('revision');
        }, 3);
    }

    public function snapshot(object $row): array
    {
        return json_decode($row->source_row, true, flags: JSON_THROW_ON_ERROR);
    }

    public function getValue(array $raw, string $field): ?string
    {
        $category = $this->category($field);
        $value = $category === null ? ($raw[$field === 'correction_reason' ? 'correctionReason' : $field] ?? null)
            : ($raw['categories'][$category['key']][$category['side']] ?? null);

        return $value === null ? null : (string) $value;
    }

    private function setValue(array &$raw, string $field, ?string $value): void
    {
        $category = $this->category($field);
        if ($category === null) {
            $raw[$field === 'correction_reason' ? 'correctionReason' : $field] = $value;

            return;
        }
        $raw['categories'][$category['key']] ??= [$category['label'], null, null];
        $raw['categories'][$category['key']][$category['side']] = $value;
    }

    /** @return ?array{key:int,label:string,side:int} */
    private function category(string $field): ?array
    {
        $categories = config('data_entry.ssz_categories');
        $parts = explode('_', $field, 2);
        if (count($parts) !== 2 || ! isset($categories[$parts[1]]) || ! in_array($parts[0], ['plan', 'fact'], true)) {
            return null;
        }

        return ['key' => array_search($parts[1], array_keys($categories), true), 'label' => $categories[$parts[1]], 'side' => $parts[0] === 'plan' ? 1 : 2];
    }

    private function decimal(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');
        $number = (ltrim($whole, '0') ?: '0').'.'.str_pad($fraction, 4, '0');

        return str_starts_with($value, '-') && $number !== '0.0000' ? '-'.$number : $number;
    }

    private function lockRegister(): Builder
    {
        $query = DB::table('register_input_revisions')->where('dataset', 'ssz');
        (clone $query)->lockForUpdate()->firstOrFail();

        return $query;
    }
}
