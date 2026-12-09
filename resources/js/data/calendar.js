/** Utilidades puras del calendario (fechas, colores, filtros, exportación). Sin DOM. */

export const STATUSES = [
    { key: 'pendiente', label: 'Pendiente' },
    { key: 'en_proceso', label: 'En proceso' },
    { key: 'en_espera', label: 'En espera' },
    { key: 'en_revision', label: 'En revisión' },
    { key: 'finalizada', label: 'Finalizada' },
    { key: 'cancelada', label: 'Cancelada' },
];
export const CLOSED = new Set(['finalizada', 'cancelada']);
export const statusLabel = (k) => STATUSES.find((s) => s.key === k)?.label ?? k;

export const PRIORITIES = [
    { key: 'baja', label: 'Baja' },
    { key: 'normal', label: 'Normal' },
    { key: 'alta', label: 'Alta' },
    { key: 'urgente', label: 'Urgente' },
];
export const priorityLabel = (k) => PRIORITIES.find((p) => p.key === k)?.label ?? 'Normal';

/** Paleta de etiquetas (los tonos reales están en CSS, con variante para tema oscuro). */
export const COLORS = [
    { key: 'rojo', label: 'Rojo' },
    { key: 'naranjo', label: 'Naranjo' },
    { key: 'amarillo', label: 'Amarillo' },
    { key: 'verde', label: 'Verde' },
    { key: 'turquesa', label: 'Turquesa' },
    { key: 'celeste', label: 'Celeste' },
    { key: 'azul', label: 'Azul' },
    { key: 'morado', label: 'Morado' },
    { key: 'rosado', label: 'Rosado' },
    { key: 'gris', label: 'Gris' },
];
export const isColor = (c) => COLORS.some((x) => x.key === c);

export const DEFAULT_LABELS = [
    { id: 'importante', nombre: 'Importante', color: 'rojo' },
    { id: 'esta-semana', nombre: 'Esta semana', color: 'amarillo' },
    { id: 'reuniones', nombre: 'Reuniones', color: 'celeste' },
    { id: 'clientes', nombre: 'Clientes', color: 'naranjo' },
    { id: 'personal', nombre: 'Personal', color: 'morado' },
];

export const QUICK_FILTERS = [
    { key: 'mias', label: 'Solo mis tareas' },
    { key: 'asignadas', label: 'Asignadas a mí' },
    { key: 'creadas', label: 'Creadas por mí' },
    { key: 'urgentes', label: 'Urgentes' },
    { key: 'atrasadas', label: 'Atrasadas' },
    { key: 'semana', label: 'Vencen esta semana' },
    { key: 'finalizadas', label: 'Finalizadas' },
    { key: 'sin_responsable', label: 'Sin responsable' },
    { key: 'con_subtareas', label: 'Con subtareas pendientes' },
];

/* ───────── fechas (hora local del navegador) ───────── */

const pad = (n) => String(n).padStart(2, '0');
export const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
export const hm = (d) => `${pad(d.getHours())}:${pad(d.getMinutes())}`;
export const parseYmd = (s) => {
    const [y, m, d] = s.split('-').map(Number);
    return new Date(y, m - 1, d);
};
export const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
export const startOfDay = (d) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
/** Semana de lunes a domingo (uso en Chile). */
export const startOfWeek = (d) => addDays(startOfDay(d), -((d.getDay() + 6) % 7));
export const startOfMonth = (d) => new Date(d.getFullYear(), d.getMonth(), 1);
export const sameDay = (a, b) => ymd(a) === ymd(b);

/** Rango [desde, hasta) que cubre una vista. */
export function viewRange(view, anchor) {
    const a = startOfDay(anchor);
    if (view === 'day') return { from: a, to: addDays(a, 1) };
    if (view === 'week') {
        const s = startOfWeek(a);
        return { from: s, to: addDays(s, 7) };
    }
    // mes y lista: la grilla del mes completa (6 semanas desde el lunes de la primera)
    const first = startOfWeek(startOfMonth(a));
    return view === 'list'
        ? { from: startOfMonth(a), to: new Date(a.getFullYear(), a.getMonth() + 1, 1) }
        : { from: first, to: addDays(first, 42) };
}

export function shiftAnchor(view, anchor, dir) {
    if (view === 'day') return addDays(anchor, dir);
    if (view === 'week') return addDays(anchor, 7 * dir);
    return new Date(anchor.getFullYear(), anchor.getMonth() + dir, 1);
}

const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
export const WEEKDAYS = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];
const WEEKDAYS_LONG = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
const cap = (s) => s.charAt(0).toUpperCase() + s.slice(1);

