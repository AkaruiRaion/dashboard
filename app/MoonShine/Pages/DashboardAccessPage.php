<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Models\Division;
use App\Models\MoonshineUser;
use Illuminate\Support\Facades\DB;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\Support\Enums\FormMethod;
use MoonShine\UI\Components\Alert;
use MoonShine\UI\Components\FormBuilder;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Fields\Hidden;
use MoonShine\UI\Fields\Select;
use MoonShine\UI\Fields\Switcher;

class DashboardAccessPage extends Page
{
    public function getTitle(): string
    {
        return 'Доступ подразделений';
    }

    public function divisionUrl(int $divisionId): string
    {
        return $this->getUrl().'?'.http_build_query(['division_id' => $divisionId]);
    }

    protected function components(): iterable
    {
        abort_unless(MoonShineAuth::getGuard()->user()?->isSuperUser(), 403);
        $data = request()->validate(['division_id' => ['sometimes', 'required', 'integer', 'exists:divisions,id']]);
        $divisions = Division::query()->orderBy('name')->get(['id', 'name']);
        $division = $divisions->firstWhere('id', $data['division_id'] ?? $divisions->first()?->id);
        if (! $division) {
            return [Alert::make(type: 'info')->content('Сначала создайте подразделение в разделе «Подразделения → Список подразделений».')];
        }

        $grants = DB::table('dashboard_section_grants')->where('division_id', $division->id)->pluck('section')->all();
        $values = collect(MoonshineUser::DASHBOARD_SECTIONS)->map(
            static fn (string $label, string $key): bool => in_array($key, $grants, true),
        )->all();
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
            Box::make('Просмотр разделов · '.e($division->name), [
                Alert::make(type: 'info')->content('Разрешения действуют для всех пользователей подразделения. Администратор видит все разделы. Назначение форм на эти права не влияет.'),
                FormBuilder::make(route('moonshine.dashboard.grants'))->name('division-dashboard-access')->fields([
                    Hidden::make('_method')->setValue('PUT'),
                    Hidden::make('division_id')->setValue($division->id),
                    Hidden::make('mode')->setValue('all'),
                    ...collect(MoonshineUser::DASHBOARD_SECTIONS)->map(
                        static fn (string $label, string $key) => Switcher::make($label, $key),
                    )->values()->all(),
                ])->fill(old() + $values)->submit('Сохранить доступ'),
            ]),
        ];
    }
}
