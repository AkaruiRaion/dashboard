<script setup>
import { ref, onUnmounted } from 'vue';
import { count, dateLabel, sszPercent, sszRatioColor } from './attendanceNumbers.js';
import SszRegister from './SszRegister.vue';
const props = defineProps({ recordUrl:String, overviewUrl:String, unitNames:Object });
const modal=ref(null), title=ref(''), rows=ref([]), record=ref(null), status=ref(''), loading=ref(false);
let request;
function list(name, source) {
    cancel();
    title.value=name;
    rows.value=source;
    record.value=null;
    status.value='';
    modal.value.showModal();
}
function cancel() { request?.abort(); loading.value=false; }
async function detail(row) {
    cancel();
    const current = request = new AbortController();
    status.value='';record.value=null;loading.value=true;
    if(!modal.value.open) {title.value='Первичная строка ССЗ'; rows.value=[]; modal.value.showModal();}
    try {
        const response=await fetch(props.recordUrl.replace('__id__',encodeURIComponent(row.id)),{signal:current.signal,headers:{Accept:'application/json'},cache:'no-store'});
        if ([401,403].includes(response.status)) {window.location.replace(props.overviewUrl);return;}
        if(!response.ok) throw new Error();
        const data=await response.json();
        if(!current.signal.aborted) record.value=data;
    } catch { if(!current.signal.aborted) status.value='Не удалось загрузить строку. Откройте её ещё раз.'; }
    finally {if(current===request) loading.value=false;}
}
function close() { cancel(); modal.value?.close(); }
onUnmounted(cancel);
const show = x => typeof x === 'object' && x !== null ? x.error : typeof x === 'number' ? count(x) : x ?? '—';
defineExpose({list,detail,close});
</script>
<template>
    <dialog ref="modal" class="attendance-dialog" aria-labelledby="ssz-evidence-title" @close="cancel" @click.self="close">
        <header class="v31-modalhead"><h2 id="ssz-evidence-title">{{ record ? 'ССЗ · '+record.unit+' · '+dateLabel(record.date) : title }}</h2><form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
        <div class="v31-modalbody">
            <p v-if="loading" role="status">Загрузка строки…</p><p v-else-if="status" role="alert">{{ status }}</p>
            <template v-if="record">
                <p v-if="record.source==='daily'">Дневной отчёт · {{ dateLabel(record.date) }}<br>План · {{ record.planAuthor || '—' }}<br>Факт · {{ record.factAuthor || '—' }}</p>
                <p v-else><template v-if="record.file">{{ record.file }} · </template>Лист {{ record.sheet }}, строка {{ record.row }}<template v-if="record.revision"> · ручная редакция {{ record.revision }}</template></p>
                <dl><dt>План</dt><dd>{{ show(record.plan) }}</dd><dt>Факт</dt><dd>{{ show(record.fact) }}</dd><dt>Выполнение</dt><dd :style="{color:sszRatioColor(record.fact,record.plan)}">{{ sszPercent(record.fact,record.plan) }}</dd>
                <template v-if="record.source==='daily'"><dt>Корректировка ПДО</dt><dd>{{ show(record.planCorrection) }}</dd><dt>Корректировка производства</dt><dd>{{ show(record.factCorrection) }}</dd></template>
                <template v-else><dt>Процент в источнике</dt><dd>{{ record.sourcePercent?.error ? '—' : show(record.sourcePercent) }}</dd><dt>Скор-но</dt><dd>{{ show(record.correction) }}</dd></template></dl>
                <h3>Категории</h3><div class="v31-table"><table><thead><tr><th>Категория</th><th>План</th><th>Факт</th></tr></thead><tbody>
                    <tr v-for="c in record.categories" :key="c[0]"><td>{{ c[0] }}</td><td>{{ show(c[1]) }}</td><td>{{ show(c[2]) }}</td></tr>
                </tbody></table></div>
                <dl><dt>Причина корректировки</dt><dd>{{ record.correctionReason || '—' }}</dd><dt>Примечание</dt><dd>{{ record.note || '—' }}</dd><dt>ОУН</dt><dd>{{ record.oun || '—' }}</dd></dl>
                <button v-if="rows.length" class="source-link" @click="record=null">← К строкам выборки</button>
            </template>
            <SszRegister v-else-if="!loading && rows.length" :rows="rows" :limit="0" :unit-names="unitNames" @select="detail"/>
        </div>
    </dialog>
</template>
<style scoped>
dl{display:grid;grid-template-columns:minmax(120px,35%) 1fr;gap:7px 14px;}dt{color:var(--muted);}dd{margin:0;white-space:pre-line;}h3{margin:12px 0;}
</style>
