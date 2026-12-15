@php
    $published = $sheets->where('status', 'published')->count();
    $rejected = $sheets->where('status', 'rejected')->count();
    $state = $attempt->status ?? ($run?->finished_at ? ($rejected ? ($published ? 'partial' : 'failed') : 'succeeded') : 'running');
    $resultType = ['failed' => 'error', 'partial' => 'warning', 'succeeded' => $published ? 'success' : 'info'][$state] ?? 'warning';
@endphp
<div class="space-y-4">
    @if ($attempt && !$attempt->finished_at)
        <x-moonshine.import-run-status :run="$attempt->id" :state="$state" :stage="$attempt->stage" :attempts="$attempt->attempts"
            :processed="$sheets->count()" :total="$attempt->row_count">Книга ССЗ.</x-moonshine.import-run-status>
    @elseif ($run)
        <x-moonshine::alert class="import-result" :type="$resultType" role="status">
            {{ ['succeeded' => 'Книга обработана.', 'partial' => 'Книга обработана частично.', 'failed' => 'Импорт завершён с ошибкой.'][$state] ?? 'Обработка книги не завершена.' }}
            <a class="underline" href="#ssz-import-result">Результаты попытки</a>
        </x-moonshine::alert>
    @endif

    <x-moonshine.import-form
        id="ssz"
        :action="route('moonshine.ssz-import.store')"
        :template-url="route('moonshine.ssz-import.template')"
        history-url="#ssz-import-history"
        :max-mib="intdiv(\App\Services\Dashboard\ImportFiles::SSZ_MAX_BYTES, 1024 * 1024)"
        unit="Один лист на отчётный день"
        submit-label="Загрузить и опубликовать новые дни"
    >
        Укажите полную дату в ячейке A1 и сохраните все строки цехов. Ранее опубликованные дни пропускаются. Ошибка в одном листе позволяет обработать остальные листы.
        <x-slot:details>
            <p>Книгу XLS сначала сохраните в Excel как XLSX.</p>
        </x-slot:details>
        <x-slot:links>
            <a class="btn" href="{{ url()->query($journalUrl, ['dataset' => 'ssz']) }}">Общий журнал загрузок</a>
        </x-slot:links>
    </x-moonshine.import-form>

    @if($run)
        <section id="ssz-import-result" class="space-y-3">
            <h3 class="font-semibold">Результаты загрузки {{ $run->source_file }}</h3>
            <p>{{ $run->operator_name }} · {{ $run->started_at }} (UTC)@if(!$run->finished_at) · Загрузка не завершена @endif</p>
            @if ($attempt)
                <p><a class="link" href="{{ url()->query($journalUrl, ['run' => $attempt->id]) }}">Попытка №{{ $attempt->id }} в общем журнале</a></p>
            @endif
            @include('moonshine.ssz-import-sheets', [
                'sszUrl' => $pageUrl, 'sszRun' => $run->id, 'processing' => $attempt && !$attempt->finished_at,
                'total' => $run->finished_at ? ($attempt->row_count ?? null) : null,
            ])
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

    <section id="ssz-import-history" class="space-y-3">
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
