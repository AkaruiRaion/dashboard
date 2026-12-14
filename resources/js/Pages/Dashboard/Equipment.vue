<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import Panel from '../../Components/Dashboard/AttendancePanel.vue';
import Chart from '../../Components/Dashboard/EquipmentChart.vue';
import Heatmap from '../../Components/Dashboard/EquipmentHeatmap.vue';
import EquipmentTable from '../../Components/Dashboard/EquipmentTable.vue';
import { count, dateLabel, percent } from '../../Components/Dashboard/attendanceNumbers.js';
import { monthly, monthName, periodLabel, summary, unitOrder } from '../../Components/Dashboard/equipmentNumbers.js';

const props=defineProps({equipment:Object,equipmentUrl:String,refreshToken:String});
const unit=ref(''), month=ref('all'), exclude=ref(true);
const months=computed(()=>monthly(props.equipment.rows,props.equipment.year));
const partial=computed(()=>months.value.at(-1)?.cutoff ? months.value.at(-1) : null);
const periodRows=computed(()=>props.equipment.rows.filter(r=>!exclude.value || r.month!==partial.value?.month));
const unitLabels=computed(()=>new Map(periodRows.value.map(r=>[r.unit,r.unit_label])));
const units=computed(()=>[...unitLabels.value.keys()].sort(unitOrder));
const unitRows=computed(()=>periodRows.value.filter(r=>!unit.value || r.unit===unit.value));
const chartMonths=computed(()=>monthly(unitRows.value,props.equipment.year));
const visibleMonths=computed(()=>months.value.filter(m=>!exclude.value || m.month!==partial.value?.month));
const rows=computed(()=>unitRows.value.filter(r=>month.value==='all'||r.month===month.value));
const totals=computed(()=>summary(rows.value));
function groups(data) {
    const result=new Map();
    for(const row of data){
        if(!result.has(row.unit))result.set(row.unit,[]);
        result.get(row.unit).push(row);
    }
    return [...result].map(([unit,entries])=>({unit,label:entries[0].unit_label,rows:entries,...summary(entries)})).sort((a,b)=>unitOrder(a.unit,b.unit));
}
const periodGroups=computed(()=>groups(unitRows.value));
const selectedGroups=computed(()=>groups(rows.value));
const ranked=computed(()=>[...selectedGroups.value].sort((a,b)=>b.unplanned-a.unplanned));
const monthRange=items=>{
    if(!items.length)return '';
    const first=monthName(items[0].month).toLowerCase(),last=monthName(items.at(-1).month).toLowerCase();
    return first===last?first:first+'–'+last;
};
const factRange=computed(()=>monthRange(chartMonths.value.filter(m=>m.fact!=null)));
const periodText=computed(()=>periodLabel(chartMonths.value,props.equipment.year));
const lastComplete=computed(()=>chartMonths.value.filter(m=>m.complete && !m.cutoff && m.plan>0).at(-1));
const planNote=computed(()=>lastComplete.value ? 'План ППР за '+monthName(lastComplete.value.month).toLowerCase()+' выполнен на '+percent(lastComplete.value.fact,lastComplete.value.plan)+'.' : '');
const coverage=computed(()=>month.value==='all' && totals.value.fact!=null && !totals.value.complete
    ? 'Выполнение — известный факт за '+factRange.value+', делённый на план за '+monthRange(chartMonths.value)+'.' : '');
