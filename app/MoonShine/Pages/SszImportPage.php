<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\SszRegister;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;

class SszImportPage extends Page
{
    public function getTitle(): string
    {
        return 'Импорт ССЗ';
    }

    public function getBreadcrumbs(): array
    {
        return [app(DataImportPage::class)->getUrl() => 'Импорт данных', '#' => $this->getTitle()];
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $filters = request()->validate([
            'run' => ['nullable', 'integer', 'min:1'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'row' => ['nullable', 'regex:/\Axlsx:[a-f0-9]{64}\z/D'],
        ]);
        $register = app(SszRegister::class);
        $pageUrl = $this->getUrl();
        $fields = SszRegister::fields();
        if (isset($filters['row'])) {
            $row = $register->rows()->where('id', $filters['row'])->firstOrFail();
            $raw = $register->snapshot($row);
            $values = array_map(fn (string $field): ?string => $register->getValue($raw, $field), array_keys($fields));
            $values = array_combine(array_keys($fields), $values);
            $history = DB::table('ssz_row_corrections')->where('ssz_row_id', $row->id)->orderByDesc('revision')->get();

            return [Box::make('Исправление строки ССЗ', [FlexibleRender::make(view('moonshine.ssz-import-edit', compact('row', 'raw', 'fields', 'values', 'history', 'pageUrl')))])];
        }

        $run = isset($filters['run']) ? DB::table('ssz_import_runs')->where('id', $filters['run'])->firstOrFail() : null;
        $sheets = $run ? DB::table('ssz_import_sheets')->where('run_id', $run->id)->orderBy('id')->get() : collect();
        $runs = DB::table('ssz_import_runs')->orderByDesc('id')->simplePaginate(15)->withQueryString();
        $date = $filters['date'] ?? null;
        $rows = $date ? $register->rows()->where('report_date', $date)->orderBy('row_number')->get() : collect();

        return [Box::make('Загрузка книги и журнал', [FlexibleRender::make(view('moonshine.ssz-import', compact('run', 'runs', 'sheets', 'rows', 'date', 'pageUrl')))])];
    }
}
