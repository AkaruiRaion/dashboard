<script setup>
import { Link } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import SszFans from '../../Components/Dashboard/SszFans.vue';
defineProps({ fans: Object, overviewUrl: String });
</script>
<template>
    <DashboardLayout><div class="attendance"><Link :href="overviewUrl">← Общий обзор</Link>
        <h1>Вентиляторы · цех 18 · октябрь</h1>
        <SszFans v-if="fans" :data="fans"/><p v-else class="empty-selection">Данные за октябрь не представлены.</p>
    </div></DashboardLayout>
</template>
<style src="../../../css/attendance-dashboard.css"></style>
