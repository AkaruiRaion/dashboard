<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry\Pages;

use App\Models\DataEntryReport;
use App\Models\Division;
use App\MoonShine\Fields\ModalRows;
use App\MoonShine\Pages\FanSchedulePage;
use App\MoonShine\Pages\ReportJournalPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\Services\DataEntry\DataEntryFormRenderer;
use App\Services\DataEntry\FormJournalCorrections;
use App\Services\DataEntry\FormJournalHistory;
use App\Services\DataEntry\FormJournalRecords;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use MoonShine\Crud\Components\Fragment;
use MoonShine\Crud\TypeCasts\PaginatorCaster;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Collapse;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Column;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Layout\Grid;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Text;

class FormJournalRecordsView
{
    public function __construct(
        private FormJournalRecords $records,
        private FormJournalCorrections $corrections,
        private FormJournalHistory $history,
    ) {}

    public function components(DataEntryReportResource $resource): array
    {
        $form = $resource::FORM_KEY;
        $filters = $this->records->filters(request()->query());
        $query = request()->validate([
            'kind' => ['nullable', 'required_with:record', Rule::in(['published', 'standalone', 'archive', 'task'])],
            'record' => ['nullable', 'required_with:kind', 'string', 'max:255'],
            'action' => ['nullable', Rule::in(['show', 'edit', 'delete', 'history'])],
            'history_key' => ['nullable', 'string', 'max:280'],
        ]);
        $params = ['tab' => 'records', ...$filters];
        $pageUrl = $resource->getIndexPageUrl($params);
        $messages = $this->messages();
        if (isset($query['record'])) {
            FormJournalRecords::assertKind($form, $query['kind']);

            $action = $query['action'] ?? 'edit';
            $url = fn (string $target): string => $resource->getIndexPageUrl([
                ...$params, 'kind' => $query['kind'], 'record' => $query['record'], 'action' => $target,
            ]);

            return [...$messages, $this->recordNavigation($pageUrl, $url, $action),
                ...$this->detail($form, $query['kind'], $query['record'], $action, $params, $url('edit'))];
        }
        if (isset($query['history_key'])) {
            return [...$messages, ActionButton::make('К списку записей', $pageUrl),
                $this->renderHistory($form, $query['history_key'])];
        }

        $rows = $this->records->paginate($form, $filters);
        $url = function (array $row, string $action) use ($resource, $params): string {
            if ($row['kind'] === 'baseline') {
                return app(FanSchedulePage::class)->baselineUrl($row['record_id'], $row['subject'], $action, $params);
            }

            return $resource->getIndexPageUrl([...$params, 'kind' => $row['kind'], 'record' => $row['record_id'], 'action' => $action]);
        };
        $table = $this->paginatedTable($rows, $this->columns($form))->buttons($this->recordActions($url));
        $removed = $this->removedRecords($form, $resource, $params);

        return [
            ...$messages, $this->filterForm($resource, $filters),
            Box::make([$rows->isEmpty() ? Alert::make(type: 'info')->content('По выбранным условиям записи не найдены.') : $table]),
            ...($removed === null ? [] : [$removed]),
        ];
    }

    public function paginatedTable(Paginator $rows, array $columns): TableBuilder
    {
        $items = $rows->getCollection()->map(fn (object $row): array => (array) $row);

        return TableBuilder::make($columns, (new PaginatorCaster($rows->toArray(), $items, $rows->getPageName()))->cast())
            ->name('form-journal-'.$rows->getPageName());
    }

    public function recordActions(callable $url): array
    {
        return [
            $this->rowButton('Просмотр', 'eye', fn (array $row): string => url()->query($url($row, 'show'), ['_fragment-load' => 'journal-record']))
                ->async()->inModal(title: 'Просмотр записи'),
            $this->rowButton('Исправить', 'pencil-square', fn (array $row): string => $url($row, 'edit')),
            $this->rowButton('История', 'clock', fn (array $row): string => $url($row, 'history')),
            $this->rowButton('Удалить', 'trash', fn (array $row): string => url()->query($url($row, 'delete'), ['_fragment-load' => 'journal-record']))
                ->error()->async()->inModal(title: 'Удаление записи'),
        ];
    }

    private function rowButton(string $label, string $icon, callable $url): ActionButton
    {
        return ActionButton::make('', $url)->icon($icon)->square()->showInLine()
            ->customAttributes(['title' => $label, 'aria-label' => $label]);
    }

    public function recordNavigation(string $back, callable $url, string $action): Flex
    {
        $buttons = [ActionButton::make('К списку записей', $back)->icon('arrow-left')];
        foreach (['show' => 'Просмотр', 'edit' => 'Исправить', 'history' => 'История'] as $target => $label) {
            if ($action !== $target) {
                $buttons[] = ActionButton::make($label, $url($target));
            }
        }

        return Flex::make($buttons)->justifyAlign('start')->wrap();
    }

