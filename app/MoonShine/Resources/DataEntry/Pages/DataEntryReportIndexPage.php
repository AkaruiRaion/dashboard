<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry\Pages;

use App\Models\DataEntryReport;
use App\Models\Division;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
use App\Services\Dashboard\QualityQuery;
use App\Services\DataEntry\DataEntryFormRenderer;
use App\Services\DataEntry\FormJournalRecords;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Crud\IndexPage;
use MoonShine\Support\ListOf;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\Collapse;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Text;

/** @extends IndexPage<DataEntryReportResource> */
class DataEntryReportIndexPage extends IndexPage
{
    public function getBreadcrumbs(): array
    {
        return [app(DataEntryPage::class)->getUrl() => 'Внесение данных', '#' => $this->getResource()->getTitle()];
    }

    protected function mainLayer(): array
    {
        $resource = $this->getResource();
        $records = request()->query('tab') === 'records' || ($resource instanceof QualityPositionsResource && request()->hasAny(['position', 'number']));
        $admin = MoonShineAuth::getGuard()->user()?->isSuperUser();
        abort_if($records && ! $admin, 403);
        $tabs = [
            Tab::make('Журнал заполнения', parent::mainLayer())->setId('form-journal-filling')->active(! $records),
        ];
        if ($admin) {
            $tabs[] = Tab::make('Записи', $resource instanceof QualityPositionsResource
                ? $this->quality($resource) : app(FormJournalRecordsView::class)->components($resource))
                ->setId('form-journal-records')->active($records);
        }

        return [Tabs::make($tabs)];
    }

