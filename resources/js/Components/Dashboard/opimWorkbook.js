export function workbookBlob(sheets) {
    const ns = "http://schemas.openxmlformats.org/";
    const main = ns + "spreadsheetml/2006/main", rel = ns + "officeDocument/2006/relationships", pkg = ns + "package/2006/";
    const decl = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>";
    const escXml = (x) => String(x).replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F]/g, "").replace(/[&<>"']/g, (c) => ({
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        "\"": "&quot;",
        "'": "&apos;"
    })[c]);
    const col = (i) => {
        let out = "";
        for (i++; i > 0; i = Math.floor((i - 1) / 26)) out = String.fromCharCode(65 + (i - 1) % 26) + out;
        return out;
    };
    const files = {};
    const add = (p, s) => files[p] = decl + s;
    const relationship = (id, type, target) => `<Relationship Id="rId${id}" Type="${rel}/${type}" Target="${target}"/>`;
    const relationships = (p, items) => add(p, `<Relationships xmlns="${pkg}relationships">${items.join("")}</Relationships>`);
    const overrides = [];
    const ct = (file, kind) => overrides.push(`<Override PartName="/${file}" ContentType="application/vnd.openxmlformats-officedocument.${kind}+xml"/>`);
    relationships("_rels/.rels", [relationship(1, "officeDocument", "xl/workbook.xml")]);
    ct("xl/workbook.xml", "spreadsheetml.sheet.main");
    ct("xl/styles.xml", "spreadsheetml.styles");
    add("xl/styles.xml", `<styleSheet xmlns="${main}"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf xfId="0"/><xf xfId="0" fontId="1" applyFont="1"/><xf xfId="0" numFmtId="4" applyNumberFormat="1"/><xf xfId="0" numFmtId="10" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>`);
    add("xl/workbook.xml", `<workbook xmlns="${main}" xmlns:r="${rel}"><sheets>${sheets.map((s, i) => `<sheet name="${escXml(s.name)}" sheetId="${i + 1}" r:id="rId${i + 1}"/>`).join("")}</sheets><calcPr calcMode="auto" fullCalcOnLoad="1"/></workbook>`);
    relationships("xl/_rels/workbook.xml.rels", [...sheets.map((_, i) => relationship(i + 1, "worksheet", `worksheets/sheet${i + 1}.xml`)), relationship(sheets.length + 1, "styles", "styles.xml")]);
    for (const [index, s] of sheets.entries()) {
        const id = index + 1, header = s.header || 1;
        ct(`xl/worksheets/sheet${id}.xml`, "spreadsheetml.worksheet");
        const widths = s.rows[header - 1].map((v, j) => `<col min="${j + 1}" max="${j + 1}" width="${Math.max(14, Math.min(42, String(v).length + 5))}" customWidth="1"/>`).join("");
        const xmlRows = s.rows.map((row, i) => `<row r="${i + 1}">${row.map((v, j) => {
            if (v === null || v === undefined || v === "") return "";
            const address = col(j) + (i + 1), style = i + 1 === header ? 1 : s.money?.includes(j) ? 2 : s.percent?.includes(j) ? 3 : 0;
            if (v?.formula) return `<c r="${address}" s="${style}"><f>${escXml(v.formula)}</f>${typeof v.value === "number" ? "<v>" + v.value + "</v>" : ""}</c>`;
            return typeof v === "number" && Number.isFinite(v) ? `<c r="${address}" s="${style}"><v>${v}</v></c>` : `<c r="${address}" s="${style}" t="inlineStr"><is><t xml:space="preserve">${escXml(v)}</t></is></c>`;
        }).join("")}</row>`).join("");
        const body = s.rows.slice(header), batchSize = 12;
        const charts = (s.charts || []).flatMap((spec) => Array.from({ length: Math.ceil(body.length / batchSize) }, (_, i) => ({
            ...spec,
            offset: i * batchSize,
            points: body.slice(i * batchSize, (i + 1) * batchSize)
        })));
        add(`xl/worksheets/sheet${id}.xml`, `<worksheet xmlns="${main}" xmlns:r="${rel}"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0"><pane ySplit="${header}" topLeftCell="A${header + 1}" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>${widths}</cols><sheetData>${xmlRows}</sheetData>${body.length ? `<autoFilter ref="A${header}:${col(s.rows[header - 1].length - 1)}${s.rows.length}"/>` : ""}<pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>${charts.length ? "<drawing r:id=\"rId1\"/>" : ""}</worksheet>`);
        if (!charts.length) continue;
        const drawing = `xl/drawings/drawing${id}.xml`;
        ct(drawing, "drawing");
        relationships(`xl/worksheets/_rels/sheet${id}.xml.rels`, [relationship(1, "drawing", `../drawings/drawing${id}.xml`)]);
        relationships(`xl/drawings/_rels/drawing${id}.xml.rels`, charts.map((_, i) => relationship(i + 1, "chart", `../charts/chart${id}_${i + 1}.xml`)));
        const pos = (row, col) => `<xdr:col>${col}</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>${row}</xdr:row><xdr:rowOff>0</xdr:rowOff>`;
        const anchors = charts.map((_, i) => {
            const start = s.rows.length + 1 + i * 28;
            return `<xdr:twoCellAnchor><xdr:from>${pos(start, 0)}</xdr:from><xdr:to>${pos(start + 27, Math.max(7, s.rows[header - 1].length))}</xdr:to><xdr:graphicFrame><xdr:nvGraphicFramePr><xdr:cNvPr id="${i + 2}" name="Диаграмма ${i + 1}"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr><xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm><a:graphic><a:graphicData uri="${ns}drawingml/2006/chart"><c:chart xmlns:c="${ns}drawingml/2006/chart" xmlns:r="${rel}" r:id="rId${i + 1}"/></a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>`;
        }).join("");
        add(drawing, `<xdr:wsDr xmlns:xdr="${ns}drawingml/2006/spreadsheetDrawing" xmlns:a="${ns}drawingml/2006/main">${anchors}</xdr:wsDr>`);
        const cache = (tag, values) => `<c:${tag}>${tag === "numCache" ? "<c:formatCode>#,##0</c:formatCode>" : ""}<c:ptCount val="${values.length}"/>${values.map((v, i) => v == null ? "" : `<c:pt idx="${i}"><c:v>${escXml(v)}</c:v></c:pt>`).join("")}</c:${tag}>`;
        const richText = (label) => `<c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:r><a:t>${escXml(label)}</a:t></a:r></a:p></c:rich></c:tx>`;
        const title = (label) => `<c:title>${richText(label)}<c:overlay val="0"/></c:title>`;
        const labelOptions = "<c:dLblPos val=\"outEnd\"/><c:showLegendKey val=\"0\"/><c:showVal val=\"0\"/><c:showCatName val=\"0\"/><c:showSerName val=\"0\"/><c:showPercent val=\"0\"/><c:showBubbleSize val=\"0\"/>";
        for (const [index, spec] of charts.entries()) {
            const chart = `xl/charts/chart${id}_${index + 1}.xml`, first = header + 1 + spec.offset, last = first + spec.points.length - 1;
            ct(chart, "drawingml.chart");
            const cell = (j, row) => "$" + col(j) + "$" + row;
            const ref = (j, from = first, to = last) => escXml("'" + s.name.replace(/'/g, "''") + "'!" + cell(j, from) + (from === to ? "" : ":" + cell(j, to)));
            const series = spec.series.map(({ name, value, count, color }, i) => {
                const labels = spec.points.map((r, j) => r[count] > 0 ? `<c:dLbl><c:idx val="${j}"/>${richText(r[count])}${labelOptions}</c:dLbl>` : "").join("");
                return `<c:ser><c:idx val="${i}"/><c:order val="${i}"/><c:tx><c:v>${escXml(name)}</c:v></c:tx><c:spPr><a:solidFill><a:srgbClr val="${color}"/></a:solidFill></c:spPr><c:dLbls>${labels}${labelOptions}</c:dLbls><c:cat><c:strRef><c:f>${ref(0)}</c:f>${cache("strCache", spec.points.map((r) => r[0]))}</c:strRef></c:cat><c:val><c:numRef><c:f>${ref(value)}</c:f>${cache("numCache", spec.points.map((r) => r[value]))}</c:numRef></c:val></c:ser>`;
            }).join("");
            const caption = s.name + " · " + spec.currency + " · над столбцами число позиций";
            const legend = spec.series.length > 1 ? "<c:legend><c:legendPos val=\"b\"/><c:layout/><c:overlay val=\"0\"/></c:legend>" : "";
            add(chart, `<c:chartSpace xmlns:c="${ns}drawingml/2006/chart" xmlns:a="${ns}drawingml/2006/main"><c:chart>${title(caption)}<c:plotArea><c:layout/><c:barChart><c:barDir val="col"/><c:grouping val="clustered"/><c:varyColors val="0"/>${series}<c:gapWidth val="90"/><c:overlap val="0"/><c:axId val="100"/><c:axId val="101"/></c:barChart><c:catAx><c:axId val="100"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/><c:tickLblPos val="low"/><c:crossAx val="101"/><c:crosses val="autoZero"/><c:lblAlgn val="ctr"/><c:tickLblSkip val="1"/></c:catAx><c:valAx><c:axId val="101"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:majorGridlines/>${title("Стоимость без НДС, " + spec.currency)}<c:numFmt formatCode="#,##0" sourceLinked="0"/><c:tickLblPos val="low"/><c:crossAx val="100"/><c:crosses val="autoZero"/><c:crossBetween val="between"/></c:valAx></c:plotArea>${legend}<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart></c:chartSpace>`);
        }
    }
    add("[Content_Types].xml", `<Types xmlns="${pkg}content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>${overrides.join("")}</Types>`);
    const enc = new TextEncoder(), local = [], central = [];
    const crc = (bytes) => {
        let n = 4294967295;
        for (const b of bytes) {
            n ^= b;
            for (let i = 0; i < 8; i++) n = n >>> 1 ^ (n & 1 ? 3988292384 : 0);
        }
        return (n ^ 4294967295) >>> 0;
    };
    const header = (size, fields) => {
        const a = new Uint8Array(size), d = new DataView(a.buffer);
        for (const [off, value, bits] of fields) bits === 32 ? d.setUint32(off, value, true) : d.setUint16(off, value, true);
        return a;
    };
    let offset = 0, length = 0;
    for (const [path, content] of Object.entries(files)) {
        const name = enc.encode(path), bytes = enc.encode(content), check = crc(bytes);
        local.push(header(30, [
            [
                0,
                67324752,
                32
            ],
            [4, 20],
            [
                14,
                check,
                32
            ],
            [
                18,
                bytes.length,
                32
            ],
            [
                22,
                bytes.length,
                32
            ],
            [26, name.length]
        ]), name, bytes);
        central.push(header(46, [
            [
                0,
                33639248,
                32
            ],
            [4, 20],
            [6, 20],
            [
                16,
                check,
                32
            ],
            [
                20,
                bytes.length,
                32
            ],
            [
                24,
                bytes.length,
                32
            ],
            [28, name.length],
            [
                42,
                offset,
                32
            ]
        ]), name);
        offset += 30 + name.length + bytes.length;
        length += 46 + name.length;
    }
    const count = Object.keys(files).length;
    return new Blob([
        ...local,
        ...central,
        header(22, [
            [
                0,
                101010256,
                32
            ],
            [8, count],
            [10, count],
            [
                12,
                length,
                32
            ],
            [
                16,
                offset,
                32
            ]
        ])
    ], { type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" });
}
