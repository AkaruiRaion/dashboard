<script setup>
import { ref, onUnmounted } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';
import QualityRegister from './QualityRegister.vue';

const props = defineProps({ recordUrl: String, overviewUrl: String });
const modal = ref(null);
const group = ref(null);
const record = ref(null);
const loading = ref(false);
const error = ref('');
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
    modal.value?.close();
}
defineExpose({ list, detail, close });
onUnmounted(cancel);
</script>
<template>
    <dialog ref="modal" class="attendance-dialog" aria-labelledby="quality-detail-title" @close="cancel" @click.self="close">
        <header class="v31-modalhead">
            <h2 id="quality-detail-title">{{ record ? 'Запись по акту № ' + record.act_number : group?.title || 'Запись по акту' }}</h2>
            <form method="dialog"><button autofocus aria-label="Закрыть">×</button></form>
        </header>
        <div class="v31-modalbody">
            <p v-if="loading" role="status">Загрузка записи…</p>
            <p v-else-if="error" role="alert">{{ error }}</p>
            <template v-else-if="record">
                <span class="badge">REAL</span>
                <dl>
                    <dt>Цех</dt><dd>{{ record.unit_label }}</dd>
                    <dt>Обозначение ПП</dt><dd>{{ record.part }}</dd>
                    <dt>Наименование ПП</dt><dd>{{ record.part_name ?? '—' }}</dd>
                    <dt>Изделие · тип</dt><dd>{{ record.product ?? '—' }}</dd>
                    <dt>№ акта</dt><dd>{{ record.act_number }}</dd>
                    <dt>Дата акта</dt><dd>{{ dateLabel(record.act_date) }}</dd>
                    <dt>Цех-виновник</dt><dd>{{ record.culprit ?? '—' }}</dd>
                    <dt>Кол-во · единица не указана</dt><dd>{{ count(record.quantity) }}</dd>
                    <dt>Код отклонения</dt><dd>{{ record.deviation_code ?? '—' }}</dd>
                    <dt>Причина отклонения</dt><dd>{{ record.cause ?? '—' }}</dd>
                    <dt>Операция обнаружения</dt><dd>{{ record.operation ?? '—' }}</dd>
                    <dt>Источник / строка</dt><dd>{{ record.source_file }} · {{ record.sheet }}!{{ record.source_row }}</dd>
                </dl>
                <template v-if="record.mentions.length"><h3>Упоминания в опубликованных отчётах</h3>
                    <ul><li v-for="item in record.mentions" :key="item.division_name + item.report_date">
                        {{ item.division_name }} · {{ dateLabel(item.report_date) }}
                    </li></ul>
                </template>
                <button v-if="group" class="source-link" @click="record = null">← К выборке</button>
            </template>
            <template v-else-if="group">
                <p>Записей по актам · {{ group.rows.length }}</p>
                <div v-if="group.series" class="v31-table"><table>
                    <thead><tr><th>Период</th><th>Количество записей</th></tr></thead>
                    <tbody><tr v-for="bin in group.series" :key="bin.from"><td>{{ dateLabel(bin.from) }} — {{ dateLabel(bin.to) }}</td><td>{{ bin.count || '—' }}</td></tr></tbody>
                </table></div>
                <QualityRegister :rows="group.rows" @select="detail"/>
            </template>
        </div>
    </dialog>
</template>
<style scoped>
dl { display: grid; grid-template-columns: minmax(115px,35%) 1fr; gap: 8px 16px; }
dt { color: var(--muted); }
dd { margin: 0; overflow-wrap: anywhere; }
</style>