    private function quality(QualityPositionsResource $resource): array
    {
        $listFilters = app(FormJournalRecords::class)->filters(request()->query());

        $filters = request()->validate([
            'position' => ['nullable', 'integer', 'min:1'],
            'number' => ['nullable', 'string', 'max:255'],
            'action' => ['nullable', 'in:show,edit,delete,history'],
        ]);
        $params = ['tab' => 'records', ...$listFilters, ...array_intersect_key($filters, ['number' => true])];
        $positions = app(QualityQuery::class)->positions();
        $pageUrl = $resource->getIndexPageUrl($params);

        if (isset($filters['position'])) {
            $action = $filters['action'] ?? 'edit';
            $position = ($action === 'history' ? DB::table('quality_act_records') : $positions)->where('id', $filters['position'])->firstOrFail();
            $revisions = DB::table('quality_position_revisions')->where('record_id', $position->id)
                ->orderByDesc('version')->get(['version', 'author_name', 'published_at', 'snapshot']);

            $view = app(FormJournalRecordsView::class);
            $url = fn (string $target): string => $resource->getIndexPageUrl([...$params, 'position' => $position->id, 'action' => $target]);

            return [$view->recordNavigation($pageUrl, $url, $action), $view->recordPanel('Позиция акта', [FlexibleRender::make(view('moonshine.quality-position-edit', [
                'fields' => app(QualityPositionRegister::class)->fields($position), ...compact('position', 'revisions', 'pageUrl', 'params', 'action'),
            ]))], $action === 'show' ? $url('edit') : null)];
        }

        $number = $filters['number'] ?? null;
        $manual = QualityPositionRegister::MANUAL_SOURCE_PREFIX.'%';
        $imported = QualityPositionRegister::IMPORT_SOURCE_PREFIX.'%';
        $rows = $positions->when($number !== null, fn ($query) => $query->where('act_number', $number))
            ->when($listFilters['q'] ?? null, fn ($query, $search) => $query->where(fn ($query) => $query
                ->whereLike('act_number', '%'.$search.'%')->orWhereLike('part', '%'.$search.'%')->orWhereLike('part_name', '%'.$search.'%')
                ->orWhereLike('product', '%'.$search.'%')->orWhereLike('unit', '%'.$search.'%')))
            ->when($listFilters['from'] ?? null, fn ($query, $from) => $query->where('act_date', '>=', $from))
            ->when($listFilters['to'] ?? null, fn ($query, $to) => $query->where('act_date', '<=', $to))
            ->when($listFilters['unit'] ?? null, fn ($query, $id) => $query->where('unit', Division::query()->whereKey($id)->value('name') ?? ''))
            ->when($listFilters['source'] ?? null, fn ($query, $source) => match ($source) {
                'excel' => $query->whereRaw("NULLIF(source_file, '') IS NOT NULL"),
                'manual' => $query->whereRaw("NULLIF(source_file, '') IS NULL")->whereLike('source_key', $manual),
                'external' => $query->whereRaw("NULLIF(source_file, '') IS NULL")->whereLike('source_key', $imported),
                'unknown' => $query->whereRaw("NULLIF(source_file, '') IS NULL")->whereNotLike('source_key', $manual)->whereNotLike('source_key', $imported),
                default => $query->whereRaw('1 = 0'),
            })
            ->orderByDesc('act_date')->orderByDesc('id')
            ->simplePaginate(30, ['id', 'act_date', 'act_number', 'unit', 'part', 'quantity', 'source_key', 'source_file', 'version'], 'positions_page')
            ->appends($params);
        $removed = DB::table('quality_act_records')->whereNotNull('deleted_at')->orderByDesc('deleted_at')
            ->simplePaginate(15, ['id', 'act_number', 'act_date', 'part'], 'removed_page')->appends($params);
        $view = app(FormJournalRecordsView::class);
        $actionUrl = fn (array $row, string $action): string => $resource->getIndexPageUrl([
            ...$params, 'position' => $row['id'], ...($action === 'edit' ? [] : ['action' => $action]),
        ]);
        $columns = [Date::make('Дата акта', 'act_date')->format('d.m.Y'), Text::make('Номер акта', 'act_number'),
            Text::make('Деталь', 'part')];
        $table = $view->paginatedTable($rows, [
            ...$columns, Text::make('Подразделение', 'unit'), Number::make('Количество, шт.', 'quantity'),
            Text::make('Источник', 'source_file', fn (array $row): string => QualityPositionRegister::sourceLabel((object) $row)),
            Number::make('Редакция', 'version'),
        ])->buttons($view->recordActions($actionUrl));
        $removedTable = $view->paginatedTable($removed, array_map(fn ($field) => clone $field, $columns))
            ->buttons([ActionButton::make('История', fn (array $row): string => $actionUrl($row, 'history'))]);

        return [
            ...$view->messages(session('quality_status')),
            $view->filterForm($resource, $listFilters, Arr::only(FormJournalRecords::SOURCES, ['excel', 'manual', 'external', 'unknown']), $number),
            Box::make('Опубликованные позиции', [$rows->isEmpty() ? Alert::make(type: 'info')->content('По выбранным условиям позиции не найдены.') : $table]),
            ...($removed->isEmpty() ? [] : [Collapse::make('Удалённые позиции', [$removedTable])->persist(false)]),
        ];
    }

    protected function buttons(): ListOf
    {
        $buttons = parent::buttons();
        if (MoonShineAuth::getGuard()->user()?->isSuperUser()) {
            $delete = app(DataEntryFormRenderer::class)->deleteButton();
            if (in_array($this->getResource()::FORM_KEY, ['quality_positions', 'emergency_updates'], true)) {
                $delete->canSee(static fn (DataEntryReport $report): bool => ! $report->has_publication);
            }
            $buttons->add($delete);
        }

        return $buttons;
    }

    protected function fields(): iterable
    {
        return [
            Date::make('Период', 'report_date')->format('d.m.Y')->sortable(),
            Text::make('Подразделение', 'assignment.division.name'),
            Text::make('Статус', 'status', fn (DataEntryReport $report): string => app(DataEntryFormRenderer::class)->statusLabel($report->status))->badge(),
            Text::make('Сохранил', 'updater.name'),
            Text::make('Версия', 'version'),
        ];
    }
}
