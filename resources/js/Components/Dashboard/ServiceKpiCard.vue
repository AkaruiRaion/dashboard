<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import ServiceKpiLegend from './ServiceKpiLegend.vue';
import { kpiPercent, kpiTone, kpiUrl } from './serviceKpi.js';
import '../../../css/service-kpi.css';
const props = defineProps({ kpi: Object, url: String });
const periodLabel = computed(() => {
    const months = Object.entries(props.kpi.months);
    const [first, last] = [months[0],months.at(-1)];
    if (months.length === 1) return first[1];
    if (Number(last[0]) - Number(first[0]) + 1 === months.length) return first[1]+'–'+last[1].toLowerCase();
    return months.map(([,label],i) => i ? label.toLowerCase() : label).join(', ');
});
</script>
<template>
    <section class="service-kpi kpi-card"><h2><Link :href="kpiUrl(url,kpi.year)">KPI Служб ↗</Link></h2>
        <p>{{ periodLabel }} {{ kpi.year }}</p>
        <div class="kpi-metrics"><div><strong>{{ kpi.deviating }}</strong><small>из {{ kpi.serviceCount }} служб с отклонениями</small></div>
            <div><strong>{{ kpiPercent(kpi.average) }}</strong><small>Среднее по показателям · {{ kpi.count }} значений</small></div></div>
        <fieldset><legend>Отклонение от KPI</legend><div class="kpi-plot" aria-label="Службы с отклонением среднего за месяц">
            <Link v-for="(items,i) in kpi.segments" :key="i" :href="kpiUrl(url,kpi.year,i)" :aria-label="kpi.months[i]+' · служб с отклонениями: '+items.length">
                <b>{{ items.length }}</b><span class="kpi-stack"><i v-for="item in items" :key="item.name" :class="kpiTone(item.average)" :data-tip="item.name+' · '+kpiPercent(item.average)"/></span>
                <small>{{ kpi.months[i].slice(0,3) }}</small></Link></div>
            <p>1 сегмент = 1 служба</p><ServiceKpiLegend/></fieldset>
        <Link class="kpi-action" :href="kpiUrl(url,kpi.year)">Открыть матрицу служб →</Link>
    </section>
</template>
