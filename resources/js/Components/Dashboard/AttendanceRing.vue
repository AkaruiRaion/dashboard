<script setup>
import { computed } from 'vue';
import { count, delta, percent, ratioColor, sszPercent, sszRatio, sszRatioColor } from './attendanceNumbers.js';

const props = defineProps({ plan: Number, actual: Number, ssz: Boolean, size: { type: Number, default: 176 }, caption: { type: String, default: 'Факт / план' } });
const ratio = computed(() => props.ssz ? sszRatio(props.actual, props.plan) : (props.plan > 0 && props.actual != null ? props.actual / props.plan : null));
const available = computed(() => ratio.value != null);
const value = computed(() => (props.ssz ? sszPercent : percent)(props.actual, props.plan));
const color = computed(() => (props.ssz ? sszRatioColor : ratioColor)(props.actual, props.plan));
const title = computed(() => {
    if (props.plan == null || props.actual == null) return 'Данные не представлены';
    const totals = 'Факт ' + count(props.actual) + ' / план ' + count(props.plan);
    return available.value
        ? totals + ' · ' + value.value + ' · ' + delta(props.actual, props.plan)
        : totals + ' · Процент не рассчитан';
});
</script>

<template>
    <svg class="v33-ring" :class="{ empty: !available }" viewBox="0 0 160 160" role="img" :aria-label="title" :data-tip="title" :width="size" :height="size" :style="{ '--ring-color': color }">
        <circle class="ring-track" cx="80" cy="80" r="65"/>
        <circle class="ring-progress" cx="80" cy="80" r="65" pathLength="100" :stroke-dasharray="Math.min(100, (ratio ?? 0) * 100) + ' 100'" transform="rotate(-90 80 80)"/>
        <text class="ring-number" x="80" y="78" text-anchor="middle" :style="value.length > 7 ? {fontSize: '17px'} : null">{{ value }}</text>
        <text class="ring-caption" x="80" y="101" text-anchor="middle">{{ caption }}</text>
        <text v-if="available" class="v36-ringdelta" x="80" y="122" text-anchor="middle" fill="var(--ring-color)">{{ delta(actual, plan) }}</text>
    </svg>
</template>
