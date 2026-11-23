<script setup>
import { ref } from 'vue';

const hint = ref('');
const left = ref(0);
const top = ref(0);

function describe(event) {
    const anchor = event.target.closest?.('[data-tip]');
    hint.value = anchor?.dataset.tip || '';
    if (!hint.value) return;

    const bounds = anchor.getBoundingClientRect();
    const x = event.clientX ?? bounds.left + bounds.width / 2;
    const y = event.clientY ?? bounds.bottom;
    left.value = Math.max(8, Math.min(window.innerWidth - 346, x + 13));
    top.value = Math.max(8, Math.min(window.innerHeight - 110, y + 15));
}
</script>
<template>
    <main @pointermove="describe" @focusin="describe" @pointerleave="hint = ''" @focusout="hint = ''"
        @click.capture="hint = ''" @scroll.capture="hint = ''" @keydown.esc="hint = ''">
        <slot />
        <div v-if="hint" role="tooltip" class="chart-tip" :style="{ left: left + 'px', top: top + 'px' }">{{ hint }}</div>
    </main>
</template>
<style scoped>
.chart-tip {
    position: fixed;
    z-index: 300;
    max-width: min(330px, calc(100vw - 16px));
    padding: 11px 14px;
    border-radius: 8px;
    background: var(--ink);
    color: var(--panel);
    font-size: 13px;
    line-height: 1.5;
    box-shadow: 0 6px 24px #0003;
    pointer-events: none;
}
</style>
