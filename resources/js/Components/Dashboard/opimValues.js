const timingOptions = {
    onTime: "В срок",
    early: "Ранее плана",
    late: "С отклонением"
};
const MONTHS = [
    "Январь",
    "Февраль",
    "Март",
    "Апрель",
    "Май",
    "Июнь",
    "Июль",
    "Август",
    "Сентябрь",
    "Октябрь",
    "Ноябрь",
    "Декабрь"
];
const SHORT = [
    "Янв",
    "Фев",
    "Мар",
    "Апр",
    "Май",
    "Июн",
    "Июл",
    "Авг",
    "Сен",
    "Окт",
    "Ноя",
    "Дек"
];
const DIMS = {
    status: "Состояние",
    customer: "Заказчик",
    subject: "Предмет договора",
    type: "Тип ГТД",
    principal: "Принадлежность",
    month: "Месяцы",
    planfact: "План–факт",
    performance: "Выполнение плана"
};
const MONEY = [
    "base",
    "vat",
    "advance"
];
const nf = new Intl.NumberFormat("ru-RU", {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
});
const pf = new Intl.NumberFormat("ru-RU", { maximumFractionDigits: 1 });
const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({
    "&": "&amp;",
    "<": "&lt;",
    ">": "&gt;",
    "\"": "&quot;",
    "'": "&#39;"
})[c]);
const attr = esc;
const currencyLabel = (c) => c === "USD" ? "$" : "₽";
const fullMoney = (n, c = "RUB") => n === null || n === undefined ? "—" : nf.format(n / 100) + " " + currencyLabel(c);
const percent = (n, d) => d ? pf.format(n / d * 100) + "%" : "—";
const sumMoney = (rows, key = "base") => rows.reduce((s, r) => s + (Number.isSafeInteger(r[key]) ? r[key] : 0), 0);
function compactMoney(n, c = "RUB", precision = 1) {
    if (n === null || n === undefined) return "—";
    const value = n / 100, a = Math.abs(value);
    const [scale, unit] = a >= 1e9 ? [1e9, " млрд"] : a >= 1e6 ? [1e6, " млн"] : a >= 1e3 ? [1e3, " тыс."] : [1, ""];
    return new Intl.NumberFormat("ru-RU", {
        minimumFractionDigits: scale >= 1e6 && precision === 3 ? 3 : 0,
        maximumFractionDigits: scale === 1 ? 2 : precision
    }).format(value / scale) + unit + " " + currencyLabel(c);
}
function moneyParts(rows, exact = false) {
    return ["RUB", "USD"].map((c) => {
        const a = rows.filter((r) => r.currency === c && r.base !== null);
        return a.length ? (exact ? fullMoney : compactMoney)(sumMoney(a), c) : "";
    }).filter(Boolean).join(" + ") || "—";
}
function dateParts(value) {
    if (value === null || value === undefined || value === "") return null;
    let year, month, day;
    const s = String(value).trim();
    if (/^\d{5}(?:\.\d+)?$/.test(s) && Number(s) > 2e4 && Number(s) < 1e5) {
        const d = new Date(Date.UTC(1899, 11, 30) + Math.floor(Number(s)) * 864e5);
        year = d.getUTCFullYear();
        month = d.getUTCMonth() + 1;
        day = d.getUTCDate();
    } else {
        let m = s.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(?:\b|T)/);
        if (m) {
            year = +m[1];
            month = +m[2];
            day = +m[3];
        } else {
            m = s.match(/^(\d{1,2})[.\/\-](\d{1,2})[.\/\-](\d{4}|\d{2})(?!\d)/);
            if (!m) return null;
            day = +m[1];
            month = +m[2];
            year = +m[3];
            if (year < 100) year += 2e3;
        }
    }
    const time = Date.UTC(year, month - 1, day), d = new Date(time);
    if (d.getUTCFullYear() !== year || d.getUTCMonth() + 1 !== month || d.getUTCDate() !== day) return null;
    return {
        year,
        month,
        day,
        time,
        key: year + "-" + String(month).padStart(2, "0")
    };
}
function planParts(value, reportYear) {
    const exact = dateParts(value);
    if (exact) return {
        ...exact,
        deadline: exact.time,
        kind: "date"
    };
    const s = String(value || "").trim().toLowerCase();
    const roots = [
        /январ/,
        /феврал/,
        /март/,
        /апрел/,
        /ма[йя]/,
        /июн/,
        /июл/,
        /август/,
        /сентябр/,
        /октябр/,
        /ноябр/,
        /декабр/
    ];
    const index = roots.findIndex((re) => re.test(s));
    if (index < 0) return null;
    const y = s.match(/\b(\d{4}|\d{2})\b/);
    let year = y ? +y[1] : reportYear;
    if (!year) return null;
    if (year < 100) year += 2e3;
    const month = index + 1, deadline = Date.UTC(year, month, 0);
    return {
        year,
        month,
        key: year + "-" + String(month).padStart(2, "0"),
        deadline,
        kind: "month"
    };
}
const monthLabel = (key) => /^\d{4}-\d{2}$/.test(key) ? MONTHS[Number(key.slice(-2)) - 1] + " " + key.slice(0, 4) : key;
function timing(row) {
    const plan = planParts(row.plan, row.reportYear), fact = dateParts(row.fact);
    if (!plan || !fact) return {
        code: row.fact && !fact ? "invalid" : !row.fact ? "pending" : "unknown",
        label: "—",
        plan,
        fact
    };
    const override = row.timingOverride314;
    if (override && timingOptions[override]) return {
        code: override,
        label: timingOptions[override],
        plan,
        fact,
        manual: true
    };
    if (fact.time > plan.deadline) return {
        code: "late",
        label: "С отклонением",
        plan,
        fact
    };
    const early = plan.kind === "month" ? fact.key < plan.key : fact.time < plan.deadline;
    return {
        code: early ? "early" : "onTime",
        label: early ? "Ранее плана" : "В срок",
        plan,
        fact
    };
}
function timingHtml(row) {
    const t = timing(row);
    if ([
        "pending",
        "unknown",
        "invalid"
    ].includes(t.code)) return "<span class=\"oc-timing-neutral\" data-tip=\"" + attr(t.code === "invalid" ? "Дата факта не распознана" : t.code === "pending" ? "Факт не заполнен" : "План не заполнен") + "\">—</span>";
    return "<span class=\"oc-timing\" data-tip=\"" + attr(t.label + (t.manual ? " · Вручную" : " · Авто") + " · план: " + row.plan + " · факт: " + row.fact) + "\"><span class=\"oc-timing-icon " + (t.code === "late" ? "oc-late" : "") + "\">✓</span><span>" + t.label + "</span></span>";
}
const done = (r) => [
    "onTime",
    "early",
    "late"
].includes(timing(r).code);
const defaultPanel = () => ({
    month: "all",
    basis: "plan",
    dim: "status",
    measure: "qty",
    currency: "all",
    filters: [],
    pfDetail: null,
    search: "",
    sortKey: "number",
    sortDesc: false
});
function groupKey(row, dim) {
    if (dim === "month") return planParts(row.plan, row.reportYear)?.key || "—";
    if (dim === "subject") {
        const s = String(row.subject || "").trim();
        return ["Восст.", "Восст. Рем."].includes(s) ? "Восстановительный ремонт" : s || "—";
    }
    return String(row[dim] || "").trim() || "—";
}
function groupLabel(key, dim) {
    if (dim === "month") return monthLabel(key);
    if (dim === "subject") return {
        "Рем.": "Ремонт",
        "Нов.": "Новый"
    }[key] || key;
    return key;
}
function grouped(rows, dim, measure, limit = true) {
    const map = new Map();
    for (const row of rows) {
        const key = groupKey(row, dim);
        if (!map.has(key)) map.set(key, {
            key,
            values: [key],
            rows: [],
            label: groupLabel(key, dim)
        });
        map.get(key).rows.push(row);
    }
    let groups = [...map.values()];
    for (const g of groups) {
        g.value = measure === "money" ? sumMoney(g.rows) : g.rows.length;
        g.count = g.rows.length;
        g.known = g.rows.filter((r) => r.base !== null).length;
    }
    if (dim === "month") groups.sort((a, b) => a.key === "—" ? 1 : b.key === "—" ? -1 : a.key.localeCompare(b.key));
    else groups.sort((a, b) => b.value - a.value || a.label.localeCompare(b.label, "ru"));
    if (limit && dim !== "month" && groups.length > 6) {
        const rest = groups.slice(5), rows = rest.flatMap((g) => g.rows);
        groups = groups.slice(0, 5).concat({
            key: "__other__",
            label: "Остальные · " + rest.length,
            values: rest.flatMap((g) => g.values),
            rows,
            value: rest.reduce((s, g) => s + g.value, 0),
            count: rows.length,
            known: rows.filter((r) => r.base !== null).length
        });
    }
    return groups;
}
function shareFor(value, denom, digits = 1) {
    return denom ? new Intl.NumberFormat("ru-RU", { maximumFractionDigits: digits }).format(value / denom * 100) + "%" : "—";
}
function colorFor(group, i, dim) {
    if ([
        "—",
        "-",
        ""
    ].includes(group.key)) return "var(--oc-missing)";
    if (dim === "month" && /^\d{4}-\d{2}$/.test(group.key)) return "var(--oc-month-" + Number(group.key.slice(-2)) + ")";
    if (group.key === "late") return "var(--oc-late)";
    if (group.key === "waiting") return "var(--oc-c5)";
    if (dim === "status") {
        const colors = {
            "реализовано": 0,
            "отгружено": 1,
            "готов к отгрузке": 2,
            "в производстве": 3,
            "на заводе": 4,
            "Ответ хранение": 6
        };
        if (Object.hasOwn(colors, group.key)) return "var(--oc-c" + colors[group.key] + ")";
    }
    return "var(--oc-c" + i % 6 + ")";
}
function sectorDash(part) {
    const visible = Math.max(0, part - Math.min(.5, part * .2));
    return visible + " " + (100 - visible);
}
function fitDonutCenter(center) {
    if (typeof document.createRange !== "function" || typeof globalThis.getComputedStyle !== "function") return;
    const width = center.clientWidth - 8, height = center.clientHeight - 8;
    if (width <= 0 || height <= 0) return;
    const lines = Array.from(center.querySelectorAll("[data-fit-text]"));
    if (!lines.length) return;
    const range = document.createRange();
    for (const line of lines) {
        const maximum = Number(line.getAttribute("data-fit-max")) || 24;
        line.style.fontSize = maximum + "px";
        range.selectNodeContents(line);
        const textWidth = range.getBoundingClientRect().width;
        if (textWidth > width) line.style.fontSize = Math.max(11, Math.floor(maximum * width / textWidth * 10) / 10) + "px";
    }
    const gap = parseFloat(globalThis.getComputedStyle(center).gap) || 0;
    const total = () => lines.reduce((sum, line) => sum + line.getBoundingClientRect().height, 0) + Math.max(0, lines.length - 1) * gap;
    const used = total();
    if (used > height) {
        const factor = Math.max(0, (height - Math.max(0, lines.length - 1) * gap) / (used - Math.max(0, lines.length - 1) * gap));
        for (const line of lines) {
            const size = parseFloat(line.style.fontSize);
            line.style.fontSize = Math.max(11, Math.floor(size * factor * 10) / 10) + "px";
        }
    }
}
export { MONTHS, SHORT, DIMS, MONEY, pf, esc, attr, currencyLabel, fullMoney, percent, sumMoney, compactMoney, moneyParts, dateParts, planParts, monthLabel, timing, timingHtml, done, defaultPanel, groupKey, groupLabel, grouped, shareFor, colorFor, sectorDash, fitDonutCenter };
