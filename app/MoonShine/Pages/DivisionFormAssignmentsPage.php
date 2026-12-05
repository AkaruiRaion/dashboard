<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\DataEntryAssignment;
use App\Models\Division;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Select;

class DivisionFormAssignmentsPage extends Page
{
    public function getTitle(): string
    {
        return 'Назначение форм';
    }

    public function divisionUrl(int $divisionId): string
    {
        return $this->getUrl().'?'.http_build_query(['division_id' => $divisionId]);
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $data = request()->validate(['division_id' => ['sometimes', 'required', 'integer', 'exists:divisions,id']]);
        $divisions = Division::query()->orderBy('name')->get(['id', 'name', 'fan_schedule_entry', 'opim_entry', 'engine_register_entry']);
        $division = $divisions->firstWhere('id', $data['division_id'] ?? $divisions->first()?->id);
        if (! $division) {
            return [Alert::make(type: 'info')->content('Сначала создайте подразделение в разделе «Подразделения → Список подразделений».')];
        }

        $options = collect(config('data_entry.forms'))->mapWithKeys(
            static fn (array $form, string $key): array => [$key => $form['number'].' · '.$form['title']],
        )->all();
        if (! config('data_entry.emergency_updates_enabled')) {
            $options['emergency_updates'] = config('data_entry.forms.emergency_updates.number').' · Аварийные задания';
        }
        $assigned = DataEntryAssignment::query()->where('division_id', $division->id)->where('is_active', true)
            ->whereIn('form_key', array_keys($options))->pluck('form_key')->all();
        asort($options);
        $components = [];
        if ($message = session('data_entry_success')) {
            $components[] = Alert::make(type: 'success')->content(e($message));
        }
        if (($errors = session('errors')) && $errors->any()) {
            $components[] = Alert::make(type: 'error')->content(implode('<br>', array_map('e', $errors->all())));
        }

        return [
            ...$components,
            Box::make([
                FormBuilder::make($this->getUrl(), FormMethod::GET)->fields([
                    Select::make('Подразделение', 'division_id')->options($divisions->pluck('name', 'id')->all())->searchable()->required(),
                ])->fill(['division_id' => $division->id])->submit('Открыть'),
            ]),
            Box::make('Формы подразделения · '.e($division->name), [
                Alert::make(type: 'info')->content('Эти формы заполняет модератор подразделения. Доступ к публичным разделам настраивается отдельно. Новые формы назначайте после 09:00 по московскому времени.'),
                FormBuilder::make(route('moonshine.data-entry.assignments'))->name('division-form-assignments')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id')->setValue($division->id),
                    Select::make('Назначенные формы', 'forms')->options($options)->multiple()->searchable()->nullable(),
                ])->fill(['forms' => old('forms', $assigned)])->submit('Сохранить назначения'),
            ]),
            Box::make('Реестр двигателей на карте', [
                FormBuilder::make(route('moonshine.map.assign'))->name('engine-register-assignment')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id')->setValue($division->id),
                    Select::make('Ручное заполнение', 'enabled')->options([0 => 'Не назначено', 1 => 'Разрешено']),
                ])->fill(['enabled' => (int) $division->engine_register_entry])->submit('Сохранить назначение'),
            ]),
            Box::make('Ручной ввод по разделам', [
                FormBuilder::make(route('moonshine.register.assign'))->name('register-input-assignments')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id')->setValue($division->id),
                    Select::make('Назначения подразделения', 'datasets')->multiple()->nullable()->options(RegisterWorkbook::OPTIONS),
                ])->fill(['datasets' => DB::table('register_input_grants')->where('division_id', $division->id)
                    ->whereIn('dataset', array_keys(RegisterWorkbook::OPTIONS))->pluck('dataset')->all()])->submit('Сохранить назначения ручного ввода'),
            ]),
            Box::make('График вентиляторов', [
                FormBuilder::make(route('moonshine.fans.assign'))->name('fan-schedule-assignment')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id')->setValue($division->id),
                    Select::make('Месячный план выпуска', 'fan_schedule_entry')->options([0 => 'Не назначен', 1 => 'Разрешить модераторам подразделения']),
                ])->fill(['fan_schedule_entry' => (int) $division->fan_schedule_entry])->submit('Сохранить назначения графика'),
            ]),
            Box::make('Справки ОПиМ', [
                FormBuilder::make(route('moonshine.opim.assign'))->name('opim-assignment')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id')->setValue($division->id),
                    Select::make('Ручное заполнение', 'opim_entry')->options([0 => 'Не назначено', 1 => 'Разрешено']),
                ])->fill(['opim_entry' => (int) $division->opim_entry])->submit('Сохранить назначения ОПиМ'),
            ]),
        ];
    }
}
