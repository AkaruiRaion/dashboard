<script setup>
import { computed, ref, watch } from 'vue';

const props = defineProps({rows:Array});
defineEmits(['record']);
const columns = {id:'№', engine:'Двигатель', runtime:'Наработка', place:'Место', region:'Регион', city:'Город', address:'Адрес / площадка', operator:'Эксплуатирующая организация'};
const page = ref(1), order = ref(-1);
const sorted = computed(() => order.value
    ? [...props.rows].sort((a,b) => (a.runtime===null)-(b.runtime===null) || (a.runtime-b.runtime)*order.value || a.id-b.id)
    : props.rows);
const pages = computed(() => Math.max(1,Math.ceil(sorted.value.length/40)));
watch(sorted, () => {page.value=1;});
function exportRows() {
    function cell(value) {
        const text = String(value ?? '');
        return '"' + (/^[\s]*[=+\-@\t\r]/.test(text) ? "'" : '') + text.replaceAll('"','""') + '"';
    }
    const lines = [Object.values(columns), ...sorted.value.map(row => Object.keys(columns).map(key => row[key]))];
    const csv = '\ufeff'+lines.map(line => line.map(cell).join(';')).join('\r\n');
    const url = URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'}));
    const a = document.createElement('a');
    a.href=url;
    a.download='Реестр двигателей.csv';
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
</script>
<template>
    <section class="em-panel">
        <header><h2>Реестр двигателей</h2><small>{{ rows.length }} записей в отборе</small>
            <details class="em-source"><summary>Источник</summary>
                <p>Архив из книги «Двигатели в эксплуатации_ (правка).xlsx», лист Sheet1. Дата среза и координаты установок в книге отсутствуют. Источник последующей загрузки, номер строки или отметка о ручном вводе доступны в карточке двигателя.</p>
            </details>
        </header>
        <div class="em-table"><table><thead><tr><th v-for="(label,key) in columns" :key="key" :aria-sort="key==='runtime'?(order===1?'ascending':order===-1?'descending':'none'):undefined">
            <button v-if="key==='runtime'" @click="order=order===-1?1:-1">{{ label }} {{ order===1?'↑':order===-1?'↓':'↕' }}</button><template v-else>{{ label }}</template>
        </th></tr></thead><tbody>
            <tr v-for="row in sorted.slice((page-1)*40,page*40)" :key="row.id" @click="$emit('record',row)">
                <td v-for="(_,key) in columns" :key="key"><button v-if="key==='engine'" class="em-link" @click.stop="$emit('record',row)">{{ row.engine }}</button>
                    <template v-else>{{ key==='runtime'?row.runtime?.toLocaleString('ru')??'—':row[key]||'—' }}</template></td>
            </tr><tr v-if="!rows.length"><td colspan="8">Нет записей в текущем отборе</td></tr>
        </tbody></table></div>
        <div class="em-toolbar"><button aria-label="Предыдущая страница" :disabled="page===1" @click="page--">←</button>
            <span>Страница {{ page }} / {{ pages }} · {{ rows.length }} записей</span><button aria-label="Следующая страница" :disabled="page>=pages" @click="page++">→</button>
            <button class="em-link" @click="exportRows">CSV отбора</button></div>
    </section>
</template>
