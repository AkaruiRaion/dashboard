<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Models\Division;
use App\Models\EmergencyTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EmergencyQuery
{
    /** @param list<int> $ids */
    private function updates(array $ids, ?string $through = null): Collection
    {
        $current = DB::table('daily_report_versions')->groupBy('daily_report_id')->selectRaw('MAX(id) as id');

        return DB::table('entry_emergency_updates as u')
            ->join('published_report_forms as p', 'p.form_version_id', '=', 'u.form_version_id')
            ->joinSub($current, 'current', 'current.id', '=', 'p.daily_report_version_id')
            ->join('daily_report_versions as v', 'v.id', '=', 'current.id')
            ->join('daily_reports as r', 'r.id', '=', 'v.daily_report_id')->whereIn('u.task_id', $ids)
            ->when($through, fn ($query) => $query->where('r.report_date', '<=', $through))
            ->orderBy('r.report_date')->orderBy('u.position')->orderBy('u.id')
            ->get(['u.*', 'r.report_date', 'v.division_name'])->groupBy('task_id');
    }

    /** @return array{rows:Collection,count:int,days:Collection,recipients:Collection,sources:Collection} */
    public function period(?string $from, ?string $to, ?string $recipient = null, ?string $state = null, ?string $search = null, ?string $day = null): array
    {
        $tasks = EmergencyTask::query()->whereBetween('issue_date', [$from, $to])
            ->when($recipient !== null, fn (Builder $query): Builder => $query->where('recipient', $recipient))
            ->orderByDesc('issue_date')->orderBy('id')->get();
        $updates = $this->updates($tasks->modelKeys());
        $base = $tasks->filter(fn (EmergencyTask $task): bool => $search === null || mb_stripos(implode(' ', [
            $task->number, $task->summary, $task->description, $task->recipient, $task->reason, $task->owner,
            $task->product, $task->part, $task->object, $task->approved_by, $task->lead_name, $task->executor_name, $task->shop_head,
        ]), $search) !== false)->map(fn (EmergencyTask $task): array => $this->summary($task, $updates->get($task->id, collect())))
            ->filter(fn (array $row): bool => $state === null || $row['state'] === $state)
            ->values();
        $rows = $base->filter(fn (array $row): bool => $day === null || $row['issue_date'] === $day)->values();

        return ['rows' => $rows, 'count' => $rows->count(),
            'days' => $base->countBy('issue_date')->sortKeys()->map(fn (int $count, string $date): array => compact('date', 'count'))->values(),
            'recipients' => $rows->countBy('recipient')->sortDesc()->map(fn (int $count, string $name): array => compact('name', 'count'))->values(),
            'sources' => $rows->pluck('source')->unique()->values()];
    }

    private function summary(EmergencyTask $task, Collection $updates): array
    {
        $state = $updates->last(fn (object $u): bool => in_array($u->state, EmergencyTask::STATES, true))?->state ?? $task->initial_state;
        $due = $updates->last(fn (object $u): bool => $u->position_number === null && $u->new_due_date !== null)?->new_due_date ?? $task->due_date;

        return ['id' => $task->id, 'number' => $task->number, 'issue_date' => $task->issue_date, 'recipient' => $task->recipient,
            'summary' => $task->approved_by === null ? $task->summary : str($task->description)->squish()->limit(250)->toString(),
            'owner' => $task->owner, 'reason' => str($task->reason ?? '')->limit(100)->toString(), 'preliminary' => $task->preliminary,
            'object' => $task->product ?? $task->part ?? $task->object, 'positions_count' => count($task->positions ?? []), 'source' => $task->source,
            'state' => $state, 'due_date' => $due, 'due_text' => $task->due_text];
    }

    public function attention(string $from, string $to, bool $preview): Collection
    {
        $tasks = EmergencyTask::query()->where('issue_date', '<=', $to)->orderBy('id')->get();
        $updates = $this->updates($tasks->modelKeys(), $to);
        $rows = collect();
        foreach ($tasks as $task) {
            $item = $this->summary($task, $updates->get($task->id, collect()));
            $closed = $item['state'] === 'Выполнено';
            if ($closed && ($preview || $task->issue_date < $from)) {
                continue;
            }

            $status = match (true) {
                $closed => 'Закрыто',
                $item['due_date'] !== null && $item['due_date'] < $to => 'Просрочено',
                default => 'Открыто',
            };
            $rows->push(['kind' => 'emergency', 'id' => $task->id, 'date' => $task->issue_date,
                'unit' => Division::dashboardName($task->recipient), 'object' => $task->product ?? $task->part ?? $task->object, 'problem' => $item['summary'],
                'owner' => $task->owner, 'source' => $task->source, 'due' => $item['due_date'], 'status' => $status]);
        }

        return $rows;
    }

    public function record(int $id, ?string $through = null): array
    {
        $task = EmergencyTask::query()->when($through, fn (Builder $query) => $query->where('issue_date', '<=', $through))->findOrFail($id);
        $updates = $this->updates([$id], $through)->get($id, collect());

        $fields = Arr::except(config('data_entry.forms.emergency_updates.tables.tasks.fields'), 'task_id');

        return [...Arr::only($task->attributesToArray(), array_keys($fields)), ...$this->summary($task, $updates),
            'reason' => $task->reason, 'labels' => Arr::map($fields, static fn (array $field): string => $field['label']),
            'original_due_date' => $task->due_date, 'positions' => $task->positions ?? [],
            'updates' => $updates->map(fn (object $row): array => collect((array) $row)
                ->except(['id', 'report_id', 'form_version_id', 'task_id', 'position'])->all())];
    }

    public function recipients(): Collection
    {
        return EmergencyTask::query()->distinct()->orderBy('recipient')->pluck('recipient');
    }

    public function choices(int $divisionId, string $date): Collection
    {
        return EmergencyTask::query()->where('division_id', $divisionId)->where('issue_date', '<=', $date)
            ->orderByDesc('issue_date')->orderBy('id')->get(['id', 'number', 'issue_date', 'summary', 'positions']);
    }
}
