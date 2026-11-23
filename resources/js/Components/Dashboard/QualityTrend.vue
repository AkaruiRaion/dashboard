<script setup>
import { computed } from 'vue';
import { dateLabel } from './attendanceNumbers.js';
import { trendIntervals, within } from './qualityPeriods.js';

const props = defineProps({ rows: Array, from: String, to: String, period: String });
const emit = defineEmits(['select']);
const bins = computed(() => trendIntervals(props.period, props.from, props.to).map(bin => ({
    ...bin, title: dateLabel(bin.from) + ' — ' + dateLabel(bin.to),
    rows: props.rows.filter(row => within(row, bin)),
})));
const max = computed(() => Math.max(1, ...bins.value.map(bin => bin.rows.length)));
const x = i => 52 + (i + 0.5) * 545 / bins.value.length;
const y = count => 222 - count / max.value * 178;
</script>
<template>
    <p v-if="!rows.length" class="empty-selection">Нет данных для графика</p>
    <div v-else class="trend">
        <span class="legend">Количество</span>
        <svg viewBox="0 0 640 270" aria-label="Количество строк за выбранный период">
            <g v-for="tick in [...new Set([0, Math.round(max / 2), max])]" :key="tick">
                <line x1="52" x2="600" :y1="y(tick)" :y2="y(tick)" stroke="var(--line)"/>
                <text x="44" :y="y(tick) + 4" text-anchor="end">{{ tick }}</text>
            </g>
            <g v-for="(bin, i) in bins" :key="bin.from">
                <line v-if="i && bin.rows.length && bins[i - 1].rows.length"
                    :x1="x(i - 1)" :x2="x(i)" :y1="y(bins[i - 1].rows.length)" :y2="y(bin.rows.length)"
                    stroke="var(--blue)" stroke-width="3"/>
            </g>
            <g v-for="(bin, i) in bins" :key="bin.from">
                <g v-if="bin.rows.length" role="button" tabindex="0" :aria-label="bin.title + ' · записей ' + bin.rows.length"
                    :data-tip="bin.title + ' · записей ' + bin.rows.length" @click="emit('select', bin)"
                    @keydown.enter="emit('select', bin)" @keydown.space.prevent="emit('select', bin)">
                    <circle :cx="x(i)" :cy="y(bin.rows.length)" r="11" fill="transparent"/>
                    <circle :cx="x(i)" :cy="y(bin.rows.length)" r="5" fill="var(--blue)" stroke="var(--panel)" stroke-width="2"/>
                </g>
                <text v-if="i % Math.ceil(bins.length / 12) === 0" :x="x(i)" y="252" text-anchor="middle">{{ bin.label }}</text>
            </g>
        </svg>
    </div>
</template>
<style scoped>
.trend { padding: 16px; }
svg { width: 100%; display: block; }
svg text { font: 11px system-ui; fill: var(--muted); }
[role=button] { cursor: pointer; }
.legend { color: var(--muted); }
.legend::before { content: ''; display: inline-block; width: 18px; height: 3px; margin: 0 7px 4px 0; background: var(--blue); }
</style>
