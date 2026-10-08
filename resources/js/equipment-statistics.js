import ApexCharts from 'apexcharts/core';
import 'apexcharts/bar';
import 'apexcharts/features/legend';

function mount() {
    document.querySelectorAll('[data-equipment-statistics]').forEach((root) => {
        if (root.dataset.mounted) return;
        root.dataset.mounted = 'true';
        const dark = () => document.documentElement.classList.contains('dark');
        const data = JSON.parse(root.querySelector('[data-equipment-data]').textContent);
        const chart = new ApexCharts(root.querySelector('[data-equipment-chart]'), {
            chart: { type: 'bar', height: 340, background: 'transparent', fontFamily: 'inherit', toolbar: { show: false }, animations: { enabled: !matchMedia('(prefers-reduced-motion: reduce)').matches } },
            series: [{ name: 'Ответственный · 10.1', data: data.totals.reference }, { name: 'Подразделения · 10.2', data: data.totals.local }],
            theme: { mode: dark() ? 'dark' : 'light' }, colors: ['#3b82f6', '#14b8a6'],
            xaxis: { categories: ['Всего оборудования', 'Плановый ремонт / ремонт', 'Внеплановый ремонт / простой'] },
            yaxis: { min: 0, labels: { formatter: (value) => new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 }).format(value) } },
            plotOptions: { bar: { borderRadius: 4, columnWidth: '50%' } },
            dataLabels: { enabled: false }, legend: { position: 'bottom' },
            tooltip: { theme: dark() ? 'dark' : 'light' },
        });
        chart.render().catch(() => { root.querySelector('[data-equipment-chart-error]').hidden = false; });
        const observer = new MutationObserver(() => chart.updateOptions({ theme: { mode: dark() ? 'dark' : 'light' }, tooltip: { theme: dark() ? 'dark' : 'light' } }, false, false));
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        window.addEventListener('pagehide', () => { observer.disconnect(); chart.destroy(); delete root.dataset.mounted; }, { once: true });
    });
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true });
else mount();
window.addEventListener('pageshow', mount);