export function viewTitle(view, anchor) {
    if (view === 'day') return cap(`${WEEKDAYS_LONG[anchor.getDay()]} ${anchor.getDate()} de ${MONTHS[anchor.getMonth()]} ${anchor.getFullYear()}`);
    if (view === 'week') {
        const s = startOfWeek(anchor);
        const e = addDays(s, 6);
        return s.getMonth() === e.getMonth()
            ? `${s.getDate()} – ${e.getDate()} de ${MONTHS[s.getMonth()]} ${e.getFullYear()}`
            : `${s.getDate()} ${MONTHS[s.getMonth()].slice(0, 3)} – ${e.getDate()} ${MONTHS[e.getMonth()].slice(0, 3)} ${e.getFullYear()}`;
    }
    return cap(`${MONTHS[anchor.getMonth()]} ${anchor.getFullYear()}`);
}

export const dayHeading = (d) => cap(`${WEEKDAYS_LONG[d.getDay()]} ${d.getDate()} de ${MONTHS[d.getMonth()]}`);
export const shortDate = (d) => `${pad(d.getDate())}-${pad(d.getMonth() + 1)}-${d.getFullYear()}`;

/* ───────── tareas ───────── */

/** t: { start: Date, end: Date|null, all_day, status } */
export const dueOf = (t) => t.end ?? (t.all_day ? addDays(startOfDay(t.start), 1) : t.start);
export const isOverdue = (t, now = new Date()) => !CLOSED.has(t.status) && dueOf(t) < now;

export function timeText(t) {
    if (t.all_day) return 'Todo el día';
    return t.end && sameDay(t.start, t.end) ? `${hm(t.start)}–${hm(t.end)}` : hm(t.start);
}

export function sortTasks(a, b) {
    if (a.all_day !== b.all_day) return a.all_day ? -1 : 1;
    return a.start - b.start || (a.data?.titulo || '').localeCompare(b.data?.titulo || '', 'es');
}

/**
 * Aplica filtros. f: { quick:Set, status, label, assignee, calendar, text, hideClosed }
 * t: { start, end, all_day, status, data:{titulo,notas,prioridad,etiqueta}, assignees:[{user_id,name}], created_by:{id}, calendar }
 */
export function matches(t, f, me, now = new Date()) {
    const q = f.quick ?? new Set();
    const mine = t.assignees.some((a) => a.user_id === me);
    if (q.has('asignadas') && !mine) return false;
    if (q.has('creadas') && t.created_by?.id !== me) return false;
    if (q.has('mias') && !(mine || (t.created_by?.id === me && t.assignees.length === 0))) return false;
    if (q.has('urgentes') && t.data?.prioridad !== 'urgente') return false;
    if (q.has('atrasadas') && !isOverdue(t, now)) return false;
    if (q.has('finalizadas') && t.status !== 'finalizada') return false;
    if (q.has('sin_responsable') && t.assignees.length) return false;
    if (q.has('con_subtareas') && !(t.subtasks?.open > 0)) return false;
    if (q.has('semana')) {
        const due = dueOf(t);
        const ws = startOfWeek(now);
        if (CLOSED.has(t.status) || due < ws || due >= addDays(ws, 7)) return false;
    }
    if (f.hideClosed && CLOSED.has(t.status) && !q.has('finalizadas')) return false;
    if (f.status && t.status !== f.status) return false;
    if (f.label && t.data?.etiqueta?.id !== f.label) return false;
    if (f.assignee && !t.assignees.some((a) => String(a.user_id) === String(f.assignee))) return false;
    if (f.calendar && t.calendar !== f.calendar) return false;
    if (f.text) {
        const hay = `${t.data?.titulo || ''} ${t.data?.notas || ''} ${t.parentTitle || ''} ${t.assignees.map((a) => a.name).join(' ')} ${t.data?.etiqueta?.nombre || ''}`.toLowerCase();
        if (!hay.includes(f.text.toLowerCase())) return false;
    }
    return true;
}

/* ───────── adjuntos ───────── */

export const extOf = (name) => (String(name).match(/\.([a-z0-9]{1,8})$/i)?.[1] || '').toLowerCase();

/** Valida antes de cifrar. Devuelve un mensaje de error o null. */
export function checkFile(file, cfg) {
    const ext = extOf(file.name);
    if (!cfg.extensiones.includes(ext)) return `«${file.name}»: tipo de archivo no permitido. Se aceptan: ${cfg.extensiones.join(', ')}.`;
    if (file.size > cfg.max_mb * 1024 * 1024) return `«${file.name}» supera el máximo de ${cfg.max_mb} MB.`;
    if (file.size === 0) return `«${file.name}» está vacío.`;
    return null;
}

