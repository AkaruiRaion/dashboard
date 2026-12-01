<script setup>
import { ref } from 'vue';
import AttentionEvidence from './AttentionEvidence.vue';
import { attentionTypes } from './attentionTypes.js';
import { dateLabel } from './attendanceNumbers.js';

defineProps({ attention: Object, overviewUrl: String });
const evidence = ref(null);
const symbols = { 'Просрочено': '!', 'Открыто': '●' };
</script>
<template>
    <section class="attendance attention" aria-labelledby="attention-title">
        <div class="v31-panel">
            <header class="v31-panelhead"><div><h2 id="attention-title">Требуют внимания</h2><p>Короткий список отклонений и действий</p></div>
                <a class="source-link" :href="attention.journalUrl">Все отклонения →</a>
            </header>
            <button v-for="row in attention.rows" :key="row.kind + ':' + row.id" type="button" class="attention-row" @click="evidence.open(row)">
                <span class="symbol" :class="{ late: row.status === 'Просрочено', current: row.status === 'Открыто' }" aria-hidden="true">{{ symbols[row.status] || 'i' }}</span>
                <span><small>{{ attentionTypes[row.kind] }} · {{ row.unit || '—' }}</small><b>{{ row.problem || '—' }}</b></span>
                <span class="status">{{ row.status }}</span><span class="date">{{ dateLabel(row.due || row.date).slice(0, 5) }} ↗</span>
            </button>
            <p v-if="!attention.rows.length" class="empty">В выбранном наборе нет событий для списка внимания</p>
        </div>
        <AttentionEvidence ref="evidence" :sources="attention.sources" :overview-url="overviewUrl"/>
    </section>
</template>
<style scoped>
.attention { margin-top:26px }
.attention .v31-panelhead { padding:15px 19px 11px }
.attention h2 { display:inline-block; background:#a14c10; color:#fff; border-radius:8px; padding:7px 12px; font-size:16px; line-height:1.3 }
.attention .source-link { color:var(--blue); font-size:14px; white-space:nowrap }
.attention .attention-row { display:grid; grid-template-columns:30px minmax(0,1fr) 135px 90px; gap:15px; align-items:center; width:100%; padding:14px 22px; background:transparent; color:var(--ink); text-align:left; font-size:13px; border:0; border-radius:0 }
.attention .attention-row + .attention-row { border-top:1px solid var(--line) }
.attention .attention-row:hover, .attention .attention-row:focus-visible { background:var(--panel-soft) }
.attention-row small { display:block; font-size:12px; color:var(--muted) }
.attention-row b { display:block; margin-top:4px; font-size:14px; font-weight:550; overflow-wrap:anywhere }
.symbol { display:grid; place-items:center; width:25px; height:25px; border-radius:50%; font-size:14px; font-weight:650; color:var(--blue); background:var(--panel-soft) }
.symbol.late { color:var(--red); background:color-mix(in srgb,var(--red) 12%,var(--panel)) }
.symbol.current { color:var(--amber); background:color-mix(in srgb,var(--amber) 14%,var(--panel)) }
.empty { padding:17px 20px; color:var(--muted); font-size:12px }
@media(max-width:700px) {
    .attention .attention-row { grid-template-columns:26px minmax(0,1fr); gap:10px; padding:14px }
    .attention-row .date,.attention-row .status { display:none }
    .attention .v31-panelhead { flex-wrap:wrap }
}
</style>
