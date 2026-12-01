<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';

defineProps({ dark: Boolean });
defineEmits(['toggle-theme']);

const page = usePage();
const csrf = document.querySelector('meta[name="csrf-token"]').content;
const header = ref(null);
const productionButton = ref(null);
const productionOpen = ref(false);
const upcomingSections = ['Доклады'];
const productionSections = computed(() => [
    { component: 'Safety', label: 'Безопасность', url: page.props.safetyUrl },
    { component: 'Attendance', label: 'Явка', url: page.props.attendanceUrl },
    { component: 'Ssz', label: 'ССЗ', url: page.props.sszUrl },
    { component: 'Emergency', label: 'Аварийные задания', url: page.props.emergencyUrl },
    { component: 'Quality', label: 'Качество', url: page.props.qualityUrl },
    { component: 'Fans', label: 'Вентиляторы', url: page.props.fansUrl },
    { component: 'Equipment', label: 'Оборудование', url: page.props.equipmentUrl },
].filter(section => section.url));
const productionActive = computed(() => productionSections.value.some(section => section.component === page.component));

function closeOutside(event) {
    if (!header.value?.contains(event.target)) productionOpen.value = false;
}

function closeProduction() {
    if (!productionOpen.value) return;
    productionOpen.value = false;
    productionButton.value?.focus();
}

onMounted(() => {
    document.addEventListener('pointerdown', closeOutside);
    document.addEventListener('focusin', closeOutside);
});
onUnmounted(() => {
    document.removeEventListener('pointerdown', closeOutside);
    document.removeEventListener('focusin', closeOutside);
});
</script>

<template>
    <header ref="header" class="dashboard-header" @keydown.esc="closeProduction">
        <div class="header-bar">
            <a class="header-brand" :href="page.props.overviewUrl" aria-label="КМПО — общий обзор"
                :aria-current="page.component === 'Overview' ? 'page' : undefined">
                КМПО<small>УПРАВЛЕНЧЕСКИЙ ПУЛЬТ</small>
            </a>
            <nav class="header-nav" aria-label="Основная навигация">
                <a v-if="page.props.opimUrl" :href="page.props.opimUrl" :class="{ active: page.component === 'Opim' }" :aria-current="page.component === 'Opim' ? 'page' : undefined">ОПиМ</a>
                <button v-if="productionSections.length" ref="productionButton" type="button"
                    :class="{ active: productionActive }" :aria-expanded="productionOpen"
                    aria-controls="production-navigation" @click="productionOpen = !productionOpen">
                    Производство
                </button>
                <a v-if="page.props.financeUrl" :href="page.props.financeUrl" :class="{active:['Finance','CashFlow'].includes(page.component)}">Финансовые отчёты</a>
                <a v-if="page.props.kpiUrl" :href="page.props.kpiUrl" :class="{active: page.component === 'ServiceKpi'}" :aria-current="page.component === 'ServiceKpi' ? 'page' : undefined">KPI</a>
                <button v-for="section in upcomingSections" :key="section" type="button"
                    disabled title="Раздел пока недоступен">{{ section }}</button>
                <a v-if="page.props.mapUrl" :href="page.props.mapUrl" :class="{ active: page.component === 'Map' }" :aria-current="page.component === 'Map' ? 'page' : undefined">Карта</a>
            </nav>
            <div class="header-actions">
                <a v-if="page.props.entryUrl" class="header-entry" :href="page.props.entryUrl">+ Внести данные</a>
                <button type="button" class="header-theme" aria-label="Переключить тему" :aria-pressed="dark"
                    :title="dark ? 'Включить светлую тему' : 'Включить тёмную тему'" @click="$emit('toggle-theme')">
                    <span aria-hidden="true">{{ dark ? '☀' : '☾' }}</span>
                </button>
                <form :action="page.props.logoutUrl" method="post">
                    <input type="hidden" name="_token" :value="csrf">
                    <input type="hidden" name="_method" value="DELETE">
                    <button type="submit" class="header-logout">Выйти</button>
                </form>
            </div>
        </div>
        <nav v-if="productionSections.length" v-show="productionOpen" id="production-navigation"
            class="header-sections" aria-label="Производственные разделы">
            <a v-for="section in productionSections" :key="section.component" :href="section.url"
                :aria-current="page.component === section.component ? 'page' : undefined">{{ section.label }}</a>
        </nav>
    </header>
