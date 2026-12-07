<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import AttendancePair from '../../Components/Dashboard/AttendancePair.vue';
import { count, dateLabel, percent } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({
    cards: Array, meetingDate: String, sszDate: String, today: String, reportsUrl: String, filters: Object, errors: Object,
    divisionOptions: Array, roleOptions: Array, archiveMeetings: Array, publishedMeetingDates: Array, coverage: Object, overviewUrl: String,
});
const meetings = computed(() => {
    const dates = new Map(props.archiveMeetings.map(meeting => [meeting.date, meeting]));
    for (const date of props.publishedMeetingDates) {
        if (!dates.has(date)) dates.set(date, { date, formal_reports: null });
    }
    return [...dates.values()].sort((first, second) => first.date.localeCompare(second.date));
});
const months = ['Янв', 'Фев', 'Мар', 'Апр', 'Май', 'Июн', 'Июл', 'Авг', 'Сен', 'Окт', 'Ноя', 'Дек'];
const pluralReports = new Intl.PluralRules('ru');
const reportNoun = { one: 'доклад', few: 'доклада', many: 'докладов', other: 'доклада' };
const statusLabel = {
    no_data: 'Нет данных',
    pending: 'Ожидается публикация',
    incomplete: 'Неполные данные',
    overdue: 'Просрочено',
    conflict: 'Конфликт данных',
    missing_plan: 'Нет плана',
    missing_fact: 'Нет факта',
    complete: 'Данные полные',
};
const completion = metric => metric.percent === null ? '—' : percent(metric.fact, metric.plan);
const sourceLabel = source => [source.file, source.sheet, source.row == null ? null : 'строка ' + source.row, source.revision ? 'ручная редакция ' + source.revision : null].filter(Boolean).join(' · ') || source.id;
</script>

