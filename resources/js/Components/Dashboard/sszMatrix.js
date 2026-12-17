import { sszRatio } from './attendanceNumbers.js';

export function groupBy(rows, keyOf) {
    const groups = new Map();
    for (const row of rows) {
        const key = keyOf(row);
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(row);
    }
    return groups;
}

export const belowPlan = row => row.fact != null && row.plan != null && row.fact < row.plan;
export const ratio = row => sszRatio(row.fact, row.plan);

export function totals(rows) {
    if (!rows.length || rows.some(row => row.plan == null || row.fact == null)) return { plan: null, fact: null };
    return {
        plan: Number(rows.reduce((sum, row) => sum + row.plan, 0).toFixed(4)),
        fact: Number(rows.reduce((sum, row) => sum + row.fact, 0).toFixed(4)),
    };
}

export function linkSources(cells, records) {
    const key = row => row.date + '|' + row.unit;
    const sources = groupBy(records, key);
    return cells.map(cell => ({ ...cell, sources: sources.get(key(cell)) ?? [] }));
}

function categoryRows(cells) {
    const rows = [];
    for (const cell of cells) {
        const categories = new Map();
        for (const source of cell.sources) {
            for (const [name, plan, fact] of source.categories) {
                if (plan == null && fact == null) continue;
                if (!categories.has(name)) categories.set(name, { plans: new Set(), facts: new Set(), sources: [] });
                const category = categories.get(name);
                if (typeof plan === 'number') category.plans.add(plan);
                if (typeof fact === 'number') category.facts.add(fact);
                category.sources.push(source);
            }
        }
        for (const [name, item] of categories) {
            const conflict = item.plans.size > 1 || item.facts.size > 1;
            rows.push({ name, date: cell.date, unit: cell.unit, sources: item.sources,
                plan: conflict ? null : [...item.plans][0] ?? null, fact: conflict ? null : [...item.facts][0] ?? null });
        }
    }
    return rows;
}

export function matrixGroups(cells, byCategory) {
    const groups = byCategory ? groupBy(categoryRows(cells), row => row.name) : groupBy(cells, row => row.unit);
    return [...groups].map(([name, rows]) => {
        const dates = new Map();
        for (const [date, entries] of groupBy(rows, row => row.date)) {
            dates.set(date, { ...totals(entries), date, name, below: entries.some(belowPlan), sources: entries.flatMap(row => row.sources) });
        }
        return { name, dates, ...totals(rows) };
    });
}

export function compareValues(a, b, ascending) {
    if (a == null || b == null) return Number(a == null) - Number(b == null);
    const order = typeof a === 'string' ? a.localeCompare(b, 'ru', { numeric: true }) : a - b;
    return ascending ? order : -order;
}
