<script setup>
import { computed, nextTick, ref, useId } from 'vue';
import { dateLabel } from './attendanceNumbers.js';

const titleId = useId();
const dialog = ref(null);
const options = ref([]);
const current = ref(null);
const documentOpen = ref(false);
const descending = ref(true);
const lines = value => (value ?? '').split(/\r?\n/).map(line => line.trim()).filter(Boolean);
const measures = computed(() => lines(current.value?.measures).map(line => {
    const [name, ...rest] = line.split('|');
    const due = rest.join('|').trim();
    const date = /^\d{4}-\d{2}-\d{2}$/.test(due) ? due : null;
    return { name: name.trim(), date, due: date ? dateLabel(date) : due || '—' };
}).sort((a, b) => {
    if (a.date && !b.date) return -1;
    if (!a.date && b.date) return 1;
    return (a.date ?? a.due).localeCompare(b.date ?? b.due, 'ru') * (descending.value ? -1 : 1);
}));
function select(event) {
    current.value = event;
    documentOpen.value = false;
    descending.value = true;
    dialog.value.scrollTop = 0;
}
async function open(events) {
    if (!events.length) return;
    options.value = events;
    current.value = events.length === 1 ? events[0] : null;
    documentOpen.value = false;
    descending.value = true;
    await nextTick();
    dialog.value.showModal();
    dialog.value.scrollTop = 0;
}
function close() {
    dialog.value?.close();
}
async function showDocument(value) {
    documentOpen.value = value;
    await nextTick();
    dialog.value.scrollTop = 0;
    dialog.value.querySelector('header button').focus();
}
defineExpose({ open, close });
</script>
<template>
    <dialog ref="dialog" class="attendance-dialog safety-dialog" :class="{wide: current && !documentOpen}" :aria-labelledby="titleId" @click.self="close">
        <header class="v31-modalhead"><h2 :id="titleId">{{ documentOpen ? 'Документ-основание' : current ? 'Событие безопасности · ' + dateLabel(current.event_date) : 'События за день' }}</h2>
            <form method="dialog"><button autofocus aria-label="Закрыть">×</button></form>
        </header>
        <div class="v31-modalbody">
            <template v-if="!current">
                <p>{{ dateLabel(options[0]?.event_date) }} · Выберите событие</p>
                <ul class="safety-event-options"><li v-for="event in options" :key="event.id"><button class="source-link" @click="select(event)">{{ event.division_name }} · {{ event.description }}</button></li></ul>
            </template>
            <template v-else>
                <template v-if="documentOpen">
                    <dl class="safety-details">
                        <div><dt>Форма</dt><dd>{{ current.document_form || '—' }}</dd></div><div><dt>Номер</dt><dd>{{ current.document_number }}</dd></div>
                        <div><dt>Дата акта</dt><dd>{{ dateLabel(current.document_date) }}</dd></div><div><dt>Дата происшествия</dt><dd>{{ dateLabel(current.event_date) }}</dd></div>
                        <div><dt>Источник</dt><dd>{{ current.source_label || (current.report_date ? 'Дневной отчёт · ' + dateLabel(current.report_date) : '—') }}</dd></div>
                    </dl>
                    <button class="source-link safety-return" @click="showDocument(false)">← К событию</button>
                </template>
                <template v-else>
                    <dl class="safety-details">
                        <div><dt>Дата происшествия</dt><dd>{{ dateLabel(current.event_date) }}</dd></div><div><dt>Подразделение</dt><dd>{{ current.division_name }}</dd></div>
                        <div><dt>Вид / тяжесть</dt><dd>{{ current.severity || '—' }}</dd></div><div><dt>Оборудование</dt><dd>{{ current.equipment || '—' }}</dd></div>
                    </dl>
                    <h3>Обстоятельства</h3><p class="safety-narrative">{{ current.description }}</p><p v-if="current.source_note" class="safety-narrative">{{ current.source_note }}</p>
                    <template v-if="current.causes"><h3>Причины из акта</h3><ul><li v-for="(line,i) in lines(current.causes)" :key="i">{{ line }}</li></ul></template>
                    <template v-if="measures.length"><h3>Мероприятия из акта</h3><div class="v31-table"><table><thead><tr><th>Мероприятие</th><th :aria-sort="descending ? 'descending' : 'ascending'">
                        <button class="v36-sort active" aria-label="Сортировать: Срок" @click="descending = !descending">Срок <span aria-hidden="true">{{ descending ? '▼' : '▲' }}</span></button>
                    </th></tr></thead>
                        <tbody><tr v-for="(row,i) in measures" :key="i"><td>{{ row.name }}</td><td>{{ row.due }}</td></tr></tbody></table></div></template>
                    <h3>Источник</h3><button v-if="current.document_number" class="source-link" @click="showDocument(true)">Акт № {{ current.document_number }} от {{ dateLabel(current.document_date) }}</button>
                    <p v-else>{{ current.source_label || (current.report_date ? 'Дневной отчёт · ' + dateLabel(current.report_date) : '—') }}</p>
                    <div v-if="options.length > 1" class="safety-return"><button class="source-link" @click="current = null">← К событиям за день</button></div>
                </template>
            </template>
        </div>
    </dialog>
</template>
<style src="../../../css/safety-dashboard.css"></style>
<style scoped>
.safety-dialog.wide {width:min(1100px,94vw);}
.safety-dialog .v31-modalhead {gap:16px;}
.safety-dialog .v31-modalhead button {padding:1px 6px;}
.safety-dialog .safety-details {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:17px;margin:0;}
dt {color:var(--muted);font-size:13px;}
dd {margin:4px 0 0;line-height:1.55;}
p,dd,td {overflow-wrap:anywhere;}
.safety-narrative {white-space:pre-line;}
.safety-dialog .source-link {border:0;border-radius:0;padding:0;text-align:left;}
.safety-return {margin-top:20px;}
.safety-event-options {padding-left:20px;}
.safety-event-options li + li {margin-top:12px;}
@media(max-width:760px){.safety-dialog .safety-details{grid-template-columns:1fr;}.safety-dialog .v31-modalhead h2{font-size:20px;}}
</style>
