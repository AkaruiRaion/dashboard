<script setup>
import { computed } from 'vue';
import { dateLabel } from './attendanceNumbers.js';
import { trendIntervals } from './qualityPeriods.js';

const props = defineProps({ days: Array, from: String, to: String, period: String, url: String });
const bins = computed(() => trendIntervals(props.period, props.from, props.to).map(bin => {
    const future = bin.from > props.to;
    const end = !future && bin.to > props.to ? props.to : bin.to;
    return { ...bin, to: end, future,
        count: (props.days ?? []).filter(day => day.date >= bin.from && day.date <= end).reduce((total, day) => total + Number(day.count), 0),
    };
}));
const maximum = computed(() => Math.max(1, ...bins.value.map(bin => bin.count)));
const rotated = computed(() => props.period === 'year' || bins.value.length > 8 || bins.value.some(bin => bin.label.length > 5));
const step = computed(() => 264 / Math.max(1, bins.value.length));
const label = bin => dateLabel(bin.from) + (bin.from === bin.to ? '' : ' — ' + dateLabel(bin.to));
const href = bin => props.url + '?' + new URLSearchParams({ period: 'custom', from: bin.from, to: bin.to });
</script>
<template>
    <svg class="overview-quality-chart" :viewBox="'0 0 300 ' + (rotated ? 175 : 139)" role="group" aria-label="Записи качества за выбранный период">
        <line x1="18" x2="282" y1="75" y2="75" stroke="var(--line)"/>
        <g v-for="(bin, index) in bins" :key="bin.from">
            <component :is="bin.future ? 'g' : 'a'" :href="bin.future ? undefined : href(bin)"
                :aria-label="bin.future ? bin.label + ' · вне выбранного периода' : label(bin) + ' · записей ' + bin.count"
                :data-tip="bin.future ? bin.label + ' · вне выбранного периода' : label(bin) + ' · записей ' + bin.count">
                <rect :x="18 + (index + .17) * step" :y="75 - Math.max(2, bin.count / maximum * 62)" :width="step * .66"
                    :height="Math.max(2, bin.count / maximum * 62)" rx="2" :fill="bin.count ? 'var(--category)' : 'var(--line)'" :opacity="bin.future ? .35 : 1"/>
            </component>
            <text v-if="index % Math.ceil(bins.length / 12) === 0 || index === bins.length - 1"
                :transform="'translate(' + (18 + (index + .5) * step) + ',94)' + (rotated ? ' rotate(-50)' : '')"
                :text-anchor="rotated ? 'end' : 'middle'">{{ bin.label }}</text>
        </g>
    </svg>
</template>
