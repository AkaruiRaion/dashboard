@php
    $attendance = $statistics['attendance'];
    $totals = $attendance['totals'];
    $quality = $statistics['quality'];
    $number = static fn ($value) => number_format($value, 0, ',', ' ');
    $unit = $filters['from'] === $filters['to'] ? 'чел.' : 'чел.-дн.';
@endphp
<div class="home-overview">
    <x-moonshine::layout.box title="Явка" class="home-panel">
        <div class="home-headline">
            <div>
                <p class="home-caption">Явка к плану</p>
                <strong class="home-number">{{ $totals['rate'] === null ? '—' : number_format($totals['rate'], 1, ',', ' ').'%' }}</strong>
            </div>
            <p class="home-caption">{{ $attendance['days_with_data'] }} дней с данными<br>{{ $totals['reports'] }} заполненных отчётов</p>
        </div>
        @if($totals['rate'] !== null)
            <x-moonshine::progress-bar :value="min(100, max(0, $totals['rate']))" color="primary" />
        @endif
        <dl class="home-stats">
            @foreach(['actual' => 'Вышли на работу', 'absent' => 'Всего неявок', 'unexcused' => 'Без причины'] as $key => $label)
                <div><dt>{{ $label }}</dt><dd>{{ $totals['reports'] ? $number($totals[$key]) : '—' }} <small>{{ $unit }}</small></dd></div>
            @endforeach
        </dl>
        <p class="home-caption">План: {{ $totals['reports'] ? $number($totals['plan']).' '.$unit : 'нет данных' }}. Явка = Σ явки / Σ плана × 100%.</p>
        @if($attendance['drafts'] || $attendance['invalid'])
            <p class="home-caption">Вне расчёта: черновиков — {{ $attendance['drafts'] }}, некорректных отчётов — {{ $attendance['invalid'] }}.</p>
        @endif
        <x-moonshine::link-button :href="$attendanceUrl">Подробнее о явке</x-moonshine::link-button>
    </x-moonshine::layout.box>
    <x-moonshine::layout.box title="Качество" class="home-panel">
        <div class="home-headline">
            <div>
                <p class="home-caption">Записей в формах</p>
                <strong class="home-number">{{ $quality['reports'] ? $number($quality['total']) : '—' }}</strong>
            </div>
            <p class="home-caption">{{ $quality['with_records'] }} дней с записями<br>{{ $quality['reports'] }} заполненных отчётов</p>
        </div>
        <dl class="home-stats">
            @foreach($quality['categories'] as $key => $count)
                <div><dt>{{ config('data_entry.forms.quality_daily.tables.'.$key.'.title') }}</dt><dd>{{ $quality['reports'] ? $number($count) : '—' }}</dd></div>
            @endforeach
        </dl>
        <p class="home-caption">{{ $quality['reports'] ? 'Число строк в заполненных отчётах, включая мероприятия; не количество изделий.' : 'Отсутствие данных не означает отсутствие проблем.' }}</p>
        <x-moonshine::link-button :href="$qualityUrl">Подробнее о качестве</x-moonshine::link-button>
    </x-moonshine::layout.box>
    <x-moonshine::layout.box title="Охрана труда — всё предприятие" class="home-safety">
        <div class="home-headline">
            <div class="home-safety-value">
                <strong class="home-number">{{ $injury['days'] === null ? '—' : $number($injury['days']) }}</strong>
                <span>Дней с последней травмы</span>
            </div>
            <p class="home-caption">
                @if($injury['days'] === null)
                    Показатель ещё не заполнен. Внесите данные в форму «Дни с последней травмы».
                @else
                    На {{ \Carbon\CarbonImmutable::parse($injury['date'])->format('d.m.Y') }} · увеличивается автоматически<br>
                    Последние данные: {{ \Carbon\CarbonImmutable::parse($injury['reported_at'])->format('d.m.Y') }}
                @endif
            </p>
        </div>
    </x-moonshine::layout.box>
</div>
