<script setup>
import { computed, ref } from 'vue';
import Panel from './AttendancePanel.vue';
import { dateLabel } from './attendanceNumbers.js';
const props=defineProps({ data:Object });
const stages=[['plan','План октября'],['before','В производстве'],['assembly','На сборке'],['warehouse','СГП']];
const rows=computed(() => props.data.models.flatMap(m => [
    ...m.assembly.map(serial=>({serial,model:m.model,stage:'assembly',date:props.data.snapshot})),
    ...props.data.warehouse.filter(w=>w.model===m.model).flatMap(w=>w.serials.map(serial=>({serial,model:m.model,stage:'warehouse',date:w.date,document:w.document}))),
    ...Array.from({length:m.before},()=>({serial:null,model:m.model,stage:'before'})),
]));
const stageName = key => stages.find(([k])=>k===key)?.[1];
const amount = key => key==='plan' ? props.data.models.reduce((n,m)=>n+m.plan,0) : rows.value.filter(r=>r.stage===key).length;
const modal=ref(null), stage=ref(''), model=ref(''), item=ref(null);
const warehouseDocument=ref(null);
function open(key='',m='',r=null) {
    stage.value=key;model.value=m;item.value=r;warehouseDocument.value=null;
    if (!modal.value.open) modal.value.showModal();
}
function openDocument(number) {
    warehouseDocument.value=props.data.warehouse.find(entry=>entry.document===number);
}
const selected=computed(()=>rows.value.filter(r=>(!model.value || r.model===model.value) && (!stage.value || stage.value==='plan' || r.stage===stage.value)));
const models=computed(()=>props.data.models.filter(m=>!model.value || m.model===model.value));
const title=computed(()=>{
    if (warehouseDocument.value) return 'Передача на СГП · документ № '+warehouseDocument.value.document;
    if (item.value) return item.value.serial || item.value.model;
    return [model.value,stageName(stage.value) || 'Детализация вентиляторов'].filter(Boolean).join(' · ');
});
const glyph=s=>({before:'●',assembly:'◐',warehouse:'✓'})[s];
</script>
<template>
    <Panel title="Вентиляторы · цех 18 · октябрь 2026" :subtitle="'Срез на '+dateLabel(data.snapshot)">
        <div class="pipeline"><button v-for="[k,label] in stages" :key="k" @click="open(k)"><small>{{ label }}</small><b>{{ amount(k) }}</b></button></div>
        <div class="v31-table fan-table"><table><thead><tr><th>Изделие / индивидуальный номер</th><th v-for="[k,label] in stages.slice(1)" :key="k">{{ label }}</th><th>Реализация</th><th>Последнее состояние</th></tr></thead>
            <tbody><tr v-for="r in rows" :key="r.serial || r.model"><th><button class="source-link" @click="open('',r.model,r)">{{ r.serial || '—' }}</button><small>{{ r.model }}</small></th>
                <td v-for="[k,label] in stages.slice(1)" :key="k"><button v-if="k===r.stage" class="mark" :aria-label="label+' · '+r.model" @click="open(k,r.model,r)">{{ glyph(k) }}</button><span v-else>—</span></td><td>—</td><td>{{ stageName(r.stage) }} {{ r.date ? '· '+dateLabel(r.date) : '' }}</td>
            </tr></tbody></table></div>
        <p class="note">Известны номера {{ rows.filter(r=>r.serial).length }} изделий октябрьского плана. Для {{ amount('before') }} изделий в производстве номера в источнике отсутствуют.</p>
        <h3>План-календарь октября</h3>
        <svg viewBox="0 0 760 217" class="calendar" aria-label="План-календарь октября 2026">
            <g v-for="day in [1,5,9,15,20,23,27,31]" :key="day"><line :x1="150+(day-1)*19" :x2="150+(day-1)*19" y1="18" y2="175" stroke="var(--line)"/><text :x="150+(day-1)*19" y="200">{{ day }}.10</text></g>
            <g v-for="(m,i) in data.models" :key="m.model" :transform="'translate(0,'+(40+i*58)+')'"><text x="78" y="5">{{ m.model }}</text><line x1="150" x2="720" stroke="var(--line)" stroke-width="3"/>
                <g v-for="[date,q] in m.dates" :key="date" role="button" tabindex="0" :aria-label="m.model+' · '+dateLabel(date)+' · '+q" :data-tip="dateLabel(date)+' · план '+q" @click="open('plan',m.model)" @keydown.enter="open('plan',m.model)" @keydown.space.prevent="open('plan',m.model)"><circle :cx="150+(Number(date.slice(-2))-1)*19" :r="10+q*.8" fill="var(--blue)"/><text :x="150+(Number(date.slice(-2))-1)*19" y="4" class="quantity">{{ q }}</text></g>
            </g>
        </svg>
        <div class="sale"><div><b>Последняя реализация · 1</b><p>✓ Выполнено позже планового периода</p></div><span>{{ dateLabel(data.sale.date) }} · {{ data.sale.serial }} · из плана сентября</span>
            <button class="source-link" @click="open('sale','',data.sale)">Документ и реквизиты →</button></div>
        <button class="source-link more" @click="open()">Полная детализация вентиляторов →</button>
    </Panel>
    <dialog ref="modal" class="attendance-dialog" aria-labelledby="fan-title" @click.self="modal.close()">
        <header class="v31-modalhead"><h2 id="fan-title">{{ title }}</h2><form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
        <div class="v31-modalbody">
            <template v-if="warehouseDocument">
                <p>{{ dateLabel(warehouseDocument.date) }} · {{ warehouseDocument.model }} · изделий {{ warehouseDocument.serials.length }}</p>
                <h3>Индивидуальные номера</h3>
                <ul><li v-for="serial in warehouseDocument.serials" :key="serial"><button class="source-link" @click="open('warehouse',warehouseDocument.model,rows.find(r=>r.serial===serial))">{{ serial }}</button></li></ul>
                <button class="source-link" @click="warehouseDocument=null">← Назад</button>
            </template>
            <template v-else-if="item"><p><b>{{ item.model }}</b> · {{ item.serial || 'Индивидуальный номер отсутствует' }}</p>
                <p>{{ stage==='sale' ? 'Реализация изделия плана сентября' : stageName(item.stage) }} {{ item.date ? '· '+dateLabel(item.date) : '' }}</p>
                <button v-if="item.stage==='warehouse'" class="source-link" @click="openDocument(item.document)">Документ № {{ item.document }}</button>
                <p v-else-if="item.document">Документ № {{ item.document }}</p><p v-if="stage==='sale'">{{ item.customer }} · договор {{ item.contract }} от {{ dateLabel(item.contractDate) }} · спецификация {{ item.spec }}</p>
                <button class="source-link" @click="open()">← К детализации</button>
            </template>
            <template v-else>
                <div v-if="!stage || stage==='plan'" class="v31-table"><table><thead><tr><th>Модель</th><th>План октября</th><th>Плановые даты</th></tr></thead><tbody>
                    <tr v-for="m in models" :key="m.model"><th>{{ m.model }}</th><td>{{ m.plan }}</td><td>{{ m.dates.map(([d,q])=>dateLabel(d)+' · '+q).join(', ') }}</td></tr>
                </tbody></table></div>
                <div v-if="stage!=='plan'" class="v31-table"><table><thead><tr><th>Модель</th><th>Номер</th><th>Состояние</th><th>Документ</th></tr></thead><tbody>
                    <tr v-for="r in selected" :key="r.serial || r.model"><td>{{ r.model }}</td><td><button class="source-link" @click="open(stage,r.model,r)">{{ r.serial || 'Номер отсутствует' }}</button></td><td>{{ stageName(r.stage) }}</td><td><button v-if="r.document" class="source-link" @click="openDocument(r.document)">{{ r.document }} от {{ dateLabel(r.date) }}</button><span v-else>—</span></td></tr>
                </tbody></table></div>
            </template>
        </div>
    </dialog>
</template>
<style scoped>
.pipeline {display:grid;grid-template-columns:repeat(4,1fr);gap:10px;padding:18px}.pipeline button{text-align:left;border-top:3px solid var(--blue);padding:14px}.pipeline b,.fan-table small{display:block}.pipeline b{font-size:28px}.fan-table{max-height:340px;overflow:auto}.fan-table th small,.note,.sale span{color:var(--muted)}.fan-table td{text-align:center}.mark{color:var(--green);font-size:18px}.note,h3,.sale,.more{margin:16px 20px}.calendar{display:block;width:100%;max-height:240px}.calendar text{font:13px system-ui;text-anchor:middle;fill:var(--ink)}.calendar .quantity{fill:var(--panel)}.calendar [role=button]{cursor:pointer}.sale{padding:14px;background:var(--panel-soft);border-radius:9px;display:flex;align-items:center;gap:16px;flex-wrap:wrap}.sale button{margin-left:auto}@media(max-width:700px){.pipeline{grid-template-columns:1fr 1fr}}
</style>
