<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmergencyTaskRequest;
use App\Models\EmergencyTask;
use App\MoonShine\Pages\EmergencyTasksPage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmergencyTaskController extends Controller
{
    public function store(StoreEmergencyTaskRequest $request): RedirectResponse
    {
        $data = $request->safe()->except('positions_text');
        if (! $request->user()->isSuperUser()) {
            $data['division_id'] = $request->user()->division_id;
        }
        try {
            EmergencyTask::query()->create($data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['number' => 'Задание с таким номером и датой уже зарегистрировано.']);
        }

        return redirect(app(EmergencyTasksPage::class)->getUrl())->with('emergency_status', 'Аварийное задание зарегистрировано.');
    }

    public function map(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()?->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['nullable', 'integer', 'exists:divisions,id']]);
        DB::transaction(function () use ($id, $data): void {
            $task = EmergencyTask::query()->lockForUpdate()->findOrFail($id);
            if ((int) $task->division_id !== (int) ($data['division_id'] ?? null)
                && DB::table('entry_emergency_updates')->where('task_id', $id)->exists()) {
                throw ValidationException::withMessages(['division_id' => 'По заданию уже сохранены сообщения. Смена подразделения недоступна.']);
            }
            $task->update(['division_id' => $data['division_id'] ?? null]);
        });

        return redirect(app(EmergencyTasksPage::class)->getUrl())->with('emergency_status', 'Подразделение задания сохранено.');
    }
}
