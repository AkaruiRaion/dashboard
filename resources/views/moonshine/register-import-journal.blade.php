@php
    $time = static fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value, 'UTC')->timezone('Europe/Moscow')->format('d.m.Y H:i:s') : '—';
    $months = \App\Services\Dashboard\ServiceKpiRegister::MONTHS;
    $percentage = static fn ($value) => $value === null ? '—' : $value.' %';
    $isSsz = $run?->dataset === 'ssz';
    $isQuality = $run?->dataset === 'quality';
@endphp

<div class="space-y-4">
    @if (!$run)
        <form action="{{ $pageUrl }}" method="GET" class="space-y-3">
            <div class="flex flex-wrap gap-3">
                <label>Имя файла
                    <input class="form-input" type="search" name="filename" maxlength="255" value="{{ $filters['filename'] ?? '' }}">
                </label>
                <label>Отчётный год
                    <input class="form-input" type="number" name="year" min="1900" max="9998" value="{{ $filters['year'] ?? '' }}">
                </label>
                <label>Месяц
                    <select class="form-select" name="month">
                        <option value="">Все</option>
                        @foreach ($months as $month)
                            <option value="{{ $loop->iteration }}" @selected(($filters['month'] ?? null) == $loop->iteration)>{{ $month }}</option>
                        @endforeach
                    </select>
                </label>
                @foreach (['from' => 'Загружено с (МСК)', 'to' => 'Загружено по (МСК)'] as $name => $label)
                    <label>{{ $label }}
                        <input class="form-input" type="date" name="{{ $name }}" value="{{ $filters[$name] ?? '' }}">
                    </label>
                @endforeach
                @foreach ($selects as $name => [$label, $options])
                    <label>{{ $label }}
                        <select class="form-select" name="{{ $name }}">
                            <option value="">Все</option>
                            @foreach ($options as $value => $text)
                                <option value="{{ $value }}" @selected(($filters[$name] ?? null) === $value)>{{ $text }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
            </div>
            <button type="submit" class="btn btn-primary">Найти</button>
            <a href="{{ $pageUrl }}" class="btn">Сбросить</a>
        </form>

        <div class="table-responsive">
            <table class="table">
                <caption>Итоги по строкам реестров, ячейкам KPI и листам ССЗ</caption>
                <thead><tr>
                    <th scope="col">Раздел и файл</th><th scope="col">Период</th><th scope="col">Инициатор</th>
                    <th scope="col">Запуск и режим</th><th scope="col">Статус</th><th scope="col">Начало (МСК) и длительность</th>
                    @foreach ($results as $label)<th scope="col">{{ $label }}</th>@endforeach
                </tr></thead>
                <tbody>
                    @forelse ($runs as $attempt)
                        @php
                            $summary = $summaries->get($attempt->id, collect());
                            $first = $summary->min('first_period');
                            $last = $summary->max('last_period');
                            $formatPeriod = static fn ($period) => $period % 100 === 0 ? 'Начало '.intdiv($period, 100) : sprintf('%02d.%04d', $period % 100, intdiv($period, 100));
                            $isSszAttempt = $attempt->dataset === 'ssz';
                            $sszSummary = $sszSummaries->get($attempt->id, collect())->keyBy('status');
                            $sszFirst = $sszSummary->whereNotNull('first_date')->min('first_date');
                            $sszLast = $sszSummary->max('last_date');
                        @endphp
                        <tr>
                            <td>{{ $selects['dataset'][1][$attempt->dataset] }} {{ $opimSheets->get($attempt->id) }}<br>
                                <a href="{{ url()->query($pageUrl, ['run' => $attempt->id]) }}" class="link">{{ $attempt->filename ?: 'Попытка №'.$attempt->id }}</a>
                                @if ($isSszAttempt && $sszSummary->has('empty'))<br>Заготовок: {{ $sszSummary['empty']->quantity }}@endif
                            </td>
                            <td>
                                @if ($attempt->dataset === 'kpi')
                                    @forelse ($kpiPeriods->get($attempt->id, []) as $period)
                                        {{ sprintf('%02d.%04d', $period->month, $period->year) }}@unless ($loop->last), @endunless
                                    @empty
                                        {{ $attempt->report_year ?? '—' }}
                                    @endforelse
                                @elseif ($attempt->dataset === 'quality')
                                    {{ $attempt->period_from }} – {{ $attempt->period_to }}
                                @elseif ($sszFirst)
                                    {{ $sszFirst }}@if ($sszFirst !== $sszLast) – {{ $sszLast }}@endif
                                @elseif ($first)
                                    {{ $formatPeriod($first) }}@if ($first !== $last) – {{ $formatPeriod($last) }}@endif
                                @else
                                    {{ $attempt->report_year ?? '—' }}
                                @endif
                            </td>
                            <td>{{ $attempt->operator_name ?? ($attempt->trigger === 'automatic' ? 'Система' : '—') }}</td>
                            <td>{{ $selects['trigger'][1][$attempt->trigger] }}<br>{{ $selects['mode'][1][$attempt->mode] ?? '—' }}</td>
                            <td>{{ $selects['status'][1][$attempt->status] }}</td>
                            <td>{{ $time($attempt->started_at) }}<br>
                                @if ($attempt->finished_at)
                                    {{ strtotime($attempt->finished_at) - strtotime($attempt->started_at) }} с
                                @else
                                    —
                                @endif
                            </td>
                            @foreach ($results as $key => $label)
                                <td>{{ $isSszAttempt ? ($sszSummary->get($key === 'added' ? 'published' : $key)->quantity ?? 0) : ($summary->firstWhere('result', $key)->quantity ?? 0) }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="10">По этим фильтрам загрузок нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $runs->links() }}
    @else
        @switch($run->status)
            @case('failed')
                <x-moonshine::alert class="import-result" type="error" role="status">
                    Ошибка импорта. <a class="underline" href="#register-import-details">Посмотреть детали обработки</a>
                </x-moonshine::alert>
                @break
            @case('partial')
                <x-moonshine::alert class="import-result" type="warning" role="status">
                    {{ $isQuality ? 'Выгрузка обработана. Проверьте результат сверки.' : ($isSsz ? 'Книга обработана частично.' : 'Импорт завершён частично. Проверьте отклонённые строки.') }}
                </x-moonshine::alert>
                @break
            @case('queued')
            @case('retrying')
            @case('running')
                @if ($run->operation_id ?? null)
                    <x-moonshine.import-run-status :run="$run->id" :state="$run->status" :stage="$run->stage" :attempts="$run->attempts"
                        :processed="$isSsz ? $sheets->count() : null" :total="$isSsz ? $run->row_count : null" />
                @else
                    <x-moonshine::alert class="import-result" type="warning" role="status">Окончание не зафиксировано. Загрузка может ещё обрабатываться.</x-moonshine::alert>
                @endif
                @break
            @case('succeeded')
                <x-moonshine::alert class="import-result" :type="$run->revision === null || ($isOpim && empty($opim['published'])) ? 'info' : 'success'" role="status">
                    @if ($isQuality)
                        {{ $run->mode === 'check' ? 'Подключение и выгрузка проверены без публикации.' : 'Синхронизация завершена.' }}
                    @else
                        {{ $run->revision === null || ($isOpim && empty($opim['published'])) ? 'В этой попытке новые данные не опубликованы.' : 'Импорт завершён. Данные опубликованы.' }}
                    @endif
                </x-moonshine::alert>
                @break
        @endswitch
        <div class="import-actions">
            <a href="{{ url()->query($pageUrl, ['dataset' => $run->dataset]) }}" class="btn">К журналу</a>
            <a href="{{ $uploadUrl }}" class="btn">{{ $isQuality ? 'К автоматизации' : ($isSsz ? 'К журналу ССЗ' : ($isOpim ? 'К загрузке ОПиМ' : ($isKpi ? 'К загрузке KPI' : ($run->dataset === 'cash-flow' ? 'К загрузке ДДС' : 'К загрузке оборудования')))) }}</a>
        </div>
        <dl>
            <dt>Раздел и источник</dt><dd>{{ $selects['dataset'][1][$run->dataset] }} · {{ $run->source }}</dd>
            @if ($isQuality)
                <dt>Период DATAD</dt><dd>{{ $run->period_from }} – {{ $run->period_to }}</dd>
            @else
                <dt>Файл</dt><dd>{{ $run->filename ?? '—' }}@if ($run->file_size !== null) · {{ $run->file_size }} байт @endif</dd>
                <dt>SHA-256</dt><dd class="break-all">{{ $run->sha256 ?? '—' }}</dd>
                <dt>Указанный год</dt><dd>{{ $run->report_year ?? '—' }}</dd>
            @endif
            <dt>Инициатор</dt><dd>{{ $run->operator_name ?? ($run->trigger === 'automatic' ? 'Система' : '—') }}@if ($run->operator_id) (№{{ $run->operator_id }})@endif</dd>
            <dt>Способ запуска и режим</dt><dd>{{ $selects['trigger'][1][$run->trigger] }} · {{ $selects['mode'][1][$run->mode] ?? '—' }}</dd>
            @if ($run->dataset === 'equipment' && ($run->operation_id ?? null) && $run->trigger === 'automatic' && $run->mode === 'replace')
                <dd>Запрошена замена. Для автоматической загрузки сохраняются прежние значения.</dd>
            @endif
            <dt>Начало и окончание (МСК)</dt><dd>{{ $time($run->started_at) }} · {{ $time($run->finished_at) }}</dd>
            @if ($run->operation_id ?? null)
                <dt>Операция</dt><dd>{{ $run->operation_id }}</dd>
                @if ($run->queued_at)
                    <dt>Постановка в очередь (МСК)</dt><dd>{{ $time($run->queued_at) }}</dd>
                @endif
                <dt>Попыток обработки</dt><dd>{{ $run->attempts }}</dd>
                @if ($run->row_count !== null)
                    <dt>{{ $isQuality ? 'Получено записей MSSQL' : ($isSsz ? 'Листов в книге' : 'Прочитано строк данных') }}</dt><dd>{{ $run->row_count }}</dd>
                @endif
            @endif
            <dt>Длительность</dt><dd>{{ $run->finished_at ? (strtotime($run->finished_at) - strtotime($run->started_at)).' с' : '—' }}</dd>
            <dt>Последний подтверждённый этап</dt>
            <dd>{{ ['registered' => 'Попытка зарегистрирована', 'validated' => 'Проверены параметры и файл', 'read' => $isQuality ? 'Получены строки MSSQL' : ($isSsz ? 'Открыта книга' : 'Книга прочитана'), 'completed' => 'Итог зафиксирован'][$run->stage] }}</dd>
            @unless ($isQuality)
                <dt>{{ $isSsz ? 'Последняя редакция этой загрузки' : 'Редакция публикации' }}</dt><dd>{{ $run->revision ?? '—' }}</dd>
            @endunless
        </dl>

        @if ($isSsz)
            <section id="register-import-details" class="space-y-3">
                @include('moonshine.ssz-import-sheets', [
                    'processing' => !$run->finished_at, 'total' => $run->finished_at ? $run->row_count : null,
                ])
            </section>
        @elseif ($isQuality)
            @include('moonshine.quality-mssql-import-results')
        @elseif ($run->dataset === 'cash-flow')
            <section id="register-import-details" class="space-y-3">
                <div class="import-actions">
                    <a class="btn" href="{{ url()->query($pageUrl, ['run' => $run->id]) }}">Все позиции</a>
                    @foreach ($results as $key => $label)
                        <a class="btn" href="{{ url()->query($pageUrl, ['run' => $run->id, 'result' => $key]) }}">{{ $label }}</a>
                    @endforeach
                </div>
                <div class="overflow-x-auto">
                    <table class="table">
                        <thead><tr><th>Период</th><th>Лист и ячейка</th><th>Статья или банк</th><th>Было / в книге / стало, тыс. руб.</th><th>Результат</th><th>Редакция</th></tr></thead>
                        <tbody>
                            @forelse ($items as $row)
                                <tr>
                                    <td>{{ $row->month === null ? '' : \App\Services\Dashboard\CashFlowImport::MONTHS[$row->month] }} {{ $row->year }}</td>
                                    <td>{{ $row->sheet }} {{ $row->cell }}</td>
                                    <td>{{ $row->item_key }}<br>{{ $row->source_key }}</td>
                                    <td>{{ $row->details['before'] ?? '—' }} / {{ $row->details['incoming'] ?? '—' }} / {{ $row->details['after'] ?? '—' }}</td>
                                    <td>{{ $results[$row->result] }}<br>{{ $row->message ?? $reasons[$row->reason] ?? '' }}</td>
                                    <td>{{ $row->history_revision ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6">Нет позиций с выбранным результатом.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $items->links() }}
            </section>
        @else
        @if ($isOpim)
            <p>{{ \App\Services\Dashboard\OpimRegister::NAMES[$opim['kind'] ?? ''] ?? 'ОПиМ' }} · справка №{{ $opim['registerId'] ?? '—' }} · {{ ['original' => 'Оригинал', 'project' => 'Проектный шаблон'][$opim['format'] ?? ''] ?? '—' }}</p>
            @isset($opim['sheetId'])
                <p>Выбранная справка №{{ $opim['sheetId'] }}.</p>
            @endisset
            @if (isset($opim['inputDate']) || isset($opim['asOf']))
                <p>Дата книги {{ $opim['inputDate'] ?? $opim['asOf'] }}
                    @if (!empty($opim['blocks'])) · {{ implode(' / ', $opim['blocks']) }} @endif
                    · дата справки до загрузки {{ $opim['beforeDate'] ?? '—' }}, после {{ $opim['actualDate'] ?? '—' }}</p>
            @endif
            @if ($relatedOpim)
                @php
                    $relatedUrl = url()->query($pageUrl, ['run' => $relatedOpim['id']]);
                @endphp
                @if (in_array($relatedOpim['status'], ['queued', 'running', 'retrying'], true))
                    <x-moonshine.import-run-status :run="$relatedOpim['id']" :state="$relatedOpim['status']" :stage="$relatedOpim['stage']" :attempts="$relatedOpim['attempts']">
                        <a class="link" href="{{ $relatedUrl }}">Связанная попытка №{{ $relatedOpim['id'] }}</a> ·
                    </x-moonshine.import-run-status>
                @else
                    <p><a class="link" href="{{ $relatedUrl }}">Связанная попытка №{{ $relatedOpim['id'] }}</a> · {{ $selects['status'][1][$relatedOpim['status']] }}.</p>
                    @if (in_array('succeeded', [$run->status, $relatedOpim['status']], true) && in_array('failed', [$run->status, $relatedOpim['status']], true))
                        <p>Одна справка обработана, вторая требует повторной загрузки.</p>
                    @endif
                @endif
            @endif
            @if (!empty($opim['mixed']))
                <p>Часть отличающихся позиций сохранена без изменений. Дата справки не обновлена.</p>
            @endif
            @if (!empty($opim['missing']))
                <p>Отсутствуют в книге, сохранены в справке — {{ implode(', ', $opim['missing']) }}</p>
            @endif
            @if ($register && $run->revision !== null && $register->revision !== (int)$run->revision)
                <x-moonshine::alert type="info">Текущая редакция №{{ $register->revision }} отличается от редакции попытки №{{ $run->revision }}.</x-moonshine::alert>
            @endif
            @if ($register)
                <a class="btn" href="{{ route('dashboard.opim',['year'=>$run->report_year]) }}">Текущая справка за {{ $run->report_year }} г.</a>
            @endif
        @elseif (!$isKpi && $run->revision !== null && $currentRevision > (int) $run->revision)
            <x-moonshine::alert type="info">В разделе появилась более новая редакция. Значения выбранной публикации доступны в истории строки.</x-moonshine::alert>
        @endif
        @if (!$isOpim && $run->revision !== null)
            @foreach ($periods as $year)
                <a class="btn" href="{{ route('dashboard.equipment', ['year' => $year]) }}">Текущие данные за {{ $year }} г.</a>
            @endforeach
        @endif

        @if ($revisions->isNotEmpty())
            <h3>Опубликованные месячные редакции</h3>
            <ul>
                @foreach ($revisions as $revision)
                    <li><a class="link" href="{{ url()->query($pageUrl, ['run' => $run->id, 'revision_month' => $revision->month]) }}#month-revision">
                        {{ $months[$revision->month - 1] }} {{ $revision->year }} · редакция №{{ $revision->version }}
                    </a></li>
                @endforeach
            </ul>
        @endif

        @if ($snapshot)
            <section id="month-revision">
                <h3>Снимок KPI {{ sprintf('%02d.%04d', $snapshot['month'], $snapshot['year']) }} · редакция №{{ $snapshot['version'] }}</h3>
                @foreach ($snapshot['snapshot']['services'] as $group)
                    <details>
                        <summary>{{ $group['name'] }} · {{ $group['group_code'] }}</summary>
                        <x-moonshine::table>
                            <x-slot:thead>
                                <tr><th scope="col">Код</th><th scope="col">Показатель</th><th scope="col">Значение</th></tr>
                            </x-slot:thead>
                            <x-slot:tbody>
                                @foreach ($group['rows'] as $indicator)
                                    <tr><td>{{ $indicator['indicator_code'] }}</td><td>{{ $indicator['name'] }}</td><td>{{ $percentage($indicator['values'][0]) }}</td></tr>
                                @endforeach
                            </x-slot:tbody>
                        </x-moonshine::table>
                    </details>
                @endforeach
            </section>
        @endif

        @if ($history)
            <h3>Цех {{ $item->item_key }} · редакция {{ $item->history_revision }}</h3>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th scope="col">Поле</th><th scope="col">До публикации</th><th scope="col">После публикации</th></tr></thead>
                    <tbody>
                        @foreach (array_intersect_key(\App\Services\Dashboard\RegisterWorkbook::fields('equipment'), array_flip(['unit_label', 'park', 'plan', 'fact', 'unplanned', 'snapshot'])) as $field => $label)
                            <tr><th scope="row">{{ $label }}</th><td>{{ $history['before'][$field] ?? '—' }}</td><td>{{ $history['after'][$field] ?? '—' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <form id="register-import-details" action="{{ $pageUrl }}" method="GET" class="space-y-3">
            <input type="hidden" name="run" value="{{ $run->id }}">
            <label>Результат обработки
                <select class="form-select" name="result">
                    <option value="">Все</option>
                    @foreach ($results as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['result'] ?? null) === $value)>{{ $label }} · {{ $counts[$value] ?? 0 }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="btn">Применить</button>
        </form>

        <div class="table-responsive">
            <table class="table">
                <thead><tr>
                    <th scope="col">Период</th>
                    @if ($isOpim)
                        <th scope="col">Двигатель и данные позиции</th>
                    @elseif ($isKpi)
                        <th scope="col">Подразделение</th><th scope="col">Группа KPI</th><th scope="col">Код и показатель</th>
                        <th scope="col">До публикации</th><th scope="col">После публикации</th>
                    @else
                        <th scope="col">Цех</th>
                    @endif
                    <th scope="col">Лист и координаты</th><th scope="col">Результат</th><th scope="col">Редакция</th>
                </tr></thead>
                <tbody>
                    @forelse ($items as $row)
                        <tr>
                            <td>{{ $row->month ? sprintf('%02d.%04d', $row->month, $row->year) : ($row->year ?? '—') }}</td>
                            @if ($isOpim)
                                <td>
                                    @isset($row->details['engine'])
                                        <strong>{{ $row->details['engine'] }}</strong> · {{ $row->details['currency'] ?? '—' }}<br>
                                        {{ $row->details['customer'] ?? '—' }} · {{ $row->details['contract'] ?? '—' }}<br>
                                        Группа {{ $row->details['group'] ?? '—' }} @if (($row->details['kind'] ?? '')==='operators') {{ $row->details['groupContract'] ?? '' }} @endif<br>
                                        ID {{ $row->details['positionId'] ?? '—' }}
                                        @if (!empty($row->details['coordinates']))
                                            <details><summary>Ячейки</summary>{{ implode(', ', array_unique($row->details['coordinates'])) }}</details>
                                        @endif
                                        @if (!empty($row->details['changes']))
                                            <details>
                                                <summary>{{ $row->result === 'skipped' ? 'Расхождения с книгой' : 'Изменения полей' }}</summary>
                                                @foreach ($row->details['changes'] as $key => $change)
                                                    @php
                                                        $formatValue = static fn ($value) => $value === null || $value === '' ? '—' : (in_array($key,\App\Services\Dashboard\OpimRegister::MONEY,true) ? number_format($value / 100,2,',',' ') : $value);
                                                    @endphp
                                                    <p>{{ $labels[$key] ?? $key }} {{ $row->details['coordinates'][$key] ?? '' }}<br>
                                                        <span style="white-space: pre-wrap">{{ $formatValue($change['before']) }}</span> →
                                                        <span style="white-space: pre-wrap">{{ $key === 'comments' && $change['before'] && $change['after'] === '' ? ($row->result === 'skipped' ? 'нет примечания' : 'комментарий очищен') : $formatValue($change['after']) }}</span>
                                                    </p>
                                                @endforeach
                                            </details>
                                        @endif
                                    @endisset
                                </td>
                            @elseif ($isKpi)
                                @php
                                    $beforeName = $row->details['before_name'] ?? null;
                                    $afterName = $row->details['after_name'] ?? null;
                                    $renamed = $beforeName !== null && $afterName !== null && $beforeName !== $afterName;
                                @endphp
                                <td>{{ implode(', ', $row->details['divisions'] ?? []) ?: '—' }}</td>
                                <td>{{ $row->details['group'] ?? '—' }}@isset($row->details['group_code'])<br>{{ $row->details['group_code'] }}@endisset</td>
                                <td>{{ $row->item_key ?? '—' }}@isset($row->details['name'])<br>{{ $row->details['name'] }}@endisset</td>
                                <td>{{ $percentage($row->details['before'] ?? null) }}@if ($renamed)<br>{{ $beforeName }}@endif</td>
                                <td>{{ $percentage($row->details['after'] ?? null) }}@if ($renamed)<br>{{ $afterName }}@endif</td>
                            @else
                                <td>{{ $row->item_key ?? '—' }}</td>
                            @endif
                            <td>{{ $row->sheet ?? '—' }}@if ($row->row_number) · строка {{ $row->row_number }} @endif @if ($row->cell) · {{ $row->cell }} @endif</td>
                            <td>
                                {{ $row->reason === 'structure' ? 'Ошибка структуры' : ($row->result === 'rejected' && !$row->row_number ? 'Ошибка книги' : $results[$row->result]) }}
                                @isset($reasons[$row->reason]) · {{ $reasons[$row->reason] }} @endisset
                                @if ($row->message)<br>{{ $row->message }}@endif
                            </td>
                            <td>
                                @if ($isKpi && $row->history_revision && $revisions->has($row->month))
                                    <a class="link" href="{{ url()->query($pageUrl, ['run' => $run->id, 'revision_month' => $row->month, 'page' => $items->currentPage(), ...\Illuminate\Support\Arr::only($filters, ['result'])]) }}#month-revision">Редакция №{{ $revisions->get($row->month)->version }}</a>
                                @elseif ($isOpim)
                                    {{ $row->history_revision ?? '—' }}
                                @elseif (!$isKpi && $row->history_revision)
                                    <a class="link" href="{{ url()->query($pageUrl, ['run' => $run->id, 'item' => $row->id, 'page' => $items->currentPage(), ...\Illuminate\Support\Arr::only($filters, ['result'])]) }}">Редакция {{ $row->history_revision }}</a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $isKpi ? 9 : 5 }}">{{ $run->status === 'running' ? 'Детали ещё не зафиксированы.' : 'Нет деталей с выбранным результатом.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $items->links() }}
        @endif
    @endif
</div>
