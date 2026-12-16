<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\EmergencyTask;
use App\MoonShine\Pages\DataEntryPage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmergencyTaskController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->canRegisterEmergencyTasks(), 403);

        return redirect(app(DataEntryPage::class)->getUrl().'#emergency-entry')
            ->withErrors(['tasks' => 'Задания не сохранены. Используйте назначенную форму «Аварийные задания».']);
    }

    public function map(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()?->isSuperUser(), 403);
        $data = $request->validate(['division_id' => ['nullable', 'integer', 'exists:divisions,id']]);
        DB::transaction(function () use ($id, $data): void {
            $task = EmergencyTask::query()->lockForUpdate()->findOrFail($id);
            if ($task->registration_report_id !== null || $task->approved_by !== null) {
                throw ValidationException::withMessages(['division_id' => 'Измените адресата через исправление записи в журнале.']);
            }
            if ((int) $task->division_id !== (int) ($data['division_id'] ?? null)
                && DB::table('entry_emergency_updates')->where('task_id', $id)->exists()) {
                throw ValidationException::withMessages(['division_id' => 'По заданию уже сохранены сообщения. Смена подразделения недоступна.']);
            }
            $task->update(['division_id' => $data['division_id'] ?? null]);
        });

        return redirect(app(DataEntryPage::class)->getUrl().'#emergency-entry')->with('data_entry_success', 'Подразделение задания сохранено.');
    }
}
