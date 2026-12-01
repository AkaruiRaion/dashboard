<script setup>
import { computed } from 'vue';
import { count, percent } from './attendanceNumbers.js';

const props = defineProps({ record: { type: Object, required: true } });
const ratio = computed(() => props.record.safe && props.record.plan > 0 && props.record.fact != null
    ? props.record.fact / props.record.plan * 100 : null);
const style = computed(() => {
    const value = ratio.value;
    const orange = Math.max(0, Math.min(100, (value - 45) / 55 * 100));
    return {
        '--arc': Math.max(0, Math.min(value, 100)) + '%',
        '--tone': value === 100 ? 'var(--ssz-green)' : value > 100 ? 'var(--teal)' : `color-mix(in srgb, #ed982b ${orange}%, #d32b37)`,
        '--tint': value === 100 ? 'var(--ssz-green-soft)' : value > 100 ? 'var(--panel-soft)' : 'var(--ssz-amber-soft)',
    };
});
</script>

<template>
    <span v-if="ratio != null" class="v314-attendance" :style="style">
        <i aria-hidden="true"/><span><b>{{ percent(record.fact, record.plan) }}</b><small>{{ count(record.plan) }} / {{ count(record.fact) }}</small></span>
    </span>
    <span v-else aria-label="Нет значения для числового сравнения">—</span>
</template>

<style scoped>
.v314-attendance { display:inline-flex; align-items:center; gap:8px; white-space:nowrap; line-height:1.15; background:var(--tint); border-radius:8px; padding:4px 6px; }
.v314-attendance small { display:block; margin-top:2px; }
i { position:relative; width:26px; height:26px; flex:0 0 26px; border-radius:50%; background:conic-gradient(var(--tone) var(--arc),var(--track) 0); }
i::after { content:''; position:absolute; inset:5px; border-radius:50%; background:var(--panel); }
</style>
