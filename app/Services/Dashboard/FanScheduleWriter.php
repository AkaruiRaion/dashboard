<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FanScheduleWriter
{
    /** @return array{model:string,planned_date:string,plan:int,fact:?int,actual_date:?string} */
    private function validateRow(array $input): array
    {
        foreach (['planned_date', 'actual_date'] as $field) {
            $value = $input[$field] ?? null;
            if (is_string($value) && preg_match('/^(\d\d)\.(\d\d)\.(\d{4})$/D', trim($value), $date)) {
                $input[$field] = "$date[3]-$date[2]-$date[1]";
            }
        }
        $row = Validator::make($input, [
            'model' => ['required', 'string', 'max:255', 'not_regex:/^=/'],
            'planned_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'plan' => ['required', 'integer', 'between:0,4294967295'],
            'fact' => ['nullable', 'required_with:actual_date', 'integer', 'between:0,4294967295'],
            'actual_date' => [Rule::requiredIf(is_numeric($input['fact'] ?? null) && $input['fact'] > 0), 'nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
        ], [], ['model' => 'Изделие', 'planned_date' => 'Плановая дата', 'plan' => 'План', 'fact' => 'Факт', 'actual_date' => 'Фактическая дата'])->validate();

        return [
            'model' => trim($row['model']), 'planned_date' => $row['planned_date'], 'plan' => (int) $row['plan'],
            'fact' => isset($row['fact']) ? (int) $row['fact'] : null, 'actual_date' => $row['actual_date'] ?? null,
        ];
    }

    /** @return array{added:int,duplicates:int,replaced:int} */
    public function import(array $sheet, bool $replace = false): array
    {
        if (array_shift($sheet) !== FanScheduleWorkbook::HEADERS || ! $sheet) {
            throw ValidationException::withMessages(['workbook' => 'Заполните хотя бы одну строку и сохраните заголовки из шаблона «Вентиляторы».']);
        }
        $months = [];
        foreach ($sheet as $index => $cells) {
            try {
                if (max(array_keys($cells)) >= count(FanScheduleWorkbook::HEADERS)) {
                    throw ValidationException::withMessages(['workbook' => 'Обнаружены лишние столбцы.']);
                }
                $input = [];
                foreach (FanScheduleWorkbook::HEADERS as $col => $name) {
                    $input[$name] = $cells[$col] ?? null;
                }
                $row = $this->validateRow($input);
                $months[substr($row['planned_date'], 0, 7)][] = $row;
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['workbook' => 'Запись '.($index + 1).': '.collect($e->errors())->flatten()->first()]);
            }
        }
        ksort($months);

        return DB::transaction(function () use ($months, $replace): array {
            $added = $duplicates = $replaced = 0;
            foreach ($months as $month => $rows) {
                $this->lockMonth($month);
                $changed = false;
                foreach ($rows as $row) {
                    if ($this->rowQuery($row)->exists()) {
                        if ($replace) {
                            $this->rowQuery($row)->update($row);
                            $replaced++;
                            $changed = true;
                        } else {
                            $duplicates++;
                        }

                        continue;
                    }
                    DB::table('fan_schedule_rows')->insert(['month' => $month, ...$row]);
                    $added++;
                    $changed = true;
                }
                if ($changed) {
                    $this->publish($month);
                }
            }

            return compact('added', 'duplicates', 'replaced');
        }, 3);
    }

    public function save(array $input, ?int $revision): string
    {
        $row = $this->validateRow($input);
        $month = substr($row['planned_date'], 0, 7);
        DB::transaction(function () use ($row, $month, $revision): void {
            $currentRevision = $this->lockMonth($month);
            $query = $this->rowQuery($row);
            if ($revision !== null) {
                if ($currentRevision !== $revision || ! $query->exists()) {
                    throw ValidationException::withMessages(['revision' => 'График изменился. Откройте запись заново.']);
                }
                $query->update($row);
            } else {
                if ($query->exists()) {
                    throw ValidationException::withMessages(['model' => 'Выпуск этого изделия уже запланирован на выбранную дату. Откройте запись для изменения.']);
                }
                DB::table('fan_schedule_rows')->insert(['month' => $month, ...$row]);
            }
            $this->publish($month);
        }, 3);

        return $month;
    }

    private function rowQuery(array $row): Builder
    {
        return DB::table('fan_schedule_rows')->where(['model' => $row['model'], 'planned_date' => $row['planned_date']]);
    }

    private function lockMonth(string $month): int
    {
        $months = DB::table('fan_schedule_months');
        $months->insertOrIgnore(['month' => $month]);

        return (int) $months->where('month', $month)->lockForUpdate()->value('revision');
    }

    private function publish(string $month): void
    {
        DB::table('fan_schedule_months')->where('month', $month)->increment('revision', 1, ['as_of' => now('Europe/Moscow')->toDateString()]);
    }
}
