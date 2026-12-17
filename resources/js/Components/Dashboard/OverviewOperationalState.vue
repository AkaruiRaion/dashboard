<script setup>
import { computed, ref, watch } from 'vue';
import OverviewCard from './OverviewCard.vue';
import AttendanceRing from './AttendanceRing.vue';
import EmergencyIssuance from './EmergencyIssuance.vue';
import SafetyEventDialog from './SafetyEventDialog.vue';
import SafetyTimeline from './SafetyTimeline.vue';
import OverviewQualityChart from './OverviewQualityChart.vue';
import { count, dateLabel, sszPercent, sszRatio, sszRatioColor } from './attendanceNumbers.js';

defineOptions({ inheritAttrs: false });
const props = defineProps({ attendanceUrl: String, safetyUrl: String, safetyDate: String, safety: Object, sszUrl: String, sszDate: String, ssz: Object,
    qualityUrl: String, qualityDate: String, qualityCount: Number, emergencyUrl: String, emergencyDate: String, emergency: Object,
    totals: Object, attendanceDetailUrl: String, reportDate: String, expected: Number, represented: Number, qualityDays: Array,
    period: String, from: String, to: String, reportsOverview: Object });
const dialog = ref(null);
watch(() => props.safety, () => dialog.value?.close());
const available = computed(() => props.attendanceUrl || props.safetyUrl || props.sszUrl || props.qualityUrl || props.emergencyUrl || props.reportsOverview);
const dayUrl = (url, date) => date ? url + '?period=custom&from=' + date + '&to=' + date : url;
const periodUrl = url => {
    if (!url) return url;
    const query = { period: props.period || 'today' };
    if (props.period === 'custom') Object.assign(query, { from: props.from, to: props.to });
    return url + '?' + new URLSearchParams(query);
};
const rangeLabel = (from, to) => from && to ? dateLabel(from) + (from === to ? '' : ' — ' + dateLabel(to)) : '';
const periodLabel = computed(() => rangeLabel(props.from, props.to));
const attendanceTotals = computed(() => props.totals);
const plurals = new Intl.PluralRules('ru');
const withCount = (value, one, few, many) => count(value) + ' ' + ({ one, few }[plurals.select(value)] ?? many);
const missing = computed(() => props.period === 'today' ? 'Данные за последние отчётные сутки не представлены' : 'Данные за выбранный период не представлены');
const history = computed(() => {
    const days = props.ssz?.history ?? [];
    const ratios = days.map(day => sszRatio(day.fact, day.plan) ?? 0);
    const maximum = Math.max(0.01, ...ratios);
    const step = 430 / Math.max(1, days.length);
    return days.map((day, index) => ({ ...day, x: 20 + index * step + step * .16, width: step * .68,
        height: Math.max(2, ratios[index] / maximum * 28), label: dateLabel(day.date).slice(0, 5) }));
});
</script>

