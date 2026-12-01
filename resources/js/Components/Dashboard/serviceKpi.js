export function kpiPercent(value) {
    if (value == null) return '—';
    const crossesThreshold = digits => [98,100].some(limit => value < limit && Number(value.toFixed(digits)) === limit);
    let digits = crossesThreshold(2) ? 6 : 2;
    while (digits < 12 && crossesThreshold(digits)) digits++;
    if (crossesThreshold(digits)) return value < 98 ? '<98%' : '<100%';
    return value.toLocaleString('ru-RU',{maximumFractionDigits:digits})+'%';
}

export function kpiTone(value) {
    if (value == null) return 'missing';
    return value === 100 ? 'green' : value >= 98 ? 'yellow' : 'red';
}

export function kpiUrl(base, year, month = null, service = '') {
    const params = new URLSearchParams({year});
    if (month) params.set('month',month);
    if (service) params.set('service',service);
    return base+'?'+params;
}

