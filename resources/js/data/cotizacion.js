/**
 * Cotizaciones de Ventas (sin DOM): totales (mismo cálculo que el servidor), formato de montos, pegado del catálogo
 * desde Excel y el PDF con el diseño de la cotización modelo de la empresa. Se prueba en tests/js/cotizacion.test.mjs.
 */
import { assemblePdf, fit, textW, winAnsi } from './pdf.js';

export const quoteAad = (baseUuid, quoteUuid) => `quote:${baseUuid}:${quoteUuid}`;

export const ESTADOS = {
    borrador: 'Borrador', por_aprobar: 'Por aprobar', lista: 'Lista para enviar', enviada: 'Enviada',
    aceptada: 'Aceptada', rechazada: 'Rechazada', vencida: 'Vencida',
};
export const EMITIDAS = ['lista', 'enviada', 'aceptada', 'rechazada', 'vencida'];

const round = (n, moneda) => {
    const f = moneda === 'CLP' ? 1 : 100;
    return Math.round((Number(n) + Number.EPSILON) * f) / f;
};

/** Mismo cálculo que SalesQuote::totals (el servidor manda; esto es para mostrar en vivo). */
export function totals(items, descGeneral, impuestoPct, moneda) {
    let bruto = 0;
    let subtotal = 0;
    const lines = items.map((it) => {
        const cant = Number(it.cantidad) || 0;
        const precio = Number(it.precio) || 0;
        const lista = it.precio_lista != null ? Math.max(Number(it.precio_lista), precio) : precio;
        const desc = Math.min(100, Math.max(0, Number(it.descuento) || 0));
        const total = round(cant * precio * (1 - desc / 100), moneda);
        bruto += cant * lista;
        subtotal += total;
        return { ...it, total };
    });
    subtotal = round(subtotal, moneda);
    const neto = round(subtotal * (1 - (Number(descGeneral) || 0) / 100), moneda);
    const impuesto = round(neto * (Number(impuestoPct) || 0) / 100, moneda);
    bruto = round(bruto, moneda);
    return {
        items: lines, subtotal, neto, impuesto, total: round(neto + impuesto, moneda), bruto,
        descuentoGeneralMonto: round(subtotal - neto, moneda),
        descuentoPct: bruto > 0 ? Math.round(Math.max(0, (1 - neto / bruto) * 100) * 100) / 100 : 0,
    };
}

export const SYMBOL = { CLP: '$', USD: 'US$', PEN: 'S/', EUR: '€' };

export function number(n, moneda) {
    const dec = moneda === 'CLP' ? 0 : 2;
    return Number(n || 0).toLocaleString('es-CL', { minimumFractionDigits: dec, maximumFractionDigits: dec });
}

export const money = (n, moneda) => `${SYMBOL[moneda] ?? moneda} ${number(n, moneda)}`;

export const pct = (n) => `${Number(n || 0).toLocaleString('es-CL', { maximumFractionDigits: 2 })} %`;

/** Impuesto que corresponde al país del prospecto, o ninguno si está exento o el país no tiene. */
export function taxFor(impuestos, pais, exento) {
    if (exento) return { nombre: null, pct: 0 };
    return impuestos?.[pais] ?? { nombre: null, pct: 0 };
}

/**
 * Catálogo pegado desde Excel: columnas Código, Nombre, Descripción, Unidad y una por moneda (CLP, USD…).
 * La primera fila debe ser de títulos. Devuelve { productos, problemas }.
 */
