/**
 * Lector mínimo de Excel (.xlsx) para el navegador, compatible con la CSP:
 * descomprime en el mismo hilo (sin Web Workers ni blobs ejecutables) y lee la primera hoja.
 * Soporta textos compartidos, texto en línea, números, booleanos y fechas con formato de fecha.
 */
import { unzipSync, strFromU8 } from 'fflate';

const ENT = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };
const decode = (s) => String(s).replace(/&(#x[0-9a-f]+|#\d+|\w+);/gi, (m, e) => {
    if (e[0] === '#') return String.fromCodePoint(e[1].toLowerCase() === 'x' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10));
    return ENT[e] ?? m;
});
const attr = (tag, name) => tag.match(new RegExp(`\\s${name}="([^"]*)"`))?.[1];
const texts = (xml) => [...xml.matchAll(/<t(?:\s[^>]*)?>([\s\S]*?)<\/t>/g)].map((m) => decode(m[1])).join('');

/** Columna "AB" → índice 27 (base 0) */
function colIndex(ref) {
    const letters = ref.match(/^[A-Z]+/)[0];
    let n = 0;
    for (const ch of letters) n = n * 26 + (ch.charCodeAt(0) - 64);
    return n - 1;
}

const BUILTIN_DATE_FORMATS = new Set([14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47]);

function excelDate(serial) {
    const ms = Math.round((serial - 25569) * 86400 * 1000); // 1900-01-01 con el desfase de Excel
    const d = new Date(ms);
    return Number.isNaN(d.getTime()) ? String(serial) : d.toISOString().slice(0, 10);
}

/** @param {ArrayBuffer|Uint8Array} data  @returns {string[][]} */
export function parseXlsx(data) {
    const files = unzipSync(data instanceof Uint8Array ? data : new Uint8Array(data));
    const read = (p) => (files[p] ? strFromU8(files[p]) : '');

    // Primera hoja según el libro y sus relaciones
    const workbook = read('xl/workbook.xml');
    const rels = read('xl/_rels/workbook.xml.rels');
    const firstSheet = workbook.match(/<sheet\s[^>]*>/)?.[0] ?? '';
    const rid = attr(firstSheet, 'r:id');
    let target = rid ? [...rels.matchAll(/<Relationship\s[^>]*>/g)].map((m) => m[0]).find((t) => attr(t, 'Id') === rid) : null;
    target = target ? attr(target, 'Target') : 'worksheets/sheet1.xml';
    const sheetPath = target.startsWith('/') ? target.slice(1) : `xl/${target.replace(/^\.\//, '')}`;
    const sheet = read(sheetPath) || read('xl/worksheets/sheet1.xml');
    if (!sheet) throw new Error('El archivo no parece ser un Excel válido (.xlsx).');

    const shared = [...read('xl/sharedStrings.xml').matchAll(/<si>([\s\S]*?)<\/si>/g)].map((m) => texts(m[1]));

    // Estilos con formato de fecha
    const styles = read('xl/styles.xml');
    const customDate = new Set([...styles.matchAll(/<numFmt\s[^>]*>/g)].map((m) => m[0])
        .filter((t) => /[dmy]/i.test((attr(t, 'formatCode') ?? '').replace(/\[[^\]]*\]|"[^"]*"/g, '')))
        .map((t) => Number(attr(t, 'numFmtId'))));
    const xfs = (styles.match(/<cellXfs[^>]*>([\s\S]*?)<\/cellXfs>/)?.[1] ?? '');
    const dateStyle = [...xfs.matchAll(/<xf\s[^>]*?(?:\/>|>)/g)].map((m) => {
        const id = Number(attr(m[0], 'numFmtId') ?? 0);
        return BUILTIN_DATE_FORMATS.has(id) || customDate.has(id);
    });

    const rows = [];
    for (const r of sheet.matchAll(/<row\b[^>]*>([\s\S]*?)<\/row>/g)) {
        const row = [];
        for (const c of r[1].matchAll(/<c\b([^>]*?)(?:\/>|>([\s\S]*?)<\/c>)/g)) {
            const tag = c[1];
            const inner = c[2] ?? '';
            const ref = attr(` ${tag}`, 'r');
            const t = attr(` ${tag}`, 't');
            const s = Number(attr(` ${tag}`, 's') ?? -1);
            const v = inner.match(/<v>([\s\S]*?)<\/v>/)?.[1];
            let val = '';
            if (t === 's') val = shared[Number(v)] ?? '';
            else if (t === 'inlineStr') val = texts(inner);
            else if (t === 'str') val = decode(v ?? '');
            else if (t === 'b') val = v === '1' ? 'Sí' : 'No';
            else if (v !== undefined) val = s >= 0 && dateStyle[s] ? excelDate(Number(v)) : decode(v);
            const idx = ref ? colIndex(ref) : row.length;
            while (row.length < idx) row.push('');
            row[idx] = String(val).trim();
        }
        rows.push(row);
    }
    const clean = rows.filter((r) => r.some((c) => c !== ''));
    const width = Math.max(0, ...clean.map((r) => r.length));
    return clean.map((r) => [...r, ...Array(width - r.length).fill('')]);
}

export async function readXlsx(file) {
    return parseXlsx(new Uint8Array(await file.arrayBuffer()));
}
