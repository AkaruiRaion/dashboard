<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { dateLabel } from './attendanceNumbers.js';

const props = defineProps({ url: String, period: String, today: String, from: String, to: String, division: [Number, String], divisions: Array, selection: Object,
    dayLabel: { type: String, default: 'Сегодня' }, showDivision: { type: Boolean, default: true } });
const emit = defineEmits(['visit']);
const presets = computed(() => [['today', props.dayLabel], ['week', '7 дней'], ['month', 'Месяц'], ['quarter', 'Квартал'], ['year', 'Год']]);
const expanded = ref(props.period === 'custom');
const start = ref(props.from || props.today);
const end = ref(props.to || props.today);
watch(() => [props.from, props.to, props.period], () => {
    start.value = props.from || props.today;
    end.value = props.to || props.today;
    expanded.value = props.period === 'custom';
});
const latestEnd = computed(() => {
    if (!start.value) return props.today;
    const limit = new Date(start.value + 'T00:00:00Z');
    if (Number.isNaN(limit.getTime())) return props.today;
    limit.setUTCFullYear(limit.getUTCFullYear() + 1);
    limit.setUTCDate(limit.getUTCDate() - 1);
    return [props.today, limit.toISOString().slice(0, 10)].sort()[0];
});
function visit(period, division = props.division, from = props.from, to = props.to) {
    const query = { ...props.selection, period, division: division || undefined };
    if (period === 'custom') Object.assign(query, { from, to });
    emit('visit');
    router.get(props.url, query, { preserveState: true, preserveScroll: true });
}
</script>
<template>
    <nav class="v31-periods" aria-label="Отчётный период">
        <button v-for="[key, label] in presets" :key="key" :class="{selected: period === key}" :aria-pressed="period === key" @click="expanded = false; visit(key)">{{ label }}</button>
        <button :class="{selected: period === 'custom'}" :aria-expanded="expanded" @click="expanded = !expanded">Выбрать период ▾</button>
        <span v-if="period === 'today' || (from && to)">
            <template v-if="period === 'today'">Сегодня, {{ dateLabel(today) }} · {{ to ? 'данные за ' + dateLabel(to) : 'отчётная дата не определена' }}</template>
            <slot v-else name="period-summary">{{ dateLabel(from) }} — {{ dateLabel(to) }}</slot>
            <slot name="selection-summary" />
        </span>
    </nav>
    <form v-if="expanded" class="v31-range" @submit.prevent="visit('custom', division, start, end)">
        <label>ОТ<input type="date" v-model="start" :max="today" required></label>
        <label>ДО<input type="date" v-model="end" :min="start" :max="latestEnd" required></label>
        <button class="primary">Применить</button>
    </form>
    <div v-if="showDivision" class="v31-filters">
        <slot name="filters">
        <label>Цех / подразделение<select :value="division ?? ''" @change="visit(period, $event.target.value)">
            <option value="">Все</option><option v-for="item in divisions" :key="item.id" :value="item.id">{{ item.name }}</option>
        </select></label>
        <button @click="visit(period, '')">Сбросить отбор</button>
        </slot>
    </div>
</template>