function selectCell(shop, selectedMonth){unit.value=shop; month.value=selectedMonth}
watch(visibleMonths,list=>{if(month.value!=='all' && !list.some(m=>m.month===month.value))month.value='all'});
watch(units,list=>{if(!list.includes(unit.value))unit.value=''});
const dialog=ref(null),history=ref([]);
const active=computed(()=>history.value.at(-1));
function show(kind,data=null){
    history.value.push({kind,data});
    if(!dialog.value.open)dialog.value.showModal();
}
function back(){if(history.value.length>1)history.value.pop();else dialog.value.close()}
function openGroup(group){if(month.value==='all')show('unit',group.unit);else show('record',group.rows[0])}
const series=computed(()=>unitRows.value.filter(r=>r.unit===active.value?.data).map(r=>({...r,label:monthName(r.month)+(r.snapshot?' · по '+dateLabel(r.snapshot).slice(0,5):'')})));
watch(()=>[props.refreshToken,props.equipment.year],()=>dialog.value?.close());
</script>
<template>
<DashboardLayout><div class="attendance equipment">
    <h1>Оборудование · ППР и внеплановые ремонты</h1>
    <p class="eq-sub">Подразделения ({{ new Set(equipment.rows.map(r=>r.unit)).size }}) · данные за {{ equipment.year }} год</p>
    <div class="v31-filters">
        <label>Год<select :value="equipment.year" :disabled="!equipment.years.length" @change="router.get(equipmentUrl, { year: $event.target.value })">
            <option v-if="!equipment.years.includes(equipment.year)" :value="equipment.year" disabled>{{ equipment.year }}</option>
            <option v-for="year in equipment.years" :key="year" :value="year">{{ year }}</option>
        </select></label>
        <label>Месяц<select v-model="month"><option value="all">Все доступные месяцы</option><option v-for="m in visibleMonths" :key="m.month" :value="m.month">{{ monthName(m.month) }}{{ m.cutoff?' · по '+dateLabel(m.cutoff).slice(0,5):'' }}</option></select></label>
        <label>Подразделение<select v-model="unit"><option value="">Все</option><option v-for="u in units" :key="u" :value="u">{{ unitLabels.get(u) }}</option></select></label>
    </div>
    <div v-if="partial" class="eq-toggle"><span>{{ monthName(partial.month) }} {{ exclude?'исключён':'по '+dateLabel(partial.cutoff)+' · неполный месяц' }}</span>
        <label><input type="checkbox" v-model="exclude"> Исключить {{ monthName(partial.month).toLowerCase() }}</label></div>
    <div class="eq-stats"><div><span>{{ unit?'Парк · '+unitLabels.get(unit):'Парк оборудования' }}</span><b>{{ count(totals.park) }}</b></div>
        <div><span>План ППР · {{ month==='all'?monthRange(chartMonths):monthName(month) }}</span><b>{{ count(totals.plan) }}</b></div>
        <div><span>Факт ППР{{ month==='all' && factRange?' · '+factRange:'' }}</span><b>{{ totals.fact==null?'Не представлен':count(totals.fact) }}</b></div>
        <div><span>Внеплановый ремонт</span><b>{{ count(totals.unplanned) }}</b></div></div>
    <p v-if="!rows.length" class="empty-selection">За выбранный период данные не представлены.</p>
    <template v-if="chartMonths.length">
    <div class="eq-grid"><Panel title="ППР · план / факт" :subtitle="planNote"><Chart kind="ppr" :months="chartMonths" @month="month=$event"/></Panel>
        <Panel title="Внеплановый ремонт по месяцам" :subtitle="periodText"><Chart kind="unplanned" :months="chartMonths" @month="month=$event"/></Panel></div>
    <div class="eq-mix"><Panel title="План ППР и внеплановый ремонт · по месяцам" subtitle="Доля внеплановых = внеплановые / (план ППР + внеплановые)."><Chart kind="mix" :months="chartMonths" @month="month=$event"/></Panel></div>
    <div class="eq-grid eq-lower"><Panel title="Где и когда значения были выше?" subtitle="Σ — внеплановые ремонты за период."><div><Heatmap :groups="periodGroups" :months="chartMonths" @cell="selectCell"/></div></Panel>
        <Panel title="Внеплановый ремонт по подразделениям" :subtitle="month==='all'?'Сумма доступных месяцев':'Выбранный месяц'">
            <div class="eq-rank"><button v-for="g in ranked" :key="g.unit" @click="show('unit',g.unit)"><span>{{ g.label }}</span><i><em :style="{width:g.unplanned/Math.max(1,ranked[0].unplanned)*100+'%'}"/></i><b>{{ count(g.unplanned) }}</b></button></div>
        </Panel></div>
    <section class="v31-panel eq-register"><header class="v31-panelhead"><div><h2>{{ month==='all'?'Свод по подразделениям · доступный период':'Первичные строки оборудования' }}</h2><p v-if="coverage">{{ coverage }}</p></div></header>
        <EquipmentTable :rows="selectedGroups" @select="openGroup"/></section>
    </template>
    <dialog ref="dialog" class="attendance-dialog" aria-labelledby="eq-dialog-title" @close="history=[]" @click.self="dialog.close()">
        <template v-if="active"><header class="v31-modalhead"><h2 id="eq-dialog-title">{{ active.kind==='unit'?'Оборудование · '+series[0]?.unit_label:'Оборудование · '+active.data.archive_label+' · '+monthName(active.data.month) }}</h2><button aria-label="Закрыть" @click="dialog.close()">×</button></header>
        <div class="v31-modalbody"><button v-if="history.length>1" class="source-link" @click="back">← Назад</button>
            <template v-if="active.kind==='unit'"><p>{{ periodText }}</p><EquipmentTable series :rows="series" @select="show('record',$event)"/></template>
            <dl v-else class="eq-details"><template v-for="[label,value] in [['Месяц',monthName(active.data.month)],['Парк',count(active.data.park)],['План ППР',count(active.data.plan)],['Факт ППР',active.data.fact==null?'Не представлен':count(active.data.fact)],['Выполнение',percent(active.data.fact,active.data.plan)],['Внеплановый ремонт',count(active.data.unplanned)],['Дата среза',dateLabel(active.data.snapshot)]]" :key="label"><dt>{{ label }}</dt><dd>{{ value }}</dd></template>
            </dl>
        </div></template>
    </dialog>
</div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
<style src="../../../css/equipment-dashboard.css"></style>
