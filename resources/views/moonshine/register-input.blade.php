@if(session('register_status'))<p role="status">{{ session('register_status') }}</p>@endif
@if($errors->any())<ul role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<form action="{{ $url }}" method="get" class="space-y-4">
    <label>Раздел <select name="dataset" class="form-select">@foreach($allowed as $key=>$name)<option value="{{ $key }}" @selected($key===$dataset)>{{ $name }}{{ str_ends_with($key,'_entry') ? '' : ' · импорт XLSX' }}</option>@endforeach</select></label>
    @if($grid)
        <label>Год <input type="number" class="form-input" name="year" required min="1900" max="9998" value="{{ $year }}"></label>
        <label>Месяц <select name="month" class="form-select">
            @if($dataset==='cash_entry')<option value="0" @selected($month===0)>На начало года</option>@endif
            @foreach(\App\Services\Dashboard\ServiceKpiRegister::MONTHS as $i=>$name)<option value="{{ $i+1 }}" @selected($i+1===$month)>{{ $name }}</option>@endforeach
        </select></label>
    @endif
    <button class="btn" type="submit">Открыть</button>
</form>
<hr>
<h2>{{ $allowed[$dataset] }}</h2>
<form action="{{ route('moonshine.register.store',$dataset) }}" method="POST" enctype="multipart/form-data" class="space-y-4">
    @csrf
    @if($grid)
        <p>Ежемесячное обновление · {{ $month ? \App\Services\Dashboard\ServiceKpiRegister::MONTHS[$month-1] : 'На начало года' }} {{ $year }} · {{ $dataset==='cash_entry' ? 'тыс. руб.' : '%' }}</p>
        <input type="hidden" name="year" value="{{ $year }}"><input type="hidden" name="month" value="{{ $month }}"><input type="hidden" name="version" value="{{ $grid['version'] }}">
        <table class="table"><thead><tr><th>Показатель</th><th>Значение</th></tr></thead><tbody>
            @foreach($grid['cells'] as $key=>$cell)<tr><td><label for="register-{{ $key }}">{{ $cell['label'] }}</label></td><td><input class="form-input" id="register-{{ $key }}" name="values[{{ $key }}]" inputmode="decimal" value="{{ old('version') === $grid['version'] ? old('values.'.$key,$cell['value']) : $cell['value'] }}"></td></tr>@endforeach
        </tbody></table>
        <button class="btn btn-primary" type="submit">Опубликовать месяц</button>
    @elseif($dataset==='equipment_entry')
        <p>Ежемесячное обновление ОГМех. Укажите показатели одного цеха за месяц. Для частичного месяца можно указать дату среза.</p>
        @foreach(\App\Services\Dashboard\RegisterWorkbook::FIELDS['equipment'] as $key=>$label)
            <label>{{ $label }} <input class="form-input" name="row[{{ $key }}]" type="{{ $key==='snapshot'?'date':'text' }}" value="{{ old('row.'.$key) }}" @required(!in_array($key,['snapshot','fact']))></label>
        @endforeach
        @include('moonshine.import-mode')
        <button class="btn btn-primary">Сохранить запись</button>
    @else
        <p>{{ \App\Services\Dashboard\RegisterWorkbook::FREQUENCY[$dataset] }}. Совпадение определяется по {{ ['ssz'=>'отчётной дате и подразделению','map'=>'номеру двигателя','equipment'=>'году, месяцу и коду цеха','emergency'=>'номеру и дате выдачи задания'][$dataset] }}.</p>
        @if($dataset==='map')<p>Область просмотра: «Россия» или «Другие страны». Если регион неизвестен, оставьте оба поля пустыми.</p>@endif
        @if($dataset==='emergency')<p>Каждую позицию задания укажите в отдельной строке ячейки в формате «объект | количество | единица | срок ГГГГ-ММ-ДД».</p><p>Исходное состояние: {{ implode(', ',\App\Models\EmergencyTask::STATES) }}.</p>@endif
        <a class="btn" href="{{ route('moonshine.register.template',$dataset) }}">Скачать шаблон XLSX</a>
        <label>Заполненный шаблон <input class="form-input" name="workbook" type="file" accept=".xlsx" required></label>
        @include('moonshine.import-mode')
        <button class="btn btn-primary">Загрузить и опубликовать</button>
    @endif
</form>
