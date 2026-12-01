export function monthLabel(month) {
    const date = new Date(month + '-01T00:00:00Z');
    const label = date.toLocaleDateString('ru-RU', { month: 'long', timeZone: 'UTC' });
    return label[0].toUpperCase() + label.slice(1) + ' ' + month.slice(0, 4);
}

export function totals(rows) {
    let plan = 0, fact = null, timely = 0;
    let complete = rows.length > 0;
    for (const row of rows) {
        plan += row.plan;
        if (row.fact != null) fact = (fact ?? 0) + row.fact;
        const onDate = row.actual_date && row.actual_date <= row.planned_date;
        if (onDate) timely += row.fact ?? 0;
        if (!onDate || row.fact == null || row.fact < row.plan) complete = false;
    }
    const status = complete ? '✓ Выполнено в срок' : timely ? '✓ Выполнено в срок · ' + timely + ' шт.' : '';
    return { plan, fact, complete, status };
}

export function groups(rows, field) {
    const grouped = new Map();
    for (const row of rows) {
        const key = row[field];
        if (!grouped.has(key)) grouped.set(key, []);
        grouped.get(key).push(row);
    }
    return [...grouped].map(([key, entries]) => ({ key, rows: entries, ...totals(entries) }));
}

export function scaleTicks(maximum) {
    const step = Math.max(1, Math.ceil(maximum / 25));
    return Array.from({length: Math.floor(maximum / step) + 1}, (_, i) => i * step);
}
