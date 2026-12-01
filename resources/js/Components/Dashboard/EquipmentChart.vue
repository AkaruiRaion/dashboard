<script setup>
import { computed } from 'vue';
import { count, dateLabel } from './attendanceNumbers.js';
import { shortMonth } from './equipmentNumbers.js';

const props = defineProps({ months: Array, kind: String });
defineEmits(['month']);
const ppr = computed(() => props.kind === 'ppr');
const mix = computed(() => props.kind === 'mix');
const step = computed(() => 564 / Math.max(1, props.months.length));
const highest = computed(() => Math.max(1, ...props.months.map(m => ppr.value ? Math.max(m.plan, m.complete ? m.fact : 0) : m.unplanned)));
const interval = computed(() => mix.value ? 25 : ppr.value || highest.value >= 200 ? 100 : highest.value >= 50 ? 25 : highest.value >= 16 ? 10 : highest.value >= 5 ? 5 : 1);
const scale = computed(() => mix.value ? 100 : Math.ceil(highest.value / interval.value) * interval.value);
const ticks = computed(() => Array.from({length: 1 + scale.value / interval.value}, (_,i) => i * interval.value));
const y = value => 175 - 140 * value / scale.value;
const bars = computed(() => props.months.map((m, i) => {
    const share = m.plan + m.unplanned ? 100 * m.unplanned / (m.plan + m.unplanned) : null;
    const label = share == null ? '—' : share.toLocaleString('ru', {maximumFractionDigits:1}) + '%';
    const tooltip = shortMonth(m.month) + ' · ' + (ppr.value ? 'План ' + count(m.plan) + ' · Факт ' + (m.complete ? count(m.fact) : 'не представлен')
        : 'Внеплановые ремонты ' + count(m.unplanned) + (mix.value ? ' · План ППР ' + count(m.plan) + ' · Доля ' + label : ''));
    return {...m, mid:43 + (i+.5)*step.value, share, label, tooltip: tooltip + (m.cutoff ? ' · по ' + dateLabel(m.cutoff) : '')};
}));
</script>
<template>
    <div class="eq-chart-body">
        <div class="eq-legend">
            <template v-if="ppr || mix"><i class="plan"/>{{ ppr ? 'План' : 'План ППР' }}</template>
            <i v-if="ppr || mix" :class="ppr ? 'fact' : 'unplanned'"/>{{ ppr ? 'Факт' : 'Внеплановый ремонт' }}
        </div>
        <svg viewBox="0 0 620 220" role="group" :aria-label="ppr ? 'План и факт ППР по месяцам' : mix ? 'Доли ремонтов' : 'Внеплановый ремонт по месяцам'">
            <g v-for="tick in ticks" :key="tick"><line x1="43" x2="607" :y1="y(tick)" :y2="y(tick)" stroke="var(--line)"/>
                <text x="37" :y="y(tick)+4" text-anchor="end">{{ count(tick) }}{{ mix ? '%' : '' }}</text></g>
            <g v-for="bar in bars" :key="bar.month" tabindex="0" role="button" :data-tip="bar.tooltip" :aria-label="bar.tooltip"
                @click="$emit('month',bar.month)" @keydown.enter="$emit('month',bar.month)" @keydown.space.prevent="$emit('month',bar.month)">
                <rect :x="bar.mid-step/2" y="18" :width="step" height="191" fill="transparent"/>
                <template v-if="ppr">
                    <rect :x="bar.mid-19" :y="y(bar.plan)" width="17" :height="175-y(bar.plan)" rx="3" fill="var(--eq-plan)"/>
                    <rect v-if="bar.complete && bar.fact != null" :x="bar.mid+2" :y="y(bar.fact)" width="17" :height="175-y(bar.fact)" rx="3" fill="var(--eq-fact)"/>
                </template>
                <template v-else-if="mix">
                    <template v-if="bar.share != null"><rect :x="bar.mid-16" :y="y(100)" width="32" height="140" rx="3" fill="var(--eq-unplanned)"/>
                        <rect :x="bar.mid-16" :y="y(100-bar.share)" width="32" :height="175-y(100-bar.share)" rx="3" fill="var(--eq-plan)"/>
                        <text :x="bar.mid" y="25" text-anchor="middle">{{ bar.label }}</text></template>
                </template>
                <rect v-else :x="bar.mid-15" :y="y(bar.unplanned)" width="30" :height="175-y(bar.unplanned)" rx="3" fill="var(--eq-unplanned)" :class="{partial:bar.cutoff}"/>
                <text :x="bar.mid" y="193" text-anchor="middle">{{ shortMonth(bar.month) }}</text>
                <text v-if="bar.cutoff" :x="bar.mid" y="209" text-anchor="middle">по {{ dateLabel(bar.cutoff).slice(0,5) }}</text>
            </g>
        </svg>
    </div>
</template>