/** Firma real del archivo (primeros bytes) para no aceptar, p. ej., un ejecutable renombrado a .pdf. */
export function sniffOk(ext, bytes) {
    const b = bytes.subarray(0, 8);
    const starts = (...sig) => sig.every((v, i) => b[i] === v);
    const zip = starts(0x50, 0x4b, 0x03, 0x04);
    const ole = starts(0xd0, 0xcf, 0x11, 0xe0);
    switch (ext) {
        case 'pdf': return starts(0x25, 0x50, 0x44, 0x46);
        case 'png': return starts(0x89, 0x50, 0x4e, 0x47);
        case 'jpg': case 'jpeg': return starts(0xff, 0xd8, 0xff);
        case 'gif': return starts(0x47, 0x49, 0x46, 0x38);
        case 'webp': return starts(0x52, 0x49, 0x46, 0x46) && String.fromCharCode(...bytes.subarray(8, 12)) === 'WEBP';
        case 'docx': case 'xlsx': case 'pptx': case 'odt': case 'ods': case 'odp': return zip;
        case 'doc': case 'xls': case 'ppt': return ole;
        case 'csv': case 'txt': {
            // texto: sin bytes nulos ni cabeceras ejecutables (MZ / ELF / #!)
            const head = bytes.subarray(0, 4096);
            if (starts(0x4d, 0x5a) || starts(0x7f, 0x45, 0x4c, 0x46) || starts(0x23, 0x21)) return false;
            return !head.includes(0);
        }
        default: return false;
    }
}

export const fmtSize = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1).replace('.', ',')} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);

/* ───────── exportación ───────── */

export const EXPORT_HEADER = ['Fecha', 'Inicio', 'Término', 'Título', 'Tarea principal', 'Estado', 'Prioridad', 'Etiqueta', 'Responsables', 'Agenda', 'Creada por', 'Atrasada', 'Notas'];

export function exportRow(t, now = new Date()) {
    return [
        shortDate(t.start),
        t.all_day ? 'Todo el día' : hm(t.start),
        t.end ? (sameDay(t.start, t.end) ? hm(t.end) : `${shortDate(t.end)} ${hm(t.end)}`) : '',
        t.data?.titulo || '',
        t.parent ? (t.parentTitle || t.data?.principal?.titulo || '') : '',
        statusLabel(t.status),
        priorityLabel(t.data?.prioridad),
        t.data?.etiqueta?.nombre || '',
        t.assignees.map((a) => a.name).join(', '),
        t.agenda_owner || '',
        t.created_by?.name || '',
        isOverdue(t, now) ? 'Sí' : 'No',
        t.data?.notas || '',
    ];
}

/* ───────── fusión de cambios hechos sin conexión ───────── */

const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);

/**
 * Fusión de tres vías del contenido cifrado de una tarea (se hace en el teléfono, que sí puede descifrar).
 * base = cómo estaba al editar sin conexión · mine = cambio local · theirs = versión actual del servidor.
 * Título, prioridad y etiqueta: gana el cambio local solo si en el servidor no cambiaron.
 * Notas: si ambos las cambiaron, se conserva la del servidor y se agrega la local, firmada y con hora.
 */
export function mergeTaskData(base, mine, theirs, { who = '', at = new Date() } = {}) {
    const out = { ...theirs };
    for (const k of ['titulo', 'prioridad', 'etiqueta', 'principal']) {
        if (!same(mine[k], base[k]) && same(theirs[k], base[k])) out[k] = mine[k];
    }
    const [bn, mn, tn] = [base.notas || '', mine.notas || '', theirs.notas || ''];
    if (mn !== bn) {
        if (tn === bn) out.notas = mn;
        else if (mn !== tn) {
            const when = at instanceof Date ? at : new Date(at);
            out.notas = `${tn}\n\n— Notas sin conexión (${who}, ${shortDate(when)} ${hm(when)}):\n${mn}`.trim();
        }
    }
    return out;
}

/** Fusión de los campos en claro (fechas, estado, responsables) con la misma regla. */
export function mergeTaskFields(base, mine, theirs, mineAt) {
    const pick = (k) => (!same(mine[k], base[k]) && same(theirs[k], base[k]) ? mine[k] : theirs[k]);
    const time = (v) => (v ? Date.parse(v) : null);
    const out = { starts_at: pick('starts_at'), ends_at: pick('ends_at'), all_day: pick('all_day') };
    // estado: si lo cambié sin conexión, gana el cambio hecho más tarde
    out.status = mine.status !== base.status && (theirs.status === base.status || Date.parse(mineAt) > (time(theirs.status_changed_at) ?? 0)) ? mine.status : theirs.status;
    const ids = (a) => [...new Set((a ?? []).map(Number))].sort((x, y) => x - y);
    const [b, m, t] = [ids(base.assignees), ids(mine.assignees), ids(theirs.assignees)];
    out.assignees = same(m, b) ? t : same(t, b) ? m : [...new Set([...t, ...m])].sort((x, y) => x - y);
    return out;
}