export function parseCatalog(rows, monedas) {
    if (!rows.length) return { productos: [], problemas: ['No hay filas.'] };
    const norm = (s) => String(s ?? '').trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    const head = rows[0].map(norm);
    const col = (names) => head.findIndex((h) => names.includes(h));
    const idx = {
        codigo: col(['codigo', 'cod', 'sku', 'code']),
        nombre: col(['nombre', 'producto', 'name']),
        descripcion: col(['descripcion', 'detalle', 'description']),
        unidad: col(['unidad', 'unit']),
        ficha: col(['ficha tecnica', 'ficha', 'url ficha', 'ficha tecnica (url)', 'datasheet']),
    };
    const curr = monedas.map((m) => [m, head.findIndex((h) => h === m.toLowerCase() || h === `precio ${m.toLowerCase()}`)]).filter(([, i]) => i >= 0);
    const problemas = [];
    if (idx.codigo < 0 || idx.nombre < 0) problemas.push('Faltan las columnas "Código" y "Nombre" en la primera fila.');
    if (!curr.length) problemas.push(`Falta al menos una columna de precio: ${monedas.join(', ')}.`);
    if (problemas.length) return { productos: [], problemas };
    const productos = [];
    rows.slice(1).forEach((r, n) => {
        const codigo = String(r[idx.codigo] ?? '').trim();
        const nombre = String(r[idx.nombre] ?? '').trim();
        if (!codigo && !nombre) return;
        if (!codigo || !nombre) return problemas.push(`Fila ${n + 2}: falta código o nombre.`);
        const precios = {};
        for (const [m, i] of curr) {
            const raw = String(r[i] ?? '').replace(/[^\d,.-]/g, '');
            if (!raw) continue;
            // "1.500.000" o "1.500,50" (formato chileno) y "1500.50"
            const v = /,\d{1,2}$/.test(raw) ? Number(raw.replace(/\./g, '').replace(',', '.')) : /\.\d{3}(\.|$)/.test(raw) ? Number(raw.replace(/\./g, '')) : Number(raw.replace(/,/g, ''));
            if (Number.isFinite(v) && v >= 0) precios[m] = v;
            else problemas.push(`Fila ${n + 2}: precio ${m} no válido.`);
        }
        const prod = { codigo, nombre, descripcion: idx.descripcion >= 0 ? String(r[idx.descripcion] ?? '').trim() : '', unidad: idx.unidad >= 0 ? String(r[idx.unidad] ?? '').trim() : '', precios, activo: true };
        // sin la columna "Ficha técnica" no se envía: así pegar precios no borra las fichas ya cargadas
        if (idx.ficha >= 0) {
            const url = String(r[idx.ficha] ?? '').trim();
            if (url && !/^https:\/\/\S+$/i.test(url)) problemas.push(`Fila ${n + 2}: la ficha técnica debe ser una dirección https://.`);
            else prod.ficha_url = url || null;
        }
        productos.push(prod);
    });
    return { productos, problemas };
}

/* ───────── PDF (diseño de la cotización modelo) ───────── */

const LINK = [0.07, 0.36, 0.75];
const W = 595;
const H = 842;
const M = 40;
const R = W - M;
const GRAY = [0.945, 0.945, 0.945];

export function hexRgb(hex, fallback = [0.12, 0.23, 0.37]) {
    const m = /^#?([0-9a-f]{6})$/i.exec(String(hex || ''));
    if (!m) return fallback;
    const n = parseInt(m[1], 16);
    return [(n >> 16) / 255, ((n >> 8) & 255) / 255, (n & 255) / 255];
}

function wrapLines(text, width, size) {
    const out = [];
    for (const para of String(text ?? '').split('\n')) {
        let line = '';
        for (const word of para.split(/\s+/).filter(Boolean)) {
            const t = line ? `${line} ${word}` : word;
            if (textW(t, size) <= width) line = t;
            else {
                if (line) out.push(line);
                line = textW(word, size) <= width ? word : fit(word, width, size);
            }
        }
        out.push(line);
    }
    return out;
}

const fmtDate = (iso) => {
    if (!iso) return '';
    const [y, m, d] = String(iso).slice(0, 10).split('-');
    return d ? `${d}-${m}-${y}` : iso;
};

/**
 * @param {object} q  cotización: { folio, estado, fecha, moneda, items, descuento_general, impuesto_nombre, impuesto_pct,
 *                    valida_hasta, privado: { atencion, agendamiento, observaciones, facturacion:{…}, despacho:{…} } }
 * @param {object} cliente  { institucion, rut, telefono, correo, canal }
 * @param {object} emisor   config ventas.cotizacion (razon_social, rut, email, telefono, direccion, ciudad, web, color, acento)
 * @param {{data:Uint8Array,width:number,height:number}|null} logo  JPEG
 * @param {string} vendedor  "Atendido por"
 */
