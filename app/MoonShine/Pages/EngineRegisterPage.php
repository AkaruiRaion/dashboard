<?php

declare(strict_types=1);

namespace App\MoonShine\Pages;

use App\Services\Dashboard\EngineRegister;
use App\Services\Dashboard\RegisterWorkbook;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use MoonShine\Crud\Components\Layout\Search;
use MoonShine\Laravel\MoonShineAuth;
use MoonShine\Laravel\Pages\Page;
use MoonShine\UI\Components\FlexibleRender;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Fields\Hidden;

class EngineRegisterPage extends Page
{
    public const array LIST_FILTERS = [
        'search' => ['nullable', 'string', 'max:255'],
        'fleet' => ['nullable', 'in:active,archived'],
        'page' => ['nullable', 'integer', 'min:1'],
        'per_page' => ['nullable', 'integer', 'in:30,50,100'],
    ];

    public function getTitle(): string
    {
        return 'Реестр двигателей';
    }

    public function getBreadcrumbs(): array
    {
        $trail = [app(DataImportPage::class)->getUrl() => 'Импорт данных'];
        $subpage = match (true) {
            $this->isImport() => 'Загрузка из Excel',
            request()->filled('edit') => 'Редактирование двигателя',
            request()->boolean('create') => 'Добавить двигатель',
            default => null,
        };
        if ($subpage === null) {
            return $trail + ['#' => $this->getTitle()];
        }

        return $trail + [
            url()->query($this->getUrl(), request()->only(array_keys(self::LIST_FILTERS))) => $this->getTitle(),
            '#' => $subpage,
        ];
    }

    public function importUrl(array $query = []): string
    {
        return url()->query($this->getUrl(), ['import' => 1, ...$query]);
    }

    private function isImport(): bool
    {
        return request()->boolean('import') || request()->filled('import_preview');
    }

    public function registerSearch(): ?Search
    {
        if ($this->isImport() || request()->filled('edit') || request()->boolean('create')) {
            return null;
        }

        return Search::make(action: $this->getUrl(), placeholder: 'Номер, место, регион или город')
            ->enabled()
            ->modifyForm(fn ($form) => $form->fields([
                ...$form->getFields(),
                Hidden::make('fleet')->setValue(request()->query('fleet')),
                Hidden::make('per_page')->setValue(request()->query('per_page', 30)),
            ]));
    }

    protected function components(): iterable
    {
        $user = MoonShineAuth::getGuard()->user();
        abort_unless($user?->canEnterEngineRegister(), 403);
        if ($this->isImport()) {
            abort_unless($user->isSuperUser(), 403);

            return $this->importComponents($user->getKey());
        }

        $filter = request()->validate(self::LIST_FILTERS + ['edit' => ['nullable', 'integer', 'min:1'], 'create' => ['nullable', 'boolean']]);
        $listFilters = Arr::only($filter, array_keys(self::LIST_FILTERS));
        $url = $this->getUrl();

        if (isset($filter['edit']) || request()->boolean('create')) {
            $edit = isset($filter['edit']) ? DB::table('engine_register')->where('id', $filter['edit'])->firstOrFail() : null;

            return [Box::make($edit ? 'Двигатель '.$edit->engine : 'Добавить двигатель', [
                FlexibleRender::make(view('moonshine.engine-register-edit', [
                    'edit' => $edit,
                    'listUrl' => url()->query($url, $listFilters),
                    'action' => route($edit ? 'moonshine.map.update' : 'moonshine.map.create', $edit ? ['id' => $edit->id, ...$listFilters] : $listFilters),
                    'places' => DB::table('engine_register')->distinct()->orderBy('place')->pluck('place'),
                    'regions' => DB::table('engine_register')->whereNotNull('region')->distinct()->orderBy('region')->pluck('region'),
                    'versions' => $edit ? app(EngineRegister::class)->history($edit) : [],
                    'fields' => RegisterWorkbook::fields('map'),
                    'areas' => EngineRegister::AREAS,
                ])),
            ])];
        }

        $search = $filter['search'] ?? '';
        $fleet = $filter['fleet'] ?? null;
        $canImport = $user->isSuperUser();
        $perPage = (int) ($filter['per_page'] ?? 30);
        $query = DB::table('engine_register')->orderByDesc('id')
            ->when($fleet !== null, fn ($query) => $query->where('active', $fleet === 'active'))
            ->when($search !== '', fn ($query) => $query->whereAny(['engine', 'place', 'region', 'city'], 'like', '%'.$search.'%'));

        return [FlexibleRender::make(view('moonshine.engine-register', [
            'rows' => $query->paginate($perPage)->appends(Arr::except($listFilters, ['page']))->onEachSide(1),
            'importUrl' => $this->importUrl($listFilters),
            ...compact('url', 'search', 'fleet', 'listFilters', 'canImport', 'perPage'),
        ]))];
    }

    private function importComponents(int $operatorId): array
    {
        $data = request()->validate(self::LIST_FILTERS + ['import_preview' => ['nullable', 'uuid'], 'changes_page' => ['nullable', 'integer', 'min:1']]);
        $previewId = $data['import_preview'] ?? null;
        $preview = $previewId ? request()->session()->cache()->get('engine-register-import.'.$previewId) : null;
        $preview = ($preview['operator_id'] ?? null) === $operatorId ? $preview : null;
        $filters = Arr::only($data, array_keys(self::LIST_FILTERS));
        $changes = null;
        if ($preview && $preview['changes']) {
            $page = min((int) ($data['changes_page'] ?? 1), (int) ceil(count($preview['changes']) / 30));
            $changes = new LengthAwarePaginator(
                array_slice($preview['changes'], ($page - 1) * 30, 30), count($preview['changes']), 30, $page,
                ['path' => $this->getUrl(), 'pageName' => 'changes_page', 'query' => ['import' => 1, 'import_preview' => $previewId, ...$filters]],
            );
        }

        $import = Box::make('Загрузка реестра из Excel', [FlexibleRender::make(view('moonshine.engine-register-import', [
            'fields' => RegisterWorkbook::fields('map') + ['active' => 'Состав парка'],
            'areas' => EngineRegister::AREAS,
            'url' => $this->importUrl($filters),
            'listUrl' => url()->query($this->getUrl(), $filters),
            'previewAction' => route('moonshine.map.import.preview', $filters),
            'publishAction' => route('moonshine.map.import.publish', $filters),
            ...compact('previewId', 'preview', 'changes'),
        ]))]);

        if ($preview) {
            return [$import];
        }

        return [$import, Box::make('Журнал публикаций', [FlexibleRender::make(view('moonshine.engine-register-imports', [
            'imports' => app(EngineRegister::class)->imports()->onEachSide(1),
        ]))])];
    }
}
