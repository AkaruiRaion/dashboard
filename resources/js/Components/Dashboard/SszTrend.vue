<script setup>
import { computed } from 'vue';
import { count, dateLabel, sszPercent } from './attendanceNumbers.js';
import { belowPlan, groupBy, ratio, totals } from './sszMatrix.js';

const props = defineProps({ cells: Array, from: String, to: String, period: String });
const emit = defineEmits(['month', 'day']);
const monthly = computed(() => props.period === 'year' || (Date.parse(props.to) - Date.parse(props.from)) / 86400000 > 45);
const dates = computed(() => [...new Set(props.cells.map(row => row.date))].sort());
const last = computed(() => dates.value.at(-1));
const partial = computed(() => monthly.value && last.value && new Date(last.value+'T00:00:00Z').getUTCDate() <
    new Date(Date.UTC(+last.value.slice(0,4), +last.value.slice(5,7), 0)).getUTCDate());
const groups = computed(() => [...groupBy(props.cells, row => monthly.value ? row.date.slice(0, 7) : row.date)]
    .sort(([a],[b]) => a.localeCompare(b))
    .map(([key, rows]) => ({ key, ...totals(rows), bad: rows.filter(belowPlan).length })));
const months = ['янв','фев','мар','апр','май','июн','июл','авг','сен','окт','ноя','дек'];
const chart = computed(() => {
    const points = groups.value;
    const max = Math.max(1,...points.map(p => p.plan ?? 0));
    const magnitude = 10 ** Math.floor(Math.log10(Math.max(1,max/4)));
    const step = [1,2,5,10].find(n => 4*n*magnitude >= max) * magnitude;
    const ceiling = Math.ceil(max/step)*step;
    const y = n => 208 - n*176/ceiling;
    const ticks = Array.from({length:ceiling/step+1}, (_,i) => ({value:i*step,y:y(i*step)}));
    const marks = points.map((p,i) => {
        const planY = y(p.plan ?? 0);
        const label = monthly.value ? months[Number(p.key.slice(-2))-1] + (partial.value && i===points.length-1 ? '*' : '') : dateLabel(p.key).slice(0,5);
        return {...p, label, x:points.length===1 ? 380 : 68+660*i/(points.length-1), planY,
            factY:planY+(p.bad ? Math.min(208-planY,10+Math.min(50,8*Math.sqrt(p.bad))) : 0),
            radius:monthly.value ? 13 : Math.min(12,260/points.length), tick:i%Math.ceil(points.length/12)===0 || i===points.length-1 };
    });
    function path(key) {
        return marks.map((m,i) => m.plan == null ? '' : (i && marks[i-1].plan != null ? 'L' : 'M')+m.x+' '+m[key]).join(' ');
    }
    return { marks, ticks, plan:path('planY'), fact:path('factY') };
});
function pick(mark) { emit(monthly.value ? 'month' : 'day', mark.key); }
const tip = mark => mark.label+' · План '+count(mark.plan)+' / Факт '+count(mark.fact)+' · Выполнение '+sszPercent(mark.fact,mark.plan)+' · Ячеек с отклонениями: '+mark.bad;
</script>
<template>
    <div v-if="chart.marks.length" class="ssz-chart">
        <p>{{ dateLabel(dates[0]) }} — {{ dateLabel(last) }}</p>
        <div class="ssz-legend"><span><i class="plan-line"/>План</span><span><i class="fact-line"/>Факт · условное смещение</span></div>
        <svg viewBox="0 0 760 275" role="group" aria-label="План ССЗ и условное смещение факта по числу отклонений">
            <text x="68" y="17">Объём плана</text><line x1="68" x2="68" y1="32" y2="208"/>
            <g v-for="tick in chart.ticks" :key="tick.value"><line x1="68" x2="728" :y1="tick.y" :y2="tick.y"/>
                <text x="58" :y="tick.y+4" text-anchor="end">{{ count(tick.value) }}</text></g>
            <path :d="chart.plan" class="plan-line"/><path :d="chart.fact" class="fact-line"/>
            <g v-for="mark in chart.marks" :key="mark.key" tabindex="0" role="button" :data-tip="tip(mark)" :aria-label="tip(mark)" @click="pick(mark)" @keydown.enter="pick(mark)" @keydown.space.prevent="pick(mark)">
                <circle :cx="mark.x" :cy="mark.factY" :r="mark.radius" :class="{below:mark.bad, missing:ratio(mark) == null}"/>
                <text v-if="monthly || mark.bad || ratio(mark) == null" :x="mark.x" :y="mark.factY+4" text-anchor="middle" class="mark-count">{{ ratio(mark) == null ? '—' : mark.bad }}</text>
                <text v-if="mark.tick" :x="mark.x" y="245" text-anchor="middle">{{ mark.label }}</text>
            </g>
        </svg>
        <div class="ssz-legend marks"><span><i/>Отклонение</span><span><i/>Без недовыполнения</span><span>Число в круге — ячейки с отклонениями</span></div>
        <small>Зазор отражает число ячеек с отклонениями. Точные объёмы плана и факта доступны в подсказке.<template v-if="partial"> * Данные по {{ dateLabel(last) }}.</template></small>
    </div><p v-else class="empty-selection">Нет данных для графика</p>
</template>
