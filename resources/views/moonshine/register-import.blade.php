<div class="space-y-4">
    @if ($status = session('register_import_status'))
        <x-moonshine::alert type="success" role="status">{{ $status }}</x-moonshine::alert>
    @endif
    @if ($errors->any())
        <x-moonshine::alert type="error" role="alert">
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </x-moonshine::alert>
    @endif

    @if ($context && $dataset !== 'equipment')
        <form action="{{ $pageUrl }}" method="GET" class="space-y-3">
            @if ($sheet)
                <label>Справка
                    <select class="form-select" name="sheet">
                        @foreach ($sheets as $item)
                            <option value="{{ $item['id'] }}" @selected($item['id'] === $sheet['id'])>{{ $item['name'] }}</option>
                        @endforeach
                    </select>
                </label>
            @else
                <label>Отчётный год
                    <input class="form-input" type="number" name="year" required min="1900" max="9998" value="{{ $context['year'] }}">
                </label>
            @endif
            <button type="submit" class="btn">Выбрать</button>
        </form>
    @endif

    <p>
        @switch($dataset)
            @case('opim') Справка «{{ $sheet['name'] }}». Совпадения определяются по обозначению двигателя. @break
            @case('cash-flow') Лист «Данные ДДС» за {{ $context['year'] }} год. Замена обновляет весь год, включая пустые ячейки. Пропуск заполняет только пустые значения. @break
            @case('kpi') Лист «Лист1» за {{ $context['year'] }} год. Полностью пустые месяцы пропускаются. @break
            @case('equipment')
                Загрузите книгу ОГМех за один или несколько месяцев выбранного года. В шестиколоночном шаблоне месяц можно указать в каждой строке или в общей ячейке блока. В столбце «Цех» указывайте номер подразделения. В прежнем шаблоне «Оборудование» год берётся из строк книги, а название цеха можно оставить пустым. На дашборде отображается сокращённое название из справочника «Подразделения оборудования», если номер в нём найден.
                @break
        @endswitch
    </p>
    <a class="btn" href="{{ route('moonshine.register-import.template', ['dataset' => $dataset, ...$context]) }}">Скачать шаблон XLSX</a>
    @if (in_array($dataset, ['equipment', 'kpi'], true))
        <a class="btn" href="{{ url()->query(app(\App\MoonShine\Pages\RegisterImportJournalPage::class)->getUrl(), $dataset === 'equipment' ? ['dataset' => $dataset] : []) }}">История раздела</a>
        @if ($dataset === 'kpi')
            <p>Журнал сейчас содержит попытки импорта оборудования. Подключение KPI ожидает согласования правил хранения истории.</p>
        @endif
    @endif

    <form action="{{ route('moonshine.register-import.store', ['dataset' => $dataset]) }}" method="POST" enctype="multipart/form-data" class="space-y-4" data-register-import>
        @csrf
        @if ($dataset === 'equipment')
            <label>Отчётный год
                <input class="form-input" type="number" name="year" required min="1900" max="9998" value="{{ old('year', $context['year']) }}">
            </label>
        @else
            @foreach ($context as $key => $value)
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endforeach
        @endif
        @if ($sheet)
            <label>Дата состояния справки
                <input class="form-input" name="as_of" type="date" required value="{{ old('as_of', $sheet['asOf']) }}">
            </label>
        @endif
        <label>Книга XLSX, до 8 МиБ
            <input class="form-input" name="workbook" type="file" accept=".xlsx" required>
        </label>
        @include('moonshine.import-mode')
        <button class="btn btn-primary" type="submit">Загрузить и опубликовать</button>
        <div data-upload-progress hidden>
            <progress aria-label="Передача книги"></progress>
        </div>
        <p data-upload-status role="status"></p>
        <ul data-upload-errors role="alert" hidden></ul>
    </form>
</div>
@vite('resources/js/register-import.js')
