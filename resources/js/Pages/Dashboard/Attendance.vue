<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import { useRemember } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import AttendanceArchive from '../../Components/Dashboard/AttendanceArchive.vue';
import AttendanceFilters from '../../Components/Dashboard/AttendanceFilters.vue';
import AttendancePair from '../../Components/Dashboard/AttendancePair.vue';
import AttendancePanel from '../../Components/Dashboard/AttendancePanel.vue';
import AttendanceRing from '../../Components/Dashboard/AttendanceRing.vue';
import ReportStatuses from '../../Components/Dashboard/ReportStatuses.vue';
import { count, dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({
    archiveUrl: String, archiveCount: Number, overviewUrl: String, attendanceUrl: String,
    from: String, to: String, period: String, today: String, division: [Number, String], divisions: Array,
    rows: Array, totals: Object, expected: Number, expectedDays: Number, reportStatuses: Array, errors: Object,
});
const view = useRemember(reactive({ archive: false, shop: null }), 'Attendance:view');
const archiveOpened = ref(view.archive);
const detailTitle = ref(null);
let trigger;
const shopRows = computed(() => props.rows.filter(row => row.division_id === view.shop));
const shopStatuses = computed(() => props.reportStatuses.filter(report => report.division_id === view.shop));
const representedDays = computed(() => new Set(props.rows.map(row => row.report_date)).size);
function selectMode(archive) {
    view.archive = archive;
    if (archive) archiveOpened.value = true;
}
async function openShop(row, event) {
    trigger = event.currentTarget;
    view.shop = row.division_id;
    await nextTick();
    detailTitle.value?.focus();
}
async function closeShop() {
    view.shop = null;
    await nextTick();
    trigger?.focus();
}
</script>

<template>
    <DashboardLayout>
        <div class="attendance">
            <h1>Персонал / явка</h1>
            <div v-show="!view.archive && view.shop == null">
                <AttendanceFilters :url="attendanceUrl" v-bind="{period,today,from,to,division,divisions}" />
            </div>
            <p v-for="message in errors" :key="message" role="alert">{{ message }}</p>
            <nav v-if="view.shop == null" class="v35-tabs" aria-label="Данные явки">
                <button :class="{active: !view.archive}" :aria-pressed="!view.archive" @click="selectMode(false)">Текущие данные</button>
                <button :class="{active: view.archive}" :aria-pressed="view.archive" @click="selectMode(true)">Архив селекторов · REAL-ASR</button>
            </nav>
            <AttendanceArchive v-if="archiveOpened" v-show="view.archive" :url="archiveUrl" :overview-url="overviewUrl" />
            <section v-if="!view.archive && view.shop != null">
                <button class="source-link" @click="closeShop">← Назад к явке</button>
                <h2 ref="detailTitle" tabindex="-1">{{ shopRows[0]?.division_name ?? divisions.find(item => item.id === view.shop)?.name }}</h2>
                <AttendancePanel title="Явка подразделения" :subtitle="dateLabel(from) + ' — ' + dateLabel(to)">
                    <div class="v35-person-list"><article v-for="row in shopRows" :key="row.report_date" class="v35-person">
                        <b>{{ dateLabel(row.report_date) }}</b><AttendancePair :plan="row.plan" :fact="row.actual"/>
                        <small>Отсутствует {{ count(row.absent) }} · Без уважительной причины {{ count(row.unexcused) }}</small>
                    </article></div>
                </AttendancePanel>
                <ReportStatuses :reports="shopStatuses"/>
            </section>
            <section v-show="!view.archive && view.shop == null">
                <AttendancePanel :title="totals ? 'Явка по представленным данным' : 'Персонал / явка'" :subtitle="totals ? 'Высокая общая явка не подтверждает наличие нужного специалиста.' : ''">
                    <div class="v35-period-ring">
                        <AttendanceRing :plan="totals?.plan" :actual="totals?.actual" />
                        <div v-if="totals">
                            <b>Факт {{ count(totals.actual) }} / План {{ count(totals.plan) }}</b>
                            <p>Данные: {{ representedDays }} из {{ expectedDays }} отчётных дней</p>
                            <p>Представлено отчётов: {{ rows.length }} из {{ expected }}</p>
                        </div>
                        <div v-else><h3>{{ period === 'today' ? 'Данные за предыдущие сутки не представлены' : 'Данные не представлены' }}</h3>
                            <p v-if="expected">Представлено отчётов: 0 из {{ expected }}</p>
                            <template v-if="archiveCount"><p>В архиве селекторов доступны записи явки: {{ archiveCount }}.</p>
                                <button class="primary" @click="selectMode(true)">Открыть архив REAL-ASR</button></template>
                        </div>
                    </div>
                    <div v-if="rows.length" class="v35-person-list">
                        <button v-for="row in rows" :key="row.report_date + '/' + row.division_id" class="v35-person" @click="openShop(row, $event)">
                            <b>{{ row.division_name }} · {{ dateLabel(row.report_date).slice(0,5) }}</b>
                            <AttendancePair :plan="row.plan" :fact="row.actual"/>
                            <small>Отсутствует {{ count(row.absent) }} · Без уважительной причины {{ count(row.unexcused) }}</small>
                        </button>
                    </div>
                </AttendancePanel>
                <ReportStatuses :reports="reportStatuses" />
            </section>
        </div>
    </DashboardLayout>
</template>

<style src="../../../css/attendance-dashboard.css"></style>
