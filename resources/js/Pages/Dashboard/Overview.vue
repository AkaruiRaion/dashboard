<script setup>
import { computed, ref } from 'vue';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import ReportStatuses from '../../Components/Dashboard/ReportStatuses.vue';
import AttendanceRing from '../../Components/Dashboard/AttendanceRing.vue';
import SafetyEventDialog from '../../Components/Dashboard/SafetyEventDialog.vue';
import SafetyTimeline from '../../Components/Dashboard/SafetyTimeline.vue';
import { count, dateLabel, percent } from '../../Components/Dashboard/attendanceNumbers.js';
const props = defineProps({ attendanceUrl: String, safetyUrl: String, safetyDate: String, safety: Object, sszUrl: String, sszDate: String, ssz: Object,
    qualityUrl: String, qualityDate: String, qualityCount: Number, totals: Object, reportDate: String, expected: Number, represented: Number, reportStatuses: Array });
const dialog = ref(null);
const dayUrl = date => props.sszUrl+'?period=custom&from='+date+'&to='+date;
const history = computed(() => {
    const days = props.ssz?.history ?? [];
    const ratios = days.map(day => day.plan > 0 && day.fact != null ? day.fact / day.plan : 0);
    const maximum = Math.max(0.01, ...ratios);
    return days.map((day, index) => ({ ...day, height: Math.max(2, ratios[index] / maximum * 100) + '%' }));
});
</script>

<template>
    <DashboardLayout>
        <h1>Общий обзор</h1>
        <div class="overview-cards">
        <article v-if="safetyUrl" class="section-card attendance overview-safety">
            <header><h2><a :href="safetyUrl">Безопасность</a></h2><a :href="safetyUrl" aria-label="Открыть раздел Безопасность">↗</a></header>
            <b class="safety-number">{{ safety.days ?? '—' }}</b><p>Дней без травм</p>
            <SafetyTimeline v-if="safetyDate" :from="safetyDate" :to="safetyDate" :events="safety.timeline" @select="dialog.open($event)"/>
            <footer>{{ safety.lastDate ? 'Последнее известное событие · ' + dateLabel(safety.lastDate) : 'Данные не представлены' }}</footer>
            <SafetyEventDialog ref="dialog"/>
        </article>
        <a v-if="attendanceUrl" class="section-card attendance" :href="attendanceUrl">
            <header><h2>Персонал / явка</h2><span aria-hidden="true">↗</span></header>
            <div class="v35-period-ring">
                <AttendanceRing :plan="totals?.plan" :actual="totals?.actual"/>
                <div><strong v-if="totals">Факт {{ count(totals.actual) }} / План {{ count(totals.plan) }}</strong>
                    <p v-else>Данные за предыдущие сутки не представлены</p></div>
            </div>
            <footer><span>Представлено отчётов: {{ represented }} из {{ expected }}</span><small v-if="reportDate">{{ dateLabel(reportDate) }}</small></footer>
        </a>
        <article v-if="sszUrl" class="section-card attendance overview-ssz">
            <header><h2><a :href="sszUrl">ССЗ</a></h2><a :href="sszUrl" aria-label="Открыть раздел ССЗ">↗</a></header>
            <div class="v35-period-ring"><AttendanceRing :plan="ssz.totals.plan" :actual="ssz.totals.fact" caption="Выполнение"/>
                <div v-if="ssz.totals.represented"><strong>План {{ count(ssz.totals.plan) }} · Факт {{ count(ssz.totals.fact) }}</strong><p>Представлено цехов · {{ ssz.totals.represented }}</p></div>
                <p v-else>Данные за предыдущие сутки не представлены</p>
            </div>
            <div v-if="ssz.history.length" class="ssz-history"><b>Последние доступные данные · <a :href="dayUrl(ssz.history.at(-1).date)">{{ dateLabel(ssz.history.at(-1).date) }}</a></b>
                <p>План {{ count(ssz.history.at(-1).plan) }} · Факт {{ count(ssz.history.at(-1).fact) }} · {{ percent(ssz.history.at(-1).fact,ssz.history.at(-1).plan) }}</p>
                <div class="ssz-history-bars"><a v-for="d in history" :key="d.date" :href="dayUrl(d.date)" :data-tip="dateLabel(d.date)+' · '+percent(d.fact,d.plan)" :aria-label="dateLabel(d.date)+' · '+percent(d.fact,d.plan)"><i :style="{height:d.height}"/><small>{{ dateLabel(d.date).slice(0,5) }}</small></a></div>
            </div>
            <footer v-if="sszDate">{{ dateLabel(sszDate) }}</footer>
        </article>
        <a v-if="qualityUrl" :href="qualityUrl" class="section-card attendance overview-quality">
            <header><h2>Качество</h2><span aria-hidden="true">↗</span></header>
            <b class="safety-number">{{ count(qualityCount) }}</b><p>Записей по актам за период</p>
            <div v-if="qualityCount != null" class="quality-micro" :data-tip="dateLabel(qualityDate) + ' · записей ' + qualityCount">
                <i></i><small>{{ dateLabel(qualityDate) }}</small>
            </div>
            <p v-else>За последние отчётные сутки записи не представлены.</p>
            <footer v-if="qualityDate">{{ dateLabel(qualityDate) }}</footer>
        </a>
        </div>
        <p v-if="!attendanceUrl && !safetyUrl && !sszUrl && !qualityUrl" class="panel">Для вашего подразделения пока нет доступных разделов.</p>
        <ReportStatuses v-if="attendanceUrl" :reports="reportStatuses" />
    </DashboardLayout>
</template>

<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.overview-cards {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,340px),440px));gap:16px;}
.overview-safety {border-top-color:var(--green);}
.overview-quality {border-top-color:#8c6db8;}
.quality-micro {margin:12px 0;text-align:center;color:var(--muted);}
.quality-micro i {display:block;margin:0 auto 4px;width:45%;height:32px;background:#8c6db8;border-radius:4px 4px 0 0;}
.overview-safety header a {color:inherit;text-decoration:none;}
.safety-number {font-size:38px;line-height:1.1;}
.overview-ssz header a{color:inherit;text-decoration:none}.ssz-history{padding:10px 14px;background:var(--panel-soft);border-radius:8px}.ssz-history a{color:var(--blue)}.ssz-history-bars{height:32px;display:flex;align-items:end;gap:5px;margin-top:8px}.ssz-history-bars a{flex:1;height:100%;display:flex;align-items:end}.ssz-history-bars i{width:100%;background:var(--blue);border-radius:3px 3px 0 0}
.ssz-history-bars{margin-bottom:16px}.ssz-history-bars a{position:relative}.ssz-history-bars small{position:absolute;top:100%;width:100%;text-align:center;color:var(--muted);font-size:10px}
</style>
