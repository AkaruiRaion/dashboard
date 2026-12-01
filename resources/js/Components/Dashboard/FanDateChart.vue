<script setup>
import { computed } from 'vue';
import { dateLabel } from './attendanceNumbers.js';
import { groups, monthLabel, scaleTicks } from './fanSchedule.js';

const props = defineProps({ period: Object, rows: Array, mini: Boolean });
const emit = defineEmits(['select']);
const graph = computed(() => {
    const { mini } = props;
    const width = mini ? 500 : 800, height = mini ? 180 : 298;
    const left = mini ? 32 : 48, top = mini ? 20 : 32, bottom = height - (mini ? 28 : 48), right = width - 10;
    const dates = groups(props.rows, 'planned_date');
    const max = Math.max(1, ...groups(props.period.rows, 'planned_date').flatMap(g => [g.plan, g.fact ?? 0]));
    const step = (right - left) / Math.max(1, dates.length), bar = Math.min(mini ? 19 : 30, step * .28), gap = mini ? 4 : 8;
    const y = n => bottom - n / max * (bottom - top);
    const ticks = scaleTicks(max).filter(n => !mini || n % 3 === 0 || n === max);
    return { width, height, bottom, right, left, step, bar, ticks: ticks.map(n => ({ n, y: y(n) })),
        dates: dates.map((g, i) => {
            const center = left + step * (i + .5);
            const bars = g.fact == null ? [['plan', g.plan, center - bar / 2]] :
                [['plan', g.plan, center - gap / 2 - bar], ['fact', g.fact, center + gap / 2]];
            return { ...g, center, bars: bars.map(([key,n,x]) => ({ key, n, x, y: y(n) })) };
        }) };
});
</script>
<template>
    <svg class="fp-date-chart" :class="{'fp-date-mini':mini}" :viewBox="'0 0 '+graph.width+' '+graph.height" :role="mini?'img':'group'" :aria-label="'Выпуск по датам, '+monthLabel(period.month)">
        <text v-if="!mini" x="4" y="15">Количество, шт.</text>
        <g v-for="tick in graph.ticks" :key="tick.n"><line :x1="graph.left" :x2="graph.right" :y1="tick.y" :y2="tick.y" stroke="var(--line)"/>
            <text :x="graph.left-10" :y="tick.y+4" text-anchor="end">{{ tick.n }}</text></g>
        <g v-for="g in graph.dates" :key="g.key" :role="mini?undefined:'button'" :tabindex="mini?undefined:0"
            :data-tip="dateLabel(g.key)+' · План '+g.plan+' / Факт '+(g.fact??'—')" @click="!mini && emit('select', g.rows)"
            @keydown.enter="!mini && emit('select',g.rows)" @keydown.space="!mini && ($event.preventDefault(), emit('select',g.rows))">
            <rect v-if="!mini" :x="g.center-graph.step/2" y="0" :width="graph.step" :height="graph.bottom+29" fill="transparent"/>
            <g v-for="b in g.bars" :key="b.key"><rect :class="'fp-date-'+b.key" :x="b.x" :y="b.y" :width="graph.bar" :height="graph.bottom-b.y" rx="3"/>
                <text class="fp-date-value" :x="b.x+graph.bar/2" :y="b.y-7" text-anchor="middle">{{ b.n }}</text></g>
            <text class="fp-date-label" :x="g.center" :y="graph.bottom+21" text-anchor="middle">{{ dateLabel(g.key).slice(0,5) }}<tspan v-if="g.complete" class="fp-date-check"> ✓</tspan></text>
        </g>
        <text v-if="!mini" :x="graph.right" :y="graph.height-5" text-anchor="end">Дата выпуска · {{ monthLabel(period.month).toLocaleLowerCase('ru') }}</text>
    </svg>
</template>
