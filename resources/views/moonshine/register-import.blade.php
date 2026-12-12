@if ($status = session('register_import_status'))
    <x-moonshine::alert class="import-result" type="success" icon="check-circle" role="status">{{ $status }}</x-moonshine::alert>
@endif

<x-moonshine.import-form
    id="register-import"
    :action="route('moonshine.register-import.store', ['dataset' => $dataset])"
    :template-url="route('moonshine.register-import.template', ['dataset' => $dataset, ...$context])"
    :history-url="in_array($dataset, ['equipment', 'kpi'], true)
        ? url()->query(app(\App\MoonShine\Pages\RegisterImportJournalPage::class)->getUrl(), ['dataset' => $dataset])
        : null"
    :unit="match ($dataset) {
        'opim' => 'Одна справка на дату состояния',
        'cash-flow' => 'Один отчётный год',
        'kpi', 'equipment' => 'Один или несколько месяцев одного года',
    }"
>
    @switch($dataset)
        @case('opim') Выберите справку, скачайте её шаблон и укажите дату состояния. Совпадения определяются по обозначению двигателя. @break
        @case('cash-flow') Используйте лист «Данные ДДС» из шаблона за выбранный год. @break
        @case('kpi') Заполните значения на листе «Лист1» за выбранный год. Полностью пустые месяцы пропускаются. @break
        @case('equipment') Заполните книгу ОГМех. В столбце «Цех» указывайте номер подразделения. @break
    @endswitch

    @if ($dataset === 'equipment')
        <x-slot:details>
            <details>
                <summary>Как указать месяц и подразделение</summary>
                <p>В шестиколоночном шаблоне укажите месяц в строках или в общей ячейке блока. В прежнем шаблоне «Оборудование» год берётся из строк книги, а название цеха можно оставить пустым. Дашборд показывает сокращённое название из справочника «Подразделения оборудования», если номер найден.</p>
            </details>
        </x-slot:details>
    @else
        <x-slot:context>
            <form action="{{ $pageUrl }}" method="GET" class="import-context">
                <div class="import-field">
                    @if ($sheet)
                        <label class="form-label" for="register-import-context">Справка</label>
                        <select class="form-select" id="register-import-context" name="sheet">
                            @foreach ($sheets as $item)
                                <option value="{{ $item['id'] }}" @selected($item['id'] === $sheet['id'])>{{ $item['name'] }}</option>
                            @endforeach
                        </select>
                    @else
                        <label class="form-label" for="register-import-context">Отчётный год</label>
                        <input class="form-input" id="register-import-context" type="number" name="year" required min="1900" max="9998" value="{{ $context['year'] }}">
                    @endif
                </div>
                <button type="submit" class="btn">Применить</button>
                <p class="import-help">Шаблон и загрузка используют {{ $sheet ? 'справку «'.$sheet['name'].'»' : $context['year'].' год' }}.</p>
            </form>
        </x-slot:context>
        <x-slot:hiddenFields>
            @foreach ($context as $key => $value)
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endforeach
        </x-slot:hiddenFields>
    @endif

    <x-slot:parameters>
        @if ($dataset === 'equipment')
            <div class="import-field">
                <label class="form-label" for="register-import-year">Отчётный год</label>
                <input class="form-input" id="register-import-year" type="number" name="year" required min="1900" max="9998" value="{{ old('year', $context['year']) }}">
            </div>
        @endif
        @if ($sheet)
            <div class="import-field">
                <label class="form-label" for="register-import-as-of">Дата состояния справки</label>
                <input class="form-input" id="register-import-as-of" name="as_of" type="date" required value="{{ old('as_of', $sheet['asOf']) }}">
            </div>
        @endif
        @include('moonshine.import-mode', [
            'skip' => $dataset === 'cash-flow'
                ? 'Заполняет только пустые значения.'
                : ($dataset === 'kpi' ? 'Заполняет новые и пустые значения, сохраняет ранее внесённые.' : 'Добавляет новые записи, сохраняет существующие.'),
            'replace' => $dataset === 'cash-flow'
                ? 'Обновляет весь год, включая пустые ячейки.'
                : ($dataset === 'kpi' ? 'Обновляет совпавшие значения, переданные в книге.' : 'Добавляет новые записи и обновляет совпавшие.'),
        ])
    </x-slot:parameters>
</x-moonshine.import-form>
