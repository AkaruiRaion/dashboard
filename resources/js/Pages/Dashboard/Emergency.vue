<script setup>
import { computed, onUnmounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import AttendanceFilters from '../../Components/Dashboard/AttendanceFilters.vue';
import Panel from '../../Components/Dashboard/AttendancePanel.vue';
import EmergencyIssuance from '../../Components/Dashboard/EmergencyIssuance.vue';
import EmergencyTaskDialog from '../../Components/Dashboard/EmergencyTaskDialog.vue';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({ emergency: Object, emergencyUrl: String, overviewUrl: String, recordUrl: String,
    recipients: Array, states: Array, recipient: String, state: String, search: String, period: String, today: String, from: String, to: String, day: String,
    refreshToken: String, errors: Object });
const filters = ref({});
const dialog = ref(null);
let timer;
watch(() => [props.period, props.from, props.to, props.recipient, props.state, props.search, props.day, props.refreshToken], () => {
    filters.value = { recipient: props.recipient ?? '', state: props.state ?? '', search: props.search ?? '' };
    dialog.value?.close();
}, { immediate: true });
function cancelSearch() {
    clearTimeout(timer);
}
function periodFilters() {
    const query = { period: props.period, ...filters.value };
    if (props.period === 'custom') Object.assign(query, { from: props.from, to: props.to });
    return query;
}
const backHref = computed(() => {
    if (!props.day) return undefined;
    const url = new URL(props.emergencyUrl);
    url.search = new URLSearchParams(periodFilters()).toString();
    return url.href;
});
function apply(day = null) {
    cancelSearch();
    router.get(props.emergencyUrl, { ...periodFilters(), day: day || undefined }, { preserveState: true, preserveScroll: true });
}
function search() {
    cancelSearch();
    timer = setTimeout(() => apply(), 350);
}
function recipient(name) { filters.value.recipient = name; apply(); }
function reset() {
    filters.value = { recipient: '', state: '', search: '' };
    apply();
}
const maximum = computed(() => Math.max(1, ...props.emergency.recipients.map(row => row.count)));
const sort = ref({ key: 'issue_date', direction: -1 });
const rows = computed(() => [...props.emergency.rows].sort((a, b) =>
    String(a[sort.value.key] ?? '').localeCompare(String(b[sort.value.key] ?? ''), 'ru', { numeric: true }) * sort.value.direction));
function sortBy(key) { sort.value = { key, direction: sort.value.key === key ? -sort.value.direction : 1 }; }
const sortLabel = key => sort.value.key === key ? (sort.value.direction === 1 ? 'ascending' : 'descending') : 'none';
onUnmounted(cancelSearch);
</script>
<template>
    <DashboardLayout :back-href="backHref" @back="cancelSearch">
        <div class="attendance emergency">
            <h1>Аварийные задания</h1>
            <p class="emergency-subtitle">Реестр выданных аварийных заданий</p>
            <AttendanceFilters :url="emergencyUrl" day-label="Сутки" :show-division="false"
                v-bind="{ period, today, from, to }" :selection="filters" @visit="cancelSearch"/>
            <form class="emergency-filters" @submit.prevent="apply()">
                <label>Адресат<select v-model="filters.recipient" @change="apply()"><option value="">Все</option><option v-for="name in recipients" :key="name">{{ name }}</option></select></label>
                <label>Состояние<select v-model="filters.state" @change="apply()"><option value="">Все</option><option v-for="name in states" :key="name">{{ name }}</option></select></label>
                <label>Номер, ФИО, изделие, причина или текст<input v-model="filters.search" type="search" maxlength="255" placeholder="Например: 138, ротор" @input="search"></label>
                <button type="button" @click="reset">Сбросить отбор</button>
            </form>
            <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
            <div class="emergency-stats">
                <div><span>Документов в выборке</span><b>{{ emergency.count }}</b></div>
                <div><span>Период выдачи</span><b>{{ dateLabel(from) }} — {{ dateLabel(to) }}</b></div>
            </div>
            <div class="emergency-grid">
                <Panel title="Выдача по датам" subtitle="Весь выбранный период · клик выделяет дату">
                    <div class="emergency-chart"><EmergencyIssuance :days="emergency.days" :selected="day" @select="apply($event)"/></div>
                </Panel>
                <Panel title="Распределение по адресатам" subtitle="Документы выдачи">
                    <div v-if="emergency.recipients.length" class="emergency-ranking">
                        <button v-for="row in emergency.recipients" :key="row.name" :data-tip="row.name + ' · документов ' + row.count" @click="recipient(row.name)">
                            <span>{{ row.name }}</span><span class="track"><i :style="{ width: row.count / maximum * 100 + '%' }"/></span><b>{{ row.count }}</b>
                        </button>
                    </div>
                    <p v-else class="empty-selection">Нет данных</p>
                </Panel>
            </div>
            <p v-if="day" class="emergency-selection">Выдано {{ dateLabel(day) }} · {{ emergency.count }} документов</p>
            <section class="v31-panel">
                <header class="v31-panelhead"><h2>Реестр аварийных заданий</h2><button class="source-link" @click="dialog.source(emergency.sources)">Источник выборки</button></header>
                <div class="v31-table emergency-register"><table>
                    <thead><tr>
                        <th :aria-sort="sortLabel('number')"><button class="emergency-sort" @click="sortBy('number')">№ АЗ <span aria-hidden="true">{{ sort.key === 'number' ? (sort.direction === 1 ? '▲' : '▼') : '↕' }}</span></button></th>
                        <th :aria-sort="sortLabel('issue_date')"><button class="emergency-sort" @click="sortBy('issue_date')">Дата выдачи <span aria-hidden="true">{{ sort.key === 'issue_date' ? (sort.direction === 1 ? '▲' : '▼') : '↕' }}</span></button></th>
                        <th>Задание / причина</th><th>Цеху/Отделу · ответственный</th><th>Объект / позиции</th>
                        <th :aria-sort="sortLabel('due_date')"><button class="emergency-sort" @click="sortBy('due_date')">Срок <span aria-hidden="true">{{ sort.key === 'due_date' ? (sort.direction === 1 ? '▲' : '▼') : '↕' }}</span></button></th>
                        <th>Состояние</th><th>Источник</th>
                    </tr></thead>
                    <tbody><tr v-for="row in rows" :key="row.id">
                        <td><button class="emergency-number" @click="dialog.detail(row)">№{{ row.number }}<small v-if="row.preliminary">предварительно</small></button></td>
                        <td>{{ dateLabel(row.issue_date) }}</td><td>{{ row.summary }}<small>{{ row.reason }}</small></td><td>{{ row.recipient }}<small>{{ row.owner }}</small></td>
                        <td>{{ row.positions_count ? row.positions_count + ' позиций' : row.object || 'В тексте поручения' }}</td>
                        <td>{{ row.due_date ? dateLabel(row.due_date) : row.due_text || 'Не указан' }}</td><td>{{ row.state }}</td>
                        <td><button class="source-link" @click="dialog.source([row.source])">Источник</button></td>
                    </tr><tr v-if="!emergency.rows.length"><td colspan="8">Нет документов выдачи в выбранном периоде</td></tr></tbody>
                </table></div>
            </section>
            <EmergencyTaskDialog ref="dialog" v-bind="{ recordUrl, overviewUrl }"/>
        </div>
    </DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style src="../../../css/emergency-dashboard.css"></style>
