<template x-for="(entryRow, entryIndex) in entryRows" :key="entryRow._key">
    @include('moonshine::components.table.row', ['cells' => $cells, 'attributes' => $attributes])
</template>
