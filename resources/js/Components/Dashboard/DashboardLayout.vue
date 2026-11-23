<script setup>
import { onMounted, onUnmounted, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import DashboardContent from './DashboardContent.vue';

const page = usePage();
const csrf = document.querySelector('meta[name="csrf-token"]').content;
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
        const section = { Attendance: 'attendance', Safety: 'safety', Ssz: 'ssz', Quality: 'quality' }[page.component];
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
        <header class="topbar">
            <div class="brand">КМПО<small>УПРАВЛЕНЧЕСКИЙ ПУЛЬТ</small></div>
            <nav aria-label="Основная навигация">
                <a :href="page.props.overviewUrl" :aria-current="page.component === 'Overview' ? 'page' : undefined">Главная</a>
                <a v-if="page.props.safetyUrl" :href="page.props.safetyUrl" :aria-current="page.component === 'Safety' ? 'page' : undefined">Безопасность</a>
                <a v-if="page.props.attendanceUrl" :href="page.props.attendanceUrl" :aria-current="page.component === 'Attendance' ? 'page' : undefined">Явка</a>
                <a v-if="page.props.sszUrl" :href="page.props.sszUrl" :aria-current="page.component === 'Ssz' ? 'page' : undefined">ССЗ</a>
                <a v-if="page.props.qualityUrl" :href="page.props.qualityUrl" :aria-current="page.component === 'Quality' ? 'page' : undefined">Качество</a>
            </nav>
            <div class="actions">
                <a v-if="page.props.entryUrl" class="primary" :href="page.props.entryUrl">Внести данные</a>
                <button type="button" aria-label="Переключить тему" @click="toggleTheme">{{ dark ? '☀' : '☾' }}</button>
                <form :action="page.props.logoutUrl" method="post">
                    <input type="hidden" name="_token" :value="csrf"><input type="hidden" name="_method" value="DELETE">
                    <button>Выйти</button>
                </form>
            </div>
        </header>
        <DashboardContent><slot /></DashboardContent>
    </div>
</template>
