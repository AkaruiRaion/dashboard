<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import OpimBoard from '../../Components/Dashboard/OpimBoard.vue';
import OpimRegistry from '../../Components/Dashboard/OpimRegistry.vue';
import { createOpimAnalysis } from '../../Components/Dashboard/opimAnalysis.js';
import { defaultPanel, fullMoney, MONEY, timing } from '../../Components/Dashboard/opimValues.js';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';
import '../../../css/opim-dashboard.css';

const props = defineProps({sheets:Array,overviewUrl:String,reportYears:Array,reportYear:Number,opimUrl:String});
const state = reactive({active:0,panels:[]});
watch(() => props.sheets.map(sheet => sheet.id).join(','), () => {
    state.active = Math.max(0,props.sheets.length - 1);
    state.panels = props.sheets.map(() => ({...defaultPanel(),measure:'money'}));
}, {immediate:true});
const analysis = computed(() => createOpimAnalysis(props.sheets,state));
const selection = ref(null), dialog = ref(null);
function record(index,id) {
    const sheet = props.sheets[index], row = sheet.rows.find(r => r.id === id);
    if (!row) return;
    selection.value = {sheet,row};
    dialog.value.showModal();
}
watch(() => props.sheets, () => { dialog.value?.close(); selection.value = null; });
</script>
<template>
    <DashboardLayout><section id="opim-cohorts">
        <h1>ОПиМ</h1><div class="oc-top"><Link class="oc-link" :href="overviewUrl">← Главная</Link>
            <label>Отчётный год <select :value="reportYear" @change="router.get(opimUrl,{year:$event.target.value})">
                <option v-for="year in reportYears" :key="year" :value="year">{{ year }}</option>
            </select></label>
        </div>
        <div class="oc-boards"><OpimBoard v-for="(sheet,i) in sheets" :key="sheet.id" :index="i" :sheet="sheet" :state="state" :analysis="analysis" @record="record"/></div>
        <OpimRegistry v-if="sheets.length" :sheets="sheets" :state="state" :analysis="analysis" @record="record"/>
        <dialog ref="dialog" aria-labelledby="opim-record-title" @click.self="dialog.close()">
            <template v-if="selection">
                <header class="oc-dialog-head"><div><p class="oc-small">{{ selection.sheet.name }} · на {{ dateLabel(selection.sheet.asOf) }}<template v-if="selection.row.row"> · строка Excel {{ selection.row.row }}</template></p>
                    <h3 id="opim-record-title">{{ selection.row.engine }}</h3></div><form method="dialog"><button class="oc-button" autofocus aria-label="Закрыть">×</button></form></header>
                <div class="oc-dialog-grid"><div v-for="[key,label] in selection.sheet.fields" :key="key" class="oc-field" :class="{'oc-wide':key === 'comments'}"><span class="oc-small">{{ label }}</span>
                    <div class="oc-field-value">{{ key === 'timing' ? timing(selection.row).label : MONEY.includes(key) ? fullMoney(selection.row[key],selection.row.currency) : selection.row[key] || '—' }}</div>
                </div></div>
            </template>
        </dialog>
    </section></DashboardLayout>
</template>