export function buildQuotePdf({ q, cliente = {}, emisor = {}, logo = null, vendedor = '' }) {
    const navy = hexRgb(emisor.color);
    const accent = hexRgb(emisor.acento, [0.96, 0.7, 0.21]);
    const t = totals(q.items ?? [], q.descuento_general, q.impuesto_pct, q.moneda);
    const p = q.privado ?? {};
    const sym = SYMBOL[q.moneda] ?? q.moneda;
    const draft = !EMITIDAS.includes(q.estado);
    const pages = [];
    const pageLinks = [];
    let links = [];
    let ops = [];
    let y = 0; // distancia desde el borde superior

    const rgb = (c) => c.map((v) => v.toFixed(3)).join(' ');
    const Y = (top) => (H - top).toFixed(1);
    const rect = (x, top, w, h, fill) => ops.push(`${rgb(fill)} rg ${x.toFixed(1)} ${Y(top + h)} ${w.toFixed(1)} ${h.toFixed(1)} re f 0 0 0 rg`);
    const box = (x, top, w, h, width = 0.6) => ops.push(`${width} w 0 0 0 RG ${x.toFixed(1)} ${Y(top + h)} ${w.toFixed(1)} ${h.toFixed(1)} re S`);
    const line = (x1, t1, x2, t2, width = 0.6, color = [0, 0, 0]) => ops.push(`${width} w ${rgb(color)} RG ${x1.toFixed(1)} ${Y(t1)} m ${x2.toFixed(1)} ${Y(t2)} l S 0 0 0 RG`);
    const text = (x, top, s, size = 8.5, bold = false, color = null) => {
        if (s === '' || s == null) return;
        ops.push(`BT ${color ? `${rgb(color)} rg ` : ''}/${bold ? 'F2' : 'F1'} ${size} Tf ${x.toFixed(1)} ${Y(top)} Td (${winAnsi(String(s))}) Tj ET${color ? ' 0 0 0 rg' : ''}`);
    };
    const textR = (xr, top, s, size = 8.5, bold = false, color = null) => text(xr - textW(String(s), size), top, s, size, bold, color);
    /** Zona clicable (medida desde arriba, como el resto) que abre una URL. */
    const link = (x, top, w, h, uri) => links.push({ x, y: H - top - h, w, h, uri });

    /** Título en pestaña oscura con una esquina recortada, como el modelo. */
    const tab = (x, top, label, width) => {
        const w = width ?? textW(label, 10) + 34;
        ops.push(`${rgb(navy)} rg ${x.toFixed(1)} ${Y(top + 10)} m ${(x + 18).toFixed(1)} ${Y(top)} l ${(x + 18).toFixed(1)} ${Y(top + 10)} l h f 0 0 0 rg`);
        rect(x + 16, top - 4, w, 22, navy);
        text(x + 16 + (w - textW(label, 10)) / 2, top + 11, label, 10, true, [1, 1, 1]);
        return top + 18;
    };

    const kvBlock = (x, top, width, pairs, labelW) => {
        let yy = top + 11;
        for (const [k, v] of pairs) {
            text(x + 2, yy, k, 8);
            text(x + labelW + 5, yy, fit(v ?? '', width - labelW - 8, 8), 8);
            yy += 14;
        }
        line(x + labelW, top + 2, x + labelW, top + pairs.length * 14 + 2);
        return top + pairs.length * 14 + 6;
    };

    const header = () => {
        // franjas superiores
        rect(M, 36, (R - M) * 0.47, 7, navy);
        rect(M + (R - M) * 0.47 + 6, 36, (R - M) * 0.53 - 6, 7, accent);
        rect(M, 43, (R - M) * 0.47, 2, [0.75, 0.8, 0.88]);
        rect(M + (R - M) * 0.47 + 6, 43, (R - M) * 0.53 - 6, 2, [0.99, 0.88, 0.62]);
        box(M, 36, R - M, 128);
        // logo
        if (logo) {
            const maxW = 170;
            const maxH = 80;
            const s = Math.min(maxW / logo.width, maxH / logo.height);
            const w = logo.width * s;
            const h = logo.height * s;
            ops.push(`q ${w.toFixed(1)} 0 0 ${h.toFixed(1)} ${(M + 18 + (maxW - w) / 2).toFixed(1)} ${Y(60 + (maxH - h) / 2 + h)} cm /Im1 Do Q`);
        } else {
            text(M + 24, 104, fit(emisor.razon_social ?? '', 170, 14), 14, true, navy);
        }
        line(M + 205, 62, M + 205, 148, 2, navy);
        let yy = 76;
        text(M + 225, yy, fit(emisor.razon_social ?? '', R - M - 240, 10), 10, true);
        const rows = [['Rut:', emisor.rut], ['Mail:', emisor.email], ['Fono:', emisor.telefono]].filter(([, v]) => v);
        for (const [k, v] of rows) {
            yy += 13;
            text(M + 225, yy, k, 9, true);
            text(M + 225 + textW(k, 9) + 6, yy, v, 9);
        }
        if (emisor.direccion) text(M + 225, (yy += 14), fit(emisor.direccion, R - M - 240, 9), 9, true);
        if (emisor.ciudad) textR(R - 18, (yy += 12), emisor.ciudad, 9);
        if (emisor.web) textR(R - 18, (yy += 12), emisor.web, 9, true);
        if (draft) {
            text(M, 26, 'BORRADOR — sin validez hasta ser emitida', 9, true, [0.75, 0.1, 0.1]);
        }
    };

    const newPage = () => {
        if (ops.length) {
            pages.push(ops);
            pageLinks.push(links);
        }
        ops = [];
        links = [];
        header();
        y = 182;
    };

    newPage();

    /* datos de contacto */
    y = tab(M - 6, y, 'DATOS DE CONTACTO', 170);
    rect(M, y - 4, R - M, 76, GRAY);
    const half = (R - M) / 2;
    kvBlock(M, y - 4, half, [
        ['Institución:', cliente.institucion], ['Rut:', cliente.rut], ['Teléfono:', cliente.telefono], ['Mail:', cliente.correo], ['Atte. Sr(a):', p.atencion],
    ], 80);
    kvBlock(M + half, y - 4, half, [
        ['Número cotización:', q.folio], ['Fecha:', fmtDate(q.fecha)], ['Canal de contacto:', cliente.canal], ['Agendamiento:', fmtDate(p.agendamiento)], ['Atendido por:', vendedor],
    ], 82);
    y += 88;

    /* productos */
    const cols = [
        { label: 'Código', w: 62 }, { label: 'Descripción Producto', w: 245 }, { label: 'Cantidad', w: 56 },
        { label: 'Precio unitario', w: 76, right: true }, { label: 'Total', w: R - M - 62 - 245 - 56 - 76, right: true },
    ];
    const tableHead = () => {
        y = tab(M - 6, y, 'PRODUCTO(S)', 150);
        let x = M;
        box(M, y - 2, R - M, 22);
        for (const c of cols) {
            text(x + (c.w - textW(c.label, 8.5)) / 2, y + 12, c.label, 8.5);
            x += c.w;
            if (x < R) line(x, y - 2, x, y + 20);
        }
        y += 20;
    };
    tableHead();
    for (const it of t.items) {
        const desc = `${it.descripcion}${it.unidad ? ` (${it.unidad})` : ''}${Number(it.descuento) ? ` — desc. ${pct(it.descuento)}` : ''}`;
        const lines = wrapLines(desc, cols[1].w - 8, 8);
        const h = Math.max(16, lines.length * 10 + 6);
        if (y + h > H - 260) {
            newPage();
            tableHead();
        }
        let x = M;
        box(M, y, R - M, h, 0.5);
        text(x + 4, y + 11, fit(it.codigo ?? '', cols[0].w - 8, 8), 8);
        x += cols[0].w;
        lines.forEach((l, i) => text(x + 4, y + 11 + i * 10, l, 8));
        x += cols[1].w;
        textR(x + cols[2].w - 6, y + 11, number(it.cantidad, it.cantidad % 1 ? 'USD' : 'CLP'), 8);
        x += cols[2].w;
        text(x + 4, y + 11, sym, 8);
        textR(x + cols[3].w - 4, y + 11, number(it.precio, q.moneda), 8);
        x += cols[3].w;
        text(x + 4, y + 11, sym, 8);
        textR(R - 4, y + 11, number(it.total, q.moneda), 8);
        let cx = M;
        for (const c of cols.slice(0, -1)) {
            cx += c.w;
            line(cx, y, cx, y + h, 0.5);
        }
        y += h;
    }
    if (!t.items.length) {
        box(M, y, R - M, 16, 0.5);
        y += 16;
    }

    /* observaciones y totales */
    if (y > H - 300) newPage();
    y += 14;
    const obsTop = tab(M - 6, y, 'OBSERVACIONES', 150);
    const obsW = (R - M) * 0.58;
    const obsLines = wrapLines(p.observaciones ?? '', obsW - 12, 8).slice(0, 9);
    const obsH = Math.max(70, obsLines.length * 10 + 12);
    rect(M, obsTop - 4, obsW, obsH, GRAY);
    obsLines.forEach((l, i) => text(M + 6, obsTop + 8 + i * 10, l, 8));

    const tx = R - 170;
    let ty = y + 4;
    const totalRows = [['Subtotal neto', t.subtotal]];
    if (Number(q.descuento_general)) totalRows.push([`Descuento ${pct(q.descuento_general)}`, -t.descuentoGeneralMonto]);
    totalRows.push(['NETO', t.neto]);
    if (q.impuesto_nombre) totalRows.push([`(+) ${q.impuesto_nombre}  ${pct(q.impuesto_pct).replace(' %', '%')}`, t.impuesto]);
    for (const [k, v] of totalRows) {
        box(tx, ty, 170, 15, 0.5);
        line(tx + 88, ty, tx + 88, ty + 15, 0.5);
        text(tx + 3, ty + 11, k, 8);
        text(tx + 92, ty + 11, sym, 8);
        textR(R - 4, ty + 11, (v < 0 ? '-' : '') + number(Math.abs(v), q.moneda), 8);
        ty += 15;
    }
    rect(tx, ty, 170, 17, navy);
    text(tx + 24, ty + 12, 'TOTAL', 9, true, [1, 1, 1]);
    text(tx + 92, ty + 12, sym, 9, true, [1, 1, 1]);
    textR(R - 4, ty + 12, number(t.total, q.moneda), 9, true, [1, 1, 1]);
    box(tx, ty, 170, 17, 1);

    y = Math.max(obsTop - 4 + obsH, ty + 17) + 14;
    text(M, y, 'Vigencia de Cotización:', 8.5, true);
    text(M + textW('Vigencia de Cotización:', 8.5) + 16, y, q.valida_hasta ? `hasta el ${fmtDate(q.valida_hasta)}` : '', 8.5);
    y += 26;

    /* fichas técnicas: una por URL, con enlace clicable (la URL quedó fija en la línea al emitir) */
    const seen = new Set();
    const fichas = t.items.filter((it) => it.ficha_url && !seen.has(it.ficha_url) && seen.add(it.ficha_url));
    if (fichas.length) {
        if (y > H - 140) newPage();
        y = tab(M - 6, y, 'FICHAS TÉCNICAS', 150);
        const label = 'Ver ficha técnica';
        const lw = textW(label, 8);
        for (const it of fichas) {
            if (y + 16 > H - 50) {
                newPage();
                y = tab(M - 6, y, 'FICHAS TÉCNICAS (continuación)', 220);
            }
            text(M + 4, y + 11, fit(`${it.codigo ? `${it.codigo}   ` : ''}${it.descripcion}`, R - M - lw - 28, 8), 8);
            text(R - 4 - lw, y + 11, label, 8, true, LINK);
            line(R - 4 - lw, y + 13, R - 4, y + 13, 0.5, LINK);
            link(R - 6 - lw, y + 1, lw + 4, 14, it.ficha_url);
            line(M, y + 16, R, y + 16, 0.3, [0.82, 0.84, 0.87]);
            y += 16;
        }
        y += 20;
    }

    /* facturación y despacho */
    if (y > H - 200) newPage();
    const f = p.facturacion ?? {};
    const d = p.despacho ?? {};
    tab(M - 6, y, 'DATOS DE FACTURACIÓN', 210);
    tab(M + half - 6, y, 'DATOS DE DESPACHO', 150);
    y += 18;
    rect(M, y - 4, R - M, 78, GRAY);
    kvBlock(M, y - 4, half, [['Razón social', f.razon_social], ['Rut', f.rut], ['Dirección', f.direccion], ['Giro', f.giro], ['Contacto', f.contacto]], 80);
    kvBlock(M + half, y - 4, half, [['Dirección', d.direccion], ['Comuna', d.comuna], ['Código postal', d.codigo_postal], ['Contacto', d.contacto]], 80);
    y += 96;

    /* aceptación */
    if (y > H - 100) newPage();
    const ax = R - 170;
    text(ax + 2, y, 'Aceptación cotización', 8.5);
    rect(ax, y + 6, 170, 46, GRAY);
    text(ax + 2, y + 66, 'Timbre', 8.5);
    text(ax + 2, y + 80, 'Nombre:', 8.5);

    pages.push(ops);
    pageLinks.push(links);
    const streams = pages.map((o, i) => [...o, `BT /F1 7 Tf ${(R - 60).toFixed(1)} 20 Td (${winAnsi(`Página ${i + 1} de ${pages.length}`)}) Tj ET`].join('\n'));
    return assemblePdf(streams, W, H, { images: logo ? [{ name: 'Im1', ...logo }] : [], links: pageLinks });
}

/** Logo de la cotización como JPEG (en el navegador, con canvas). Devuelve null si no se puede (p. ej. en pruebas). */
export async function logoJpeg(url) {
    try {
        if (!url || typeof document === 'undefined' || typeof Image === 'undefined') return null;
        const img = new Image();
        img.decoding = 'async';
        img.src = url;
        await img.decode();
        const scale = Math.min(1, 900 / Math.max(img.naturalWidth || 600, 1));
        const w = Math.max(1, Math.round((img.naturalWidth || 600) * scale));
        const h = Math.max(1, Math.round((img.naturalHeight || 300) * scale));
        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        if (!ctx) return null;
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(img, 0, 0, w, h);
        const blob = await new Promise((res) => canvas.toBlob(res, 'image/jpeg', 0.92));
        if (!blob) return null;
        return { data: new Uint8Array(await blob.arrayBuffer()), width: w, height: h };
    } catch {
        return null;
    }
}
