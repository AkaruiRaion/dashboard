<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import Filters from '../../Components/Dashboard/AttendanceFilters.vue';
import Ring from '../../Components/Dashboard/AttendanceRing.vue';
import Panel from '../../Components/Dashboard/AttendancePanel.vue';
import SszTrend from '../../Components/Dashboard/SszTrend.vue';
import SszRegister from '../../Components/Dashboard/SszRegister.vue';
import SszEvidence from '../../Components/Dashboard/SszEvidence.vue';
import SszMatrix from '../../Components/Dashboard/SszMatrix.vue';
import SszGrouping from '../../Components/Dashboard/SszGrouping.vue';
import SszMatrixDialog from '../../Components/Dashboard/SszMatrixDialog.vue';
import { count, dateLabel, delta, percent, ratioColor } from '../../Components/Dashboard/attendanceNumbers.js';
import { compareValues, linkSources, matrixGroups, ratio } from '../../Components/Dashboard/sszMatrix.js';

const props = defineProps({ ssz:Object, source:Object, unit:String, category:String, unitNames:Object, categories:Array, from:String,
    to:String, today:String, period:String, sszUrl:String, overviewUrl:String, recordUrl:String, errors:Object,
    qualityUrl:String, attendanceUrl:String, emergencyUrl:String, refreshToken:String });
const evidence = ref(null), dialog = ref(null), sourceDialog = ref(null);
const rankByCategory = ref(false), matrixByCategory = ref(false), onlyBad = ref(false), ascending = ref(false);
const selection = computed(() => ({ unit:props.unit || undefined, category:props.category || undefined }));
const tabs = computed(() => [['ССЗ',props.sszUrl],['Качество',props.qualityUrl],['Аварийные задания',props.emergencyUrl],['Персонал',props.attendanceUrl]].filter(([,url]) => url));
const options = computed(() => Object.keys(props.unitNames).sort((a,b) => a.localeCompare(b,'ru',{numeric:true})));
const cells = computed(() => linkSources(props.ssz.cells, props.ssz.records));
const unitGroups = computed(() => matrixGroups(cells.value,false));
const categoryGroups = computed(() => matrixGroups(cells.value,true));
const ranked = computed(() => [...(rankByCategory.value ? categoryGroups.value : unitGroups.value)]
    .sort((a,b) => compareValues(ratio(a),ratio(b),ascending.value)));
