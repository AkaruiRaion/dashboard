<script setup>
defineProps({title:String,subtitle:String,items:Array});
defineEmits(['region']);
</script>
<template><section class="em-panel"><header><h2>{{ title }}</h2><small>{{ subtitle }}</small></header>
    <div class="em-ranking"><button v-for="item in items" :key="item.region" @click="$emit('region',item.region)">
        <span>{{ item.region==='—'?'Регион не указан':item.region }}</span><i><b :style="{width:(100*item.value/(items[0]?.value||1))+'%'}"></b></i><strong>{{ item.value.toLocaleString('ru') }}</strong>
    </button><small v-if="!items.length">Нет данных в текущем отборе</small></div>
</section></template>
