<script setup>
import { computed, ref } from 'vue';
import SszGrouping from './SszGrouping.vue';
import SszMatrix from './SszMatrix.vue';
import { belowPlan, matrixGroups } from './sszMatrix.js';
import { count, dateLabel, sszPercent, sszRatioColor } from './attendanceNumbers.js';

const props = defineProps({ cells: Array });
const modal = ref(null), context = ref(null), cell = ref(null);
const byCategory = ref(false), onlyBad = ref(false);
const subset = computed(() => {
    if (!context.value) return [];
    const { kind, key } = context.value;
    return props.cells.filter(row => kind === 'month' ? row.date.startsWith(key) : row.unit === key);
});
const groups = computed(() => matrixGroups(subset.value, byCategory.value));
const title = computed(() => {
    if (cell.value) return cell.value.name + ' · ' + dateLabel(cell.value.date);
    if (!context.value) return '';
    const { kind,key } = context.value;
    if (kind === 'shop') return 'ССЗ · '+key;
    const month = new Date(key+'-01T00:00:00Z').toLocaleDateString('ru-RU',{year:'numeric', month:'long', timeZone:'UTC'}).replace(' г.','');
    const lastDate = props.cells.reduce((last, row) => row.date > last ? row.date : last, '');
    const monthEnd = new Date(Date.UTC(+key.slice(0,4), +key.slice(5,7), 0)).getUTCDate();
    const cutoff = lastDate.startsWith(key) && +lastDate.slice(-2) < monthEnd ? ' по '+dateLabel(lastDate).slice(0,5) : '';
    return 'ССЗ · '+month+cutoff;
});
function show() { if (!modal.value.open) modal.value.showModal(); }
function openGroup(kind,key,onlyDeviations=false) {
    cell.value = null;
    context.value = {kind,key};
    byCategory.value = false;
    onlyBad.value = kind === 'month' ? subset.value.some(belowPlan) : onlyDeviations;
    show();
}
function openCell(item) {
    if (!modal.value.open) context.value = null;
    cell.value = item;
    show();
}
function close() { modal.value?.close(); }
defineExpose({openGroup,openCell,close});
</script>
<template>
    <dialog ref="modal" class="attendance-dialog ssz-dialog" aria-labelledby="ssz-matrix-title" @click.self="close">
        <header class="v31-modalhead"><h2 id="ssz-matrix-title">{{ title }}</h2><form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
        <div class="v31-modalbody">
            <template v-if="cell"><button v-if="context" class="source-link" @click="cell=null">← К матрице</button>
                <dl class="ssz-stats"><div><dt>План</dt><dd>{{ count(cell.plan) }}</dd></div><div><dt>Факт</dt><dd>{{ count(cell.fact) }}</dd></div><div><dt>Выполнение</dt><dd :style="{color:sszRatioColor(cell.fact,cell.plan)}">{{ sszPercent(cell.fact,cell.plan) }}</dd></div></dl>
                <article v-for="source in cell.sources" :key="source.id" class="ssz-source"><h3>{{ source.unit }} · Отклонения от ССЗ</h3>
                    <p>{{ source.note || '—' }}</p><p v-if="source.correctionReason">Причина корректировки: {{ source.correctionReason }}</p>
                    <small>{{ source.file ? source.file+' · ' : '' }}{{ source.row ? 'Лист «'+source.sheet+'» · строка '+source.row : source.sheet }}</small>
                </article>
            </template>
            <template v-else-if="context"><div class="ssz-actions"><SszGrouping v-if="context.kind==='month'" modal :category="byCategory" @change="byCategory=$event;onlyBad=false"/>
                <button :aria-pressed="onlyBad" @click="onlyBad=!onlyBad">Только с отклонением</button></div>
                <SszMatrix :groups="groups" :category="byCategory" :only-bad="onlyBad" modal @cell="openCell"/></template>
        </div>
    </dialog>
</template>
