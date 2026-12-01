<script setup>
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import CashFlowCard from '../../Components/Dashboard/CashFlowCard.vue';
defineProps({cashFlow:Object,cashFlowUrl:String});
</script>
<template><DashboardLayout><h1>Финансовые отчёты</h1><div class="cash-finance-menu"><CashFlowCard :cash-flow="cashFlow" :url="cashFlowUrl"/></div></DashboardLayout></template>
