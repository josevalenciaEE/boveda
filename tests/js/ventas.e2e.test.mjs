// Prueba de extremo a extremo del módulo Ventas con jsdom, cifrado real y un backend falso.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM, VirtualConsole } from 'jsdom';
import * as C from '../../resources/js/crypto/vault-crypto.js';
import * as L from '../../resources/js/crypto/lists-crypto.js';
import * as Q from '../../resources/js/data/cotizacion.js';

const ROOT = new URL('../../', import.meta.url);
const ITER = 100_000;
const PW = { ana: 'Frase-Maestra-De-Ana-2026', beto: 'Frase-Maestra-De-Beto-2026', carla: 'Frase-Maestra-De-Carla-2026' };
const ID = { ana: 1, beto: 2, carla: 3 };
const NAMES = { ana: 'Ana Gerencia', beto: 'Beto Vendedor', carla: 'Carla Vendedora' };
const ROL = { ana: 'supervisor', beto: 'vendedor', carla: 'vendedor' };
const who = (id) => Object.keys(ID).find((k) => ID[k] === Number(id));
const config = (me) => ({
    keys_url: '/api/cuenta/llaves', state_url: '/api/ventas', calendar_url: null, auto_lock_minutes: 15,
    user_id: ID[me], user_name: NAMES[me], rol: ROL[me], custodio: me === 'ana',
    etapas: { nuevo: { nombre: 'Nuevo', cerrada: false }, contactado: { nombre: 'Contactado', cerrada: false }, cotizado: { nombre: 'Cotizado', cerrada: false },
        ganado: { nombre: 'Ganado', cerrada: true, ganado: true }, perdido: { nombre: 'Perdido', cerrada: true } },
    temperaturas: { frio: 'Frío', tibio: 'Tibio', caliente: 'Caliente' },
    origenes: { manual: 'Ingreso manual', importacion: 'Importación', web: 'Chat del sitio web' },
    motivos_perdida: { precio: 'Precio', otro: 'Otro' },
    canales_contacto: { correo: 'Correo', whatsapp: 'WhatsApp', telefono: 'Teléfono', no_contactar: 'No contactar' },
    monedas: ['CLP', 'USD'], moneda_defecto: 'CLP', paises: { CL: 'Chile', PE: 'Perú' }, seguimiento_dias: 3,
    nombre_base: 'Leads', campos: [{ key: 'c_plazo_compra', label: 'Plazo de compra', type: 'select', options: ['Inmediato', 'Sin definir'] }],
    max_reasignacion: 500, empresa: 'Empresa Demo',
    seguimientos: { tipos: { acuse: 'Acuse de recibo', cotizacion_1: 'Seguimiento de cotización (1)' }, hora: '11:00' },
    impuestos: { CL: { nombre: 'IVA', pct: 19 } }, cotizacion: { validez_dias: 30, aprobacion_sobre_pct: 10, observaciones: 'Pago a 30 días', razon_social: 'Empresa Demo Ltda.', color: '#1f3a5f', acento: '#f5b335', logo: '' },
});

function blade(view, cfg) {
    const src = readFileSync(new URL(`resources/views/${view}.blade.php`, ROOT), 'utf8');
    const sec = (name) => src.match(new RegExp(`@section\\('${name}'\\)([\\s\\S]*?)@endsection`))?.[1] ?? '';
    const clean = (s) => s.replace(/\{\{--[\s\S]*?--\}\}/g, '').replace(/@json\(\$config\)/g, JSON.stringify(cfg)).replace(/\{\{[\s\S]*?\}\}/g, 'X');
    return `<!DOCTYPE html><html><head><meta name="csrf-token" content="csrf-test"></head><body>
        <header class="topbar"><a class="brand"><span>Empresa Demo</span></a>${clean(sec('topbar'))}</header>
        <main>${clean(sec('content'))}</main></body></html>`;
}

/* ───────── backend en memoria (reglas del SalesController) ───────── */
const S = { users: {}, current: 'beto', lists: new Map(), leads: new Map(), org: null, audit: [], sent: [], quotes: [], catalog: [], downloads: [] };

async function account(name, orgPublicKey) {
    const { payload, vaultKey } = await C.createAccount({ password: PW[name], salt: C.newSaltB64(), iterations: ITER, orgPublicKey, createOrganizationKey: !orgPublicKey });
    S.users[name] = { ...payload, vaultKey };
    return payload;
}

const canEdit = (me, l) => l.owner === me || (ROL[me] === 'supervisor' && l.access.has(me));
const quotePayload = (q) => {
    const lead = S.leads.get(q.prospecto);
    return { ...q, base: lead.list, vendedor_id: ID[S.lists.get(lead.list).owner], requiere_aprobacion: q.descuento_pct > 10 };
};
const leadPayload = (x) => ({ ...x, base: x.list, vendedor_id: ID[S.lists.get(x.list).owner] });

