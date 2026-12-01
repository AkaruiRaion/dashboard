<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import FanDateChart from './FanDateChart.vue';
import FanLegend from './FanLegend.vue';
import { monthLabel, totals } from './fanSchedule.js';
import { dateLabel } from './attendanceNumbers.js';
import '../../../css/fan-schedule.css';
const props = defineProps({ period: Object, href: String, overview: Boolean });
const summary = computed(() => totals(props.period.rows));
</script>
<template>
    <Link :href="href" class="v312-fan-home" :class="{'fp-month-card314':!overview}">
        <header><svg v-if="overview" width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="2"/><path d="M12 10c-6-4-3-10 1-8 2 1 4 5 1 9m0 1c6-4 10 1 7 4-2 2-6 2-9-2m-2-1c0 7-6 9-8 5-1-3 2-7 8-7"/></svg>
            <span>{{ overview?'Вентиляторы · График производства':monthLabel(period.month) }}</span><b>↗</b></header>
        <span class="fp-month-summary314"><span v-if="overview || period.asOf" class="fp-period314">{{ [overview?monthLabel(period.month):'',period.asOf?'на '+dateLabel(period.asOf):''].filter(Boolean).join(' · ') }}</span>
            <span class="v312-fan-home-totals"><b>План {{ summary.plan }}</b><b>Факт {{ summary.fact??'—' }}</b></span>
            <FanLegend/><FanDateChart :period="period" :rows="period.rows" mini/><span class="fp-status">{{ summary.status }}</span>
        </span>
    </Link>
</template>
