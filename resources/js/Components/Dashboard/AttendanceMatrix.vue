<script setup>
import { computed, nextTick, ref } from 'vue';
import AttendancePanel from './AttendancePanel.vue';
import AttendancePair from './AttendancePair.vue';
import AttendanceIndicator from './AttendanceIndicator.vue';
import { attendanceUnit, count, dateLabel, delta, percent } from './attendanceNumbers.js';
const props = defineProps({ dates: Array, facts: Array });
const emit = defineEmits(['fact']);
const selected = ref('');
const seriesHeading = ref(null);
const sortKey = ref('');
const descending = ref(false);
function sort(key) {
    descending.value = key === sortKey.value ? !descending.value : key !== 'unit';
    sortKey.value = key;
}
const sortState = key => key === sortKey.value ? (descending.value ? 'descending' : 'ascending') : 'none';
const arrow = key => key === sortKey.value ? (descending.value ? '▼' : '▲') : '↕';
const units = computed(() => {
    const map = new Map();
    for (const item of props.facts) {
        if (!item.identity) continue;
        const name = attendanceUnit(item.identity);
        if (!map.has(name)) map.set(name, { name, title: item.unit_title, dates: new Map() });
        const dates = map.get(name).dates;
        if (!dates.has(item.selector_date)) dates.set(item.selector_date, []);
        dates.get(item.selector_date).push(item);
    }
    const orderedUnits = [...map.values()].sort((left, right) => left.name.localeCompare(right.name, 'ru', { numeric: true }));
    return orderedUnits.map(unit => ({ ...unit, cells: props.dates.map(date => {
        const records = unit.dates.get(date) ?? [];
        const first = records[0];
        const item = records.every(row => row.plan === first.plan && row.fact === first.fact && row.safe === first.safe) ? first : null;
        const ratio = item?.safe && item.plan > 0 && item.fact != null ? item.fact / item.plan : null;
        let hint = 'В доступной разметке нет записи';
        if (item) hint = unit.name + ' · ' + dateLabel(date) + ' · План ' + count(item.plan) + ' / Факт ' + count(item.fact)
            + (item.safe ? ' · ' + percent(item.fact, item.plan) + ' · ' + delta(item.fact, item.plan) : ' · ! ASR · числовое использование исключено');
        else if (records.length) hint = 'Несколько первичных записей: открыть для проверки';
        return { date, records, item, hint, ratio };
    }) }));
});
const series = computed(() => units.value.find(unit => unit.name === selected.value));
const sorted = computed(() => {
    const column = props.dates.indexOf(sortKey.value);
    if (column < 0) return sortKey.value === 'unit' && descending.value ? [...units.value].reverse() : units.value;
    return [...units.value].sort((a, b) => {
        const left = a.cells[column].ratio, right = b.cells[column].ratio;
        if (left == null || right == null) return Number(left == null) - Number(right == null);
        return descending.value ? right - left : left - right;
    });
});
async function openSeries(name) {
    selected.value = name;
    await nextTick();
    seriesHeading.value?.focus();
}
</script>
<template>
    <AttendancePanel title="Явка · подразделения × даты">
        <div class="v35-overflow" tabindex="0" aria-label="Матрица явки">
            <table class="v35-attendance-heat v36-attendance"><thead><tr><th scope="col" :aria-sort="sortState('unit')">
                <button class="v36-sort" @click="sort('unit')">Подразделение / роль <span class="v36-sort-arrow">{{ arrow('unit') }}</span></button></th>
                <th v-for="date in dates" :key="date" scope="col" :aria-sort="sortState(date)">
                    <button class="v36-sort" @click="sort(date)">{{ dateLabel(date).slice(0,5) }} <span class="v36-sort-arrow">{{ arrow(date) }}</span></button>
                </th></tr></thead>
                <tbody><tr v-for="unit in sorted" :key="unit.name">
                    <th scope="row"><button class="source-link" :data-tip="unit.title" :aria-description="unit.title" :aria-expanded="series?.name === unit.name"
                        :aria-label="'Динамика · ' + unit.name" @click="openSeries(unit.name)">{{ unit.name }}</button></th>
                    <td v-for="cell in unit.cells" :key="cell.date">
                        <button :disabled="!cell.records.length" :data-tip="cell.hint" :aria-label="cell.hint" :class="{'v36-asr-hatched': cell.item && !cell.item.safe}"
                            :style="{ background: cell.ratio === 1 ? 'var(--ssz-green-soft)' : cell.ratio != null && cell.ratio < 1 ? 'var(--ssz-amber-soft)' : 'var(--panel)' }"
                            @click="cell.records.length === 1 && !cell.item.published ? emit('fact', cell.item) : openSeries(unit.name)">
                            <AttendanceIndicator v-if="cell.item" :record="cell.item"/>
                            <span v-else>{{ cell.records.length ? '≠' : '—' }}</span>
                        </button>
                    </td></tr></tbody>
            </table>
        </div>
    </AttendancePanel>
    <div v-if="series" ref="seriesHeading" tabindex="-1" class="v31-sectiongap">
        <AttendancePanel :title="'Динамика · ' + series.name" subtitle="Неоднозначные значения доступны как распознанный текст, без числового сравнения">
            <div class="v35-person-list">
                <article v-for="cell in series.cells" :key="cell.date" class="v35-person">
                    <b>{{ dateLabel(cell.date) }}</b>
                    <template v-if="cell.item">
                        <AttendancePair v-bind="{plan:cell.item.plan, fact:cell.item.fact, safe:cell.item.safe}"/>
                        <small v-if="cell.item.published">Отсутствует {{ count(cell.item.absent) }} · Без уважительной причины {{ count(cell.item.absent_without_valid_reason) }}</small>
                    </template>
                    <span v-else>— Нет единственной записи</span>
                    <template v-if="!cell.records[0]?.published">
                        <button v-for="(item,i) in cell.records" :key="item.fact_id" class="source-link" @click="emit('fact',item)">Исходный фрагмент<span v-if="cell.records.length > 1"> {{ i + 1 }} · {{ item.reported_period_text || item.metric }}</span></button>
                    </template>
                </article>
            </div>
        </AttendancePanel>
    </div>
</template>
