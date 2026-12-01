<script setup>
import { computed } from 'vue';
import { groups } from './fanSchedule.js';
import { dateLabel } from './attendanceNumbers.js';
const props = defineProps({ rows: Array, month: String, hasPending: Boolean });
const emit = defineEmits(['select']);
const dateMode = defineModel('dateMode');
const sortKey = defineModel('sortKey');
const ascending = defineModel('ascending');
const dates = computed(() => {
    if (dateMode.value === 'release') return [...new Set(props.rows.map(r => r.planned_date))].sort();
    const [year,month] = props.month.split('-').map(Number);
    const days = new Date(Date.UTC(year, month, 0)).getUTCDate();
    return Array.from({length:days},(_,i) => props.month+'-'+String(i+1).padStart(2,'0'));
});
const columns = computed(() => [['model','№ изделия'],...dates.value.map(d=>[d,dateLabel(d).slice(0,5)]),['total','Всего']]);
const models = computed(() => {
    const models = groups(props.rows,'model').map(g=>({...g,cells:new Map(groups(g.rows,'planned_date').map(cell=>[cell.key,cell]))}));
    const value = m => (sortKey.value==='total'?m.fact:m.cells.get(sortKey.value)?.fact)??0;
    return models.sort((a,b) => (ascending.value?1:-1)*(sortKey.value==='model'?a.key.localeCompare(b.key,'ru'):value(a)-value(b)) || b.key.localeCompare(a.key,'ru'));
});
function sort(key) {
    ascending.value = sortKey.value===key?!ascending.value:false;
    sortKey.value = key;
}
const label = g => g.plan+' / '+(g.fact??'—')+(g.complete?' ✓':'');
</script>
<template>
    <div class="fp-matrix-top"><h2>Изделия × даты выпуска</h2><label>Даты:
        <select v-model="dateMode"><option value="all">Все даты графика</option><option value="release">{{ hasPending?'С планом или фактом':'С выпуском' }}</option></select></label></div>
    <div class="fp-table-scroll" tabindex="0" aria-label="Матрица выпуска вентиляторов"><table class="fp-matrix">
        <thead><tr><th v-for="[key,title] in columns" :key="key" scope="col" :aria-sort="sortKey===key?(ascending?'ascending':'descending'):'none'"><button @click="sort(key)">{{ title }} {{ sortKey===key?(ascending?'↑':'↓'):'↕' }}</button></th></tr></thead>
        <tbody><tr v-for="model in models" :key="model.key"><th scope="row"><button class="source-link" @click="emit('select',model.rows)">{{ model.key }}</button></th>
            <td v-for="date in dates" :key="date"><button v-if="model.cells.has(date)" class="fp-cell" :class="{'fp-pending314':!model.cells.get(date).complete}"
                :data-tip="model.key+' · '+dateLabel(date)+' · '+label(model.cells.get(date))" @click="emit('select',model.cells.get(date).rows)">{{ label(model.cells.get(date)) }}</button><template v-else>—</template></td>
            <td><button class="fp-total" :class="{'fp-pending314':!model.complete}" @click="emit('select',model.rows)">{{ label(model) }}</button></td>
        </tr></tbody>
    </table></div><p class="fp-note">План / Факт, шт. · ✓ выполнено в срок · — нет данных</p>
</template>
