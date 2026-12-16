<script setup>
import { computed } from 'vue';
import { count, delta, percent, ratioColor } from './attendanceNumbers.js';

const props = defineProps({ plan: Number, actual: Number, size: { type: Number, default: 176 }, caption: { type: String, default: 'Факт / план' } });
const available = computed(() => props.plan > 0 && props.actual != null);
const title = computed(() => {
    if (props.plan == null || props.actual == null) return 'Данные не представлены';
    const totals = 'Факт ' + count(props.actual) + ' / план ' + count(props.plan);
    return available.value
        ? totals + ' · ' + percent(props.actual, props.plan) + ' · ' + delta(props.actual, props.plan)
        : totals + ' · Процент не рассчитан';
});
</script>

<template>
    <svg class="v33-ring" :class="{ empty: !available }" viewBox="0 0 160 160" role="img" :aria-label="title" :data-tip="title" :width="size" :height="size" :style="{ '--ring-color': ratioColor(actual, plan) }">
        <circle class="ring-track" cx="80" cy="80" r="65"/>
        <circle class="ring-progress" cx="80" cy="80" r="65" pathLength="100" :stroke-dasharray="(available ? Math.min(100, actual / plan * 100) : 0) + ' 100'" transform="rotate(-90 80 80)"/>
        <text class="ring-number" x="80" y="78" text-anchor="middle" :style="percent(actual, plan).length > 7 ? {fontSize: '17px'} : null">{{ percent(actual, plan) }}</text>
        <text class="ring-caption" x="80" y="101" text-anchor="middle">{{ caption }}</text>
        <text v-if="available" class="v36-ringdelta" x="80" y="122" text-anchor="middle" fill="var(--ring-color)">{{ delta(actual, plan) }}</text>
    </svg>
</template>
