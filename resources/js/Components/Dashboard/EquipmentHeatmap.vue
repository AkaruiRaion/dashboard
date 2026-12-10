<script setup>
import { computed, ref } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';
import { shortMonth, unitOrder } from './equipmentNumbers.js';

const props = defineProps({ groups: Array, months: Array });
defineEmits(['cell']);
const sortBy = ref(null), desc = ref(false);
const columns = computed(() => [...props.months.map(m=>({key:m.month,label:shortMonth(m.month),cutoff:m.cutoff})),{key:'all',label:'Σ'}]);
function sort(key) {
    desc.value = key===sortBy.value ? !desc.value : key!=='unit';
    sortBy.value = key;
}
function value(group,key) {
    return key==='all' ? group.unplanned : group.rows.find(row=>row.month===key)?.unplanned;
}
const groups = computed(() => [...props.groups].sort((a,b) => {
    const key=sortBy.value;
    if(key==null || key==='unit') return (desc.value?-1:1)*unitOrder(a.unit,b.unit);
    const left=value(a,key),right=value(b,key);
    if(left==null || right==null) return Number(left==null)-Number(right==null);
    return (desc.value?-1:1)*(left-right);
}));
const maximum=computed(()=>Math.max(1,...props.groups.map(g=>g.unplanned)));
const arrow=key=>sortBy.value===key ? (desc.value?'▼':'▲') : '↕';
</script>
<template>
    <div class="eq-heatwrap"><table><thead><tr>
        <th><button @click="sort('unit')">Подразделение {{ arrow('unit') }}</button></th>
        <th v-for="c in columns" :key="c.key"><button @click="sort(c.key)">{{ c.label }} {{ arrow(c.key) }}</button><small v-if="c.cutoff">по {{ dateLabel(c.cutoff).slice(0,5) }}</small></th>
    </tr></thead><tbody><tr v-for="g in groups" :key="g.unit">
        <th>{{ g.label }}</th><td v-for="c in columns" :key="c.key"><button v-if="value(g,c.key)!=null"
            :style="{'--heat':(7+value(g,c.key)/maximum*53)+'%'}" :data-tip="g.label+' · '+c.label+' · Внеплановые ремонты: '+count(value(g,c.key))"
            @click="$emit('cell',g.unit,c.key)">{{ count(value(g,c.key)) }}</button><template v-else>—</template></td>
    </tr></tbody></table></div><div class="eq-scale">Меньше <i/> Больше · внеплановые ремонты</div>
</template>
