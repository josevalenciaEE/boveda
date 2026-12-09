/**
 * Lógica pura del módulo Ventas (sin DOM): ficha de la base "Leads", agrupación por etapa, filtros,
 * resumen del embudo y formato de montos. Se prueba en tests/js/ventas.test.mjs.
 */

/** Campos estándar que usa la base "Leads" (fields.js) — además van los de config/ventas.php → campos. */
// (el país va en los datos de Ventas, como código, para filtrar y reportar)
export const LEAD_STANDARD = ['nombre', 'apellido', 'cargo', 'empresa', 'correo', 'telefono', 'celular', 'comuna', 'region', 'etiquetas'];

/** Ficha cifrada de la base de un vendedor, con datos para la Ley 21.719. */
export function leadsMeta({ nombreBase = 'Leads', ownerName = '', empresa = '', campos = [] } = {}) {
    return {
        nombre: `${nombreBase} · ${ownerName}`.trim(),
        descripcion: `Prospectos del módulo Ventas asignados a ${ownerName}. Se comparte automáticamente con los supervisores.`,
        origen: 'Módulo Ventas: ingreso manual, importación, chat del sitio web y otros canales',
        finalidad: `Gestión comercial de prospectos de ${empresa || 'la empresa'}: contacto, cotización y seguimiento`,
        base_licitud: 'Consentimiento del titular',
        conservar_hasta: '',
        ventas: true,
        campos_estandar: [...LEAD_STANDARD],
        campos: campos.map((c) => ({ key: c.key, label: c.label, type: c.type, ...(c.options ? { options: [...c.options] } : {}) })),
    };
}

/** Agrega a la ficha los campos de la configuración que aún no tiene. Devuelve null si no hay cambios. */
export function mergeFields(meta, campos = []) {
    const have = new Set((meta?.campos ?? []).map((c) => c.key));
    const std = new Set(meta?.campos_estandar ?? []);
    const missing = campos.filter((c) => !have.has(c.key));
    const missingStd = LEAD_STANDARD.filter((k) => !std.has(k));
    if (!missing.length && !missingStd.length) return null;
    return {
        ...meta,
        campos_estandar: [...(meta?.campos_estandar ?? []), ...missingStd],
        campos: [...(meta?.campos ?? []), ...missing.map((c) => ({ key: c.key, label: c.label, type: c.type, ...(c.options ? { options: [...c.options] } : {}) }))],
    };
}

export function displayName(v = {}) {
    const person = [v.nombre, v.apellido].map((s) => String(s || '').trim()).filter(Boolean).join(' ');
    return person || String(v.empresa || '').trim() || String(v.correo || '').trim() || 'Prospecto sin nombre';
}

export function subtitle(v = {}) {
    const person = [v.nombre, v.apellido].some((s) => String(s || '').trim());
    return [person ? v.empresa : '', v.cargo].map((s) => String(s || '').trim()).filter(Boolean).join(' · ');
}

/** Prospecto con su ficha descifrada (o un registro de la base Leads que aún no tiene datos de Ventas). */
export function mergeLead(meta, record) {
    return {
        etapa: 'nuevo', origen: 'importacion', pending: !meta,
        ...(meta ?? {}),
        uuid: meta?.uuid ?? record?.uuid,
        values: record?.values ?? {},
        locked: !record,
    };
}

export function isOverdue(lead, now = new Date()) {
    if (!lead.proximo_seguimiento_at) return false;
    return new Date(lead.proximo_seguimiento_at) < startOfDay(now);
}

export const isDueToday = (lead, now = new Date()) => {
    if (!lead.proximo_seguimiento_at) return false;
    const d = new Date(lead.proximo_seguimiento_at);
    return d >= startOfDay(now) && d < startOfDay(addDays(now, 1));
};

function startOfDay(d) {
    const x = new Date(d);
    x.setHours(0, 0, 0, 0);
    return x;
}

export function addDays(d, n) {
    const x = new Date(d);
    x.setDate(x.getDate() + n);
    return x;
}

/** "AAAA-MM-DD" en hora local. */
export function localDate(d) {
    const x = new Date(d);
    const p = (n) => String(n).padStart(2, '0');
    return `${x.getFullYear()}-${p(x.getMonth() + 1)}-${p(x.getDate())}`;
}

/** Fecha local del formulario → ISO a las 9:00 de ese día (hora del navegador). */
export function followupIso(dateStr) {
    if (!dateStr) return null;
    const [y, m, d] = dateStr.split('-').map(Number);
    return new Date(y, m - 1, d, 9, 0, 0).toISOString();
}