function handle(method, url, b) {
    const me = S.current;
    if (url === '/api/cuenta/llaves') {
        const u = S.users[me];
        return [200, { kdf_salt: u.kdf_salt, kdf_iterations: u.kdf_iterations, protected_vault_key: u.protected_vault_key, protected_private_key: u.protected_private_key, public_key: u.public_key }];
    }
    if (url === '/api/ventas' && method === 'GET') {
        const visible = [...S.lists.values()].filter((l) => ROL[me] === 'supervisor' || l.owner === me);
        const sups = Object.keys(ID).filter((k) => ROL[k] === 'supervisor');
        const pendientes = [];
        for (const l of visible) {
            if (l.owner !== me && !l.access.has(me)) continue;
            for (const s of sups) if (s !== l.owner && !l.access.has(s)) pendientes.push({ base: l.uuid, user_id: ID[s], public_key: S.users[s].public_key });
        }
        return [200, {
            rol: ROL[me], mi_base: visible.find((l) => l.owner === me)?.uuid ?? null,
            bases: visible.map((l) => ({ uuid: l.uuid, owner_id: ID[l.owner], owner_name: NAMES[l.owner], meta_ciphertext: l.meta, revision: l.revision, record_count: l.records.size,
                permission: l.owner === me ? 'owner' : l.access.has(me) ? 'edit' : null, owner_key: l.owner === me ? l.owner_key : null, sealed_key: l.access.get(me) ?? null, org_sealed: !!l.org_key })),
            leads: [...S.leads.values()].filter((x) => visible.some((l) => l.uuid === x.list)).map(leadPayload),
            equipo: Object.keys(ID).map((k) => ({ id: ID[k], name: NAMES[k], rol: ROL[k], active: true, public_key: S.users[k].public_key })),
            supervisores: sups.map((k) => ({ id: ID[k], public_key: S.users[k].public_key })),
            seguimientos: (S.followups ?? []).filter((f) => ROL[me] === 'supervisor' || f.vendedor_id === ID[me]),
            seguimientos_activos: S.followups ? ['cotizacion_1'] : [],
            org_public_key: S.org, pendientes, exclusiones: [], avisos: S.avisos ?? { resumen: true, inmediatos: true },
            bandeja: ROL[me] === 'supervisor' ? { pendientes: [], entradas: (S.inbox ?? []).map((e) => ({ uuid: e.uuid, sitio: 'ee', sitio_nombre: 'Sitio EE', ciphertext: e.ciphertext,
                llave: e.llaves[ID[me]] ?? null, pais: e.pais, contacto_canal: e.canal, created_at: '2026-11-10T12:00:00Z' })) } : null,
        }];
    }
    if (url === '/api/ventas/saludos') {
        (S.saludos ??= []).push(...b.saludos);
        return [200, { actualizados: b.saludos.length }];
    }
    if (url === '/api/ventas/plantillas' && method === 'GET') {
        const t = (tipo, nombre, solo) => ({ tipo, nombre, cuando: '…', cola: !solo, consentimiento: false, solo_base: solo, activo: tipo === 'cotizacion_1',
            defecto: { asunto: 'A', cuerpo: 'B' }, base: { asunto: 'Cotización {folio}', cuerpo: 'Hola[[ {nombre}]]:', editada: false }, mia: null });
        return [200, { plantillas: [t('acuse', 'Acuse de recibo', true), t('cotizacion_1', 'Seguimiento de cotización (1)', false)], variables: [], hora: '11:00', remitente: 'servicios@empresa.cl' }];
    }
    let fu = url.match(/^\/api\/ventas\/seguimientos\/([^/]+)(\/cancelar)?$/);
    if (fu) {
        const f = S.followups.find((x) => x.uuid === fu[1]);
        if (method === 'GET') return [200, { seguimiento: f, para: 'm••••@losandes.cl', remitente: 'Carla Vendedora | Empresa Demo <servicios@empresa.cl>', responder_a: 'carla@empresa.cl', asunto: `Cotización ${f.folio}`, cuerpo: 'Hola Marta:', aviso: null }];
        if (method === 'PUT') Object.assign(f, { editado: true, cuerpo: b.cuerpo });
        if (fu[2]) Object.assign(f, { estado: 'cancelado', motivo: 'Cancelado por Carla Vendedora.' });
        return [200, { seguimiento: { ...f, cuerpo: undefined } }];
    }
    if (url === '/api/ventas/preferencias') {
        S.avisos = { resumen: b.resumen, inmediatos: b.inmediatos };
        return [200, { avisos: S.avisos }];
    }
    if (url === '/api/ventas/base' && method === 'POST') {
        assert.ok(b.org_key, 'la base se sella para la organización');
        assert.deepEqual(Object.keys(b.accesos).map(Number), Object.keys(ID).filter((k) => ROL[k] === 'supervisor' && k !== me).map((k) => ID[k]), 'sellada para los supervisores');
        S.lists.set(b.uuid, { uuid: b.uuid, owner: me, meta: b.meta_ciphertext, owner_key: b.owner_key, org_key: b.org_key, revision: 1, records: new Map(),
            access: new Map(Object.entries(b.accesos).map(([id, k]) => [who(id), k])) });
        S.audit.push('ventas.base_creada');
        return [201, { uuid: b.uuid }];
    }
    let m = url.match(/^\/api\/ventas\/base\/([^/]+)(?:\/(.+))?$/);
    if (m) {
        const l = S.lists.get(m[1]);
        if (!l || !canEdit(me, l)) return [404, { message: 'La base no existe.' }];
        if (m[2] === 'registros') return [200, { records: [...l.records.entries()].map(([uuid, ciphertext]) => ({ uuid, ciphertext, updated_at: '2026-11-10T12:00:00Z' })) }];
        if (m[2] === 'sellar') {
            for (const [id, k] of Object.entries(b.accesos)) l.access.set(who(id), k);
            return [200, { ok: true }];
        }
        if (!m[2] && method === 'PUT') {
            l.meta = b.meta_ciphertext;
            l.revision++;
            return [200, { revision: l.revision }];
        }
    }
    if (url === '/api/ventas/prospectos' && method === 'POST') {
        const l = S.lists.get(b.base);
        if (!canEdit(me, l)) return [403, { message: 'No puedes agregar prospectos a esta base.' }];
        if (b.ciphertext) l.records.set(b.uuid, b.ciphertext);
        assert.ok(l.records.has(b.uuid));
        if (b.contacto && b.contacto.canal !== 'no_contactar') assert.equal(b.contacto.consentimiento, true);
        const x = { uuid: b.uuid, list: b.base, origen: b.origen ?? 'manual', etapa: b.etapa ?? 'nuevo', pais: b.pais ?? null, temperatura: b.temperatura ?? null, monto_estimado: b.monto_estimado ?? null,
            moneda: b.moneda ?? null, proximo_seguimiento_at: b.proximo_seguimiento_at ?? null, contacto_canal: b.contacto?.canal ?? null, contacto_dato: b.contacto?.dato ?? null,
            consentimiento_at: b.contacto?.consentimiento ? '2026-11-10T12:00:00Z' : null, updated_at: '2026-11-10T12:00:00Z' };
        S.leads.set(b.uuid, x);
        return [201, { lead: leadPayload(x) }];
    }
    m = url.match(/^\/api\/ventas\/prospectos\/([^/]+)$/);
    if (m) {
        const x = S.leads.get(m[1]);
        const l = x && S.lists.get(x.list);
        if (!x || !canEdit(me, l)) return [404, { message: 'El prospecto no existe.' }];
        if (method === 'DELETE') {
            l.records.delete(x.uuid);
            S.leads.delete(x.uuid);
            return [200, { ok: true }];
        }
        if (b.ciphertext) l.records.set(x.uuid, b.ciphertext);
        for (const k of ['etapa', 'temperatura', 'monto_estimado', 'moneda', 'motivo_perdida', 'proximo_seguimiento_at']) if (k in b) x[k] = b[k];
        if (b.contacto) Object.assign(x, { contacto_canal: b.contacto.canal, contacto_dato: b.contacto.dato });
        return [200, { lead: leadPayload(x) }];
    }
    if (url === '/api/ventas/catalogo') return [200, { productos: S.catalog }];
    if (url === '/api/ventas/cotizaciones' && method === 'GET') {
        const vis = (q) => ROL[me] === 'supervisor' || S.lists.get(S.leads.get(q.prospecto)?.list)?.owner === me;
        return [200, { cotizaciones: S.quotes.filter(vis).map(quotePayload) }];
    }
    const mq = url.match(/^\/api\/ventas\/cotizaciones(?:\/([^/]+))?(?:\/(\w+))?$/);
    if (mq) {
        let q = mq[1] ? S.quotes.find((x) => x.uuid === mq[1]) : null;
        const lead = q ? S.leads.get(q.prospecto) : S.leads.get(b?.prospecto);
        if (!canEdit(me, S.lists.get(lead.list))) return [404, { message: 'no' }];
        const fill = (x) => {
            const t = Q.totals(b.items.map((it) => ({ ...it, precio_lista: S.catalog.find((p) => p.id === it.producto_id)?.precios[b.moneda] ?? null })), b.descuento_general, b.exento ? 0 : 19, b.moneda);
            Object.assign(x, { moneda: b.moneda, items: t.items, descuento_general: b.descuento_general, impuesto_nombre: b.exento ? null : 'IVA', impuesto_pct: b.exento ? 0 : 19,
                neto: t.neto, impuesto: t.impuesto, total: t.total, descuento_pct: t.descuentoPct, valida_hasta: b.valida_hasta, ciphertext: b.ciphertext });
        };
        if (!mq[1]) {
            q = { uuid: b.uuid, folio: `COT-2026-${String(S.quotes.length + 1).padStart(4, '0')}`, prospecto: b.prospecto, estado: 'borrador', revision: 1, creado_por: ID[me] };
            fill(q);
            S.quotes.push(q);
            return [201, { cotizacion: quotePayload(q) }];
        }
        const act = mq[2];
        if (!act && method === 'PUT') { fill(q); q.revision++; }
        if (act === 'emitir') q.estado = q.descuento_pct > 10 && ROL[me] !== 'supervisor' ? 'por_aprobar' : 'lista';
        if (act === 'aprobar') { assert.equal(ROL[me], 'supervisor'); q.estado = 'lista'; q.aprobador = NAMES[me]; }
        if (act === 'enviada') { q.estado = 'enviada'; lead.etapa = 'cotizado'; }
        if (act === 'aceptada') { q.estado = 'aceptada'; Object.assign(lead, { etapa: 'ganado', monto_estimado: q.total, moneda: q.moneda }); }
        if (act === 'descargada') S.audit.push('cotizacion.descargada');
        S.audit.push(`cotizacion.${act ?? 'editada'}`);
        return [200, { cotizacion: quotePayload(q), ...(['enviada', 'aceptada'].includes(act) ? { lead: leadPayload(lead) } : {}) }];
    }
    let mb = url.match(/^\/api\/ventas\/buzon\/([^/]+)(?:\/(asignar))?$/);
    if (mb) {
        if (ROL[me] !== 'supervisor') return [403, { message: 'Solo supervisores.' }];
        const e = S.inbox.find((x) => x.uuid === mb[1]);
        S.inbox = S.inbox.filter((x) => x !== e);
        if (method === 'DELETE') return [200, { ok: true }];
        const l = S.lists.get(b.base);
        l.records.set(e.uuid, b.ciphertext);
        const x = { uuid: e.uuid, list: b.base, origen: 'web', etapa: 'nuevo', pais: b.pais, contacto_canal: e.canal, proximo_seguimiento_at: b.proximo_seguimiento_at, updated_at: '2026-11-10T12:00:00Z' };
        S.leads.set(e.uuid, x);
        return [201, { lead: leadPayload(x) }];
    }
    if (url === '/api/ventas/reasignar') {
        const porOrg = b.via === 'organizacion';
        if (porOrg ? me !== 'ana' : ROL[me] !== 'supervisor') return [403, { message: 'Solo los supervisores pueden reasignar prospectos.' }];
        const dest = S.lists.get(b.destino);
        for (const p of b.prospectos) {
            let x = S.leads.get(p.uuid);
            const src = x ? S.lists.get(x.list) : [...S.lists.values()].find((l) => l.records.has(p.uuid));
            if (!x) S.leads.set(p.uuid, (x = { uuid: p.uuid, list: src.uuid, etapa: 'nuevo', origen: 'importacion' }));
            src.records.delete(p.uuid);
            dest.records.set(p.uuid, p.ciphertext);
            x.list = dest.uuid;
        }
        for (const c of b.cotizaciones ?? []) S.quotes.find((q) => q.uuid === c.uuid).ciphertext = c.ciphertext;
        const moving = new Set(b.prospectos.map((p) => p.uuid));
        assert.equal((b.cotizaciones ?? []).length, S.quotes.filter((q) => moving.has(q.prospecto) && q.ciphertext).length, 'llegan todas las cotizaciones re-cifradas');
        S.audit.push(`ventas.reasignados:${b.via}:${b.prospectos.length}`);
        return [200, { reasignados: b.prospectos.length }];
    }
    if (url === '/api/ventas/organizacion') {
        return [200, { protected_private_key: S.users.ana.organization.protected_private_key,
            bases: [...S.lists.values()].map((l) => ({ uuid: l.uuid, owner_id: ID[l.owner], owner_name: NAMES[l.owner], owner_active: true, org_key: l.org_key, meta_ciphertext: l.meta, record_count: l.records.size })),
            leads: [] }];
    }
    m = url.match(/^\/api\/ventas\/organizacion\/([^/]+)\/registros$/);
    if (m) {
        S.audit.push('ventas.organizacion_abierta');
        return [200, { records: [...S.lists.get(m[1]).records.entries()].map(([uuid, ciphertext]) => ({ uuid, ciphertext })) }];
    }
    return null;
}

