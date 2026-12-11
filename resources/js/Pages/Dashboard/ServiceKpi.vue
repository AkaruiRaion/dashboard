<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import ServiceKpiLegend from '../../Components/Dashboard/ServiceKpiLegend.vue';
import ServiceKpiIndicators from '../../Components/Dashboard/ServiceKpiIndicators.vue';
import { kpiPercent, kpiTone, kpiUrl as filterUrl } from '../../Components/Dashboard/serviceKpi.js';

const props = defineProps({kpi:Object, kpiUrl:String, overviewUrl:String, month:Number, service:String, refreshToken:String});
const months = computed(() => props.month ? [props.month] : Object.keys(props.kpi.months).map(Number));
const matrix = computed(() => [...props.kpi.matrix].sort((a,b) =>
    (a.average ?? Infinity) - (b.average ?? Infinity) || a.name.localeCompare(b.name,'ru')));
const dialog = ref(null), detail = ref(null), source = ref(null);
function select(year,month,service) {
    router.visit(filterUrl(props.kpiUrl,year,month,service),{preserveScroll:true});
}
function show(group,month,row=null) {
    detail.value = {group,month,period:group.periods[month]};
    source.value = row;
    if (!dialog.value.open) dialog.value.showModal();
}
watch(() => props.refreshToken, () => dialog.value?.close());
</script>
<template>
    <DashboardLayout><div class="attendance service-kpi kpi-page"><h1>KPI Служб</h1>
        <Link class="kpi-action" :href="overviewUrl">← Назад</Link>
        <template v-if="kpi">
            <div class="kpi-filters">
                <label v-if="kpi.years.length>1">Год<select :value="kpi.year" @change="select($event.target.value,null,'')"><option v-for="year in kpi.years" :key="year">{{ year }}</option></select></label>
                <label>Месяц<select :value="month ?? ''" @change="select(kpi.year,$event.target.value,service)"><option value="">Все</option><option v-for="(label,i) in kpi.months" :key="i" :value="i">{{ label }}</option></select></label>
                <label>Служба<select :value="service || ''" @change="select(kpi.year,month,$event.target.value)"><option value="">Все</option><option v-for="group in kpi.options" :key="group.id" :value="group.id">{{ group.name }}</option></select></label>
            </div>
            <div class="kpi-stats"><div><small>Среднее по показателям</small><b>{{ kpiPercent(kpi.average) }}</b></div>
                <div><small>Служб с отклонениями</small><b>{{ kpi.deviating }} / {{ kpi.serviceCount }}</b></div>
                <div><small>Значений KPI ниже 98%</small><b>{{ kpi.low }}</b></div><div><small>Заполненных значений</small><b>{{ kpi.count }}</b></div></div>
            <ServiceKpiLegend/><p class="kpi-hint">Нажмите на значение для детализации</p>
            <div class="kpi-register" tabindex="0" aria-label="Матрица KPI служб"><table><thead><tr><th scope="col">Служба</th><th v-for="m in months" :key="m" scope="col">{{ kpi.months[m] }}</th></tr></thead>
                <tbody><tr v-for="group in matrix" :key="group.id"><th scope="row">{{ group.name }}</th><td v-for="m in months" :key="m">
                    <button :class="kpiTone(group.periods[m]?.average)" :aria-label="group.name+' · '+kpi.months[m]+' · '+kpiPercent(group.periods[m]?.average)" :disabled="!group.periods[m]" @click="show(group,m)">{{ kpiPercent(group.periods[m]?.average) }}</button>
                </td></tr></tbody></table></div>
            <p v-if="!matrix.length" class="empty-selection">За выбранный месяц данные службы не представлены.</p>
            <template v-if="matrix.length===1"><section v-for="m in months.filter(m=>matrix[0].periods[m])" :key="m" class="v31-panel kpi-group">
                <h2>{{ matrix[0].name }} · {{ kpi.months[m] }}</h2><ServiceKpiIndicators :period="matrix[0].periods[m]" @source="show(matrix[0],m,$event)"/>
            </section></template>
            <dialog ref="dialog" class="attendance-dialog kpi-dialog" @click.self="dialog.close()" aria-labelledby="kpi-dialog-heading">
                <template v-if="detail"><header class="v31-modalhead"><h2 id="kpi-dialog-heading">{{ source ? 'Источник KPI' : detail.group.name+' · '+kpi.months[detail.month] }}</h2>
                    <form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
                    <div class="v31-modalbody"><template v-if="source"><p>{{ source.source?.file ?? detail.period.file }}</p><p>Лист: {{ source.source?.sheet ?? detail.period.sheet }} · Ячейка: {{ (source.source?.column ?? detail.period.column) + (source.source?.row ?? source.row) }}</p>
                        <p>{{ detail.group.name }} · {{ source.number }} · {{ source.name }}</p><b>{{ kpiPercent(source.value) }}</b>
                        <p><button class="source-link" @click="source=null">← К показателям</button></p></template>
                        <ServiceKpiIndicators v-else :period="detail.period" @source="source=$event"/></div></template>
            </dialog>
        </template><p v-else>Данные KPI служб пока не загружены.</p>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style src="../../../css/service-kpi.css"></style>
