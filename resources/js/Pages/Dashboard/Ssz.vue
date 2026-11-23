<script setup>
import { computed,ref,watch } from 'vue';
import { router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import Filters from '../../Components/Dashboard/AttendanceFilters.vue';
import Panel from '../../Components/Dashboard/AttendancePanel.vue';
import Ring from '../../Components/Dashboard/AttendanceRing.vue';
import SszTrend from '../../Components/Dashboard/SszTrend.vue';
import SszEvidence from '../../Components/Dashboard/SszEvidence.vue';
import SszRegister from '../../Components/Dashboard/SszRegister.vue';
import SszFans from '../../Components/Dashboard/SszFans.vue';
import { count,dateLabel,heat,percent,ratioColor } from '../../Components/Dashboard/attendanceNumbers.js';
const props=defineProps({ ssz:Object, fans:Object, unit:String, category:String, unitNames:[Object,Array], categories:Array, from:String,to:String,today:String,period:String,sszUrl:String,overviewUrl:String,recordUrl:String,errors:Object, qualityUrl:String, qualityCount:Number });
const qualityLink = computed(() => {
    if (!props.qualityUrl) return null;
    const query = new URLSearchParams({ period:props.period });
    if (props.period === 'custom') { query.set('from',props.from); query.set('to',props.to); }
    if (props.unit) query.set('unit',props.unit);
    return props.qualityUrl + '?' + query.toString();
});
const evidence=ref(null);
const selection=computed(()=>({unit:props.unit || undefined,category:props.category || undefined}));
const options=computed(()=>Object.keys(props.unitNames).sort((a,b)=>a.localeCompare(b,'ru',{numeric:true})));
const ranked=computed(()=>[...props.ssz.units].sort((a,b)=>ratio(a)-ratio(b)));
const cellMap=computed(()=>new Map(props.ssz.cells.map(r=>[r.date+'|'+r.unit,r])));
const matrixUnits=computed(()=>props.ssz.units.map(r=>r.unit).sort((a,b)=>a.localeCompare(b,'ru',{numeric:true})));
const ratio=r=>r.plan > 0 && r.fact != null ? r.fact/r.plan : Infinity;
function select(unit,category) {
    const query={period:props.period,unit:unit || undefined,category:category || undefined};
    if(props.period==='custom') Object.assign(query,{from:props.from,to:props.to});
    router.get(props.sszUrl,query,{preserveState:true,preserveScroll:true});
}
function showPeriod(b) {
    evidence.value.list(dateLabel(b.from)+(b.from===b.to ? '' : ' — '+dateLabel(b.to)),props.ssz.records.filter(r=>r.date>=b.from && r.date<=b.to));
}
function showUnit(unit,date=null) {
    evidence.value.list(unit+(date ? ' · '+dateLabel(date) : ''),props.ssz.records.filter(r=>r.unit===unit && (!date || r.date===date)));
}
function tip(r) { return r.conflict ? 'Разные значения в первичных строках' : 'План '+count(r.plan)+' · факт '+count(r.fact)+' · '+percent(r.fact,r.plan); }
watch(()=>[props.from,props.to,props.unit,props.category],()=>evidence.value?.close());
</script>
<template>
    <DashboardLayout><div class="attendance ssz">
        <h1>Сменно-суточное задание</h1>
        <Filters :url="sszUrl" v-bind="{period,today,from,to,selection}">
            <template #filters>
                <label>Цех / подразделение<select :value="unit || ''" @change="select($event.target.value,category)"><option value="">Все</option><option v-for="u in options" :key="u" :value="u" :title="unitNames[u]">{{ u }}</option></select></label>
                <label>Категория ССЗ<select :value="category || ''" @change="select(unit,$event.target.value)"><option value="">Итог по составу формы</option><option v-for="c in categories" :key="c">{{ c }}</option></select></label>
                <button @click="select(null,null)">Сбросить отбор</button>
            </template>
        </Filters>
        <p v-for="error in errors" :key="error" role="alert">{{ error }}</p>
        <a class="source-link" :href="overviewUrl">← Общий обзор</a>
        <div class="production-summary" :class="{ 'with-quality': qualityLink }">
        <Panel title="Выполнение ССЗ"><div class="ssz-kpi"><Ring :actual="ssz.totals.fact" :plan="ssz.totals.plan"/><div>
            <b>План {{ count(ssz.totals.plan) }}</b><b>Факт {{ count(ssz.totals.fact) }}</b><p>{{ unit || 'Все представленные цеха' }}</p>
            <p v-if="from">{{ dateLabel(from) }} — {{ dateLabel(to) }}</p>
            <p v-if="ssz.totals.invalid">Неполные или противоречивые данные · {{ ssz.totals.invalid }}</p>
            <p v-else-if="!ssz.totals.represented">Данные за период не представлены</p>
        </div></div></Panel>
        <a v-if="qualityLink" class="section-card quality-summary" :href="qualityLink">
            <header><h2>Качество</h2><span aria-hidden="true">↗</span></header>
            <b>{{ count(qualityCount) }}</b><p>Записей по актам за период</p>
        </a>
        </div>
        <div class="balanced">
            <Panel title="План и факт по времени" subtitle="Дневные / агрегированные значения выбранного периода"><SszTrend :days="ssz.days" v-bind="{from,to,period}" @select="showPeriod"/></Panel>
            <Panel title="Выполнение по цехам" subtitle="Отношение факта к плану"><div v-if="ranked.length" class="ranking">
                <button v-for="r in ranked" :key="r.unit" :data-tip="tip(r)" @click="showUnit(r.unit)">
                    <span><b>{{ r.unit }}</b><small>{{ count(r.fact) }} / {{ count(r.plan) }}</small></span>
                    <span class="track"><i :style="{width:(Number.isFinite(ratio(r)) ? Math.min(100,ratio(r)*100) : 0)+'%',background:ratioColor(r.fact,r.plan)}"/></span>
                    <strong :style="{color:ratioColor(r.fact,r.plan)}">{{ percent(r.fact,r.plan) }}</strong>
                </button></div><p v-else class="empty-selection">Нет данных</p>
            </Panel>
        </div>
        <Panel title="Матрица выполнения ССЗ"><div v-if="ssz.days.length" class="v31-table ssz-heat" role="region" tabindex="0" aria-label="Матрица выполнения ССЗ">
            <table><thead><tr><th>Цех</th><th v-for="d in ssz.days" :key="d.date">{{ dateLabel(d.date) }}</th></tr></thead><tbody><tr v-for="u in matrixUnits" :key="u">
                <th :title="unitNames[u]">{{ u }}</th><td v-for="d in ssz.days" :key="d.date">
                    <template v-for="cell in [cellMap.get(d.date+'|'+u)]" :key="d.date">
                        <button v-if="cell" :data-tip="tip(cell)" :aria-label="u+' · '+dateLabel(d.date)+' · '+tip(cell)" :style="{background:heat(cell.fact,cell.plan)}" @click="showUnit(u,d.date)">{{ cell.conflict ? '≠' : percent(cell.fact,cell.plan) }}</button>
                        <span v-else>—</span>
                    </template>
                </td>
            </tr></tbody></table>
        </div><p v-else class="empty-selection">Нет данных ССЗ за период</p>
            <div class="heat-legend"><span>100% · факт равен плану</span><span>Менее 100%</span><span>Более 100%</span><span>— нет расчёта</span></div>
        </Panel>
        <SszFans v-if="fans" :data="fans"/>
        <h2 class="primary-heading">Первичные строки ССЗ</h2>
        <details v-if="ssz.summaries.length" class="check"><summary>Сверка со строками «Итого» источника</summary><div class="v31-table"><table><thead><tr><th>Дата</th><th>Состав</th><th>План из источника</th><th>Факт из источника</th></tr></thead><tbody>
            <tr v-for="r in ssz.summaries" :key="r.id"><td><button class="source-link" @click="evidence.detail(r)">{{ dateLabel(r.date) }}</button></td><td>{{ category || 'Итог по составу формы' }}</td><td>{{ count(r.plan) }}</td><td>{{ count(r.fact) }}</td></tr>
        </tbody></table></div></details>
        <Panel title="Данные исходной выборки" subtitle="Опубликованные дневные отчёты и архив суточных листов ССЗ"><SszRegister :rows="ssz.records" :unit-names="unitNames" @select="evidence.detail($event)"/></Panel>
        <SszEvidence ref="evidence" v-bind="{recordUrl,overviewUrl,unitNames}"/>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.production-summary {display:grid;gap:16px;margin-top:18px;}
.production-summary.with-quality {grid-template-columns:minmax(0,2fr) minmax(200px,1fr);}
.quality-summary {border-top-color:#8c6db8;}
.quality-summary>b {font-size:36px;}
@media(max-width:800px){.production-summary.with-quality{grid-template-columns:1fr;}}
.ssz{min-width:0}.ssz>.v31-panel,.balanced,.primary-heading,.check{margin-top:18px}.ssz-kpi{display:flex;align-items:center;gap:28px;padding:16px 24px}.ssz-kpi b{display:block;font-size:20px}.ssz-kpi p,.ranking small{color:var(--muted)}.balanced{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.ranking{padding:12px;max-height:330px;overflow:auto}.ranking button{width:100%;display:grid;grid-template-columns:minmax(75px,1fr) 1.4fr 75px;align-items:center;text-align:left;gap:8px;background:transparent;border:0;border-bottom:1px solid var(--line)}.ranking small,.track i{display:block}.track{background:var(--track);border-radius:15px;height:8px}.track i{height:100%;border-radius:inherit}.ranking strong{text-align:right}.ssz-heat{max-height:465px;overflow:auto}.ssz-heat thead{position:sticky;top:0;z-index:2;background:var(--panel)}.ssz-heat th:first-child{position:sticky;left:0;background:var(--panel);min-width:100px;z-index:1}.ssz-heat td{text-align:center;padding:3px}.ssz-heat button{width:100%;min-width:72px;border:0;color:var(--ink)}.heat-legend{display:flex;gap:14px;flex-wrap:wrap;padding:12px 18px;color:var(--muted)}.heat-legend span:nth-child(1){color:var(--ssz-green)}.heat-legend span:nth-child(2){color:var(--ssz-amber)}.heat-legend span:nth-child(3){color:var(--ssz-teal)}.check{padding:12px 16px;background:var(--panel);border:1px solid var(--line);border-radius:8px}.check summary{cursor:pointer}.check .v31-table{max-height:315px;overflow:auto}@media(max-width:850px){.balanced{grid-template-columns:1fr}}
</style>