const dates = computed(() => props.ssz.days.map(day => day.date));
function tabUrl(url) {
    const query = new URLSearchParams({period:props.period});
    if (props.period === 'custom') {
        query.set('from',props.from);
        query.set('to',props.to);
    }
    return url+'?'+query;
}
function select(unit,category) {
    const query = {period:props.period, unit:unit || undefined, category:category || undefined};
    if (props.period === 'custom') Object.assign(query,{from:props.from,to:props.to});
    router.get(props.sszUrl,query,{preserveState:true,preserveScroll:true});
}
function showDay(date) {
    evidence.value.list('ССЗ · '+dateLabel(date), props.ssz.records.filter(row => row.date === date));
}
watch(() => [props.from,props.to,props.unit,props.category,props.refreshToken], () => {
    dialog.value?.close();
    evidence.value?.close();
    sourceDialog.value?.close();
});
</script>
<template>
    <DashboardLayout><div class="attendance ssz">
        <h1>Производство</h1><p class="ssz-subtitle">ССЗ (сменно-суточное задание), результаты цехов и производственные события</p>
        <Filters :url="sszUrl" day-label="Сутки" :show-division="false" v-bind="{period,today,from,to,selection}"/>
        <nav class="ssz-tabs" aria-label="Разделы производства"><Link v-for="[label,url] in tabs" :key="label" :href="tabUrl(url)" :aria-current="url===sszUrl?'page':undefined">{{ label }}</Link></nav>
        <div class="v31-filters"><label>Цех / подразделение<select :value="unit || ''" @change="select($event.target.value,category)">
            <option value="">Все</option><option v-for="name in options" :key="name" :title="unitNames[name]">{{ name }}</option></select></label>
            <label>Категория ССЗ<select :value="category || ''" @change="select(unit,$event.target.value)"><option value="">Итог по составу формы</option><option v-for="name in categories" :key="name">{{ name }}</option></select></label>
            <button @click="onlyBad=false;select(null,null)">Сбросить отбор</button></div>
        <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
        <section class="v31-panel ssz-summary"><header><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M8 4H5v17h15V4h-3 M8 2h9v5H8z M8 12h8 M8 16h6"/></svg><h2>Выполнение ССЗ</h2></header>
            <div><Ring :actual="ssz.totals.fact" :plan="ssz.totals.plan" :size="180"/>
                <div><b>План {{ count(ssz.totals.plan) }}</b><b>Факт {{ count(ssz.totals.fact) }}</b><span>{{ unit || 'Все представленные цеха' }}</span>
                    <small v-if="dates.length">{{ dateLabel(dates[0]) }} — {{ dateLabel(dates.at(-1)) }}</small>
                    <small v-else>Данные за период не представлены</small><small v-if="ssz.totals.invalid">Неполные или противоречивые данные · {{ ssz.totals.invalid }}</small></div>
            </div></section>
        <div class="ssz-pair">
            <Panel title="ССЗ · План и факт по времени" subtitle="Дневные / агрегированные значения выбранного периода">
                <SszTrend v-bind="{cells,from,to,period}" @month="dialog.openGroup('month',$event)" @day="showDay"/>
            </Panel>
            <section class="v31-panel"><header class="v31-panelhead"><h2>Выполнение</h2><SszGrouping :category="rankByCategory" @change="rankByCategory=$event"/></header>
                <div v-if="ranked.length" class="ssz-ranking"><button class="source-link" @click="ascending=!ascending">Выполнение {{ ascending?'↑':'↓' }}</button>
                    <button v-for="row in ranked" :key="row.name" class="ssz-rank-row" :data-tip="row.name+' · '+percent(row.fact,row.plan)+' · '+delta(row.fact,row.plan)"
                        @click="rankByCategory ? select(unit,row.name) : select(row.name,category)">
                        <span><b>{{ row.name }}</b><small>Факт {{ count(row.fact) }} / План {{ count(row.plan) }}</small></span>
                        <span class="ssz-track"><i :style="{width:Math.min(100,(ratio(row) ?? 0)*100)+'%', background:ratioColor(row.fact,row.plan)}"/></span>
                        <strong :style="{color:ratioColor(row.fact,row.plan)}">{{ percent(row.fact,row.plan) }}<small>{{ delta(row.fact,row.plan) }}</small></strong>
                    </button></div><p v-else class="empty-selection">Нет данных</p>
            </section>
        </div>
        <section class="v31-panel"><header class="v31-panelhead"><h2>Матрица выполнения ССЗ</h2><SszGrouping :category="matrixByCategory" @change="matrixByCategory=$event"/></header>
            <div class="ssz-actions ssz-deviations"><button :aria-pressed="onlyBad" @click="onlyBad=!onlyBad">Только с отклонением</button></div>
            <SszMatrix :groups="matrixByCategory ? categoryGroups : unitGroups" :category="matrixByCategory" :only-bad="onlyBad"
                @shop="dialog.openGroup('shop',$event,onlyBad)" @cell="dialog.openCell($event)"/>
        </section>
        <h2 class="ssz-primary">Первичные строки ССЗ</h2>
        <section class="v31-panel"><header class="v31-panelhead"><div><h2>Данные исходной выборки</h2><p>Исходное написание подразделений сохранено</p></div>
            <button v-if="source" class="source-link" @click="sourceDialog.showModal()">Источник</button></header>
            <SszRegister :rows="ssz.records" :unit-names="unitNames" @select="evidence.detail($event)"/>
        </section>
        <dialog v-if="source" ref="sourceDialog" class="attendance-dialog" aria-labelledby="ssz-source-heading" @click.self="sourceDialog.close()">
            <header class="v31-modalhead"><h2 id="ssz-source-heading">Источник · Сменно-суточное задание</h2><form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
            <div class="v31-modalbody"><h3>Файлы архива</h3><ul><li v-for="file in source.files" :key="file">{{ file }}</li></ul>
                <p>Отчётных дат: {{ count(source.days) }} · {{ dateLabel(source.from) }} — {{ dateLabel(source.to) }}</p>
            </div>
        </dialog>
        <SszEvidence ref="evidence" v-bind="{recordUrl,overviewUrl,unitNames}"/><SszMatrixDialog ref="dialog" :cells="cells"/>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style src="../../../css/ssz-dashboard.css"></style>
