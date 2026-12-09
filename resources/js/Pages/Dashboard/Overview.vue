<script setup>
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import OpimOverview from '../../Components/Dashboard/OpimOverview.vue';
import OverviewAttention from '../../Components/Dashboard/OverviewAttention.vue';
import OverviewOperationalState from '../../Components/Dashboard/OverviewOperationalState.vue';
import FanMonthCard from '../../Components/Dashboard/FanMonthCard.vue';
import EquipmentOverview from '../../Components/Dashboard/EquipmentOverview.vue';
import ServiceKpiCard from '../../Components/Dashboard/ServiceKpiCard.vue';
import CashFlowCard from '../../Components/Dashboard/CashFlowCard.vue';
import Filters from '../../Components/Dashboard/AttendanceFilters.vue';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({ opim: Array, opimUrl: String, attention: Object, attendanceUrl: String, safetyUrl: String, safetyDate: String, safety: Object, sszWorkshopUrl: String, sszUrl: String, sszDate: String, ssz: Object,
    qualityUrl: String, qualityDate: String, qualityCount: Number, emergencyUrl: String, emergencyDate: String, emergency: Object,
    totals: Object, attendanceDetailUrl: String, reportDate: String, expected: Number, represented: Number, qualityDays: Array, cashFlow:Object, cashFlowUrl:String, kpi:Object, kpiUrl:String, fanMonth:Object, fansUrl:String,
    overviewUrl: String, period: String, today: String, from: String, to: String, errors: Object, equipment: Object, equipmentUrl: String,
    reportsOverview: Object });
</script>

<template>
    <DashboardLayout>
        <h1>Общий обзор</h1>
        <div class="attendance overview-filters">
            <Filters :url="overviewUrl" day-label="Сутки" :show-division="false" v-bind="{ period, today, from, to }">
                <template #period-summary>{{ dateLabel(from) }} — {{ dateLabel(to) }} · состояние на дату ДО</template>
            </Filters>
            <p v-for="error in errors" :key="error" class="overview-filter-error" role="alert">{{ error }}</p>
        </div>
        <OverviewOperationalState v-bind="props"/>
        <section v-if="cashFlow || fanMonth || equipment" class="key-results"><h2>02 / Ключевые итоги</h2><div>
            <CashFlowCard v-if="cashFlow" :cash-flow="cashFlow" :url="cashFlowUrl"/>
            <FanMonthCard v-if="fansUrl && fanMonth" :period="fanMonth" :href="fansUrl" overview/>
            <EquipmentOverview v-if="equipmentUrl && equipment" :equipment="equipment" :url="equipmentUrl"/>
        </div></section>
        <div v-if="kpi || opim" class="kpi-overview-grid">
            <ServiceKpiCard v-if="kpi && kpiUrl" :kpi="kpi" :url="kpiUrl"/>
            <OpimOverview v-if="opim && opimUrl" :sheets="opim" :url="opimUrl"/>
        </div>
        <OverviewAttention v-if="attention" :attention="attention" :overview-url="overviewUrl"/>
        <details v-if="sszWorkshopUrl" class="legacy-workshop"><summary>Вентиляторы · цех 18 · октябрь — прежний блок</summary>
            <a :href="sszWorkshopUrl">Открыть прежний блок →</a>
        </details>
    </DashboardLayout>
</template>

<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.legacy-workshop {margin:24px 0;color:var(--muted)}.legacy-workshop summary {cursor:pointer}.legacy-workshop a {display:inline-block;margin:12px 0;color:var(--blue)}
.key-results {margin-top:25px}.key-results h2 {font-size:13px;font-weight:400;color:var(--muted);margin:0 0 16px}
.key-results>div {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px}.key-results :deep(.eq-result) {width:100%;min-width:0}
@media(max-width:1100px){.key-results>div{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:700px){.key-results>div{grid-template-columns:1fr}}
</style>
