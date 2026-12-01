<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import FanMonthCard from '../../Components/Dashboard/FanMonthCard.vue';
import FanLegend from '../../Components/Dashboard/FanLegend.vue';
import FanDateChart from '../../Components/Dashboard/FanDateChart.vue';
import FanProductChart from '../../Components/Dashboard/FanProductChart.vue';
import FanScheduleMatrix from '../../Components/Dashboard/FanScheduleMatrix.vue';
import { monthLabel, totals } from '../../Components/Dashboard/fanSchedule.js';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';
const props = defineProps({ months: Array, month: String, fansUrl: String, overviewUrl: String });
const period = computed(() => props.months.find(item => item.month === props.month));
const tab = ref('dates');
const model = ref('');
const ascending = ref(false);
const sortKey = ref('total');
const dateMode = ref('all');
const models = computed(() => [...new Set(period.value?.rows.map(row => row.model))]);
const rows = computed(() => period.value?.rows.filter(row => !model.value || row.model === model.value) ?? []);
const summary = computed(() => totals(rows.value));
const detail = ref([]);
const dialog = ref(null);
const detailModel = computed(() => new Set(detail.value.map(row => row.model)).size === 1 ? detail.value[0].model : '');

function monthUrl(month) {
    return props.fansUrl + '?' + new URLSearchParams({ month });
}

async function openDetail(items) {
    detail.value = items;
    await nextTick();
    if (!dialog.value.open) dialog.value.showModal();
}

watch(() => props.month, () => {
    model.value = '';
    sortKey.value = 'total';
    dialog.value?.close();
});
</script>
<template>
    <DashboardLayout><div class="attendance fan-schedule">
        <h1>Вентиляторы · График производства</h1><p class="fan-subtitle">Авиационные компоненты</p>
        <Link class="fan-back" :href="period?fansUrl:overviewUrl">← Назад</Link>
        <template v-if="!period"><div class="fp-month-grid314"><FanMonthCard v-for="m in months" :key="m.month" :period="m" :href="monthUrl(m.month)"/></div><p v-if="!months.length">Данные графика производства не представлены.</p></template>
        <template v-else>
            <div class="v31-filters"><label>Месяц<select :value="month" @change="router.visit(monthUrl($event.target.value), { preserveState: true })"><option v-for="m in [...months].reverse()" :key="m.month" :value="m.month">{{ monthLabel(m.month) }}</option></select></label>
                <label>Изделие:<select v-model="model"><option value="">Все изделия</option><option v-for="name in models" :key="name">{{ name }}</option></select></label></div>
            <nav class="fan-tabs" aria-label="Вид графика"><button v-for="[key,label] in [['dates','По датам'],['models','По изделиям'],['matrix','Матрица']]" :key="key" :aria-pressed="tab===key" @click="tab=key">{{ label }}</button></nav>
            <div class="fp-summary"><span>План, шт.<b>{{ summary.plan }}</b></span><span>Факт, шт.<b>{{ summary.fact??'—' }}</b></span><span class="fp-status">{{ summary.status }}</span><span v-if="period.asOf">На {{ dateLabel(period.asOf) }}</span></div>
            <section class="v31-panel" :class="{'fp-date-panel314':tab==='dates'}"><div class="v312-fan-panel">
                <template v-if="tab==='dates'"><div class="fp-charthead"><h2>Выпуск по датам</h2><FanLegend/></div><div class="fp-chart-scroll"><FanDateChart :period="period" :rows="rows" @select="openDetail"/></div></template>
                <FanProductChart v-else-if="tab==='models'" :period="period" :rows="rows" :ascending="ascending" @sort="ascending=!ascending" @select="openDetail"/>
                <FanScheduleMatrix v-else :has-pending="period.rows.some(row => row.fact == null)" :rows="rows" :month="month" v-model:ascending="ascending" v-model:sort-key="sortKey" v-model:date-mode="dateMode" @select="openDetail"/>
            </div></section>
        </template>
        <dialog ref="dialog" class="attendance-dialog fan-dialog" @click.self="dialog.close()" aria-labelledby="fan-release-title"><template v-if="detail.length">
            <header class="v31-modalhead"><div><small>Вентилятор · Авиационные компоненты</small><h2 id="fan-release-title">{{ detailModel || 'Вентиляторы · '+dateLabel(detail[0].planned_date) }}</h2></div><form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
            <div class="v31-modalbody"><p v-if="totals(detail).status" class="fp-release-badge313">{{ totals(detail).status }}</p>
                <div v-for="r in detail" :key="r.model+r.planned_date" class="fp-release-row313"><h3 v-if="!detailModel">{{ r.model }}</h3>
                    <div class="fp-release-pair313"><div><span>План</span><b>{{ r.plan }} шт.</b><time :datetime="r.planned_date">{{ dateLabel(r.planned_date) }}</time></div>
                        <div><span>Факт</span><b>{{ r.fact==null?'—':r.fact+' шт.' }}</b><time v-if="r.actual_date" :datetime="r.actual_date">{{ dateLabel(r.actual_date) }}</time></div></div></div>
            </div></template></dialog>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
