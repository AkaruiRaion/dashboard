<script setup>
import { computed, ref } from 'vue';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import AttendanceFilters from '../../Components/Dashboard/AttendanceFilters.vue';
import AttentionEvidence from '../../Components/Dashboard/AttentionEvidence.vue';
import { attentionTypes } from '../../Components/Dashboard/attentionTypes.js';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

const props = defineProps({ rows: Array, sources: Object, overviewUrl: String, journalUrl: String,
    from: String, to: String, today: String, period: String, errors: Object });
const evidence = ref(null);
const unit = ref('');
const kind = ref('');
const status = ref('');
const search = ref('');
const units = computed(() => [...new Set(props.rows.map(row => row.unit).filter(Boolean))].sort((a,b) => a.localeCompare(b, 'ru', { numeric: true })));
const statuses = computed(() => [...new Set(props.rows.map(row => row.status))].sort((a, b) => a.localeCompare(b, 'ru')));
const filtered = computed(() => {
    const term = search.value.trim().toLocaleLowerCase('ru');
    return props.rows.filter(row => (!unit.value || row.unit === unit.value) && (!kind.value || row.kind === kind.value)
        && (!status.value || row.status === status.value)
        && [row.object, row.problem, attentionTypes[row.kind], row.owner].join(' ').toLocaleLowerCase('ru').includes(term));
});
function reset() { unit.value = ''; kind.value = ''; status.value = ''; search.value = ''; }
</script>
<template>
    <DashboardLayout>
        <div class="attendance deviations">
            <h1>Отклонения / поручения</h1>
            <AttendanceFilters :url="journalUrl" v-bind="{ period, today, from, to }" day-label="Сутки">
                <template #filters>
                    <label>Подразделение<select v-model="unit"><option value="">Все</option><option v-for="item in units" :key="item">{{ item }}</option></select></label>
                    <label>Тип записи<select v-model="kind"><option value="">Все</option><option v-for="(_, key) in sources" :key="key" :value="key">{{ attentionTypes[key] }}</option></select></label>
                    <label>Статус<select v-model="status"><option value="">Все</option><option v-for="item in statuses" :key="item">{{ item }}</option></select></label>
                    <label>Найти проблему / объект<input v-model="search" type="search"></label><button @click="reset">Сбросить</button>
                </template>
            </AttendanceFilters>
            <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
            <section class="v31-panel"><header class="v31-panelhead"><div><h2>Журнал<span v-if="filtered.length"> · {{ filtered.length }}</span></h2><p>События периода и незакрытые вопросы на дату ДО</p></div></header>
                <div v-if="filtered.length" class="v31-table"><table><thead><tr>
                    <th>Дата / тип</th><th>Подразделение / объект</th><th>Проблема</th><th>Ответственный</th><th>Срок</th><th>Следующий результат</th><th>Статус / источник</th>
                </tr></thead><tbody><tr v-for="row in filtered.slice(0, 250)" :key="row.kind + ':' + row.id" @click="evidence.open(row)">
                    <td><button class="source-link" @click.stop="evidence.open(row)">{{ dateLabel(row.date) }}</button><small>{{ attentionTypes[row.kind] }}</small></td>
                    <td>{{ row.unit || 'Не указан' }}<small>{{ row.object || '—' }}</small></td><td>{{ row.problem || '—' }}</td>
                    <td>{{ row.owner || 'Не указан в источнике' }}</td><td>{{ row.due ? dateLabel(row.due) : 'Не указан' }}</td><td>{{ row.next || 'Не задан в источнике' }}</td><td>{{ row.status }}<small v-if="row.source">{{ row.source }}</small></td>
                </tr></tbody></table></div>
                <p v-if="!filtered.length" class="empty">По выбранным условиям записей нет.</p>
                <p v-if="filtered.length > 250" class="empty">Показаны первые 250 записей. Уточните отбор для просмотра остальных.</p>
            </section>
            <AttentionEvidence ref="evidence" :sources="sources" :overview-url="overviewUrl"/>
        </div>
    </DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.deviations .v31-table { overflow-x:auto }
.deviations tbody tr { cursor:pointer }
.deviations small { display:block; margin-top:4px; color:var(--muted) }
.empty { padding:16px 20px; color:var(--muted) }
</style>
