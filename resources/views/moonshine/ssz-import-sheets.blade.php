@php
    $statuses = ['published' => 'Опубликован', 'skipped' => 'День уже опубликован', 'empty' => 'Пустая заготовка', 'rejected' => 'Отклонён'];
    $counts = $sheets->countBy('status');
@endphp
@foreach ($workbookErrors as $message)
    <x-moonshine::alert type="error">{{ $message }}</x-moonshine::alert>
@endforeach
@if ($sheets->isNotEmpty() || !$processing)
    <p>@if ($processing) На момент открытия страницы. @endif
        Опубликовано дней: {{ $counts->get('published', 0) }}. Отклонено листов: {{ $counts->get('rejected', 0) }}.
        Пропущено дней: {{ $counts->get('skipped', 0) }}. Заготовок: {{ $counts->get('empty', 0) }}.</p>
@endif
@if (($total ?? null) !== null)
    <p>Зафиксировано результатов: {{ $sheets->count() }} из {{ $total }}.</p>
@endif
@if ($sheets->isNotEmpty())
    <x-moonshine::table>
        <x-slot:thead>
            <tr><th>Лист</th><th>Отчётная дата</th><th>Результат</th><th>Строки цехов</th><th>Редакция</th><th>Диагностика</th></tr>
        </x-slot:thead>
        <x-slot:tbody>
            @foreach ($sheets as $sheet)
                <tr>
                    <td>{{ $sheet->sheet }}</td>
                    <td>
                        @if ($sheet->status === 'published')
                            <a class="underline" href="{{ url()->query($sszUrl, ['run' => $sszRun, 'date' => $sheet->report_date]) }}">{{ $sheet->report_date }}</a>
                        @else
                            {{ $sheet->report_date ?? '—' }}
                        @endif
                    </td>
                    <td>{{ $statuses[$sheet->status] }}</td><td>{{ $sheet->row_count }}</td>
                    <td>{{ $sheet->register_revision ?? '—' }}</td><td>{{ $sheet->error ?? '—' }}</td>
                </tr>
            @endforeach
        </x-slot:tbody>
    </x-moonshine::table>
@endif
