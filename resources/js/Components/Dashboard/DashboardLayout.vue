<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import DashboardContent from './DashboardContent.vue';
import DashboardHeader from './DashboardHeader.vue';

const page = usePage();
const dark = ref(localStorage.getItem('dashboard-theme') === 'dark');
function toggleTheme() {
    dark.value = !dark.value;
    localStorage.setItem('dashboard-theme', dark.value ? 'dark' : 'light');
}

let timer;
let visiting = false;
let removeStart;
let removeFinish;
let check;
async function refresh() {
    if (document.hidden || visiting || check) return;
    check = new AbortController();
    const url = window.location.href;
    try {
        const response = await fetch(page.props.checkUrl, { headers: { Accept: 'application/json' }, signal: check.signal, cache: 'no-store' });
        if (response.status === 401) {
            window.location.replace(page.props.overviewUrl);
            return;
        }
        if (!response.ok) return;
        const state = await response.json();
        if (url !== window.location.href || visiting) return;
        const section = { Map: 'map', Opim: 'opim', Attendance: 'attendance', Safety: 'safety', Ssz: 'ssz', SszWorkshop: 'ssz', Reports: 'reports', Quality: 'quality', Emergency: 'emergency', Deviations: 'attention', Equipment: 'equipment', Fans: 'fans', ServiceKpi: 'kpi', CashFlow: 'cash_flow', Finance: 'cash_flow' }[page.component];
        if (section && !state[section]) {
            window.location.replace(page.props.overviewUrl);
        } else if (state.token !== page.props.refreshToken) {
            router.reload({ preserveScroll: true });
        }
    } catch {
        // Retry on the next check when the server becomes reachable.
    } finally {
        check = null;
    }
}
function restore(event) {
    if (event.persisted) window.location.reload();
}
onMounted(() => {
    removeStart = router.on('start', () => { visiting = true; });
    removeFinish = router.on('finish', () => { visiting = false; });
    timer = window.setInterval(refresh, 60000);
    window.addEventListener('pageshow', restore);
});
onUnmounted(() => {
    removeStart();
    removeFinish();
    check?.abort();
    clearInterval(timer);
    window.removeEventListener('pageshow', restore);
});
</script>

<template>
    <div class="dashboard" :class="{ dark }">
        <DashboardHeader :dark="dark" @toggle-theme="toggleTheme" />
        <DashboardContent><slot /></DashboardContent>
    </div>
</template>
