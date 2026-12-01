<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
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
    search: String, excludedCause: String, causes: Array, from: String, to: String, today: String, period: String,
    refreshToken: String, errors: Object, sszUrl: String, emergencyUrl: String, attendanceUrl: String,
});
const query = ref(props.search ?? '');
const evidence = ref(null);
const descending = ref(true);
const selection = computed(() => ({
    unit: props.unit || undefined, search: props.search || undefined, excludedCause: props.excludedCause || undefined,
}));
const units = computed(() => [...props.units].sort((a, b) => a.localeCompare(b, 'ru', { numeric: true })));
const normalizeCause = value => (value ?? '').trim().toLocaleLowerCase('ru').replace(/\s*,\s*/g, ', ').replace(/\s+/g, ' ');
const causes = computed(() => [...props.causes].sort((a, b) => a.localeCompare(b, 'ru')));
const selectedCause = computed(() => causes.value.find(cause => normalizeCause(cause) === normalizeCause(props.excludedCause)) ?? props.excludedCause ?? '');
const tabs = computed(() => [
    { label: 'ССЗ', url: props.sszUrl }, { label: 'Качество', url: props.qualityUrl, active: true },
    { label: 'Аварийные задания', url: props.emergencyUrl }, { label: 'Персонал', url: props.attendanceUrl },
].filter(tab => tab.url));
function filter(unit, search, excludedCause = props.excludedCause) {
    const query = { period: props.period, unit: unit || undefined, search: search.trim() || undefined, excludedCause: excludedCause || undefined };
    if (props.period === 'custom') Object.assign(query, { from: props.from, to: props.to });
    router.get(props.qualityUrl, query, { preserveState: true, preserveScroll: true });
}
function reset() {
    query.value = '';
    filter(null, '', null);
}
watch(() => props.search, search => { query.value = search ?? ''; });
watch(() => [props.from, props.to, props.unit, props.search, props.excludedCause, props.refreshToken], () => evidence.value?.close());
</script>
<template>
    <DashboardLayout>
        <div class="attendance quality">
            <h1>Производство</h1>
            <p class="quality-subtitle">ССЗ (сменно-суточное задание), результаты цехов и производственные события</p>
            <Filters :url="qualityUrl" day-label="Сутки" :show-division="false" v-bind="{ period, today, from, to, selection }"/>
            <nav class="quality-tabs" aria-label="Разделы производства">
                <Link v-for="tab in tabs" :key="tab.label" :href="tab.url" :class="{ active: tab.active }"
                    :aria-current="tab.active ? 'page' : undefined">{{ tab.label }}</Link>
            </nav>
            <div class="v31-filters">
                <label>Цех / подразделение
                    <select :value="unit || ''" @change="filter($event.target.value, query)">
                        <option value="">Все</option><option v-for="name in units" :key="name">{{ name }}</option>
                    </select>
                </label>
                <label class="quality-cause-filter">С исключением причины отклонений
                    <select :value="selectedCause" @change="filter(unit, query, $event.target.value)">
                        <option value="">—</option><option v-for="cause in causes" :key="cause">{{ cause }}</option>
                        <option v-if="selectedCause && !causes.includes(selectedCause)">{{ selectedCause }}</option>
                    </select>
                </label>
                <form v-if="search" class="quality-search" @submit.prevent="filter(unit, query)">
                    <label>Поиск по записям<input v-model="query" type="search" maxlength="255"></label>
                    <button>Найти</button>
                </form>
                <button @click="reset">Сбросить отбор</button>
            </div>
            <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
            <div class="quality-stats">
                <div><span>Записей по актам</span><b>{{ count(quality.count) }}</b></div>
                <div><span>Сумма «Кол-во»</span><b>{{ count(quality.quantity) }}</b></div>
            </div>
            <QualityMatrix :rows="quality.rows" v-bind="{ from, to, period }" @select="evidence.list($event)"/>
            <div class="quality-grid quality-pair">
                <Panel title="Динамика записей" subtitle="Количество строк за выбранный период">
                    <QualityTrend :rows="quality.rows" :last-date="quality.lastDate" v-bind="{ from, to, period }" @select="evidence.list($event)"/>
                </Panel>
                <Panel title="Количество записей по цехам">
                    <QualityRanking :rows="quality.rows" field="unit_label" :descending="descending"
                        @sort="descending = !descending" @select="evidence.list($event)"/>
                </Panel>
            </div>
            <div class="quality-grid">
                <Panel title="По типам изделий" subtitle="Тип изделия не заменяет серийный номер">
                    <QualityRanking :rows="quality.rows" field="product" :descending="descending"
                        @sort="descending = !descending" @select="evidence.list($event)"/>
                </Panel>
                <Panel title="По причинам отклонений">
                    <QualityRanking :rows="quality.rows" field="cause" :descending="descending"
                        @sort="descending = !descending" @select="evidence.list($event)"/>
                </Panel>
            </div>
            <h2 class="register-heading">Первичные записи качества</h2>
            <section class="v31-panel">
                <header class="v31-panelhead">
                    <div><h2>Реестр записей по актам</h2><p>Строка источника не приравнивается к отдельному случаю брака</p></div>
                    <button class="source-link" @click="evidence.sources(quality.rows)">Источник</button>
                </header>
                <QualityRegister :rows="quality.rows" @select="evidence.detail($event)"/>
            </section>
            <QualityEvidence ref="evidence" v-bind="{ recordUrl, overviewUrl }"/>
        </div>
    </DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style src="../../../css/quality-dashboard.css"></style>
