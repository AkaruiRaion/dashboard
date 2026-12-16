<?php

declare(strict_types=1);

namespace App\MoonShine\Fields;

use Illuminate\Support\Arr;
use MoonShine\AssetManager\Js;
use MoonShine\Contracts\UI\Collection\TableRowsContract;
use MoonShine\Contracts\UI\FieldContract;
use MoonShine\Contracts\UI\TableRowContract;
use MoonShine\UI\Components\ActionButton;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FieldsGroup;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Div;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Modal;
use MoonShine\UI\Components\Table\TableBuilder;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Json;
use MoonShine\UI\Fields\Preview;
use MoonShine\UI\Fields\Select;

class ModalRows extends Json
{
    private const array QUALITY_REQUIRED_COLUMNS = ['act_date', 'act_number', 'division_id', 'part', 'quantity'];

    protected string $view = 'moonshine.fields.modal-rows';

    protected bool $withWrapper = false;

    private bool $safetyJournal = false;

    private bool $qualityPositions = false;

    private array $newRowDefaults = [];

    public function emergencyTasks(string $date): static
    {
        $this->newRowDefaults = ['issue_date' => $date];

        return $this;
    }

    public function safetyJournal(): static
    {
        $this->safetyJournal = true;

        return $this;
    }

    public function qualityPositions(): static
    {
        $this->qualityPositions = true;

        return $this;
    }

    protected function assets(): array
    {
        return [
            Js::make(asset('assets/js/data-entry-rows.js'))
                ->version((string) filemtime(public_path('assets/js/data-entry-rows.js'))),
        ];
    }

    protected function viewData(): array
    {
        $id = 'entry-rows-'.str_replace(['.', '[', ']'], '-', $this->getColumn());
        $editorId = $id.'-editor';
        $fields = $this->buildRowFields($id, $editorId);
        $columns = $fields['columns'];
        $rows = $this->getValue() ?? [];
        $rows = is_array($rows) ? array_values($rows) : [];
        $rows = array_values(array_map(static fn (array $row): array => Arr::only($row, $columns), array_filter($rows, 'is_array')));
        $inputName = preg_replace('/\\[\\]$/', '', $this->getNameAttribute());

        return [
            'groupLabel' => $this->getLabel(),
            'hint' => $this->getHint(),
            'rowConfig' => [
                'defaults' => $this->newRowDefaults, 'rows' => $rows, 'columns' => $columns, 'labels' => $fields['labels'],
                'limit' => $this->getCreateLimit() ?? 200, 'modalName' => $id,
                'editorId' => $editorId, 'inputName' => $inputName,
            ],
            'table' => $this->buildPreviewTable($id, $fields['preview']),
            'modal' => $this->buildEditorModal($id, $editorId, $fields['editor']),
            'columns' => $columns,
            'readyName' => str_replace('[rows]', '[row_editors]', $inputName),
            'addButton' => ActionButton::make(match (true) {
                $this->safetyJournal => 'Добавить происшествие',
                $this->qualityPositions => 'Добавить позицию акта',
                $this->newRowDefaults !== [] => 'Добавить задание',
                default => 'Добавить строку',
            })->icon('plus')->customAttributes([
                'type' => 'button', '@click.prevent' => 'beginEntryRow()',
                'x-bind:disabled' => 'entryRows.length >= entryLimit',
            ]),
        ];
    }

    /**
     * @return array{
     *     columns: list<string>,
     *     labels: array<string, array<array-key, mixed>>,
     *     editor: array<array-key, FieldContract|FlexibleRender>,
     *     preview: list<Preview>
     * }
     */
    private function buildRowFields(string $id, string $editorId): array
    {
        $columns = [];
        $labels = [];
        $editorFields = [];
        $previewFields = [];

        /** @var FieldContract $field */
        foreach ($this->getFields()->onlyFields() as $field) {
            $column = $field->getColumn();
            $columns[] = $column;
            if ($field instanceof Hidden) {
                continue;
            }
            if ($field instanceof Select) {
                $labels[$column] = collect($field->getValues()->toArray())
                    ->mapWithKeys(static fn (array $option): array => [$option['value'] => $option['label']])->all();
            }
            $editor = clone $field;
            $editor->setColumn('row_editor.'.$id.'.'.$column)
                ->withoutWrapper(false)
                ->removeAttribute('x-id')
                ->setValue(null)->customAttributes([
                    'data-entry-column' => $column,
                    'form' => $editorId.'-detached',
                ]);
            if ($this->safetyJournal) {
                $heading = match ($column) {
                    'event_number' => 'Сведения о происшествии',
                    'causes' => 'Результаты расследования',
                    'source_label' => 'Документ-основание',
                    default => null,
                };
                if ($heading !== null) {
                    $editorFields[] = FlexibleRender::make('<h3>'.e($heading).'</h3>');
                }
            }
            $editorFields[$column] = $editor;
            if ($this->safetyJournal && ! in_array($column, ['event_number', 'event_date', 'description', 'severity'], true)) {
                continue;
            }
            if ($this->newRowDefaults && ! in_array($column, ['number', 'issue_date', 'division_id', 'owner', 'due_date'], true)) {
                continue;
            }
            if ($this->qualityPositions && ! in_array($column, self::QUALITY_REQUIRED_COLUMNS, true)) {
                continue;
            }
            $expression = 'entryDisplay(entryRow, '.json_encode($column, JSON_THROW_ON_ERROR).')';
            $previewFields[] = Preview::make($field->getLabel(), $column,
                static fn (): string => '<span x-text="'.e($expression).'"></span>');
        }

        return [
            'columns' => $columns,
            'labels' => $labels,
            'editor' => $editorFields,
            'preview' => $previewFields,
        ];
    }

