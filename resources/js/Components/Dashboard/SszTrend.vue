<script setup>
import { computed } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';

const props = defineProps({ days: Array, from: String, to: String, period: String });
const emit = defineEmits(['select']);
const iso = d => d.toISOString().slice(0,10);
const day = 86400000;
const bins = computed(() => {
    if (!props.from || !props.to || !props.days.length) return [];
    const start = Date.parse(props.from), end = Date.parse(props.to);
    const span = (end - start) / day + 1;
    const annual = props.period === 'year';
    const monthly = annual || span > 120;
    const weekly = !monthly && (props.period === 'quarter' || span > 35);
    const limit = annual ? Date.UTC(new Date(start).getUTCFullYear(), 11, 31) : end;
    const points = [];
    for (let t = start; t <= limit;) {
        const d = new Date(t);
        const next = monthly ? Date.UTC(d.getUTCFullYear(), d.getUTCMonth()+1, 1) : t + day * (weekly ? 7 : 1);
        const from = iso(d), to = iso(new Date(Math.min(next-day, t > end ? limit : end)));
        const rows = props.days.filter(row => row.date >= from && row.date <= to);
        const sum = key => rows.length && rows.every(r => r[key] != null) ? rows.reduce((n,r) => n+r[key],0) : null;
        const label = monthly ? d.toLocaleDateString('ru-RU',{month:'short',timeZone:'UTC'}) : dateLabel(from).slice(0,5);
        points.push({ from, to, label, plan:sum('plan'), fact:sum('fact'), present:!!rows.length });
        t = next;
    }
    return points;
});
const series = [['plan','План','var(--chart-plan)'],['fact','Факт','var(--blue)']];
const max = computed(() => Math.max(1,...bins.value.flatMap(b => [b.plan ?? 0,b.fact ?? 0])));
const x = i => 52 + (i + 0.5) * 545 / bins.value.length;
const y = n => 221 - n / max.value * 178;
const tip = b => dateLabel(b.from) + (b.to !== b.from ? ' — ' + dateLabel(b.to) : '') + ' · план ' + count(b.plan) + ' · факт ' + count(b.fact);
</script>
<template>
    <p v-if="!bins.length" class="empty-selection">Нет данных для графика</p>
    <div v-else class="chart">
        <div class="legend"><span v-for="[key,label,color] in series" :key="key"><i :style="{background:color}"/>{{ label }}</span></div>
        <svg viewBox="0 0 640 265" aria-label="План и факт по времени">
            <g v-for="fraction in [0,.5,1]" :key="fraction"><line x1="52" x2="600" :y1="y(max*fraction)" :y2="y(max*fraction)" stroke="var(--line)"/><text x="44" :y="y(max*fraction)+4" text-anchor="end">{{ count(max*fraction) }}</text></g>
            <g v-for="[key,,color] in series" :key="key">
                <template v-for="(b,i) in bins" :key="b.from">
                    <line v-if="i && b[key] != null && bins[i-1][key] != null" :x1="x(i-1)" :x2="x(i)" :y1="y(bins[i-1][key])" :y2="y(b[key])" :stroke="color" stroke-width="3"/>
                </template>
            </g>
            <g v-for="(b,i) in bins" :key="b.from" :tabindex="b.present ? 0 : undefined" :role="b.present ? 'button' : undefined" :aria-label="tip(b)" :data-tip="tip(b)" @click="b.present && emit('select', b)" @keydown.enter="b.present && emit('select', b)" @keydown.space.prevent="b.present && emit('select', b)">
                <rect v-if="b.present" :x="x(i)-225/bins.length" y="20" :width="450/bins.length" height="215" fill="transparent"/>
                <template v-for="[key,,color] in series" :key="key"><circle v-if="b[key] != null" :cx="x(i)" :cy="y(b[key])" r="5" :fill="color" stroke="var(--panel)" stroke-width="1.5"/></template>
                <text v-if="i % Math.ceil(bins.length/12) === 0" :x="x(i)" y="249" text-anchor="middle">{{ b.label }}</text>
            </g>
        </svg>
    </div>
</template>
<style scoped>
.chart {padding:16px;} svg {width:100%;display:block;} svg text {font:11px system-ui;fill:var(--muted);} [role=button]{cursor:pointer;}
.legend,.legend span{display:flex;align-items:center;gap:8px}.legend {gap:18px;color:var(--muted)} .legend i{width:18px;height:3px;}
</style>
