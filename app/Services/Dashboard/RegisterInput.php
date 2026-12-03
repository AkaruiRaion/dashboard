<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\EmergencyTask;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RegisterInput
{
    public function import(string $dataset, array $rows, bool $replace, string $source): array
    {
        $fields = RegisterWorkbook::fields($dataset);
        $header = $rows[1] ?? null;
        unset($rows[1]);
        if ($header !== array_values($fields) || ! $rows) {
            throw ValidationException::withMessages(['workbook' => 'Заполните хотя бы одну строку и сохраните заголовки шаблона.']);
        }

        return DB::transaction(function () use ($dataset, $rows, $replace, $source, $fields): array {
            $revision = DB::table('register_input_revisions')->where('dataset', $dataset);
            (clone $revision)->lockForUpdate()->firstOrFail();
            $counts = ['added' => 0, 'skipped' => 0, 'replaced' => 0];
            $rules = $this->rules($dataset);
            $knownUnits = [];
            $sszQuery = app(SszQuery::class);
            $unitLabels = $dataset === 'ssz' ? $sszQuery->metadata()['units'] : [];
            $throughVersion = $dataset === 'ssz' ? (int) DB::table('form_versions')->max('id') : 0;
            foreach ($rows as $line => $cells) {
                try {
                    if (array_diff(array_keys($cells), range(0, count($fields) - 1))) {
                        throw ValidationException::withMessages(['workbook' => 'Лишние столбцы.']);
                    }
                    $data = [];
                    foreach (array_keys($fields) as $index => $key) {
                        $text = trim((string) ($cells[$index] ?? ''));
                        $data[$key] = $text === '' ? null : $text;
                    }
                    if ($dataset === 'emergency') {
                        $data['positions'] = EmergencyTask::parsePositions($data['positions_text'] ?? '');
                    }
                    $row = Validator::make($data, $rules, [], $fields)->validate();
                    if ($dataset === 'ssz') {
                        $unit = $sszQuery->unitName($row['unit'], $unitLabels);
                        $date = $row['date'];
                        $knownUnits[$date] ??= array_flip(array_column($sszQuery->period($date, $date)['records'], 'unit'));
                        $exists = isset($knownUnits[$date][$unit]);
                        $status = $exists && ! $replace ? 'skipped' : $this->ssz($row, $unit, $exists, $source, $line, $throughVersion);
                        $knownUnits[$date][$unit] = true;
                    } else {
                        $status = $this->store($dataset, $row, $replace, $source, $line);
                    }
                    $counts[$status]++;
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['workbook' => 'Строка '.$line.'. '.collect($e->errors())->flatten()->first()]);
                }
            }
            if ($counts['added'] || $counts['replaced']) {
                $revision->increment('revision');
            }

            return $counts;
        }, 3);
    }

    private function rules(string $dataset): array
    {
        $text = ['required', 'string', 'max:255', 'not_regex:/^=/'];
        $optional = ['nullable', 'string', 'max:255', 'not_regex:/^=/'];
        $number = ['required', 'integer', 'between:0,4294967295'];
        $date = ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];
        $optionalDate = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];

        $rules = match ($dataset) {
            'ssz' => ['date' => $date, 'unit' => $text, 'plan' => ['nullable', 'required_without:fact', 'numeric', 'decimal:0,4', 'gt:0', 'lt:1000000000000'],
                'fact' => ['nullable', 'required_without:plan', 'numeric', 'decimal:0,4', 'min:0', 'lt:1000000000000'], 'note' => ['nullable', 'string', 'max:5000'], 'correction' => ['nullable', 'numeric', 'decimal:0,4', 'between:-1000000000,1000000000'], 'correction_reason' => ['nullable', 'string', 'max:5000'], 'oun' => ['nullable', 'string', 'max:5000']],
            'equipment' => ['year' => ['required', 'integer', 'between:1900,9998'], 'month' => ['required', 'integer', 'between:1,12'], 'unit' => $text, 'unit_label' => $text,
                'park' => $number, 'plan' => $number, 'fact' => ['nullable', 'integer', 'between:0,4294967295'], 'unplanned' => $number, 'snapshot' => $optionalDate],
            'emergency' => ['number' => ['required', 'string', 'max:100'], 'issue_date' => $date, 'recipient' => $text, 'summary' => $text,
                'description' => ['required', 'string', 'max:20000'], 'owner' => $optional, 'due_date' => $optionalDate, 'source' => ['required', 'string', 'max:5000'],
                'initial_state' => ['required', Rule::in(EmergencyTask::STATES)], 'reason' => ['nullable', 'string', 'max:5000'], 'due_text' => $optional,
                'provided_division' => $optional, 'object' => $optional, 'preliminary' => ['nullable', 'boolean'], 'positions_text' => ['nullable', 'string', 'max:30000'], ...EmergencyTask::positionRules()],
            'map' => ['engine' => $text, 'place' => $text, 'runtime' => ['nullable', 'integer', 'between:0,4294967295'],
                'area' => ['nullable', 'required_with:region', Rule::in(['Россия', 'Другие страны', 'russia', 'foreign'])],
                'region' => ['nullable', 'required_with:area', 'string', 'max:255'], 'city' => $optional, 'address' => $optional, 'operator' => $optional],
        };
        if ($dataset === 'ssz') {
            foreach (array_keys(config('data_entry.ssz_categories')) as $key) {
                foreach (['plan', 'fact'] as $side) {
                    $rules[$side.'_'.$key] = ['nullable', 'numeric', 'decimal:0,4', 'min:0', 'lt:1000000000000'];
                }
            }
        }

        return $rules;
    }

    private function store(string $dataset, array $row, bool $replace, string $source, int $line): string
    {
        [$table,$keys] = match ($dataset) {
            'map' => ['engine_register', ['engine']],
            'emergency' => ['emergency_tasks', ['number', 'issue_date']],
            'equipment' => ['equipment_repair_archive', ['year', 'month', 'unit']],
        };
        $key = Arr::only($row, $keys);
        $query = DB::table($table)->where($key);
        $existing = (clone $query)->lockForUpdate()->first();
        if ($existing && ! $replace) {
            return 'skipped';
        }
        if ($dataset === 'equipment') {
            if ($row['snapshot'] && substr($row['snapshot'], 0, 7) !== sprintf('%04d-%02d', $row['year'], $row['month'])) {
                throw ValidationException::withMessages(['snapshot' => 'Дата среза должна относиться к указанному месяцу.']);
            }
            $row += ['source_key' => $existing->source_key ?? 'input:'.hash('sha256', json_encode($key, JSON_THROW_ON_ERROR)),
                'source_year' => $row['year'], 'source_row' => $line, 'source' => $source];
        } elseif ($dataset === 'map') {
            $row['area'] = match ($row['area']) {
                'Россия' => 'russia','Другие страны' => 'foreign',default => $row['area']
            };
            $row['revision'] = ($existing->revision ?? 0) + 1;
            $row['import_revision'] = $row['revision'];
            $row['import_file'] = $source;
            $row['source_row'] = $line;
        } else {
            unset($row['positions_text']);
            $positions = $row['positions'];
            if ($existing && json_decode($existing->positions ?? '[]', true) != $positions
                && DB::table('entry_emergency_updates')->where('task_id', $existing->id)->whereNotNull('position_number')->exists()) {
                throw ValidationException::withMessages(['positions' => 'К позициям задания привязаны ранее сохранённые сообщения. Состав позиций изменить нельзя.']);
            }
            $row['positions'] = json_encode($positions, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $row['preliminary'] ??= false;
            $row['updated_at'] = now();
            if (! $existing) {
                $row['created_at'] = $row['updated_at'];
            }
        }
        if ($existing) {
            $query->update($row);

            return 'replaced';
        }
        DB::table($table)->insert($row);

        return 'added';
    }

    private function ssz(array $row, string $unit, bool $existing, string $source, int $line, int $throughVersion): string
    {
        $date = $row['date'];

        $categories = [];
        foreach (config('data_entry.ssz_categories') as $key => $label) {
            $categories[] = [$label, $row['plan_'.$key], $row['fact_'.$key]];
        }
        $id = 'xlsx:'.hash('sha256', $date.'|'.$unit);
        $raw = ['id' => $id, 'date' => $date, 'unit' => $unit, 'plan' => $row['plan'], 'fact' => $row['fact'], 'categories' => $categories,
            'throughFormVersion' => $throughVersion, 'note' => $row['note'], 'correctionReason' => $row['correction_reason'], 'correction' => $row['correction'], 'oun' => $row['oun'], 'sheet' => 'ССЗ', 'row' => $line, 'file' => $source];
        DB::table('ssz_rows')->updateOrInsert(['id' => $id], ['report_date' => $date, 'unit' => $unit, 'canonical_unit' => $unit, 'is_total' => false,
            'sheet' => 'ССЗ', 'row_number' => $line, 'plan' => $row['plan'], 'fact' => $row['fact'], 'superseded' => false,
            'source_row' => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

        return $existing ? 'replaced' : 'added';
    }
}
