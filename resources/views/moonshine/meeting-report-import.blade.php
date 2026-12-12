@if ($status = session('meeting_report_status'))
    <x-moonshine::alert class="import-result" :type="$status['published'] > 0 ? 'success' : 'warning'" role="status">
        Совещание {{ \Carbon\CarbonImmutable::parse($status['date'])->format('d.m.Y') }}.
        @if ($status['published'] === 0 && $status['unchanged'] === 0)
            В книге нет заполненных текстов.
        @else
            Опубликовано карточек: {{ $status['published'] }}. Без изменений: {{ $status['unchanged'] }}.
        @endif
        <a class="underline" href="#meeting-report-history">К журналу редакций</a>
        · <a class="underline" href="{{ route('dashboard.reports', ['date' => $status['date']]) }}">Открыть доклады</a>
    </x-moonshine::alert>
@endif

<x-moonshine.import-form
    id="meeting-report"
    :action="route('moonshine.meeting-reports.store')"
    :template-url="route('moonshine.meeting-reports.template')"
    history-url="#meeting-report-history"
    unit="Одна книга на дату совещания"
>
    Используйте строки участников из шаблона ({{ $participantCount }}). Сохраните заголовки и коды участников. Объедините выступления каждого участника в одной строке.

    <x-slot:details>
        <dl class="meeting-report-cells">
            <dt>B1</dt><dd>Дата совещания (ДД.ММ.ГГГГ)</dd>
            <dt>C</dt><dd>Ключевые тезисы</dd>
            <dt>D</dt><dd>Подробный доклад</dd>
        </dl>
        <p>Тезисы и доклад можно публиковать по отдельности. При повторной загрузке пустые ячейки сохраняют предыдущий текст.</p>
    </x-slot:details>
</x-moonshine.import-form>
