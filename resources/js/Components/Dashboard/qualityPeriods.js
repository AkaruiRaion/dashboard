import { dateLabel } from './attendanceNumbers.js';

const dayMs = 86400000;
const monthLabels = ['Янв', 'Фев', 'Мар', 'Апр', 'Май', 'Июн', 'Июл', 'Авг', 'Сен', 'Окт', 'Ноя', 'Дек'];
const shortDate = date => dateLabel(date).slice(0, 5);
const isoDate = time => new Date(time).toISOString().slice(0, 10);

export function spanDays(from, to) {
    return (Date.parse(to) - Date.parse(from)) / dayMs + 1;
}

export function intervals(from, to, kind, calendarWeeks = true) {
    if (!from || !to) return [];
    const result = [];
    const limit = Date.parse(to);
    for (let start = Date.parse(from); start <= limit;) {
        const date = new Date(start);
        let end = start;
        if (kind === 'month') {
            end = Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 1) - dayMs;
        } else if (kind === 'week') {
            const offset = calendarWeeks ? (date.getUTCDay() + 6) % 7 : 0;
            end += (6 - offset) * dayMs;
        }
        end = Math.min(end, limit);
        const first = isoDate(start);
        const last = isoDate(end);
        const label = kind === 'month' ? monthLabels[date.getUTCMonth()]
            : first === last ? shortDate(first) : shortDate(first) + '–' + shortDate(last);
        result.push({ from: first, to: last, label });
        start = end + dayMs;
    }
    return result;
}

export function matrixKind(period, from, to) {
    const span = spanDays(from, to);
    if (period === 'year' || period === 'quarter' || span > 40) return 'month';
    return span > 7 ? 'week' : 'day';
}

export function trendIntervals(period, from, to) {
    if (!from || !to) return [];
    const span = spanDays(from, to);
    if (period === 'year') return intervals(from, from.slice(0, 4) + '-12-31', 'month');
    const kind = span > 120 ? 'month' : period === 'quarter' || span > 35 ? 'week' : 'day';
    return intervals(from, to, kind, false);
}

export const within = (row, range) => row.act_date >= range.from && row.act_date <= range.to;
