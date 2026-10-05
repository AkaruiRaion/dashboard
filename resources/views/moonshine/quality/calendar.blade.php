<div class="space-elements" data-quality-calendar>
    <div class="quality-calendar-legend">
        <span><i class="quality-calendar-mark quality-calendar-clear" aria-hidden="true"></i> Нет записей</span>
        <span><i class="quality-calendar-mark quality-calendar-recorded" aria-hidden="true"></i> Есть записи</span>
    </div>
    <p class="form-hint">Цвет зависит от наличия строк в отчётах, включая мероприятия на контроле УТК. Зелёный день также может означать, что отчёт ещё не заполнен. Нажмите на день, чтобы посмотреть записи.</p>
    <div class="quality-calendar-months">
        @foreach($months as $month)
            <section class="quality-calendar-month" aria-label="{{ $month['label'] }}">
                <h3>{{ $month['label'] }}</h3>
                <div class="quality-calendar-week" aria-hidden="true">
                    @foreach(['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $weekday)
                        <span>{{ $weekday }}</span>
                    @endforeach
                </div>
                <div class="quality-calendar-days">
                    @foreach($month['cells'] as $cell)
                        @if($cell === null)
                            <span aria-hidden="true"></span>
                        @elseif($cell['count'] === null)
                            <span class="quality-calendar-day quality-calendar-outside" aria-hidden="true">{{ $cell['number'] }}</span>
                        @else
                            <a href="{{ $dayUrl($cell['date']) }}"
                               @class(['quality-calendar-day', 'quality-calendar-recorded' => $cell['count'] > 0, 'quality-calendar-clear' => $cell['count'] === 0, 'quality-calendar-selected' => $selectedDay === $cell['date']])
                               data-quality-date="{{ $cell['date'] }}" data-quality-count="{{ $cell['count'] }}"
                               @if($selectedDay === $cell['date']) aria-current="date" @endif
                               aria-label="{{ $cell['label'] }}: {{ $cell['count'] > 0 ? 'записей — '.$cell['count'] : 'нет записей' }}"
                               title="{{ $cell['label'] }} · Записей: {{ $cell['count'] }}">
                                <span>{{ $cell['number'] }}</span>
                                <small>{{ $cell['count'] > 0 ? $cell['count'] : '—' }}</small>
                            </a>
                        @endif
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>
</div>
