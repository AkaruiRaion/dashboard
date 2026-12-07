<script setup>
import { computed, reactive, ref, watch } from 'vue';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import EngineTerritoryMap from '../../Components/Dashboard/EngineTerritoryMap.vue';
import EngineRegistry from '../../Components/Dashboard/EngineRegistry.vue';
import EngineRanking from '../../Components/Dashboard/EngineRanking.vue';
import { markerPoint } from '../../Components/Dashboard/engineMapGeometry.js';
import '../../../css/engine-map.css';

const props = defineProps({engines:Array, engineHistoryUrl:String, engineArchiveUrl:String});
const blank = {area:'',region:'',city:'',place:'',search:''}, home = {zoom:1,x:0,y:0};
const filters = reactive({...blank}), camera = ref({...home}), trail = ref([]), layer = ref('operation');
const dialog = ref(null), details = ref(null);
const journal = ref(null);
const channels = {baseline:'Исходная запись', manual:'Ручной ввод', xlsx:'Excel'};
const detailTitle = computed(() => {
    const record = details.value?.record ?? details.value?.archivedEngine;
    if (record) return `Двигатель ${record.engine}`;
    if (details.value?.archive) return 'Архив двигателей';
    const bin = details.value?.bin;
    return bin ? `Наработка · ${format(bin.low)}–${format(bin.high)}` : 'Состав группы';
});
const areaNames = {russia:'Россия',foreign:'Другие страны',unknown:'Регион не указан'};
const levels = ['region','city','place'];
const labels = {region:'Страна / регион',city:'Город / населённый пункт',place:'Место / площадка'};
const fields = {id:'№',engine:'Двигатель',runtime:'Наработка',place:'Место',region:'Регион',city:'Город / населённый пункт',address:'Адрес / площадка',operator:'Эксплуатирующая организация'};
const display = value => value ?? '—';
const unique = values => [...new Set(values)].sort((a,b) => a.localeCompare(b,'ru'));
const areaRows = computed(() => props.engines.filter(r => !filters.area || (r.area||'unknown')===filters.area));
function matches(row,key) { return !filters[key] || display(row[key])===filters[key]; }
const options = computed(() => Object.fromEntries(levels.map((key,i) => [key,unique(areaRows.value
    .filter(r => levels.slice(0,i).every(k => matches(r,k))).map(r => display(r[key])))])));
