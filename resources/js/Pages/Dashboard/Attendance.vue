<script setup>
import { Link } from '@inertiajs/vue3';
import DashboardLayout from '../../Components/Dashboard/DashboardLayout.vue';
import AttendanceArchive from '../../Components/Dashboard/AttendanceArchive.vue';
import AttendanceFilters from '../../Components/Dashboard/AttendanceFilters.vue';
import AttendancePanel from '../../Components/Dashboard/AttendancePanel.vue';
import AttendanceRing from '../../Components/Dashboard/AttendanceRing.vue';
import { dateLabel } from '../../Components/Dashboard/attendanceNumbers.js';

defineOptions({ inheritAttrs: false });
defineProps({
    archiveUrl: String, archiveDivision: String, overviewUrl: String, attendanceUrl: String, sszUrl: String, qualityUrl: String, emergencyUrl: String,
    from: String, to: String, period: String, today: String, division: [Number, String],
    rows: Array, errors: Object,
});
</script>

<template>
    <DashboardLayout>
        <div class="attendance personnel">
            <h1>Производство</h1>
            <p class="attendance-subtitle">ССЗ (сменно-суточное задание), результаты цехов и производственные события</p>
            <AttendanceFilters :url="attendanceUrl" day-label="Сутки" :show-division="false" v-bind="{period,today,from,to,division}">
                <template #period-summary>
                    {{ dateLabel(from) }} — {{ dateLabel(to) }} · состояние на дату ДО
                </template>
                <template v-if="division" #selection-summary> · {{ archiveDivision }}
                        <Link :href="attendanceUrl" :data="period === 'custom' ? { period, from, to } : { period }">Сбросить отбор</Link>
                </template>
            </AttendanceFilters>
            <nav class="attendance-production-tabs" aria-label="Разделы производства">
                <Link v-if="sszUrl" :href="sszUrl">ССЗ</Link><Link v-if="qualityUrl" :href="qualityUrl">Качество</Link>
                <Link v-if="emergencyUrl" :href="emergencyUrl">Аварийные задания</Link><Link :href="attendanceUrl" aria-current="page">Персонал</Link>
            </nav>
            <p v-for="message in errors" :key="message" role="alert">{{ message }}</p>
            <AttendanceArchive :url="archiveUrl" :overview-url="overviewUrl" :from="from" :to="to"
                :division-name="archiveDivision" :published-rows="rows">
                <template #empty="{ archiveRange, recordCount }">
                    <AttendancePanel title="Персонал / явка">
                        <div class="v35-period-ring">
                            <AttendanceRing />
                            <div>
                                <h3>{{ period === 'today' ? 'Данные за последние отчётные сутки не представлены' : 'Данные не представлены' }}</h3>
                                <template v-if="archiveRange">
                                    <p>В архиве селекторов доступны {{ recordCount }} записей явки.</p>
                                    <Link class="primary archive-link" :href="attendanceUrl" :data="{ period: 'custom', ...archiveRange, division: division || undefined }">Открыть архив селекторов</Link>
                                </template>
                            </div>
                        </div>
                    </AttendancePanel>
                </template>
            </AttendanceArchive>
        </div>
    </DashboardLayout>
</template>

<style src="../../../css/attendance-dashboard.css"></style>
<style scoped>
.attendance h1 { margin: 0; line-height: 1.2; }
.attendance-subtitle { color: var(--muted); margin: 8px 0 20px; }
.attendance-production-tabs { display:flex; flex-wrap:wrap; gap:7px; margin:0 0 18px; }
.attendance-production-tabs a { border:1px solid var(--line); border-radius:5px; padding:11px 14px; font-size:13px; color:var(--button-text); background:var(--button-bg); text-decoration:none; }
.attendance-production-tabs a[aria-current=page] { border-color:var(--focus-ring); color:var(--button-active-text); background:var(--button-active-bg); }
.archive-link { display:inline-block; text-decoration:none; }
</style>