let run = 0;
let previous = null;
async function openPage(as) {
    previous?.querySelector('[data-action="lock"]')?.click();
    S.current = as;
    const vc = new VirtualConsole();
    vc.on('jsdomError', (e) => { if (!/navigation/i.test(e.message)) console.error(e); });
    const dom = new JSDOM(blade('ventas/index', config(as)), { url: 'https://boveda.test/ventas', virtualConsole: vc });
    const w = dom.window;
    w.confirm = () => true;
    w.prompt = () => 'ok';
    globalThis.URL.createObjectURL = (blob) => { S.downloads.push(blob); return 'blob:x'; };
    globalThis.URL.revokeObjectURL = () => {};
    w.HTMLAnchorElement.prototype.click = function () {};
    Object.assign(globalThis, { window: w, document: w.document, sessionStorage: w.sessionStorage, Option: w.Option, location: w.location });
    globalThis.fetch = async (url, opts = {}) => {
        const method = opts.method || 'GET';
        const body = opts.body ? JSON.parse(opts.body) : undefined;
        if (body) S.sent.push(opts.body);
        const res = handle(method, url, body);
        assert.ok(res, `ruta no simulada: ${method} ${url}`);
        return { ok: res[0] < 400, status: res[0], json: async () => res[1] };
    };
    await import(new URL(`resources/js/pages/ventas.js?run=${++run}`, ROOT).href);
    previous = w.document;
    const d = w.document;
    await until(() => !d.querySelector('[data-state="locked"]').hidden, 'pantalla bloqueada');
    const lock = d.querySelector('[data-state="locked"]');
    lock.elements.namedItem('password').value = PW[as];
    submit(w, lock);
    await until(() => !d.querySelector('[data-state="unlocked"]').hidden && d.querySelector('[data-board] .board-col') || !d.querySelector('[data-empty]').hidden, 'Ventas abierto');
    return { w, d };
}