</template>

<style scoped>
.dashboard-header {
    position: relative;
    z-index: 20;
    background: #112d42;
    color: #edf5fc;
    border-bottom: 1px solid #26475b;
    --focus-ring: #75c9ff;
}
.header-bar { display: flex; align-items: center; gap: 28px; min-height: 75px; padding: 13px 30px; }
.header-brand {
    flex: none;
    padding: 0;
    color: #fff;
    border-radius: 6px;
    text-decoration: none;
    font-size: 27px;
    font-weight: 750;
    letter-spacing: 3px;
    line-height: 1;
}
.header-brand small { display: block; margin-top: 6px; color: #a6c4d9; font-size: 8px; letter-spacing: 1.35px; }
.header-brand:hover, .header-brand:focus-visible { background: #263f57; }
.header-nav { display: flex; flex: 1; align-items: center; gap: 3px; min-width: 0; }
.header-nav button, .header-nav a, .header-sections a, .header-logout {
    flex: none;
    padding: 12px;
    border: 0;
    border-radius: 6px;
    background: transparent;
    color: #bdd0df;
    font-size: 13px;
    line-height: 1.5;
    white-space: nowrap;
    text-decoration: none;
}
.header-nav button:disabled { color: #94a9b9; opacity: .65; }
.header-nav button:hover:not(:disabled), .header-sections a:hover, .header-logout:hover { background: #24465f; color: #fff; }
.header-nav .active, .header-nav [aria-expanded=true], .header-sections [aria-current=page] {
    background: #254b63;
    color: #fff;
    box-shadow: inset 0 -2px #6ed2cc;
}
.header-actions { display: flex; flex: none; align-items: center; gap: 8px; margin-left: auto; }
.header-actions form { margin: 0; }
.header-entry {
    padding: 10px 14px;
    border-radius: 7px;
    background: #236fa3;
    color: #fff;
    font-size: 12px;
    line-height: 1.5;
    white-space: nowrap;
    text-decoration: none;
    box-shadow: 0 2px 10px #0002;
}
.header-entry:hover { background: #185780; }
.header-entry:active { background: #114968; }
.header-theme {
    display: grid;
    place-items: center;
    width: 37px;
    height: 37px;
    padding: 0;
    border: 1px solid #3e6178;
    border-radius: 7px;
    background: #284b62;
    color: #fff;
    font-size: 23px;
    line-height: 1;
}
.header-theme:hover { background: #3b627d; border-color: #3e6178; }
.header-logout { padding: 9px 10px; font-size: 12px; }
.header-sections {
    position: absolute;
    inset: 100% 0 auto;
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
    padding: 10px 30px;
    background: #112d42;
    border-top: 1px solid #26475b;
    border-bottom: 1px solid #26475b;
    box-shadow: 0 8px 16px #0002;
}
@media (max-width: 1799px) {
    .header-bar { gap: 17px; }
    .header-nav button { font-size: 12.5px; padding: 11px 8px; }
}
@media (max-width: 1699px) {
    .header-bar { padding: 12px 22px; }
    .header-sections { padding-inline: 22px; }
}
@media (max-width: 1100px) {
    .header-bar { flex-wrap: wrap; }
    .header-nav { order: 3; flex: none; width: 100%; overflow-x: auto; padding: 3px; margin: -3px; }
}
@media (max-width: 650px) {
    .header-bar { padding: 12px; gap: 12px; }
    .header-brand { font-size: 24px; }
    .header-actions { gap: 5px; flex-wrap: wrap; }
    .header-entry { padding: 9px; }
    .header-sections { padding-inline: 12px; }
}
@media print {
    .dashboard-header { display: none; }
}
</style>
