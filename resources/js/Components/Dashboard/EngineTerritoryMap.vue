<script setup>
import { computed, ref } from 'vue';
import { clusters, geometry } from './engineMapGeometry.js';

const props = defineProps({nodes:Array, camera:Object, canBack:Boolean});
const emit = defineEmits(['camera','back','home','node','choose']);
const svg = ref(null);
const groups = computed(() => clusters(props.nodes, props.camera.zoom));
let drag = null, suppressUntil = 0;

function point(event) {
    const p = svg.value.createSVGPoint();
    p.x = event.clientX;
    p.y = event.clientY;
    return p.matrixTransform(svg.value.getScreenCTM().inverse());
}
function zoomBy(factor, x=500, y=235) {
    const zoom = Math.max(.8, Math.min(12, props.camera.zoom*factor));
    const scale = zoom / props.camera.zoom;
    emit('camera',{zoom,x:x-(x-props.camera.x)*scale,y:y-(y-props.camera.y)*scale});
}
function wheel(event) {
    const p = point(event);
    zoomBy(Math.exp(-Math.max(-180,Math.min(180,event.deltaY))*.002),p.x,p.y);
}
function start(event) {
    if (event.button !== 0 || !event.isPrimary) return;
    drag = {id:event.pointerId, point:point(event), ...props.camera, moved:false};
}
function move(event) {
    if (drag?.id !== event.pointerId) return;
    const p = point(event), dx=p.x-drag.point.x, dy=p.y-drag.point.y;
    if (!drag.moved && Math.hypot(dx,dy)<3) return;
    drag.moved = true;
    svg.value.setPointerCapture(event.pointerId);
    emit('camera',{zoom:drag.zoom,x:drag.x+dx,y:drag.y+dy});
}
function finish(event) {
    if (drag?.id !== event.pointerId) return;
    if (drag.moved) suppressUntil = Date.now()+250;
    drag = null;
}
function open(group) {
    if (Date.now()<suppressUntil) return;
    if (group.nodes.length===1) return emit('node',group.nodes[0]);
    if (props.camera.zoom>=11.9 || group.nodes[0].level==='engine') return emit('choose',group.nodes);
    const zoom = Math.min(12,props.camera.zoom*1.8);
    emit('camera',{zoom,x:500-group.x*zoom,y:235-group.y*zoom});
}
</script>
<template>
    <section class="em-panel">
        <div class="em-toolbar"><button aria-label="Увеличить карту" @click="zoomBy(1.4)">+</button><button aria-label="Уменьшить карту" @click="zoomBy(1/1.4)">−</button>
            <button :disabled="!canBack" @click="$emit('back')">Назад</button><button @click="$emit('home')">Вся карта</button>
            <small>Перетащите карту · колесо для масштаба · ×{{ Number(camera.zoom.toFixed(1)).toLocaleString('ru') }}</small></div>
        <svg ref="svg" class="em-canvas" viewBox="0 0 1000 470" aria-label="Карта эксплуатационного парка" @wheel.prevent="wheel" @pointerdown="start" @pointermove="move" @pointerup="finish" @pointercancel="finish" @pointerleave="event => { if (!drag?.moved) finish(event) }">
            <g :transform="'translate('+camera.x+' '+camera.y+') scale('+camera.zoom+')'">
                <path v-for="c in geometry.countries" :key="c.code" :class="c.code==='RUS'?'em-russia':'em-neighbor'" :d="c.path"><title>{{ c.name }}</title></path>
                <path v-for="(r,index) in geometry.regions" :key="index" class="em-boundary" :d="r.path"><title>{{ r.name }}</title></path>
                <text x="490" y="180" class="em-country">РОССИЯ</text><text x="310" y="336" class="em-neighbor-label">КАЗАХСТАН</text><text x="530" y="390" class="em-neighbor-label">МОНГОЛИЯ</text>
            </g>
            <g v-for="group in groups" :key="group.nodes[0].key" class="em-bubble" role="button" tabindex="0"
                :aria-label="group.nodes.map(n => n.name).join(', ')+' · '+group.count" :transform="'translate('+(group.x*camera.zoom+camera.x)+' '+(group.y*camera.zoom+camera.y)+')'" @click="open(group)" @keydown.enter.prevent="open(group)" @keydown.space.prevent="open(group)">
                <title>{{ group.nodes.map(n => n.name).join(', ') }} · {{ group.count }}</title><circle :r="Math.max(12,Math.min(38,Math.sqrt(group.count)*2.8))"/><text dy=".35em">{{ group.count }}</text>
            </g>
            <text v-if="!groups.length" x="500" y="235" text-anchor="middle" fill="currentColor">Нет территориальных групп в текущем отборе</text>
            <text x="15" y="455" class="em-credit">Natural Earth · маркеры — группы реестра</text>
        </svg>
        <p>Круги показывают группы двигателей. Точки внутри территорий служат для навигации. Координаты установок в источнике отсутствуют.</p>
    </section>
</template>
