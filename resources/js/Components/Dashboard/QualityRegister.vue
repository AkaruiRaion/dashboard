<script setup>
import { computed, ref } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';

const props = defineProps({ rows: Array });
const emit = defineEmits(['select']);
const column = ref('act_date');
const descending = ref(true);
const headers = [
    ['act_date', 'Дата'], ['', '№ акта'], ['', 'Цех / виновник'], ['', 'Обозначение / наименование'],
    ['', 'Изделие'], ['quantity', 'Кол-во'], ['', 'Код / причина'], ['', 'Операция'],
];
const sorted = computed(() => [...props.rows].sort((a, b) => {
    const left = a[column.value], right = b[column.value];
    if (left == null || right == null) return Number(left == null) - Number(right == null);
    const difference = column.value === 'act_date' ? left.localeCompare(right) : left - right;
    return (descending.value ? -difference : difference) || a.id - b.id;
}));
function sort(key) {
    descending.value = column.value === key ? !descending.value : true;
    column.value = key;
}
</script>
<template>
    <p v-if="!rows.length" class="empty-selection">В этом отборе нет записей по актам.</p>
    <div v-else class="v31-table quality-register">
        <table>
            <thead><tr>
                <th v-for="[key, label] in headers" :key="label" scope="col"
                    :aria-sort="key && column === key ? descending ? 'descending' : 'ascending' : undefined">
                    <button v-if="key" class="v36-sort" @click="sort(key)">{{ label }} {{ key === column ? descending ? '▼' : '▲' : '↕' }}</button>
                    <template v-else>{{ label }}</template>
                </th>
            </tr></thead>
            <tbody>
                <tr v-for="row in sorted" :key="row.id" :data-id="row.id" @click="emit('select', row)">
                    <td>{{ dateLabel(row.act_date) }}</td>
                    <td><button class="source-link" :aria-label="'Открыть строку акта № ' + row.act_number + ' · ' + row.part"
                        @click.stop="emit('select', row)">{{ row.act_number }}</button> <span class="badge">REAL</span></td>
                    <td>{{ row.unit_label }}<small>Виновник · {{ row.culprit ?? '—' }}</small></td>
                    <td>{{ row.part }}<small>{{ row.part_name ?? '—' }}</small></td>
                    <td>{{ row.product ?? '—' }}</td><td>{{ count(row.quantity) }}</td>
                    <td>{{ row.deviation_code ?? '—' }}<small>{{ row.cause ?? '—' }}</small></td>
                    <td>{{ row.operation ?? '—' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
<style scoped>
.quality-register thead { position: sticky; top: 0; z-index: 1; }
</style>
