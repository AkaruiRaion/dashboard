<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreEmergencyTaskRequest;
use App\Models\DataEntryAssignment;
use App\Models\EmergencyTask;
use App\MoonShine\Pages\DataEntryPage;
use App\Services\DataEntry\DataEntryService;
use App\Services\DataEntry\EmergencyTaskRegister;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmergencyTaskController extends Controller
{
    public function store(StoreEmergencyTaskRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $rows = $data['tasks'] ?? [$data];
        DB::transaction(function () use ($data, $rows, $request): void {
            $user = $request->user();
            $divisionId = $data['scope_division'] ?? $user->division_id ?? $rows[0]['division_id'] ?? null;
            DB::table('divisions')->where('id', $divisionId)->lockForUpdate()->first();
            $assignment = DataEntryAssignment::query()->where('division_id', $divisionId)->where('form_key', 'emergency_updates')
                ->where('is_active', true)->first();
            abort_unless($assignment && $assignment->isEmergencyRegister(), 403);
            $date = $data['report_date'] ?? (! $user->isSuperUser() && config('data_entry.launch_date') ? now('Europe/Moscow')->toDateString() : $rows[0]['issue_date']);
            $report = $assignment->reports()->whereDate('report_date', $date)->first();
            $append = ! isset($data['intent']);
            if ($append && $report?->status === 'draft') {
                throw ValidationException::withMessages(['revision' => 'Откройте черновик перед добавлением заданий.']);
            }
            $previous = $append && $report ? $report->revisions()->first()?->snapshot['registered_tasks'] ?? [] : [];
            $rows = array_map(EmergencyTaskRegister::editorRow(...), [...$previous, ...$rows]);
            app(DataEntryService::class)->save($user, $assignment, [
                'report_date' => $date, 'intent' => $data['intent'] ?? 'completed', 'version' => $append ? ($report?->version ?? 0) : ($data['revision'] ?? 0),
                'rows' => ['tasks' => $rows], 'payload_complete' => 1,
            ]);
        });

        if (isset($data['tasks'])) {
            return redirect(app(DataEntryPage::class)->entryUrl(['division_id' => $data['scope_division'] ?? $rows[0]['division_id'] ?? $request->user()->division_id, 'date' => $data['report_date'] ?? null]).'#emergency-entry')
                ->with('data_entry_success', ($data['intent'] ?? null) === 'draft' ? 'Черновик сохранён.' : 'Форма аварийных заданий сохранена.');
        }

        return redirect(app(DataEntryPage::class)->getUrl().'#emergency-entry')->with('data_entry_success', 'Аварийное задание зарегистрировано.');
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

        return redirect(app(DataEntryPage::class)->getUrl().'#emergency-entry')->with('data_entry_success', 'Подразделение задания сохранено.');
    }
}
