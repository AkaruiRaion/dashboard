<script setup>
import { computed, ref, onMounted, onUpdated, onUnmounted, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { grouped, sumMoney, compactMoney, fullMoney, colorFor, shareFor, sectorDash, fitDonutCenter, timing } from './opimValues.js';
import { dateLabel } from './attendanceNumbers.js';
import '../../../css/opim-dashboard.css';

const props = defineProps({sheets:Array,url:String});
const years = computed(() => [...new Set(props.sheets.map(s => s.reportYear))].sort((a,b) => b-a));
const selected = ref(null);
const year = computed(() => years.value.includes(selected.value) ? selected.value : years.value[0]);
const sheets = computed(() => props.sheets.filter(s => s.reportYear === year.value));
const yearUrl = computed(() => props.url + '?year=' + year.value);
const dates = computed(() => [...new Set(sheets.value.map(s => dateLabel(s.asOf)))].join(' · '));
const summaries = computed(() => sheets.value.map(sheet => {
    const currencies = ['RUB','USD'].filter(c => sheet.rows.some(r => r.currency === c)).map(currency => {
        const rows = sheet.rows.filter(r => r.currency === currency);
        const total = sumMoney(rows);
        let offset = 0;
        const groups = grouped(rows,'status','money',false).map((g,i) => {
            const start = offset, part = total ? g.value/total*100 : 0;
            offset += part;
            return {...g,start,part,color:colorFor(g,i,'status')};
        });
        return {currency,rows,total,groups,known:rows.some(r => r.base != null)};
    });
    return {sheet,currencies,ring:currencies[0]?.total > 0 && currencies[0].rows.every(r => r.base >= 0) ? currencies[0].groups.filter(g => g.part > 0) : []};
}));
const root = ref(null), dialog = ref(null), detail = ref(null);
function open(sheet,legend,group) {
    detail.value = {sheet,title:group?.label ?? 'Стоимость без НДС',rows:group?.rows ?? legend.rows,currency:legend.currency};
    dialog.value.showModal();
}
function fit() { root.value?.querySelectorAll('[data-donut-center]').forEach(fitDonutCenter); }
let observer;
onMounted(() => { observer = new ResizeObserver(fit); observer.observe(root.value); fit(); });
onUpdated(fit); onUnmounted(() => observer?.disconnect());
watch(sheets, () => { dialog.value?.close(); detail.value = null; });
</script>
<template>
    <article ref="root" id="oc-home313" class="oc-home-scope313 opim-card"><h2><Link :href="yearUrl">ОПиМ · договоры и реализация ↗</Link></h2>
        <label v-if="years.length > 1">Отчётный год <select :value="year" @change="selected = Number($event.target.value)">
            <option v-for="value in years" :key="value" :value="value">{{ value }}</option>
        </select></label>
        <p class="oc-small oc-home313-caption">Стоимость по состоянию производства · снимок на {{ dates }}</p>
        <div class="oc-home313-grid"><section v-for="{sheet,currencies,ring} in summaries" :key="sheet.id" class="oc-home313-sheet">
            <h3><Link :href="yearUrl" :title="sheet.source">{{ sheet.name }}</Link></h3>
            <div class="oc-money-donut"><svg viewBox="0 0 260 260" role="group" :aria-label="'Стоимость по состоянию производства · '+sheet.name">
                <circle class="oc-ring-track" cx="130" cy="130" r="110" fill="none" stroke-width="24"/>
                <circle v-for="g in ring" :key="g.key" class="oc-money-sector" cx="130" cy="130" r="110" pathLength="100" transform="rotate(-90 130 130)" :stroke="g.color" :stroke-dasharray="sectorDash(g.part)" :stroke-dashoffset="-g.start" role="button" tabindex="0" :aria-label="g.label" @click="open(sheet,currencies[0],g)" @keydown.enter="open(sheet,currencies[0],g)" @keydown.space.prevent="open(sheet,currencies[0],g)"><title>{{ g.label }} · {{ g.count }} поз.</title></circle>
            </svg><div class="oc-money-center" data-donut-center><span class="oc-small" data-fit-text data-fit-max="12">Стоимость без НДС</span>
                <button v-for="(legend,i) in currencies" :key="legend.currency" class="oc-donut-amount" data-fit-text :data-fit-max="i ? 20 : 25" :title="fullMoney(legend.known ? legend.total : null,legend.currency)" @click="open(sheet,legend)">{{ compactMoney(legend.known ? legend.total : null,legend.currency,3) }}</button>
            </div></div>
            <div v-for="legend in currencies" :key="legend.currency" class="oc-home313-legend"><h4 v-if="currencies.length>1">{{ legend.currency === 'RUB' ? 'Рубли · ₽' : 'Доллары · $' }}</h4>
                <button v-for="g in legend.groups" :key="g.key" class="oc-legend-row" @click="open(sheet,legend,g)"><i class="oc-dot" :style="{'--oc-color':g.color}"></i><span class="oc-category">{{ g.label }}</span>
                    <span class="oc-legend-value">{{ shareFor(g.value,legend.total) }}</span><span class="oc-legend-amount">{{ compactMoney(g.known ? g.value : null,legend.currency) }} · {{ g.count }} поз.</span></button>
            </div>
        </section></div>
        <dialog ref="dialog" aria-labelledby="opim-summary-title" @click.self="dialog.close()"><template v-if="detail">
            <header class="oc-dialog-head"><h3 id="opim-summary-title">{{ detail.sheet.name }} · {{ detail.title }}</h3><form method="dialog"><button class="oc-button" autofocus aria-label="Закрыть">×</button></form></header>
            <p>Позиций: {{ detail.rows.length }} · Стоимость без НДС: {{ fullMoney(detail.rows.some(r=>r.base!=null) ? sumMoney(detail.rows) : null,detail.currency) }}</p>
            <div class="oc-table-scroll"><table class="oc-table"><thead><tr><th v-for="label in ['Двигатели','Заказчик','Договор','Стоимость без НДС','План реализации','Факт реализации','Срок исполнения']" :key="label">{{ label }}</th></tr></thead>
                <tbody><tr v-for="row in detail.rows" :key="row.id"><td>{{ row.engine }}</td><td>{{ row.customer || '—' }}</td><td>{{ row.contract || '—' }}</td><td>{{ fullMoney(row.base,row.currency) }}</td><td>{{ row.plan || '—' }}</td><td>{{ row.fact || '—' }}</td><td>{{ timing(row).label }}</td></tr></tbody></table></div>
            <Link :href="yearUrl">Открыть раздел ОПиМ ↗</Link>
        </template></dialog>
    </article>
</template>
