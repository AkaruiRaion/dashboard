@if(session('engine_status'))<p role="status">{{ session('engine_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<p>Ежемесячное обновление эксплуатационного реестра · ОСО.</p>
<h2>{{ $edit ? 'Редактировать двигатель' : 'Добавить двигатель' }}</h2>
<form method="post" action="{{ route($edit ? 'moonshine.map.update' : 'moonshine.map.create', $edit ? [$edit->id] : []) }}">
    @csrf
    @if($edit)
        @method('PUT')
        <input type="hidden" name="revision" value="{{ old('revision', $edit->revision) }}">
    @endif
    <div class="grid grid-cols-2 gap-4">
        @foreach(['engine'=>'Номер двигателя', 'runtime'=>'Наработка', 'place'=>'Место', 'region'=>'Страна / регион', 'city'=>'Город / населённый пункт', 'address'=>'Адрес / площадка', 'operator'=>'Эксплуатирующая организация'] as $key=>$label)
            <label>{{ $label }}
                <input class="form-input" name="{{ $key }}" value="{{ old($key, $edit?->{$key}) }}"
                    @if($key === 'runtime') type="number" min="0" max="4294967295" step="1" @else type="text" maxlength="255" @endif
                    @required(in_array($key,['engine','place'])) @if($key === 'region') list="engine-regions" @endif>
            </label>
        @endforeach
        <datalist id="engine-regions">@foreach($regions as $region)<option value="{{ $region }}"></option>@endforeach</datalist>
        <label>Область просмотра
            <select class="form-select" name="area">
                @foreach([''=>'Регион не указан','russia'=>'Россия','foreign'=>'Другие страны'] as $key=>$label)
                    <option value="{{ $key }}" @selected(old('area', $edit?->area) == $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
    </div>
    <button class="btn btn-primary" type="submit">Сохранить</button>
    @if($edit)<a class="btn" href="{{ $url }}">Добавить другой двигатель</a>@endif
</form>
<hr>
<form method="get" action="{{ $url }}"><label>Поиск по номеру или месту <input class="form-input" name="search" value="{{ $search }}"></label> <button class="btn">Найти</button></form>
<table class="table"><thead><tr><th>№</th><th>Двигатель</th><th>Место</th><th>Наработка</th></tr></thead><tbody>
    @forelse($rows as $row)
        <tr><td>{{ $row->id }}</td><td><a href="{{ $url }}?edit={{ $row->id }}">{{ $row->engine }}</a></td><td>{{ $row->place }}</td><td>{{ $row->runtime ?? '—' }}</td></tr>
    @empty<tr><td colspan="4">Нет записей</td></tr>@endforelse
</tbody></table>
@if($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">← Назад</a>@endif
<span>Страница {{ $rows->currentPage() }} / {{ $rows->lastPage() }}</span>
@if($rows->nextPageUrl())<a href="{{ $rows->nextPageUrl() }}">Далее →</a>@endif
