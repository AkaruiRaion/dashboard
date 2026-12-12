<div id="meeting-report-history" class="space-y-4">
    <form action="{{ $pageUrl }}" method="get" class="meeting-report-filters">
        <div>
            <label class="form-label" for="meeting-report-date">Дата совещания</label>
            <x-moonshine::form.input type="date" id="meeting-report-date" name="date" :value="$date"
                min="1000-01-01" :max="$today" />
        </div>
        <button class="btn" type="submit">Показать редакции</button>
        @if ($date)
            <a class="btn" href="{{ $pageUrl }}">Все даты</a>
            <a class="btn" href="{{ route('dashboard.reports', ['date' => $date]) }}">Открыть доклады за дату</a>
        @endif
    </form>
    @error('date')
        <x-moonshine::alert type="error" role="alert">{{ $message }}</x-moonshine::alert>
    @enderror
    @if ($revisions->isEmpty())
        @if ($revisions->onFirstPage())
            <p>{{ $date ? 'За указанную дату редакций нет.' : 'Редакций пока нет. Они появятся после первой публикации.' }}</p>
        @else
            <p>На этой странице редакций нет.</p>
        @endif
    @else
        <div class="overflow-x-auto">
            <table class="table" aria-label="Редакции докладов">
                <thead>
                    <tr>
                        <th scope="col">Совещание</th><th scope="col">Докладчик</th><th scope="col">Изменения</th>
                        <th scope="col">Файл и редакция</th><th scope="col">Опубликовал</th><th scope="col">Обновление (МСК)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($revisions as $revision)
                        <tr>
                            <td><a class="underline" href="{{ route('dashboard.reports', ['date' => $revision->meeting_date]) }}">{{ \Carbon\CarbonImmutable::parse($revision->meeting_date)->format('d.m.Y') }}</a></td>
                            <td>{{ $participants[$revision->participant_key]['role'] ?? $participants[$revision->participant_key]['division'] ?? $revision->participant_key }}</td>
                            <td>
                                @if ($revision->changed_theses)
                                    <x-moonshine::badge>Тезисы</x-moonshine::badge>
                                @endif
                                @if ($revision->changed_full_text)
                                    <x-moonshine::badge>Подробный доклад</x-moonshine::badge>
                                @endif
                            </td>
                            <td class="meeting-report-source">{{ $revision->source_file }}<br><small>Редакция № {{ $revision->id }}</small></td>
                            <td>{{ $revision->publisher_name }}</td>
                            <td>{{ \Carbon\CarbonImmutable::parse($revision->published_at)->timezone('Europe/Moscow')->format('d.m.Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($revisions->hasPages())
        <nav aria-label="Страницы журнала редакций">
            {!! \MoonShine\Crud\Components\Paginator::make($revisions) !!}
        </nav>
    @endif
</div>