<template>
    <section v-if="available" class="operational-state attendance" aria-labelledby="operational-state-title">
        <h2 id="operational-state-title" class="overview-section-label">01 / Оперативное состояние</h2>
        <div class="overview-cards">
            <OverviewCard v-if="safetyUrl" number="01" title="Безопасность" category="safety" :href="periodUrl(safetyUrl)">
                <div class="overview-number">{{ count(safety?.days) }}<small>Дней без травм<span v-if="safetyDate"> на {{ dateLabel(safetyDate) }}</span></small></div>
                <SafetyTimeline v-if="from && to" :from="from" :to="to" :events="safety.timeline" @select="dialog.open($event)"/>
                <template #footer>{{ safety?.lastDate ? 'Последнее известное событие · ' + dateLabel(safety.lastDate) : 'Данные не представлены' }}</template>
            </OverviewCard>
            <OverviewCard v-if="attendanceUrl" number="02" title="Персонал / явка" category="people" :href="attendanceDetailUrl">
                <AttendanceRing :plan="attendanceTotals?.plan" :actual="attendanceTotals?.actual"/>
                <div class="overview-ring-details">
                    <template v-if="attendanceTotals">
                        <b>Факт {{ count(attendanceTotals.actual) }} / План {{ count(attendanceTotals.plan) }}</b>
                        <span>Представлено отчётов: {{ represented }}<template v-if="expected"> из {{ expected }}</template></span>
                    </template>
                    <div v-else class="overview-empty">{{ missing }}</div>
                </div>
                <template #footer><span>{{ rangeLabel(from, reportDate) }}</span></template>
            </OverviewCard>
            <OverviewCard v-if="sszUrl" number="03" title="ССЗ" category="ssz" :href="periodUrl(sszUrl)">
                <AttendanceRing :plan="ssz?.totals.plan" :actual="ssz?.totals.fact" caption="Выполнение" ssz/>
                <div class="overview-ring-details">
                    <span v-if="ssz?.totals.represented">План <b>{{ count(ssz.totals.plan) }}</b> · Факт <b>{{ count(ssz.totals.fact) }}</b></span>
                    <div v-else class="overview-empty">{{ missing }}</div>
                </div>
                <div v-if="history.length" class="overview-history">
                    <b>Последние доступные данные · <a :href="dayUrl(sszUrl, history.at(-1).date)">{{ dateLabel(history.at(-1).date) }}</a></b>
                    <span>План {{ count(history.at(-1).plan) }} · Факт {{ count(history.at(-1).fact) }} · {{ sszPercent(history.at(-1).fact, history.at(-1).plan) }}</span>
                    <svg viewBox="0 0 470 107" class="overview-history-chart" role="group" aria-label="ССЗ за последние доступные дни">
                        <line x1="20" x2="450" y1="48" y2="48" stroke="var(--line)"/>
                        <a v-for="day in history" :key="day.date" :href="dayUrl(sszUrl, day.date)" :aria-label="dateLabel(day.date) + ' · ' + sszPercent(day.fact, day.plan)" :data-tip="dateLabel(day.date) + ' · План ' + count(day.plan) + ' · Факт ' + count(day.fact) + ' · ' + sszPercent(day.fact, day.plan)">
                            <rect :x="day.x" :y="48 - day.height" :width="day.width" :height="day.height" rx="3" :fill="sszRatioColor(day.fact, day.plan)"/>
                            <text :x="day.x + day.width / 2" y="71" text-anchor="middle">{{ day.label }}</text>
                        </a>
                    </svg>
                </div>
                <template #footer><span>{{ periodLabel }}</span></template>
            </OverviewCard>
            <OverviewCard v-if="emergencyUrl" number="04" title="Аварийные задания" category="emergency" :href="periodUrl(emergencyUrl)">
                <div class="overview-number">{{ count(emergency?.count) }}<small>Документов выдачи в выбранном периоде</small></div>
                <EmergencyIssuance :days="emergency?.days" :url="emergencyUrl" compact/>
                <template #footer><span>{{ periodLabel }}</span></template>
            </OverviewCard>
            <OverviewCard v-if="qualityUrl" number="05" title="Качество" category="quality" :href="periodUrl(qualityUrl)">
                <div class="overview-number">{{ count(qualityCount) }}<small>Записей по актам за период</small></div>
                <OverviewQualityChart v-if="qualityCount != null" :days="qualityDays" :url="qualityUrl" v-bind="{ from, to, period }"/>
                <template v-else>
                    <div class="overview-ghost" aria-hidden="true"><i/><i/><i/><i/></div>
                    <div class="overview-empty">{{ missing }}</div>
                </template>
                <template #footer><span>{{ periodLabel }}</span></template>
            </OverviewCard>
            <OverviewCard v-if="reportsOverview" number="06" title="Доклады" category="reports" :href="reportsOverview.url">
                <AttendanceRing :plan="reportsOverview.expected" :actual="reportsOverview.published" caption="Опубликовано"/>
                <div class="overview-ring-details">
                    <b v-if="reportsOverview.published">Докладчиков с публикациями: {{ count(reportsOverview.published) }} из {{ count(reportsOverview.expected) }}</b>
                    <div v-else class="overview-empty">За эту дату доклады не опубликованы</div>
                </div>
                <template #footer><span>Дата совещания · {{ dateLabel(reportsOverview.date) }}</span></template>
            </OverviewCard>
        </div>
        <div class="attendance overview-safety"><SafetyEventDialog ref="dialog"/></div>
    </section>
    <p v-else class="panel">Для вашего подразделения пока нет доступных разделов.</p>
</template>

<style src="../../../css/overview-dashboard.css"></style>
