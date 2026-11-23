<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import AttendanceEvidence from './AttendanceEvidence.vue';
import AttendanceFactDialog from './AttendanceFactDialog.vue';
import AttendanceMatrix from './AttendanceMatrix.vue';
import AttendancePair from './AttendancePair.vue';
import AttendancePanel from './AttendancePanel.vue';
import { count, dateLabel } from './attendanceNumbers.js';

const props = defineProps({ url: String, overviewUrl: String });
const meetings = ref([]);
const facts = ref([]);
const selectedDate = ref('');
const division = ref('');
const role = ref('');
const dialog = ref(null);
const loading = ref(true);
const error = ref('');
const controller = new AbortController();
const byDate = computed(() => facts.value.filter(fact => fact.selector_date === selectedDate.value));
const options = key => [...new Set(byDate.value.map(fact => fact[key]).filter(Boolean))].sort((a,b) => a.localeCompare(b,'ru',{numeric:true}));
const divisions = computed(() => options('report_division'));
const roles = computed(() => options('report_role'));
const records = computed(() => byDate.value.filter(fact => (!division.value || fact.report_division === division.value) && (!role.value || fact.report_role === role.value)));
const monthName = date => new Intl.DateTimeFormat('ru', {day:'numeric', month:'long', timeZone:'UTC'}).format(new Date(date + 'T00:00:00Z')).split(' ')[1];
function clear() { division.value = ''; role.value = ''; }
function select(date) { selectedDate.value = date; clear(); }
async function load() {
    loading.value = true;
    error.value = '';
    try {
        const response = await fetch(props.url, {headers:{Accept:'application/json'}, signal: controller.signal, cache:'no-store'});
        if (response.status === 401 || response.status === 403) { window.location.replace(props.overviewUrl); return; }
        if (!response.ok) throw new Error();
        const result = await response.json();
        meetings.value = result.meetings;
        facts.value = result.facts;
        select(meetings.value.at(-1)?.date ?? '');
    } catch (err) {
        if (err.name !== 'AbortError') error.value = 'Не удалось загрузить архив.';
    } finally { loading.value = false; }
}
onMounted(load);
onUnmounted(() => controller.abort());
</script>

<template>
    <section aria-label="Архив селекторов">
        <p v-if="loading" role="status">Загрузка архива…</p>
        <p v-else-if="error" role="alert">{{ error }} <button @click="load">Повторить</button></p>
        <p v-else-if="!meetings.length">Архив ещё не перенесён.</p>
        <template v-else>
            <nav class="v35-timeline" aria-label="Даты селекторов">
                <button v-for="meeting in meetings" :key="meeting.id" :aria-pressed="selectedDate === meeting.date" :class="{active:selectedDate === meeting.date}" @click="select(meeting.date)">
                    <b>{{ meeting.date.slice(-2) }}</b><span>{{ monthName(meeting.date) }}</span><small>{{ meeting.formal_reports }} доклада</small>
                </button>
            </nav>
            <div class="v35-archive-head"><h2>Явка · селектор {{ dateLabel(selectedDate) }}</h2><span class="badge asr" title="Реальная историческая запись. Данные извлечены из автоматической расшифровки селектора.">REAL-ASR</span><span>{{ byDate.length }} записей</span></div>
            <AttendanceMatrix v-bind="{meetings,facts}" @fact="dialog.open($event)"/>
            <details class="v36-collapse"><summary>Показать доклады по подразделениям ▾</summary>
                <AttendancePanel title="Доложено по подразделениям">
                    <div class="v31-filters">
                        <label>Подразделение<select v-model="division"><option value="">Все</option><option v-for="name in divisions" :key="name">{{ name }}</option></select></label>
                        <label>Роль докладчика<select v-model="role"><option value="">Все</option><option v-for="name in roles" :key="name">{{ name }}</option></select></label>
                        <button @click="clear">Все докладчики</button>
                    </div>
                    <p v-if="!records.length" class="empty-selection">В этом отборе нет докладов по явке.</p>
                    <div v-else class="v35-person-list">
                        <button v-for="item in records" :key="item.fact_id" class="v35-person" @click="dialog.open(item)">
                            <b :title="item.unit_title">{{ item.display_name }}</b>
                            <AttendancePair v-bind="{plan:item.plan, fact:item.fact, safe:item.safe}"/>
                            <small>Отсутствует {{ count(item.absent) }} · Без уважительной причины {{ count(item.absent_without_valid_reason) }}</small>
                        </button>
                    </div>
                </AttendancePanel>
            </details>
            <details class="v36-collapse"><summary>Показать первичные записи ▾</summary>
                <AttendancePanel title="Первичные записи явки" subtitle="ASR-кандидаты не участвуют в математических итогах">
                    <AttendanceEvidence :records="byDate" @fact="dialog.open($event)"/>
                </AttendancePanel>
            </details>
            <AttendanceFactDialog ref="dialog"/>
        </template>
    </section>
</template>
