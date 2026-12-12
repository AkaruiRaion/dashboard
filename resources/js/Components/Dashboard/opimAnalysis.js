import { SHORT, DIMS, MONEY, pf, esc, attr, currencyLabel, fullMoney, percent, sumMoney, compactMoney, moneyParts, dateParts, planParts, monthLabel, timing, timingHtml, done, groupKey, grouped, shareFor, colorFor, sectorDash } from "./opimValues.js";
import { dateLabel as fmt } from "./attendanceNumbers.js";
const intf = new Intl.NumberFormat('ru-RU', { maximumFractionDigits: 0 });

export function createOpimAnalysis(sheets, state) {
    function coreRows(index, ignoreDrill = false) {
        const p = state.panels[index];
        return sheets[index].rows.filter((r) => (p.currency === "all" || r.currency === p.currency) && (ignoreDrill || p.filters.every((f) => f.values.includes(groupKey(r, f.dim)))));
    }
    function periodRows(index, ignoreDrill = false) {
        const p = state.panels[index];
        return coreRows(index, ignoreDrill).filter((r) => matchesPeriod(p, p.basis === "plan" ? planParts(r.plan, r.reportYear) : dateParts(r.fact)));
    }
    function comparisonModel(index, currency = null) {
        return comparisonGroups(state.panels[index], coreRows(index).filter((r) => !currency || r.currency === currency));
    }
    function comparisonGroups(p, base) {
        let plans;
        const contextual = p.month !== "all" && p.basis === "fact";
        plans = base.filter((r) => planParts(r.plan, r.reportYear) && matchesPeriod(p, planParts(r.plan, r.reportYear), "plan"));
        const selectedFacts = contextual ? base.filter((r) => done(r) && matchesPeriod(p, dateParts(r.fact), "fact")) : [];
        const incoming = contextual ? selectedFacts.filter((r) => !matchesPeriod(p, planParts(r.plan, r.reportYear), "plan")) : [];
        const outgoing = contextual ? plans.filter((r) => done(r) && !matchesPeriod(p, dateParts(r.fact), "fact")) : [];
        const months = [...new Set(plans.map((r) => planParts(r.plan, r.reportYear).key).concat(contextual && /^\d{4}-\d{2}$/.test(p.month) ? [p.month] : [], incoming.map((r) => planParts(r.plan, r.reportYear).key), outgoing.map((r) => dateParts(r.fact).key)))].sort();
        const groups = months.map((month) => {
            const showPlan = !contextual || matchesPeriod(p, {
                key: month,
                kind: "month"
            }, "plan");
            const rows = showPlan ? plans.filter((r) => planParts(r.plan, r.reportYear).key === month) : [];
            const facts = !contextual ? rows.filter(done) : (showPlan ? rows.filter((r) => done(r) && matchesPeriod(p, dateParts(r.fact), "fact")) : incoming.filter((r) => planParts(r.plan, r.reportYear).key === month)).concat(outgoing.filter((r) => dateParts(r.fact).key === month));
            const onTime = facts.filter((r) => timing(r).code !== "late"), late = facts.filter((r) => timing(r).code === "late");
            const links = [...new Set(facts.map((r) => "план " + SHORT[planParts(r.plan, r.reportYear).month - 1] + " → факт " + SHORT[dateParts(r.fact).month - 1]))];
            return {
                month,
                rows,
                facts,
                onTime,
                late,
                showPlan,
                links,
                early: onTime.filter((r) => timing(r).code === "early")
            };
        });
        return {
            groups,
            plans,
            incoming,
            outgoing,
            periodFacts: selectedFacts,
            facts: groups.flatMap((g) => g.facts),
            mainFacts: groups.filter((g) => g.showPlan).flatMap((g) => g.facts),
            extraFacts: groups.filter((g) => !g.showPlan).flatMap((g) => g.facts),
            onTime: groups.flatMap((g) => g.onTime),
            late: groups.flatMap((g) => g.late),
            early: groups.flatMap((g) => g.early),
            unplanned: base.filter((r) => !planParts(r.plan, r.reportYear)).length
        };
    }
    function rowsFor(index, { ignoreDrill = false, ignorePeriod = false, ignoreComparison = false } = {}) {
        const p = state.panels[index];
        if (!ignoreComparison && p.dim === "planfact" && p.pfDetail) {
            const g = comparisonModel(index, p.pfDetail.currency).groups.find((g) => g.month === p.pfDetail.month);
            return g ? p.pfDetail.series === "plan" ? g.rows : p.pfDetail.series === "onTime" ? g.onTime : p.pfDetail.series === "late" ? g.late : g.facts : [];
        }
        const rows = ignorePeriod ? coreRows(index, ignoreDrill) : periodRows(index, ignoreDrill);
        return p.dim === "performance" ? rows.filter((r) => planParts(r.plan, r.reportYear)) : rows;
    }
    function sourcePeriod(index) {
        const p = state.panels[index];
        return p.month === "all" ? "Все позиции" : (p.basis === "plan" ? "План: " : "Факт: ") + periodLabel(p);
    }
    function dimsFor(index) {
        return [
            "status",
            "customer",
            sheets[index].kind === "gazprom" ? "type" : "subject",
            ...sheets[index].kind === "gazprom" ? ["principal"] : [],
            "month",
            "planfact",
            "performance"
        ];
    }
    function activeGroups(index, currency = null) {
        const p = state.panels[index];
        return grouped(rowsFor(index).filter((r) => !currency || r.currency === currency), p.dim, p.measure, !p.filters.some((f) => f.dim === p.dim && f.values.length > 1));
    }
    function denominator(index, currency = null) {
        const rows = periodRows(index, true).filter((r) => !currency || r.currency === currency);
        return state.panels[index].measure === "money" ? sumMoney(rows) : rows.length;
    }
    function ring(groups, center, sub, index, dim, denom, interactive = true) {
        let offset = 0;
        const circles = groups.map((g, i) => {
            if (g.value <= 0 || !denom) return "";
            const part = g.value / denom * 100, start = offset;
            offset += part;
            return "<circle class=\"oc-sector cursor-interaction\" cx=\"130\" cy=\"130\" r=\"110\" pathLength=\"100\" transform=\"rotate(-90 130 130)\" stroke=\"" + colorFor(g, i, dim) + "\" stroke-dasharray=\"" + sectorDash(part) + "\" stroke-dashoffset=\"" + -start + "\" " + (interactive ? "role=\"button\" tabindex=\"0\" data-action=\"slice\" data-panel=\"" + index + "\" data-group=\"" + i + "\"" : "") + " title=\"" + attr(g.label + ": " + g.count + " поз. · " + moneyParts(g.rows, true) + " · " + new Intl.NumberFormat("ru-RU", { maximumFractionDigits: 3 }).format(g.value / denom * 100) + "% от общего") + "\"></circle>";
        }).join("");
        return "<div class=\"oc-ring\"><svg viewBox=\"0 0 260 260\" role=\"img\" aria-label=\"" + attr(groups.map((g) => g.label + ": " + g.count).join("; ")) + "\"><circle class=\"oc-ring-track\" cx=\"130\" cy=\"130\" r=\"110\" fill=\"none\" stroke-width=\"24\"></circle>" + circles + "</svg><div class=\"oc-center\" data-donut-center><strong data-fit-text data-fit-max=\"34\">" + esc(center) + "</strong><span class=\"oc-small\" data-fit-text data-fit-max=\"12\">" + esc(sub) + "</span></div></div>";
    }
    function periodBounds(p) {
        const { month } = p;
        if (month === "all") return null;
        if (month === "custom") return [p.from, p.to];
        if (/^\d{4}$/.test(month)) return [month + "-01-01", month + "-12-31"];
        const quarter = month.match(/^(\d{4})-Q([1-4])$/);
        const year = Number(month.slice(0, 4)), first = quarter ? (Number(quarter[2]) - 1) * 3 + 1 : Number(month.slice(5));
        const last = quarter ? first + 2 : first;
        const pad = (n) => String(n).padStart(2, "0");
        return [year + "-" + pad(first) + "-01", year + "-" + pad(last) + "-" + pad(new Date(Date.UTC(year, last, 0)).getUTCDate())];
    }
    function matchesPeriod(p, value, basis = p.basis) {
        const bounds = periodBounds(p);
        if (!bounds) return true;
        if (!value) return false;
        const [from, to] = bounds;
        if (basis === "plan" && value.kind === "month") return value.key >= from.slice(0, 7) && value.key <= to.slice(0, 7);
        const day = new Date(value.time).toISOString().slice(0, 10);
        return day >= from && day <= to;
    }
    function periodLabel(p) {
        if (p.month === "custom") return fmt(p.from) + " — " + fmt(p.to);
        const quarter = p.month.match(/^(\d{4})-Q([1-4])$/);
        if (quarter) return quarter[2] + " квартал " + quarter[1];
        return p.month === "all" ? "Все позиции" : monthLabel(p.month);
    }
    function years(index) {
        return [...new Set([sheets[index].reportYear, ...sheets[index].rows.flatMap((r) => [planParts(r.plan, r.reportYear)?.year, dateParts(r.fact)?.year]).filter(Boolean)])].sort((a, b) => b - a);
    }
    function applyPeriod(index, values) {
        const p = state.panels[index];
        Object.assign(p, values, {
            filters: [],
            pfDetail: null,
            search: ""
        });
        if (p.dim === "records") p.dim = "status";
    }
    const registryFields = [
        ["customer", "Заказчик"],
        ["status", "Состояние"],
        ["month", "Месяц"]
    ];
    const registryKey = (r, key, p) => key === "month" ? (p.basis === "fact" ? dateParts(r.fact) : planParts(r.plan, r.reportYear))?.key || "—" : groupKey(r, key);
    const registryLabel = (key, value) => value === "—" ? "Не указано" : key === "month" ? monthLabel(value) : value;
    function registryCriteria(p) {
        return registryFields.flatMap(([key, label]) => p.registry?.[key] ? [label + ": " + registryLabel(key, p.registry[key])] : []);
    }
    function chartMarkup(index) {
        const p = state.panels[index];
        if (p.dim === "planfact") return comparisonMarkup(index);
        const rows = rowsFor(index);
        if (!rows.length) return "<div class=\"oc-empty\">По выбранным условиям позиций нет.</div>";
        if (p.dim === "records") return recordListMarkup(index, rows);
        if (p.measure === "money") return moneyChartsMarkup(index);
        const groups = activeGroups(index), denom = denominator(index), total = groups.reduce((sum, g) => sum + g.value, 0), unknown = rows.filter((r) => r.base === null).length;
        const legend = groups.map((g, i) => "<button type=\"button\" class=\"oc-legend-row cursor-interaction\" data-action=\"slice\" data-panel=\"" + index + "\" data-group=\"" + i + "\" title=\"" + attr(g.label + " · " + g.count + " поз. · " + moneyParts(g.rows, true) + " · " + shareFor(g.value, denom, 3) + " от общего") + "\"><span class=\"oc-dot\" style=\"--oc-color:" + colorFor(g, i, p.dim) + "\"></span><span class=\"oc-category\">" + esc(g.label) + "</span><span class=\"oc-legend-value\">" + g.count + " · " + shareFor(g.value, denom, p.filters.length ? 3 : 1) + "</span><span class=\"oc-legend-amount\">" + esc(moneyParts(g.rows, true)) + "</span></button>").join("");
        const selected = p.filters.length ? " Выбрано: " + shareFor(total, denom, 3) + "." : "";
        return "<p class=\"oc-context\">" + esc(DIMS[p.dim]) + " · " + (p.dim === "status" ? "снимок на " + fmt(sheets[index].asOf) : esc(sourcePeriod(index))) + "</p><div class=\"oc-ring-layout\">" + ring(groups, intf.format(total), p.filters.length ? "из " + denom : "позиций", index, p.dim, denom) + "<div class=\"oc-legend\">" + legend + "</div></div><p class=\"oc-caption\">Доли от общего: " + denom + " позиций." + selected + (unknown ? " Без суммы: " + unknown + " поз." : "") + "</p>";
    }
    function moneyChartsMarkup(index) {
        const p = state.panels[index], rows = rowsFor(index), currencies = ["RUB", "USD"].filter((c) => rows.some((r) => r.currency === c));
        const mainCurrency = currencies.includes("RUB") ? "RUB" : currencies[0];
        if (!mainCurrency) return "<div class=\"oc-empty\">По выбранным условиям позиций нет.</div>";
        const local = rows.filter((r) => r.currency === mainCurrency), groups = activeGroups(index, mainCurrency), denom = denominator(index, mainCurrency);
        const totalFor = (c) => {
            const list = rows.filter((r) => r.currency === c && r.base !== null);
            return list.length ? sumMoney(list) : null;
        };
        const rub = totalFor("RUB"), usd = totalFor("USD"), hasBoth = currencies.length === 2;
        const total = totalFor(mainCurrency), negative = local.some((r) => r.base < 0);
        let offset = 0;
        const sectors = groups.map((g, i) => {
            if (g.value <= 0 || !denom || negative) return "";
            const part = g.value / denom * 100, start = offset;
            offset += part;
            return "<circle class=\"oc-money-sector cursor-interaction\" role=\"button\" tabindex=\"0\" cx=\"130\" cy=\"130\" r=\"110\" pathLength=\"100\" transform=\"rotate(-90 130 130)\" stroke=\"" + colorFor(g, i, p.dim) + "\" stroke-dasharray=\"" + sectorDash(part) + "\" stroke-dashoffset=\"" + -start + "\" data-action=\"slice\" data-panel=\"" + index + "\" data-group=\"" + i + "\" data-money-currency=\"" + mainCurrency + "\" title=\"" + attr(g.label + " · " + g.count + " поз. · " + fullMoney(g.known ? g.value : null, mainCurrency) + " · " + shareFor(g.value, denom, 3)) + "\"></circle>";
        }).join("");
        const centerLine = (value, currency, secondary = false) => "<strong class=\"oc-donut-amount " + (secondary ? "oc-donut-secondary" : "") + "\" data-fit-text data-fit-max=\"" + (secondary ? 20 : 24) + "\" data-total-currency=\"" + currency + "\" title=\"" + attr(fullMoney(value, currency)) + "\">" + esc(compactMoney(value, currency)) + "</strong>";
        const center = "<div class=\"oc-money-center\" data-donut-center><span class=\"oc-small\" data-fit-text data-fit-max=\"12\">Стоимость без НДС</span>" + centerLine(total, mainCurrency) + (hasBoth ? centerLine(usd, "USD", true) : "") + "</div>";
        const legend = currencies.map((currency) => {
            const gs = activeGroups(index, currency), base = denominator(index, currency);
            return "<div class=\"oc-money-legend\" data-money-legend=\"" + currency + "\">" + (hasBoth ? "<h4>" + esc(currency === "RUB" ? "Рубли · ₽" : "Доллары · $") + "</h4>" : "") + gs.map((g, i) => "<button type=\"button\" class=\"oc-legend-row cursor-interaction\" data-action=\"slice\" data-panel=\"" + index + "\" data-group=\"" + i + "\" data-money-currency=\"" + currency + "\" title=\"" + attr(g.label + " · " + g.count + " поз. · " + fullMoney(g.known ? g.value : null, currency) + " · " + shareFor(g.value, base, 3)) + "\"><span class=\"oc-dot\" style=\"--oc-color:" + colorFor(g, i, p.dim) + "\"></span><span class=\"oc-category\">" + esc(g.label) + "</span><span class=\"oc-legend-value\">" + shareFor(g.value, base, p.filters.length ? 3 : 1) + "</span><span class=\"oc-legend-amount\">" + esc(g.known ? compactMoney(g.value, currency) : "—") + " · " + g.count + " поз.</span></button>").join("") + "</div>";
        }).join("");
        const unknown = rows.filter((r) => r.base === null).length;
        return "<p class=\"oc-context\">" + esc(DIMS[p.dim]) + " · " + esc(sourcePeriod(index)) + "</p><div class=\"oc-money-donut-layout\"><div class=\"oc-money-donut\" data-donut-currency=\"" + mainCurrency + "\"><svg viewBox=\"0 0 260 260\" role=\"img\" aria-label=\"" + attr(DIMS[p.dim] + ": " + currencies.map((c) => fullMoney(totalFor(c), c)).join("; ")) + "\"><circle class=\"oc-ring-track\" cx=\"130\" cy=\"130\" r=\"110\" fill=\"none\" stroke-width=\"24\"></circle>" + sectors + "</svg>" + center + "</div><div class=\"oc-money-legend-list\">" + legend + "</div></div><p class=\"oc-caption\">" + (hasBoth ? "Секторы — стоимость в ₽ · $ — отдельный итог." : currencyLabel(mainCurrency) + " · доли от стоимости выбранного периода.") + (negative ? " Отрицательные суммы доступны в реестре." : "") + (unknown ? " Без суммы: " + unknown + " поз." : "") + "</p>";
    }
    function comparisonMarkup(index, currency = null) {
        const p = state.panels[index];
        if (p.measure === "money" && !currency) {
            const currencies = ["RUB", "USD"].filter((c) => coreRows(index).some((r) => r.currency === c));
            return currencies.map((c) => "<section class=\"oc-currency-section\" data-comparison-currency=\"" + c + "\"><h4>" + esc(c === "RUB" ? "Рубли · ₽" : "Доллары · $") + "</h4>" + comparisonMarkup(index, c) + "</section>").join("");
        }
        const m = comparisonModel(index, currency), unitCurrency = currency || p.currency, scopeAttr = currency ? " data-money-currency=\"" + currency + "\"" : "";
        const metric = (rows) => p.measure === "money" ? sumMoney(rows) : rows.length;
        const contextual = p.basis === "fact" && p.month !== "all";
        const data = m.groups.map((g) => ({
            ...g,
            plan: metric(g.rows),
            fact: metric(g.facts),
            good: metric(g.onTime),
            bad: metric(g.late)
        }));
        const maxRaw = Math.max(1, ...data.map((d) => Math.max(d.showPlan ? d.plan : 0, d.fact))), max = p.measure === "qty" ? Math.ceil(maxRaw / 4) * 4 : maxRaw * 1.12;
        const unit = p.measure === "qty" ? 1 : max / 100 >= 1e9 ? 1e11 : max / 100 >= 1e6 ? 1e8 : max / 100 >= 1e3 ? 1e5 : 100;
        const unitLabel = p.measure === "qty" ? "шт." : (unit === 1e11 ? "млрд " : unit === 1e8 ? "млн " : unit === 1e5 ? "тыс. " : "") + currencyLabel(unitCurrency);
        const grid = [
            0,
            1,
            2,
            3,
            4
        ].map((i) => "<span class=\"oc-gridline\" style=\"top:" + (100 - i * 25) + "%\"></span><span class=\"oc-y-label\" style=\"top:" + (100 - i * 25) + "%\">" + pf.format(max * i / 4 / unit) + "</span>").join("");
        const cols = data.map((d) => {
            const selected = p.pfDetail?.month === d.month && (p.pfDetail.currency || null) === (currency || null);
            const text = (n) => p.measure === "qty" ? n + " шт." : fullMoney(n, unitCurrency);
            const tooltip = monthLabel(d.month) + ": " + (d.showPlan ? "план " + text(d.plan) + ", " : "") + "факт " + text(d.fact) + (contextual ? ". " + (d.showPlan ? "Факт выбранного месяца." : d.links.join("; ")) : ". Досрочный факт учтён в месяце плана.");
            const planColumn = d.showPlan ? "<span class=\"oc-column\" data-action=\"pf-select\" data-panel=\"" + index + "\"" + scopeAttr + " data-month=\"" + d.month + "\" data-series=\"plan\" style=\"--oc-height:" + d.plan / max * 100 + "%\"><span class=\"oc-column-value\">" + (p.measure === "qty" ? d.plan : "") + "</span></span>" : "";
            return "<button type=\"button\" class=\"oc-month cursor-interaction\" data-action=\"pf-select\" data-panel=\"" + index + "\"" + scopeAttr + " data-month=\"" + d.month + "\" data-series=\"" + (d.showPlan ? "plan" : "fact") + "\" data-extra=\"" + !d.showPlan + "\" aria-pressed=\"" + selected + "\" aria-label=\"" + attr(tooltip) + "\" title=\"" + attr(tooltip) + "\"><span class=\"oc-column-pair\">" + planColumn + "<span class=\"oc-column oc-fact\" data-action=\"pf-select\" data-panel=\"" + index + "\"" + scopeAttr + " data-month=\"" + d.month + "\" data-series=\"fact\" style=\"--oc-height:" + d.fact / max * 100 + "%\"><span class=\"oc-stack\"><span class=\"oc-stack-good\" style=\"--oc-share:" + (d.fact ? d.good / d.fact * 100 : 0) + "%\"></span><span class=\"oc-stack-late\" style=\"--oc-share:" + (d.fact ? d.bad / d.fact * 100 : 0) + "%\"></span></span><span class=\"oc-column-value\">" + (p.measure === "qty" ? d.fact : "") + "</span></span></span><span class=\"oc-month-label\">" + SHORT[Number(d.month.slice(-2)) - 1] + "</span>" + (d.showPlan ? "" : "<span class=\"oc-extra-label\">" + esc(d.links.join(" · ")) + "</span>") + "</button>";
        }).join("");
        const moneyMode = p.measure === "money", suffix = moneyMode ? "" : ", шт.";
        const summaryValue = (rows) => moneyMode ? fullMoney(metric(rows), unitCurrency) : rows.length;
        const summary = contextual ? "<div><p class=\"oc-small\">План выбранного месяца" + suffix + "</p><strong>" + summaryValue(m.plans) + "</strong></div><div><p class=\"oc-small\">Факт этого месяца по его плану" + suffix + "</p><strong>" + summaryValue(m.mainFacts) + "</strong></div><div><p class=\"oc-small\">Связанные позиции других месяцев" + suffix + "</p><strong>" + summaryValue(m.extraFacts) + "</strong></div>" : "<div><p class=\"oc-small\">План" + suffix + "</p><strong>" + summaryValue(m.plans) + "</strong></div><div><p class=\"oc-small\">Факт" + suffix + "</p><strong>" + summaryValue(m.facts) + "</strong></div><div><p class=\"oc-small\">В срок / с отклонением, шт.</p><strong>" + m.onTime.length + " / " + m.late.length + "</strong></div>";
        const caption = contextual ? "Факт за " + esc(periodLabel(p)) + ": " + m.periodFacts.length + " поз." + (m.incoming.length ? " Из них по планам других месяцев: " + m.incoming.length + "." : "") + (m.outgoing.length ? " Выполнение плана выбранного месяца в другие месяцы: " + m.outgoing.length + " поз." : "") : "Факт отнесён к месяцу плана. Досрочное выполнение включено в зелёную часть.";
        return "<div class=\"oc-summary " + (moneyMode ? "oc-summary-money" : "") + "\">" + summary + "</div><div class=\"oc-keys\"><span class=\"oc-key\"><span></span>План</span><span class=\"oc-key\"><span class=\"oc-good\"></span>В срок или ранее</span><span class=\"oc-key\"><span class=\"oc-late\"></span>Позднее плана</span></div><p class=\"oc-context\">" + (contextual ? "Месяц плана и связанные месяцы факта" : "Месяц плана") + " · " + esc(unitLabel) + "</p>" + (data.length ? "<div class=\"oc-pf-scroll\"><div class=\"oc-pf\"><div class=\"oc-pf-grid\">" + grid + "</div><div class=\"oc-months\">" + cols + "</div></div></div>" : "<div class=\"oc-empty\">Нет позиций с планом для выбранного периода.</div>") + "<p class=\"oc-caption\">" + caption + (p.measure === "money" ? " В деньгах — стоимость позиций." : "") + (m.unplanned ? " В реестре без месяца плана: " + m.unplanned + " поз." : "") + "</p>" + pfDetailMarkup(index, m, currency);
    }
    function pfDetailMarkup(index, model, currency = null) {
        const p = state.panels[index];
        if (!p.pfDetail || (p.pfDetail.currency || null) !== (currency || null)) return "";
        const g = model.groups.find((g) => g.month === p.pfDetail.month);
        if (!g) return "";
        const rows = p.pfDetail.series === "plan" ? g.rows : p.pfDetail.series === "onTime" ? g.onTime : p.pfDetail.series === "late" ? g.late : g.facts;
        const label = {
            plan: "Плановые позиции",
            fact: "Фактически выполнено",
            onTime: "В срок или ранее",
            late: "С отклонением"
        }[p.pfDetail.series];
        return "<section class=\"oc-pf-detail\"><div class=\"oc-detail-top\"><div><h4>" + esc(monthLabel(g.month)) + " · " + label + "</h4><p class=\"oc-small\">" + rows.length + " поз. · фактические даты сохранены</p></div><button type=\"button\" class=\"oc-link cursor-interaction\" data-action=\"pf-clear\" data-panel=\"" + index + "\">Снять выбор</button></div>" + (rows.length ? "<div class=\"oc-mini-scroll\"><table class=\"oc-mini\"><thead><tr><th>Двигатель</th><th>План</th><th>Факт</th><th>Срок</th></tr></thead><tbody>" + rows.map((r) => "<tr><td><button type=\"button\" class=\"oc-record-link cursor-interaction\" data-action=\"record\" data-panel=\"" + index + "\" data-id=\"" + attr(r.id) + "\">" + esc(r.engine) + "</button></td><td>" + esc(r.plan || "—") + "</td><td>" + esc(r.fact || "—") + "</td><td>" + timingHtml(r) + "</td></tr>").join("") + "</tbody></table></div>" : "<p class=\"oc-small\">Факт для этих позиций не заполнен.</p>") + "</section>";
    }
    function recordListMarkup(index, rows) {
        return "<h4>Позиции выбранной группы</h4><div class=\"oc-record-list\">" + rows.map((r) => "<button type=\"button\" class=\"oc-record-item cursor-interaction\" data-action=\"record\" data-panel=\"" + index + "\" data-id=\"" + attr(r.id) + "\"><span>" + esc(r.engine) + "<span class=\"oc-legend-amount\">" + esc(r.contract || r.spec || "—") + "</span></span><span>" + esc(compactMoney(r.base, r.currency)) + " →</span></button>").join("") + "</div>";
    }
    function registryRows(index) {
        const p = state.panels[index], q = p.search.trim().toLowerCase();
        const rows = rowsFor(index).filter((r) => Object.entries(p.registry || {}).every(([k, v]) => !v || registryKey(r, k, p) === v)).filter((r) => !q || sheets[index].fields.some(([key]) => String(key === "timing" ? timing(r).label : r[key] ?? "").toLowerCase().includes(q)));
        const key = p.sortKey;
        const value = (r) => key === "timing" ? timing(r).label : planParts(r[key], r.reportYear)?.deadline && ["plan"].includes(key) ? planParts(r[key], r.reportYear).deadline : [
            "fact",
            "arrival",
            "delivery",
            "release"
        ].includes(key) && dateParts(r[key]) ? dateParts(r[key]).time : r[key];
        rows.sort((a, b) => {
            const av = value(a), bv = value(b), ae = av === null || av === undefined || av === "", be = bv === null || bv === undefined || bv === "";
            if (ae || be) return ae === be ? 0 : ae ? 1 : -1;
            const cmp = typeof av === "number" && typeof bv === "number" ? av - bv : String(av).localeCompare(String(bv), "ru", { numeric: true });
            return p.sortDesc ? -cmp : cmp;
        });
        return rows;
    }
    function selectGroup(index, groupIndex, currency = null) {
        const p = state.panels[index], g = activeGroups(index, currency)[groupIndex];
        if (!g) return;
        const previous = p.dim;
        if (currency && p.currency === "all" && !p.filters.some((f) => f.dim === "currency")) p.filters.push({
            dim: "currency",
            values: [currency],
            label: currencyLabel(currency),
            previous
        });
        p.filters.push({
            dim: previous,
            values: g.values,
            label: g.label,
            previous
        });
        p.pfDetail = null;
        state.active = index;
        if (g.key === "__other__") {
            p.dim = previous;
            return;
        }
        const rows = rowsFor(index), used = new Set(p.filters.map((f) => f.dim));
        const priority = previous === "month" ? [
            "customer",
            sheets[index].kind === "gazprom" ? "type" : "subject",
            "status"
        ] : [
            "customer",
            sheets[index].kind === "gazprom" ? "type" : "subject",
            "status",
            "month"
        ];
        p.dim = p.filters.filter((f) => f.dim !== "currency").length >= 2 ? "records" : priority.find((d) => !used.has(d) && new Set(rows.map((r) => groupKey(r, d))).size > 1) || "records";
    }
    function exportChartSeries(rows, planFact = false) {
        const currencies = [["RUB", "₽"], ["USD", "$"]].filter(([code]) => rows.some((r) => r.currency === code));
        return currencies.map(([code, symbol]) => {
            const usd = code === "USD";
            const series = planFact ? [{
                name: "План",
                value: usd ? 9 : 4,
                count: usd ? 8 : 3,
                color: "4A78B5"
            }, {
                name: "Факт",
                value: usd ? 11 : 6,
                count: usd ? 10 : 5,
                color: "087C67"
            }] : [{
                name: "Стоимость без НДС",
                value: usd ? 6 : 4,
                count: usd ? 5 : 3,
                color: "4A78B5"
            }];
            return {
                currency: symbol,
                series
            };
        });
    }
    function exportBreakdown(rows, denominator) {
        const rub = rows.filter((r) => r.currency === "RUB"), usd = rows.filter((r) => r.currency === "USD");
        return [
            rows.length,
            denominator ? rows.length / denominator : null,
            rub.length,
            sumMoney(rub) / 100,
            usd.length,
            sumMoney(usd) / 100
        ];
    }
    async function downloadReport() {
        const i = state.active, t = sheets[i], p = state.panels[i], rows = registryRows(i);
        const criteria = [
            t.name,
            sourcePeriod(i),
            p.currency === "all" ? "Все валюты" : currencyLabel(p.currency),
            ...p.filters.map((f) => f.label),
            ...registryCriteria(p),
            p.pfDetail ? monthLabel(p.pfDetail.month) + " · " + p.pfDetail.series : "",
            p.search ? "Поиск: " + p.search : ""
        ].filter(Boolean).join(" · ");
        const worksheets = [{
            name: "Реестр",
            header: 4,
            money: t.fields.flatMap(([k], j) => MONEY.includes(k) ? [j] : []),
            rows: [
                ["ОПиМ · реестр договоров"],
                [criteria],
                ["Позиций в выборке", rows.length],
                t.fields.map(([, l]) => l),
                ...rows.map((r) => t.fields.map(([k]) => k === "timing" ? timing(r).label : MONEY.includes(k) ? r[k] === null ? null : r[k] / 100 : r[k] ?? null))
            ]
        }];
        const breakdown = [
            "Позиций",
            "Доля позиций",
            "Позиций в ₽",
            "Стоимость, ₽",
            "Позиций в $",
            "Стоимость, $"
        ];
        const charts = exportChartSeries(rows);
        for (const dim of dimsFor(i).filter((d) => !["planfact", "performance"].includes(d))) {
            const gs = grouped(rows, dim, "qty", false);
            worksheets.push({
                name: DIMS[dim],
                header: 3,
                money: [4, 6],
                percent: [2],
                charts,
                rows: [
                    [criteria],
                    ["Знаменатель долей, позиций", rows.length],
                    [DIMS[dim], ...breakdown],
                    ...gs.map((g) => [g.label, ...exportBreakdown(g.rows, rows.length)])
                ]
            });
        }
        const comparison = comparisonGroups(p, rows);
        const pfRows = comparison.groups.map(({ month, rows: plan, facts: fact, showPlan }) => {
            const pairs = (code) => [plan, fact].flatMap((group, j) => {
                const selected = group.filter((r) => r.currency === code);
                return j === 0 && !showPlan ? [null, null] : [selected.length, sumMoney(selected) / 100];
            });
            return [
                monthLabel(month),
                showPlan ? plan.length : null,
                fact.length,
                ...pairs("RUB"),
                plan.length ? fact.length / plan.length : null,
                ...pairs("USD")
            ];
        });
        worksheets.push({
            name: "План-факт",
            header: 3,
            money: [
                4,
                6,
                9,
                11
            ],
            percent: [7],
            charts: exportChartSeries(rows, true),
            rows: [
                [criteria],
                ["План и факт рассчитаны по позициям выгруженного реестра."],
                [
                    "Месяц",
                    "План, позиций",
                    "Факт, позиций",
                    "План, поз. в ₽",
                    "План, ₽",
                    "Факт, поз. в ₽",
                    "Факт, ₽",
                    "Факт / план",
                    "План, поз. в $",
                    "План, $",
                    "Факт, поз. в $",
                    "Факт, $"
                ],
                ...pfRows
            ]
        });
        const planned = rows.filter((r) => planParts(r.plan, r.reportYear));
        const statuses = [
            ["В срок", "onTime"],
            ["Ранее плана", "early"],
            ["С отклонением", "late"],
            ["Без подтверждённого факта", "pending"]
        ];
        const performance = statuses.map(([label, code]) => {
            const group = planned.filter((r) => code === "pending" ? !done(r) : timing(r).code === code);
            return [label, ...exportBreakdown(group, planned.length)];
        });
        worksheets.push({
            name: "Выполнение плана",
            header: 3,
            money: [4, 6],
            percent: [2],
            charts: exportChartSeries(planned),
            rows: [
                [criteria],
                ["Знаменатель долей, позиций с планом", planned.length],
                ["Исполнение", ...breakdown],
                ...performance
            ]
        });
        const { workbookBlob } = await import("./opimWorkbook.js");
        const blob = workbookBlob(worksheets), url = URL.createObjectURL(blob), link = document.createElement("a");
        link.href = url;
        link.download = "ОПиМ — " + t.name + ".xlsx";
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 6e4);
    }
    return {
        rowsFor,
        dimsFor,
        coreRows,
        comparisonModel,
        chartMarkup,
        selectGroup,
        registryRows,
        registryKey,
        registryLabel,
        registryFields,
        applyPeriod,
        years,
        sourcePeriod,
        downloadReport
    };
}
