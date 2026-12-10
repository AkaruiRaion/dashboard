<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryRevision;
use App\Models\MoonshineUser;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyReportPublication
{
    public function __construct(
        private DataEntryService $entry,
        private DataEntryValidator $validator,
    ) {}

    /** The caller holds the division lock until the saved revision and its publication commit. */
    public function publishForm(DataEntryAssignment $assignment, DataEntryRevision $revision, string $date, ?MoonshineUser $user = null): void
    {
        $key = ['division_id' => $assignment->division_id, 'report_date' => $date];
        $dailyId = DB::table('daily_reports')->where($key)->value('id') ?? DB::table('daily_reports')->insertGetId($key);
        $forms = $this->currentForms($dailyId);
        $forms->put($assignment->id, $this->freezeForm($assignment, $revision, $date));
        $this->createVersion($dailyId, $assignment->division->name, $forms->values()->all(), $user?->id);
        if ($assignment->form_key === 'attendance_daily') {
            $empty = $revision->snapshot['journal_empty'] ?? false;
            DB::table('daily_reports')->where('id', $dailyId)->whereNotNull('closed_at')
                ->update(['attendance_required' => true, 'closure_status' => $empty ? 'incomplete' : 'completed', 'eligible_forms' => (int) ! $empty]);
        }
    }

    /** @return Collection<int, int> */
    public function currentForms(int $dailyId): Collection
    {
        $latest = DB::table('daily_report_versions')->where('daily_report_id', $dailyId)->max('id');

        return DB::table('published_report_forms as p')->join('form_versions as f', 'f.id', '=', 'p.form_version_id')
            ->where('p.daily_report_version_id', $latest)->pluck('f.id', 'f.assignment_id');
    }

    /** @param list<int> $forms */
    public function createVersion(int $dailyId, string $divisionName, array $forms, ?int $publishedBy): int
    {
        $id = DB::table('daily_report_versions')->insertGetId([
            'daily_report_id' => $dailyId, 'published_by' => $publishedBy,
            'division_name' => $divisionName, 'published_at' => now(),
            'ingress_id' => $publishedBy ? request()->server('DASHBOARD_REQUEST_ID') : null,
        ]);
        if ($forms !== []) {
            DB::table('published_report_forms')->insert(array_map(fn (int $form): array => [
                'daily_report_version_id' => $id, 'form_version_id' => $form,
            ], $forms));
        }

        return $id;
    }

    public function freezeForm(DataEntryAssignment $assignment, DataEntryRevision $revision, string $date): int
    {
        $definition = $this->entry->definition($assignment);
        $versions = DB::table('form_versions');
        $existing = (clone $versions)->where('revision_id', $revision->id)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        if ($revision->snapshot['journal_empty'] ?? false) {
            return $versions->insertGetId(['revision_id' => $revision->id, 'assignment_id' => $assignment->id, 'form_key' => $assignment->form_key]);
        }
        try {
            $data = $this->validator->validate([
                ...$revision->snapshot, 'report_date' => $date, 'version' => $revision->version,
                'intent' => 'completed', 'payload_complete' => 1,
            ], $definition, $assignment->form_key);
            $this->entry->validateBusinessRules($assignment, $data);
        } catch (ValidationException $error) {
            throw ValidationException::withMessages(['forms' => $definition['title'].': '.collect($error->errors())->flatten()->first()]);
        }
        $id = $versions->insertGetId(['revision_id' => $revision->id, 'assignment_id' => $assignment->id, 'form_key' => $assignment->form_key]);
        if (isset($definition['model'])) {
            DB::table($definition['table'])->insert(['form_version_id' => $id, ...$data['values']]);
        }
        foreach ($definition['tables'] as $key => $table) {
            foreach ($data['rows'][$key] as $position => $row) {
                $journalKey = in_array($assignment->form_key, ['fan_daily_fact', 'safety_events'], true)
                    ? ['journal_key' => $revision->snapshot['journal_row_keys'][$key][$position] ?? $row['_row_id'] ?? null] : [];
                DB::table($table['table'])->insert([
                    ...Arr::except($row, '_row_id'), ...$journalKey, 'position' => $position, 'form_version_id' => $id,
                ]);
            }
        }

        return $id;
    }
}
