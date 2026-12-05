<div class="space-y-4">
    @if ($status = session('meeting_report_status'))
        <x-moonshine::alert :type="$status['published'] > 0 ? 'success' : 'default'" role="status">
            Совещание {{ \Carbon\CarbonImmutable::parse($status['date'])->format('d.m.Y') }}.
            @if ($status['published'] === 0 && $status['unchanged'] === 0)
                В книге нет заполненных текстов.
            @else
                Опубликовано карточек: {{ $status['published'] }}. Без изменений: {{ $status['unchanged'] }}.
            @endif
            <a class="underline" href="{{ route('dashboard.reports', ['date' => $status['date']]) }}">Открыть доклады</a>
        </x-moonshine::alert>
    @endif
    <div class="meeting-report-upload">
        <section class="space-y-3">
            <h3 class="font-semibold">Шаблон на одно совещание</h3>
            <p>В книге уже есть строки всех участников ({{ $participantCount }}). Используйте отдельную книгу для каждой даты.</p>
            <dl class="meeting-report-cells">
                <dt>B1</dt><dd>Дата совещания в формате ДД.ММ.ГГГГ</dd>
                <dt>C</dt><dd>Ключевые тезисы</dd>
                <dt>D</dt><dd>Подробный доклад</dd>
            </dl>
            <p>Сохраните заголовки и коды участников. Если участник выступал несколько раз, объедините выступления в одной строке.</p>
            <a class="btn" href="{{ route('moonshine.meeting-reports.template') }}">
                <x-moonshine::icon icon="arrow-down-tray" />
                Скачать шаблон XLSX
            </a>
        </section>
        <section class="space-y-3">
            <h3 class="font-semibold">Публикация</h3>
            <p>Тезисы и подробный доклад можно публиковать по отдельности. При повторной загрузке пустые ячейки сохраняют предыдущий текст. Если в книге есть ошибка, публикация не состоится.</p>
            <form action="{{ route('moonshine.meeting-reports.store') }}" method="POST" enctype="multipart/form-data" class="space-y-3">
                @csrf
                <div class="space-y-2">
                    <label class="form-label" for="meeting-report-workbook">Заполненная книга</label>
                    <x-moonshine::form.input type="file" id="meeting-report-workbook" name="workbook" accept=".xlsx" required
                        aria-describedby="{{ $errors->has('workbook') ? 'meeting-report-format meeting-report-error' : 'meeting-report-format' }}"
                        aria-invalid="{{ $errors->has('workbook') ? 'true' : 'false' }}" />
                    <p id="meeting-report-format" class="text-sm">Формат XLSX, до 8 МБ.</p>
                </div>
                @error('workbook')
                    <x-moonshine::alert id="meeting-report-error" type="error" role="alert">{{ $message }}</x-moonshine::alert>
                @enderror
                <button class="btn btn-primary" type="submit">
                    <x-moonshine::icon icon="document-arrow-up" />
                    Импортировать и опубликовать
                </button>
            </form>
        </section>
    </div>
</div>
