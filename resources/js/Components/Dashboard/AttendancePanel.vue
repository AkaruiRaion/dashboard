<script setup>
defineProps({ title: String, subtitle: String });
</script>
<template>
    <section class="v31-panel">
        <header class="v31-panelhead"><div><h2>{{ title }}</h2><p v-if="subtitle">{{ subtitle }}</p></div></header>
        <slot />
    </section>
</template>
