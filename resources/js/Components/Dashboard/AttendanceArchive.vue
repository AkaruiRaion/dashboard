<script setup>
import { computed, ref, watch } from 'vue';
import AttendanceEvidence from './AttendanceEvidence.vue';
import AttendanceFactDialog from './AttendanceFactDialog.vue';
import AttendanceMatrix from './AttendanceMatrix.vue';
import AttendanceIndicator from './AttendanceIndicator.vue';
import AttendancePanel from './AttendancePanel.vue';
import { attendanceUnit, count, dateLabel } from './attendanceNumbers.js';

const props = defineProps({ publishedRows: Array });
const selectedDate = ref('');
const dialog = ref(null);
const matrixFacts = computed(() => props.publishedRows.map(row => ({
    fact_id: row.division_id + '/' + row.report_date, display_name: row.division_name, identity: attendanceUnit(row.division_name),
    unit_title: row.division_name, selector_date: row.report_date, reported_period_text: dateLabel(row.report_date),
    plan: row.plan, fact: row.actual, absent: row.absent, absent_without_valid_reason: row.unexcused,
    reason: row.comment, metric: 'Явочная численность', safe: true, published: true,
})));
const matrixDates = computed(() => [...new Set(matrixFacts.value.map(row => row.selector_date))].sort());
const filteredMeetings = computed(() => matrixDates.value.map(date => ({
    id: date, date, formal_reports: matrixFacts.value.filter(row => row.selector_date === date).length,
})));
const byDate = computed(() => matrixFacts.value.filter(row => row.selector_date === selectedDate.value));
const months = ['Янв','Фев','Мар','Апр','Май','Июн','Июл','Авг','Сен','Окт','Ноя','Дек'];
watch(matrixDates, dates => { if (!dates.includes(selectedDate.value)) selectedDate.value = dates.at(-1) ?? ''; }, { immediate: true });
</script>

<template>
    <section aria-label="Явка">
        <template v-if="filteredMeetings.length">
            <nav class="v35-timeline" aria-label="Отчётные даты">
                <button v-for="meeting in filteredMeetings" :key="meeting.id" :aria-pressed="selectedDate === meeting.date" :class="{active:selectedDate === meeting.date}" @click="selectedDate = meeting.date">
                    <b>{{ meeting.date.slice(-2) }}</b><span>{{ months[Number(meeting.date.slice(5,7)) - 1] }}</span><small>{{ meeting.formal_reports }} доклада</small>
                </button>
            </nav>
            <div class="v35-archive-head"><h2>Явка за {{ dateLabel(selectedDate) }}</h2><span>{{ byDate.length }} записей</span></div>
        </template>
        <AttendanceMatrix v-if="matrixDates.length" :dates="matrixDates" :facts="matrixFacts" @fact="dialog.open($event)"/>
        <template v-if="filteredMeetings.length">
            <details class="v36-collapse"><summary>Показать доклады по подразделениям ▾</summary>
                <AttendancePanel title="Доложено по подразделениям">
                    <div class="v35-person-list">
                        <button v-for="item in byDate" :key="item.fact_id" class="v35-person" @click="dialog.open(item)">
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
        <slot v-if="!matrixDates.length" name="empty"/>
        <AttendanceFactDialog ref="dialog"/>
    </section>
</template>
