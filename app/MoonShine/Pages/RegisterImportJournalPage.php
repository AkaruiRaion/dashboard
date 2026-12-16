<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\RegisterImportJournal;
use App\Services\Dashboard\ServiceKpiRegister;
use App\Services\Dashboard\SszRegister;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;
use stdClass;

class RegisterImportJournalPage extends Page
{
    public const array DATASETS = ['cash-flow' => 'ДДС', 'equipment' => 'Оборудование', 'kpi' => 'KPI', 'opim' => 'ОПиМ', 'ssz' => 'ССЗ', 'quality' => 'Качество — MSSQL'];

    public const array STATUSES = [
        'queued' => 'В очереди', 'running' => 'Обработка', 'retrying' => 'Технический повтор',
        'succeeded' => 'Обработана', 'partial' => 'Частично обработана', 'failed' => 'Ошибка',
    ];

    private const array RESULTS = ['added' => 'Добавлено', 'replaced' => 'Изменено', 'skipped' => 'Пропущено', 'rejected' => 'Отклонено'];

    private const array QUALITY_RESULTS = ['conflict' => 'Конфликты', 'missing' => 'Исчезли из выгрузки'];

    private const array REASONS = [
        'new_engine' => 'новая позиция',
        'existing_engine' => 'двигатель уже в справке',
        'first_year' => 'первая загрузка за год',
        'new_period' => 'новый месяц',
        'new_key' => 'новый цех в опубликованном месяце',
        'unchanged' => 'значения совпали',
        'same_workbook' => 'книга уже обработана',
        'different' => 'значения отличаются, оставлены прежние',
        'missing_value' => 'заполнен пропуск',
        'empty_cell' => 'пустая ячейка',
        'value_changed' => 'значение обновлено',
        'name_changed' => 'название обновлено, значение сохранено',
    ];

    private const array SELECTS = [
        'dataset' => ['Раздел', self::DATASETS],
        'mode' => ['Режим', ['skip' => 'Пропуск', 'replace' => 'Замена', 'check' => 'Проверка подключения']],
        'trigger' => ['Способ запуска', ['manual' => 'Вручную', 'automatic' => 'Автоматически']],
        'status' => ['Статус', self::STATUSES],
    ];

    public function getTitle(): string
    {
        return 'Журнал загрузок';
    }

