<script setup>
import { computed, ref } from 'vue';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import DashboardFilters from '../../Components/Dashboard/AttendanceFilters.vue';
import DashboardPanel from '../../Components/Dashboard/AttendancePanel.vue';
import SafetyTimeline from '../../Components/Dashboard/SafetyTimeline.vue';
import SafetyEventDialog from '../../Components/Dashboard/SafetyEventDialog.vue';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({ safety: Object, safetyUrl: String, overviewUrl: String, from: String, to: String, today: String,
    period: String, division: [Number,String], divisions: Array, errors: Object });
const dialog = ref(null);
const sortKey = ref('event_date');
const descending = ref(true);
const columns = [['event_date','Дата происшествия'],['division_name','Подразделение'],['description','Событие'],['document_number','Документ']];
const rows = computed(() => [...props.safety.events].sort((a,b) =>
    String(a[sortKey.value] ?? '').localeCompare(String(b[sortKey.value] ?? ''), 'ru', {numeric:true}) * (descending.value ? -1 : 1)));
function sort(key) {
    descending.value = sortKey.value === key ? !descending.value : key === 'event_date';
    sortKey.value = key;
}
</script>
<template>
    <DashboardLayout><div class="attendance safety">
        <h1>Безопасность</h1>
        <DashboardFilters :url="safetyUrl" v-bind="{period,today,from,to,division,divisions}"/>
        <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
        <a class="source-link" :href="overviewUrl">← Общий обзор</a>
        <div class="safety-stats">
            <div><span>Дней без травм</span><b>{{ safety.days ?? 'Нет данных' }}</b></div>
            <div><span>Событий за выбранный период</span><b>{{ safety.count ?? 'Нет данных' }}</b></div>
            <div><span>Последнее событие</span><b>{{ dateLabel(safety.lastDate) }}</b></div>
        </div>
        <DashboardPanel title="События за выбранный период"><div class="safety-chart">
            <SafetyTimeline v-if="from && to" :from="from" :to="to" :events="safety.timeline" @select="dialog.open($event)"/>
            <p>{{ safety.reportCount ? 'Опубликовано форм за период: ' + safety.reportCount : 'За период нет опубликованных форм безопасности.' }}</p>
        </div></DashboardPanel>
        <DashboardPanel title="Журнал безопасности" subtitle="События до даты ДО. На шкале показаны события за выбранный период.">
            <div v-if="rows.length" class="v31-table"><table><thead><tr>
                <th v-for="[key,label] in columns" :key="key" :aria-sort="sortKey === key ? descending ? 'descending' : 'ascending' : 'none'">
                    <button class="v36-sort" @click="sort(key)">{{ label }} {{ sortKey === key ? descending ? '▼' : '▲' : '↕' }}</button>
                </th><th>Класс</th>
            </tr></thead><tbody>
                <tr v-for="row in rows" :key="row.id" :data-id="row.id" @click="dialog.open([row])">
                    <td>{{ dateLabel(row.event_date) }}</td><td>{{ row.division_name }}</td>
                    <td><button class="source-link" @click.stop="dialog.open([row])">{{ row.description }}</button></td>
                    <td>{{ row.document_number ? 'Акт № ' + row.document_number + ' от ' + dateLabel(row.document_date) : '—' }}</td><td><span class="badge">REAL</span></td>
                </tr></tbody></table></div>
            <p v-else class="empty-selection">В этом отборе нет событий.</p>
        </DashboardPanel>
        <SafetyEventDialog ref="dialog"/>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.safety-stats {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:17px;margin:16px 0;}
.safety-stats div {padding:21px 24px;border-radius:12px;border:1px solid var(--line);background:var(--panel);}
.safety-stats span {display:block;color:var(--muted);font-size:14px;}
.safety-stats b {display:block;margin-top:6px;font-size:clamp(30px,2.2vw,40px);line-height:1.2;letter-spacing:-.7px;}
.safety-chart {padding:20px 24px;} .safety-chart p {color:var(--muted);}
@media(max-width:760px){.safety-stats{grid-template-columns:1fr;}}
</style>
