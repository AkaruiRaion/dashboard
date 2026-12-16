@if ($dataset === 'cash-flow' && ($result = session('cash_result')))
    <x-moonshine::alert class="import-result" :type="$result['errors'] ? 'warning' : 'success'" role="status">
        <strong>{{ \App\MoonShine\Pages\RegisterImportJournalPage::STATUSES[$result['status']] }}</strong>
        @foreach ($result['summary'] as $line)
            <p>{{ $line }}</p>
        @endforeach
        <a class="link" href="{{ url()->query(app(\App\MoonShine\Pages\RegisterImportJournalPage::class)->getUrl(), ['run' => $result['id']]) }}">Открыть журнал загрузки</a>
    </x-moonshine::alert>
@endif
@if ($status = session('register_import_status'))
    <x-moonshine::alert class="import-result" type="success" icon="check-circle" role="status">{{ $status }}</x-moonshine::alert>
@endif

<x-moonshine.import-form
    id="register-import"
    :action="route('moonshine.register-import.store', ['dataset' => $dataset])"
    :submit-label="$queued ? 'Загрузить в очередь' : 'Загрузить и опубликовать'"
    :template-url="route('moonshine.register-import.template', ['dataset' => $dataset, ...$context])"
    :history-url="in_array($dataset, ['equipment', 'kpi', 'cash-flow'], true)
        ? url()->query(app(\App\MoonShine\Pages\RegisterImportJournalPage::class)->getUrl(), ['dataset' => $dataset])
        : null"
    :unit="match ($dataset) {
        'cash-flow' => 'Месяц, начало года или проектный годовой лист',
        'kpi', 'equipment' => 'Один или несколько месяцев одного года',
    }"
>
    @switch($dataset)
        @case('cash-flow') Выберите рабочую книгу с месячными листами или скачайте годовой шаблон «Данные ДДС». Для остатков начало года сверяется по всем листам года. @break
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
                    <label class="form-label" for="register-import-context">Отчётный год</label>
                    <input class="form-input" id="register-import-context" type="number" name="year" required min="1900" max="9998" value="{{ $context['year'] }}">
                </div>
                <button type="submit" class="btn">Применить</button>
                <p class="import-help">Шаблон и загрузка используют {{ $context['year'].' год' }}.</p>
            </form>
        </x-slot:context>
        <x-slot:hiddenFields>
            @foreach ($context as $key => $value)
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endforeach
        </x-slot:hiddenFields>
    @endif

    <x-slot:parameters>
        @if ($dataset === 'cash-flow')
            <div class="import-field" x-data="{ format: @js(old('format', 'flows')) }">
                <label class="form-label" for="cash-format">Формат книги</label>
                <select class="form-select" id="cash-format" name="format" x-model="format">
                    @foreach (['flows' => 'ДДС — приход и расход', 'balances' => 'ДДС — остатки денежных средств', 'project' => 'Проектный годовой шаблон'] as $key => $label)
                        <option value="{{ $key }}" @selected(old('format', 'flows') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <label class="form-label" x-show="format !== 'project'" for="cash-month">Месяц</label>
                <select class="form-select" id="cash-month" name="month" x-show="format !== 'project'" x-bind:disabled="format === 'project'">
                    <option value="">Все обнаруженные месяцы</option>
                    @foreach (\App\Services\Dashboard\CashFlowImport::MONTHS as $number => $name)
                        @if ($number)
                            <option value="{{ $number }}" @selected((int) old('month') === $number)>{{ $name }}</option>
                        @endif
                    @endforeach
                </select>
            </div>
        @endif
        @if ($dataset === 'equipment')
            <div class="import-field">
                <label class="form-label" for="register-import-year">Отчётный год</label>
                <input class="form-input" id="register-import-year" type="number" name="year" required min="1900" max="9998" value="{{ old('year', $context['year']) }}">
            </div>
        @endif
        @include('moonshine.import-mode', [
            'skip' => $dataset === 'cash-flow'
                ? 'Заполняет только пустые значения.'
                : ($dataset === 'kpi' ? 'Заполняет новые и пустые значения, сохраняет ранее внесённые.' : 'Добавляет новые записи, сохраняет существующие.'),
            'replace' => $dataset === 'cash-flow'
                ? 'Обновляет заполненные суммы выбранных месяцев. Только годовой шаблон заменяет весь год, включая пустые ячейки.'
                : ($dataset === 'kpi' ? 'Обновляет совпавшие значения, переданные в книге.' : 'Добавляет новые записи и обновляет совпавшие.'),
        ])
    </x-slot:parameters>
</x-moonshine.import-form>
