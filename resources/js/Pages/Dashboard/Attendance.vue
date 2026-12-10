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
    archiveDivision: String, overviewUrl: String, attendanceUrl: String,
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
            <p v-for="message in errors" :key="message" role="alert">{{ message }}</p>
            <AttendanceArchive :published-rows="rows">
                <template #empty>
                    <AttendancePanel title="Персонал / явка">
                        <div class="v35-period-ring">
                            <AttendanceRing />
                            <div>
                                <h3>{{ period === 'today' ? 'Данные за последние отчётные сутки не представлены' : 'Данные не представлены' }}</h3>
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
.archive-link { display:inline-block; text-decoration:none; }
</style>
