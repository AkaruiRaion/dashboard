<template>
    <div class="cash318-legend"><span v-for="[key,name] in [['in','Приход'],['out','Расход'],['balance','Остатки на счетах']]" :key="key" class="cash318-key"><i :style="{background:'var(--cash-'+key+')'}"/>{{ name }}</span></div>
</template>