    public function recordPanel(string $title, array $components, ?string $editUrl = null): Fragment
    {
        if ($editUrl !== null && request()->query('_fragment-load') === 'journal-record') {
            $components[] = ActionButton::make('Исправить', $editUrl)->icon('pencil-square')->primary();
        }

        return Fragment::make([Box::make($title, $components)])->name('journal-record');
    }

    public function filterForm(DataEntryReportResource $resource, array $filters, array $sources = FormJournalRecords::SOURCES, ?string $number = null): Box
    {
        $filters['q'] ??= $number;
        $form = FormBuilder::make($resource->getIndexPageUrl(), FormMethod::GET)->name('form-journal-filters')->fields([
            Hidden::make('tab')->setValue('records'),
            Grid::make([
                Column::make([Text::make('Поиск', 'q')->placeholder('По полям записи')], 12),
                Column::make([Date::make('Период с', 'from')], 3, 6),
                Column::make([Date::make('Период по', 'to')], 3, 6),
                Column::make([Select::make('Подразделение', 'unit')->options(Division::query()->orderBy('name')->pluck('name', 'id')->all())->nullable()->searchable()], 3),
                Column::make([Select::make('Источник', 'source')->options($sources)->nullable()->native()], 3),
            ]),
        ])->fill($filters)->submit('Применить фильтры');

        return Box::make('Фильтры записей', [
            $form,
            ...(array_filter($filters) ? [ActionButton::make('Сбросить фильтры', $resource->getIndexPageUrl(['tab' => 'records']))] : []),
        ]);
    }

    private function columns(string $form): array
    {
        $date = Text::make(match ($form) {
            'safety_events' => 'Дата происшествия',
            default => 'Отчётная дата',
        }, 'record_date');
        if ($form === 'emergency_updates') {
            return [Date::make('Дата', 'record_date')->format('d.m.Y'), Text::make('№ АЗ', 'subject'),
                Text::make('Цеху/Отделу', 'division_name'),
                Text::make('Задание', 'description', fn (array $row): string => str($row['description'])->limit(100)->toString()),
                Text::make('Автор', 'author_name'), Text::make('Ввод', 'entry_division'),
                Text::make('Статус', 'report_status', fn (array $row): string => $row['report_status'] === 'draft' ? 'Опубликовано · есть черновик' : 'Опубликовано'),
                Text::make('Источник', 'source_label', fn (array $row): string => str($row['source_label'] ?? '—')->limit(60)->toString())];
        }
        $subject = match ($form) {
            'attendance_daily' => [Number::make('План', 'subject'), Number::make('Факт', 'description')],
            'fan_daily_fact' => [
                Text::make('Плановая дата', formatted: fn (array $row): string => $row['kind'] === 'baseline' ? $row['record_id'] : explode(' | ', $row['subject'], 2)[0]),
                Text::make('Изделие', 'subject', fn (array $row): string => $row['kind'] === 'baseline' ? $row['subject'] : (explode(' | ', $row['subject'], 2)[1] ?? '—')),
                Number::make('Количество, шт.', 'description'),
            ],
            default => [Text::make('Номер', 'subject'), Text::make($form === 'safety_events' ? 'Обстоятельства' : 'Поручение', 'description',
                fn (array $row): string => str($row['description'] ?? '')->limit(100)->toString())],
        };

        return [$date, Text::make('Подразделение', 'division_name'), ...$subject,
            Text::make('Источник', 'source_code', fn (array $row): string => FormJournalRecords::SOURCES[$row['source_code']]
                .(filled($row['source_label']) ? ' · '.$row['source_label'] : ''))];
    }

