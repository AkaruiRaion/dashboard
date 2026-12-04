<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryReport;
use App\Models\EmergencyTask;
use App\Models\MoonshineUser;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EmergencyTaskRegister
{
    public static function editorRow(array $row): array
    {
        if (! isset($row['positions_text']) && ! empty($row['positions'])) {
            $row['positions_text'] = implode("\n", array_map(fn (array $position) => implode(' | ', [
                $position['object'] ?? '', $position['qty'] ?? '', $position['unit'] ?? '', $position['due'] ?? '',
            ]), $row['positions']));
        }
        unset($row['positions']);
        $row['preliminary'] = (int) ($row['preliminary'] ?? 0);

        return $row;
    }

    public function snapshot(DataEntryReport $report, MoonshineUser $user, array $rows): array
    {
        $published = $report->revisions()->where('status', 'completed')->first()?->snapshot;
        $previous = $published['registered_tasks'] ?? [];
        $registered = collect($previous)->pluck('task_id')->sort()->values();
        $submitted = collect($rows)->pluck('task_id')->filter()->map(fn ($id) => (int) $id)->sort()->values();
        if ($registered->all() !== $submitted->all()) {
            throw ValidationException::withMessages(['tasks' => 'Зарегистрированные задания должны остаться в форме. Откройте её заново.']);
        }
        foreach ($rows as $index => $row) {
            if (! $user->isSuperUser()) {
                if (isset($row['division_id']) && (int) $row['division_id'] !== $user->division_id) {
                    throw ValidationException::withMessages(["rows.tasks.$index.division_id" => 'Можно регистрировать задания только своего подразделения.']);
                }
                $rows[$index]['division_id'] = $user->division_id;
            }
            if ($report->status === DataEntryReport::STATUS_COMPLETED) {
                $rows[$index]['positions'] = EmergencyTask::parsePositions($row['positions_text'] ?? '');
                Validator::make($rows[$index], EmergencyTask::positionRules())->validate();
                $task = empty($row['task_id']) ? new EmergencyTask : EmergencyTask::query()->lockForUpdate()->findOrFail($row['task_id']);
                $rows[$index]['preliminary'] = (int) ($row['preliminary'] ?? 0);
                try {
                    $task->fill(Arr::only($rows[$index], $task->getFillable()))->save();
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['number' => 'Задание с таким номером и датой уже зарегистрировано.']);
                }
                $rows[$index]['task_id'] = $task->id;
            }
        }

        return ['registered_tasks' => $rows];
    }
}
