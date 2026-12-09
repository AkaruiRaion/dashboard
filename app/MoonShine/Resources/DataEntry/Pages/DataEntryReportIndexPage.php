<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\DataEntry\Pages;

use App\Models\DataEntryReport;
use App\MoonShine\Pages\DataEntryPage;
use App\MoonShine\Resources\DataEntry\DataEntryReportResource;
use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
use App\Services\Dashboard\QualityQuery;
use App\Services\DataEntry\DataEntryFormRenderer;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Crud\IndexPage;
use MoonShine\Support\ListOf;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Fields\Date;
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
        if (! $resource instanceof QualityPositionsResource) {
            return parent::mainLayer();
        }

        if (! MoonShineAuth::getGuard()->user()?->isSuperUser()) {
            abort_if(request()->has('position'), 403);

            return parent::mainLayer();
        }

        $filters = request()->validate([
            'position' => ['nullable', 'integer', 'min:1'],
            'number' => ['nullable', 'string', 'max:255'],
        ]);
        $positions = app(QualityQuery::class)->positions();
        $pageUrl = $resource->getIndexPageUrl();

        if (isset($filters['position'])) {
            $position = $positions->where('id', $filters['position'])->firstOrFail();
            $revisions = DB::table('quality_position_revisions')->where('record_id', $position->id)
                ->orderByDesc('version')->get(['version', 'author_name', 'published_at']);

            return [Box::make('Позиция акта', [FlexibleRender::make(view('moonshine.quality-position-edit', [
                'fields' => app(QualityPositionRegister::class)->fields($position), ...compact('position', 'revisions', 'pageUrl'),
            ]))])];
        }

        $number = $filters['number'] ?? null;
        $rows = $positions->when($number !== null, fn ($query) => $query->where('act_number', $number))
            ->orderByDesc('act_date')->orderByDesc('id')
            ->simplePaginate(30, ['id', 'act_date', 'act_number', 'unit', 'part', 'quantity', 'source_key', 'source_file', 'version'], 'positions_page')
            ->appends(['number' => $number]);

        return [
            Box::make('Опубликованные позиции', [FlexibleRender::make(view('moonshine.quality-positions', compact('rows', 'number', 'pageUrl')))]),
            Box::make('Черновики и публикации формы', parent::mainLayer()),
        ];
    }

    protected function buttons(): ListOf
    {
        $buttons = parent::buttons();
        if (MoonShineAuth::getGuard()->user()?->isSuperUser()) {
            $delete = app(DataEntryFormRenderer::class)->deleteButton();
            if ($this->getResource() instanceof QualityPositionsResource) {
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
