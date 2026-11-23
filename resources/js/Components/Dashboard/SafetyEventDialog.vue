<script setup>
import { computed, nextTick, ref } from 'vue';
import { dateLabel } from './attendanceNumbers.js';

const dialog = ref(null);
const options = ref([]);
const current = ref(null);
const documentOpen = ref(false);
const lines = value => (value ?? '').split(/\r?\n/).map(line => line.trim()).filter(Boolean);
const measures = computed(() => lines(current.value?.measures).map(line => {
    const [name, ...rest] = line.split('|');
    const due = rest.join('|').trim();
    return { name: name.trim(), due: /^\d{4}-\d{2}-\d{2}$/.test(due) ? dateLabel(due) : due || '—' };
}));
async function open(events) {
    options.value = events;
    current.value = events.length === 1 ? events[0] : null;
    documentOpen.value = false;
    await nextTick();
    dialog.value.showModal();
}
defineExpose({ open });
</script>
<template>
    <dialog ref="dialog" class="attendance-dialog safety-dialog" aria-labelledby="safety-dialog-title" @click.self="dialog.close()">
        <header class="v31-modalhead"><h2 id="safety-dialog-title">{{ documentOpen ? 'Документ-основание' : current ? 'Событие безопасности · ' + dateLabel(current.event_date) : 'События за день' }}</h2>
            <form method="dialog"><button autofocus aria-label="Закрыть">×</button></form>
        </header>
        <div class="v31-modalbody">
            <template v-if="!current"><button v-for="event in options" :key="event.id" class="source-link" @click="current = event">{{ event.division_name }} · {{ event.description }}</button></template>
            <template v-else>
                <span class="badge">REAL</span>
                <template v-if="documentOpen">
                    <dl><dt>Форма</dt><dd>{{ current.document_form || '—' }}</dd><dt>Номер</dt><dd>{{ current.document_number }}</dd>
                        <dt>Дата акта</dt><dd>{{ dateLabel(current.document_date) }}</dd><dt>Дата происшествия</dt><dd>{{ dateLabel(current.event_date) }}</dd>
                        <dt>Источник</dt><dd>{{ current.source_label || 'Дневной отчёт · ' + dateLabel(current.report_date) }}</dd></dl>
                    <button class="source-link" @click="documentOpen = false">← К событию</button>
                </template>
                <template v-else>
                    <dl><dt>Дата происшествия</dt><dd>{{ dateLabel(current.event_date) }}</dd><dt>Подразделение</dt><dd>{{ current.division_name }}</dd>
                        <dt>Номер в журнале</dt><dd>{{ current.event_number }}</dd><dt>Вид / тяжесть</dt><dd>{{ current.severity || '—' }}</dd>
                        <dt>Оборудование</dt><dd>{{ current.equipment || '—' }}</dd></dl>
                    <h3>Обстоятельства</h3><p>{{ current.description }}</p><p v-if="current.source_note">{{ current.source_note }}</p>
                    <template v-if="current.causes"><h3>Причины из акта</h3><ul><li v-for="(line,i) in lines(current.causes)" :key="i">{{ line }}</li></ul></template>
                    <template v-if="measures.length"><h3>Мероприятия из акта</h3><div class="v31-table"><table><thead><tr><th>Мероприятие</th><th>Срок</th></tr></thead>
                        <tbody><tr v-for="(row,i) in measures" :key="i"><td>{{ row.name }}</td><td>{{ row.due }}</td></tr></tbody></table></div></template>
                    <h3>Источник</h3><button v-if="current.document_number" class="source-link" @click="documentOpen = true">Акт № {{ current.document_number }} от {{ dateLabel(current.document_date) }}</button>
                    <p v-else>{{ current.source_label || 'Дневной отчёт · ' + dateLabel(current.report_date) }}</p>
                </template>
            </template>
        </div>
    </dialog>
</template>
<style scoped>
dl {display:grid;grid-template-columns:minmax(8rem,1fr) 2fr;gap:10px 20px;margin:18px 0;}
dt {color:var(--muted);} dd {margin:0;} h3 {margin:18px 0 6px;} p,dd,td {overflow-wrap:anywhere;}
</style>
