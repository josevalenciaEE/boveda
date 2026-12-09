/**
 * Documento PDF vertical (A4) con títulos, párrafos, pares clave-valor y tablas.
 * Lo usa el certificado de atención de solicitudes de derechos (Ley 21.719). Sin dependencias, compatible con la CSP.
 */
import { assemblePdf, fit, textW, winAnsi } from './pdf.js';

const W = 595;
const H = 842;
const M = 48;
const USABLE = W - M * 2;

function wrap(text, width, size) {
    const out = [];
    for (const para of String(text ?? '').split('\n')) {
        let line = '';
        for (const word of para.split(/\s+/).filter(Boolean)) {
            const tryLine = line ? `${line} ${word}` : word;
            if (textW(tryLine, size) <= width) line = tryLine;
            else {
                if (line) out.push(line);
                line = textW(word, size) <= width ? word : fit(word, width, size);
            }
        }
        out.push(line);
    }
    return out;
}

/**
 * @param {{title:string, subtitle?:string, footer?:string, blocks:Array<
 *   {h:string}|{p:string, small?:boolean}|{kv:[string,string][]}|{table:{header:string[], rows:string[][], widths?:number[]}}>}} doc
 * @returns {Uint8Array}
 */
export function buildDocPdf({ title, subtitle = '', footer = '', blocks }) {
    const pages = [];
    let ops = [];
    let y = 0;
    const text = (x, yy, s, size = 9, bold = false) => ops.push(`BT /${bold ? 'F2' : 'F1'} ${size} Tf ${x.toFixed(1)} ${yy.toFixed(1)} Td (${winAnsi(s)}) Tj ET`);
    const newPage = () => {
        if (ops.length) pages.push(ops);
        ops = [];
        y = H - M;
        if (!pages.length) {
            for (const l of wrap(title, USABLE, 15)) {
                text(M, y - 14, l, 15, true);
                y -= 19;
            }
            if (subtitle) {
                for (const l of wrap(subtitle, USABLE, 9)) {
                    text(M, y - 8, l, 9);
                    y -= 12;
                }
            }
            y -= 10;
            ops.push(`0.12 0.37 0.75 RG 1.5 w ${M} ${y.toFixed(1)} m ${W - M} ${y.toFixed(1)} l S 0 0 0 RG`);
            y -= 14;
        }
    };
    const need = (h) => {
        if (y - h < M + 24) newPage();
    };
    newPage();

    for (const b of blocks) {
        if (b.h) {
            need(30);
            y -= 8;
            text(M, y - 11, fit(b.h, USABLE, 11), 11, true);
            y -= 20;
        } else if (b.p !== undefined) {
            const size = b.small ? 8 : 9;
            for (const l of wrap(b.p, USABLE, size)) {
                need(size + 4);
                text(M, y - size, l, size);
                y -= size + 4;
            }
            y -= 4;
        } else if (b.kv) {
            const kw = Math.min(170, Math.max(...b.kv.map(([k]) => textW(k, 9))) + 12);
            for (const [k, v] of b.kv) {
                const lines = wrap(v || '—', USABLE - kw, 9);
                need(lines.length * 13);
                text(M, y - 9, fit(k, kw - 8, 9), 9, true);
                lines.forEach((l, i) => text(M + kw, y - 9 - i * 13, l, 9));
                y -= lines.length * 13 + 2;
            }
            y -= 4;
        } else if (b.table) {
            const { header, rows } = b.table;
            const ws = b.table.widths ?? header.map(() => 1);
            const sum = ws.reduce((a, c) => a + c, 0);
            const widths = ws.map((w) => (w / sum) * USABLE);
            const row = (cells, bold, shade) => {
                const wrapped = cells.map((c, i) => wrap(String(c ?? ''), widths[i] - 6, 8).slice(0, 6));
                const hRow = Math.max(...wrapped.map((l) => l.length)) * 10 + 4;
                need(hRow);
                if (shade) ops.push(`${shade} rg ${M} ${(y - hRow).toFixed(1)} ${USABLE} ${hRow} re f 0 0 0 rg`);
                let x = M;
                wrapped.forEach((lines, i) => {
                    lines.forEach((l, j) => text(x + 3, y - 9 - j * 10, l, 8, bold));
                    x += widths[i];
                });
                y -= hRow;
            };
            row(header, true, '0.92 0.94 0.97');
            rows.forEach((r, i) => row(r, false, i % 2 ? '0.97 0.98 0.99' : null));
            if (!rows.length) row(['Sin registros'], false, null);
            y -= 8;
        }
    }
    pages.push(ops);

    const streams = pages.map((p, i) => [...p, `BT /F1 7 Tf ${M} 28 Td (${winAnsi(fit(`${footer}${footer ? '  ·  ' : ''}Página ${i + 1} de ${pages.length}`, USABLE, 7))}) Tj ET`].join('\n'));
    return assemblePdf(streams, W, H);
}
