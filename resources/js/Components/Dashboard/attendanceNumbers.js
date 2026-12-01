const countFormat = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 4 });
export const count = value => value == null ? '—' : countFormat.format(value);

export function percent(actual, plan) {
    if (actual == null || !plan) return '—';
    if (actual === plan) return '100%';
    const raw = actual / plan * 100;
    let digits = 2;
    while (digits < 10 && Number(raw.toFixed(digits)) === 100) digits++;
    if (Number(raw.toFixed(digits)) === 100) return raw < 100 ? '<100%' : '>100%';
    return raw.toLocaleString('ru-RU', { maximumFractionDigits: digits }) + '%';
}

export function delta(actual, plan) {
    if (actual == null || plan == null) return '—';
    const diff = actual - plan;
    return (diff < 0 ? '−' : diff > 0 ? '+' : '') + count(Math.abs(diff)) + ' к плану';
}

export function heat(actual, plan) {
    if (actual == null || !plan) return 'var(--panel-soft)';
    const ratio = actual / plan;
    if (ratio === 1) return 'var(--ssz-green-soft)';
    const above = ratio > 1;
    const distance = Math.min(1, Math.abs(1 - ratio));
    const intensity = above ? 19 + distance * 37 : 16 + distance * 45;
    return `color-mix(in srgb, var(--ssz-${above ? 'teal' : 'amber'}-heat) ${Math.round(intensity)}%, var(--panel))`;
}

export function ratioColor(actual, plan) {
    if (actual == null || !plan) return 'var(--muted)';
    if (actual === plan) return 'var(--ssz-green)';
    return actual > plan ? 'var(--ssz-teal)' : 'var(--ssz-amber)';
}

export const dateLabel = date => date ? date.split('-').reverse().join('.') : '—';

export function attendanceUnit(name) {
    if (!name) return name;
    const label = name.trim().replace(/\s+/gu, ' ');
    const shop = /^(?:цех\s*№?\s*)?(\d+)$/iu.exec(label);
    if (shop) return 'Цех ' + Number(shop[1]);
    const section = /^(?:уч\.|участок)\s*№?\s*(\d+)$/iu.exec(label);
    if (section) return 'Участок ' + Number(section[1]);
    if (/^змз$/iu.test(label)) return 'ЗМЗ';
    return /^(ИЦ|Инструментальный цех)$/iu.test(label) ? 'ИЦ' : label;
}
