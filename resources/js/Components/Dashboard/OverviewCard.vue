<script setup>
import { router } from '@inertiajs/vue3';

const props = defineProps({ number: String, title: String, category: String, href: String });
const icons = {
    safety: 'M12 3 4 6v6c0 5 8 9 8 9s8-4 8-9V6z M8 12l3 3 5-6',
    people: 'M8 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M2 21v-3a6 6 0 0 1 12 0v3 M17 4a4 4 0 0 1 0 8 M18 15a5 5 0 0 1 4 5',
    ssz: 'M8 4H5v17h15V4h-3 M8 2h9v5H8z M8 12h8 M8 16h6',
    emergency: 'M12 3 2 21h20z M12 9v5 M12 17v1',
    quality: 'M8 15l-2 7 6-3 6 3-2-7 M19 9a7 7 0 1 1-14 0 7 7 0 0 1 14 0 M9 9l2 2 4-4',
    reports: 'M6 2h9l5 5v15H6z M14 2v6h6 M10 12h6 M10 16h6',
};
function open(event) {
    if (!props.href || event.defaultPrevented || event.target.closest('a, button, [role="button"], dialog')) return;
    if (event.ctrlKey || event.metaKey) window.open(props.href, '_blank', 'noopener');
    else router.visit(props.href);
}
</script>

<template>
    <article class="overview-card" :class="['category-' + category, { unavailable: !href }]"
        :role="href ? 'link' : undefined" :tabindex="href ? 0 : undefined" :aria-label="title" :aria-disabled="!href || undefined"
        :title="!href ? 'Раздел пока недоступен' : undefined" @click="open" @keydown.enter.self="open">
        <header>
            <span class="overview-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="icons[category]"/></svg></span>
            <div class="overview-card-title"><small>{{ number }}</small><h3>{{ title }}</h3></div>
            <span class="overview-arrow" aria-hidden="true">↗</span>
        </header>
        <div class="overview-visual"><slot/></div>
        <footer><slot name="footer"/></footer>
    </article>
</template>
