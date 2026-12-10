<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { count } from './attendanceNumbers.js';
import { monthly, periodLabel, shortMonth, summary } from './equipmentNumbers.js';

const props = defineProps({ equipment: Object, url: String });
const totals = computed(() => summary(props.equipment.rows));
const months = computed(() => monthly(props.equipment.rows, props.equipment.year));
const maximum = computed(() => Math.max(1, ...months.value.map(m => m.unplanned)));
</script>
<template>
        <Link :href="url" class="eq-result">
            <header><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M3 21V7h6V3h12v18z M6 11v2 M6 16v2 M13 7h4 M13 11h4 M13 15h4 M13 19h4"/></svg>Оборудование · ППР и внеплановые ремонты <b>↗</b></header>
            <div class="eq-overview-stats"><div><small>Парк · подразделения ({{ totals.units }})</small><strong>{{ count(totals.park) }}</strong></div>
                <div><small>Плановые ремонты</small><strong>{{ count(totals.plan) }}</strong></div>
                <div><small>Внеплановые ремонты</small><strong>{{ count(totals.unplanned) }}</strong></div></div>
            <small>Внеплановые ремонты по месяцам</small>
            <svg v-if="months.length" viewBox="0 0 470 110" role="img" aria-label="Внеплановый ремонт по месяцам">
                <line x1="20" x2="450" y1="62" y2="62" stroke="var(--line)"/>
                <g v-for="(m,i) in months" :key="m.month" :data-tip="shortMonth(m.month)+' · '+count(m.unplanned)">
                    <rect :x="20+(i+.16)*430/months.length" :width=".68*430/months.length" :y="62-m.unplanned/maximum*42"
                        :height="Math.max(2,m.unplanned/maximum*42)" rx="3" fill="var(--amber)" :opacity="m.cutoff ? .5 : 1"/>
                    <text :x="20+(i+.5)*430/months.length" y="85" text-anchor="middle">{{ shortMonth(m.month) }}</text>
                </g>
            </svg>
            <footer>{{ periodLabel(months,equipment.year) }}</footer>
        </Link>
</template>
<style scoped>
.equipment-overview {margin-top:25px}.equipment-overview h2 {font-size:13px;font-weight:400;color:var(--muted);margin:0 0 16px}
.eq-result {display:grid;gap:14px;width:calc((100% - 36px)/3);min-width:330px;max-width:100%;padding:21px;border:1px solid var(--line);border-radius:15px;background:var(--panel);color:var(--ink);text-decoration:none}
.eq-result:hover {border-color:var(--blue)} header {display:flex;align-items:center;gap:10px;font-weight:700;font-size:15px} header svg {width:23px;flex-shrink:0;color:var(--amber)}header b {margin-left:auto}
.eq-overview-stats {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}.eq-result small,.eq-result footer {font-size:13px;color:var(--muted)}.eq-overview-stats small {display:block;min-height:36px}.eq-result strong {font-size:clamp(23px,2vw,35px);display:block}.eq-result>svg {width:100%;max-height:140px}.eq-result text {font-size:11px;fill:var(--muted)}.eq-result footer {border-top:1px solid var(--line);padding-top:12px}
@media(max-width:700px){.eq-result{width:100%;min-width:0}}
</style>
