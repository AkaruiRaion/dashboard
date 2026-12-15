<script setup>
import { computed, ref, onUnmounted } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';
import QualityRegister from './QualityRegister.vue';
import QualityTrend from './QualityTrend.vue';

const props = defineProps({ recordUrl: String, overviewUrl: String });
const modal = ref(null);
const sourceModal = ref(null);
const sourceRows = ref([]);
const group = ref(null);
const record = ref(null);
const loading = ref(false);
const error = ref('');
const sourceGroups = computed(() => {
    const files = new Map();
    for (const row of sourceRows.value) {
        const key = JSON.stringify([row.source_label, row.sheet]);
        if (!files.has(key)) files.set(key, { file: row.source_label, sheet: row.sheet, rows: new Set() });
        if (row.source_row != null) files.get(key).rows.add(row.source_row);
    }
    return [...files.values()].map(file => ({ ...file, rows: [...file.rows].sort((a, b) => a - b) }));
});
let pending;
function cancel() {
    pending?.abort();
    loading.value = false;
}
function open() {
    if (!modal.value.open) modal.value.showModal();
}
function list(selection) {
    cancel();
    group.value = selection;
    record.value = null;
    error.value = '';
    open();
}
function sources(rows) {
    sourceRows.value = rows;
    if (!sourceModal.value.open) sourceModal.value.showModal();
}
async function detail(row) {
    if (!modal.value.open) group.value = null;
    cancel();
    const request = pending = new AbortController();
    record.value = null;
    loading.value = true;
    error.value = '';
    open();
    try {
        const response = await fetch(props.recordUrl.replace('__id__', row.id), {
            headers: { Accept: 'application/json' }, cache: 'no-store', signal: request.signal,
        });
        if ([401, 403].includes(response.status)) {
            window.location.replace(props.overviewUrl);
            return;
        }
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (!request.signal.aborted) record.value = data;
    } catch {
        if (!request.signal.aborted) error.value = 'Не удалось открыть запись. Откройте её ещё раз.';
    } finally {
        if (request === pending) loading.value = false;
    }
}
function close() {
    cancel();
    sourceModal.value?.close();
    modal.value?.close();
}
defineExpose({ list, detail, sources, close });
onUnmounted(cancel);
</script>
<template>
    <dialog ref="modal" class="attendance-dialog quality-evidence" aria-labelledby="quality-detail-title" @close="cancel" @click.self="close">
        <header class="v31-modalhead">
            <h2 id="quality-detail-title">{{ record ? 'Запись по акту № ' + record.act_number : group?.title || 'Запись по акту' }}</h2>
            <form method="dialog"><button autofocus aria-label="Закрыть">×</button></form>
        </header>
        <div class="v31-modalbody">
            <p v-if="loading" role="status">Загрузка записи…</p>
            <p v-else-if="error" role="alert">{{ error }}</p>
            <template v-else-if="record">
                <dl class="quality-fields">
                    <div><dt>Цех</dt><dd>{{ record.unit_label }}</dd></div>
                    <div><dt>Обозначение ПП</dt><dd>{{ record.part }}</dd></div>
                    <div><dt>Наименование ПП</dt><dd>{{ record.part_name ?? '—' }}</dd></div>
                    <div><dt>Изделие — тип</dt><dd>{{ record.product ?? '—' }}</dd></div>
                    <div><dt>№ акта</dt><dd>{{ record.act_number }}</dd></div>
                    <div><dt>Дата акта</dt><dd>{{ dateLabel(record.act_date) }}</dd></div>
                    <div><dt>Цех-виновник</dt><dd>{{ record.culprit ?? '—' }}</dd></div>
                    <div><dt>{{ record.reported_date ? 'Количество, шт.' : 'Кол-во — единица не указана' }}</dt><dd>{{ count(record.quantity) }}</dd></div>
                    <div><dt>Код отклонения</dt><dd>{{ record.deviation_code ?? '—' }}</dd></div>
                    <div><dt>Причина отклонения</dt><dd>{{ record.cause ?? '—' }}</dd></div>
                    <div><dt>Операция обнаружения</dt><dd>{{ record.operation ?? '—' }}</dd></div>
                    <div><dt>Источник / строка</dt><dd><button class="source-link" @click="sources([record])">Источник</button>
                        <small v-if="record.source_file">{{ record.source_file }} · {{ record.sheet }}!{{ record.source_row }}</small>
                        <small v-else>{{ record.source_label }}<template v-if="record.reported_date"> · {{ dateLabel(record.reported_date) }}</template></small>
                        <small>Редакция {{ record.version }}</small></dd></div>
                </dl>
                <p class="quality-note">Номер акта не является уникальным ID. Тип изделия не задаёт серийный номер двигателя.
                    Цех и цех-виновник — разные поля; коды 0 и 299 не расшифрованы.</p>
                <template v-if="record.mentions.length"><h3>Упоминания в опубликованных отчётах</h3>
                    <ul><li v-for="item in record.mentions" :key="item.division_name + item.report_date">
                        {{ item.division_name }} · {{ dateLabel(item.report_date) }}
                    </li></ul>
                </template>
                <button v-if="group" class="source-link" @click="record = null">← К выборке</button>
            </template>
            <template v-else-if="group">
                <p>Записей по актам · {{ group.rows.length }}</p>
                <QualityTrend v-if="group.series" :rows="group.rows" :series="group.series" @select="list($event)"/>
                <QualityRegister :rows="group.rows" @select="detail"/>
            </template>
        </div>
    </dialog>
    <dialog ref="sourceModal" class="attendance-dialog quality-evidence" aria-labelledby="quality-source-title" @click.self="sourceModal.close()">
        <header class="v31-modalhead"><h2 id="quality-source-title">Источники записей качества</h2>
            <form method="dialog"><button autofocus aria-label="Закрыть источники">×</button></form>
        </header>
        <div class="v31-modalbody">
            <p v-if="!sourceGroups.length">В выбранном периоде записи не представлены.</p>
            <template v-else>
                <p>Реквизиты исходных строк, сохранённые вместе с записями в реестре.</p>
                <ul class="quality-source-list"><li v-for="source in sourceGroups" :key="source.file + source.sheet">
                    <strong>{{ source.file }}</strong><small v-if="source.sheet">Лист {{ source.sheet }} · строки {{ source.rows.join(', ') }}</small>
                </li></ul>
            </template>
        </div>
    </dialog>
</template>
<style scoped>
.quality-fields { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
.quality-fields > div { padding-bottom: 12px; border-bottom: 1px solid var(--line); }
dt { color: var(--muted); font-size: 12px; }
dd { margin: 5px 0 0; overflow-wrap: anywhere; font-weight: 600; }
dd small, .quality-source-list small { display: block; font-weight: 400; color: var(--muted); }
.quality-note { color: var(--muted); padding: 12px 0; border-bottom: 1px solid var(--line); }
.quality-source-list { padding-left: 22px; overflow-wrap: anywhere; }
.quality-source-list li { margin: 16px 0; }
@media (max-width: 700px) { .quality-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 450px) { .quality-fields { grid-template-columns: 1fr; } }
</style>
