<script setup>
defineProps({ reports: { type: Array, required: true } });
</script>

<template>
    <details v-if="reports.length" class="panel" open>
        <summary>Статусы отчётов по явке · {{ reports.length }}</summary>
        <ul>
            <li v-for="report in reports" :key="report.division_id + '/' + report.date">
                {{ report.division_name }} · {{ report.date.split('-').reverse().join('.') }} ·
                <span v-if="report.status === 'incomplete'">Неполный отчёт · {{ report.eligible }} из {{ report.required }} форм заполнено</span>
                <span v-else-if="report.status === 'overdue'">Просроченный отчёт</span>
                <span v-else>Ожидается публикация</span>
            </li>
        </ul>
    </details>
</template>
