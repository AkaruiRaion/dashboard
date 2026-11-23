<div class="enterprise-calendar">
    @if (session('calendar_success'))
        <x-moonshine::alert type="success">{{ session('calendar_success') }}</x-moonshine::alert>
    @endif
    @if ($errors->any())
        <x-moonshine::alert type="error">{{ $errors->first() }}</x-moonshine::alert>
    @endif

    <nav class="enterprise-calendar-nav" aria-label="Выбор года">
        @if ($year > $minYear)
            <a class="btn" href="{{ $yearUrl($year - 1) }}" aria-label="Предыдущий год, {{ $year - 1 }}">← {{ $year - 1 }}</a>
        @endif
        <form method="get" action="{{ $pageUrl }}">
            <label for="calendar-year">Год</label>
            <input class="form-input" id="calendar-year" type="number" name="year" value="{{ $year }}" min="{{ $minYear }}" max="{{ $maxYear }}" required>
            <button class="btn" type="submit">Открыть</button>
        </form>
        @if ($year < $maxYear)
            <a class="btn" href="{{ $yearUrl($year + 1) }}" aria-label="Следующий год, {{ $year + 1 }}">{{ $year + 1 }} →</a>
        @endif
    </nav>

    @if ($years)
        <div class="enterprise-calendar-years">
            <span>Годы в календаре</span>
            @foreach ($years as $existingYear)
                <a href="{{ $yearUrl($existingYear) }}" @if ($existingYear === $year) aria-current="page" @endif>{{ $existingYear }}</a>
            @endforeach
        </div>
    @endif

    <form method="post" action="{{ route('moonshine.dashboard.calendar') }}" x-data="{ working: {{ $workingDays }} }"
          x-on:change="working = $el.querySelectorAll('input[type=checkbox]:checked').length">
        @csrf
        <input type="hidden" name="year" value="{{ $year }}">
        <h2>{{ $year }} год</h2>
        @if ($savedDays === $totalDays)
            <p>Год сохранён. Календарь открыт для просмотра.</p>
        @else
            <p>Отмечены рабочие дни пятидневки. Нажмите на дату, чтобы учесть праздники и переносы по графику предприятия.</p>
            @if ($savedDays)
                <p>Ранее сохранённые даты закреплены. Можно заполнить оставшиеся дни.</p>
            @endif
        @endif
        <div class="enterprise-calendar-summary">
            <p aria-live="polite">Рабочих дней <b x-text="working">{{ $workingDays }}</b> · Выходных <b x-text="{{ $totalDays }} - working">{{ $totalDays - $workingDays }}</b></p>
            @if ($savedDays < $totalDays)
                <button class="btn btn-primary" type="submit">Сохранить календарь на {{ $year }} год</button>
                <small>После сохранения год доступен только для просмотра.</small>
            @endif
        </div>
        <div class="quality-calendar-months">
            @foreach ($months as $name => $days)
                <section class="quality-calendar-month" aria-label="{{ $name }}">
                    <h3>{{ $name }}</h3>
                    <div class="quality-calendar-week" aria-hidden="true">
                        @foreach (['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $weekday)
                            <span>{{ $weekday }}</span>
                        @endforeach
                    </div>
                    <div class="quality-calendar-days">
                        @foreach ($days as $day)
                            <label class="enterprise-calendar-day" @if ($loop->first) style="grid-column-start: {{ $day['weekday'] }}" @endif>
                                <input type="checkbox" name="working_dates[]" value="{{ $day['date'] }}" aria-label="{{ $day['label'] }}, рабочий день"
                                       @checked($day['working']) @disabled($day['locked'])>
                                <span>{{ $day['day'] }}</span>
                            </label>
                            @if ($savedDays < $totalDays && $day['locked'] && $day['working'])
                                <input type="hidden" name="working_dates[]" value="{{ $day['date'] }}">
                            @endif
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    </form>
</div>
