<script setup>
import '../../../css/cash-flow-dashboard.css';
import { computed } from 'vue';
import { axis, colors, full, money, monthNames } from './cashFlowNumbers.js';
import { dateLabel } from './attendanceNumbers.js';
const props = defineProps({ months:Array, mini:Boolean, banks:Boolean, selected:Number });
const emit = defineEmits(['flow','bank']);
const chart = computed(() => {
    const {months,mini,banks} = props;
    const w=mini?480:880, h=mini?145:330, left=mini?8:105, right=w-(mini?8:20), top=banks?54:16, bottom=h-28;
    const {min,max,step} = axis(months.flatMap(m => banks?[m.balance??0]:[m.balance??0,m.inflow??0,m.outflow??0]));
    const gap=(right-left)/Math.max(months.length,1);
    const y=n=>bottom-(bottom-top)*(n-min)/(max-min);
    const x=i=>left+gap*(i+.5);
    const ticks=Array.from({length:Math.round((max-min)/step)+1},(_,i)=>({value:min+i*step,y:y(min+i*step)}));
    const groups=[], bars=[],bands=[];
    let group=[];
    for (const [i,m] of months.entries()) {
        if (i && months[i-1].index+1!==m.index) group=[];
        if (m.balance == null) group=[];
        else {
            if (!group.length) groups.push(group);
            group.push([x(i),y(m.balance)]);
        }
        for (const [j,key] of ['inflow','outflow'].entries()) {
            if (m[key]==null) continue;
            const width=Math.min(mini?17:31,gap*.34);
            bars.push({month:m.index,key,width,x:x(i)+(j?1.5:-width-1.5),y:Math.min(y(0),y(m[key])),
                height:Math.max(1,Math.abs(y(m[key])-y(0))),tip:(j?'Расход':'Приход')+' · '+monthNames[m.index]+' · '+full(m[key])});
        }
    }
    const names=[...new Set(months.flatMap(m=>Object.keys(m.banks??{})))];
    const stack=months.map(()=>0);
    if (banks) names.forEach((name,b)=>{
        const low=stack.map((v,i)=>[x(i),y(v)]);
        const high=stack.map((v,i)=>[x(i),y(stack[i]=v+(months[i].banks[name]??0))]);
        months.forEach((m,i)=>{
            if (m.balance==null) return;
            const before=months[i-1]?.balance!=null?i-1:i, after=months[i+1]?.balance!=null?i+1:i;
            const mid=(a,b)=>a.map((v,k)=>(v+b[k])/2);
            const slice=p=>[mid(p[before],p[i]),p[i],mid(p[i],p[after])];
            bands.push({points:[...slice(high),...slice(low).reverse()].join(' '),color:colors[b%colors.length],month:m.index,
                tip:name+' · '+dateLabel(m.date)+' · '+full(m.banks[name])});
        });
    });
    return {w,h,left,right,top,bottom,ticks,bars,groups,bands,zero:y(0),dates:months.map((m,i)=>({...m,x:x(i)}))};
});
</script>
<template>
    <div v-if="months.length" class="cash318-plot" :class="{mini}">
        <svg :viewBox="'0 0 '+chart.w+' '+chart.h" role="img" :aria-label="banks?'Распределение денежных средств по банкам':'ДДС и остатки по счетам'">
            <g v-if="!mini"><g v-for="tick in chart.ticks" :key="tick.value">
                <line :x1="chart.left" :x2="chart.right" :y1="tick.y" :y2="tick.y" stroke="var(--line)"/>
                <text :x="chart.left-9" :y="tick.y+4" text-anchor="end">{{ tick.value===0?'0':money(tick.value) }}</text>
            </g></g>
            <template v-if="banks">
                <polygon v-for="band in chart.bands" :points="band.points" :fill="band.color" :data-tip="band.tip" @click="emit('bank',band.month)"/>
                <g v-for="m in chart.dates.filter(m=>m.balance!=null)" :key="m.index" class="cash319-bank-guide" :class="{current:selected===m.index}" pointer-events="none">
                    <line :x1="m.x" :x2="m.x" :y1="chart.top-7" :y2="chart.bottom"/><text :x="m.x" :y="chart.top-15" text-anchor="middle">{{ money(m.balance) }}</text>
                </g>
            </template>
            <template v-else>
                <g v-for="(g,i) in chart.groups" :key="i" @click="!mini && emit('bank')" data-tip="Остатки на счетах">
                    <polygon :points="[[g[0][0],chart.zero],...g,[g.at(-1)[0],chart.zero]].join(' ')" fill="var(--cash-balance)" opacity=".22"/>
                    <polyline :points="g.join(' ')" fill="none" stroke="var(--cash-balance)" stroke-width="2"/>
                </g>
                <rect v-for="bar in chart.bars" :x="bar.x" :y="bar.y" :width="bar.width" :height="bar.height" rx="2" :data-tip="bar.tip"
                    :fill="bar.key==='inflow'?'var(--cash-in)':'var(--cash-out)'" @click="!mini && emit('flow',bar.month,bar.key)"/>
            </template>
            <text v-for="m in chart.dates" :key="m.date" :x="m.x" :y="chart.bottom+20" text-anchor="middle">{{ m.index?monthNames[m.index].slice(0,3):'Нач.' }}</text>
        </svg>
    </div>
    <p v-else>Данные ДДС за год не представлены.</p>
</template>
