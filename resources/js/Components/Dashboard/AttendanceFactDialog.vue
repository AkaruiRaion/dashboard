<script setup>
import { computed, nextTick, ref } from 'vue';
import AttendancePair from './AttendancePair.vue';
import { count, dateLabel } from './attendanceNumbers.js';
const dialog = ref(null);
const fact = ref(null);
async function open(item) {
    fact.value = item;
    await nextTick();
    dialog.value.showModal();
}
defineExpose({ open });
const timecode = computed(() => {
    const item = fact.value;
    if (!item) return '';
    const unreliable = [...(item.quality_flags ?? []), ...(item.report_flags ?? [])].includes('non_monotonic_timecode');
    if (item.timecode_start && !unreliable) return 'Таймкод фрагмента: ' + [item.timecode_start,item.timecode_end].filter(Boolean).join(' — ');
    if (!item.timecode_start && item.report_start && !(item.report_flags ?? []).includes('non_monotonic_timecode')) return 'Таймкод начала доклада: ' + item.report_start + ' · точное время фразы отсутствует';
    return 'Точный таймкод отсутствует';
});
</script>
<template>
    <dialog ref="dialog" class="attendance-dialog" aria-labelledby="source-heading" @close="fact = null" @click.self="dialog.close()">
        <div v-if="fact" :key="fact.fact_id">
            <header class="v31-modalhead"><h2 id="source-heading">{{ fact.display_name }} · {{ dateLabel(fact.selector_date) }}</h2><form method="dialog"><button aria-label="Закрыть" autofocus>×</button></form></header>
            <div class="v31-modalbody"><section class="v35-metric">
                <h4>{{ fact.metric }}</h4><small>{{ [fact.object?.label_raw, fact.reported_period_text || (fact.reported_for_date && dateLabel(fact.reported_for_date)) || 'Период не указан',fact.unit].filter(Boolean).join(' · ') }}</small>
                <AttendancePair v-if="fact.plan != null || fact.fact != null" v-bind="{plan:fact.plan, fact:fact.fact, safe:fact.safe}"/>
                <p v-else>{{ fact.status_text || fact.task || fact.reason || fact.source_text }}</p>
                <span v-if="!fact.safe" class="v35-asr-uncertain">! Неоднозначность ASR · числовое использование исключено</span>
                <span v-if="fact.quality_flags?.includes('attendance_arithmetic_conflict')" class="v35-asr-uncertain">Указанное число отсутствующих не совпадает с разницей плана и факта; исходные значения сохранены.</span>
                <small>Отсутствует {{ count(fact.absent) }} · Отсутствующих без уважительных причин {{ count(fact.absent_without_valid_reason) }}</small>
                <div v-if="fact.reason" class="v35-deviation">{{ fact.reason }}</div>
                <details v-if="!fact.published" class="v35-source"><summary>Показать исходный фрагмент</summary>
                    <blockquote>{{ fact.source_text }}</blockquote><small>{{ fact.source_file }} · селектор {{ dateLabel(fact.selector_date) }}</small><small>{{ timecode }}</small>
                    <small v-if="fact.block_timecode">Таймкод объединённого блока: {{ fact.block_timecode }}</small>
                    <p v-if="fact.candidate_values">Распознано: план {{ count(fact.candidate_values.plan) }} / факт {{ count(fact.candidate_values.fact) }}</p>
                    <p v-if="fact.normalization_note">{{ fact.normalization_note }}</p>
                </details>
            </section></div>
        </div>
    </dialog>
</template>
