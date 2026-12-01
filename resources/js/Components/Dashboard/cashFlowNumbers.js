export const monthNames = ['Начало года','Январь','Февраль','Март','Апрель','Май','Июнь','Июль','Август','Сентябрь','Октябрь','Ноябрь','Декабрь'];
export const colors = ['#426fbe','#d29928','#008d75','#b4588f','#778b24','#8b66ca','#268fae','#b55d43','#5c7f58','#b85565'];
export const exact = new Intl.NumberFormat('ru-RU', {maximumFractionDigits:6});
const short = new Intl.NumberFormat('ru-RU', {maximumFractionDigits:2});
export const full = n => n == null ? '—' : exact.format(n) + ' тыс. ₽';
export function money(n) {
    if (n == null) return '—';
    const a = Math.abs(n);
    if (a >= 1e6) return short.format(n/1e6) + ' млрд ₽';
    if (a >= 1e3) return short.format(n/1e3) + ' млн ₽';
    return a >= 1 ? short.format(n) + ' тыс. ₽' : short.format(n*1000) + ' ₽';
}
export function axis(values) {
    const low = Math.min(0,...values), high = Math.max(0,...values);
    const target = (high-low || 1)/4, magnitude = 10 ** Math.floor(Math.log10(target));
    const step = ([1,2,2.5,5,10].find(n => n*magnitude >= target) || 10)*magnitude;
    return {min: Math.floor(low/step)*step, max: Math.ceil(high/step)*step || step, step};
}
