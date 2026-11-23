<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryRevision;
use App\Models\Division;
use App\Models\MoonshineUser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyReportPublication
{
    public function __construct(
        private DataEntryService $entry,
        private DataEntryValidator $validator,
        private ReportWindowLock $windows,
    ) {}

    /** @param array<int,string> $reviewed Versions shown on the confirmation form, keyed by assignment. */
    public function publish(MoonshineUser $user, int $divisionId, string $date, array $reviewed): int
    {
        abort_unless($this->entry->canAccessDivision($user, $divisionId), 403);

        return $this->windows->write($divisionId, $date,
            fn (): int => $this->publishReviewed($user, $divisionId, $date, $reviewed));
    }

    private function publishReviewed(MoonshineUser $user, int $divisionId, string $date, array $reviewed): int
    {
        return DB::transaction(function () use ($user, $divisionId, $date, $reviewed): int {
            $division = Division::query()->lockForUpdate()->findOrFail($divisionId);
            $context = $this->entry->context($user, ['division_id' => $divisionId, 'date' => $date]);
            $forms = [];
            foreach ($context['assignments'] as $assignment) {
                $report = $context['reports']->get($assignment->id);
                if (! $report || ($reviewed[$assignment->id] ?? null) !== $report->id.':'.$report->version) {
                    throw ValidationException::withMessages(['forms' => 'Сохраните все назначенные формы и проверьте их актуальные версии.']);
                }
                $forms[] = $this->freezeForm($assignment, $report->revisions()->where('version', $report->version)->firstOrFail(), $date);
            }
            if ($forms === []) {
                throw ValidationException::withMessages(['forms' => 'За этот день нет назначенных форм.']);
            }

            $key = ['division_id' => $divisionId, 'report_date' => $date];
            $dailyId = DB::table('daily_reports')->where($key)->value('id') ?? DB::table('daily_reports')->insertGetId($key);
            $latest = DB::table('daily_report_versions')->where('daily_report_id', $dailyId)->max('id');
            sort($forms, SORT_NUMERIC);
            if ($latest && DB::table('published_report_forms')->where('daily_report_version_id', $latest)
                ->orderBy('form_version_id')->pluck('form_version_id')->map(fn ($id): int => (int) $id)->all() === $forms) {
                return (int) $latest;
            }

            return $this->createVersion($dailyId, $division->name, $forms, $user->id);
        }, 3);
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
        try {
            $data = $this->validator->validate([
                ...$revision->snapshot, 'report_date' => $date, 'version' => $revision->version,
                'intent' => 'completed', 'payload_complete' => 1,
            ], $definition, $assignment->form_key);
            $this->entry->validateBusinessRules($assignment, $data);
        } catch (ValidationException $error) {
            throw ValidationException::withMessages(['forms' => $definition['title'].': '.collect($error->errors())->flatten()->first()]);
        }
        $versions = DB::table('form_versions');
        $existing = (clone $versions)->where('revision_id', $revision->id)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        $id = $versions->insertGetId(['revision_id' => $revision->id, 'assignment_id' => $assignment->id, 'form_key' => $assignment->form_key]);
        if (isset($definition['model'])) {
            DB::table($definition['table'])->insert(['form_version_id' => $id, ...$data['values']]);
        }
        foreach ($definition['tables'] as $key => $table) {
            foreach ($data['rows'][$key] as $position => $row) {
                DB::table($table['table'])->insert([
                    ...Arr::except($row, '_row_id'), 'position' => $position, 'form_version_id' => $id,
                ]);
            }
        }

        return $id;
    }
}
