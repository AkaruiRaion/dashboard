<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\DataEntryReport;
use App\Models\MoonshineUser;
use App\Services\DataEntry\DataEntryFormRenderer;
use App\Services\DataEntry\DataEntryService;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Text;

class ReportJournalPage extends DataEntryPage
{
    public function getTitle(): string
    {
        return 'Журнал и контроль заполнения';
    }

    protected function components(): iterable
    {
        $user = auth()->guard(config('moonshine.auth.guard', 'moonshine'))->user();
        abort_unless($user instanceof MoonshineUser && $user->isSuperUser(), 403);
        $context = app(DataEntryService::class)->context($user, request()->query(), monitoring: true);
        if (! $context['division']) {
            return [Alert::make(type: 'info')->content('Нет подразделений для просмотра.')];
        }
        $messages = [];
        if ($message = session('data_entry_success')) {
            $messages[] = Alert::make(type: 'success')->content(e($message));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $messages[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }
        if (request()->filled('archive')) {
            $validated = request()->validate(['archive' => ['required', 'integer', 'min:1']]);
            $archived = DataEntryReport::query()->with(['assignment.division'])->whereHas('assignment', fn ($query) => $query->whereIn('form_key', array_keys(config('data_entry.forms') + config('data_entry.archived_forms'))))->findOrFail($validated['archive']);
            abort_unless(app(DataEntryService::class)->canAccessDivision($user, (int) $archived->assignment->division_id), 403);
            $messages[] = app(DataEntryFormRenderer::class)->archive($archived);
        }

        return [
            $this->filters($context, $user),
            ...$messages,
            Tabs::make([
                Tab::make('Журнал записей', [$this->journal($context)])->setId('journal')->active(),
                Tab::make('Контроль заполнения', [$this->control($context)])->setId('control'),
            ]),
        ];
    }

    /** @param array<string, mixed> $context */
    private function journal(array $context): Box
    {
        $items = $context['journal']->map(fn (DataEntryReport $report): array => [
            'id' => $report->id,
            'version' => $report->version,
            'report_date' => $report->report_date,
            'date' => $report->report_date->format('d.m.Y'),
            'title' => ($report->assignment->form_key === 'emergency_updates' && ! config('data_entry.emergency_updates_enabled') ? 'Аварийные задания' : app(DataEntryService::class)->definition($report->assignment)['title'])
                .($report->assignment->is_active ? '' : ' (назначение снято)'),
            'division' => $report->assignment->division->name,
            'status' => $this->statusLabel($report->status),
            'updated_at' => $report->updated_at->format('d.m.Y H:i'),
            'user' => $report->updater?->name ?? '—',
            'is_active' => $report->assignment->is_active,
            'can_delete' => ! in_array($report->assignment->form_key, ['quality_positions', 'emergency_updates'], true) || ! $report->has_publication,
            'url' => $this->entryUrl([
                'date' => $report->report_date->format('Y-m-d'),
                'division_id' => $report->assignment->division_id,
                'archive' => $report->id,
            ]),
        ])->all();

        return Box::make('Последние 100 записей подразделения', [
            TableBuilder::make([
                Text::make('Дата', 'date'),
                Text::make('Форма', 'title'),
                Text::make('Подразделение', 'division'),
                Text::make('Статус', 'status')->badge(),
                Text::make('Сохранено', 'updated_at'),
                Text::make('Пользователь', 'user'),
            ], $items)->buttons([
                ActionButton::make('Просмотр', static fn (array $item): string => $item['url']),
                app(DataEntryFormRenderer::class)->deleteButton()->canSee(static fn (array $item): bool => $item['can_delete']),
            ])->searchable(),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function control(array $context): Box
    {
        return Box::make('Заполнение по подразделениям · '.$context['date'], [
            TableBuilder::make([
                Text::make('Подразделение', 'division'),
                Number::make('Всего форм', 'total'),
                Number::make('Не заполнено', 'empty'),
                Number::make('Черновик', 'draft'),
                Number::make('Заполнено', 'completed'),
            ], $context['control'])->searchable(),
        ]);
    }

    /** @param array<string, mixed> $context */
    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'draft' => 'Черновик',
            'completed' => 'Заполнено',
            default => 'Не заполнено',
        };
    }
}
