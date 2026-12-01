<script setup>
defineProps({ category: Boolean, modal: Boolean });
const emit = defineEmits(['change']);
</script>
<template>
    <div class="ssz-actions" role="group" aria-label="Группировка">
        <button :aria-pressed="!category" @click="emit('change', false)">{{ modal ? 'Подразделение' : 'По цехам' }}</button>
        <button :aria-pressed="category" @click="emit('change', true)">{{ modal ? 'Категория ССЗ' : 'По категориям ССЗ' }}</button>
    </div>
</template>
