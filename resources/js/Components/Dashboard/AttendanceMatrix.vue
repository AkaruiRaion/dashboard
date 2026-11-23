<script setup>
import { computed, nextTick, ref } from 'vue';
import AttendancePanel from './AttendancePanel.vue';
import AttendancePair from './AttendancePair.vue';
import { count, dateLabel, delta, heat, percent, ratioColor } from './attendanceNumbers.js';
const props = defineProps({ meetings: Array, facts: Array });
const emit = defineEmits(['fact']);
const selected = ref('');
const seriesHeading = ref(null);
const units = computed(() => {
    const map = new Map();
    for (const item of props.facts) {
        if (!item.identity) continue;
        if (!map.has(item.identity)) map.set(item.identity, { name: item.identity, title: item.unit_title, dates: new Map() });
        const dates = map.get(item.identity).dates;
        if (!dates.has(item.selector_date)) dates.set(item.selector_date, []);
        dates.get(item.selector_date).push(item);
    }
    const orderedUnits = [...map.values()].sort((left, right) => left.name.localeCompare(right.name, 'ru', { numeric: true }));
    return orderedUnits.map(unit => ({ ...unit, cells: props.meetings.map(({date}) => {
        const records = unit.dates.get(date) ?? [];
        const item = records.length === 1 ? records[0] : null;
        let hint = 'В доступной разметке нет записи';
        if (item) hint = unit.name + ' · ' + dateLabel(date) + ' · План ' + count(item.plan) + ' / Факт ' + count(item.fact)
            + (item.safe ? ' · ' + percent(item.fact, item.plan) + ' · ' + delta(item.fact, item.plan) : ' · ! ASR · числовое использование исключено');
        else if (records.length) hint = 'Несколько первичных записей: открыть для проверки';
        return {date, records, item, hint, maximum: Math.max(1, item?.plan ?? 0, item?.fact ?? 0)};
    }) }));
});
const series = computed(() => units.value.find(unit => unit.name === selected.value));
async function openSeries(name) {
    selected.value = name;
    await nextTick();
    seriesHeading.value?.focus();
}
</script>
<template>
    <AttendancePanel title="Явка · подразделения × даты" subtitle="План / факт. Цвет — арифметическое отклонение, без нормативной оценки. ! — распознанные значения исключены из расчётов.">
        <div class="v35-overflow" tabindex="0" aria-label="Матрица явки">
            <table class="v35-attendance-heat v36-attendance"><thead><tr><th scope="col">Подразделение / роль</th>
                <th v-for="meeting in meetings" :key="meeting.id" scope="col">{{ dateLabel(meeting.date).slice(0,5) }}</th></tr></thead>
                <tbody><tr v-for="unit in units" :key="unit.name">
                    <th scope="row"><button class="source-link" :data-tip="unit.title" :aria-description="unit.title" @click="openSeries(unit.name)">{{ unit.name }}</button></th>
                    <td v-for="cell in unit.cells" :key="cell.date">
                        <button :disabled="!cell.records.length" :data-tip="cell.hint" :aria-label="cell.hint" :class="{'v36-asr-hatched': cell.item && !cell.item.safe}"
                            :style="{ background: cell.item?.safe ? heat(cell.item.fact,cell.item.plan) : 'var(--panel-soft)' }"
                            @click="cell.item ? emit('fact', cell.item) : openSeries(unit.name)">
                            <b>{{ cell.item ? count(cell.item.plan) + ' / ' + count(cell.item.fact) + (cell.item.safe ? '' : ' !') : cell.records.length ? '≠' : '—' }}</b>
                            <span v-if="cell.item" class="v36-micro-pf" :class="{'asr-recognized': !cell.item.safe}" aria-hidden="true">
                                <i v-for="(value, i) in [cell.item.plan, cell.item.fact]" :key="i" :style="{width: (value == null ? 0 : Math.max(2,value / cell.maximum * 100)) + '%', background: !cell.item.safe ? 'var(--muted)' : i ? ratioColor(cell.item.fact,cell.item.plan) : 'var(--chart-plan)'}"></i>
                            </span>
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
                    <template v-if="cell.item"><AttendancePair v-bind="{plan:cell.item.plan, fact:cell.item.fact, safe:cell.item.safe}"/>
                        <button class="source-link" @click="emit('fact',cell.item)">Исходный фрагмент</button>
                    </template>
                    <template v-else>— Нет единственной записи
                        <button v-for="(item,i) in cell.records" :key="item.fact_id" class="source-link" @click="emit('fact',item)">Исходный фрагмент {{ i + 1 }} · {{ item.reported_period_text || item.metric }}</button>
                    </template>
                </article>
            </div>
        </AttendancePanel>
    </div>
</template>