const until = async (fn, label, ms = 20000) => {
    const t0 = Date.now();
    while (Date.now() - t0 < ms) {
        try { if (await fn()) return; } catch {}
        await new Promise((r) => setTimeout(r, 20));
    }
    throw new Error(`timeout esperando: ${label}`);
};
const submit = (w, form) => form.dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
const cards = (d, stage) => [...d.querySelectorAll(`.board-col[data-stage="${stage}"] .lead-card strong`)].map((s) => s.textContent);
const set = (form, name, value) => {
    const i = form.elements.namedItem(name);
    if (i.type === 'checkbox') i.checked = value;
    else i.value = value;
    i.dispatchEvent(new i.ownerDocument.defaultView.Event('change', { bubbles: true }));
};

test('ventas: base sellada, prospecto cifrado, supervisor, tablero, reasignación y llave de la organización', async () => {
    const ana = await account('ana', null);
    S.org = ana.organization.public_key;
    await account('beto', S.org);
    await account('carla', S.org);

    /* Beto entra por primera vez: se crea su base Leads sellada para Ana (supervisora) y la organización */
    let { w, d } = await openPage('beto');
    await until(() => !d.querySelector('[data-empty]').hidden, 'sin prospectos');
    assert.ok(S.audit.includes('ventas.base_creada'));
    const betoBase = [...S.lists.values()].find((l) => l.owner === 'beto');
    assert.ok(betoBase.access.has('ana') && betoBase.org_key);
    assert.ok(d.querySelector('[data-vendor-filter]').hidden, 'el vendedor no filtra por equipo');
    assert.ok(d.querySelector('[data-tab-link="org"]').hidden);

    /* nuevo prospecto: validaciones, contacto elegido con consentimiento */
    d.querySelector('[data-action="new-lead"]').click();
    const f = d.querySelector('[data-lead-form]');
    assert.ok(f.elements.namedItem('f_c_plazo_compra'), 'campo propio de config/ventas.php');
    submit(w, f);
    await until(() => /nombre/i.test(f.querySelector('.status').textContent), 'falta nombre');
    set(f, 'f_nombre', 'Marta');
    set(f, 'f_apellido', 'Soto');
    set(f, 'f_empresa', 'Colegio Los Andes');
    set(f, 'f_correo', 'marta@losandes.cl');
    set(f, 'temperatura', 'caliente');
    set(f, 'monto_estimado', '2500000');
    set(f, 'contacto_canal', 'correo');
    assert.equal(f.elements.namedItem('contacto_dato').value, 'marta@losandes.cl', 'toma el correo de la ficha');
    submit(w, f);
    await until(() => /acept/i.test(f.querySelector('.status').textContent), 'falta consentimiento');
    set(f, 'contacto_consentimiento', true);
    submit(w, f);
    await until(() => cards(d, 'nuevo').includes('Marta Soto'), 'tarjeta en Nuevo');
    assert.equal(d.querySelector('[data-sum="abiertos"]').textContent, '1');
    assert.match(d.querySelector('[data-sum="monto"]').textContent, /2\.500\.000/);
    const [lead] = S.leads.values();
    assert.equal(lead.contacto_dato, 'marta@losandes.cl');
    // fuera del saludo de los correos automáticos (canal correo, 1.7.0), la ficha solo viaja cifrada
    const sinSaludo = S.sent.map((b) => JSON.stringify({ ...JSON.parse(b), saludo: undefined, saludos: undefined }));
    assert.ok(!sinSaludo.some((b) => b.includes('Colegio Los Andes')), 'la institución nunca viaja en claro fuera del saludo');
    assert.ok(!sinSaludo.some((b) => /"(nombre|apellido)":"(Marta|Soto)"/.test(b)), 'el nombre nunca viaja en claro fuera del saludo');
    assert.ok(S.sent.some((b) => JSON.parse(b).saludo?.nombre === 'Marta' && JSON.parse(b).saludo?.institucion === 'Colegio Los Andes'), 'saludo para el correo elegido');
    assert.ok(!S.sent.some((b) => b.includes('Soto')), 'el apellido no viaja');

    /* avisos por correo: Beto apaga el resumen diario */
    d.querySelector('[data-action="alerts"]').click();
    const af = d.querySelector('[data-alerts-form]');
    assert.ok(af.elements.namedItem('resumen').checked && af.elements.namedItem('inmediatos').checked, 'encendidos por defecto');
    assert.ok(af.querySelector('[data-sup-only]').hidden, 'el vendedor no ve lo del equipo');
    af.elements.namedItem('resumen').checked = false;
    submit(w, af);
    await until(() => d.querySelector('[data-panel="alerts"]').hidden, 'avisos guardados');
    assert.deepEqual(S.avisos, { resumen: false, inmediatos: true });

    /* Carla entra: su base queda sellada; no ve los prospectos de Beto */
    ({ w, d } = await openPage('carla'));
    await until(() => !d.querySelector('[data-empty]').hidden, 'Carla sin prospectos');

    /* Ana (supervisora) ve los de todo el equipo, con su nombre descifrado */
    ({ w, d } = await openPage('ana'));
    await until(() => cards(d, 'nuevo').includes('Marta Soto'), 'Ana ve el prospecto de Beto');
    assert.ok(!d.querySelector('[data-vendor-filter]').hidden);
    assert.equal(d.querySelectorAll('[data-filter="vendedor"] option').length, 4, 'todo el equipo + 3 bases');

    /* arrastrar a Cotizado */
    const card = d.querySelector('.lead-card');
    const dt = { data: {}, setData(k, v) { this.data[k] = v; }, getData(k) { return this.data[k]; } };
    const ev = (type, target) => {
        const e = new w.Event(type, { bubbles: true, cancelable: true });
        e.dataTransfer = dt;
        target.dispatchEvent(e);
    };
    ev('dragstart', card);
    ev('dragover', d.querySelector('.board-col[data-stage="cotizado"]'));
    ev('drop', d.querySelector('.board-col[data-stage="cotizado"] ol'));
    await until(() => cards(d, 'cotizado').includes('Marta Soto'), 'movido a Cotizado');
    assert.equal(lead.etapa, 'cotizado');

    /* reasignar a Carla desde la ficha: se vuelve a cifrar con la llave de la base de Carla */
    d.querySelector('.lead-card').click();
    const f2 = d.querySelector('[data-lead-form]');
    assert.ok(!d.querySelector('[data-owner-field]').hidden, 'la supervisora puede asignar');
    const carlaBase = [...S.lists.values()].find((l) => l.owner === 'carla');
    set(f2, 'vendedor', carlaBase.uuid);
    submit(w, f2);
    await until(() => carlaBase.records.has(lead.uuid), 'movido a la base de Carla');
    assert.ok(!betoBase.records.has(lead.uuid));
    const carlaKey = await L.openSharedListKey(await C.openPrivateKey(S.users.ana.vaultKey, S.users.ana.protected_private_key, 'private-key'), carlaBase.access.get('ana'));
    assert.equal((await L.decryptRecord(carlaKey, carlaBase.uuid, lead.uuid, carlaBase.records.get(lead.uuid))).nombre, 'Marta');
    assert.ok(S.audit.includes('ventas.reasignados:supervisor:1'));

    /* un registro importado en la base de Carla (sin datos de Ventas) aparece como Nuevo pendiente */
    const imp = crypto.randomUUID();
    carlaBase.records.set(imp, await L.encryptRecord(carlaKey, carlaBase.uuid, imp, { empresa: 'Liceo Importado' }));
    ({ w, d } = await openPage('carla'));
    await until(() => cards(d, 'nuevo').includes('Liceo Importado') && cards(d, 'cotizado').includes('Marta Soto'), 'Carla ve ambos');
    assert.match(d.querySelector('[data-setup-note]').textContent, /importado/);

    /* Ana usa la llave de la organización para pasar todo lo de Carla a Beto */
    ({ w, d } = await openPage('ana'));
    w.location.hash = '#organizacion';
    w.dispatchEvent(new w.HashChangeEvent('hashchange'));
    await until(() => !d.querySelector('[data-view="org"]').hidden, 'pestaña organización');
    d.querySelector('[data-action="org-open"]').click();
    await until(() => d.querySelectorAll('[data-org-rows] tr').length === 3, 'bases listadas');
    const row = [...d.querySelectorAll('[data-org-rows] tr')].find((tr) => tr.querySelector('strong').textContent.includes('Carla'));
    row.querySelector('select').value = betoBase.uuid;
    row.querySelector('button').click();
    await until(() => betoBase.records.size === 2 && carlaBase.records.size === 0, 'todo pasó a Beto');
    assert.ok(S.audit.includes('ventas.organizacion_abierta') && S.audit.includes('ventas.reasignados:organizacion:2'));
    const betoKey = await L.openOwnListKey(S.users.beto.vaultKey, null, betoBase.uuid, betoBase.owner_key);
    const names = await Promise.all([...betoBase.records.entries()].map(async ([u, ct]) => (await L.decryptRecord(betoKey, betoBase.uuid, u, ct)).empresa));
    assert.deepEqual(names.sort(), ['Colegio Los Andes', 'Liceo Importado']);

    /* Beto elimina el prospecto importado */
    ({ w, d } = await openPage('beto'));
    await until(() => cards(d, 'nuevo').includes('Liceo Importado'), 'Beto ve el importado');
    [...d.querySelectorAll('.lead-card')].find((c) => c.textContent.includes('Liceo Importado')).click();
    d.querySelector('[data-action="delete-lead"]').click();
    await until(() => !cards(d, 'nuevo').includes('Liceo Importado'), 'eliminado');
    assert.equal(betoBase.records.size, 1);

    /* buzón: dos envíos del formulario web, cifrados para la supervisora y la organización */
    const envio = async (data, canal, pais) => {
        const uuid = crypto.randomUUID();
        const key = await C.generateSymKey();
        return { uuid, canal, pais, ciphertext: await C.encryptJson(key, data, `inbox:${uuid}`),
            llaves: { [ID.ana]: await C.sealForPublicKey(S.users.ana.public_key, key), org: await C.sealForPublicKey(S.org, key) } };
    };
    S.inbox = [
        await envio({ nombre: 'Pedro Web', institucion: 'Colegio del Sitio', cargo: 'Rector', correo: 'pedro@sitio.cl', interes: 'Licencias', mensaje: 'Quiero una demo', pagina: 'https://efectoeducativo.cl/contacto' }, 'correo', 'CL'),
        await envio({ nombre: 'Spam Bot', institucion: 'Spam', whatsapp: '+1 555 0000' }, 'whatsapp', null),
    ];
    ({ w, d } = await openPage('beto'));
    assert.ok(d.querySelector('[data-tab-link="inbox"]').hidden, 'el vendedor no ve la bandeja');
    ({ w, d } = await openPage('ana'));
    await until(() => d.querySelector('[data-inbox-pill]').textContent === '2', 'dos en la bandeja');
    w.location.hash = '#bandeja';
    w.dispatchEvent(new w.HashChangeEvent('hashchange'));
    await until(() => !d.querySelector('[data-view="inbox"]').hidden && d.querySelectorAll('[data-inbox-rows] tr').length === 2, 'bandeja visible');
    const rows = [...d.querySelectorAll('[data-inbox-rows] tr')];
    const pedro = rows.find((tr) => tr.textContent.includes('Pedro Web'));
    assert.match(pedro.textContent, /Colegio del Sitio/);
    assert.match(pedro.textContent, /Quiero una demo/);
    pedro.querySelector('select').value = betoBase.uuid;
    pedro.querySelector('.actions .btn:not(.secondary)').click();
    await until(() => betoBase.records.size === 2, 'asignado a Beto');
    rows.find((tr) => tr.textContent.includes('Spam Bot')).querySelector('.actions .secondary').click();
    await until(() => S.inbox.length === 0 && d.querySelector('[data-inbox-pill]').hidden, 'bandeja vacía');
    const asignado = [...S.leads.values()].find((x) => x.origen === 'web');
    const ficha = await L.decryptRecord(betoKey, betoBase.uuid, asignado.uuid, betoBase.records.get(asignado.uuid));
    assert.deepEqual([ficha.nombre, ficha.empresa, ficha.correo, ficha.comentarios, ficha.c_origen_detalle],
        ['Pedro Web', 'Colegio del Sitio', 'pedro@sitio.cl', 'Quiero una demo', 'Sitio EE · https://efectoeducativo.cl/contacto']);
    assert.equal(asignado.pais, 'CL');

    /* cotización: Beto cotiza con 15 % de descuento → queda por aprobar; Ana aprueba; enviada y aceptada → Ganado */
    S.catalog = [{ id: 1, codigo: 'LIC-01', nombre: 'Licencia anual', descripcion: '', unidad: 'licencia', precios: { CLP: 15000, USD: 16 }, activo: true }];
    ({ w, d } = await openPage('beto'));
    await until(() => [...d.querySelectorAll('.lead-card')].some((c) => c.textContent.includes('Marta Soto')), 'Beto ve a Marta');
    [...d.querySelectorAll('.lead-card')].find((c) => c.textContent.includes('Marta Soto')).click();
    await until(() => !d.querySelector('[data-lead-quotes]').hidden, 'sección de cotizaciones en la ficha');
    d.querySelector('[data-action="quote-new"]').click();
    const qf = d.querySelector('[data-quote-form]');
    await until(() => !d.querySelector('[data-panel="quote"]').hidden, 'editor de cotización');
    assert.equal(qf.elements.namedItem('atencion').value, 'Marta Soto', 'atención desde la ficha');
    assert.equal(qf.elements.namedItem('f_razon_social').value, 'Colegio Los Andes');
    const sel = d.querySelector('[data-quote-product]');
    sel.value = '1';
    sel.dispatchEvent(new w.Event('change', { bubbles: true }));
    const qty = d.querySelector('[data-quote-items] input[data-key="cantidad"]');
    qty.value = '100';
    qty.dispatchEvent(new w.Event('input', { bubbles: true }));
    const disc = d.querySelector('[data-quote-items] input[data-key="descuento"]');
    disc.value = '15';
    disc.dispatchEvent(new w.Event('input', { bubbles: true }));
    assert.match(d.querySelector('[data-quote-discount]').textContent, /15 %.*por aprobar/);
    assert.match(d.querySelector('[data-quote-totals]').textContent, /1\.517\.250/, 'total con IVA: 1.275.000 + 19 %');
    d.querySelector('[data-quote-action="emitir"]').click();
    await until(() => S.quotes[0]?.estado === 'por_aprobar', 'por aprobar');
    const cot = S.quotes[0];
    const privado = await C.decryptJson(betoKey, cot.ciphertext, Q.quoteAad(betoBase.uuid, cot.uuid));
    assert.equal(privado.facturacion.razon_social, 'Colegio Los Andes');
    assert.ok(!S.sent.some((b) => JSON.stringify({ ...JSON.parse(b), saludo: undefined, saludos: undefined }).includes('Los Andes')), 'datos del cliente nunca en claro (salvo el saludo de los correos)');
    assert.ok(d.querySelector('[data-quote-action="aprobar"]').hidden, 'el vendedor no aprueba');

    ({ w, d } = await openPage('ana'));
    await until(() => d.querySelector('[data-quotes-pill]').textContent === '1', 'Ana ve 1 por aprobar');
    w.location.hash = '#cotizaciones';
    w.dispatchEvent(new w.HashChangeEvent('hashchange'));
    await until(() => d.querySelectorAll('[data-quotes-rows] tr').length === 1, 'lista de cotizaciones');
    d.querySelector('[data-quotes-rows] tr').click();
    await until(() => !d.querySelector('[data-quote-action="aprobar"]').hidden, 'botón aprobar');
    d.querySelector('[data-quote-action="aprobar"]').click();
    await until(() => cot.estado === 'lista', 'aprobada');

    ({ w, d } = await openPage('beto'));
    w.location.hash = `#c-${cot.uuid}`;
    w.dispatchEvent(new w.HashChangeEvent('hashchange'));
    await until(() => !d.querySelector('[data-quote-action="enviada"]').hidden, 'lista para enviar');
    d.querySelector('[data-quote-action="pdf"]').click();
    await until(() => S.downloads.length && S.audit.includes('cotizacion.descargada'), 'PDF descargado');
    const pdf = Buffer.from(await S.downloads.at(-1).arrayBuffer()).toString('latin1');
    assert.match(pdf, /^%PDF/);
    assert.match(pdf, new RegExp(cot.folio));
    assert.doesNotMatch(pdf, /BORRADOR/);
    d.querySelector('[data-quote-action="enviada"]').click();
    await until(() => cot.estado === 'enviada' && !d.querySelector('[data-quote-action="aceptada"]').hidden, 'enviada');
    d.querySelector('[data-quote-action="aceptada"]').click();
    await until(() => cot.estado === 'aceptada', 'aceptada');
    assert.equal(S.leads.get(cot.prospecto).etapa, 'ganado');

    /* al reasignar el prospecto, sus cotizaciones se vuelven a cifrar para la base de destino */
    ({ w, d } = await openPage('ana'));
    await until(() => [...d.querySelectorAll('.lead-card')].some((c) => c.textContent.includes('Marta Soto')), 'Ana ve a Marta');
    [...d.querySelectorAll('.lead-card')].find((c) => c.textContent.includes('Marta Soto')).click();
    const lf = d.querySelector('[data-lead-form]');
    lf.elements.namedItem('vendedor').value = carlaBase.uuid;
    lf.dispatchEvent(new w.Event('submit', { cancelable: true, bubbles: true }));
    await until(() => carlaBase.records.has(cot.prospecto), 'Marta pasó a Carla');
    const reasig = JSON.parse(S.sent.filter((b) => b.includes('"destino"')).at(-1));
    assert.equal(reasig.cotizaciones.length, 1);
    const re = await C.decryptJson(carlaKey, reasig.cotizaciones[0].ciphertext, Q.quoteAad(carlaBase.uuid, cot.uuid));
    assert.equal(re.atencion, 'Marta Soto');
    d.querySelector('[data-action="lock"]').click();
});