const rows = computed(() => {
    const query = filters.search.trim().toLocaleLowerCase('ru');
    return areaRows.value.filter(r => levels.every(k => matches(r,k)) && (!query ||
        [r.engine,r.place,r.region,r.city,r.address,r.operator].join(' ').toLocaleLowerCase('ru').includes(query)));
});
const level = computed(() => filters.place?'engine':filters.city?'place':filters.region?'city':'region');
const names = {engine:'Двигатели площадки',place:'Площадки',city:'Города / населённые пункты',region:'Регионы и страны'};
const nodes = computed(() => {
    const groups = new Map();
    for (const row of rows.value) {
        const name = display(row[level.value]);
        const keys = [...levels,'engine'].slice(0,[...levels,'engine'].indexOf(level.value)+1);
        const key = JSON.stringify(keys.map(k=>row[k]));
        if (!groups.has(key)) groups.set(key,{name,key,row,level:level.value,count:0,point:markerPoint(row,level.value)});
        groups.get(key).count++;
    }
    return [...groups.values()].sort((a,b)=>a.name.localeCompare(b.name,'ru'));
});
const regions = computed(() => unique(props.engines.map(r=>r.region).filter(Boolean)));
const places = computed(() => new Set(props.engines.map(r=>r.place)).size);
const validRuntime = computed(()=>rows.value.filter(r=>r.runtime!==null));
const sum = computed(()=>rows.value.length && validRuntime.value.length===rows.value.length ? rows.value.reduce((s,r)=>s+r.runtime,0) : null);
const format = n => n==null?'—':n.toLocaleString('ru',{maximumFractionDigits:1});
function rank(runtime) {
    const groups = new Map();
    for (const r of runtime?validRuntime.value:rows.value) {
        const region = display(r.region);
        groups.set(region,(groups.get(region)??0)+(runtime?r.runtime:1));
    }
    return [...groups].filter(([region])=>runtime || region!=='—').map(([region,value])=>({region,value}))
        .sort((a,b)=>b.value-a.value || a.region.localeCompare(b.region,'ru')).slice(0,runtime?8:5);
}
const counts = computed(()=>rank(false)), totals = computed(()=>rank(true));
const bins = computed(()=>{
    if (!validRuntime.value.length) return [];
    const values = validRuntime.value.map(r=>r.runtime), min = Math.min(...values), max = Math.max(...values);
    const raw = Math.max(5000,(max-min)/7), base = raw>=10000?10000:5000;
    const step = Math.ceil(raw/base)*base, first = Math.floor(min/step)*step;
    return Array.from({length:Math.floor((max-first)/step)+1},(_,i)=>{
        const low=first+i*step, high=low+step;
        return {low,high,rows:validRuntime.value.filter(r=>r.runtime>=low && r.runtime<high).sort((a,b)=>b.runtime-a.runtime)};
    });
});
const peak = computed(()=>Math.max(1,...bins.value.map(b=>b.rows.length)));
function remember() { trail.value.push({filters:{...filters},camera:{...camera.value}}); }
function back() {
    const previous=trail.value.pop();
    if (previous) { Object.assign(filters,previous.filters); camera.value=previous.camera; }
}
function select(key,value) {
    remember();
    filters[key]=value;
    for (const k of levels.slice(levels.indexOf(key)+1)) filters[k]='';
    camera.value={...home};
    const row=areaRows.value.find(r=>levels.every(k=>matches(r,k)));
    if (value && levels.includes(key) && row) focus(row,key);
}
function focus(row,key) {
    const point=markerPoint(row,key), zoom={region:2.6,city:5,place:8}[key];
    if (point) camera.value={zoom,x:500-point[0]*zoom,y:235-point[1]*zoom};
}
function reset() { Object.assign(filters,blank); camera.value={...home}; trail.value=[]; }
function drill(node) {
    if (dialog.value?.open) dialog.value.close();
    if (node.level==='engine') return show({record:node.row});
    remember();
    for (const [i,k] of levels.entries()) filters[k]=i<=levels.indexOf(node.level)?display(node.row[k]):'';
    focus(node.row,node.level);
}
function territory(region) {
    const row=rows.value.find(r=>display(r.region)===region);
    if (row) drill({row,level:'region'});
}
function show(data) {
    journal.value = null;
    details.value = data;
    if (!dialog.value.open) dialog.value.showModal();
}
async function loadJournal(url) {
    const state = reactive({loading:true, data:null, error:false});
    journal.value = state;
    try {
        const response = await fetch(url, {headers:{Accept:'application/json'}});
        if (!response.ok) throw new Error();
        state.data = await response.json();
    } catch {
        state.error = true;
    } finally {
        state.loading = false;
    }
}
function loadHistory(id) {
    return loadJournal(props.engineHistoryUrl.replace(/\/0\/history$/, `/${id}/history`));
}
function showArchive() {
    show({archive:true});
    loadJournal(props.engineArchiveUrl);
}
function showArchivedEngine(engine) {
    show({archivedEngine:engine});
    loadHistory(engine.id);
}
watch(()=>props.engines,()=>dialog.value?.close());
</script>
<template>
<DashboardLayout><section class="engine-map">
    <h1>Карта эксплуатации и поставок</h1><p class="em-subtitle">Эксплуатационный парк и география продукции</p>
    <div class="em-tabs">
        <button v-for="(label,key) in {operation:'Эксплуатация',delivery:'В производстве / к поставке',all:'Все слои'}" :key="key" :aria-pressed="layer===key" @click="layer=key">{{ label }}</button>
        <button type="button" @click="showArchive">Архив двигателей</button>
    </div>
    <p v-if="layer!=='operation'" class="em-notice">В производстве / к поставке — данные не подключены.</p>
    <section v-if="layer==='delivery'" class="em-panel"><header><h2>Планируемые места поставки</h2><small>Данные не подключены</small></header></section>
    <template v-else>
        <div class="em-filters">
            <label>Страна / область просмотра<select :value="filters.area" @change="select('area',$event.target.value)"><option value="">Все территории</option><option v-for="(name,key) in areaNames" :key="key" :value="key">{{ name }}</option></select></label>
            <label v-for="key in levels" :key="key">{{ labels[key] }}<select :value="filters[key]" @change="select(key,$event.target.value)">
                <option value="">Все</option><option v-for="name in options[key]" :key="name" :value="name">{{ name }}</option></select></label>
            <label class="em-search">Поиск по реестру<input type="search" v-model="filters.search" placeholder="Номер, место, адрес, организация"></label><button @click="reset">Сбросить</button>
        </div>
        <div class="em-stats"><div v-for="[label,value] in [['Двигателей в реестре',engines.length],['Значений «Место»',places],['Регионов / стран',regions.length],['Двигателей в отборе',rows.length]]" :key="label"><small>{{ label }}</small><strong>{{ format(value) }}</strong></div></div>
        <nav class="em-crumb" aria-label="Территория"><button @click="reset">Россия / все территории</button><template v-for="key in levels" :key="key"><template v-if="filters[key]"> / <button @click="select(key,filters[key])">{{ filters[key] }}</button></template></template></nav>
        <div class="em-layout"><EngineTerritoryMap :nodes="nodes" :camera="camera" :can-back="!!trail.length" @camera="camera=$event" @home="reset" @back="back" @node="drill" @choose="show({nodes:$event})"/>
            <aside><EngineRanking title="Топ территорий по двигателям" subtitle="Текущий отбор" :items="counts" @region="territory"/>
                <section class="em-panel"><header><h2>{{ names[level] }}</h2></header><div class="em-list"><button v-for="node in nodes" :key="node.key" @click="drill(node)"><b>{{ node.name==='—' && level==='region'?'Регион не указан':node.name }}</b><small>{{ node.count }} →</small></button><p v-if="!nodes.length">Нет записей</p></div></section>
            </aside>
        </div>
        <h2 class="em-section-title">Наработка эксплуатационного парка</h2>
        <div class="em-stats runtime"><div v-for="[label,value] in [['Количество двигателей',rows.length],['Суммарная наработка',sum],['Средняя наработка',sum===null?null:sum/rows.length]]" :key="label"><small>{{ label }}</small><strong>{{ format(value) }}</strong></div></div>
        <div class="em-analytics"><EngineRanking title="Суммарная наработка по территориям" subtitle="Топ 8 · текущий отбор карты" :items="totals" @region="territory"/>
            <section class="em-panel"><header><h2>Распределение двигателей по наработке</h2><small>Автоматические диапазоны · текущий отбор карты</small></header>
                <div v-if="bins.length" class="em-hist"><button v-for="bin in bins" :key="bin.low" :aria-label="format(bin.low)+'–'+format(bin.high)+' · '+bin.rows.length" @click="show({bin})">
                    <span class="em-column" :style="{height:(bin.rows.length/peak*75)+'%'}"><b>{{ bin.rows.length }}</b></span><small>{{ format(bin.low) }}–{{ format(bin.high) }}</small></button>
                </div><p v-else>Нет данных в текущем отборе</p><p v-if="bins.length">X — наработка · Y — количество двигателей</p>
            </section>
        </div>
        <EngineRegistry :rows="rows" @record="show({record:$event})"/>
    </template>
    <dialog ref="dialog" class="em-dialog" aria-labelledby="engine-detail-title" @click.self="dialog.close()">
        <header><h2 id="engine-detail-title">{{ detailTitle }}</h2><form method="dialog"><button autofocus aria-label="Закрыть">×</button></form></header>
        <dl v-if="details?.record"><template v-for="(label,key) in fields" :key="key"><dt>{{ label }}</dt><dd>{{ key==='runtime'?format(details.record[key]):display(details.record[key]) }}</dd></template>
            <dt>Источник</dt><dd>{{ details.record.source_row?(details.record.import_file ? details.record.import_file+' · Карта' : 'Двигатели в эксплуатации_ (правка).xlsx · Sheet1')+', строка '+details.record.source_row:'Ручной ввод' }}{{ details.record.source_row && details.record.revision>(details.record.import_revision ?? 1)?' · изменено вручную':'' }}</dd></dl>
        <div v-else-if="details?.nodes" class="em-list"><button v-for="n in details.nodes" :key="n.key" @click="drill(n)">{{ n.name }} · {{ n.count }} →</button></div>
        <template v-else-if="details?.bin"><p>От {{ format(details.bin.low) }} включительно до {{ format(details.bin.high) }} исключительно.</p>
            <EngineRegistry :rows="details.bin.rows" @record="show({record:$event})"/></template>
        <div v-if="details?.record && !journal?.data" class="em-list">
            <button type="button" :disabled="journal?.loading" @click="loadHistory(details.record.id)">Показать историю изменений</button>
        </div>
        <div v-if="details?.archivedEngine" class="em-list">
            <button type="button" @click="showArchive">Вернуться в архив</button>
        </div>
        <p v-if="journal?.loading" role="status">Загрузка записей…</p>
        <p v-else-if="journal?.error" role="alert">Не удалось загрузить записи. Откройте карточку или архив ещё раз.</p>
        <div v-else-if="journal?.data?.engines" class="em-list">
            <button v-for="engine in journal.data.engines" :key="engine.id" type="button" @click="showArchivedEngine(engine)">{{ engine.engine }} · {{ engine.place }}</button>
            <p v-if="!journal.data.engines.length">В архиве пока нет двигателей.</p>
        </div>
        <section v-else-if="journal?.data?.versions" class="em-history">
            <h3>История изменений</h3>
            <details v-for="version in journal.data.versions" :key="version.revision">
                <summary>Редакция {{ version.revision }} · {{ channels[version.channel] }}<template v-if="version.recorded_at"> · {{ version.recorded_at }}</template></summary>
                <dl>
                    <template v-if="version.snapshot_date"><dt>Дата среза</dt><dd>{{ version.snapshot_date }}</dd></template>
                    <template v-if="version.source_file"><dt>Файл</dt><dd>{{ version.source_file }}<template v-if="version.source_row">, строка {{ version.source_row }}</template></dd></template>
                    <dt>Состав парка</dt><dd>{{ version.snapshot.active ? 'В эксплуатации' : 'Исключён из текущего парка' }}</dd>
                    <dt>Область просмотра</dt><dd>{{ areaNames[version.snapshot.area ?? 'unknown'] }}</dd>
                    <template v-for="(label,key) in fields" :key="key">
                        <template v-if="key !== 'id'"><dt>{{ label }}</dt><dd>{{ key === 'runtime' ? format(version.snapshot[key]) : display(version.snapshot[key]) }}</dd></template>
                    </template>
                </dl>
            </details>
        </section>
    </dialog>
</section></DashboardLayout>
</template>
