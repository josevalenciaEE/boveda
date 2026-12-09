/**
 * Generador de PDF mínimo (sin dependencias, compatible con la CSP): tabla horizontal A4
 * con Helvetica y codificación WinAnsi (cubre español: á é í ó ú ñ ü ¿ ¡).
 * Los textos largos se recortan con "…" para que cada fila ocupe una línea.
 */
const PAGE_W = 842; // A4 horizontal, en puntos
const PAGE_H = 595;
const MARGIN = 36;
const FONT = 8;
const ROW_H = 13;

// Ancho aproximado de Helvetica por carácter (en 1/1000 del tamaño de letra)
const WIDE = /[MWmw@%]/;
const NARROW = /[ilIjtf.,:;'|!\s]/;
const charW = (ch) => (WIDE.test(ch) ? 830 : NARROW.test(ch) ? 280 : /[A-Z0-9]/.test(ch) ? 640 : 520);
export const textW = (s, size) => [...s].reduce((w, ch) => w + charW(ch), 0) * size / 1000;

export function fit(s, width, size) {
    s = String(s ?? '').replace(/\s+/g, ' ').trim();
    if (textW(s, size) <= width) return s;
    while (s && textW(s + '…', size) > width) s = s.slice(0, -1);
    return s + '…';
}

// WinAnsi: los caracteres latinos están en la misma posición que Latin-1; el resto se reemplaza
export function winAnsi(s) {
    const map = { '…': 0x85, '–': 0x96, '—': 0x97, '‘': 0x91, '’': 0x92, '“': 0x93, '”': 0x94, '•': 0x95, '€': 0x80 };
    let out = '';
    for (const ch of s) {
        const code = map[ch] ?? ch.codePointAt(0);
        const b = code <= 0xff ? code : 0x3f; // "?"
        const c = String.fromCharCode(b);
        out += c === '(' || c === ')' || c === '\\' ? '\\' + c : c;
    }
    return out;
}

/**
 * @param {{title:string, subtitle?:string, header:string[], rows:string[][]}} doc
 * @returns {Uint8Array}
 */
export function buildPdf({ title, subtitle = '', header, rows }) {
    const usable = PAGE_W - MARGIN * 2;
    // anchos proporcionales al contenido (con mínimo y máximo)
    const sample = rows.slice(0, 200);
    const natural = header.map((h, i) => Math.min(220, Math.max(40, textW(h, FONT) + 8, ...sample.map((r) => Math.min(220, textW(String(r[i] ?? ''), FONT) + 8)))));
    const total = natural.reduce((a, b) => a + b, 0);
    const widths = natural.map((w) => (w / total) * usable);

    const perPage = Math.floor((PAGE_H - MARGIN * 2 - 48) / ROW_H);
    const pages = [];
    for (let i = 0; i < Math.max(1, rows.length); i += perPage) pages.push(rows.slice(i, i + perPage));

    const streams = pages.map((pageRows, p) => {
        const ops = [];
        const text = (x, y, s, size = FONT, bold = false) => ops.push(`BT /${bold ? 'F2' : 'F1'} ${size} Tf ${x.toFixed(1)} ${y.toFixed(1)} Td (${winAnsi(s)}) Tj ET`);
        let y = PAGE_H - MARGIN;
        text(MARGIN, y - 12, fit(title, usable, 13), 13, true);
        text(MARGIN, y - 26, fit(`${subtitle}  ·  Página ${p + 1} de ${pages.length}`, usable, 8), 8);
        y -= 44;
        ops.push(`0.93 0.95 0.97 rg ${MARGIN} ${(y - 4).toFixed(1)} ${usable} ${ROW_H} re f 0 0 0 rg`);
        let x = MARGIN;
        header.forEach((h, i) => {
            text(x + 3, y, fit(h, widths[i] - 6, FONT), FONT, true);
            x += widths[i];
        });
        y -= ROW_H;
        pageRows.forEach((r, ri) => {
            if (ri % 2 === 1) ops.push(`0.97 0.98 0.99 rg ${MARGIN} ${(y - 4).toFixed(1)} ${usable} ${ROW_H} re f 0 0 0 rg`);
            let cx = MARGIN;
            header.forEach((_, i) => {
                text(cx + 3, y, fit(r[i], widths[i] - 6, FONT));
                cx += widths[i];
            });
            y -= ROW_H;
        });
        return ops.join('\n');
    });

    return assemblePdf(streams, PAGE_W, PAGE_H);
}

/**
 * Arma el archivo PDF a partir del contenido de cada página (operadores ya escritos con /F1 normal y /F2 negrita).
 * images: [{ name: 'Im1', width, height, data: Uint8Array JPEG }] → se dibujan con "/Im1 Do".
 * links: por página, [{ x, y, w, h, uri }] en coordenadas PDF (origen abajo a la izquierda) → enlaces clicables.
 */
export function assemblePdf(streams, pageW, pageH, { images = [], links = [] } = {}) {
    const objects = [];
    const add = (body) => objects.push(body) && objects.length;
    const catalog = add('<< /Type /Catalog /Pages 2 0 R >>');
    add('PAGES_PLACEHOLDER');
    const f1 = add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
    const f2 = add('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
    const xobjects = images.map((img) => {
        let bin = '';
        for (let i = 0; i < img.data.length; i++) bin += String.fromCharCode(img.data[i]);
        const id = add(`<< /Type /XObject /Subtype /Image /Width ${img.width} /Height ${img.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${img.data.length} >>\nstream\n${bin}\nendstream`);
        return `/${img.name} ${id} 0 R`;
    });
    const xres = xobjects.length ? ` /XObject << ${xobjects.join(' ')} >>` : '';
    const pageIds = [];
    streams.forEach((s, i) => {
        const content = add(`<< /Length ${s.length} >>\nstream\n${s}\nendstream`);
        const annots = (links[i] ?? []).map((l) => add(`<< /Type /Annot /Subtype /Link /Rect [${[l.x, l.y, l.x + l.w, l.y + l.h].map((n) => n.toFixed(1)).join(' ')}] /Border [0 0 0] /A << /S /URI /URI (${pdfUri(l.uri)}) >> >>`));
        const annotRef = annots.length ? ` /Annots [${annots.map((id) => `${id} 0 R`).join(' ')}]` : '';
        pageIds.push(add(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${pageW} ${pageH}] /Resources << /Font << /F1 ${f1} 0 R /F2 ${f2} 0 R >>${xres} >> /Contents ${content} 0 R${annotRef} >>`));
    });
    objects[1] = `<< /Type /Pages /Kids [${pageIds.map((id) => `${id} 0 R`).join(' ')}] /Count ${pageIds.length} >>`;

    let out = '%PDF-1.4\n%\xE2\xE3\xCF\xD3\n';
    const offsets = [];
    objects.forEach((body, i) => {
        offsets.push(out.length);
        out += `${i + 1} 0 obj\n${body}\nendobj\n`;
    });
    const xref = out.length;
    out += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`;
    for (const o of offsets) out += `${String(o).padStart(10, '0')} 00000 n \n`;
    out += `trailer\n<< /Size ${objects.length + 1} /Root ${catalog} 0 R >>\nstartxref\n${xref}\n%%EOF\n`;

    // Cada carácter de la cadena ya es un byte (0-255)
    const bytes = new Uint8Array(out.length);
    for (let i = 0; i < out.length; i++) bytes[i] = out.charCodeAt(i) & 0xff;
    return bytes;
}

/** URL para un enlace del PDF: solo ASCII (lo demás se codifica con %) y paréntesis y barras invertidas escapados. */
export function pdfUri(uri) {
    const ascii = String(uri ?? '').replace(/[^\x21-\x7e]/g, (c) => encodeURIComponent(c));
    return ascii.replace(/([\\()])/g, '\\$1');
}
