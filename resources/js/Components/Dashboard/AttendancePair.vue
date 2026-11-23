<script setup>
import { computed } from 'vue';
import { count, delta, percent, ratioColor } from './attendanceNumbers.js';

const props = defineProps({ plan: Number, fact: Number, safe: { type: Boolean, default: true } });
const maximum = computed(() => Math.max(1, props.plan ?? 0, props.fact ?? 0));
const factColor = computed(() => {
    if (props.plan == null) return 'var(--blue)';
    if (props.fact === props.plan) return 'var(--green)';
    return props.fact > props.plan ? 'var(--teal)' : 'var(--amber)';
});
</script>

<template>
    <template v-if="safe">
        <span class="v35-paired" role="img" :aria-label="'План ' + count(plan) + ' / Факт ' + count(fact)">
            <span v-for="[name, value, color] in [['План', plan, 'var(--chart-plan)'], ['Факт', fact, factColor]]" :key="name" class="v35-pair-row">
                <span>{{ name }}</span><span class="v35-pair-track"><i v-if="value != null" :style="{width: value / maximum * 100 + '%', background: color}"></i></span><b>{{ count(value) }}</b>
            </span>
        </span>
        <small class="v36-pfdelta" :style="{color: ratioColor(fact, plan)}">{{ fact != null && plan != null ? percent(fact, plan) + ' · ' + delta(fact, plan) : '—' }}</small>
    </template>
    <span v-else class="v36-uncertain-pair"><b>План {{ count(plan) }} / Факт {{ count(fact) }} !</b><small>Распознано ASR · без числового использования</small></span>
</template>
