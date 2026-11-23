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
            <div class="v31-modalbody"><span class="badge asr" title="Реальная историческая запись. Данные извлечены из автоматической расшифровки селектора.">REAL-ASR</span><section class="v35-metric">
                <h4>{{ fact.metric }}</h4><small>{{ [fact.object?.label_raw, fact.reported_period_text || (fact.reported_for_date && dateLabel(fact.reported_for_date)) || 'Период не указан',fact.unit].filter(Boolean).join(' · ') }}</small>
                <AttendancePair v-bind="{plan:fact.plan, fact:fact.fact, safe:fact.safe}"/>
                <span v-if="!fact.safe" class="v35-asr-uncertain">! Неоднозначность ASR · числовое использование исключено</span>
                <small>Отсутствует {{ count(fact.absent) }} · Без уважительной причины {{ count(fact.absent_without_valid_reason) }}</small>
                <div v-if="fact.reason" class="v35-deviation">{{ fact.reason }}</div>
                <details class="v35-source"><summary>Показать исходный фрагмент</summary>
                    <blockquote>{{ fact.source_text }}</blockquote><small>{{ fact.source_file }} · селектор {{ dateLabel(fact.selector_date) }}</small><small>{{ timecode }}</small>
                    <p v-if="fact.normalization_note">{{ fact.normalization_note }}</p>
                    <small class="v35-rawid">ID разметки прототипа · {{ fact.fact_id }} · {{ fact.report_id }}</small>
                </details>
            </section></div>
        </div>
    </dialog>
</template>
