import ApexCharts from 'apexcharts/core';
import 'apexcharts/line';
import 'apexcharts/bar';
import 'apexcharts/pie';
import 'apexcharts/features/legend';

const number = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 1 });
const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));

function mountDashboard(root) {
    if (root.dataset.chartsMounted) return;
    const source = root.querySelector('[data-attendance-chart-data]');
    if (!source) return;
    root.dataset.chartsMounted = 'true';
    const data = JSON.parse(source.textContent);
    const charts = [];
    const isDark = () => document.documentElement.classList.contains('dark') || document.body.classList.contains('dark');
    const theme = () => ({ mode: isDark() ? 'dark' : 'light' });
    const navigate = (url) => { if (url) window.location.assign(url); };
    const base = (type, height = 320) => ({
        chart: { type, height, fontFamily: 'inherit', background: 'transparent', foreColor: isDark() ? '#cbd5e1' : '#64748b', toolbar: { show: false }, animations: { enabled: !window.matchMedia('(prefers-reduced-motion: reduce)').matches } },
        theme: theme(), colors: ['#14b8a6', '#f59e0b', '#f43f5e'],
        dataLabels: { enabled: false }, stroke: { width: 3 },
        grid: { borderColor: isDark() ? '#334155' : '#e2e8f0', strokeDashArray: 4 },
        legend: { position: 'bottom', fontSize: '12px' },
        tooltip: { theme: isDark() ? 'dark' : 'light', y: { formatter: (value) => value === null ? 'Нет данных' : number.format(value) } },
        noData: { text: 'Нет данных' },
    });
    const render = (name, options) => {
        const element = root.querySelector(`[data-attendance-chart="${name}"]`);
        if (!element) return;
        const chart = new ApexCharts(element, options);
        charts.push(chart);
        chart.render().catch(() => { root.querySelector('.attendance-chart-error').hidden = false; });
    };
    const singleDay = data.days.length === 1;
    const trend = base(singleDay ? 'bar' : 'line');
    render('trend', {
        ...trend,
        chart: { ...trend.chart, events: { markerClick: (_event, _context, { dataPointIndex }) => navigate(data.days[dataPointIndex]?.url) } },
        colors: ['#94a3b8', '#14b8a6'],
        series: [ { name: 'План', data: data.days.map((day) => day.plan) }, { name: 'Явка', data: data.days.map((day) => day.actual) } ],
        xaxis: { categories: data.days.map((day) => day.label), tickAmount: Math.min(6, data.days.length), labels: { rotate: 0, hideOverlappingLabels: true, formatter: (value) => String(value).slice(0, 5) } },
        yaxis: { min: 0, labels: { formatter: (value) => number.format(value) } },
        stroke: { width: singleDay ? 0 : [2, 3], curve: 'straight', dashArray: [5, 0] },
        markers: { size: singleDay ? 0 : 3, hover: { sizeOffset: 2 } },
        plotOptions: { bar: { borderRadius: 5, columnWidth: '35%' } },
        tooltip: { ...trend.tooltip, shared: false, intersect: true },
    });
    const composition = base('donut');
    render('composition', {
        ...composition, series: [data.totals.actual, data.totals.other, data.totals.unexcused],
        labels: ['Явка', 'Прочие неявки', 'Без причины'], stroke: { width: 0 },
        plotOptions: { pie: { donut: { size: '76%', labels: { show: true, value: { formatter: (value) => number.format(value) }, total: { show: true, showAlways: true, label: 'План', formatter: () => number.format(data.totals.plan) } } } } },
    });
    const ranking = base('bar', Math.max(210, data.divisions.length * 38 + 65));
    render('ranking', {
        ...ranking,
        chart: { ...ranking.chart, events: { dataPointSelection: (_event, _context, { dataPointIndex }) => navigate(data.divisions[dataPointIndex]?.url) } },
        series: [{ name: 'Явка к плану', data: data.divisions.map((division) => division.rate) }],
        xaxis: { categories: data.divisions.map((division) => escapeHtml(division.name)), min: 0, max: 100, labels: { formatter: (value) => `${number.format(value)}%` } },
        plotOptions: { bar: { horizontal: true, borderRadius: 4, barHeight: '55%' } },
        stroke: { width: 0 }, dataLabels: { enabled: true, formatter: (value) => `${number.format(value)}%` },
        tooltip: { ...ranking.tooltip, y: { formatter: (value) => `${number.format(value)}%` } },
    });
    const observer = new MutationObserver(() => charts.forEach((chart) => chart.updateOptions({
        theme: theme(), chart: { foreColor: isDark() ? '#cbd5e1' : '#64748b' },
        grid: { borderColor: isDark() ? '#334155' : '#e2e8f0' }, tooltip: { theme: isDark() ? 'dark' : 'light' },
    }, false, false)));
    observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
    observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
    window.addEventListener('pagehide', () => { observer.disconnect(); charts.forEach((chart) => chart.destroy()); delete root.dataset.chartsMounted; }, { once: true });
}

function mount() {
    document.querySelectorAll('[data-attendance-dashboard]').forEach((root) => {
        try { mountDashboard(root); } catch { const error = root.querySelector('.attendance-chart-error'); if (error) error.hidden = false; }
    });
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true });
else mount();
window.addEventListener('pageshow', mount);