<template>
    <Head title="Доклады" />
    <DashboardLayout>
        <div class="attendance reports">
            <Link :href="overviewUrl" class="reports-back">← Назад</Link>
            <h1>Доклады</h1>
            <nav v-if="meetings.length" class="v35-timeline" aria-label="Даты совещаний">
                <Link v-for="meeting in meetings" :key="meeting.date" as="button" type="button"
                    :href="reportsUrl" :data="{ ...filters, date: meeting.date }" preserve-state
                    :class="{ active: meetingDate === meeting.date }" :aria-current="meetingDate === meeting.date ? 'date' : undefined"
                    :aria-label="'Совещание ' + dateLabel(meeting.date)">
                    <b>{{ meeting.date.slice(-2) }}</b>
                    <span>{{ months[Number(meeting.date.slice(5, 7)) - 1] }}</span>
                    <small v-if="meeting.formal_reports !== null">{{ meeting.formal_reports }} {{ reportNoun[pluralReports.select(meeting.formal_reports)] }}</small>
                    <small v-else>Опубликовано</small>
                </Link>
            </nav>
            <header class="v35-archive-head">
                <h2>Селектор {{ dateLabel(meetingDate) }}</h2>
            </header>
            <form :action="reportsUrl" method="get" class="v31-filters">
                <label>Дата совещания
                    <input type="date" name="date" :value="meetingDate" min="1000-01-01" :max="today" required>
                </label>
                <label>Подразделение
                    <select name="division" :value="filters.division">
                        <option value="">Все подразделения</option>
                        <option v-for="division in divisionOptions" :key="division" :value="division">{{ division }}</option>
                    </select>
                </label>
                <label v-if="roleOptions.length">Роль докладчика
                    <select name="role" :value="filters.role">
                        <option value="">Все роли</option>
                        <option v-for="role in roleOptions" :key="role" :value="role">{{ role }}</option>
                    </select>
                </label>
                <button type="submit">Показать</button>
                <Link v-if="filters.division || filters.role" :href="reportsUrl" :data="{ date: meetingDate }"
                    as="button" type="button">Все докладчики</Link>
            </form>
            <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
            <details class="v36-collapse">
                <summary>Опубликовано докладов {{ coverage.published }} из {{ coverage.expected }}</summary>
                <div class="v31-table">
                    <table aria-label="Публикация докладов">
                        <thead><tr><th scope="col">Подразделение / докладчик</th><th scope="col">Статус</th><th scope="col">Обновление (МСК)</th><th scope="col">Опубликовал</th></tr></thead>
                        <tbody>
                            <tr v-for="row in coverage.rows" :key="row.id">
                                <th scope="row">{{ row.division }}<small v-if="row.role">{{ row.role }}</small></th>
                                <td>{{ row.published ? 'Опубликован' : 'Текст не добавлен' }}</td>
                                <td>{{ row.publishedAt ?? '—' }}</td>
                                <td>{{ row.publisher ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>
            <p v-if="!sszDate" class="reports-notice">Предыдущие отчётные сутки не определены по календарю предприятия.</p>
            <p v-if="!cards.length" class="empty-selection">Нет карточек по выбранным фильтрам.</p>

            <div class="reports-grid" :key="meetingDate">
                <article v-for="card in cards" :key="card.id" class="v31-panel report-card">
                    <header>
                        <div>
                            <h3>{{ card.division }}</h3>
                            <p v-if="card.role">{{ card.role }}</p>
                        </div>
                    </header>
                    <div class="report-summary">
                        <section>
                            <h4>Явка · {{ dateLabel(meetingDate) }}</h4>
                            <AttendancePair v-if="card.attendance.status === 'complete'"
                                :plan="card.attendance.plan" :fact="card.attendance.fact" />
                            <template v-else>
                                <span class="report-muted">{{ statusLabel[card.attendance.status] ?? statusLabel.no_data }}</span>
                                <small v-if="card.attendance.plan != null || card.attendance.fact != null">
                                    План {{ count(card.attendance.plan) }} · факт {{ count(card.attendance.fact) }}
                                </small>
                            </template>
                            <small v-if="card.attendance.unexcused != null">Без уважительной причины {{ count(card.attendance.unexcused) }}</small>
                            <small v-if="card.attendance.source">Опубликованная форма явки · {{ card.attendance.source }}</small>
                        </section>
                        <section>
                            <h4>ССЗ<template v-if="sszDate"> · {{ dateLabel(sszDate) }}</template></h4>
                            <span v-if="card.ssz.status === 'not_applicable'" class="report-muted">Цеха ССЗ не указаны</span>
                            <span v-else-if="!sszDate" class="report-muted">Дата ССЗ недоступна</span>
                            <template v-else>
                                <template v-if="card.ssz.status === 'complete'">
                                    <b class="report-ssz-value">{{ completion(card.ssz) }}</b>
                                    <small v-if="card.ssz.percent === null">Процент не рассчитан</small>
                                    <small>План {{ count(card.ssz.plan) }} · факт {{ count(card.ssz.fact) }}</small>
                                </template>
                                <b v-else>Неполные данные</b>
                                <ul class="report-shops" aria-label="ССЗ по цехам">
                                    <li v-for="row in card.ssz.rows" :key="row.unit">
                                        <b>{{ row.unit }}</b>
                                        <template v-if="card.ssz.rows.length > 1 || card.ssz.status !== 'complete'">
                                            <small>План {{ count(row.plan) }} · факт {{ count(row.fact) }}</small>
                                            <small v-if="row.percent !== null">Выполнение {{ completion(row) }}</small>
                                        </template>
                                        <small v-if="row.status !== 'complete'">{{ statusLabel[row.status] }}</small>
                                        <small v-for="source in row.sources" :key="source.id">{{ sourceLabel(source) }}</small>
                                    </li>
                                </ul>
                            </template>
                        </section>
                        <section class="report-theses">
                            <h4>Ключевое дополнительно</h4>
                            <p v-if="card.theses" class="report-text">{{ card.theses }}</p>
                            <p v-else class="report-muted">{{ card.fullText ? 'Тезисы не добавлены' : 'Текст не добавлен' }}</p>
                            <small v-if="card.thesesSource">
                                Тезисы · {{ card.thesesSource.file }} · редакция {{ card.thesesSource.revision }}
                            </small>
                            <small v-if="card.fullTextSource">
                                Подробный доклад · {{ card.fullTextSource.file }} · редакция {{ card.fullTextSource.revision }}
                            </small>
                        </section>
                    </div>
                    <details class="report-full">
                        <summary><span class="report-expand">Развернуть весь доклад</span><span class="report-collapse">Свернуть доклад</span><span aria-hidden="true"> ▾</span></summary>
                        <p v-if="card.fullText" class="report-full-text report-text">{{ card.fullText }}</p>
                        <p v-else class="report-full-text report-muted">Полный текст доклада не добавлен.</p>
                    </details>
                </article>
            </div>
        </div>
    </DashboardLayout>
</template>

<style src="../../../css/attendance-dashboard.css"></style>

<style scoped>
.reports-back {
    display: inline-block;
    margin-bottom: 12px;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: 7px;
    background: var(--panel);
    color: var(--ink);
    text-decoration: none;
}
.reports-back:hover { border-color: var(--blue); }
.reports-notice { margin-bottom: 16px; }
.reports-grid { display: grid; gap: 16px; }
.reports-grid > .report-card + .report-card { margin: 0; }
.report-card { border-top: 3px solid #9172ca; }
.report-card > header {
    display: flex;
    align-items: start;
    justify-content: space-between;
    gap: 12px;
    padding: 17px 20px;
    border-bottom: 1px solid var(--line);
    background: color-mix(in srgb, #9172ca 4%, var(--panel));
}
.report-card > header h3 { margin: 0 0 4px; font-size: 18px; font-weight: 700; }
.report-card > header p { color: var(--muted); font-size: 12px; }
.report-summary {
    display: grid;
    grid-template-columns: minmax(160px, .85fr) minmax(140px, .65fr) minmax(240px, 2fr);
    align-items: start;
    gap: 20px;
    padding: 18px 22px;
}
.report-summary section { min-width: 0; }
.report-summary h4 {
    margin: 0 0 10px;
    color: var(--muted);
    font-size: 12px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .6px;
}
.report-summary section > small, .report-shops small {
    display: block;
    margin-top: 5px;
    color: var(--muted);
    overflow-wrap: anywhere;
}
.report-ssz-value { color: var(--blue); font-size: 26px; }
.report-shops { list-style: none; margin: 8px 0 0; padding: 0; }
.report-shops li + li { margin-top: 8px; }
.report-theses p, .report-full-text { font-size: 13px; line-height: 1.55; }
.report-muted { color: var(--muted); }
.report-text { white-space: pre-wrap; overflow-wrap: anywhere; }
.report-full { border-top: 1px solid var(--line); }
.report-full > summary {
    padding: 14px 22px;
    color: var(--blue);
    font-size: 13px;
    font-weight: 750;
    list-style: none;
}
.report-full > summary::-webkit-details-marker { display: none; }
.report-full > summary:focus-visible { outline-offset: -3px; }
.report-full[open] > summary, .report-full > summary:hover { background: var(--panel-soft); }
.report-full[open] .report-expand, .report-full:not([open]) .report-collapse { display: none; }
.report-full-text { padding: 14px 22px 18px; }
@media (max-width: 900px) {
    .report-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .report-theses { grid-column: 1 / -1; }
}
@media (max-width: 760px) {
    .report-card > header { padding: 14px; }
}
@media (max-width: 650px) {
    .report-summary { gap: 15px; padding: 14px; }
    .report-full > summary, .report-full-text { padding-inline: 14px; }
}
</style>
