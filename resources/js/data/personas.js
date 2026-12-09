/**
 * Búsqueda de una persona dentro de los registros descifrados (derechos del titular, Ley 21.719).
 * Todo ocurre en el navegador: el servidor no puede buscar en las bases porque van cifradas.
 *
 * Criterios "fuertes" (identifican a la persona): correo, RUT y teléfono.
 * Criterio "débil": nombre o texto libre (puede haber homónimos; se muestra, pero no se marca solo).
 */
import { cleanRut, isValidRut } from './rut.js';

export const norm = (s) => String(s ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim();
export const digits = (s) => String(s ?? '').replace(/\D/g, '');

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const LABELS = { correo: 'correo', rut: 'RUT', telefono: 'teléfono', texto: 'nombre o texto' };
export const kindLabel = (k) => LABELS[k] ?? k;

/** ¿Qué es lo que se escribió? correo · rut · telefono · texto */
export function detectKind(q) {
    const t = String(q ?? '').trim();
    if (t.includes('@')) return 'correo';
    if (/^[0-9.\-kK\s]+$/.test(t) && isValidRut(t) && /[.\-kK]/.test(t)) return 'rut';
    if (/^[+()0-9\s.\-]+$/.test(t) && digits(t).length >= 8) return isValidRut(t) && digits(t).length <= 9 && !t.startsWith('+') && !/\s/.test(t) ? 'rut' : 'telefono';
    return 'texto';
}

/**
 * Criterios a partir de lo escrito en el buscador o de los datos de una solicitud.
 * @param {string|{nombre?:string, correo?:string, rut?:string, telefono?:string}} input
 * @returns {{kind:string, value:string, strong:boolean}[]}
 */
export function criteriaFrom(input) {
    const out = [];
    const add = (kind, value) => {
        const v = String(value ?? '').trim();
        if (!v) return;
        if (kind === 'texto' && norm(v).length < 3) return;
        if (kind === 'telefono' && digits(v).length < 8) return;
        out.push({ kind, value: v, strong: kind !== 'texto' });
    };
    if (typeof input === 'string') {
        const t = input.trim();
        // solo números (8 o 9): puede ser un RUT sin formato o un teléfono; se buscan ambos
        if (/^\d{8,9}$/.test(t)) {
            if (isValidRut(t)) add('rut', t);
            add('telefono', t);
        } else {
            add(detectKind(t), t);
        }
    } else if (input) {
        add('correo', input.correo);
        add('rut', input.rut);
        add('telefono', input.telefono);
        add('texto', input.nombre);
    }
    return out;
}

const tokens = (v) => String(v ?? '').split(/[\s,;<>()"']+/).filter(Boolean);

function matchOne(values, c) {
    const entries = Object.entries(values ?? {}).filter(([, v]) => v !== null && v !== undefined && String(v).trim() !== '');
    if (c.kind === 'correo') {
        const q = norm(c.value);
        const full = EMAIL.test(q);
        for (const [k, v] of entries) {
            for (const t of tokens(v)) {
                const n = norm(t);
                if (full ? n === q : n.includes(q)) return k;
            }
        }
    } else if (c.kind === 'rut') {
        const q = cleanRut(c.value);
        for (const [k, v] of entries) if (q.length >= 7 && cleanRut(v) === q) return k;
    } else if (c.kind === 'telefono') {
        const q = digits(c.value).slice(-8);
        for (const [k, v] of entries) {
            const d = digits(v);
            if (d.length >= 8 && d.length <= 15 && d.endsWith(q)) return k;
        }
    } else {
        const words = norm(c.value).split(' ');
        const text = norm(entries.map(([, v]) => v).join(' '));
        if (words.every((w) => text.includes(w))) return '*';
    }
    return null;
}

/**
 * Motivos por los que un registro coincide (vacío si no coincide).
 * @returns {{kind:string, field:string, strong:boolean}[]}
 */
export function matchRecord(values, criteria) {
    const out = [];
    for (const c of criteria) {
        const field = matchOne(values, c);
        if (field) out.push({ kind: c.kind, field, strong: c.strong });
    }
    return out;
}

/** ¿Este registro corresponde a alguien en la lista de exclusión (supresión u oposición)? Solo criterios fuertes. */
export function excludedBy(values, exclusiones) {
    for (const e of exclusiones ?? []) {
        const crit = criteriaFrom(e.titular).filter((c) => c.strong);
        if (crit.length && matchRecord(values, crit).length) return e;
    }
    return null;
}
