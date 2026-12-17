<script setup>
import { computed, ref } from 'vue';
import { count,dateLabel,sszPercent,sszRatio,sszRatioColor } from './attendanceNumbers.js';
const props = defineProps({ rows:Array, limit:{type:Number,default:250}, unitNames:Object });
const emit = defineEmits(['select']);
const cols = [['date','Дата'],['sourceUnit','Цех / подразделение'],['plan','План'],['fact','Факт'],['ratio','Выполнение'],['note','Пояснение'],['sheet','Источник']];
const key = ref('date'), descending = ref(true);
const collator = new Intl.Collator('ru',{numeric:true});
function change(k) {
    descending.value = key.value === k ? !descending.value : k === 'date';
    key.value = k;
}
function value(row) {
    if(key.value === 'ratio') return row.fact != null && row.plan > 0 ? row.fact / row.plan : null;
    return row[key.value];
}
const rows = computed(() => {
    const sorted = [...props.rows].sort((a,b) => {
        const x=value(a), y=value(b);
        if (x == null || y == null) return Number(x == null)-Number(y == null);
        const cmp = typeof x === 'number' ? x-y : collator.compare(x,y);
        return descending.value ? -cmp : cmp;
    });
    return props.limit ? sorted.slice(0,props.limit) : sorted;
});
</script>
<template>
    <div v-if="rows.length" class="v31-table ssz-register"><table><thead><tr>
        <th v-for="[k,label] in cols" :key="k" :aria-sort="k===key ? descending ? 'descending':'ascending' : 'none'"><button class="v36-sort" @click="change(k)">{{ label }} {{ k===key ? descending ? '▼':'▲':'↕' }}</button></th>
    </tr></thead><tbody><tr v-for="r in rows" :key="r.id" @click="emit('select',r)">
        <td><button class="source-link" @click.stop="emit('select',r)">{{ dateLabel(r.date) }}</button></td><td :title="unitNames?.[r.unit] || r.unit">{{ r.sourceUnit }}</td>
        <td>{{ count(r.plan) }}</td><td>{{ count(r.fact) }}</td><td><span class="mini-ring" :style="{'--ratio':Math.min(100,(sszRatio(r.fact,r.plan) ?? 0)*100)+'%','--color':sszRatioColor(r.fact,r.plan)}"/>{{ sszPercent(r.fact,r.plan) }}</td><td>{{ r.note || r.correctionReason || '—' }}</td><td>{{ r.sheet }}<template v-if="r.row"> · стр. {{ r.row }}</template></td>
    </tr></tbody></table></div>
    <p v-else class="empty-selection">В этом отборе нет первичных строк.</p>
    <p v-if="limit && props.rows.length > limit" class="empty-selection">Показано {{ limit }} из {{ count(props.rows.length) }} строк</p>
</template>
<style scoped>
.ssz-register {max-height:530px;overflow:auto;} thead {position:sticky;top:0;z-index:1;background:var(--panel)} td:nth-child(6){min-width:160px;max-width:520px;} td:nth-child(5){white-space:nowrap;} tbody tr{cursor:pointer;}
.mini-ring{display:inline-block;width:18px;height:18px;margin-right:6px;vertical-align:middle;border-radius:50%;background:conic-gradient(var(--color) var(--ratio),var(--track) 0);mask:radial-gradient(transparent 44%,#000 49%);}
</style>
