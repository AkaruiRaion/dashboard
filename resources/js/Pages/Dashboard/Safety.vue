<script setup>
import { computed, ref, watch } from 'vue';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import DashboardFilters from '../../Components/Dashboard/AttendanceFilters.vue';
import DashboardPanel from '../../Components/Dashboard/AttendancePanel.vue';
import SafetyTimeline from '../../Components/Dashboard/SafetyTimeline.vue';
import SafetyEventDialog from '../../Components/Dashboard/SafetyEventDialog.vue';
import { count, dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({ safety: Object, safetyUrl: String, overviewUrl: String, from: String, to: String, today: String,
    period: String, division: [Number,String], divisions: Array, errors: Object });
const dialog = ref(null);
watch(() => props.safety, () => dialog.value?.close());
const sortKey = ref('event_date');
const descending = ref(true);
const columns = [['event_date','Дата происшествия'],['division_name','Подразделение']];
const rows = computed(() => [...props.safety.events].sort((a,b) =>
    String(a[sortKey.value] ?? '').localeCompare(String(b[sortKey.value] ?? ''), 'ru', {numeric:true}) * (descending.value ? -1 : 1)));
function sort(key) {
    descending.value = sortKey.value === key ? !descending.value : key === 'event_date';
    sortKey.value = key;
}
</script>
<template>
    <DashboardLayout><div class="attendance safety">
        <div class="safety-heading"><h1>Безопасность</h1><p v-if="to">Состояние на {{ dateLabel(to) }}</p></div>
        <DashboardFilters :url="safetyUrl" v-bind="{period,today,from,to,division,divisions}" day-label="Сутки" :show-division="!!division">
            <template #period-summary>{{ dateLabel(from) }} — {{ dateLabel(to) }} · состояние на дату ДО</template>
        </DashboardFilters>
        <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
        <a class="safety-back" :href="overviewUrl">← Назад</a>
        <div class="safety-stats">
            <div><span>Дней без травм</span><b>{{ safety.days == null ? 'Нет данных' : count(safety.days) }}</b></div>
            <div><span>Событий за выбранный период</span><b>{{ safety.count == null ? '0' : count(safety.count) }}</b></div>
            <div><span>Последнее событие</span><b>{{ dateLabel(safety.lastDate) }}</b></div>
        </div>
        <DashboardPanel title="События за выбранный период"><div class="safety-chart">
            <SafetyTimeline v-if="from && to" :from="from" :to="to" :events="safety.timeline" @select="dialog.open($event)"/>
            <p v-if="!from || !to" class="empty-selection">Нет данных за отчётные сутки.</p>
        </div></DashboardPanel>
        <DashboardPanel class="safety-journal" title="Журнал безопасности" subtitle="События до даты ДО; периодный счётчик и шкала событий — за ОТ–ДО">
            <div v-if="rows.length" class="v31-table"><table><thead><tr>
                <th v-for="[key,label] in columns" :key="key" :aria-sort="sortKey === key ? descending ? 'descending' : 'ascending' : 'none'">
                    <button class="v36-sort" :class="{active: sortKey === key}" :aria-label="'Сортировать: ' + label" @click="sort(key)">{{ label }} <span aria-hidden="true">{{ sortKey === key ? descending ? '▼' : '▲' : '↕' }}</span></button>
                </th><th>Событие</th><th>Документ</th>
            </tr></thead><tbody>
                <tr v-for="row in rows" :key="row.id" :data-id="row.id" tabindex="0" aria-haspopup="dialog"
                    @click="dialog.open([row])" @keydown.enter.prevent="dialog.open([row])" @keydown.space.prevent="dialog.open([row])">
                    <td>{{ dateLabel(row.event_date) }}</td><td>{{ row.division_name }}</td>
                    <td>{{ row.description }}</td>
                    <td>{{ row.document_number ? 'Акт № ' + row.document_number + ' от ' + dateLabel(row.document_date) : '—' }}</td>
                </tr></tbody></table></div>
            <p v-else class="empty-selection">В этом отборе нет событий.</p>
        </DashboardPanel>
        <SafetyEventDialog ref="dialog"/>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style src="../../../css/safety-dashboard.css"></style>
<style scoped>
.safety-heading {margin-bottom:18px;}
.safety-heading h1 {margin:0;line-height:1.2;}
.safety-heading p {margin-top:8px;color:var(--muted);}
.safety-back {display:inline-block;margin-bottom:15px;color:var(--blue);text-decoration:none;}
.safety-back:hover {text-decoration:underline;}
.safety-stats {display:flex;flex-wrap:wrap;gap:17px;margin-bottom:18px;}
.safety-stats div {padding:21px 24px;border-radius:12px;border-left:3px solid var(--blue);background:var(--panel);}
.safety-stats span {color:var(--muted);font-size:14px;line-height:1.4;}
.safety-stats b {display:block;margin-top:10px;font-size:clamp(30px,2.2vw,40px);line-height:1.2;letter-spacing:-.7px;}
.safety-chart {padding:20px 24px;}
.safety .safety-journal {margin-top:25px;}
@media(max-width:760px){.safety-stats{gap:12px;}.safety-stats div{padding:17px;}}
</style>
