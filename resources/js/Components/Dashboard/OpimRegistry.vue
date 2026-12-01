<script setup>
import { computed } from 'vue';
import { fullMoney, currencyLabel, timing, MONEY } from './opimValues.js';
const props = defineProps({state:Object,analysis:Object,sheets:Array});
const emit = defineEmits(['record']);
const index = computed(() => props.state.active);
const panel = computed(() => props.state.panels[index.value]);
const sheet = computed(() => props.sheets[index.value]);
const rows = computed(() => props.analysis.registryRows(index.value));
function sort(key) {
    const p = panel.value;
    p.sortDesc = p.sortKey === key ? !p.sortDesc : false; p.sortKey = key;
}
function options(key) {
    return [...new Set(props.analysis.rowsFor(index.value).map(r => props.analysis.registryKey(r,key,panel.value)))].sort((a,b) => a.localeCompare(b,'ru',{numeric:true}));
}
function filter(key,value) { panel.value.registry = {...panel.value.registry,[key]:value}; }
function display(row,key) {
    if (MONEY.includes(key)) return fullMoney(row[key],row.currency);
    if (key === 'currency') return currencyLabel(row.currency);
    return row[key] || '—';
}
</script>
<template>
    <section class="oc-register">
        <div class="oc-tabs"><button v-for="(item,i) in sheets" :key="item.id" class="oc-tab" :aria-pressed="index === i" :title="item.source" @click="state.active = i">{{ item.name }}</button></div>
        <div class="oc-register-top"><div><h3>Реестр · {{ rows.length }} позиций</h3><p class="oc-small">Показано {{ rows.length }} из {{ sheet.rows.length }} · все {{ sheet.fields.length }} столбцов · {{ analysis.sourcePeriod(index) }}</p></div>
            <button class="oc-button" @click="analysis.downloadReport()">Скачать для распечатки</button><input v-model="panel.search" class="oc-search" aria-label="Поиск в реестре" placeholder="Договор, двигатель, комментарий…">
        </div>
        <div class="oc-controls opim319-registry"><label v-for="[key,label] in analysis.registryFields" :key="key">{{ label }}{{ key === 'month' ? panel.basis === 'fact' ? ' факта' : ' плана' : '' }}
            <select :value="panel.registry?.[key] || ''" @change="filter(key,$event.target.value)"><option value="">Все</option><option v-for="value in options(key)" :key="value" :value="value">{{ analysis.registryLabel(key,value) }}</option></select>
        </label><button class="oc-button" @click="panel.registry = {}">Сбросить фильтры реестра</button></div>
        <div class="oc-table-scroll"><table class="oc-table" :aria-label="sheet.name + ' — полный реестр'">
            <thead><tr><th v-for="[key,label] in sheet.fields" :key="key" :aria-sort="panel.sortKey === key ? panel.sortDesc ? 'descending' : 'ascending' : 'none'"><button @click="sort(key)">{{ label }} {{ panel.sortKey === key ? panel.sortDesc ? '↓' : '↑' : '↕' }}</button></th></tr></thead>
            <tbody><tr v-for="row in rows" :key="row.id"><td v-for="[key] in sheet.fields" :key="key" :class="{'oc-money':MONEY.includes(key),'oc-comments':key==='comments','oc-long':['engine','customer','contract','spec'].includes(key)}">
                <button v-if="key === 'engine'" class="oc-record-link" @click="emit('record',index,row.id)">{{ row.engine }}</button>
                <span v-else-if="key === 'timing'" class="oc-timing"><i v-if="timing(row).plan && timing(row).fact" class="oc-timing-icon" :class="{'oc-late':timing(row).code === 'late'}">✓</i>{{ timing(row).label }}</span>
                <template v-else>{{ display(row,key) }}</template>
            </td></tr></tbody>
        </table></div>
    </section>
</template>
