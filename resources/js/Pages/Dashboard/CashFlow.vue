<script setup>
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import Layout from '../../Components/Dashboard/DashboardLayout.vue';
import Panel from '../../Components/Dashboard/AttendancePanel.vue';
import Chart from '../../Components/Dashboard/CashFlowChart.vue';
import Legend from '../../Components/Dashboard/CashFlowLegend.vue';
import { colors, axis, full, money, exact, monthNames } from '../../Components/Dashboard/cashFlowNumbers.js';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';
const props=defineProps({cashFlow:Object,cashFlowUrl:String,financeUrl:String,downloadUrl:String});
const page=usePage();
const query=computed(()=>new URL(page.url,'http://localhost').searchParams);
const view=computed(()=>query.value.get('view') || 'overview');
const flow=computed(()=>query.value.get('flow')==='outflow'?'outflow':'inflow');
const flowName=computed(()=>flow.value==='outflow'?'Расход':'Приход');
const months=computed(()=>props.cashFlow.months);
const bankMonths=computed(()=>months.value.filter(m=>m.balance!=null));
const lastBank=computed(()=>bankMonths.value.at(-1));
const month=computed(()=>Number(query.value.get('month')??(view.value==='banks'?lastBank.value?.index:1)));
const balance=computed(()=>bankMonths.value.find(m=>m.index===month.value));
const bankNames=computed(()=>[...new Set(months.value.flatMap(m=>Object.keys(m.banks)))]);
const bankRows=computed(()=>Object.entries(balance.value?.banks??{}).sort((a,b)=>b[1]-a[1]));
const root=computed(()=>flow.value==='outflow'?274:66);
const path=computed(()=>{
    const ids=[], wanted=(query.value.get('path')??'').split('.').filter(Boolean).map(Number);
    let id=root.value;
    for(const next of wanted) {
        if(!props.cashFlow.articles[id]?.children[month.value-1]?.includes(next) || ids.includes(next)) break;
        ids.push(next); id=next;
    }
    return ids;
});
const article=computed(()=>props.cashFlow.articles[path.value.at(-1)??root.value]);
const total=computed(()=>article.value?.values[month.value-1]);
const selected=computed(()=>months.value.find(m=>m.index===month.value));
const headline=computed(()=>view.value==='overview'?lastBank.value:balance.value);
const summary=computed(()=>selected.value?.[flow.value]);
const metrics=computed(()=>selected.value?.metrics?.[flow.value]);
function hasData(id) {
    const row=props.cashFlow.articles[id], index=month.value-1;
    return row.values[index]!=null || row.plans?.[index]!=null || row.children[index]?.some(hasData);
}
const entries=computed(()=>(article.value?.children[month.value-1]??[]).filter(hasData).map(id=>{
    const row=props.cashFlow.articles[id], index=month.value-1;
    return {id,label:row.label,value:row.values[index],plan:row.plans?.[index]};
}).sort((a,b)=>b.value-a.value));
const range=computed(()=>axis(entries.value.map(r=>r.value)));
function barStyle(value) {
    const {min,max}=range.value, span=max-min;
    return {'--cash-h':Math.abs(value??0)/span*100+'%','--cash-bottom':(Math.min(0,value)-min)/span*100+'%', '--cash-color':flow.value==='outflow'?'var(--cash-out)':'var(--cash-in)'};
}
function url(params={}) {
    return props.cashFlowUrl+'?'+new URLSearchParams({year:props.cashFlow.year,...params});
}
const bankUrl=i=>url({view:'banks',month:i??lastBank.value?.index??0});
const detailUrl=(i,direction,trail=[])=>url({view:'detail',month:i,flow:direction,...(trail.length?{path:trail.join('.')}: {})});
const backHref = computed(() => {
    if (view.value === 'overview') return props.financeUrl;
    return path.value.length ? detailUrl(month.value, flow.value, path.value.slice(0, -1)) : url();
});
</script>
<template>
    <Layout :back-href="backHref"><div class="attendance cash-page">
        <header class="cash-heading"><h1>Движение денежных средств</h1><div v-if="headline" class="cash319-headline"><small>Остаток на {{ dateLabel(headline.date) }}</small><strong :data-tip="full(headline.balance)">{{ money(headline.balance) }}</strong></div></header>
        <div class="cash318-actions">
            <Link v-if="view!=='overview'" :href="url()">ДДС и остатки</Link>
            <Link v-if="path.length" :href="detailUrl(month,flow)">{{ monthNames[month] }} · {{ flowName }}</Link>
            <Link v-for="(id,i) in path.slice(0,-1)" :key="id" :href="detailUrl(month,flow,path.slice(0,i+1))">{{ cashFlow.articles[id].label }}</Link>
            <label v-if="cashFlow.years.length>1">Год <select :value="cashFlow.year" @change="router.get(cashFlowUrl,{year:$event.target.value})"><option v-for="y in cashFlow.years">{{ y }}</option></select></label>
        </div>
        <div v-if="downloadUrl" class="cash318-actions"><a :href="downloadUrl">Скачать таблицу</a></div>
        <Panel v-if="view==='banks'" title="Распределение денежных средств по банкам" subtitle="Подписи над линиями — общие остатки"><div class="cash-body">
            <Chart :months="months" banks :selected="balance?.index" @bank="router.visit(bankUrl($event),{preserveScroll:true})"/>
            <div class="cash318-actions"><Link v-for="m in bankMonths" :key="m.date" :class="{selected:m.index===balance?.index}" :href="bankUrl(m.index)" preserve-scroll>{{ dateLabel(m.date).slice(0,5) }}</Link></div>
            <template v-if="balance"><h3>На {{ dateLabel(balance.date) }} · {{ money(balance.balance) }}</h3>
            <table><thead><tr><th>Банк / УФК</th><th>Остаток, тыс. руб.</th><th>Доля</th></tr></thead><tbody><tr v-for="[name,value] in bankRows" :key="name"><td><span class="cash318-key"><i :style="{background:colors[bankNames.indexOf(name)%colors.length]}"/>{{ name }}</span></td><td>{{ exact.format(value) }}</td><td>{{ balance.balance?(value/balance.balance*100).toLocaleString('ru-RU',{maximumFractionDigits:2})+'%':'—' }}</td></tr></tbody></table></template><p v-else>Нет остатков</p>
        </div></Panel>
        <Panel v-else-if="view==='detail'" :title="path.length?article.label:flowName+' ДС по статьям · '+monthNames[month]"><div class="cash-body">
            <div class="cash318-actions"><label>Месяц <select :value="month" @change="router.visit(detailUrl($event.target.value,flow))"><option v-for="(name,i) in monthNames.slice(1)" :value="i+1">{{ name }}</option></select></label>
            <Link v-for="[key,name] in [['inflow','Приход'],['outflow','Расход']]" :class="{selected:flow===key}" :href="detailUrl(month,key)">{{ name }}</Link></div>
            <div v-if="!path.length" class="cash318-totals"><span>По своду <b>{{ full(summary) }}</b></span><span>По детализации <b>{{ full(total) }}</b></span><span v-if="summary!=null && total!=null && Math.abs(summary-total)>0.0000005">Разница <b>{{ Number(summary)>Number(total)?'+':'' }}{{ full(summary-total) }}</b></span></div>
            <p v-else>По статье <b>{{ full(total) }}</b></p>
            <template v-if="!path.length && metrics">
                <table>
                    <thead><tr><th>Период</th><th>План, тыс. руб.</th><th>Факт</th><th>Отклонение</th><th>Выполнение</th></tr></thead>
                    <tbody><tr v-for="(row,key) in metrics" :key="key">
                        <td>{{ key==='year'?'С начала года':monthNames[month] }}</td>
                        <td v-for="field in ['plan','fact','deviation']" :key="field">{{ row[field]==null?'—':exact.format(row[field]) }}</td>
                        <td>{{ row.execution==null?'—':exact.format(row.execution)+'%' }}</td>
                    </tr></tbody>
                </table>
                <div class="cash318-totals"><span>На начало года <b>{{ full(selected.opening) }}</b></span><span>На конец месяца <b>{{ full(selected.balance) }}</b></span></div>
            </template>
            <template v-if="entries.length"><div class="cash318-rank-scroll"><div class="cash318-rank" :style="{'--cash-count':entries.length,'--cash-zero':(-range.min/(range.max-range.min))*100+'%'}">
                <div v-for="r in entries" :key="r.id" class="cash318-rank-item"><div class="cash318-column"><button :style="barStyle(r.value)" :data-tip="r.label+' · '+full(r.value)" :aria-label="r.label" @click="router.visit(detailUrl(month,flow,[...path,r.id]))"><span>{{ money(r.value) }}</span></button></div><Link :href="detailUrl(month,flow,[...path,r.id])">{{ r.label }}</Link></div>
            </div></div><details><summary>Точные значения</summary><table><thead><tr><th>Статья / контрагент</th><th>План, тыс. руб.</th><th>Факт, тыс. руб.</th></tr></thead><tbody><tr v-for="r in entries" :key="r.id"><td>{{ r.label }}</td><td>{{ r.plan==null?'—':exact.format(r.plan) }}</td><td>{{ r.value==null?'—':exact.format(r.value) }}</td></tr></tbody></table></details></template>
            <table v-else><thead><tr><th>Статья</th><th>Сумма, тыс. руб.</th></tr></thead><tbody><tr><td>{{ article?.label }}</td><td>{{ total==null?'—':exact.format(total) }}</td></tr></tbody></table>
        </div></Panel>
        <Panel v-else title="ДДС и остатки по счетам"><div class="cash-body"><Legend/><Chart :months="months" @bank="router.visit(bankUrl($event))" @flow="(i,key)=>router.visit(detailUrl(i,key))"/>
            <div class="cash318-actions"><Link v-if="lastBank" :href="bankUrl()">Остатки по банкам</Link><label>Детализация за месяц <select value="" @change="router.visit(detailUrl($event.target.value,'inflow'))"><option value="" disabled>Выберите месяц</option><option v-for="m in months.filter(m=>m.index)" :key="m.index" :value="m.index">{{ monthNames[m.index] }}</option></select></label></div>
        </div></Panel>
    </div></Layout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>