    public static function copyOwnerButton(): ActionButton
    {
        return ActionButton::make('Как у ответственного')->customAttributes([
            'type' => 'button',
            '@click.prevent' => <<<'JS'
                const container = $el.closest('[data-task-editor], form')
                const executor = container.querySelector('[data-task-name="executor_name"]')
                executor.value = container.querySelector('[data-task-name="owner"]').value
                executor.dispatchEvent(new Event('input', { bubbles: true }))
                executor.focus()
                JS,
        ]);
    }

    /** @param list<Preview> $previewFields */
    private function buildPreviewTable(string $id, array $previewFields): TableBuilder
    {
        return TableBuilder::make($previewFields, [['__template' => true]])->name($id)->withoutKey()->simple()->skeleton(false)
            ->rows(static fn (TableRowsContract $rows): TableRowsContract => $rows->map(
                static fn (TableRowContract $row): TableRowContract => $row->customView('moonshine.fields.modal-row'),
            ))
            ->buttons([
                ActionButton::make('Изменить')->icon('pencil-square')->customAttributes([
                    'type' => 'button', '@click.prevent' => 'beginEntryRow(entryIndex)',
                ]),
                ActionButton::make('Удалить')->error()->icon('trash')->customAttributes([
                    'type' => 'button', '@click.prevent' => 'removeEntryRow(entryIndex)',
                    ...($this->newRowDefaults ? ['x-bind:disabled' => '!!entryRow.task_id'] : []),
                ]),
                ActionButton::make()->icon('arrow-up')->customAttributes([
                    'type' => 'button', '@click.prevent' => 'moveEntryRow(entryIndex, -1)', 'x-bind:disabled' => 'entryIndex === 0',
                ]),
                ActionButton::make()->icon('arrow-down')->customAttributes([
                    'type' => 'button', '@click.prevent' => 'moveEntryRow(entryIndex, 1)', 'x-bind:disabled' => 'entryIndex === entryRows.length - 1',
                ]),
            ]);
    }

    /** @param array<array-key, FieldContract|FlexibleRender> $editorFields */
    private function buildEditorModal(string $id, string $editorId, array $editorFields): Modal
    {
        $fields = $this->qualityPositions
            ? FlexibleRender::make(view('moonshine.fields.quality-position-editor', [
                'required' => Arr::only($editorFields, self::QUALITY_REQUIRED_COLUMNS),
                'optional' => Arr::except($editorFields, self::QUALITY_REQUIRED_COLUMNS),
            ]))
            : FieldsGroup::make($editorFields);
        if ($this->newRowDefaults) {
            $required = array_keys(array_filter(config('data_entry.forms.emergency_updates.tables.tasks.fields'),
                static fn (array $field): bool => $field['required']));
            $fields = FlexibleRender::make(view('moonshine.fields.emergency-editor', [
                'required' => Arr::only($editorFields, $required),
                'optional' => Arr::except($editorFields, $required),
                'copyOwner' => self::copyOwnerButton(),
            ]));
        }
        $modal = Modal::make($this->qualityPositions ? 'Позиция акта брака' : $this->getLabel(), components: [
            Div::make([
                $fields,
                Alert::make(type: 'error')->content('<span x-text="entryError"></span>')
                    ->customAttributes(['x-show' => 'entryError', 'x-cloak' => true]),
                Flex::make([
                    ActionButton::make($this->qualityPositions ? 'Готово' : 'Подтвердить')->success()->customAttributes([
                        'type' => 'button', '@click.prevent' => 'confirmEntryRow() && closeModal()',
                    ]),
                    ActionButton::make('Отмена')->customAttributes([
                        'type' => 'button', '@click.prevent' => 'closeModal()',
                    ]),
                ]),
            ])->class('space-elements')->customAttributes(['id' => $editorId]),
        ])->name($id)->closeOutside(false);

        return $this->qualityPositions ? $modal->class('quality-position-modal') : $modal->wide();
    }
}