const norm = (s) => String(s ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

/**
 * Filtros de tablero y lista. f: { q, etapa, temperatura, origen, vendedor, seguimiento: ''|'vencidos'|'hoy'|'sin' , abiertos }
 */
export function filterLeads(leads, f = {}, now = new Date()) {
    const q = norm(f.q).trim();
    return leads.filter((l) => {
        if (f.etapa && l.etapa !== f.etapa) return false;
        if (f.temperatura && l.temperatura !== f.temperatura) return false;
        if (f.origen && l.origen !== f.origen) return false;
        if (f.vendedor && Number(l.vendedor_id) !== Number(f.vendedor)) return false;
        if (f.seguimiento === 'vencidos' && !isOverdue(l, now)) return false;
        if (f.seguimiento === 'hoy' && !isDueToday(l, now)) return false;
        if (f.seguimiento === 'sin' && l.proximo_seguimiento_at) return false;
        if (q) {
            const hay = norm(Object.values(l.values ?? {}).join(' '));
            if (!hay.includes(q)) return false;
        }
        return true;
    });
}

/** { etapa: [prospectos] } en el orden de config/ventas.php; dentro de cada etapa, los más calientes y urgentes primero. */
export function groupByStage(leads, etapas) {
    const out = Object.fromEntries(Object.keys(etapas).map((k) => [k, []]));
    for (const l of leads) (out[l.etapa] ?? (out[l.etapa] = [])).push(l);
    const heat = { caliente: 0, tibio: 1, frio: 2 };
    for (const k of Object.keys(out)) {
        out[k].sort((a, b) => (heat[a.temperatura] ?? 3) - (heat[b.temperatura] ?? 3)
            || String(a.proximo_seguimiento_at || '9').localeCompare(String(b.proximo_seguimiento_at || '9'))
            || String(b.updated_at || '').localeCompare(String(a.updated_at || '')));
    }
    return out;
}

/** Resumen del embudo: abiertos, ganados, perdidos, tasa de cierre y montos por moneda. */
export function summary(leads, etapas, now = new Date()) {
    const s = { total: leads.length, abiertos: 0, ganados: 0, perdidos: 0, vencidos: 0, montoAbierto: {}, montoGanado: {} };
    for (const l of leads) {
        const e = etapas[l.etapa] ?? {};
        const add = (bag) => {
            if (l.monto_estimado == null || !l.moneda) return;
            bag[l.moneda] = (bag[l.moneda] ?? 0) + Number(l.monto_estimado);
        };
        if (!e.cerrada) {
            s.abiertos++;
            add(s.montoAbierto);
            if (isOverdue(l, now)) s.vencidos++;
        } else if (e.ganado) {
            s.ganados++;
            add(s.montoGanado);
        } else {
            s.perdidos++;
        }
    }
    const cerrados = s.ganados + s.perdidos;
    s.tasaCierre = cerrados ? Math.round((s.ganados / cerrados) * 100) : null;
    return s;
}

export function formatMoney(n, moneda) {
    if (n == null || n === '') return '';
    try {
        return new Intl.NumberFormat('es-CL', { style: 'currency', currency: moneda || 'CLP', maximumFractionDigits: moneda === 'CLP' ? 0 : 2 }).format(Number(n));
    } catch {
        return `${moneda || ''} ${Number(n).toLocaleString('es-CL')}`.trim();
    }
}

export const moneyBag = (bag) => Object.entries(bag).map(([m, n]) => formatMoney(n, m)).join(' + ') || '—';

/** Puntaje sugerido (0–100) a partir de lo que se sabe; el vendedor puede cambiarlo. */
export function suggestScore(lead) {
    let p = 20;
    if (lead.temperatura === 'caliente') p += 35;
    else if (lead.temperatura === 'tibio') p += 15;
    if (lead.monto_estimado) p += 15;
    if (lead.contacto_canal && lead.contacto_canal !== 'no_contactar') p += 10;
    const plazo = lead.values?.c_plazo_compra;
    if (plazo === 'Inmediato') p += 20;
    else if (plazo === '1 a 3 meses') p += 10;
    return Math.min(100, p);
}

/** Dato de contacto que corresponde al canal elegido, tomado de la ficha. */
export function contactDatum(canal, values = {}) {
    if (canal === 'correo') return String(values.correo || '').trim();
    if (canal === 'whatsapp') return String(values.celular || values.telefono || '').trim();
    if (canal === 'telefono') return String(values.telefono || values.celular || '').trim();
    return '';
}
