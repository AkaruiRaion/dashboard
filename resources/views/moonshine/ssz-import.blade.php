@php($statuses = ['published' => 'Опубликован', 'skipped' => 'День уже опубликован', 'empty' => 'Пустая заготовка', 'rejected' => 'Отклонён'])
<div class="space-y-4">
    <p>Один лист на отчётный день. Укажите полную дату в заголовке A1 и сохраните все строки цехов. Ошибка в одном листе не останавливает загрузку остальных.</p>
    <a class="btn" href="{{ route('moonshine.ssz-import.template') }}">Скачать шаблон XLSX</a>
    <form method="post" action="{{ route('moonshine.ssz-import.store') }}" enctype="multipart/form-data" class="space-y-3">
        @csrf
        <label class="form-label" for="ssz-workbook">Книга ССЗ</label>
        <x-moonshine::form.input type="file" id="ssz-workbook" name="workbook" accept=".xlsx" required aria-describedby="ssz-workbook-help" />
        <p id="ssz-workbook-help">XLSX, до 8 МиБ. Книгу XLS сначала сохраните в Excel как XLSX.</p>
        @foreach($errors->all() as $error)
            <x-moonshine::alert type="error" role="alert">{{ $error }}</x-moonshine::alert>
        @endforeach
        <button class="btn btn-primary" type="submit">Загрузить и опубликовать новые дни</button>
    </form>

    @if($run)
        <section class="space-y-3">
            <h3 class="font-semibold">Результаты загрузки {{ $run->source_file }}</h3>
            <p>{{ $run->operator_name }} · {{ $run->started_at }} (UTC)@if(!$run->finished_at) · Загрузка не завершена @endif</p>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Лист</th><th>Отчётная дата</th><th>Результат</th><th>Строки цехов</th><th>Редакция</th><th>Ошибка</th></tr></thead>
                    <tbody>
                        @foreach($sheets as $sheet)
                            <tr>
                                <td>{{ $sheet->sheet }}</td>
                                <td>@if($sheet->report_date)<a class="underline" href="{{ url()->query($pageUrl, ['run' => $run->id, 'date' => $sheet->report_date]) }}">{{ $sheet->report_date }}</a>@else — @endif</td>
                                <td>{{ $statuses[$sheet->status] }}</td><td>{{ $sheet->row_count }}</td><td>{{ $sheet->register_revision ?? '—' }}</td><td>{{ $sheet->error ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="space-y-3">
        <h3 class="font-semibold">Ручное исправление</h3>
        <form method="get" action="{{ $pageUrl }}" class="flex flex-wrap items-end gap-3">
            @if($run)<input type="hidden" name="run" value="{{ $run->id }}">@endif
            <div><label class="form-label" for="ssz-date">Отчётная дата</label><x-moonshine::form.input type="date" id="ssz-date" name="date" :value="$date" required /></div>
            <button type="submit" class="btn">Показать строки</button>
        </form>
        @if($date)
            @if($rows->isEmpty())
                <p>За эту дату нет строк, опубликованных через импорт ССЗ.</p>
            @else
                <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>Подразделение</th><th>План</th><th>Факт</th><th>Редакция</th></tr></thead>
                        <tbody>@foreach($rows as $row)
                            @php($editQuery = array_filter(['row' => $row->id, 'run' => $run?->id]))
                            <tr>
                                <td><a class="underline" href="{{ url()->query($pageUrl, $editQuery) }}">{{ $row->canonical_unit }}</a></td>
                                <td><a class="underline" aria-label="Исправить план · {{ $row->canonical_unit }}" href="{{ url()->query($pageUrl, $editQuery + ['field' => 'plan']) }}">{{ $row->plan ?? '—' }}</a></td>
                                <td><a class="underline" aria-label="Исправить факт · {{ $row->canonical_unit }}" href="{{ url()->query($pageUrl, $editQuery + ['field' => 'fact']) }}">{{ $row->fact ?? '—' }}</a></td>
                                <td>{{ $row->revision }}</td>
                            </tr>
                        @endforeach</tbody>
                    </table>
                </div>
            @endif
        @endif
    </section>

    <section class="space-y-3">
        <h3 class="font-semibold">История загрузок</h3>
        @forelse($runs as $item)
            <p><a class="underline" href="{{ url()->query($pageUrl, ['run' => $item->id]) }}">{{ $item->started_at }} (UTC) · {{ $item->source_file }}</a> · {{ $item->operator_name }}</p>
        @empty
            <p>Книги ССЗ ещё не загружались.</p>
        @endforelse
        @if($runs->hasPages())
            <nav aria-label="Страницы истории загрузок">{!! \MoonShine\Crud\Components\Paginator::make($runs) !!}</nav>
        @endif
    </section>
</div>
