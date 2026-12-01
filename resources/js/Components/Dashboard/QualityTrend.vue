<script setup>
import { computed } from 'vue';
import { dateLabel } from './attendanceNumbers.js';
import { trendIntervals, within } from './qualityPeriods.js';

const props = defineProps({ rows: Array, from: String, to: String, period: String, lastDate: String, series: Array });
const emit = defineEmits(['select']);
const bins = computed(() => (props.series ?? trendIntervals(props.period, props.from, props.to)
    .filter(bin => bin.from <= props.to && (!props.lastDate || bin.from <= props.lastDate)))
    .map(bin => ({
        ...bin, title: dateLabel(bin.from) + ' — ' + dateLabel(bin.to),
        rows: props.rows.filter(row => within(row, bin)),
    })));
const max = computed(() => Math.max(1, ...bins.value.map(bin => bin.rows.length)));
const x = i => 52 + (i + 0.5) * 540 / bins.value.length;
const y = count => 238 - count / max.value * 190;
const points = computed(() => bins.value.map((bin, i) => x(i) + ',' + y(bin.rows.length)).join(' '));
const tickLabel = value => new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 1 }).format(value);
</script>
<template>
    <p v-if="!rows.length" class="empty-selection">Нет данных для графика</p>
    <div v-else class="quality-trend">
        <div class="legend"><i/>Количество</div>
        <svg viewBox="0 0 640 309" role="group" aria-label="Количество строк за выбранный период">
            <g v-for="tick in [0, max / 2, max]" :key="tick">
                <line x1="52" x2="600" :y1="y(tick)" :y2="y(tick)" stroke="var(--line)"/>
                <text x="44" :y="y(tick) + 4" text-anchor="end">{{ tickLabel(tick) }}</text>
            </g>
            <polyline :points="points" fill="none" stroke="var(--blue)" stroke-width="3.5" stroke-linejoin="round"/>
            <g v-for="(bin, i) in bins" :key="bin.from">
                <g role="button" tabindex="0" :aria-label="bin.title + ' · записей ' + bin.rows.length"
                    :data-tip="bin.title + ' · записей ' + bin.rows.length" @click="emit('select', bin)"
                    @keydown.enter="emit('select', bin)" @keydown.space.prevent="emit('select', bin)">
                    <title>{{ bin.title }} · {{ bin.rows.length }}</title>
                    <circle :cx="x(i)" :cy="y(bin.rows.length)" r="11" fill="transparent"/>
                    <circle :cx="x(i)" :cy="y(bin.rows.length)" r="4.5" fill="var(--blue)" stroke="var(--panel)" stroke-width="2"/>
                </g>
                <text v-if="i % Math.ceil(bins.length / 18) === 0" :transform="'translate(' + x(i) + ',258) rotate(-50)'" text-anchor="end">{{ bin.label }}</text>
            </g>
        </svg>
    </div>
</template>
<style scoped>
.quality-trend { padding: 8px 20px 20px; }
svg { width: 100%; display: block; }
svg text { font: 13px system-ui; fill: var(--muted); }
.legend { display: flex; gap: 7px; align-items: center; min-height: 20px; margin-bottom: 8px; font-size: 13px; color: var(--muted); }
.legend i { width: 13px; height: 8px; border-radius: 2px; background: #7896b5; }
[role=button] { cursor: pointer; }
[role=button]:focus { outline: none; }
[role=button]:focus-visible circle:last-child { stroke: var(--ink); stroke-width: 3px; }
</style>