    public function getBreadcrumbs(): array
    {
        return [app(DataImportPage::class)->getUrl() => 'Импорт данных', '#' => $this->getTitle()];
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $filters = request()->validate([
            'run' => ['nullable', 'integer', 'min:1'],
            'item' => ['nullable', 'integer', 'min:1'],
            'revision_month' => ['nullable', 'integer', 'between:1,12'],
            'result' => ['nullable', 'in:'.implode(',', array_keys(self::RESULTS + self::QUALITY_RESULTS))],
            'filename' => ['nullable', 'string', 'max:255'],
            'dataset' => ['nullable', 'in:'.implode(',', array_keys(self::DATASETS))],
            'year' => ['nullable', 'integer', 'between:1900,9998'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'mode' => ['nullable', 'in:'.implode(',', array_keys(self::SELECTS['mode'][1]))],
            'trigger' => ['nullable', 'in:manual,automatic'],
            'status' => ['nullable', 'in:'.implode(',', array_keys(self::SELECTS['status'][1]))],
        ]);
        abort_if((isset($filters['item']) || isset($filters['revision_month'])) && ! isset($filters['run']), 404);
        $pageUrl = $this->getUrl();
        $selects = self::SELECTS;
        $reasons = self::REASONS;
        $run = isset($filters['run']) ? DB::table('register_import_runs')->where('id', $filters['run'])->firstOrFail() : null;
        $results = self::RESULTS + ($run?->dataset === 'quality' ? self::QUALITY_RESULTS : []);
        $viewData = $run ? $this->details($run, $filters) : $this->listing($filters);

        return [Box::make($run ? 'Попытка №'.$run->id : 'Попытки импорта', [
            FlexibleRender::make(view('moonshine.register-import-journal', [
                ...compact('filters', 'pageUrl', 'run', 'selects', 'results', 'reasons'), ...$viewData,
            ])),
        ])];
    }

    private function listing(array $filters): array
    {
        $query = DB::table('register_import_runs');
        foreach (array_keys(self::SELECTS) as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['filename'])) {
            $search = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters['filename']));
            $query->whereRaw("filename_search LIKE ? ESCAPE '!'", ["%$search%"]);
        }
        if (isset($filters['year']) || isset($filters['month'])) {
            $query->where(function (Builder $query) use ($filters): void {
                $query->whereExists(function (Builder $items) use ($filters): void {
                    $items->selectRaw('1')->from('register_import_items')->whereColumn('run_id', 'register_import_runs.id');
                    foreach (['year', 'month'] as $field) {
                        if (isset($filters[$field])) {
                            $items->where($field, $filters[$field]);
                        }
                    }
                    if (isset($filters['month'])) {
                        $this->withActualMonths($items);
                    }
                });
                $query->orWhereExists(function (Builder $sheets) use ($filters): void {
                    $sheets->selectRaw('1')->from('ssz_import_runs')
                        ->join('ssz_import_sheets', 'ssz_import_sheets.run_id', '=', 'ssz_import_runs.id')
                        ->whereColumn('ssz_import_runs.register_import_run_id', 'register_import_runs.id')
                        ->when(isset($filters['year']), fn (Builder $query) => $query->whereYear('report_date', $filters['year']))
                        ->when(isset($filters['month']), fn (Builder $query) => $query->whereMonth('report_date', $filters['month']));
                });
                if (! isset($filters['month'])) {
                    $query->orWhere(fn (Builder $run) => $run->where('report_year', $filters['year'])
                        ->whereNotExists(fn (Builder $items) => $items->selectRaw('1')->from('register_import_items')
                            ->whereColumn('run_id', 'register_import_runs.id')->whereNotNull('year')));
                }
            });
        }
        if (isset($filters['from'])) {
            $query->where('started_at', '>=', Carbon::parse($filters['from'], 'Europe/Moscow')->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where('started_at', '<', Carbon::parse($filters['to'], 'Europe/Moscow')->startOfDay()->addDay()->utc());
        }
        $runs = $query->orderByDesc('started_at')->orderByDesc('id')->simplePaginate(20)->withQueryString();
        $summaries = DB::table('register_import_items')->whereIn('run_id', $runs->pluck('id'))
            ->select('run_id', 'result')
            ->selectRaw('MIN(year * 100 + month) AS first_period, MAX(year * 100 + month) AS last_period, COUNT(*) AS quantity')
            ->tap($this->countableItems(...))
            ->groupBy('run_id', 'result')->get()->groupBy('run_id');
        $kpiPeriods = DB::table('register_import_items')
            ->whereIn('run_id', $runs->getCollection()->where('dataset', 'kpi')->pluck('id'))
            ->whereNotNull('month')->tap($this->withActualMonths(...))
            ->select('run_id', 'year', 'month')->distinct()->orderBy('year')->orderBy('month')->get()->groupBy('run_id');

        $opimSheets = DB::table('register_import_items')->whereIn('run_id', $runs->getCollection()->where('dataset', 'opim')->pluck('id'))
            ->groupBy('run_id')->selectRaw('run_id, MIN(sheet) AS sheet')->pluck('sheet', 'run_id');
        $sszSummaries = DB::table('ssz_import_runs')->whereIn('register_import_run_id', $runs->getCollection()->where('dataset', 'ssz')->pluck('id'))
            ->join('ssz_import_sheets', 'ssz_import_sheets.run_id', '=', 'ssz_import_runs.id')
            ->selectRaw('register_import_run_id, status, MIN(report_date) AS first_date, MAX(report_date) AS last_date, COUNT(*) AS quantity')
            ->groupBy('register_import_run_id', 'status')->get()->groupBy('register_import_run_id');

        return compact('runs', 'summaries', 'kpiPeriods', 'opimSheets', 'sszSummaries');
    }

    private function countableItems(Builder $query): void
    {
        $query->where('result', '<>', RegisterImportJournal::OPIM_PARAMETERS)
            ->where(fn (Builder $items) => $items->where('result', '<>', 'rejected')
                ->orWhere(fn (Builder $row) => $row->whereNotNull('row_number')->where(fn (Builder $reason) => $reason->whereNull('reason')->orWhere('reason', '<>', 'structure'))));
        $query->where(fn (Builder $items) => $items->whereNull('reason')->orWhere('reason', '<>', 'same_workbook'));
    }

    private function withActualMonths(Builder $items): void
    {
        $items->where(fn (Builder $item) => $item->whereNull('reason')->orWhere('reason', '<>', 'empty_cell'));
    }

    private function details(stdClass $run, array $filters): array
    {
        if ($run->dataset === 'ssz') {
            abort_if(isset($filters['item']) || isset($filters['revision_month']), 404);
            $sszRun = DB::table('ssz_import_runs')->where('register_import_run_id', $run->id)->firstOrFail(['id'])->id;
            $sszUrl = app(SszImportPage::class)->getUrl();
            $sheets = app(SszRegister::class)->sheets($run->id)->orderBy('sheet_index')->get();
            $workbookErrors = DB::table('register_import_items')->where('run_id', $run->id)->pluck('message');
            $uploadUrl = url()->query($sszUrl, ['run' => $sszRun]);

            return ['isOpim' => false, 'isKpi' => false,
                ...compact('sheets', 'sszRun', 'sszUrl', 'uploadUrl', 'workbookErrors')];
        }
        $isOpim = $run->dataset === 'opim';
        $isKpi = $run->dataset === 'kpi';
        abort_if(isset($filters['revision_month']) && ! $isKpi, 404);
        $query = DB::table('register_import_items')->where('run_id', $run->id)->where('result', '<>', RegisterImportJournal::OPIM_PARAMETERS);
        $items = (clone $query)->when(isset($filters['result']), fn (Builder $items) => $items->where('result', $filters['result']))
            ->orderBy('id')->simplePaginate(40)->withQueryString()->through(static function (stdClass $item): stdClass {
                $item->details = $item->details === null ? [] : json_decode($item->details, true, flags: JSON_THROW_ON_ERROR);

                return $item;
            });
        if ($run->dataset === 'cash-flow') {
            abort_if(isset($filters['item']), 404);
            $uploadUrl = url()->query(app(CashFlowImportPage::class)->getUrl(), ['year' => $run->report_year]);

            return compact('items', 'uploadUrl', 'isOpim', 'isKpi');
        }
        if ($run->dataset === 'quality') {
            abort_if(isset($filters['item']), 404);
            $counts = (clone $query)->selectRaw('reason, result, COUNT(*) AS quantity')->groupBy('result', 'reason')->get();
            $uploadUrl = app(ImportAutomationPage::class)->getUrl();

            return compact('items', 'counts', 'uploadUrl', 'isOpim', 'isKpi');
        }
        $counts = (clone $query)->tap($this->countableItems(...))
            ->select('result')->selectRaw('COUNT(*) AS quantity')->groupBy('result')->pluck('quantity', 'result');
        $periods = $isKpi ? [] : (clone $query)->whereNotNull('year')->distinct()->orderBy('year')->pluck('year');
        $item = isset($filters['item']) ? $query->where('id', $filters['item'])->firstOrFail() : null;
        $history = $item ? $this->equipmentHistory($run, $item) : null;
        $opimRuns = $isOpim ? app(RegisterImportJournal::class)->opimResults($run->id) : [];
        $opim = $isOpim ? reset($opimRuns)['details'] : [];
        $relatedOpim = $isOpim && count($opimRuns) > 1 ? end($opimRuns) : null;
        $register = $isOpim && isset($opim['registerId']) ? DB::table('opim_registers')->where('id', $opim['registerId'])->first(['revision', 'fields', 'source']) : null;
        $labels = $register ? array_column(json_decode($register->fields, true, flags: JSON_THROW_ON_ERROR), 1, 0) : [];
        $labels += ['vatMode' => 'Режим НДС', 'timingOverride314' => 'Ручной срок', 'currency' => 'Валюта'];
        $currentRevision = $isOpim || $isKpi || $run->revision === null ? null : DB::table('register_input_revisions')
            ->where('dataset', $run->dataset)->value('revision');
        $revisions = $isKpi ? DB::table('service_kpi_month_versions')->where('run_id', $run->id)
            ->orderBy('month')->get(['year', 'month', 'version', 'revision'])->keyBy('month') : collect();
        $snapshot = null;
        if (isset($filters['revision_month'])) {
            $selected = $revisions->get($filters['revision_month']);
            abort_if($selected === null, 404);
            $snapshot = app(ServiceKpiRegister::class)->monthRevision($selected->year, $selected->month, $selected->revision);
        }

        $uploadUrl = url()->query(app(RegisterImportPage::SOURCES[$run->dataset])->getUrl(), $run->report_year ? ['year' => $run->report_year] : []);

        return compact('isOpim', 'opim', 'relatedOpim', 'register', 'labels', 'items', 'counts', 'periods', 'item', 'history', 'currentRevision', 'isKpi', 'revisions', 'snapshot', 'uploadUrl');
    }

    private function equipmentHistory(stdClass $run, stdClass $item): array
    {
        abort_unless($run->dataset === 'equipment' && $item->source_key && $item->history_revision, 404);
        $revision = (int) $item->history_revision;
        $versions = DB::table('equipment_repair_versions')->select('previous')->where('source_key', $item->source_key);
        $row = DB::table('equipment_repair_archive')->where('source_key', $item->source_key)
            ->select('unit_label', 'park', 'plan', 'fact', 'unplanned', 'snapshot')
            ->selectSub((clone $versions)->where('revision', $revision)->limit(1), 'before_values')
            ->selectSub($versions->where('revision', '>', $revision)->orderBy('revision')->limit(1), 'after_values')
            ->firstOrFail();

        return [
            'before' => $row->before_values === null ? null : json_decode($row->before_values, true, flags: JSON_THROW_ON_ERROR),
            'after' => $row->after_values === null ? (array) $row : json_decode($row->after_values, true, flags: JSON_THROW_ON_ERROR),
        ];
    }
}
