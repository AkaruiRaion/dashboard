<script setup>
import { computed, ref } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';
defineEmits(['fact']);
const props = defineProps({ records: Array });
const fields = [
    ['display_name', 'Подразделение / роль'], ['selector_date', 'Дата селектора'], ['reported_period_text', 'Период показателя'],
    ['plan', 'План'], ['fact', 'Факт'], ['absent', 'Отсутствует'], ['absent_without_valid_reason', 'Без уважительной причины'],
];
const sortKey = ref('selector_date');
const descending = ref(true);
function sort(key) {
    descending.value = key !== sortKey.value || !descending.value;
    sortKey.value = key;
}
const numeric = new Set(['plan', 'fact', 'absent', 'absent_without_valid_reason']);
const sorted = computed(() => {
    const key = sortKey.value;
    const value = row => numeric.has(key) && !row.safe ? null : row[key];
    return [...props.records].sort((a,b) => {
        const left = value(a), right = value(b);
        if (left == null || right == null) return Number(left == null) - Number(right == null);
        const order = numeric.has(key) ? left - right : String(left).localeCompare(String(right), 'ru');
        return descending.value ? -order : order;
    });
});
</script>
<template>
    <div class="v31-table"><table><thead><tr>
        <th v-for="[key,label] in fields" :key="key" :aria-sort="key === sortKey ? descending ? 'descending' : 'ascending' : 'none'">
            <button class="v36-sort" :class="{active:key === sortKey}" @click="sort(key)">{{ label }} <span aria-hidden="true" class="v36-sort-arrow">{{ key === sortKey ? descending ? '▼' : '▲' : '↕' }}</span></button>
        </th><th>Источник</th></tr></thead>
        <tbody><tr v-for="item in sorted" :key="item.fact_id">
            <td :title="item.unit_title">{{ item.display_name }} <b v-if="!item.safe" class="v35-asr-uncertain">! ASR</b></td>
            <td>{{ dateLabel(item.selector_date) }}</td><td>{{ item.reported_period_text || '—' }}</td>
            <td v-for="key in numeric" :key="key" class="numeric">{{ count(item[key]) }}</td>
            <td><span class="badge asr" title="Реальная историческая запись. Данные извлечены из автоматической расшифровки селектора.">REAL-ASR</span> <button class="source-link" @click="$emit('fact',item)">Фрагмент</button></td>
        </tr></tbody>
    </table></div>
</template>
