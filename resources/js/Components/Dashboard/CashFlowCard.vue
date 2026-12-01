<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import Chart from './CashFlowChart.vue';
import Legend from './CashFlowLegend.vue';
import { dateLabel } from './attendanceNumbers.js';
import { full, money, monthNames } from './cashFlowNumbers.js';
const props=defineProps({cashFlow:Object,url:String});
const balance=computed(()=>props.cashFlow.months.filter(m=>m.balance!=null).at(-1));
const flow=computed(()=>props.cashFlow.months.filter(m=>m.inflow!=null && m.outflow!=null).at(-1));
</script>
<template>
    <Link :href="url" class="cash318-home">
        <header><svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M3 9 12 3l9 6zM5 11v7m5-7v7m4-7v7m5-7v7M3 21h18"/></svg>Движение денежных средств <b>↗</b></header>
        <div class="cash318-home-body">
            <template v-if="balance"><small>Остаток на {{ dateLabel(balance.date) }}</small><strong :data-tip="full(balance.balance)">{{ money(balance.balance) }}</strong></template>
            <template v-if="flow"><small>{{ monthNames[flow.index] }}</small><div class="cash318-home-stats"><span v-for="[name,value] in [['Приход',flow.inflow],['Расход',flow.outflow],['Чистый поток',flow.inflow-flow.outflow]]" :key="name">
                <small>{{ name }}</small><b :data-tip="full(value)">{{ name==='Чистый поток' && value>0?'+':'' }}{{ money(value) }}</b>
            </span></div></template>
            <Chart :months="cashFlow.months" mini/><Legend/>
        </div><footer>Данные из таблицы · {{ cashFlow.year }}</footer>
    </Link>
</template>

