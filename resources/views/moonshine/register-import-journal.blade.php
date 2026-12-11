@php
    $time = static fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value, 'UTC')->timezone('Europe/Moscow')->format('d.m.Y H:i:s') : '—';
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
                        @foreach (\App\Services\Dashboard\ServiceKpiRegister::MONTHS as $month)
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
                <thead><tr>
                    <th scope="col">Раздел и файл</th><th scope="col">Период</th><th scope="col">Инициатор</th>
                    <th scope="col">Запуск и режим</th><th scope="col">Статус</th><th scope="col">Начало (МСК) и длительность</th>
                    @foreach ($results as $label)<th scope="col">{{ $label }}, строк</th>@endforeach
                </tr></thead>
                <tbody>
                    @forelse ($runs as $attempt)
                        @php
                            $summary = $summaries->get($attempt->id, collect());
                            $first = $summary->min('first_period');
                            $last = $summary->max('last_period');
                            $formatPeriod = static fn ($period) => sprintf('%02d.%04d', $period % 100, intdiv($period, 100));
                        @endphp
                        <tr>
                            <td>{{ $selects['dataset'][1][$attempt->dataset] }}<br>
                                <a href="{{ url()->query($pageUrl, ['run' => $attempt->id]) }}" class="link">{{ $attempt->filename ?: 'Попытка №'.$attempt->id }}</a>
                            </td>
                            <td>
                                @if ($first)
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
                            @foreach ($results as $key => $label)<td>{{ $summary->firstWhere('result', $key)->quantity ?? 0 }}</td>@endforeach
                        </tr>
                    @empty
                        <tr><td colspan="10">По этим фильтрам загрузок нет.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $runs->links() }}
    @else
        <a href="{{ url()->query($pageUrl, ['dataset' => $run->dataset]) }}" class="btn">К журналу</a>
        <a href="{{ app(\App\MoonShine\Pages\EquipmentImportPage::class)->getUrl() }}" class="btn">К загрузке оборудования</a>
        <dl>
            <dt>Раздел и источник</dt><dd>{{ $selects['dataset'][1][$run->dataset] }} · {{ $run->source }}</dd>
            <dt>Файл</dt><dd>{{ $run->filename ?? '—' }}@if ($run->file_size !== null) · {{ $run->file_size }} байт @endif</dd>
            <dt>SHA-256</dt><dd class="break-all">{{ $run->sha256 ?? '—' }}</dd>
            <dt>Указанный год</dt><dd>{{ $run->report_year ?? '—' }}</dd>
            <dt>Инициатор</dt><dd>{{ $run->operator_name ?? ($run->trigger === 'automatic' ? 'Система' : '—') }}@if ($run->operator_id) (№{{ $run->operator_id }})@endif</dd>
            <dt>Способ запуска и режим</dt><dd>{{ $selects['trigger'][1][$run->trigger] }} · {{ $selects['mode'][1][$run->mode] ?? '—' }}</dd>
            <dt>Начало и окончание (МСК)</dt><dd>{{ $time($run->started_at) }} · {{ $time($run->finished_at) }}</dd>
            <dt>Длительность</dt><dd>{{ $run->finished_at ? (strtotime($run->finished_at) - strtotime($run->started_at)).' с' : '—' }}</dd>
            <dt>Статус</dt><dd>{{ $selects['status'][1][$run->status] }}</dd>
            <dt>Последний подтверждённый этап</dt>
            <dd>{{ ['registered' => 'Попытка зарегистрирована', 'validated' => 'Проверены параметры и файл', 'read' => 'Книга прочитана', 'completed' => 'Итог зафиксирован'][$run->stage] }}</dd>
            <dt>Редакция публикации</dt><dd>{{ $run->revision ?? '—' }}</dd>
        </dl>

        @if ($run->status === 'running')
            <x-moonshine::alert type="warning">Окончание не зафиксировано. Загрузка может ещё обрабатываться.</x-moonshine::alert>
        @elseif ($run->status === 'succeeded' && $run->revision === null)
            <x-moonshine::alert type="info">В этой попытке новые данные не опубликованы.</x-moonshine::alert>
        @endif
        @if ($run->revision !== null && $currentRevision > (int) $run->revision)
            <x-moonshine::alert type="info">В разделе появилась более новая редакция. Значения выбранной публикации доступны в истории строки.</x-moonshine::alert>
        @endif
        @if ($run->revision !== null)
            @foreach ($periods as $year)
                <a class="btn" href="{{ route('dashboard.equipment', ['year' => $year]) }}">Текущие данные за {{ $year }} г.</a>
            @endforeach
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

        <form action="{{ $pageUrl }}" method="GET" class="space-y-3">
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
                <thead><tr><th scope="col">Период</th><th scope="col">Цех</th><th scope="col">Лист и координаты</th><th scope="col">Результат</th><th scope="col">Редакция</th></tr></thead>
                <tbody>
                    @forelse ($items as $row)
                        <tr>
                            <td>{{ $row->month ? sprintf('%02d.%04d', $row->month, $row->year) : ($row->year ?? '—') }}</td>
                            <td>{{ $row->item_key ?? '—' }}</td>
                            <td>{{ $row->sheet ?? '—' }}@if ($row->row_number) · строка {{ $row->row_number }} @endif @if ($row->cell) · {{ $row->cell }} @endif</td>
                            <td>
                                {{ $row->result === 'rejected' && !$row->row_number ? 'Ошибка книги' : $results[$row->result] }}
                                @if ($row->reason === 'first_year') · первая загрузка за год @endif
                                @if ($row->reason === 'new_period') · новый месяц @endif
                                @if ($row->reason === 'new_key') · новый цех в опубликованном месяце @endif
                                @if ($row->reason === 'unchanged') · значения совпали @endif
                                @if ($row->reason === 'different') · значения отличаются, оставлены прежние @endif
                                @if ($row->message)<br>{{ $row->message }}@endif
                            </td>
                            <td>
                                @if ($row->history_revision)
                                    <a class="link" href="{{ url()->query($pageUrl, ['run' => $run->id, 'item' => $row->id, 'page' => $items->currentPage(), ...\Illuminate\Support\Arr::only($filters, ['result'])]) }}">Редакция {{ $row->history_revision }}</a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5">{{ $run->status === 'running' ? 'Детали ещё не зафиксированы.' : 'Нет деталей с выбранным результатом.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $items->links() }}
    @endif
</div>
