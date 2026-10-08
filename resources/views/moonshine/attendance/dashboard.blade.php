@php
    $totals = $summary['totals'];
    $singleDay = $filters['from'] === $filters['to'];
    $unit = $singleDay ? 'чел.' : 'чел.-дн.';
    $number = static fn ($value) => number_format($value, 0, ',', ' ');
    $periodLabel = \Carbon\CarbonImmutable::parse($filters['from'])->format('d.m.Y')
        . ($singleDay ? '' : ' — '.\Carbon\CarbonImmutable::parse($filters['to'])->format('d.m.Y'));
@endphp
<section class="attendance-dashboard" aria-label="Обзор посещаемости" data-attendance-dashboard>

    <div class="attendance-kpis">
        <article class="attendance-kpi attendance-kpi-teal">
            <span class="attendance-kpi-label">Явка к плану</span>
            <strong>{{ $totals['rate'] === null ? '—' : number_format($totals['rate'], 1, ',', ' ').'%' }}</strong>
            <span>Σ явки / Σ плана × 100%</span>
            <div class="attendance-meter" aria-hidden="true"><i @style(['width: '.($totals['rate'] ?? 0).'%'])></i></div>
        </article>
        <article class="attendance-kpi attendance-kpi-blue">
            <span class="attendance-kpi-label">Вышли на работу</span>
            <strong>{{ $totals['reports'] ? $number($totals['actual']) : '—' }} <small>{{ $unit }}</small></strong>
            <span>План: {{ $totals['reports'] ? $number($totals['plan']) : '—' }} {{ $unit }}</span>
        </article>
        <article class="attendance-kpi attendance-kpi-amber">
            <span class="attendance-kpi-label">Всего неявок</span>
            <strong>{{ $totals['reports'] ? $number($totals['absent']) : '—' }} <small>{{ $unit }}</small></strong>
            <span>Разница между планом и явкой</span>
        </article>
        <article class="attendance-kpi attendance-kpi-rose">
            <span class="attendance-kpi-label">Неявки без причины</span>
            <strong>{{ $totals['reports'] ? $number($totals['unexcused']) : '—' }} <small>{{ $unit }}</small></strong>
            <span>{{ $totals['absent'] > 0 ? number_format(100 * $totals['unexcused'] / $totals['absent'], 1, ',', ' ').'% всех неявок' : 'По данным заполненных форм' }}</span>
        </article>
    </div>

    @if ($summary['drafts'] || $summary['invalid'])
        <div class="attendance-notice" role="status">
            @if ($summary['drafts']) Черновиков вне расчёта: <strong>{{ $summary['drafts'] }}</strong>. @endif
            @if ($summary['invalid']) Отчётов с неполными или противоречивыми показателями вне расчёта: <strong>{{ $summary['invalid'] }}</strong>. @endif
        </div>
    @endif

    @if ($totals['reports'] === 0)
        <div class="attendance-empty">
            <span class="attendance-empty-symbol" aria-hidden="true">—</span>
            <h3>За этот период пока нет заполненных данных</h3>
            <p>Выберите другие даты или завершите заполнение формы явочной численности.</p>
        </div>
    @else
        <div class="attendance-charts">
            <article class="attendance-panel attendance-trend-panel">
                <div class="attendance-panel-heading"><div><span class="attendance-eyebrow">{{ $singleDay ? 'ПЛАН И ФАКТ' : 'ДИНАМИКА' }}</span><h3>{{ $singleDay ? 'Явка за день' : 'Как менялась явка' }}</h3></div><span class="attendance-unit">чел. / день</span></div>
                <p class="attendance-caption">{{ $singleDay ? 'Сопоставление плановой и фактической численности.' : 'Нажмите на точку графика, чтобы открыть выбранный день.' }}</p>
                <div data-attendance-chart="trend" class="attendance-chart" role="img" aria-label="План и фактическая явка по дням. Числа доступны в таблице по дням."></div>
            </article>
            <article class="attendance-panel">
                <div class="attendance-panel-heading"><div><span class="attendance-eyebrow">СТРУКТУРА</span><h3>Из чего складывается план</h3></div></div>
                @if ($totals['plan'] > 0)
                    <div data-attendance-chart="composition" class="attendance-chart" role="img" aria-label="Явка {{ $totals['actual'] }}, прочие неявки {{ $totals['other'] }}, без причины {{ $totals['unexcused'] }}."></div>
                @else
                    <div class="attendance-chart-empty">План равен нулю — доли не рассчитываются.</div>
                @endif
            </article>
            <article class="attendance-panel attendance-ranking-panel">
                <div class="attendance-panel-heading"><div><span class="attendance-eyebrow">ПОДРАЗДЕЛЕНИЯ</span><h3>Где ниже явка к плану</h3></div><span class="attendance-unit">%</span></div>
                <p class="attendance-caption">До 12 подразделений с наименьшей явкой. Нажмите на полосу для подробного просмотра. Все подразделения — в таблице ниже.</p>
                @if (count($chartData['divisions']))
                    <div data-attendance-chart="ranking" class="attendance-chart" role="img" aria-label="Сравнение процента явки по подразделениям. Числа доступны в таблице по подразделениям."></div>
                @else
                    <div class="attendance-chart-empty">Нет подразделений с ненулевым планом.</div>
                @endif
            </article>
        </div>
        <p class="attendance-chart-error" hidden role="status">Графики не удалось загрузить. Все показатели доступны в таблицах ниже.</p>
        <noscript><p class="attendance-notice">Включите JavaScript для графиков. Таблицы доступны ниже.</p></noscript>
        <script type="application/json" data-attendance-chart-data>{!! \Illuminate\Support\Js::encode($chartData) !!}</script>
    @endif
    <!-- <div class="attendance-method">
        <strong>Как читать показатели</strong>
        <p>За несколько дней численность суммируется в человеко-днях: один сотрудник за пять дней даёт пять человеко-дней. Это не число уникальных сотрудников. Процент явки рассчитан от общего плана, а не как среднее процентов подразделений.</p>
        <p>Прочие неявки = все неявки − неявки без причины. Дни без заполненных отчётов не считаются нулевой явкой. Состав отчитавшихся подразделений может меняться — проверяйте число отчётов в детализации. Производственный календарь не используется.</p>
    </div> -->
</section>
