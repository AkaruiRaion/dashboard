<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\SszRegister;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Number;
use MoonShine\UI\Fields\Text;
use MoonShine\UI\Fields\Textarea;
use stdClass;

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
        $fields = SszRegister::fields();
        $filters = request()->validate([
            'run' => ['nullable', 'integer', 'min:1'], 'date' => ['nullable', 'date_format:Y-m-d'],
            'row' => ['nullable', 'regex:/\Axlsx:[a-f0-9]{64}\z/D'],
            'field' => ['nullable', Rule::in(array_keys($fields))],
        ]);
        $register = app(SszRegister::class);
        $pageUrl = $this->getUrl();
        if (isset($filters['row'])) {
            $row = $register->rows()->where('id', $filters['row'])->firstOrFail();

            return $this->correctionComponents($register, $row, $filters['field'] ?? 'plan', $fields, isset($filters['run']) ? (int) $filters['run'] : null);
        }

        $run = isset($filters['run']) ? DB::table('ssz_import_runs')->where('id', $filters['run'])->firstOrFail() : null;
        $sheets = $run ? DB::table('ssz_import_sheets')->where('run_id', $run->id)->orderBy('id')->get() : collect();
        $attempt = ($run->register_import_run_id ?? null) ? DB::table('register_import_runs')->find($run->register_import_run_id) : null;
        $workbookErrors = $attempt ? DB::table('register_import_items')->where('run_id', $attempt->id)->pluck('message') : collect();
        $journalUrl = app(RegisterImportJournalPage::class)->getUrl();
        $runs = DB::table('ssz_import_runs')->orderByDesc('id')->simplePaginate(15)->withQueryString();
        $date = $filters['date'] ?? ($run ? $sheets->where('status', 'published')->max('report_date') : $register->rows()->max('report_date'));
        $rows = $date ? $register->rows()->where('report_date', $date)->orderBy('row_number')->get() : collect();

        return [Box::make('Загрузка книги и журнал', [FlexibleRender::make(view('moonshine.ssz-import',
            compact('run', 'runs', 'attempt', 'workbookErrors', 'journalUrl', 'sheets', 'rows', 'date', 'pageUrl')))])];
    }

    private function correctionComponents(SszRegister $register, stdClass $row, string $field, array $fields, ?int $run): array
    {
        $raw = $register->snapshot($row);
        $context = $run === null ? [] : ['run' => $run];
        $value = $register->getValue($raw, $field);
        $input = in_array($field, ['note', 'correction_reason', 'oun'], true)
            ? Textarea::make($fields[$field], 'value')->customAttributes(['rows' => 4, 'maxlength' => 5000])
            : Number::make($fields[$field], 'value')->step(0.0001)->min($field === 'correction' ? -999999999999.9999 : 0);
        $input->hint('Текущее значение: '.e(Str::limit($value ?? '—', 120)).'. Чтобы очистить значение, оставьте поле пустым.');

        $alerts = [];
        if ($status = session('ssz_correction_status')) {
            $alerts[] = Alert::make(type: 'success')->content(e($status));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $alerts[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }

        $components = [
            Box::make('Исправление строки ССЗ · '.e($row->canonical_unit).' · '.$row->report_date, [
                ActionButton::make('К строкам за день', url()->query($this->getUrl(), $context + ['date' => $row->report_date])),
                Alert::make(type: 'info')->content(e(implode(' · ', array_filter([
                    $raw['file'] ?? null, 'Лист '.$row->sheet.', строка '.$row->row_number, 'Редакция '.$row->revision,
                ])))),
                ...$alerts,
                FormBuilder::make(route('moonshine.ssz-import.update', ['row' => $row->id]))->name('ssz-correction')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('revision')->setValue($row->revision),
                    Hidden::make('field')->setValue($field),
                    ...($run === null ? [] : [Hidden::make('run')->setValue($run)]),
                    $input,
                ])->fill(['value' => $value])->submit('Сохранить исправление'),
            ]),
        ];

        $items = collect($fields)->map(fn (string $label, string $key): array => [
            'label' => $label, 'value' => Str::limit($register->getValue($raw, $key) ?? '—', 120),
            'active' => $field === $key, 'url' => url()->query($this->getUrl(), $context + ['row' => $row->id, 'field' => $key]),
        ])->values();
        $components[] = Box::make('Показатели строки', [TableBuilder::make([
            Text::make('Показатель', 'label'), Text::make('Текущее значение', 'value'),
        ], $items)->buttons([
            ActionButton::make('Изменить', static fn (array $item): string => $item['url'])
                ->canSee(static fn (array $item): bool => ! $item['active']),
        ])->searchable()]);

        $history = DB::table('ssz_row_corrections')->where('ssz_row_id', $row->id)->orderByDesc('revision')->get()
            ->map(static fn (stdClass $item): array => [...(array) $item, 'label' => $fields[$item->field], 'previous_value' => $item->previous_value ?? '—', 'value' => $item->value ?? '—']);
        if ($history->isNotEmpty()) {
            $components[] = Box::make('История исправлений', [TableBuilder::make([
                Text::make('Редакция', 'revision'), Text::make('Показатель', 'label'), Text::make('Было', 'previous_value'),
                Text::make('Стало', 'value'), Text::make('Автор', 'operator_name'), Text::make('Время (UTC)', 'published_at'),
            ], $history)]);
        }

        return $components;
    }
}
