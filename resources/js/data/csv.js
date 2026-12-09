/**
 * Lectura y escritura de texto tabular (CSV, TSV, ";" y "|"), sin dependencias.
 * - parseTable: detecta el separador, respeta comillas, saltos de línea dentro de comillas y BOM.
 * - toDelimited: escapa correctamente y neutraliza fórmulas (=, +, -, @) para que Excel no las ejecute.
 */
const CANDIDATES = ['\t', ';', ',', '|'];

export function detectDelimiter(text) {
    const lines = String(text).replace(/^﻿/, '').split(/\r?\n/).filter((l) => l.trim()).slice(0, 20);
    let best = ',';
    let bestScore = -1;
    for (const d of CANDIDATES) {
        const counts = lines.map((l) => countOutsideQuotes(l, d));
        if (!counts.length || counts[0] === 0) continue;
        const consistent = counts.filter((c) => c === counts[0]).length;
        const score = consistent * 100 + counts[0];
        if (score > bestScore) {
            bestScore = score;
            best = d;
        }
    }
    return best;
}

function countOutsideQuotes(line, d) {
    let n = 0;
    let q = false;
    for (const ch of line) {
        if (ch === '"') q = !q;
        else if (ch === d && !q) n++;
    }
    return n;
}

export function parseTable(text, delimiter = null) {
    const src = String(text ?? '').replace(/^﻿/, '');
    const d = delimiter ?? detectDelimiter(src);
    const rows = [];
    let row = [];
    let cell = '';
    let q = false;
    for (let i = 0; i < src.length; i++) {
        const ch = src[i];
        if (q) {
            if (ch === '"') {
                if (src[i + 1] === '"') {
                    cell += '"';
                    i++;
                } else q = false;
            } else cell += ch;
            continue;
        }
        if (ch === '"' && cell === '') q = true;
        else if (ch === d) {
            row.push(cell);
            cell = '';
        } else if (ch === '\n' || ch === '\r') {
            if (ch === '\r' && src[i + 1] === '\n') i++;
            row.push(cell);
            rows.push(row);
            row = [];
            cell = '';
        } else cell += ch;
    }
    if (cell !== '' || row.length) {
        row.push(cell);
        rows.push(row);
    }
    const clean = rows.map((r) => r.map((c) => c.trim())).filter((r) => r.some((c) => c !== ''));
    const width = Math.max(0, ...clean.map((r) => r.length));
    return { delimiter: d, rows: clean.map((r) => [...r, ...Array(width - r.length).fill('')]) };
}

/** ¿La primera fila parece encabezado? (texto sin correos ni números en la mayoría de celdas) */
export function looksLikeHeader(row) {
    if (!row?.length) return false;
    const textual = row.filter((c) => c && !/@/.test(c) && !/^[+\d\s().-]{6,}$/.test(c) && c.length < 40).length;
    return textual >= Math.ceil(row.length * 0.7);
}

/** Neutraliza contenido que Excel o Sheets interpretarían como fórmula (inyección CSV). */
export function safeCell(v) {
    const s = String(v ?? '');
    return /^[=+\-@\t\r]/.test(s) ? `'${s}` : s;
}

export function toDelimited(header, rows, delimiter = ',') {
    const esc = (v) => {
        const s = safeCell(v);
        return s.includes(delimiter) || /["\r\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
    };
    return [header, ...rows].map((r) => r.map(esc).join(delimiter)).join('\r\n') + '\r\n';
}
