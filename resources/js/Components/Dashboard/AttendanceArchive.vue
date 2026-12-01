<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import AttendanceEvidence from './AttendanceEvidence.vue';
import AttendanceFactDialog from './AttendanceFactDialog.vue';
import AttendanceMatrix from './AttendanceMatrix.vue';
import AttendanceIndicator from './AttendanceIndicator.vue';
import AttendancePanel from './AttendancePanel.vue';
import { attendanceUnit, count, dateLabel } from './attendanceNumbers.js';

const props = defineProps({ url: String, overviewUrl: String, from: String, to: String, divisionName: String, publishedRows: Array });
const meetings = ref([]);
const facts = ref([]);
const selectedDate = ref('');
const dialog = ref(null);
const loading = ref(true);
const error = ref('');
const controller = new AbortController();
const divisionFacts = computed(() => facts.value.filter(fact => !props.divisionName ||
    attendanceUnit(fact.identity)?.toLocaleLowerCase('ru') === attendanceUnit(props.divisionName).toLocaleLowerCase('ru')));
const filteredFacts = computed(() => divisionFacts.value.filter(fact => fact.selector_date >= props.from && fact.selector_date <= props.to));
const dates = computed(() => new Set(filteredFacts.value.map(fact => fact.selector_date)));
const filteredMeetings = computed(() => meetings.value.filter(meeting => dates.value.has(meeting.date)));
const archiveRange = computed(() => {
    const days = divisionFacts.value.map(fact => fact.selector_date).sort();
    return days.length ? { from: days[0], to: days.at(-1) } : null;
});
const byDate = computed(() => filteredFacts.value.filter(fact => fact.selector_date === selectedDate.value));
const months = ['Янв','Фев','Мар','Апр','Май','Июн','Июл','Авг','Сен','Окт','Ноя','Дек'];
const reports = computed(() => byDate.value.filter(item => !item.display_name.endsWith(' · подразделение не установлено')));
const matrixFacts = computed(() => {
    const daily = props.publishedRows.map(row => ({
        identity: attendanceUnit(row.division_name), unit_title: row.division_name, selector_date: row.report_date,
        plan: row.plan, fact: row.actual, absent: row.absent, absent_without_valid_reason: row.unexcused,
        safe: true, published: true,
    }));
    const key = row => JSON.stringify([row.selector_date, attendanceUnit(row.identity)]);
    const publishedKeys = new Set(daily.map(key));
    return [...filteredFacts.value.filter(row => !publishedKeys.has(key(row))), ...daily];
});
const matrixDates = computed(() => [...new Set(matrixFacts.value.map(row => row.selector_date))].sort());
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
    } catch (err) {
        if (err.name !== 'AbortError') error.value = 'Не удалось загрузить архив.';
    } finally { loading.value = false; }
}
onMounted(load);
watch(filteredMeetings, items => { if (!items.some(item => item.date === selectedDate.value)) selectedDate.value = items.at(-1)?.date ?? ''; }, { immediate: true });
onUnmounted(() => controller.abort());
</script>

<template>
    <section aria-label="Явка">
        <p v-if="loading" role="status">Загрузка архива…</p>
        <p v-else-if="error" role="alert">{{ error }} <button @click="load">Повторить</button></p>
        <template v-else-if="filteredMeetings.length">
            <nav class="v35-timeline" aria-label="Даты селекторов">
                <button v-for="meeting in filteredMeetings" :key="meeting.id" :aria-pressed="selectedDate === meeting.date" :class="{active:selectedDate === meeting.date}" @click="selectedDate = meeting.date">
                    <b>{{ meeting.date.slice(-2) }}</b><span>{{ months[Number(meeting.date.slice(5,7)) - 1] }}</span><small>{{ meeting.formal_reports }} доклада</small>
                </button>
            </nav>
            <div class="v35-archive-head"><h2>Явка · селектор {{ dateLabel(selectedDate) }}</h2><span>{{ byDate.length }} записей</span></div>
        </template>
        <AttendanceMatrix v-if="matrixDates.length" :dates="matrixDates" :facts="matrixFacts" @fact="dialog.open($event)"/>
        <template v-if="filteredMeetings.length">
            <details class="v36-collapse"><summary>Показать доклады по подразделениям ▾</summary>
                <AttendancePanel title="Доложено по подразделениям">
                    <div class="v35-person-list">
                        <button v-for="item in reports" :key="item.fact_id" class="v35-person" @click="dialog.open(item)">
                            <b :title="item.unit_title">{{ item.display_name }}</b>
                            <AttendanceIndicator :record="item"/>
                            <small v-if="item.quality_flags?.includes('attendance_arithmetic_conflict')" class="v35-asr-uncertain">Есть расхождение в исходных значениях</small>
                            <small>Отсутствует {{ count(item.absent) }} · Отсутствующих без уважительных причин {{ count(item.absent_without_valid_reason) }}</small>
                        </button>
                    </div>
                </AttendancePanel>
            </details>
            <details class="v36-collapse"><summary>Показать первичные записи ▾</summary>
                <AttendancePanel title="Первичные записи явки">
                    <AttendanceEvidence :records="byDate" @fact="dialog.open($event)"/>
                </AttendancePanel>
            </details>
        </template>
        <slot v-if="!loading && !error && !matrixDates.length" name="empty" :archive-range="archiveRange" :record-count="divisionFacts.length"/>
        <AttendanceFactDialog ref="dialog"/>
    </section>
</template>