    private function detail(string $form, string $kind, string $id, string $action, array $params, string $editUrl): array
    {
        $record = $this->records->record($form, $kind, $id);
        $key = $this->records->recordKey($form, $kind, $record);
        if ($action === 'history') {
            $reportId = $record->owner_report_id ?? $record->registration_report_id ?? null;
            $publication = $reportId ? DataEntryReport::query()->findOrFail($reportId) : null;

            return [$this->renderHistory($form, $key, $publication)];
        }
        $version = $action === 'edit' ? old('version', $this->records->token($record)) : $this->records->token($record);
        $fields = $this->corrections->fields($form, $kind);
        $values = Arr::only($this->corrections->values($kind, $record), array_keys($fields));
        $routes = compact('form', 'kind') + ['record' => $id] + Arr::except($params, 'tab');
        $summary = array_filter(Arr::only($values, ['number', 'event_number', 'event_date', 'issue_date', 'report_date', 'release_key', 'quantity', 'plan', 'actual']),
            static fn ($value): bool => $value !== null);
        $division = $kind === 'archive' ? $this->records->archiveDivision($record)
            : ($record->division_name ?? $record->historical_division ?? $record->recipient ?? null);
        $context = array_filter([$record->report_date ?? null, $division]);
        $messages = $kind === 'task' ? $this->taskDependencies($record) : [];
        $formFields = [Hidden::make('version')->setValue($version), Hidden::make('_method')->setValue($action === 'edit' ? 'PUT' : 'DELETE')];

        if ($action === 'show' && $kind === 'task') {
            $values = array_replace(array_fill_keys(array_keys($fields), null), $values);
            $values['division_id'] = Division::query()->find($record->division_id)?->name ?? $record->recipient;
        }
        if ($action === 'show') {
            return [$this->recordPanel('Карточка записи', [
                FlexibleRender::make(view('moonshine.form-journal-summary', ['summary' => $values, ...compact('fields', 'context')])),
                ...$messages,
            ], $editUrl)];
        }
        if ($action === 'edit') {
            $columns = [];
            foreach ($fields as $column => $field) {
                $control = app(DataEntryFormRenderer::class)->field($field, $column);
                $controls = [$field['required'] ? $control->required() : $control];
                if ($kind === 'task' && $column === 'executor_name') {
                    $controls[] = ModalRows::copyOwnerButton();
                }
                $columns[] = Column::make($controls, $field['type'] === 'textarea' ? 12 : 6);
            }
            $formFields[] = Grid::make($columns);
        }
        $confirmation = $action === 'delete' ? [Alert::make(type: 'warning')->content(
            'Эта запись будет исключена из актуального списка и связанных показателей. Её значения сохранятся в истории.'
        )] : [];
        $edit = $action === 'edit';

        return [$this->recordPanel($edit ? 'Исправление записи' : 'Удаление записи', [
            FlexibleRender::make(view('moonshine.form-journal-summary', compact('fields', 'summary', 'context'))),
            ...$messages, ...$confirmation,
            FormBuilder::make(route($edit ? 'moonshine.form-journal.update' : 'moonshine.form-journal.destroy', $routes),
                FormMethod::POST, $formFields,
                $edit ? array_replace($values, Arr::only(request()->old(), array_keys($fields))) : [])
                ->submit(button: $edit ? ActionButton::make('Сохранить исправление')->primary() : ActionButton::make('Подтвердить удаление')->error()),
        ])];
    }

    private function taskDependencies(object $record): array
    {
        $positions = count(json_decode($record->positions ?? '[]', true, flags: JSON_THROW_ON_ERROR));
        $updates = $record->updates_count;

        return [Alert::make(type: 'info')->content("Позиций в карточке — $positions. Строк исполнения, включая архивные, — $updates. При удалении карточка и её исполнение исчезнут из актуальных списков. Сведения и связи сохранятся в архиве.")];
    }

    public function renderHistory(string $form, string $key, ?DataEntryReport $report = null): Box
    {
        $history = $this->history->forRecord($form, $key);
        $kind = $form === 'emergency_updates' ? 'task' : 'standalone';
        $labels = Arr::map($this->corrections->fields($form, $kind), fn (array $field): string => $field['label']);
        $labels += ['fact' => 'Исходный факт, шт.', 'actual_date' => 'Дата исходного факта',
            'report_date' => 'Отчётная дата', 'division_name' => 'Подразделение', 'historical_division' => 'Подразделение архива'];
        $reportUrl = $report === null ? null : app(ReportJournalPage::class)->entryUrl([
            'date' => $report->report_date->toDateString(), 'division_id' => $report->assignment->division_id, 'archive' => $report->id,
        ]);

        return Box::make('История записи', [FlexibleRender::make(view('moonshine.form-journal-history', compact('history', 'reportUrl', 'labels')))]);
    }

    private function removedRecords(string $form, DataEntryReportResource $resource, array $params): ?Collapse
    {
        $removed = DB::table('form_journal_record_history')->where('form_key', $form)->where('action', 'delete')
            ->orderByDesc('id')->simplePaginate(15, ['record_key', 'author_name', 'recorded_at', 'before'], 'removed_page')->appends($params);
        if ($removed->isEmpty()) {
            return null;
        }
        $table = $this->paginatedTable($removed, [
            Text::make('Запись', 'record_key', function (array $row): string {
                $values = json_decode($row['before'], true, flags: JSON_THROW_ON_ERROR);

                return $values['event_number'] ?? $values['number'] ?? $values['release_key'] ?? ('Явка · '.($values['report_date'] ?? $row['record_key']));
            }),
            Text::make('Удалил', 'author_name'), Text::make('Время удаления', 'recorded_at'),
        ])->buttons([ActionButton::make('История', fn (array $row): string => $resource->getIndexPageUrl([...$params, 'history_key' => $row['record_key']]))]);

        return Collapse::make('Удалённые записи', [$table])->persist(false);
    }

    public function messages(?string $status = null): array
    {
        $messages = [];
        if ($status ??= session('journal_status')) {
            $messages[] = Alert::make(type: 'success')->content(e($status));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $messages[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }

        return $messages;
    }
}
