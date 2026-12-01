import { dateLabel } from './attendanceNumbers.js';

export const monthNames = ['Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь'];
export const shortMonth = month => monthNames[month - 1].slice(0, 3);
export const monthName = month => monthNames[month - 1];
export const unitOrder = (a, b) => String(a).localeCompare(String(b), 'ru', { numeric: true });

export function summary(rows) {
    const units = new Map();
    let plan = 0, unplanned = 0, fact = 0, known = 0;
    for (const row of rows) {
        units.set(row.unit, row.park);
        plan += row.plan;
        unplanned += row.unplanned;
        if (row.fact != null) { fact += row.fact; known++; }
    }
    return {
        park: rows.length ? [...units.values()].reduce((sum, n) => sum + n, 0) : null,
        plan: rows.length ? plan : null, unplanned: rows.length ? unplanned : null,
        fact: known ? fact : null, complete: known === rows.length, units: units.size,
    };
}
export function monthly(rows, year) {
    const groups = new Map();
    for (const row of rows) {
        if (!groups.has(row.month)) groups.set(row.month, []);
        groups.get(row.month).push(row);
    }
    return [...groups].sort(([a],[b]) => a-b).map(([month, entries]) => {
        const lastDay = new Date(Date.UTC(year, month, 0)).getUTCDate();
        const cutoff = entries.map(row => row.snapshot).filter(day => day && Number(day.slice(-2)) < lastDay).sort().at(-1);
        return { month, cutoff, ...summary(entries) };
    });
}
export function periodLabel(months, year) {
    if (!months.length) return 'Данные не представлены';
    const first = months[0].month, last = months.at(-1);
    if (last.cutoff) return monthName(first) + ' — ' + dateLabel(last.cutoff) + ' · ' + monthName(last.month).toLowerCase() + ' неполный';
    return monthName(first) + (first === last.month ? '' : ' — ' + monthName(last.month).toLowerCase()) + ' ' + year;
}
