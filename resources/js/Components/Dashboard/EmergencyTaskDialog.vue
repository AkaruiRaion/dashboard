<script setup>
import { onUnmounted, ref } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';
const props = defineProps({ recordUrl: String, overviewUrl: String });
const modal = ref(null);
const record = ref(null);
const sources = ref(null);
const loading = ref(false);
const error = ref('');
let pending;
function cancel() { pending?.abort(); loading.value = false; }
function open() { if (!modal.value.open) modal.value.showModal(); }
function close() { cancel(); modal.value?.close(); }
function source(items, keepRecord = false) {
    cancel(); sources.value = items; error.value = '';
    if (!keepRecord) record.value = null;
    open();
}
async function detail(row) {
    cancel();
    const request = pending = new AbortController();
    record.value = null; sources.value = null; error.value = ''; loading.value = true; open();
    try {
        const response = await fetch(props.recordUrl.replace('__id__', row.id), { headers: { Accept: 'application/json' }, cache: 'no-store', signal: request.signal });
        if ([401, 403].includes(response.status)) { window.location.replace(props.overviewUrl); return; }
        if (!response.ok) throw new Error();
        const data = await response.json();
        if (!request.signal.aborted) record.value = data;
    } catch { if (!request.signal.aborted) error.value = 'Не удалось открыть задание. Откройте его ещё раз.'; }
    finally { if (request === pending) loading.value = false; }
}
defineExpose({ detail, source, close });
onUnmounted(cancel);
</script>
<template>
    <dialog ref="modal" class="attendance-dialog emergency-dialog" aria-labelledby="emergency-detail-title" @close="cancel" @click.self="close">
        <header class="v31-modalhead">
            <h2 id="emergency-detail-title">{{ sources ? 'Источник' : record ? 'АЗ №' + record.number + (record.preliminary ? ' · предварительное прочтение' : '') : 'Аварийное задание' }}</h2>
            <form method="dialog"><button autofocus aria-label="Закрыть">×</button></form>
        </header>
        <div class="v31-modalbody">
            <p v-if="loading" role="status">Загрузка задания…</p><p v-else-if="error" role="alert">{{ error }}</p>
            <template v-else-if="sources">
                <p v-for="text in sources" :key="text">{{ text }}</p><p v-if="!sources.length">В выборке нет документов.</p>
                <button v-if="record" @click="sources = null">← Вернуться к заданию</button>
            </template>
            <template v-else-if="record">
                <dl class="emergency-kv">
                    <div><dt>Дата выдачи</dt><dd>{{ dateLabel(record.issue_date) }}</dd></div>
                    <div><dt>Адресат</dt><dd>{{ record.recipient }}</dd></div>
                    <div><dt>Ответственный / исполнитель</dt><dd>{{ record.owner || 'Не указан' }}</dd></div>
                    <div><dt>Причина</dt><dd>{{ record.reason || 'Причина не указана в документе' }}</dd></div>
                    <div><dt>Срок</dt><dd>{{ record.original_due_date ? dateLabel(record.original_due_date) : record.due_text || 'Не указан' }}</dd></div>
                    <div><dt>Состояние</dt><dd>{{ record.state }}</dd></div>
                    <div><dt>Изменённый установленный срок</dt><dd>{{ record.due_date !== record.original_due_date ? dateLabel(record.due_date) : '—' }}</dd></div>
                </dl>
                <div v-if="record.positions.length" class="v31-table"><table>
                    <thead><tr><th>Позиция</th><th>Количество</th><th>Единица</th><th>Срок</th></tr></thead>
                    <tbody><tr v-for="(position, index) in record.positions" :key="index"><td>{{ position.object }}</td><td>{{ count(position.qty) }}</td><td>{{ position.unit || '—' }}</td><td>{{ dateLabel(position.due) }}</td></tr></tbody>
                </table></div>
                <details open><summary>Полная текстовая расшифровка документа</summary><div class="emergency-source-text">{{ record.description }}</div></details>
                <h3>Ежедневные сообщения</h3>
                <div v-if="record.updates.length" class="v31-table"><table>
                    <thead><tr><th>Дата доклада</th><th>Состояние / основание</th><th>Сделано</th><th>Накопленный факт</th><th>Ожидаемая дата</th></tr></thead>
                    <tbody><tr v-for="(update, index) in record.updates" :key="index">
                        <td>{{ dateLabel(update.report_date) }}</td><td>{{ update.state }}<small>{{ update.basis }}</small></td>
                        <td>{{ update.done || '—' }}<details v-if="update.actual_date || update.remaining || update.new_due_date"><summary>Подробности сообщения</summary>
                            <p v-if="update.actual_date">Фактическая дата: {{ dateLabel(update.actual_date) }}</p>
                            <p v-if="update.remaining">Осталось / препятствие: {{ update.remaining }}</p>
                            <p v-if="update.new_due_date">Новый срок: {{ dateLabel(update.new_due_date) }} · {{ update.due_basis }}</p>
                        </details></td>
                        <td>{{ count(update.cumulative) }}<small>{{ update.position_number ? 'Позиция ' + update.position_number : 'Задание' }}</small></td><td>{{ dateLabel(update.expected_date) }}</td>
                    </tr></tbody>
                </table></div>
                <p v-else>Сведения о выполнении не представлены.</p>
                <div class="emergency-actions"><button class="source-link" @click="source([record.source], true)">Источник</button><a v-if="record.updateUrl" :href="record.updateUrl">Обновить существующее АЗ</a></div>
            </template>
        </div>
    </dialog>
</template>
