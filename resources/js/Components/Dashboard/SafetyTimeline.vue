<script setup>
import { computed } from 'vue';
import { dateLabel } from './attendanceNumbers.js';

const props = defineProps({ from: String, to: String, events: Array });
defineEmits(['select']);
const markers = computed(() => {
    const groups = new Map();
    for (const event of props.events) {
        if (!groups.has(event.event_date)) groups.set(event.event_date, []);
        groups.get(event.event_date).push(event);
    }
    const start = Date.parse(props.from);
    const span = Math.max(86400000, Date.parse(props.to) - start);
    return [...groups].map(([date, events]) => ({
        date, events, x: 13 + (Date.parse(date) - start) / span * 274,
        label: dateLabel(date) + ' · ' + events.map(event => event.description).join(' · '),
    }));
});
</script>
<template>
    <svg class="safety-timeline" viewBox="0 0 300 78" role="group" aria-label="События безопасности за выбранный период">
        <line x1="13" y1="30" x2="287" y2="30" stroke="var(--green)" stroke-opacity=".35" stroke-width="7" stroke-linecap="round"/>
        <circle v-for="x in [13, 287]" :key="x" :cx="x" cy="30" r="4" fill="var(--green)"/>
        <g v-for="marker in markers" :key="marker.date" tabindex="0" role="button" :aria-label="marker.label" :data-tip="marker.label"
           @click="$emit('select', marker.events)" @keydown.enter.prevent="$emit('select', marker.events)" @keydown.space.prevent="$emit('select', marker.events)">
            <title>{{ marker.label }}</title>
            <circle :cx="marker.x" cy="30" r="10" fill="transparent"/>
            <circle :cx="marker.x" cy="30" r="8" fill="#cf524b" stroke="var(--panel)" stroke-width="3"/>
        </g>
        <text x="13" y="65">{{ dateLabel(from) }}</text>
        <text x="287" y="65" text-anchor="end">{{ dateLabel(to) }}</text>
    </svg>
</template>
<style scoped>
.safety-timeline { display:block; width:100%; height:80px; margin-top:14px; overflow:visible; }
text { font:11px system-ui; fill:var(--muted); }
g { cursor:pointer; }
</style>
