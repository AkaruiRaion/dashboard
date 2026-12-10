<script setup>
import { computed, ref } from 'vue';
import { count, percent, ratioColor } from './attendanceNumbers.js';
import { unitOrder } from './equipmentNumbers.js';

const props = defineProps({ rows: Array, series: Boolean });
defineEmits(['select']);
const fields = computed(() => [[props.series ? 'month' : 'unit',props.series ? 'Месяц' : 'Подразделение'],['park','Парк'],['plan','План ППР'],['fact','Факт ППР'],['ratio','Выполнение'],...(props.series ? [['unplanned','Внеплановый']] : [])]);
const by = ref(props.series ? 'month' : 'plan');
const desc = ref(!props.series);
function sort(key) {
    desc.value = by.value === key ? !desc.value : key !== 'unit' && key !== 'month';
    by.value = key;
}
const ratio = row => row.fact != null && row.plan > 0 ? row.fact / row.plan : null;
const sorted = computed(() => [...props.rows].sort((a,b) => {
    const key = by.value;
    const left = key === 'ratio' ? ratio(a) : a[key], right = key === 'ratio' ? ratio(b) : b[key];
    if (left == null || right == null) return Number(left == null)-Number(right == null);
    return (desc.value ? -1 : 1) * (key === 'unit' ? unitOrder(left,right) : left-right);
}));
</script>
<template>
    <div class="v31-table"><table><thead><tr>
        <th v-for="[key,label] in fields" :key="key" :aria-sort="by===key ? (desc?'descending':'ascending') : 'none'">
            <button class="v36-sort" @click="sort(key)">{{ label }} <span>{{ by===key ? (desc?'▼':'▲') : '↕' }}</span></button>
        </th></tr></thead>
        <tbody><tr v-for="row in sorted" :key="series ? row.month : row.unit" tabindex="0" @click="$emit('select',row)" @keydown.enter="$emit('select',row)" @keydown.space.prevent="$emit('select',row)">
            <td>{{ row.label }}</td><td>{{ count(row.park) }}</td><td>{{ count(row.plan) }}</td><td>{{ count(row.fact) }}</td>
            <td><span v-if="ratio(row)!=null" class="eq-performance"><i :style="{background:'conic-gradient('+ratioColor(row.fact,row.plan)+' '+Math.min(100,ratio(row)*100)+'%, var(--track) 0)'}"/>
                <b>{{ percent(row.fact,row.plan) }}</b><small>Δ {{ row.fact>row.plan?'+':'' }}{{ count(row.fact-row.plan) }}</small></span><template v-else>—</template></td>
            <td v-if="series">{{ count(row.unplanned) }}</td>
        </tr></tbody></table></div>
</template>
