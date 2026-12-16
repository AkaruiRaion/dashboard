<?php

declare(strict_types=1);

namespace App\Services\DataEntry;

use App\Models\DataEntryRevision;
use App\Services\Dashboard\SafetyQuery;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\RecordNotFoundException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class FormJournalRecords
{
    public const array TABLES = [
        'attendance_daily' => 'entry_attendance',
        'safety_events' => 'entry_safety_events',
        'fan_daily_fact' => 'entry_fan_facts',
    ];

    public const array SOURCES = [
        'published' => 'Опубликованная форма', 'manual' => 'Ручной ввод', 'excel' => 'Excel',
        'archive' => 'Архив', 'baseline' => 'Исходный факт графика', 'external' => 'Внешний источник',
        'unknown' => 'Источник не указан',
    ];

    public static function assertKind(string $form, string $kind): void
    {
        $allowed = match ($form) {
            'attendance_daily' => ['published', 'standalone', 'archive'],
            'fan_daily_fact', 'safety_events' => ['published', 'standalone'],
            'emergency_updates' => ['task'],
            default => [],
        };
        abort_unless(in_array($kind, $allowed, true), 404);
    }

    public function filters(array $query): array
    {
        return array_filter(Validator::make($query, [
            'q' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...filled($query['from'] ?? null) ? ['after_or_equal:from'] : []],
            'unit' => ['nullable', 'integer', 'min:1'],
            'source' => ['nullable', Rule::in(array_keys(self::SOURCES))],
            'records_page' => ['nullable', 'integer', 'min:1'],
        ])->validate(), static fn ($value): bool => $value !== null && $value !== '');
    }

    public function paginate(string $form, array $filters): Paginator
    {
        $query = match ($form) {
            'attendance_daily' => $this->attendance(),
            'safety_events' => $this->safety(),
            'fan_daily_fact' => $this->fans(),
            'emergency_updates' => $this->emergency(),
        };

        return DB::query()->fromSub($query, 'records')
            ->when(isset($filters['q']), fn (Builder $q) => $q->where(function (Builder $q) use ($filters, $form): void {
                $search = '%'.$filters['q'].'%';
                $q->whereLike('subject', $search)->orWhereLike('description', $search)
                    ->orWhereLike('division_name', $search)->orWhereLike('record_date', $search)
                    ->orWhere(fn (Builder $q) => $q->where('kind', 'baseline')->whereLike('record_id', $search));
                if ($form === 'emergency_updates') {
                    foreach (['reason', 'owner', 'product', 'part', 'executor_name', 'approved_by', 'lead_name', 'shop_head', 'recipient', 'summary', 'author_name', 'entry_division'] as $column) {
                        $q->orWhereLike($column, $search);
                    }
                }
            }))
            ->when($filters['from'] ?? null, fn (Builder $q, string $date) => $q->where('record_date', '>=', $date))
            ->when($filters['to'] ?? null, fn (Builder $q, string $date) => $q->where('record_date', '<=', $date))
            ->when($filters['unit'] ?? null, fn (Builder $q, $unit) => $q->where('division_id', (int) $unit))
            ->when($filters['source'] ?? null, fn (Builder $q, string $source) => $q->where('source_code', $source))
            ->orderByDesc('record_date')->orderBy('kind')->orderByDesc('record_id')
            ->simplePaginate(30, ['*'], 'records_page')->appends(['tab' => 'records', ...$filters]);
    }

    public function published(string $form): Builder
    {
        $latest = DB::table('daily_report_versions')->selectRaw('MAX(id) as id')->groupBy('daily_report_id');

        return DB::table(self::TABLES[$form].' as e')
            ->join('form_versions as f', 'f.id', '=', 'e.form_version_id')->where('f.form_key', $form)
            ->join('published_report_forms as p', 'p.form_version_id', '=', 'f.id')
            ->joinSub($latest, 'current_version', 'current_version.id', '=', 'p.daily_report_version_id')
            ->join('daily_report_versions as v', 'v.id', '=', 'current_version.id')
            ->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id')
            ->join('data_entry_revisions as revision', 'revision.id', '=', 'f.revision_id')
            ->join('data_entry_reports as report', 'report.id', '=', 'revision.report_id');
    }

    public function standalone(string $form): Builder
    {
        return DB::table(self::TABLES[$form].' as e')->whereNull(['e.report_id', 'e.form_version_id', 'e.deleted_at']);
    }

    public function record(string $form, string $kind, string $id): object
    {
        if ($form === 'safety_events' && ! app(SafetyQuery::class)->activeEvents()->where('id', $id)->exists()) {
            throw new RecordNotFoundException;
        }
        $record = match ($kind) {
            'published' => $this->published($form)->where('e.id', $id)->firstOrFail([
                'e.*', 'r.report_date', 'r.division_id', 'v.division_name',
                'report.id as owner_report_id', 'report.version as report_version', 'revision.id as revision_id',
            ]),
            'standalone' => $this->standalone($form)->where('e.id', $id)->firstOrFail(),
            'archive' => DB::table('attendance_history_facts as e')
                ->join('attendance_history_meetings as m', 'm.id', '=', 'e.meeting_id')
                ->whereNull('e.deleted_at')->where('e.id', $id)->firstOrFail(['e.*', 'm.date as report_date']),
            'task' => $this->task()->where('e.id', $id)->firstOrFail(),
        };

        return $record;
    }

    public function task(): Builder
    {
        return DB::table('emergency_tasks as e')->whereNull('e.deleted_at')->select('e.*')
            ->selectSub(DB::table('entry_emergency_updates as u')->whereColumn('u.task_id', 'e.id')->selectRaw('COUNT(*)'), 'updates_count');
    }

    public function recordKey(string $form, string $kind, object $record): string
    {
        if ($kind !== 'published') {
            return $kind.':'.$record->id;
        }
        $row = $form === 'attendance_daily' ? 'attendance' : ($record->journal_key ?? $this->snapshotRow($form, $record)['_row_id'] ?? '-'.$record->id);

        return 'report:'.$record->owner_report_id.':'.$row;
    }

    public function snapshotRow(string $form, object $record): array
    {
        $snapshot = DataEntryRevision::query()->findOrFail($record->revision_id)->snapshot;
        $table = $form === 'safety_events' ? 'events' : 'releases';

        return $snapshot['rows'][$table][$record->position] ?? [];
    }

    public function token(object $record): string
    {
        return hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
    }

    public function archiveDivision(object $record): ?string
    {
        $report = json_decode($record->report, true, flags: JSON_THROW_ON_ERROR);

        return ($report['unit_normalized'] ?? null) ?: ($report['speaker_role_normalized'] ?? null)
            ?: ($report['unit_raw'] ?? null) ?: ($report['speaker_role_raw'] ?? null);
    }

    private function attendance(): Builder
    {
        $published = $this->published('attendance_daily')->selectRaw(
            "'published' as kind, e.id as record_id, r.report_date as record_date, r.division_id, v.division_name,
            'published' as source_code, NULL as source_label, e.plan as subject, e.actual as description"
        );
        $standalone = $this->standalone('attendance_daily')->leftJoin('divisions as d', 'd.id', '=', 'e.division_id')->selectRaw(
            "'standalone', e.id, e.report_date, e.division_id, d.name,
            CASE WHEN NULLIF(e.source_label, '') IS NULL THEN 'unknown' ELSE 'external' END, e.source_label, e.plan, e.actual"
        );
        $division = $this->jsonCoalesce('e.report', ['unit_normalized', 'speaker_role_normalized', 'unit_raw', 'speaker_role_raw']);
        $source = $this->jsonCoalesce('e.fact', ['source_file']);
        $plan = $this->jsonCoalesce('e.fact', ['plan']);
        $actual = $this->jsonCoalesce('e.fact', ['fact']);
        $archive = DB::table('attendance_history_facts as e')->join('attendance_history_meetings as m', 'm.id', '=', 'e.meeting_id')
            ->leftJoin('divisions as d', fn ($join) => $join->whereRaw("d.name = $division"))
            ->whereNull('e.deleted_at')->whereNotNull('e.fact->plan')->whereNotNull('e.fact->fact')->selectRaw(
                "'archive', e.id, m.date, d.id, $division,
                CASE WHEN $source IS NULL THEN 'unknown' ELSE 'archive' END, $source, $plan, $actual"
            );

        return $published->unionAll($standalone)->unionAll($archive);
    }

    private function safety(): Builder
    {
        return DB::query()->fromSub(app(SafetyQuery::class)->activeEvents(), 'e')->selectRaw(
            "CASE WHEN e.form_version_id IS NULL THEN 'standalone' ELSE 'published' END as kind,
            e.id as record_id, e.event_date as record_date, e.division_id, e.division_name,
            CASE WHEN e.form_version_id IS NOT NULL THEN 'published'
                WHEN NULLIF(e.historical_source, '') IS NOT NULL THEN 'archive'
                WHEN NULLIF(e.source_label, '') IS NOT NULL THEN 'external' ELSE 'unknown' END as source_code,
            e.source_label, e.event_number as subject, e.description"
        );
    }

    private function fans(): Builder
    {
        $published = $this->published('fan_daily_fact')->selectRaw(
            "'published' as kind, e.id as record_id, r.report_date as record_date, r.division_id, v.division_name,
            'published' as source_code, NULL as source_label, e.release_key as subject, e.quantity as description"
        );
        $standalone = $this->standalone('fan_daily_fact')->leftJoin('divisions as d', 'd.id', '=', 'e.division_id')->selectRaw(
            "'standalone', e.id, e.report_date, e.division_id, d.name,
            CASE WHEN NULLIF(e.source_label, '') IS NULL THEN 'unknown' ELSE 'external' END, e.source_label, e.release_key, e.quantity"
        );
        $baseline = DB::table('fan_schedule_rows')->whereNull('baseline_excluded_at')->where(function (Builder $query): void {
            $query->where('fact', '>', 0)->orWhereNotNull('actual_date');
        })->selectRaw("'baseline', planned_date, COALESCE(actual_date, planned_date), NULL, NULL, 'baseline', NULL, model, fact");

        return $published->unionAll($standalone)->unionAll($baseline);
    }

    private function emergency(): Builder
    {
        return DB::table('emergency_tasks as e')->whereNull('e.deleted_at')
            ->leftJoin('data_entry_reports as report', 'report.id', '=', 'e.registration_report_id')
            ->leftJoin('data_entry_assignments as a', 'a.id', '=', 'report.assignment_id')
            ->leftJoin('divisions as entry', 'entry.id', '=', 'a.division_id')
            ->leftJoin('moonshine_users as author', 'author.id', '=', 'e.author_id')
            ->leftJoin('divisions as d', 'd.id', '=', 'e.division_id')->selectRaw(
                "'task' as kind, e.id as record_id, e.issue_date as record_date, e.division_id,
                COALESCE(d.name, e.recipient) as division_name,
                CASE WHEN e.registration_report_id IS NOT NULL THEN 'manual' WHEN e.import_file IS NOT NULL THEN 'excel'
                    WHEN e.source_key IS NOT NULL THEN 'archive' WHEN NULLIF(e.source, '') IS NOT NULL THEN 'external' ELSE 'unknown' END as source_code,
                COALESCE(e.import_file, NULLIF(e.source, '')) as source_label, e.number as subject, e.description,
                e.reason, e.owner, e.product, e.part, e.executor_name, e.approved_by, e.lead_name, e.shop_head, e.recipient, e.summary,
                author.name as author_name, entry.name as entry_division, report.status as report_status"
            );
    }

    /** @param list<string> $keys */
    private function jsonCoalesce(string $column, array $keys): string
    {
        $selectors = array_map(fn (string $key): string => 'NULLIF(NULLIF('.DB::connection()->getQueryGrammar()->wrap($column.'->'.$key).", 'null'), '')", $keys);

        return count($selectors) === 1 ? $selectors[0] : 'COALESCE('.implode(', ', $selectors).')';
    }
}
