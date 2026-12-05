<script setup>
import { nextTick, ref, watch } from 'vue';
import '../../../css/emergency-dashboard.css';
import EmergencyTaskDialog from './EmergencyTaskDialog.vue';
import QualityEvidence from './QualityEvidence.vue';
import SszEvidence from './SszEvidence.vue';

const props = defineProps({ sources: Object, overviewUrl: String });
const components = { emergency: EmergencyTaskDialog, quality: QualityEvidence, ssz: SszEvidence };
const active = ref(null);
const dialog = ref(null);
watch(() => props.sources, () => { dialog.value?.close(); active.value = null; });
async function open(row) {
    active.value = row.kind;
    await nextTick();
    dialog.value?.detail(row);
}
defineExpose({ open });
</script>
<template>
    <component v-if="active" :is="components[active]" ref="dialog" :record-url="sources[active]" :overview-url="overviewUrl"/>
</template>

