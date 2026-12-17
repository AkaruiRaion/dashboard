<script setup>
import { computed, ref, watch } from 'vue';
import { count, dateLabel, sszHeat, sszPercent, sszRatioColor } from './attendanceNumbers.js';
import { compareValues, ratio } from './sszMatrix.js';

const props = defineProps({ groups: Array, category: Boolean, onlyBad: Boolean, modal: Boolean });
const emit = defineEmits(['shop', 'cell']);
const sort = ref(null);
const ascending = ref(true);
const dates = computed(() => {
    const visible = new Set();
    for (const group of props.groups) {
        for (const [date, cell] of group.dates) {
            if (!props.onlyBad || cell.below) visible.add(date);
        }
    }
    return [...visible].sort();
});
const columns = computed(() => [
    ['name', props.category ? 'Категория ССЗ' : 'Цех'], ['plan', 'План'], ['fact', 'Факт'], ['ratio', 'Выполнение'],
    ...dates.value.map(date => [date, dateLabel(date).slice(0, 5)]),
]);
function value(row) {
    if (sort.value === 'ratio') return ratio(row);
    if (['plan', 'fact', 'name'].includes(sort.value)) return row[sort.value];
    const cell = row.dates.get(sort.value);
    return cell && (!props.onlyBad || cell.below) ? ratio(cell) : null;
}
const visibleRows = computed(() => {
    const rows = props.groups.filter(group => !props.onlyBad || [...group.dates.values()].some(cell => cell.below));
    return sort.value ? rows.sort((a, b) => compareValues(value(a), value(b), ascending.value)) : rows;
});
function order(key) {
    ascending.value = sort.value === key ? !ascending.value : key === 'name';
    sort.value = key;
}
watch(() => [props.category, props.onlyBad, props.groups], () => { sort.value = null; });
</script>
<template>
    <div v-if="visibleRows.length" class="ssz-scroll" tabindex="0" aria-label="Матрица выполнения ССЗ"><table class="ssz-matrix">
        <thead><tr><th v-for="[key, label] in columns" :key="key" scope="col" :aria-sort="sort === key ? ascending ? 'ascending' : 'descending' : 'none'">
            <button @click="order(key)">{{ label }} <span>{{ sort === key ? ascending ? '↑' : '↓' : '↕' }}</span></button>
        </th></tr></thead>
        <tbody><tr v-for="group in visibleRows" :key="group.name">
            <th scope="row"><button v-if="!modal && !category" class="source-link" @click="emit('shop', group.name)">{{ group.name }}</button><template v-else>{{ group.name }}</template></th>
            <td>{{ count(group.plan) }}</td><td>{{ count(group.fact) }}</td>
            <td><span v-if="ratio(group) != null" class="ssz-ring-value"><i :style="{ '--fill': Math.min(100,ratio(group)*100)+'%', '--tone':sszRatioColor(group.fact,group.plan) }"/>{{ sszPercent(group.fact,group.plan) }}</span><template v-else>—</template></td>
            <td v-for="date in dates" :key="date"><template v-for="cell in [group.dates.get(date)]" :key="date">
                <button v-if="cell && (!onlyBad || cell.below)" class="ssz-cell" :style="{background:sszHeat(cell.fact,cell.plan)}"
                    :data-tip="group.name+' · '+dateLabel(date)+' · '+count(cell.plan)+' / '+count(cell.fact)" @click="emit('cell',cell)">
                    <b>{{ count(cell.plan) }} / {{ count(cell.fact) }}</b><small>{{ sszPercent(cell.fact,cell.plan) }}</small>
                </button><template v-else>—</template>
            </template></td>
        </tr></tbody>
    </table></div>
    <p v-else class="empty-selection">{{ onlyBad ? 'Отклонений в выбранной выборке нет' : 'Нет данных ССЗ за период' }}</p>
</template>
