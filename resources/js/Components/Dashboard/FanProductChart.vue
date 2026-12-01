<script setup>
import { computed } from 'vue';
import FanLegend from './FanLegend.vue';
import { groups, scaleTicks } from './fanSchedule.js';
const props = defineProps({ period: Object, rows: Array, ascending: Boolean });
const emit = defineEmits(['select','sort']);
const models = computed(() => groups(props.rows,'model').sort((a,b) =>
    (props.ascending?1:-1)*((a.fact??-1)-(b.fact??-1)) || a.key.localeCompare(b.key,'ru')));
const max = computed(() => Math.max(1,...groups(props.period.rows,'model').flatMap(g=>[g.plan,g.fact??0])));
</script>
<template>
    <div class="fp-charthead"><h2>Объём по изделиям</h2><FanLegend/><button @click="emit('sort')">Количество {{ ascending?'↑':'↓' }}</button></div>
    <div class="fp-chart-scroll"><div class="fp-chart fp-products">
        <div class="fp-chart-header"><b>№ изделия</b><span></span><div class="fp-axis"><span v-for="n in scaleTicks(max)" :key="n" :style="{left:n/max*100+'%'}">{{ n }}</span></div><span>шт.</span></div>
        <div class="fp-chart-body"><div class="fp-grid"><i v-for="n in scaleTicks(max)" :key="n" :style="{left:n/max*100+'%'}"/></div>
            <button v-for="g in models" :key="g.key" class="fp-bar-row" :data-tip="g.key+' · План '+g.plan+' / Факт '+(g.fact??'—')" @click="emit('select',g.rows)">
                <b>{{ g.key }}</b><span class="fp-series-names"><span>План</span><span>Факт</span></span>
                <span class="fp-track"><i class="fp-planbar" :style="{width:g.plan/max*100+'%'}"/><i v-if="g.fact!=null" class="fp-factbar" :style="{width:g.fact/max*100+'%'}"/></span>
                <span class="fp-bar-values"><span>{{ g.plan }}</span><span>{{ g.fact??'—' }}<i v-if="g.complete"> ✓</i></span></span>
            </button>
        </div>
    </div></div>
</template>
