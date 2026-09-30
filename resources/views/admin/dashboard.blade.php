@php
    $dashboard = $dashboard ?? [];
@endphp

@vite([
    'resources/css/app.css',
    'resources/js/app.js',
])

<div
    class="op-dashboard"
    x-data
>
    {{-- HEADER --}}
    <div class="op-dashboard__header">

        <div>
            <div class="op-dashboard__eyebrow">
                ОПЕРАТИВНАЯ ОБСТАНОВКА
            </div>

            <h1 class="op-dashboard__title">
                Производственный dashboard
            </h1>

            <div class="op-dashboard__updated">
                Данные на {{ $dashboard['updated_at'] ?? '—' }}
            </div>
        </div>

        <div class="op-dashboard__actions">
            <button
                type="button"
                class="op-dashboard__filter"
            >
                <span>Сегодня</span>
                <span>⌄</span>
            </button>

            <button
                type="button"
                class="op-dashboard__refresh"
                onclick="window.location.reload()"
            >
                ↻
                <span>Обновить</span>
            </button>
        </div>

    </div>


    {{-- KPI --}}
    <section class="op-kpi-grid">

        @foreach($dashboard['kpi'] ?? [] as $kpi)

            <article
                class="op-kpi op-kpi--{{ $kpi['status'] }}"
                data-kpi="{{ $kpi['key'] }}"
            >

                <div class="op-kpi__top">

                    <div class="op-kpi__title">
                        {{ $kpi['title'] }}
                    </div>

                    <div class="op-kpi__icon">
                        @switch($kpi['icon'])
                            @case('factory')
                                🏭
                                @break

                            @case('chart')
                                📈
                                @break

                            @case('users')
                                👥
                                @break

                            @case('quality')
                                ✓
                                @break

                            @case('warning')
                                !
                                @break

                            @default
                                •
                        @endswitch
                    </div>

                </div>

                <div class="op-kpi__value">
                    {{ $kpi['value'] }}
                    <span>{{ $kpi['unit'] }}</span>
                </div>

                <div class="op-kpi__meta">

                    <div>
                        План:
                        <strong>{{ $kpi['plan'] }}</strong>
                    </div>

                    <div>
                        Факт:
                        <strong>{{ $kpi['fact'] }}</strong>
                    </div>

                    <div class="op-kpi__delta">
                        {{ $kpi['delta'] }}
                    </div>

                </div>

            </article>

        @endforeach

    </section>


    {{-- MAIN CHART --}}
    <section class="op-card op-card--main">

        <div class="op-card__header">

            <div>
                <h2>Выполнение производственного плана</h2>

                <p>
                    Динамика выполнения за текущий месяц
                </p>
            </div>

            <button class="op-card__link">
                Подробнее →
            </button>

        </div>

        <div
            id="monthly-plan-chart"
            class="op-chart op-chart--large"
        ></div>

    </section>


    {{-- TWO COLUMN --}}
    <section class="op-grid op-grid--2">

        {{-- PRODUCTION --}}
        <article class="op-card">

            <div class="op-card__header">

                <div>
                    <h2>Производство по подразделениям</h2>
                    <p>Суточное выполнение</p>
                </div>

                <span class="op-card__badge">
                    сегодня
                </span>

            </div>

            <div
                id="production-chart"
                class="op-chart op-chart--medium"
            ></div>

        </article>


        {{-- EMERGENCY --}}
        <article class="op-card">

            <div class="op-card__header">

                <div>
                    <h2>Аварийные задания</h2>
                    <p>Состояние текущих заданий</p>
                </div>

                <span class="op-status op-status--danger">
                    2 просрочено
                </span>

            </div>

            <div
                id="emergency-chart"
                class="op-chart op-chart--medium"
            ></div>

        </article>

    </section>


    {{-- BOTTOM GRID --}}
    <section class="op-grid op-grid--2">

        {{-- PROBLEMS --}}
        <article class="op-card">

            <div class="op-card__header">

                <div>
                    <h2>Проблемные вопросы</h2>

                    <p>
                        Вопросы, требующие управленческого решения
                    </p>
                </div>

                <span class="op-problem-counter">
                    {{ count($dashboard['problems'] ?? []) }}
                </span>

            </div>


            <div class="op-problems">

                @foreach($dashboard['problems'] ?? [] as $problem)

                    <div class="op-problem">

                        <div class="op-problem__priority
                            op-problem__priority--{{ $problem['priority'] }}">
                        </div>

                        <div class="op-problem__body">

                            <div class="op-problem__title">
                                {{ $problem['title'] }}
                            </div>

                            <div class="op-problem__meta">
                                {{ $problem['department'] }}
                                ·
                                {{ $problem['responsible'] }}
                            </div>

                        </div>

                        <div class="op-problem__right">

                            <div class="op-problem__deadline">
                                {{ $problem['deadline'] }}
                            </div>

                            <div class="
                                op-problem__status
                                op-problem__status--{{ $problem['priority'] }}
                            ">
                                {{ $problem['status'] }}
                            </div>

                        </div>

                    </div>

                @endforeach

            </div>

        </article>


        {{-- QUICK STATUS --}}
        <article class="op-card">

            <div class="op-card__header">

                <div>
                    <h2>Сводка состояния</h2>

                    <p>
                        Ключевые зоны внимания
                    </p>
                </div>

            </div>


            <div class="op-status-list">

                <div class="op-status-row">

                    <div>
                        <span class="op-status-dot op-status-dot--success"></span>
                        Производство
                    </div>

                    <strong>94,7%</strong>

                </div>


                <div class="op-status-row">

                    <div>
                        <span class="op-status-dot op-status-dot--warning"></span>
                        Реализация
                    </div>

                    <strong>98,2%</strong>

                </div>


                <div class="op-status-row">

                    <div>
                        <span class="op-status-dot op-status-dot--warning"></span>
                        Численность
                    </div>

                    <strong>97,8%</strong>

                </div>


                <div class="op-status-row">

                    <div>
                        <span class="op-status-dot op-status-dot--danger"></span>
                        Аварийные задания
                    </div>

                    <strong>78,6%</strong>

                </div>


                <div class="op-status-row">

                    <div>
                        <span class="op-status-dot op-status-dot--success"></span>
                        Качество
                    </div>

                    <strong>98,9%</strong>

                </div>

            </div>

        </article>

    </section>

</div>


