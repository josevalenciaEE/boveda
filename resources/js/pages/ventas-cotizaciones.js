import * as C from '../crypto/vault-crypto.js';
import * as Q from '../data/cotizacion.js';
import * as V from '../data/ventas.js';
import { parseTable, toDelimited } from '../data/csv.js';

/*
 * Cotizaciones, catálogo y reportes del módulo Ventas. Lo usa pages/ventas.js con su contexto (estado, llaves y
 * utilidades). Los datos del cliente de cada cotización (atención, facturación, despacho, observaciones) se cifran
 * con la llave de la base Leads del prospecto; ítems y totales van legibles y el servidor los recalcula.
 */
export function setupQuotes(ctx) {
    const { S, cfg, $, $$, el, api, toast, status, field, isSupervisor, nameOf, errMsg } = ctx;
    const API = '/api/ventas';
    const form = $('[data-quote-form]');
    const panel = $('[data-panel="quote"]');
    const productPanel = $('[data-panel="product"]');
    const productForm = $('[data-product-form]');
    const umbral = () => Number(cfg.cotizacion?.aprobacion_sobre_pct ?? 10);
    let editing = null; // { quote|null, lead, items: [] }
    let returnFocus = null;
    let lastReport = null;

    S.quotes = [];
    S.catalog = [];

    /* ───────── carga ───────── */

    async function load() {
        const [q, c] = await Promise.all([api(`${API}/cotizaciones`, { method: 'GET' }), api(`${API}/catalogo`, { method: 'GET' })]);
        S.quotes = q.cotizaciones;
        S.catalog = c.productos;
        renderPill();
    }

    const quotesOfLead = (uuid) => S.quotes.filter((x) => x.prospecto === uuid);
    const leadOf = (q) => S.leads.find((l) => l.uuid === q.prospecto);

    async function privateOf(q) {
        if (!q?.ciphertext) return {};
        const base = S.bases.get(q.base);
        if (!base?.key) return null;
        try {
            return await C.decryptJson(base.key, q.ciphertext, Q.quoteAad(q.base, q.uuid));
        } catch {
            return null;
        }
    }

    function renderPill() {
        const n = S.quotes.filter((q) => q.estado === 'por_aprobar' && (isSupervisor() || q.vendedor_id === cfg.user_id)).length;
        const pill = $('[data-quotes-pill]');
        pill.textContent = n;
        pill.hidden = !n;
    }

    /* ───────── lista de cotizaciones (pestaña y ficha) ───────── */

    function stateBadge(estado) {
        return el('span', { className: `badge q-${estado}`, textContent: Q.ESTADOS[estado] ?? estado });
    }

    function renderLeadQuotes(lead) {
        const wrap = $('[data-lead-quotes]');
        wrap.hidden = !lead || lead.locked;
        if (wrap.hidden) return;
        const items = quotesOfLead(lead.uuid);
        $('[data-lead-quotes-list]').replaceChildren(...(items.length ? items.map((q) => {
            const b = el('button', { type: 'button' },
                el('span', {}, el('strong', { textContent: q.folio }), ' ', stateBadge(q.estado)),
                el('span', { className: 'muted', textContent: Q.money(q.total, q.moneda) }));
            b.addEventListener('click', () => openQuote(q));
            return el('li', {}, b);
        }) : [el('li', { className: 'muted small', textContent: 'Sin cotizaciones todavía.' })]));
    }

    function renderList() {
        const f = Object.fromEntries($$('[data-quotes-filter]').map((i) => [i.dataset.quotesFilter, i.value]));
        $('[data-quotes-vendor]').hidden = !isSupervisor();
        $('[data-quotes-col-vendor]').hidden = !isSupervisor();
        const rows = S.quotes.filter((q) => (!f.estado || q.estado === f.estado) && (!f.vendedor || Number(q.vendedor_id) === Number(f.vendedor)));
        $('[data-quotes-empty]').hidden = S.quotes.length > 0;
        $('[data-quotes-table]').hidden = !S.quotes.length;
        $('[data-quotes-rows]').replaceChildren(...rows.map((q) => {
            const lead = leadOf(q);
            const tr = el('tr');
            tr.tabIndex = 0;
            const td = (label, ...c) => {
                const x = el('td', {}, ...c);
                x.dataset.label = label;
                return x;
            };
            tr.append(
                td('Folio', el('strong', { textContent: q.folio })),
                td('Prospecto', lead && !lead.locked ? V.displayName(lead.values) : '—'),
                td('Estado', stateBadge(q.estado)),
                td('Total', Q.money(q.total, q.moneda)),
                td('Descuento', el('span', { className: q.requiere_aprobacion ? 'late' : '', textContent: Q.pct(q.descuento_pct) })),
                td('Válida hasta', q.valida_hasta ? q.valida_hasta.split('-').reverse().join('-') : '—'),
                isSupervisor() ? td('Vendedor', nameOf(q.vendedor_id)) : null,
            );
            const open = () => openQuote(q);
            tr.addEventListener('click', open);
            tr.addEventListener('keydown', (e) => (e.key === 'Enter' || e.key === ' ') && (e.preventDefault(), open()));
            return tr;
        }));
    }

    function setupFilters() {
        const est = $('[data-quotes-filter="estado"]');
        if (est.options.length < 2) for (const [k, v] of Object.entries(Q.ESTADOS)) est.append(new Option(v, k));
        const ven = $('[data-quotes-filter="vendedor"]');
        ven.replaceChildren(new Option('Todo el equipo', ''), ...[...S.bases.values()].map((b) => new Option(b.owner_name, String(b.owner_id))));
        $$('[data-quotes-filter]').forEach((i) => (i.onchange = renderList));
    }

    /* ───────── editor ───────── */

    const editable = () => !editing.quote || editing.quote.estado === 'borrador';

    function productOptions() {
        const sel = $('[data-quote-product]');
        const moneda = field(form, 'moneda').value;
        sel.replaceChildren(new Option(S.catalog.length ? 'Agregar del catálogo…' : 'El catálogo está vacío', ''),
            ...S.catalog.filter((p) => p.activo).map((p) => {
                const price = p.precios?.[moneda];
                const o = new Option(`${p.codigo} · ${p.nombre}${price != null ? ` — ${Q.money(price, moneda)}` : ' (sin precio en esta moneda)'}`, String(p.id));
                o.disabled = price == null;
                return o;
            }));
    }

    function renderItems() {
        const ro = !editable();
        const moneda = field(form, 'moneda').value;
        const t = Q.totals(editing.items, field(form, 'descuento_general').value, tax().pct, moneda);
        $('[data-quote-items]').replaceChildren(...editing.items.map((it, i) => {
            const input = (name, cls, props = {}) => {
                const x = el('input', { value: it[name] ?? '', disabled: ro, ...props });
                x.dataset.item = i;
                x.dataset.key = name;
                const labels = { codigo: 'Código', descripcion: 'Descripción', cantidad: 'Cantidad', precio: 'Precio unitario', descuento: 'Descuento %' };
                x.setAttribute('aria-label', `${labels[name]} del ítem ${i + 1}`);
                const td = el('td', { className: cls }, x);
                td.dataset.label = labels[name];
                return td;
            };
            const del = el('button', { type: 'button', className: 'icon-btn', title: 'Quitar', disabled: ro }, el('span', { className: 'sr', textContent: 'Quitar' }), '×');
            del.addEventListener('click', () => {
                editing.items.splice(i, 1);
                renderItems();
            });
            const descTd = input('descripcion', '', { maxLength: 500 });
            if (it.producto_id) {
                // la ficha que va en la cotización: la que quedó fija en la línea o, en borrador, la del catálogo
                const url = Q.EMITIDAS.includes(editing.quote?.estado) ? it.ficha_url : (S.catalog.find((x) => x.id === it.producto_id)?.ficha_url ?? it.ficha_url);
                descTd.append(el('div', { className: 'small' }, url ? fichaLink(url) : el('span', { className: 'warn', textContent: 'Sin ficha técnica en el catálogo' })));
            }
            return el('tr', {},
                input('codigo', 'c-code', { maxLength: 40, readOnly: !!it.producto_id }),
                descTd,
                input('cantidad', 'c-qty num', { type: 'number', min: 0, step: 'any', inputMode: 'decimal' }),
                input('precio', 'c-price num', { type: 'number', min: 0, step: 'any', inputMode: 'decimal' }),
                input('descuento', 'c-disc num', { type: 'number', min: 0, max: 100, step: 'any', inputMode: 'decimal' }),
                el('td', { className: 'c-total', textContent: Q.money(t.items[i].total, moneda) }),
                el('td', {}, del));
        }));
        if (!editing.items.length) $('[data-quote-items]').append(el('tr', {}, el('td', { colSpan: 7, className: 'muted', textContent: 'Agrega productos del catálogo o una línea libre.' })));
        renderTotals(t);
    }

    function tax() {
        return Q.taxFor(cfg.impuestos, editing.lead?.pais, field(form, 'exento').checked);
    }

    function renderTotals(t) {
        const moneda = field(form, 'moneda').value;
        const tx = tax();
        const rows = [['Subtotal neto', t.subtotal]];
        if (Number(field(form, 'descuento_general').value)) rows.push([`Descuento ${Q.pct(field(form, 'descuento_general').value)}`, -t.descuentoGeneralMonto]);
        rows.push(['Neto', t.neto]);
        rows.push([tx.nombre ? `${tx.nombre} ${Q.pct(tx.pct)}` : 'Sin impuesto', t.impuesto]);
        const dl = $('[data-quote-totals]');
        dl.replaceChildren();
        for (const [k, v] of rows) dl.append(el('dt', { textContent: k }), el('dd', { textContent: Q.money(v, moneda) }));
        dl.append(el('dt', { className: 'grand', textContent: 'Total' }), el('dd', { className: 'grand', textContent: Q.money(t.total, moneda) }));
        const p = $('[data-quote-discount]');
        const over = t.descuentoPct > umbral();
        p.className = `small${over ? ' warn' : ''}`;
        p.textContent = `Descuento total sobre el precio de lista: ${Q.pct(t.descuentoPct)}.${over ? ` Supera ${Q.pct(umbral())}: ${isSupervisor() ? 'como supervisor, la aprobación queda a tu nombre.' : 'al emitirla quedará por aprobar.'}` : ''}`;
        if (!tx.nombre && !field(form, 'exento').checked) p.textContent += ' El país del prospecto no tiene impuesto configurado.';
    }

    form.addEventListener('input', (e) => {
        const i = e.target.dataset.item;
        if (i !== undefined) {
            const k = e.target.dataset.key;
            editing.items[i][k] = ['cantidad', 'precio', 'descuento'].includes(k) ? e.target.value : e.target.value;
            const moneda = field(form, 'moneda').value;
            const t = Q.totals(editing.items, field(form, 'descuento_general').value, tax().pct, moneda);
            $$('[data-quote-items] .c-total').forEach((c, n) => (c.textContent = Q.money(t.items[n]?.total ?? 0, moneda)));
            renderTotals(t);
        } else if (e.target.name === 'descuento_general') {
            renderItems();
        }
    });
    form.addEventListener('change', (e) => {
        if (e.target.name === 'exento') renderItems();
        if (e.target.name === 'moneda') {
            // los productos del catálogo toman el precio de la moneda nueva
            const moneda = e.target.value;
            for (const it of editing.items) {
                const p = it.producto_id ? S.catalog.find((x) => x.id === it.producto_id) : null;
                if (p?.precios?.[moneda] != null) it.precio = p.precios[moneda];
            }
            productOptions();
            renderItems();
        }
    });
    $('[data-quote-product]').addEventListener('change', (e) => {
        const p = S.catalog.find((x) => String(x.id) === e.target.value);
        e.target.value = '';
        if (!p) return;
        const moneda = field(form, 'moneda').value;
        editing.items.push({ producto_id: p.id, codigo: p.codigo, descripcion: p.nombre + (p.descripcion ? ` — ${p.descripcion}` : ''), unidad: p.unidad ?? '', cantidad: 1, precio: p.precios[moneda], precio_lista: p.precios[moneda], descuento: 0, ficha_url: p.ficha_url ?? null });
        renderItems();
    });
    $('[data-action="quote-add-free"]').addEventListener('click', () => {
        editing.items.push({ producto_id: null, codigo: '', descripcion: '', unidad: '', cantidad: 1, precio: 0, descuento: 0 });
        renderItems();
        $$('[data-quote-items] input[data-key="descripcion"]').at(-1)?.focus();
    });

    function fillForm(q, priv) {
        const lead = editing.lead;
        const values = lead.values ?? {};
        field(form, 'moneda').value = q?.moneda ?? lead.moneda ?? cfg.moneda_defecto;
        field(form, 'valida_hasta').value = q?.valida_hasta ?? V.localDate(V.addDays(new Date(), cfg.cotizacion?.validez_dias ?? 30));
        field(form, 'exento').checked = q ? !q.impuesto_nombre && Q.taxFor(cfg.impuestos, lead.pais, false).nombre != null : false;
        field(form, 'descuento_general').value = q?.descuento_general || '';
        field(form, 'atencion').value = priv?.atencion ?? [values.nombre, values.apellido].filter(Boolean).join(' ');
        field(form, 'agendamiento').value = priv?.agendamiento ?? '';
        field(form, 'observaciones').value = priv?.observaciones ?? cfg.cotizacion?.observaciones ?? '';
        const f = priv?.facturacion ?? { razon_social: values.empresa ?? '', rut: values.rut ?? '', contacto: field(form, 'atencion').value };
        const d = priv?.despacho ?? {};
        for (const k of ['razon_social', 'rut', 'direccion', 'giro', 'contacto']) field(form, `f_${k}`).value = f[k] ?? '';
        for (const k of ['direccion', 'comuna', 'codigo_postal', 'contacto']) field(form, `d_${k}`).value = d[k] ?? '';
    }

    function readPrivate() {
        const v = (n) => field(form, n).value.trim();
        return {
            atencion: v('atencion'), agendamiento: v('agendamiento'), observaciones: field(form, 'observaciones').value.trim(),
            facturacion: Object.fromEntries(['razon_social', 'rut', 'direccion', 'giro', 'contacto'].map((k) => [k, v(`f_${k}`)])),
            despacho: Object.fromEntries(['direccion', 'comuna', 'codigo_postal', 'contacto'].map((k) => [k, v(`d_${k}`)])),
        };
    }

    function setButtons() {
        const q = editing.quote;
        const st = q?.estado ?? 'borrador';
        const sup = isSupervisor();
        const show = {
            eliminar: !!q && ['borrador', 'por_aprobar'].includes(st),
            guardar: st === 'borrador',
            emitir: st === 'borrador',
            editar: ['lista', 'por_aprobar'].includes(st) && !!q,
            aprobar: st === 'por_aprobar' && sup,
            devolver: st === 'por_aprobar' && sup,
            enviada: st === 'lista',
            aceptada: ['lista', 'enviada'].includes(st),
            rechazada: ['lista', 'enviada'].includes(st),
            pdf: true,
        };
        $$('[data-quote-action]', form).forEach((b) => (b.hidden = !show[b.dataset.quoteAction]));
        const ro = st !== 'borrador';
        $$('.quote-head input, .quote-head select, .quote-bottom input, .quote-bottom textarea', form).forEach((i) => (i.disabled = ro));
        $('[data-quote-add]').hidden = ro;
        $('[data-quote-title]').textContent = q ? q.folio : 'Nueva cotización';
        const badge = $('[data-quote-state]');
        badge.textContent = Q.ESTADOS[st];
        badge.className = `badge q-${st}`;
        const note = $('[data-quote-note]');
        const notes = [];
        if (q?.comentario && st === 'borrador') notes.push(`Devuelta por el supervisor: ${q.comentario}`);
        if (st === 'por_aprobar') notes.push(sup ? `Descuento de ${Q.pct(q.descuento_pct)}: revisa y aprueba o devuélvela con un comentario.` : 'Esperando la aprobación de un supervisor. Te llegará un correo.');
        if (st === 'lista') notes.push(`${q.aprobador ? `Aprobada por ${q.aprobador}. ` : ''}Descarga el PDF, revísalo y envíalo al cliente por correo o WhatsApp; luego márcala como enviada.`);
        if (st === 'rechazada' && q.comentario) notes.push(`Motivo: ${q.comentario}`);
        note.textContent = notes.join(' ');
        note.hidden = !notes.length;
    }

    async function openQuote(q, lead = null) {
        lead ??= leadOf(q);
        if (!lead || lead.locked) return toast('No tienes la llave de la base de este prospecto.');
        const priv = q ? await privateOf(q) : null;
        if (q && priv === null) return toast('No se pudieron descifrar los datos de esta cotización.');
        returnFocus = document.activeElement;
        editing = { quote: q, lead, items: (q?.items ?? []).map((it) => ({ ...it })) };
        options();
        fillForm(q, priv);
        productOptions();
        renderItems();
        setButtons();
        status(form, '');
        panel.hidden = false;
        form.querySelector('select, input')?.focus();
    }

    function options() {
        const sel = field(form, 'moneda');
        if (!sel.options.length) for (const m of cfg.monedas) sel.append(new Option(m, m));
    }

    function closeQuote() {
        panel.hidden = true;
        editing = null;
        if (returnFocus?.isConnected) returnFocus.focus();
        returnFocus = null;
    }
    $$('[data-action="quote-close"]').forEach((b) => b.addEventListener('click', closeQuote));

    function readItems() {
        return editing.items.map((it) => ({
            producto_id: it.producto_id ?? null, codigo: String(it.codigo ?? '').trim(), descripcion: String(it.descripcion ?? '').trim(),
            unidad: it.unidad ?? '', cantidad: Number(it.cantidad), precio: Number(it.precio), descuento: Number(it.descuento) || 0,
        }));
    }

    function problem(items) {
        if (items.some((it) => !it.descripcion)) return 'Cada línea necesita una descripción.';
        if (items.some((it) => !(it.cantidad > 0))) return 'Revisa las cantidades: deben ser mayores que cero.';
        if (items.some((it) => !(it.precio >= 0))) return 'Revisa los precios.';
        return null;
    }

    function upsert(q) {
        const i = S.quotes.findIndex((x) => x.uuid === q.uuid);
        if (i >= 0) S.quotes[i] = q;
        else S.quotes.unshift(q);
        renderPill();
        renderLeadQuotes(editing?.lead ?? leadOf(q));
    }

    /** Guarda el borrador (crea o actualiza). Un prospecto importado se incorpora al embudo antes. */
    async function save() {
        const items = readItems();
        const bad = problem(items);
        if (bad) throw new Error(bad);
        const lead = editing.lead;
        if (lead.pending) await ctx.adopt(lead);
        const base = S.bases.get(lead.base);
        const uuid = editing.quote?.uuid ?? crypto.randomUUID();
        const ciphertext = await C.encryptJson(base.key, readPrivate(), Q.quoteAad(base.uuid, uuid));
        const body = {
            moneda: field(form, 'moneda').value, items, descuento_general: Number(field(form, 'descuento_general').value) || 0,
            exento: field(form, 'exento').checked, valida_hasta: field(form, 'valida_hasta').value || null, ciphertext,
        };
        const res = editing.quote
            ? await api(`${API}/cotizaciones/${uuid}`, { method: 'PUT', body: { ...body, revision: editing.quote.revision } })
            : await api(`${API}/cotizaciones`, { body: { ...body, uuid, prospecto: lead.uuid } });
        editing.quote = res.cotizacion;
        upsert(res.cotizacion);
        return res.cotizacion;
    }

    async function action(name) {
        const q = editing.quote;
        const run = async (path, body = {}) => {
            const res = await api(`${API}/cotizaciones/${q.uuid}/${path}`, { body });
            editing.quote = res.cotizacion;
            upsert(res.cotizacion);
            if (res.lead) ctx.updateLead(res.lead);
            return res;
        };
        switch (name) {
            case 'guardar':
                await save();
                toast('Borrador guardado.');
                break;
            case 'emitir': {
                const saved = await save();
                const res = await api(`${API}/cotizaciones/${saved.uuid}/emitir`, { body: {} });
                editing.quote = res.cotizacion;
                upsert(res.cotizacion);
                toast(res.cotizacion.estado === 'por_aprobar' ? 'Enviada a aprobación: el supervisor recibe un correo.' : 'Cotización emitida: ya puedes descargar el PDF.');
                break;
            }
            case 'aprobar':
                await run('aprobar');
                toast('Cotización aprobada. Se avisó al vendedor.');
                break;
            case 'devolver': {
                const comentario = window.prompt('¿Qué debe corregir? (sin datos personales: va por correo)');
                if (!comentario || comentario.trim().length < 3) return;
                await run('devolver', { comentario: comentario.trim() });
                toast('Cotización devuelta al vendedor.');
                break;
            }
            case 'editar':
                await run('editar');
                toast('La cotización volvió a borrador.');
                break;
            case 'enviada':
                await run('enviada');
                toast('Marcada como enviada. El prospecto pasó a Cotizado.');
                break;
            case 'aceptada':
                if (!window.confirm(`¿El cliente aceptó la cotización ${q.folio}? El prospecto pasará a Ganado por ${Q.money(q.total, q.moneda)}.`)) return;
                await run('aceptada');
                toast('¡Cotización aceptada! El prospecto quedó como Ganado.');
                break;
            case 'rechazada': {
                const motivo = window.prompt('Motivo del rechazo (opcional, sin datos personales)') ?? null;
                if (motivo === null) return;
                await run('rechazada', { comentario: motivo.trim() || null });
                toast('Cotización marcada como rechazada.');
                break;
            }
            case 'eliminar':
                if (!window.confirm(`¿Eliminar la cotización ${q.folio}?`)) return;
                await api(`${API}/cotizaciones/${q.uuid}`, { method: 'DELETE' });
                S.quotes = S.quotes.filter((x) => x.uuid !== q.uuid);
                renderPill();
                renderLeadQuotes(editing.lead);
                closeQuote();
                renderList();
                return toast('Cotización eliminada.');
            case 'pdf':
                await downloadPdf();
                return;
        }
        setButtons();
        renderItems();
        renderList();
        ctx.renderAll();
    }

    $$('[data-quote-action]', form).forEach((b) => b.addEventListener('click', async () => {
        const name = b.dataset.quoteAction;
        b.disabled = true;
        try {
            await action(name);
            status(form, '');
        } catch (err) {
            if (err.data?.conflict) {
                await load();
                closeQuote();
            }
            status(form, errMsg(err), 'error');
        } finally {
            b.disabled = false;
        }
    }));
    form.addEventListener('submit', (e) => e.preventDefault());

    async function downloadPdf() {
        // si es borrador, primero se guarda (el PDF sale marcado "BORRADOR")
        if (!editing.quote || editing.quote.estado === 'borrador') await save();
        const q = editing.quote;
        const lead = editing.lead;
        const v = lead.values ?? {};
        const logo = await Q.logoJpeg(cfg.cotizacion?.logo);
        const bytes = Q.buildQuotePdf({
            q: { ...q, fecha: (q.emitida_at ?? q.created_at ?? new Date().toISOString()).slice(0, 10), privado: readPrivate() },
            cliente: {
                institucion: v.empresa ?? '', rut: v.rut ?? '', telefono: v.telefono || v.celular || '', correo: v.correo ?? '',
                canal: cfg.canales_contacto[lead.contacto_canal] ?? '',
            },
            emisor: cfg.cotizacion ?? {}, logo, vendedor: nameOf(lead.vendedor_id),
        });
        ctx.download(bytes, `${q.folio}${Q.EMITIDAS.includes(q.estado) ? '' : '-borrador'}.pdf`, 'application/pdf');
        api(`${API}/cotizaciones/${q.uuid}/descargada`, { body: {} }).catch(() => {});
        setButtons();
    }

    $('[data-action="quote-new"]').addEventListener('click', () => {
        const lead = ctx.currentLead();
        if (!lead) return toast('Guarda el prospecto antes de cotizar.');
        openQuote(null, lead);
    });

    /* ───────── reasignación: re-cifrar los datos del cliente de las cotizaciones ───────── */

    async function reencrypt(leadUuids, keyOf, srcOf, dest, destKey, extra = []) {
        const out = [];
        const pool = new Map();
        for (const q of [...extra, ...S.quotes]) if (leadUuids.includes(q.prospecto) && q.ciphertext && !pool.has(q.uuid)) pool.set(q.uuid, q);
        for (const q of pool.values()) {
            const src = q.base ?? srcOf(q.prospecto);
            if (src === dest.uuid) continue;
            const data = await C.decryptJson(keyOf(src), q.ciphertext, Q.quoteAad(src, q.uuid));
            out.push({ uuid: q.uuid, prospecto: q.prospecto, ciphertext: await C.encryptJson(destKey, data, Q.quoteAad(dest.uuid, q.uuid)) });
        }
        return out;
    }

    /* ───────── catálogo ───────── */

    function renderCatalog() {
        $('[data-catalog-empty]').hidden = S.catalog.length > 0;
        $('[data-catalog-table]').hidden = !S.catalog.length;
        $('[data-catalog-currencies]').textContent = cfg.monedas.join(', ');
        $('[data-catalog-rows]').replaceChildren(...S.catalog.map((p) => {
            const tr = el('tr');
            tr.tabIndex = 0;
            const prices = cfg.monedas.filter((m) => p.precios?.[m] != null).map((m) => Q.money(p.precios[m], m)).join(' · ') || '—';
            tr.append(el('td', { textContent: p.codigo }), el('td', {}, el('strong', { textContent: p.nombre }), p.descripcion ? el('br') : null, p.descripcion ? el('span', { className: 'muted small', textContent: p.descripcion }) : null),
                el('td', { textContent: p.unidad || '—' }), el('td', { textContent: prices }),
                el('td', {}, p.ficha_url ? fichaLink(p.ficha_url, 'Ver') : el('span', { className: 'muted', textContent: '—' })),
                el('td', { textContent: p.activo ? 'Disponible' : 'Oculto' }), el('td'));
            const open = () => openProduct(p);
            tr.addEventListener('click', open);
            tr.addEventListener('keydown', (e) => e.key === 'Enter' && open());
            return tr;
        }));
    }

    /** Enlace a una ficha técnica (se abre en otra pestaña, sin enviar la bóveda como referente). */
    function fichaLink(url, label = 'Ficha técnica') {
        const a = el('a', { href: url, target: '_blank', rel: 'noopener noreferrer', textContent: label, className: 'ficha-link' });
        a.addEventListener('click', (e) => e.stopPropagation());
        return a;
    }
    function syncFichaOpen() {
        const v = field(productForm, 'ficha_url').value.trim();
        const a = $('[data-product-ficha-open]');
        a.hidden = !/^https:\/\/\S+$/i.test(v);
        if (!a.hidden) a.href = v;
    }
    field(productForm, 'ficha_url').addEventListener('input', syncFichaOpen);

    let editingProduct = null;
    function openProduct(p) {
        editingProduct = p;
        for (const k of ['codigo', 'nombre', 'descripcion', 'unidad', 'ficha_url']) field(productForm, k).value = p?.[k] ?? '';
        syncFichaOpen();
        field(productForm, 'codigo').readOnly = !!p;
        field(productForm, 'activo').checked = p ? p.activo : true;
        $('[data-product-prices]').replaceChildren(...cfg.monedas.map((m) => el('label', { className: 'field' }, el('span', { textContent: `Precio ${m} (sin impuesto)` }),
            el('input', { type: 'number', min: 0, step: 'any', name: `precio_${m}`, value: p?.precios?.[m] ?? '', inputMode: 'decimal' }))));
        $('[data-action="product-delete"]').hidden = !p;
        status(productForm, '');
        productPanel.hidden = false;
        field(productForm, p ? 'nombre' : 'codigo').focus();
    }
    const closeProduct = () => {
        productPanel.hidden = true;
        editingProduct = null;
    };
    $$('[data-action="product-close"]').forEach((b) => b.addEventListener('click', closeProduct));
    $('[data-action="product-new"]').addEventListener('click', () => openProduct(null));
    productForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const precios = Object.fromEntries(cfg.monedas.map((m) => [m, field(productForm, `precio_${m}`).value]).filter(([, v]) => v !== '').map(([m, v]) => [m, Number(v)]));
        const p = { codigo: field(productForm, 'codigo').value.trim(), nombre: field(productForm, 'nombre').value.trim(), descripcion: field(productForm, 'descripcion').value.trim(),
            unidad: field(productForm, 'unidad').value.trim(), precios, activo: field(productForm, 'activo').checked,
            ficha_url: field(productForm, 'ficha_url').value.trim() || null };
        if (p.ficha_url && !/^https:\/\/\S+$/i.test(p.ficha_url)) return status(productForm, 'La ficha técnica debe ser una dirección que empiece con https://.', 'error');
        if (!p.codigo || !p.nombre) return status(productForm, 'Escribe el código y el nombre.', 'error');
        if (!Object.keys(precios).length) return status(productForm, 'Escribe al menos un precio.', 'error');
        try {
            const res = await api(`${API}/catalogo`, { body: { productos: [p] } });
            S.catalog = res.productos;
            closeProduct();
            renderCatalog();
            toast('Producto guardado.');
        } catch (err) {
            status(productForm, errMsg(err), 'error');
        }
    });
    $('[data-action="product-delete"]').addEventListener('click', async () => {
        if (!editingProduct || !window.confirm(`¿Eliminar ${editingProduct.codigo}? Las cotizaciones ya creadas no cambian. Si solo quieres ocultarlo, desmarca "Disponible para cotizar".`)) return;
        try {
            await api(`${API}/catalogo/${editingProduct.id}`, { method: 'DELETE' });
            S.catalog = S.catalog.filter((x) => x.id !== editingProduct.id);
            closeProduct();
            renderCatalog();
        } catch (err) {
            status(productForm, errMsg(err), 'error');
        }
    });
    const pasteForm = $('[data-catalog-paste-form]');
    $('[data-action="catalog-paste"]').addEventListener('click', () => {
        pasteForm.hidden = false;
        field(pasteForm, 'tabla').focus();
    });
    $('[data-action="catalog-paste-cancel"]').addEventListener('click', () => (pasteForm.hidden = true));
    pasteForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const { productos, problemas } = Q.parseCatalog(parseTable(field(pasteForm, 'tabla').value).rows, cfg.monedas);
        if (!productos.length) return status(pasteForm, problemas.join(' ') || 'No se encontraron productos.', 'error');
        if (problemas.length && !window.confirm(`${problemas.length} fila(s) con problemas se omitirán:\n${problemas.slice(0, 5).join('\n')}\n¿Importar los ${productos.length} productos válidos?`)) return;
        try {
            const res = await api(`${API}/catalogo`, { body: { productos } });
            S.catalog = res.productos;
            field(pasteForm, 'tabla').value = '';
            pasteForm.hidden = true;
            renderCatalog();
            toast(`${productos.length} producto(s) importados.`);
        } catch (err) {
            status(pasteForm, errMsg(err), 'error');
        }
    });

    /* ───────── reportes ───────── */

    const reportsForm = $('[data-reports-form]');

    function bars(rows, label, value, fmt = (n) => n.toLocaleString('es-CL')) {
        const max = Math.max(1, ...rows.map(value));
        const table = el('table', { className: 'report-table' });
        for (const r of rows) {
            const bar = el('div', { className: 'bar' });
            bar.style.width = `${Math.round((value(r) / max) * 100)}%`;
            table.append(el('tr', {}, el('td', { textContent: label(r) }), el('td', { className: 'n', textContent: fmt(value(r)) }), el('td', { className: 'w' }, bar)));
        }
        if (!rows.length) table.append(el('tr', {}, el('td', { className: 'muted', textContent: 'Sin datos en el período.' })));
        return table;
    }
    const bag = (b) => Object.entries(b ?? {}).map(([m, n]) => Q.money(n, m)).join(' + ') || '—';
    const hours = (h) => (h == null ? '—' : h < 48 ? `${h.toLocaleString('es-CL')} h` : `${(h / 24).toLocaleString('es-CL', { maximumFractionDigits: 1 })} días`);
    const card = (title, ...children) => el('section', { className: 'card' }, el('h3', { textContent: title }), ...children);

    function renderReport(r) {
        lastReport = r;
        const s = r.resumen;
        const c = r.cotizaciones;
        const kv = (pairs) => {
            const t = el('table', { className: 'report-table' });
            for (const [k, v] of pairs) t.append(el('tr', {}, el('th', { textContent: k, scope: 'row' }), el('td', { className: 'n', textContent: v })));
            return t;
        };
        const vend = el('table', { className: 'report-table' });
        vend.append(el('tr', {}, ...['Vendedor', 'Nuevos', 'Abiertos', 'Ganados', 'Perdidos', 'Cierre', 'Ganado', 'Respuesta'].map((h) => el('th', { textContent: h, scope: 'col' }))));
        for (const v of r.por_vendedor) {
            vend.append(el('tr', {}, el('td', { textContent: v.vendedor }), ...[v.nuevos, v.abiertos, v.ganados, v.perdidos].map((n) => el('td', { className: 'n', textContent: n })),
                el('td', { className: 'n', textContent: v.tasa_cierre == null ? '—' : `${v.tasa_cierre} %` }), el('td', { className: 'n', textContent: bag(v.monto_ganado) }), el('td', { className: 'n', textContent: hours(v.respuesta_horas) })));
        }
        const productos = el('table', { className: 'report-table' });
        productos.append(el('tr', {}, ...['Código', 'Producto', 'Cantidad', 'Monto neto'].map((h) => el('th', { textContent: h, scope: 'col' }))));
        for (const p of c.productos) productos.append(el('tr', {}, el('td', { textContent: p.codigo }), el('td', { textContent: p.descripcion }), el('td', { className: 'n', textContent: Number(p.cantidad).toLocaleString('es-CL') }), el('td', { className: 'n', textContent: Q.money(p.monto, p.moneda) })));
        if (!c.productos.length) productos.append(el('tr', {}, el('td', { className: 'muted', colSpan: 4, textContent: 'Sin cotizaciones aceptadas en el período.' })));

        $('[data-reports]').replaceChildren(el('div', { className: 'report-grid' },
            card('Resumen del período', kv([
                ['Prospectos nuevos', s.nuevos], ['Abiertos hoy', s.abiertos], ['Ganados', s.ganados], ['Perdidos', s.perdidos],
                ['Tasa de cierre', s.tasa_cierre == null ? '—' : `${s.tasa_cierre} %`], ['Monto ganado', bag(s.monto_ganado)], ['Monto en curso', bag(s.monto_abierto)],
                ['Tiempo de respuesta (mediana)', hours(s.respuesta_horas)],
            ])),
            card('Embudo actual', bars(r.por_etapa, (e) => e.nombre, (e) => e.cantidad)),
            card('Cotizaciones', kv([
                ['Creadas', c.creadas], ['Emitidas', c.emitidas], ['Aceptadas', c.aceptadas], ['Rechazadas', c.rechazadas], ['Vencidas', c.vencidas], ['Por aprobar', c.por_aprobar],
                ['Monto emitido', bag(c.monto_emitido)], ['Monto aceptado', bag(c.monto_aceptado)],
                ['Días hasta aceptación (mediana)', c.dias_a_aceptacion == null ? '—' : c.dias_a_aceptacion.toLocaleString('es-CL')],
            ])),
            card('Nuevos por origen', bars(r.por_origen, (o) => cfg.origenes[o.clave] ?? o.clave, (o) => o.cantidad)),
            card('Nuevos por país', bars(r.por_pais, (o) => cfg.paises[o.clave] ?? (o.clave === '—' ? 'Sin país' : o.clave), (o) => o.cantidad)),
            card('Motivos de pérdida', bars(r.motivos_perdida, (o) => cfg.motivos_perdida[o.clave] ?? o.clave, (o) => o.cantidad)),
            card('Ganados por mes', bars(r.ganados_por_mes, (m) => `${m.mes} · ${bag(m.monto)}`, (m) => m.cantidad)),
        ), card('Por vendedor', el('div', { className: 'vault-table-wrap' }, vend)), card('Productos en cotizaciones aceptadas', el('div', { className: 'vault-table-wrap' }, productos)));
    }

    async function loadReport() {
        const st = $('[data-reports-status]');
        const params = new URLSearchParams([...new FormData(reportsForm)].filter(([, v]) => v !== ''));
        st.textContent = 'Calculando…';
        try {
            renderReport(await api(`${API}/reportes?${params}`, { method: 'GET' }));
            st.textContent = `Período: ${lastReport.periodo.desde.split('-').reverse().join('-')} al ${lastReport.periodo.hasta.split('-').reverse().join('-')}.`;
        } catch (err) {
            st.textContent = errMsg(err);
        }
    }
    reportsForm.addEventListener('submit', (e) => {
        e.preventDefault();
        loadReport();
    });
    $('[data-action="reports-csv"]').addEventListener('click', () => {
        if (!lastReport) return toast('Primero calcula el reporte.');
        const rows = lastReport.por_vendedor.map((v) => [v.vendedor, v.nuevos, v.abiertos, v.ganados, v.perdidos, v.tasa_cierre ?? '', bag(v.monto_ganado), bag(v.monto_abierto), v.respuesta_horas ?? '']);
        const csv = toDelimited(['Vendedor', 'Nuevos', 'Abiertos', 'Ganados', 'Perdidos', 'Tasa de cierre %', 'Monto ganado', 'Monto en curso', 'Respuesta (horas)'], rows, ';');
        ctx.download(`\ufeff${csv}`, `ventas-${lastReport.periodo.desde}-${lastReport.periodo.hasta}.csv`, 'text/csv;charset=utf-8');
    });

    function setupReports() {
        $('[data-reports-vendor]').hidden = !isSupervisor();
        field(reportsForm, 'vendedor').replaceChildren(new Option('Todo el equipo', ''), ...[...S.bases.values()].map((b) => new Option(b.owner_name, String(b.owner_id))));
        if (!field(reportsForm, 'desde').value) {
            field(reportsForm, 'desde').value = V.localDate(V.addDays(new Date(), -89));
            field(reportsForm, 'hasta').value = V.localDate(new Date());
        }
    }

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (!productPanel.hidden) closeProduct();
        else if (!panel.hidden) closeQuote();
    });

    return {
        load, renderLeadQuotes, renderList, renderCatalog, loadReport, setupFilters, setupReports, openQuote, reencrypt,
        quoteByUuid: (uuid) => S.quotes.find((q) => q.uuid === uuid),
        reset: () => {
            if (!panel.hidden) closeQuote();
            if (!productPanel.hidden) closeProduct();
            S.quotes = [];
            S.catalog = [];
            $('[data-quotes-rows]').replaceChildren();
            $('[data-reports]').replaceChildren();
            lastReport = null;
        },
    };
}
