<script setup>
import { computed } from 'vue';
import { dateLabel } from './attendanceNumbers.js';
const props = defineProps({ days: { type: Array, default: () => [] }, selected: String, url: String, compact: Boolean });
const emit = defineEmits(['select']);
function keyboardSelect(event, date) {
    if (props.url) return;
    event.preventDefault();
    emit('select', date);
}
const bars = computed(() => {
    const max = Math.max(1, ...props.days.map(day => day.count));
    const step = 440 / Math.max(1, props.days.length);
    return props.days.map((day, index) => ({ ...day, x: 40 + index * step + step * .18,
        width: step * .64, center: 40 + (index + .5) * step, height: day.count / max * 103 }));
});
</script>
<template>
    <svg v-if="bars.length" class="emergency-issuance" :class="{ compact }" viewBox="0 0 520 180" role="group" aria-label="Выдача документов по датам">
        <line x1="40" x2="480" y1="140" y2="140" stroke="var(--line)"/>
        <component :is="url ? 'a' : 'g'" v-for="day in bars" :key="day.date"
            :href="url ? url + '?period=custom&from=' + day.date + '&to=' + day.date : undefined"
            :role="url ? undefined : 'button'" tabindex="0" :aria-pressed="!url ? selected === day.date : undefined"
            :aria-label="dateLabel(day.date) + ' · документов выдачи: ' + day.count"
            :data-tip="dateLabel(day.date) + ' · документов выдачи: ' + day.count"
            @click="!url && emit('select', day.date)" @keydown.enter="keyboardSelect($event, day.date)"
            @keydown.space="keyboardSelect($event, day.date)">
            <rect :x="day.x" :y="140 - day.height" :width="day.width" :height="day.height" rx="4"
                :class="{ selected: selected === day.date }"/>
            <text :x="day.center" :y="132 - day.height" text-anchor="middle">{{ day.count }}</text>
            <text :x="day.center" y="164" text-anchor="middle">{{ dateLabel(day.date).slice(0, 5) }}</text>
        </component>
    </svg>
    <p v-else class="empty-selection">Нет документов выдачи в выбранном периоде</p>
</template>
<style scoped>
.emergency-issuance { display: block; width: 100%; height: auto; min-height: 75px; overflow: visible; }
.emergency-issuance text { fill: var(--muted); font: 11px system-ui; }
.emergency-issuance rect { fill: var(--amber, #bb8319); }
.emergency-issuance :is(g, a) { cursor: pointer; }
.emergency-issuance :is(g, a):hover rect { opacity: .8; }
.emergency-issuance .selected { stroke: var(--ink); stroke-width: 2; }
.emergency-issuance.compact { max-height: 100px; margin-top: 12px; }
.emergency-issuance.compact text { font-size: 13.5px; }
</style>
