<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use App\Services\Dashboard\SafetyQuery;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FormJournalCorrections
{
    public function __construct(
        private FormJournalRecords $records,
        private FormJournalHistory $history,
        private DataEntryService $entry,
    ) {}

    public function fields(string $form, string $kind): array
    {
        $definition = config('data_entry.forms.'.$form);
        $fields = match ($form) {
            'attendance_daily' => $definition['fields'],
            'safety_events' => $definition['tables']['events']['fields'],
            'fan_daily_fact' => $definition['tables']['releases']['fields'],
            'emergency_updates' => Arr::except($definition['tables']['tasks']['fields'], 'task_id'),
        };
        if ($kind === 'archive') {
            $fields = Arr::except($fields, 'comment');
        }
        if ($kind === 'standalone' && $form === 'safety_events') {
            $fields['historical_division_id'] = ['label' => 'Подразделение', 'type' => 'division', 'required' => false];
        }
        if ($kind === 'standalone' && $form !== 'safety_events') {
            $fields = [
                'report_date' => ['label' => 'Отчётная дата', 'type' => 'date', 'required' => true],
                'division_id' => ['label' => 'Подразделение', 'type' => 'division', 'required' => $form === 'attendance_daily'],
                'source_label' => ['label' => 'Источник', 'type' => 'text', 'required' => false],
                ...$fields,
            ];
        }
        if ($kind === 'standalone' && $form === 'safety_events') {
            foreach (array_diff(array_keys($fields), ['event_number', 'event_date']) as $field) {
                $fields[$field]['required'] = false;
            }
        }
        if (in_array($kind, ['archive', 'standalone'], true) && $form === 'attendance_daily') {
            $fields['unexcused']['required'] = false;
        }

        return $fields;
    }

    public function values(string $kind, object $record): array
    {
        if ($kind === 'task') {
            return EmergencyTaskRegister::editorRow((array) $record);
        }
        if ($kind !== 'archive') {
            return (array) $record;
        }
        $fact = json_decode($record->fact, true, flags: JSON_THROW_ON_ERROR);

        return ['plan' => $fact['plan'] ?? null, 'actual' => $fact['fact'] ?? null,
            'unexcused' => $fact['absent_without_valid_reason'] ?? null];
    }

    public function correct(string $form, string $kind, string $id, string $token, MoonshineUser $user, ?array $input): void
    {
        abort_unless($user->isSuperUser(), 403);
        try {
            $initial = $this->records->record($form, $kind, $id);
        } catch (RecordNotFoundException) {
            $this->conflict();
        }
        $registrationDivision = $kind === 'task' && $initial->registration_report_id !== null
            ? DataEntryReport::query()->with('assignment')->findOrFail($initial->registration_report_id)->assignment->division_id : null;

        DB::transaction(function () use ($form, $kind, $id, $token, $user, $input, $initial, $registrationDivision): void {
            $report = null;
            if ($kind === 'published') {
                Division::query()->lockForUpdate()->findOrFail($initial->division_id);
                $report = DataEntryReport::query()->lockForUpdate()->findOrFail($initial->owner_report_id);
                if ($report->version !== (int) $initial->report_version) {
                    $this->conflict();
                }
                try {
                    $record = $this->records->record($form, $kind, $id);
                } catch (RecordNotFoundException) {
                    $this->conflict();
                }
            } elseif ($kind === 'task') {
                app(EmergencyTaskRegister::class)->lockImports();
                if ($registrationDivision !== null) {
                    Division::query()->lockForUpdate()->findOrFail($registrationDivision);
                    $report = DataEntryReport::query()->lockForUpdate()->findOrFail($initial->registration_report_id);
                }
                $record = $this->records->task()->where('e.id', $id)->lockForUpdate()->first();
            } elseif ($kind === 'archive') {
                $row = DB::table('attendance_history_facts')->whereNull('deleted_at')->lockForUpdate()->find($id);
                $record = $row === null ? null : (object) [...(array) $row, 'report_date' => $initial->report_date];
            } else {
                $record = $this->records->standalone($form)->lockForUpdate()->find($id, ['e.*']);
            }
            if ($record === null || ! hash_equals($this->records->token($record), $token)) {
                $this->conflict();
            }

            if ($kind === 'task' && isset($input['positions_text'])) {
                throw ValidationException::withMessages(['positions_text' => 'Архивные позиции задания защищены от изменений.']);
            }
            $fields = $this->fields($form, $kind);
            $before = Arr::only($this->values($kind, $record), array_keys($fields));
            $changes = $input === null ? null : array_replace($before, Arr::only($input, array_keys($fields)));
            $key = $this->records->recordKey($form, $kind, $record);
            if ($form === 'safety_events' && ($changes === null
                || mb_strtolower($changes['event_number'] ?? '') !== mb_strtolower($record->event_number)
                || ($kind === 'standalone' && (int) ($changes['historical_division_id'] ?? 0) !== (int) $record->historical_division_id))) {
                app(SafetyQuery::class)->excludeEarlierCopies($record->id);
            }
            $after = match ($kind) {
                'published' => $this->entry->correctPublished($form, $record, $report, $user, $changes),
                'task' => app(EmergencyTaskRegister::class)->correct($record, $report, $user, $changes),
                default => $this->correctStandalone($form, $kind, $record, $fields, $changes),
            };
            $context = array_filter(Arr::only((array) $record, ['report_date', 'division_id', 'division_name', 'historical_division']),
                static fn ($value): bool => $value !== null);
            if ($kind === 'archive') {
                $context['division_name'] = $this->records->archiveDivision($record);
            }
            $this->history->record($form, $key, $user, $before + $context, $after === null ? null : $after + $context);
        }, attempts: 3);
    }

    private function correctStandalone(string $form, string $kind, object $record, array $fields, ?array $changes): ?array
    {
        $table = $kind === 'archive' ? 'attendance_history_facts' : FormJournalRecords::TABLES[$form];
        $query = DB::table($table)->where('id', $record->id);
        if ($changes === null) {
            $query->increment('journal_revision', 1, ['deleted_at' => now()]);

            return null;
        }

        $date = Validator::make($changes, ['report_date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01']])
            ->validate()['report_date'] ?? $record->report_date ?? $record->event_date;
        if ($form === 'attendance_daily') {
            $attendance = Arr::only($fields, ['plan', 'actual', 'unexcused', 'comment']);
            $validated = $this->entry->validateCorrection($form, ['fields' => Arr::except($fields, ['report_date']), 'tables' => []],
                ['values' => Arr::except($changes, ['report_date'])], $date)['values'];
            if ($kind === 'archive') {
                $fact = json_decode($record->fact, true, flags: JSON_THROW_ON_ERROR);
                $query->increment('journal_revision', 1, ['fact' => json_encode(array_replace($fact, [
                    'plan' => (int) $validated['plan'], 'fact' => (int) $validated['actual'],
                    'absent' => $validated['absent'], 'absent_without_valid_reason' => $validated['unexcused'] ?? null,
                ]), JSON_THROW_ON_ERROR)]);

                return Arr::only($validated, array_keys($attendance));
            }
            $validated['report_date'] = $date;
        } else {
            $validated = $this->entry->validateCorrection($form,
                ['fields' => Arr::except($fields, 'report_date'), 'tables' => []],
                ['values' => Arr::except($changes, 'report_date')], $date)['values'];
            if ($form === 'fan_daily_fact') {
                $this->entry->validateBusinessRules(new DataEntryAssignment(['form_key' => $form]), [
                    'intent' => 'completed', 'report_date' => $date, 'rows' => ['releases' => [$validated]],
                ]);
                $validated['report_date'] = $date;
            }
            if ($form === 'safety_events' && array_key_exists('historical_division_id', $validated)
                && (int) $validated['historical_division_id'] !== (int) $record->historical_division_id) {
                $validated['historical_division'] = Division::query()->find($validated['historical_division_id'])?->name;
            }
        }
        $query->increment('journal_revision', 1, $validated);

        return $validated;
    }

    private function conflict(): never
    {
        throw ValidationException::withMessages(['version' => 'Запись уже изменилась или была удалена. Откройте актуальный список.']);
    }
}
