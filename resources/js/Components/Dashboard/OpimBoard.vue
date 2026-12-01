<script setup>
import { computed, onMounted, onUpdated, onUnmounted, ref } from 'vue';
import AttendanceRing from './AttendanceRing.vue';
import { DIMS, MONTHS, defaultPanel, done, fitDonutCenter, timing } from './opimValues.js';
import { dateLabel } from './attendanceNumbers.js';

const props = defineProps({ index: Number, sheet: Object, state: Object, analysis: Object });
const emit = defineEmits(['record']);
const p = computed(() => props.state.panels[props.index]);
const years = computed(() => props.analysis.years(props.index));
const mode = computed(() => p.value.mode || (p.value.month === 'all' || /^\d{4}$/.test(p.value.month) ? 'year' : p.value.month.includes('Q') ? 'quarter' : 'month'));
const options = computed(() => mode.value === 'year' ? [['all','Все позиции'], ...years.value.map(y => [String(y),y])]
    : years.value.flatMap(y => mode.value === 'quarter' ? [1,2,3,4].map(q => [y+'-Q'+q,q+' квартал '+y])
        : MONTHS.map((label,j) => [y+'-'+String(j+1).padStart(2,'0'),label+' '+y])));
const from = ref(''), to = ref('');
function selectMode(value) {
    const year = years.value[0];
    props.state.active = props.index;
    if (value === 'custom') {
        from.value = p.value.from || year+'-01-01'; to.value = p.value.to || year+'-12-31'; p.value.mode = value; return;
    }
    apply({mode:value, month:value === 'year' ? String(year) : value === 'month' ? year+'-01' : year+'-Q1'});
}
function apply(values) { props.analysis.applyPeriod(props.index,values); props.state.active = props.index; }
function dimension(key) { apply({dim:key}); }
function measure(value) { Object.assign(p.value,{measure:value,pfDetail:null}); props.state.active = props.index; }
function currency(value) { Object.assign(p.value,{currency:value,pfDetail:null,filters:p.value.filters.filter(f => f.dim !== 'currency')}); props.state.active = props.index; }
function back(level) {
    const filter = p.value.filters[level];
    Object.assign(p.value,{dim:filter.previous, filters:p.value.filters.slice(0,level), pfDetail:null}); props.state.active = props.index;
}
function reset() { props.state.panels[props.index] = defaultPanel(); props.state.active = props.index; }
const rows = computed(() => props.analysis.rowsFor(props.index));
const facts = computed(() => rows.value.filter(done));
const late = computed(() => facts.value.filter(r => timing(r).code === 'late').length);
const chart = ref(null);
const markup = computed(() => p.value.dim === 'performance' ? '' : props.analysis.chartMarkup(props.index));
function chartAction(event) {
    const target = event.target.closest('[data-action]');
    if (!target || !chart.value?.contains(target)) return;
    const d = target.dataset;
    props.state.active = props.index;
    if (d.action === 'slice') props.analysis.selectGroup(props.index, Number(d.group), d.moneyCurrency || null);
    if (d.action === 'record') emit('record',props.index,d.id);
    if (d.action === 'pf-clear') p.value.pfDetail = null;
    if (d.action === 'pf-select') {
        const currency = d.moneyCurrency || null;
        const group = props.analysis.comparisonModel(props.index,currency).groups.find(g => g.month === d.month);
        if (group) p.value.pfDetail = {month:d.month,currency,series:d.series === 'plan' && !group.showPlan ? 'fact' : d.series};
    }
}
function chartKey(event) {
    if (['Enter',' '].includes(event.key) && event.target.matches('circle[role=button]')) { event.preventDefault(); chartAction(event); }
}
function fit() { chart.value?.querySelectorAll('[data-donut-center]').forEach(fitDonutCenter); }
let observer;
onMounted(() => { observer = new ResizeObserver(fit); observer.observe(chart.value); fit(); });
onUpdated(fit);
onUnmounted(() => observer?.disconnect());
</script>
<template>
    <article class="oc-board" :data-board="index">
        <div class="oc-board-toolbar">
            <div class="oc-board-head"><div><h3 :title="sheet.source">{{ sheet.name }}</h3>
                <p class="oc-small">{{ rows.length }} из {{ sheet.rows.length }} позиций · {{ analysis.sourcePeriod(index) }} · на {{ dateLabel(sheet.asOf) }}</p>
            </div><button class="oc-link" @click="reset">Сбросить</button></div>
            <div class="oc-template320"><a v-if="sheet.editUrl" class="oc-button" :href="sheet.editUrl">Заполнить таблицу</a><a class="oc-button" :href="sheet.workbookUrl">Скачать таблицу</a></div>
            <div class="opim319-period">
                <div class="oc-tabs" aria-label="Период отчёта">
                    <button v-for="[key,label] in [['month','Месяц'],['quarter','Квартал'],['year','Год'],['custom','Выбрать период ▾']]" :key="key" class="oc-tab" :aria-pressed="mode === key" @click="selectMode(key)">{{ label }}</button>
                </div>
                <div class="oc-controls">
                    <form v-if="mode === 'custom'" class="oc-controls" @submit.prevent="apply({mode:'custom',month:'custom',from,to})">
                        <label>С <input v-model="from" type="date" :max="to" required></label><label>По <input v-model="to" type="date" :min="from" required></label><button class="oc-button">Применить</button>
                    </form>
                    <label v-else>{{ {month:'Месяц',quarter:'Квартал',year:'Год'}[mode] }}
                        <select :value="p.month" @change="apply({month:$event.target.value})"><option v-for="[value,label] in options" :key="value" :value="value">{{ label }}</option></select></label>
                    <label>Дата отбора <select :value="p.basis" @change="apply({basis:$event.target.value})"><option value="plan">План реализации</option><option value="fact">Факт реализации</option></select></label>
                </div>
            </div>
            <div class="oc-tabs"><button v-for="key in analysis.dimsFor(index)" :key="key" class="oc-tab" :aria-pressed="p.dim === key" @click="dimension(key)">{{ DIMS[key] }}</button></div>
            <div class="oc-measure"><template v-if="p.dim !== 'performance'"><button v-for="[key,label] in [['qty','Количество'],['money','Стоимость']]" :key="key" class="oc-button" :aria-pressed="p.measure === key" @click="measure(key)">{{ label }}</button></template>
                <label v-if="index === 1" class="oc-small">Валюта <select :value="p.currency" @change="currency($event.target.value)"><option value="all">Все</option><option value="RUB">₽</option><option value="USD">$</option></select></label>
            </div>
            <div v-if="p.filters.length" class="oc-crumbs"><button @click="back(p.filters.length-1)">← Назад</button><template v-for="(filter,i) in p.filters" :key="i"> / <button @click="back(i)">{{ filter.label }}</button></template></div>
        </div>
        <div ref="chart" class="oc-chart-region" @click="chartAction" @keydown="chartKey">
            <template v-if="p.dim === 'performance'"><p class="oc-context">{{ analysis.sourcePeriod(index) }}</p>
                <div class="oc-performance313"><AttendanceRing :plan="rows.length" :actual="facts.length" :size="225"/>
                    <dl><div v-for="[label,value] in [['План',rows.length],['Факт',facts.length],['В срок или ранее',facts.length-late],['С отклонением',late],['Без факта',rows.length-facts.length]]" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></div></dl>
                </div>
            </template>
            <div v-else v-html="markup"></div>
        </div>
    </article>
</template>
