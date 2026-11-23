<script setup>
import { computed } from 'vue';
const props = defineProps({ rows: Array, field: String });
const emit = defineEmits(['select']);
const groups = computed(() => {
    const map = new Map();
    for (const row of props.rows) {
        if (props.field === 'product' && !row.product) continue;
        const value = row[props.field] || '—';
        if (!map.has(value)) map.set(value, []);
        map.get(value).push(row);
    }
    return [...map].map(([title, rows]) => ({ title, rows })).sort((a, b) =>
        b.rows.length - a.rows.length || a.title.localeCompare(b.title, 'ru', { numeric: true }));
});
</script>
<template>
    <div v-if="groups.length" class="quality-ranking">
        <button v-for="group in groups" :key="group.title" :data-tip="group.title + ' · записей ' + group.rows.length"
            @click="emit('select', group)">
            <span>{{ group.title }}</span>
            <span class="track"><i :style="{ width: group.rows.length / groups[0].rows.length * 100 + '%' }"/></span>
            <b>{{ group.rows.length }}</b>
        </button>
    </div>
    <p v-else class="empty-selection">Нет данных</p>
</template>
<style scoped>
.quality-ranking { padding: 12px 18px; max-height: 355px; overflow: auto; }
.quality-ranking button { display: grid; grid-template-columns: minmax(110px, 1.3fr) minmax(32px, 1fr) 32px;
    width: 100%; gap: 12px; align-items: center; text-align: left; color: var(--ink); background: transparent;
    border: 0; border-bottom: 1px solid var(--line); padding: 9px 2px; }
.quality-ranking button:hover { background: var(--panel-soft); }
.track, .track i { height: 8px; border-radius: 9px; display: block; }
.track { background: var(--track); }
.track i { background: var(--blue); }
.quality-ranking b { text-align: right; }
</style>
