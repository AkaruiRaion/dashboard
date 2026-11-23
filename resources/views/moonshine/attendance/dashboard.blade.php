@php
    $totals = $summary['totals'];
    $singleDay = $filters['from'] === $filters['to'];
    $unit = $singleDay ? 'чел.' : 'чел.-дн.';
    $number = static fn ($value) => number_format($value, 0, ',', ' ');
@endphp
<section class="attendance-dashboard" aria-label="Обзор посещаемости" data-attendance-dashboard>
    <div class="attendance-kpis">
        <x-moonshine::layout.box>
            <x-moonshine::metrics.value title="Явка к плану" :value="$totals['rate'] === null ? '—' : number_format($totals['rate'], 1, ',', ' ').'%'" />
            <x-moonshine::progress-bar :value="$totals['rate'] ?? 0" color="primary" />
        </x-moonshine::layout.box>
        <x-moonshine::layout.box>
            <x-moonshine::metrics.value :title="'Вышли на работу, '.$unit" :value="$totals['reports'] ? $number($totals['actual']) : '—'" />
            <p class="attendance-caption">План: {{ $totals['reports'] ? $number($totals['plan']) : '—' }} {{ $unit }}</p>
        </x-moonshine::layout.box>
        <x-moonshine::layout.box>
            <x-moonshine::metrics.value :title="'Всего неявок, '.$unit" :value="$totals['reports'] ? $number($totals['absent']) : '—'" />
            <p class="attendance-caption">Разница между планом и явкой</p>
        </x-moonshine::layout.box>
        <x-moonshine::layout.box>
            <x-moonshine::metrics.value :title="'Неявки без причины, '.$unit" :value="$totals['reports'] ? $number($totals['unexcused']) : '—'" />
            <p class="attendance-caption">{{ $totals['absent'] > 0 ? number_format(100 * $totals['unexcused'] / $totals['absent'], 1, ',', ' ').'% всех неявок' : 'По данным заполненных форм' }}</p>
        </x-moonshine::layout.box>
    </div>wwwww

    @if ($summary['drafts'] || $summary['invalid'])
        <x-moonshine::alert type="warning" role="status">
            @if ($summary['drafts']) Черновиков вне расчёта: <strong>{{ $summary['drafts'] }}</strong>. @endif
            @if ($summary['invalid']) Отчётов с неполными или противоречивыми показателями вне расчёта: <strong>{{ $summary['invalid'] }}</strong>. @endif
        </x-moonshine::alert>
    @endif

    @if ($totals['reports'] === 0)
        <x-moonshine::layout.box title="За этот период пока нет заполненных данных">
            <p>Выберите другие даты или завершите заполнение формы явочной численности.</p>
        </x-moonshine::layout.box>
    @else
        <div class="attendance-charts">
            <x-moonshine::layout.box :title="$singleDay ? 'Явка за день' : 'Как менялась явка'">
                <p class="attendance-caption">{{ $singleDay ? 'Сопоставление плановой и фактической численности, чел.' : 'Численность за день, чел. Нажмите на точку графика, чтобы открыть выбранный день.' }}</p>
                <div data-attendance-chart="trend" class="attendance-chart" role="img" aria-label="План и фактическая явка по дням. Числа доступны в таблице по дням."></div>
            </x-moonshine::layout.box>
            <x-moonshine::layout.box title="Из чего складывается план">
                @if ($totals['plan'] > 0)
                    <div data-attendance-chart="composition" class="attendance-chart" role="img" aria-label="Явка {{ $totals['actual'] }}, прочие неявки {{ $totals['other'] }}, без причины {{ $totals['unexcused'] }}."></div>
                @else
                    <p class="attendance-caption">План равен нулю — доли не рассчитываются.</p>
                @endif
            </x-moonshine::layout.box>
            <x-moonshine::layout.box title="Где ниже явка к плану, %" class="attendance-ranking-panel">
                <p class="attendance-caption">До 12 подразделений с наименьшей явкой. Нажмите на полосу для подробного просмотра. Все подразделения — в таблице ниже.</p>
                @if (count($chartData['divisions']))
                    <div data-attendance-chart="ranking" class="attendance-chart" role="img" aria-label="Сравнение процента явки по подразделениям. Числа доступны в таблице по подразделениям."></div>
                @else
                    <p class="attendance-caption">Нет подразделений с ненулевым планом.</p>
                @endif
            </x-moonshine::layout.box>
        </div>
        <div class="attendance-chart-error" hidden role="status">
            <x-moonshine::alert type="warning">Графики не удалось загрузить. Все показатели доступны в таблицах ниже.</x-moonshine::alert>
        </div>
        <noscript><x-moonshine::alert>Включите JavaScript для графиков. Таблицы доступны ниже.</x-moonshine::alert></noscript>
        <script type="application/json" data-attendance-chart-data>{!! \Illuminate\Support\Js::encode($chartData) !!}</script>
    @endif
    <!-- <div class="attendance-method">
        <strong>Как читать показатели</strong>
        <p>За несколько дней численность суммируется в человеко-днях: один сотрудник за пять дней даёт пять человеко-дней. Это не число уникальных сотрудников. Процент явки рассчитан от общего плана, а не как среднее процентов подразделений.</p>
        <p>Прочие неявки = все неявки − неявки без причины. Дни без заполненных отчётов не считаются нулевой явкой. Состав отчитавшихся подразделений может меняться — проверяйте число отчётов в детализации. Производственный календарь не используется.</p>
    </div> -->
</section>
