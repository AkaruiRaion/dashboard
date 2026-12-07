<div class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
    <div class="flex flex-wrap items-center gap-3">
        <a class="btn btn-primary" href="{{ url()->query($url, $listFilters + ['create' => 1]) }}">
            <x-moonshine::icon icon="plus" />
            Добавить двигатель
        </a>
        @if($canImport)
            <a class="btn" href="{{ $importUrl }}">
                <x-moonshine::icon icon="document-arrow-up" />
                Импортировать Excel
            </a>
            <a class="btn" href="{{ route('moonshine.map.template') }}">
                <x-moonshine::icon icon="arrow-down-tray" />
                Скачать примерный шаблон XLSX
            </a>
        @endif
    </div>

        <x-moonshine::off-canvas name="engine-register-filters" title="Фильтры">
            <x-slot:toggler class="btn btn-secondary">
                <x-moonshine::icon icon="adjustments-horizontal" /> Фильтры
                @if($fleet !== null || $perPage !== 30)<x-moonshine::badge>{{ (int) ($fleet !== null) + (int) ($perPage !== 30) }}</x-moonshine::badge>@endif
            </x-slot:toggler>
            <form method="get" action="{{ $url }}" class="space-y-4">
                <input type="hidden" name="search" value="{{ $search }}">
        <div>
            <label for="engine-fleet" class="form-label">Состав парка</label>
            <select class="form-select" id="engine-fleet" name="fleet">
                <option value="">Все двигатели</option>
                <option value="active" @selected($fleet === 'active')>В эксплуатации</option>
                <option value="archived" @selected($fleet === 'archived')>Архив</option>
            </select>
        </div>
        <div>
            <label for="engine-page-size" class="form-label">На странице</label>
            <select class="form-select" id="engine-page-size" name="per_page">
                @foreach([30, 50, 100] as $size)
                    <option value="{{ $size }}" @selected($perPage === $size)>{{ $size }}</option>
                @endforeach
            </select>
        </div>
                <button class="btn btn-primary" type="submit">Применить</button>
                <a class="btn" href="{{ url()->query($url, ['search' => $search]) }}">Сбросить фильтры</a>
            </form>
        </x-moonshine::off-canvas>
    </div>

    @if($rows->isEmpty())
        <p>{{ $rows->total() ? 'На этой странице нет записей.' : 'Двигатели по выбранным условиям не найдены.' }}</p>
        @if($rows->total())<a class="btn" href="{{ $rows->url(1) }}">На первую страницу</a>@endif
    @else
        @unless($rows->hasPages())<p class="text-sm">Двигателей найдено {{ $rows->total() }}</p>@endunless
        <x-moonshine::table>
                <x-slot:thead>
                    <tr><th scope="col">Двигатель</th><th scope="col">Место</th><th scope="col">Страна или регион</th><th scope="col">Наработка</th><th scope="col">Статус</th><th scope="col">Действие</th></tr>
                </x-slot:thead>
                <x-slot:tbody>
                    @foreach($rows as $row)
                        <tr>
                            <th scope="row">{{ $row->engine }}</th>
                            <td>{{ $row->place }}</td>
                            <td>{{ $row->region ?? '—' }}@if($row->city)<span class="block text-sm">{{ $row->city }}</span>@endif</td>
                            <td>{{ $row->runtime === null ? '—' : number_format($row->runtime, 0, ',', ' ') }}</td>
                            <td><x-moonshine::badge :color="$row->active ? 'success' : 'secondary'">{{ $row->active ? 'В эксплуатации' : 'Архив' }}</x-moonshine::badge></td>
                            <td><a class="btn" href="{{ url()->query($url, $listFilters + ['edit' => $row->id]) }}" aria-label="Открыть двигатель {{ $row->engine }}">Открыть</a></td>
                        </tr>
                    @endforeach
                </x-slot:tbody>
        </x-moonshine::table>
        @if($rows->hasPages())
            <nav aria-label="Страницы реестра">
                {!! \MoonShine\Crud\Components\Paginator::make($rows) !!}
            </nav>
        @endif
    @endif
</div>
