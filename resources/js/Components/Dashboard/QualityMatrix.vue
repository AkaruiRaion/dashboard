<script setup>
import { computed } from 'vue';
import Panel from './AttendancePanel.vue';
import { dateLabel } from './attendanceNumbers.js';
import { intervals, matrixKind, within } from './qualityPeriods.js';

const props = defineProps({ rows: Array, from: String, to: String, period: String });
const emit = defineEmits(['select']);
const kind = computed(() => matrixKind(props.period, props.from, props.to));
const columns = computed(() => intervals(props.from, props.to, kind.value));
const matrix = computed(() => {
    const groups = new Map();
    for (const row of props.rows) {
        if (!groups.has(row.unit_label)) groups.set(row.unit_label, []);
        groups.get(row.unit_label).push(row);
    }
    return [...groups].sort(([a], [b]) => a.localeCompare(b, 'ru', { numeric: true })).map(([unit, records]) => ({
        unit,
        cells: columns.value.map(column => {
            const rows = records.filter(row => within(row, column));
            const series = intervals(column.from, column.to, kind.value === 'month' ? 'week' : 'day').map(bin => ({
                ...bin, count: rows.filter(row => within(row, bin)).length,
            }));
            const title = unit + ' · ' + dateLabel(column.from) + ' — ' + dateLabel(column.to);
            return { title, rows, series, maximum: Math.max(1, ...series.map(bin => bin.count)) };
        }),
    }));
});
const maximum = computed(() => Math.max(1, ...matrix.value.flatMap(group => group.cells.map(cell => cell.rows.length))));
const subtitle = computed(() => 'Количество записей по актам · ' +
    ({month: 'месяцы и недели', week: 'недели и дни', day: 'дни'})[kind.value] +
    ' · прочерк означает отсутствие записей в выборке');
</script>
<template>
    <Panel title="Матрица качества" :subtitle="rows.length ? subtitle : ''">
        <p v-if="!rows.length" class="empty-selection">За выбранный период записи не представлены.</p>
        <div v-else class="quality-matrix" tabindex="0" role="region" aria-label="Матрица качества">
            <table :class="{ distributed: columns.length <= 7 }">
                <thead><tr><th scope="col">Цех</th><th v-for="column in columns" :key="column.from" scope="col">{{ column.label }}</th></tr></thead>
                <tbody>
                    <tr v-for="group in matrix" :key="group.unit">
                        <th scope="row">{{ group.unit }}</th>
                        <td v-for="cell in group.cells" :key="cell.title">
                            <button type="button" :aria-label="cell.title + ' · записей ' + cell.rows.length"
                                :data-tip="cell.title + ' · ' + (cell.rows.length ? 'записей ' + cell.rows.length : 'нет записей в выборке')"
                                :style="{ '--heat': (cell.rows.length ? 10 + cell.rows.length / maximum * 42 : 0) + '%' }"
                                @click="emit('select', cell)">
                                <b>{{ cell.rows.length || '—' }}</b>
                                <span class="week-bars" aria-hidden="true">
                                    <i v-for="bin in cell.series" :key="bin.from" :title="bin.label + ' · ' + bin.count"
                                        :style="{ height: Math.max(2, bin.count / cell.maximum * 24) + 'px' }"/>
                                </span>
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Panel>
</template>
<style scoped>
.quality-matrix { overflow: auto; max-height: 540px; }
table { width: 100%; min-width: 1050px; border-spacing: 5px; font-size: 13px; }
table.distributed { min-width: 650px; table-layout: fixed; }
th { padding: 10px 6px; background: var(--panel); color: var(--ink); white-space: nowrap; font-size: 12px; text-transform: uppercase; }
thead th { position: sticky; top: 0; z-index: 1; }
tr th:first-child { position: sticky; left: 0; width: 130px; text-align: left; }
thead th:first-child { z-index: 2; }
td { padding: 0; }
td button { display: grid; justify-items: center; gap: 8px; padding: 12px 6px; min-width: 64px; width: 100%;
    min-height: 80px; border: 1px solid var(--line); border-radius: 7px; color: var(--ink);
    background: color-mix(in srgb, #9373cf var(--heat), var(--panel-soft)); }
td button:hover { border-color: #9373cf; }
td b { font-size: 20px; }
.week-bars { display: flex; align-items: end; justify-content: center; gap: 2px; height: 26px; width: 100%; }
.week-bars i { width: 9px; max-width: 16%; border-radius: 2px; background: #9474ce; }
</style>
