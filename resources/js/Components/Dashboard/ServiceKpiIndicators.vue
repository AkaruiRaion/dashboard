<script setup>
import { kpiPercent, kpiTone } from './serviceKpi.js';
defineProps({ period: Object });
defineEmits(['source']);
</script>
<template>
    <p><b>{{ kpiPercent(period.average) }}</b> · среднее заполненных значений.</p>
    <div class="kpi-detail-scroll"><table class="kpi-indicators"><thead><tr><th>№</th><th>Наименование показателя</th><th>Значение</th><th>Δ к 100, п.п.</th><th>Источник</th></tr></thead>
        <tbody><tr v-for="row in period.rows" :key="row.code ?? row.row"><td>{{ row.number }}</td><td>{{ row.name }}<small v-if="row.heading">Групповой заголовок · без числовых значений</small></td>
            <td><span class="kpi-value"><i v-if="row.value!=null" class="kpi-ring" :class="kpiTone(row.value)" :style="{'--fill':row.value+'%'}"/>{{ kpiPercent(row.value) }}</span></td>
            <td>{{ row.value==null ? '—' : (row.value-100).toLocaleString('ru-RU',{maximumFractionDigits:6}) }}</td>
            <td><button class="source-link" @click="$emit('source',row)">Ячейка {{ (row.source?.column ?? period.column) + (row.source?.row ?? row.row) }}</button></td></tr></tbody>
    </table></div>
</template>
