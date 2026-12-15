<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\ImportQueue;
use App\Services\Dashboard\OpimRegister;
use App\Services\Dashboard\RegisterImportJournal;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

abstract class RegisterImportPage extends Page
{
    public const array SOURCES = [
        'opim' => OpimImportPage::class,
        'cash-flow' => CashFlowImportPage::class,
        'equipment' => EquipmentImportPage::class,
        'kpi' => ServiceKpiImportPage::class,
    ];

    public const array LABELS = ['opim' => 'ОПиМ', 'cash-flow' => 'ДДС', 'equipment' => 'Оборудование', 'kpi' => 'KPI'];

    public function getTitle(): string
    {
        return 'Импорт '.static::LABEL;
    }

    public function getBreadcrumbs(): array
    {
        return [app(DataImportPage::class)->getUrl() => 'Импорт данных', '#' => $this->getTitle()];
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);

        $dataset = static::DATASET;
        $context = [];
        $sheets = collect();
        $sheet = null;
        $opimResults = [];

        if ($dataset === 'opim') {
            $sheets = app(OpimRegister::class)->sheets();
            $selected = request()->validate(['sheet' => ['nullable', 'integer']])['sheet'] ?? null;
            $sheet = $selected === null ? $sheets->sortByDesc('reportYear')->first() : $sheets->firstWhere('id', (int) $selected);
            abort_if($sheet === null, 404);
            $year = request()->validate(['year' => ['nullable', 'integer', 'between:1900,9998']])['year'] ?? ($selected ? $sheet['reportYear'] : $sheets->max('reportYear'));
            $context = ['sheet' => $sheet['id'], 'year' => (int) $year, 'selected' => $selected !== null];
            $run = request()->validate(['run' => ['nullable', 'integer', 'min:1']])['run'] ?? null;
            $opimResults = $run === null ? session('opim_results', []) : app(RegisterImportJournal::class)->opimResults((int) $run);
        } elseif (in_array($dataset, ['cash-flow', 'equipment', 'kpi'], true)) {
            $year = request()->validate(['year' => ['nullable', 'integer', 'between:1900,9998']])['year'] ?? now('Europe/Moscow')->year;
            $context = ['year' => (int) $year];
        }

        return [Box::make('Загрузка книги XLSX', [
            FlexibleRender::make(view($dataset === 'opim' ? 'moonshine.opim-import' : 'moonshine.register-import', [
                ...compact('dataset', 'context', 'sheets', 'sheet', 'opimResults'),
                'pageUrl' => $this->getUrl(),
                'queued' => app(ImportQueue::class)->enabled($dataset),
            ])),
        ])];
    }
}
