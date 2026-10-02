<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryAssignment;
use App\Models\DataEntryReport;
use App\Models\Division;
use App\Models\MoonshineUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class DataEntryService
{
    public function __construct(private readonly DataEntryValidator $validator) {}

    public function canAccessDivision(MoonshineUser $user, int $divisionId): bool
    {
        return $divisionId > 0 && ($user->isSuperUser() || (int) $user->division_id === $divisionId);
    }

    public function scopeAssignments(MoonshineUser $user): Builder
    {
        $query = DataEntryAssignment::query()
            ->where('is_active', true)
            ->whereIn('form_key', array_keys(config('data_entry.forms')))
            ->when(! $user->isSuperUser(), fn (Builder $query) => $query->where('division_id', $user->division_id ?? 0));

        foreach (config('data_entry.replacements', []) as $legacy => $replacements) {
            $query->where(function (Builder $builder) use ($legacy, $replacements): void {
                $builder->where('form_key', '!=', $legacy)->orWhereNotExists(function ($replacement) use ($replacements): void {
                    $replacement->selectRaw('1')->from('data_entry_assignments as replacement')
                        ->whereColumn('replacement.division_id', 'data_entry_assignments.division_id')
                        ->where('replacement.is_active', true)->whereIn('replacement.form_key', $replacements);
                });
            });
        }

        return $query;
    }

    public function context(MoonshineUser $user, array $query): array
    {
        $filters = Validator::make($query, [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'division_id' => ['nullable', 'integer', 'min:1'],
            'form' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        $date = $filters['date'] ?? now()->toDateString();
        $divisions = Division::query()
            ->when(! $user->isSuperUser(), fn (Builder $builder) => $builder->whereKey($user->division_id ?? 0))
            ->orderBy('name')->get();
        $divisionId = $filters['division_id'] ?? $user->division_id ?? $divisions->first()?->id;
        if ($divisionId !== null) {
            abort_unless($this->canAccessDivision($user, (int) $divisionId), 403);
        }
        $division = $divisions->firstWhere('id', $divisionId);
        abort_if(isset($filters['division_id']) && ! $division, 404);

        $allAssignments = $this->scopeAssignments($user)->with('division')->get();
        $catalogueOrder = array_flip(array_keys(config('data_entry.forms')));
        $assignments = $allAssignments->where('division_id', $division?->id)
            ->sortBy(fn (DataEntryAssignment $assignment) => $catalogueOrder[$assignment->form_key])->values();
        $approved = app(ApprovedDataEntryService::class);
        $month = CarbonImmutable::parse($date)->startOfMonth()->toDateString();
        $allReports = DataEntryReport::query()->whereIn('assignment_id', $allAssignments->modelKeys())
            ->where(fn (Builder $builder) => $builder->whereDate('report_date', $date)->orWhereDate('report_date', $month))
            ->with(['assignment', 'rows', 'attachments'])->get()->filter(
                fn (DataEntryReport $report): bool => $report->report_date->toDateString() === $approved->periodDate($report->assignment->form_key, $date),
            )->toBase()->keyBy('assignment_id');
        $reports = $allReports->only($assignments->modelKeys());
        $journal = DataEntryReport::query()
            ->whereHas('assignment', fn (Builder $builder) => $builder->where('division_id', $division?->id ?? 0))
            ->with(['assignment.division', 'updater'])->orderByDesc('report_date')->orderByDesc('updated_at')->limit(100)->get();
        $control = $divisions->map(fn (Division $item) => [
            'division' => $item->name,
            ...$this->counts($allAssignments->where('division_id', $item->id), $allReports),
        ])->all();

        return compact('date', 'division', 'divisions', 'assignments', 'reports', 'journal', 'control') + [
            'stats' => $this->counts($assignments, $reports),
        ];
    }

    public function save(MoonshineUser $user, DataEntryAssignment $assignment, array $input): DataEntryReport
    {
        if (app(ApprovedDataEntryService::class)->supports($assignment->form_key)) {
            return app(ApprovedDataEntryService::class)->save($user, $assignment, $input);
        }
        abort_unless($this->canAccessDivision($user, (int) $assignment->division_id) && $assignment->is_active, 403);
        $definition = config("data_entry.forms.{$assignment->form_key}");
        abort_unless(is_array($definition), 404);
        $data = $this->validator->validate($input, $definition, $assignment->form_key);
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($user, $assignment, $data, $definition, &$storedPaths): DataEntryReport {
                $lockedAssignment = DataEntryAssignment::query()->lockForUpdate()->findOrFail($assignment->id);
                abort_unless($lockedAssignment->is_active && $this->canAccessDivision($user, (int) $lockedAssignment->division_id), 403);
                $report = DataEntryReport::query()->where('assignment_id', $assignment->id)
                    ->whereDate('report_date', $data['report_date'])->lockForUpdate()->first();
                if (($report?->version ?? 0) !== (int) $data['version']) {
                    throw ValidationException::withMessages([
                        'version' => 'Отчёт уже изменён другим пользователем. Обновите страницу перед сохранением.',
                    ]);
                }
                if (($report?->attachments()->count() ?? 0) + count($data['attachments'] ?? []) > 10) {
                    throw ValidationException::withMessages(['attachments' => 'В одном отчёте может быть не более 10 файлов.']);
                }

                $report ??= new DataEntryReport(['assignment_id' => $assignment->id, 'created_by' => $user->id]);
                $noEvents = [];
                foreach ($definition['tables'] as $key => $table) {
                    $noEvents[$key] = (bool) ($data['no_events'][$key] ?? false);
                }
                $report->fill([
                    'report_date' => $data['report_date'],
                    'status' => $data['intent'],
                    'values' => $data['values'] ?? [],
                    'no_events' => $noEvents,
                    'note' => array_key_exists('note', $data) ? $data['note'] : $report->note,
                    'version' => (int) $data['version'] + 1,
                    'updated_by' => $user->id,
                    'completed_at' => $data['intent'] === DataEntryReport::STATUS_COMPLETED ? now() : null,
                ])->save();

                $report->rows()->delete();
                $rows = [];
                foreach ($definition['tables'] as $key => $table) {
                    foreach ($data['rows'][$key] ?? [] as $position => $row) {
                        $rows[] = ['table_key' => $key, 'position' => $position, 'data' => $row];
                    }
                }
                $report->rows()->createMany($rows);

                foreach ($data['attachments'] ?? [] as $file) {
                    $path = $file->store("data-entry/{$report->id}", 'local');
                    if ($path === false) {
                        throw ValidationException::withMessages(['attachments' => 'Не удалось сохранить файл. Повторите попытку.']);
                    }
                    $storedPaths[] = $path;
                    $report->attachments()->create([
                        'uploaded_by' => $user->id,
                        'disk' => 'local',
                        'path' => $path,
                        'original_name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
                        'mime_type' => $file->getMimeType(),
                        'size' => $file->getSize(),
                    ]);
                }

                $report->revisions()->create([
                    'version' => $report->version,
                    'status' => $report->status,
                    'user_id' => $user->id,
                    'snapshot' => [
                        'values' => $report->values,
                        'no_events' => $report->no_events,
                        'rows' => $data['rows'] ?? [],
                        'note' => $report->note,
                        'attachments' => $report->attachments()->get(['id', 'original_name', 'size'])->toArray(),
                    ],
                ]);

                return $report;
            });
        } catch (Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('local')->delete($storedPaths);
            }
            throw $exception;
        }
    }

    public function updateAssignments(MoonshineUser $user, array $input): int
    {
        abort_unless($user->isSuperUser(), 403);
        $data = Validator::make($input, [
            'division_id' => ['required', 'integer', Rule::exists('divisions', 'id')],
            'forms' => ['nullable', 'array', 'max:'.count(config('data_entry.forms'))],
            'forms.*' => ['required', 'string', 'distinct', Rule::in(array_keys(config('data_entry.forms')))],
        ])->validate();

        DB::transaction(function () use ($data): void {
            Division::query()->lockForUpdate()->findOrFail($data['division_id']);
            $forms = $data['forms'] ?? [];
            DataEntryAssignment::query()->where('division_id', $data['division_id'])
                ->whereNotIn('form_key', $forms)->update(['is_active' => false]);
            foreach ($forms as $formKey) {
                DataEntryAssignment::query()->updateOrCreate([
                    'division_id' => $data['division_id'], 'form_key' => $formKey,
                ], ['is_active' => true]);
            }
        });

        return (int) $data['division_id'];
    }

    private function counts(Collection $assignments, Collection $reports): array
    {
        $selectedReports = $reports->only($assignments->pluck('id')->all());

        return [
            'total' => $assignments->count(),
            'empty' => $assignments->count() - $selectedReports->count(),
            'draft' => $selectedReports->where('status', DataEntryReport::STATUS_DRAFT)->count(),
            'completed' => $selectedReports->where('status', DataEntryReport::STATUS_COMPLETED)->count(),
        ];
    }
}
