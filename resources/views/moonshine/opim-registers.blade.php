@if(session('opim_status'))<p role="status">{{ session('opim_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<nav class="flex flex-wrap gap-2">@foreach($sheets as $item)<a class="btn" href="{{ $pageUrl }}?sheet={{ $item['id'] }}" @if($item['id'] === $sheet['id']) aria-current="page" @endif>{{ $item['name'] }}</a>@endforeach</nav>
<h2>{{ $sheet['name'] }}</h2>
<p>Ежедневное обновление справки · ОПиМ.</p>
<p>{{ count($sheet['rows']) }} позиций · состояние на {{ $sheet['asOf'] }}</p>
@if($entry)
    <h3>{{ $edit ? 'Изменить позицию' : 'Добавить позицию' }}</h3>
    <form action="{{ route('moonshine.opim.save', $sheet['id']) }}" method="POST" class="space-y-4">
        @csrf
        <input type="hidden" name="revision" value="{{ old('revision', $sheet['revision']) }}">
        @if($edit)<input type="hidden" name="position" value="{{ $edit['id'] }}">@endif
        <label>Дата состояния справки <input name="as_of" class="form-input" type="date" required value="{{ old('as_of', $sheet['asOf']) }}"></label>
        <div class="grid gap-3 md:grid-cols-2">
        @foreach($sheet['fields'] as [$key, $label])
            <label>{{ $label }}
                @if($key === 'timing')
                    <select class="form-input" name="values[timing]">@foreach(\App\Services\Dashboard\OpimRegister::TIMING as $code => $text)<option @selected(old('values.timing', \App\Services\Dashboard\OpimRegister::TIMING[$edit['timingOverride314'] ?? '']) === $text)>{{ $text }}</option>@endforeach</select>
                @elseif($key === 'currency')
                    <select class="form-input" name="values[currency]">@foreach(['RUB', 'USD'] as $currency)<option @selected(old('values.currency', $edit['currency'] ?? 'RUB') === $currency)>{{ $currency }}</option>@endforeach</select>
                @elseif(in_array($key, \App\Services\Dashboard\OpimRegister::MONEY, true))
                    <input class="form-input" inputmode="decimal" name="values[{{ $key }}]" value="{{ old('values.'.$key, isset($edit[$key]) && ($key !== 'vat' || $edit['vatMode'] !== 'auto') ? number_format($edit[$key] / 100, 2, '.', '') : '') }}">
                    @if($key === 'vat')<small>Оставьте пустым для авторасчёта в рублях × 1,22.</small>@endif
                @elseif($key === 'comments')
                    <textarea class="form-input" name="values[comments]">{{ old('values.comments', $edit['comments'] ?? '') }}</textarea>
                @else
                    <input class="form-input" name="values[{{ $key }}]" @required($key === 'engine') value="{{ old('values.'.$key, $edit[$key] ?? '') }}">
                @endif
            </label>
        @endforeach
        </div><button class="btn btn-primary" type="submit">Сохранить позицию</button>
        @if($edit)<a href="{{ $pageUrl }}?sheet={{ $sheet['id'] }}">Отмена</a>@endif
    </form>
@endif
@if($import)
    <h3>Импорт Excel</h3>
    <p>Заполните лист «{{ $sheet['name'] }}». Ежедневное обновление ОПиМ. Позиции сопоставляются по обозначению двигателя внутри справки.</p>
    <a class="btn" href="{{ route('dashboard.opim.workbook', $sheet['id']) }}">Скачать таблицу XLSX</a>
    <form action="{{ route('moonshine.opim.import', $sheet['id']) }}" method="POST" enctype="multipart/form-data" class="space-y-4">
        @csrf
        <label>Дата состояния справки <input class="form-input" name="as_of" type="date" required value="{{ old('as_of', $sheet['asOf']) }}"></label>
        @include('moonshine.import-mode')
        <input class="form-input" name="workbook" type="file" accept=".xlsx" required><button class="btn" type="submit">Импортировать позиции</button>
    </form>
@endif
@if($entry)
    <h3>Позиции справки</h3>
    <table class="table"><thead><tr><th>Двигатель</th><th>Заказчик</th><th>Договор</th><th>Состояние</th></tr></thead>
    <tbody>@foreach($sheet['rows'] as $row)<tr><td><a href="{{ $pageUrl }}?{{ http_build_query(['sheet' => $sheet['id'], 'position' => $row['id']]) }}">{{ $row['engine'] }}</a></td><td>{{ $row['customer'] }}</td><td>{{ $row['contract'] }}</td><td>{{ $row['status'] }}</td></tr>@endforeach</tbody></table>
@endif
