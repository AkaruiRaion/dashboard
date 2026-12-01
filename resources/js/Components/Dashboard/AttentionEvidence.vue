<script setup>
import { nextTick, ref, watch } from 'vue';
import '../../../css/emergency-dashboard.css';
import EmergencyTaskDialog from './EmergencyTaskDialog.vue';
import QualityEvidence from './QualityEvidence.vue';
import SafetyEventDialog from './SafetyEventDialog.vue';
import SszEvidence from './SszEvidence.vue';

const props = defineProps({ sources: Object, overviewUrl: String });
const components = { safety: SafetyEventDialog, emergency: EmergencyTaskDialog, quality: QualityEvidence, ssz: SszEvidence };
const active = ref(null);
const dialog = ref(null);
watch(() => props.sources, () => { dialog.value?.close(); active.value = null; });
async function open(row) {
    active.value = row.kind;
    await nextTick();
    if (row.kind === 'safety') dialog.value.open([row.event]);
    else if (row.kind === 'ssz' && row.records?.length) dialog.value.list('Первичные строки ССЗ', row.records);
    else dialog.value.detail(row);
}
defineExpose({ open });
</script>
<template>
    <component v-if="active" :is="components[active]" ref="dialog"
        v-bind="active === 'safety' ? {} : { recordUrl: sources[active], overviewUrl }"/>
</template>

