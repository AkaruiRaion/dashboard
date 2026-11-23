<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import Filters from '../../Components/Dashboard/AttendanceFilters.vue';
import Panel from '../../Components/Dashboard/AttendancePanel.vue';
import QualityMatrix from '../../Components/Dashboard/QualityMatrix.vue';
import QualityTrend from '../../Components/Dashboard/QualityTrend.vue';
import QualityRanking from '../../Components/Dashboard/QualityRanking.vue';
import QualityRegister from '../../Components/Dashboard/QualityRegister.vue';
import QualityEvidence from '../../Components/Dashboard/QualityEvidence.vue';
import { count } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({
    quality: Object, qualityUrl: String, overviewUrl: String, recordUrl: String, unit: String, units: Array,
    search: String, from: String, to: String, today: String, period: String, refreshToken: String, errors: Object,
});
const query = ref(props.search ?? '');
const evidence = ref(null);
const selection = computed(() => ({ unit: props.unit || undefined, search: props.search || undefined }));
const units = computed(() => [...props.units].sort((a, b) => a.localeCompare(b, 'ru', { numeric: true })));
function filter(unit, search) {
    const query = { period: props.period, unit: unit || undefined, search: search.trim() || undefined };
    if (props.period === 'custom') Object.assign(query, { from: props.from, to: props.to });
    router.get(props.qualityUrl, query, { preserveState: true, preserveScroll: true });
}
function reset() {
    query.value = '';
    filter(null, '');
}
watch(() => props.search, search => { query.value = search ?? ''; });
watch(() => [props.from, props.to, props.unit, props.search, props.refreshToken], () => evidence.value?.close());
</script>
<template>
    <DashboardLayout>
        <div class="attendance quality">
            <h1>Качество</h1>
            <Filters :url="qualityUrl" v-bind="{ period, today, from, to, selection }">
                <template #filters>
                    <label>Цех / подразделение
                        <select :value="unit || ''" @change="filter($event.target.value, query)">
                            <option value="">Все</option><option v-for="name in units" :key="name">{{ name }}</option>
                        </select>
                    </label>
                    <form class="search" @submit.prevent="filter(unit, query)">
                        <label>Поиск по записям<input v-model="query" type="search" maxlength="255" placeholder="Акт, обозначение, изделие, причина"></label>
                        <button>Найти</button>
                    </form>
                    <button @click="reset">Сбросить отбор</button>
                </template>
            </Filters>
            <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
            <a class="source-link" :href="overviewUrl">← Общий обзор</a>
            <div class="quality-stats">
                <div><span>Записей по актам</span><b>{{ count(quality.count) }}</b></div>
                <div><span>Сумма «Кол-во»</span><b>{{ count(quality.quantity) }}</b></div>
            </div>
            <QualityMatrix :rows="quality.rows" v-bind="{ from, to, period }" @select="evidence.list($event)"/>
            <div class="quality-grid">
                <Panel title="Динамика записей" subtitle="Количество строк за выбранный период">
                    <QualityTrend :rows="quality.rows" v-bind="{ from, to, period }" @select="evidence.list($event)"/>
                </Panel>
                <Panel title="Количество записей по цехам">
                    <QualityRanking :rows="quality.rows" field="unit_label" @select="evidence.list($event)"/>
                </Panel>
                <Panel title="По типам изделий">
                    <QualityRanking :rows="quality.rows" field="product" @select="evidence.list($event)"/>
                </Panel>
                <Panel title="По причинам отклонений">
                    <QualityRanking :rows="quality.rows" field="cause" @select="evidence.list($event)"/>
                </Panel>
            </div>
            <h2 class="register-heading">Первичные записи качества</h2>
            <Panel title="Реестр записей по актам" subtitle="Один номер акта может встречаться в нескольких строках источника">
                <QualityRegister :rows="quality.rows" @select="evidence.detail($event)"/>
            </Panel>
            <QualityEvidence ref="evidence" v-bind="{ recordUrl, overviewUrl }"/>
        </div>
    </DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.quality { min-width: 0; }
.search { display: flex; align-items: end; gap: 8px; flex-wrap: wrap; }
.search label { min-width: min(260px, 100%); }
.quality-stats, .quality-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; margin: 16px 0; }
.quality-stats > div { background: var(--panel); border: 1px solid var(--line); border-radius: 12px; padding: 20px 24px; }
.quality-stats span { display: block; color: var(--muted); }
.quality-stats b { font-size: clamp(30px, 2.2vw, 40px); line-height: 1.2; }
.register-heading { margin: 20px 0 10px; }
@media (max-width: 800px) { .quality-grid { grid-template-columns: 1fr; } }
</style>