test('ventas: seguimientos al cliente (cola del día, vista previa, edición, cancelar y plantillas)', async () => {
    const marta = [...S.leads.values()].find((x) => x.contacto_canal === 'correo');
    S.followups = [{ uuid: 'f1', prospecto: marta.uuid, vendedor_id: ID.carla, tipo: 'cotizacion_1', estado: 'pendiente', programado_para: '2026-11-13T14:00:00Z', folio: 'COT-2026-0001', editado: false }];
    const { w, d } = await openPage('carla');
    await until(() => d.querySelector('[data-followups-pill]').textContent === '1', 'contador de la cola');
    w.location.hash = '#seguimientos';
    w.dispatchEvent(new w.HashChangeEvent('hashchange'));
    await until(() => d.querySelector('[data-fu-queue]').textContent.includes('Marta Soto'), 'Marta en la cola');
    assert.match(d.querySelector('[data-followups-intro]').textContent, /11:00/);
    await until(() => d.querySelectorAll('.fu-template').length === 2, 'plantillas');
    const [acuse, cot1] = d.querySelectorAll('.fu-template');
    assert.ok(acuse.querySelector('input[type="checkbox"]').disabled, 'la vendedora no activa tipos');
    assert.ok(acuse.querySelector('select').hidden, 'el acuse solo tiene texto base');
    assert.match(cot1.querySelector('.fu-preview').textContent, /Cotización COT-\d{4}-0001\s+Hola Marta:/);

    // vista previa y edición
    [...d.querySelectorAll('[data-fu-queue] button')].find((b) => b.textContent === 'Ver o editar').click();
    const ff = d.querySelector('[data-followup-form]');
    await until(() => ff.elements.namedItem('asunto').value === 'Cotización COT-2026-0001', 'vista previa');
    assert.equal(d.querySelector('[data-fu-to]').textContent, 'm••••@losandes.cl');
    ff.elements.namedItem('cuerpo').value = 'Hola Marta, ¿pudiste revisarla?';
    submit(w, ff);
    await until(() => S.followups[0].editado && d.querySelector('[data-panel="followup"]').hidden, 'guardado');
    assert.equal(S.followups[0].cuerpo, 'Hola Marta, ¿pudiste revisarla?');
    await until(() => d.querySelector('[data-fu-queue]').textContent.includes('editado'), 'marcado como editado');

    // no enviar
    [...d.querySelectorAll('[data-fu-queue] button')].find((b) => b.textContent === 'No enviar').click();
    await until(() => S.followups[0].estado === 'cancelado' && !d.querySelector('[data-fu-queue-empty]').hidden, 'cola vacía');
    assert.match(d.querySelector('[data-fu-history]').textContent, /Cancelado/);
    assert.ok(d.querySelector('[data-followups-pill]').hidden);
    d.querySelector('[data-action="lock"]').click();
});
