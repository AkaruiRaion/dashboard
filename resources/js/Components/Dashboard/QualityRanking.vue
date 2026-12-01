<script setup>
import { computed } from 'vue';
const props = defineProps({ rows: Array, field: String, descending: { type: Boolean, default: true } });
const emit = defineEmits(['select', 'sort']);
const groups = computed(() => {
    const map = new Map();
    for (const row of props.rows) {
        if (props.field === 'product' && !row.product) continue;
        const value = row[props.field] || '—';
        if (!map.has(value)) map.set(value, []);
        map.get(value).push(row);
    }
    return [...map].map(([title, rows]) => ({ title, rows })).sort((a, b) =>
        (props.descending ? b.rows.length - a.rows.length : a.rows.length - b.rows.length) ||
        a.title.localeCompare(b.title, 'ru', { numeric: true }));
});
const maximum = computed(() => Math.max(1, ...groups.value.map(group => group.rows.length)));
</script>
<template>
    <div class="quality-sort"><button @click="emit('sort')">{{ descending ? 'По убыванию ↓' : 'По возрастанию ↑' }}</button></div>
    <div v-if="groups.length" class="quality-ranking">
        <button v-for="group in groups" :key="group.title" :data-tip="group.title + ' · записей ' + group.rows.length"
            @click="emit('select', group)">
            <span>{{ group.title }}</span>
            <span class="track"><i :style="{ width: group.rows.length / maximum * 100 + '%' }"/></span>
            <b>{{ group.rows.length }}</b>
        </button>
    </div>
    <p v-else class="empty-selection">Нет данных</p>
</template>
<style scoped>
.quality-sort { display: flex; justify-content: end; padding: 0 16px; margin: 10px 0; }
.quality-sort button { min-height: 41px; }
.quality-ranking { display: grid; gap: 15px; padding: 14px 24px 24px; }
.quality-ranking > button { display: grid; grid-template-columns: 115px minmax(0, 1fr) 40px;
    width: 100%; gap: 15px; align-items: center; text-align: left; color: var(--ink); background: transparent;
    border: 0; padding: 7px 0; min-height: 46px; font-size: 14px; line-height: 1.35; }
.quality-ranking > button:hover { background: var(--panel-soft); }
.quality-ranking > button > span:first-child { overflow-wrap: anywhere; }
.track, .track i { height: 12px; border-radius: 9px; display: block; }
.track { background: var(--track); }
.track i { background: var(--blue); opacity: .7; box-shadow: inset 0 0 0 1px var(--panel); }
.quality-ranking b { text-align: right; }
@media (max-width: 480px) { .quality-ranking { padding: 14px; } .quality-ranking > button { grid-template-columns: 105px minmax(0,1fr) 24px; gap: 10px; } }
</style>
