import * as F from '../data/seguimientos.js';
import * as V from '../data/ventas.js';

/*
 * Seguimientos automáticos al cliente (Ventas → Seguimientos): cola del día, plantillas e historial, y en la ficha
 * la pausa y los correos de ese prospecto. El servidor arma la cola a las 07:30 y la envía a la hora fijada; aquí se
 * revisa, edita o cancela. Los nombres de los prospectos salen de las fichas descifradas en este navegador.
 */
export function setupFollowups(ctx) {
    const { S, cfg, $, $$, el, api, toast, status, field, busy, isSupervisor, nameOf, errMsg } = ctx;
    const API = '/api/ventas';
    const tipos = cfg.seguimientos?.tipos ?? {};
    const hora = cfg.seguimientos?.hora ?? '11:00';
    const panel = $('[data-panel="followup"]');
    const form = $('[data-followup-form]');
    let templates = null;
    let editing = null;
    let returnFocus = null;

    S.followups = [];

    const tipoName = (t) => tipos[t] ?? t;
    const leadOf = (f) => S.leads.find((l) => l.uuid === f.prospecto);
    const leadName = (f) => {
        const l = leadOf(f);
        return l && !l.locked ? V.displayName(l.values) : 'Prospecto';
    };
    const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-CL', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—');
    const mine = (f) => Number(f.vendedor_id) === Number(cfg.user_id);

    function setState(st) {
        S.followups = st?.seguimientos ?? [];
        S.followupsActive = st?.seguimientos_activos ?? [];
        renderPill();
    }

    function renderPill() {
        const pill = $('[data-followups-pill]');
        const n = S.followups.filter((f) => f.estado === 'pendiente' && (mine(f) || isSupervisor())).length;
        pill.textContent = n;
        pill.hidden = !n;
    }

    /** Guarda en el servidor el nombre para el saludo de los prospectos que aún no lo tienen (fichas ya descifradas). */
    async function backfillGreetings() {
        const editable = (l) => mine({ vendedor_id: l.vendedor_id }) || isSupervisor();
        const list = F.greetingsFor(S.leads, editable).slice(0, 500);
        if (!list.length) return;
        try {
            await api(`${API}/saludos`, { body: { saludos: list } });
            for (const g of list) {
                const l = S.leads.find((x) => x.uuid === g.uuid);
                if (l) l.saludo = true;
            }
        } catch {
            /* se reintenta la próxima vez que se abra Ventas */
        }
    }

    /* ───────── pestaña ───────── */

    function render() {
        const active = S.followupsActive ?? [];
        $('[data-followups-intro]').textContent = active.length
            ? `Correos automáticos a los clientes, a nombre de cada vendedor (las respuestas le llegan a su correo). La cola de cada día hábil sale a las ${hora}: revisa, edita o cancela antes. Activos: ${active.map(tipoName).join(', ')}.`
            : 'Los correos automáticos a los clientes están desactivados. ' + (isSupervisor() ? 'Actívalos más abajo, en cada plantilla.' : 'Un supervisor los activa desde esta pestaña.');
        const { queue, history } = F.splitFollowups(S.followups);
        const showVendor = isSupervisor();
        $$('[data-fu-vendor-col]').forEach((th) => (th.hidden = !showVendor));

        const qRows = queue.map((f) => el('tr', {},
            el('td', {}, el('span', { textContent: fmt(f.programado_para) }), f.estado === 'error' ? el('br') : null, f.estado === 'error' ? el('span', { className: 'muted small', textContent: f.motivo ?? 'No se pudo enviar.' }) : null),
            el('td', {}, el('a', { href: `#p-${f.prospecto}`, textContent: leadName(f) })),
            el('td', {}, el('span', { textContent: tipoName(f.tipo) }), f.folio ? el('span', { className: 'muted small', textContent: ` · ${f.folio}` }) : null, f.editado ? el('span', { className: 'muted small', textContent: ' · editado' }) : null),
            showVendor ? el('td', { textContent: nameOf(f.vendedor_id) }) : null,
            el('td', { className: 'actions' },
                el('button', { type: 'button', className: 'btn small secondary', textContent: 'Ver o editar', onclick: () => openFollowup(f) }),
                el('button', { type: 'button', className: 'btn small secondary', textContent: 'No enviar', onclick: (e) => cancel(f, e.currentTarget) })),
        ));
        $('[data-fu-queue]').replaceChildren(...qRows);
        $('[data-fu-queue-table]').hidden = !qRows.length;
        $('[data-fu-queue-empty]').hidden = !!qRows.length;

        const hRows = history.slice(0, 200).map((f) => el('tr', {},
            el('td', { textContent: fmt(f.enviado_at ?? f.programado_para) }),
            el('td', {}, el('a', { href: `#p-${f.prospecto}`, textContent: leadName(f) })),
            el('td', {}, el('span', { textContent: tipoName(f.tipo) }), f.folio ? el('span', { className: 'muted small', textContent: ` · ${f.folio}` }) : null),
            el('td', {}, el('span', { className: `badge fu-${f.estado}`, textContent: F.ESTADOS[f.estado] ?? f.estado }), f.motivo ? el('br') : null, f.motivo ? el('span', { className: 'muted small', textContent: f.motivo }) : null),
            el('td', { className: 'actions' }, f.estado === 'enviado' ? el('button', { type: 'button', className: 'btn small secondary', textContent: 'Ver', onclick: () => openFollowup(f) }) : null),
        ));
        $('[data-fu-history]').replaceChildren(...hRows);
        $('[data-fu-history-table]').hidden = !hRows.length;
        $('[data-fu-history-empty]').hidden = !!hRows.length;

        if (templates) renderTemplates();
        else loadTemplates();
    }

    async function loadTemplates() {
        try {
            templates = await api(`${API}/plantillas`, { method: 'GET' });
            renderTemplates();
        } catch (err) {
            $('[data-fu-templates]').replaceChildren(el('p', { className: 'status error', textContent: errMsg(err) }));
        }
    }

    function renderTemplates() {
        $('[data-fu-vars]').textContent = `Variables: ${F.VARIABLES.map((v) => `{${v}}`).join(' ')}. Lo que va entre [[ y ]] se omite si falta un dato, por ejemplo "Hola[[ {nombre}]]:". Salen desde ${templates.remitente} con el nombre del vendedor.`;
        $('[data-fu-templates]').replaceChildren(...templates.plantillas.map(templateCard));
    }

    function templateCard(t) {
        const sup = isSupervisor();
        // qué texto se edita: el base del equipo (supervisores) o el propio
        const canBase = sup;
        const canOwn = !t.solo_base;
        let alcance = canOwn && (t.mia || !canBase) ? 'mia' : 'base';
        const current = () => (alcance === 'mia' ? (t.mia ?? t.base) : t.base);

        const asunto = el('input', { type: 'text', maxLength: 200, value: current().asunto, name: `asunto-${t.tipo}` });
        const cuerpo = el('textarea', { rows: 9, maxLength: 5000, value: current().cuerpo, name: `cuerpo-${t.tipo}` });
        const preview = el('pre', { className: 'fu-preview' });
        const msg = el('p', { className: 'status', role: 'status' });
        const refreshPreview = () => {
            const vars = F.sampleVars({ vendedor: t.tipo === 'acuse' ? '' : cfg.user_name, empresa: cfg.empresa, prefijo: cfg.cotizacion?.prefijo ?? 'COT' });
            preview.textContent = `${F.render(asunto.value, vars)}\n\n${F.render(cuerpo.value, vars)}`;
            const problems = F.templateProblems(`${asunto.value} ${cuerpo.value}`);
            msg.textContent = problems.join(' ');
            msg.className = problems.length ? 'status error' : 'status';
        };
        asunto.addEventListener('input', refreshPreview);
        cuerpo.addEventListener('input', refreshPreview);

        const scope = el('select', { name: `alcance-${t.tipo}` });
        if (canBase) scope.append(new Option('Texto base del equipo', 'base'));
        if (canOwn) scope.append(new Option(t.mia ? 'Mi versión' : 'Mi versión (aún no la creo)', 'mia'));
        scope.value = alcance;
        scope.hidden = scope.options.length < 2;
        scope.addEventListener('change', () => {
            alcance = scope.value;
            asunto.value = current().asunto;
            cuerpo.value = current().cuerpo;
            resetBtn.textContent = alcance === 'mia' ? 'Usar el texto base' : 'Volver al texto original';
            resetBtn.hidden = alcance === 'mia' ? !t.mia : !t.base.editada;
            refreshPreview();
        });

        const active = el('input', { type: 'checkbox', checked: t.activo, disabled: !sup });
        const save = el('button', { type: 'button', className: 'btn small', textContent: 'Guardar' });
        const test = el('button', { type: 'button', className: 'btn small secondary', textContent: 'Enviarme una prueba' });
        const resetBtn = el('button', { type: 'button', className: 'btn small secondary', textContent: alcance === 'mia' ? 'Usar el texto base' : 'Volver al texto original' });
        resetBtn.hidden = alcance === 'mia' ? !t.mia : !t.base.editada;

        const persist = async (body) => {
            templates = await api(`${API}/plantillas/${t.tipo}`, { method: 'PUT', body });
            S.followupsActive = templates.plantillas.filter((x) => x.activo).map((x) => x.tipo);
            render();
        };
        save.addEventListener('click', async () => {
            save.disabled = true;
            try {
                await persist({ alcance, asunto: asunto.value, cuerpo: cuerpo.value });
                toast(alcance === 'mia' ? 'Tu versión quedó guardada: tus correos usarán este texto.' : 'Texto base guardado.');
            } catch (err) {
                msg.textContent = errMsg(err);
                msg.className = 'status error';
                save.disabled = false;
            }
        });
        active.addEventListener('change', async () => {
            if (active.checked && !window.confirm(`¿Activar «${t.nombre}»? ${t.cola ? `Desde mañana se programarán en la cola diaria (salen a las ${hora}).` : 'Se enviará de inmediato a cada prospecto que llegue desde un sitio web con el correo como canal.'}`)) {
                active.checked = false;
                return;
            }
            try {
                await persist({ alcance: 'base', asunto: t.base.asunto, cuerpo: t.base.cuerpo, activo: active.checked });
                toast(active.checked ? `«${t.nombre}» activado.` : `«${t.nombre}» desactivado: se cancelaron los de la cola.`);
            } catch (err) {
                active.checked = !active.checked;
                toast(errMsg(err));
            }
        });
        resetBtn.addEventListener('click', async () => {
            try {
                templates = await api(`${API}/plantillas/${t.tipo}?alcance=${alcance}`, { method: 'DELETE' });
                renderTemplates();
                toast(alcance === 'mia' ? 'Volviste al texto base del equipo.' : 'Se restauró el texto original.');
            } catch (err) {
                toast(errMsg(err));
            }
        });
        test.addEventListener('click', async () => {
            test.disabled = true;
            try {
                const r = await api(`${API}/plantillas/${t.tipo}/probar`, { body: { asunto: asunto.value, cuerpo: cuerpo.value } });
                toast(`Prueba enviada a ${r.para}.`);
            } catch (err) {
                toast(errMsg(err));
            } finally {
                test.disabled = false;
            }
        });

        refreshPreview();
        return el('details', { className: 'card fu-template' },
            el('summary', {},
                el('strong', { textContent: t.nombre }),
                el('span', { className: `badge ${t.activo ? 'fu-enviado' : 'fu-cancelado'}`, textContent: t.activo ? 'Activo' : 'Inactivo' }),
                t.mia ? el('span', { className: 'muted small', textContent: 'usa tu versión' }) : null),
            el('p', { className: 'muted small', textContent: `${t.cuando}${t.consentimiento ? ' Requiere consentimiento.' : ''}` }),
            el('label', { className: 'check' }, active, el('span', { textContent: sup ? ' Activo para todo el equipo' : (t.activo ? ' Activo (lo decide un supervisor)' : ' Inactivo (lo activa un supervisor)') })),
            el('label', { className: 'field', hidden: scope.hidden }, el('span', { textContent: 'Texto que editas' }), scope),
            el('label', { className: 'field' }, el('span', { textContent: 'Asunto' }), asunto),
            el('label', { className: 'field' }, el('span', { textContent: 'Mensaje' }), cuerpo),
            el('div', { className: 'fu-preview-wrap' }, el('span', { className: 'muted small', textContent: 'Vista previa con datos de ejemplo:' }), preview),
            msg,
            el('div', { className: 'row' }, save, test, resetBtn),
        );
    }

    /* ───────── un correo de la cola ───────── */

    async function openFollowup(f) {
        returnFocus = document.activeElement;
        editing = f;
        status(form, 'Cargando…');
        panel.hidden = false;
        const editable = f.estado === 'pendiente' || f.estado === 'error';
        $('[data-fu-title]').textContent = `${tipoName(f.tipo)} · ${leadName(f)}`;
        field(form, 'asunto').readOnly = !editable;
        field(form, 'cuerpo').readOnly = !editable;
        $$('[data-action="fu-cancel"], [data-action="fu-send"], button[type="submit"]', form).forEach((b) => (b.hidden = !editable));
        try {
            const d = await api(`${API}/seguimientos/${f.uuid}`, { method: 'GET' });
            $('[data-fu-to]').textContent = d.para || '—';
            $('[data-fu-from]').textContent = d.remitente;
            $('[data-fu-reply]').textContent = d.responder_a || '—';
            $('[data-fu-when]').textContent = f.estado === 'enviado' ? `Enviado ${fmt(f.enviado_at)}` : fmt(f.programado_para);
            $('[data-fu-warning]').textContent = d.aviso ? `No saldrá: ${d.aviso}` : '';
            $('[data-fu-warning]').hidden = !d.aviso;
            field(form, 'asunto').value = d.asunto;
            field(form, 'cuerpo').value = d.cuerpo;
            status(form, '');
            (editable ? field(form, 'cuerpo') : $('[data-action="fu-close"]')).focus();
        } catch (err) {
            status(form, errMsg(err), 'error');
        }
    }

    function closeFollowup() {
        panel.hidden = true;
        field(form, 'asunto').value = '';
        field(form, 'cuerpo').value = '';
        editing = null;
        if (returnFocus?.isConnected) returnFocus.focus();
        returnFocus = null;
    }

    function replace(updated) {
        const i = S.followups.findIndex((x) => x.uuid === updated.uuid);
        if (i >= 0) S.followups[i] = updated;
        renderPill();
        if (!$('[data-view="followups"]').hidden) render();
    }

    async function cancel(f, btn) {
        if (!window.confirm(`¿No enviar este correo (${tipoName(f.tipo)}) a ${leadName(f)}? No se volverá a programar${f.folio ? ' para esta cotización' : ''}.`)) return false;
        if (btn) btn.disabled = true;
        try {
            const r = await api(`${API}/seguimientos/${f.uuid}/cancelar`, { method: 'POST' });
            replace(r.seguimiento);
            toast('Correo cancelado.');
            return true;
        } catch (err) {
            toast(errMsg(err));
            if (btn) btn.disabled = false;
            return false;
        }
    }

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const problems = F.templateProblems(`${field(form, 'asunto').value} ${field(form, 'cuerpo').value}`).filter((p) => !p.startsWith('Variable'));
        if (problems.length) return status(form, problems.join(' '), 'error');
        try {
            await busy(form, 'Guardando…', async () => {
                const r = await api(`${API}/seguimientos/${editing.uuid}`, { method: 'PUT', body: { asunto: field(form, 'asunto').value, cuerpo: field(form, 'cuerpo').value } });
                replace(r.seguimiento);
            });
            closeFollowup();
            toast('Cambios guardados: el correo saldrá con este texto.');
        } catch (err) {
            status(form, errMsg(err), 'error');
        }
    });
    $('[data-action="fu-cancel"]').addEventListener('click', async () => {
        if (editing && (await cancel(editing))) closeFollowup();
    });
    $('[data-action="fu-send"]').addEventListener('click', async () => {
        if (!editing || !window.confirm(`¿Enviar ahora este correo a ${leadName(editing)}?`)) return;
        try {
            await busy(form, 'Enviando…', async () => {
                await api(`${API}/seguimientos/${editing.uuid}`, { method: 'PUT', body: { asunto: field(form, 'asunto').value, cuerpo: field(form, 'cuerpo').value } });
                const r = await api(`${API}/seguimientos/${editing.uuid}/enviar`, { method: 'POST' });
                replace(r.seguimiento);
            });
            closeFollowup();
            toast('Correo enviado.');
        } catch (err) {
            status(form, errMsg(err), 'error');
        }
    });
    $$('[data-action="fu-close"]').forEach((b) => b.addEventListener('click', closeFollowup));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !panel.hidden) closeFollowup();
    });

    /* ───────── en la ficha ───────── */

    function renderLead(lead, leadForm) {
        const check = $('[data-pause-check]');
        const canal = field(leadForm, 'contacto_canal').value;
        check.hidden = !lead || canal !== 'correo';
        field(leadForm, 'seguimiento_pausado').checked = !!lead?.seguimiento_pausado;
        const list = $('[data-lead-followups]');
        const items = lead ? S.followups.filter((f) => f.prospecto === lead.uuid).slice(0, 6) : [];
        list.replaceChildren(...items.map((f) => el('li', {},
            el('span', { textContent: `${tipoName(f.tipo)}${f.folio ? ` · ${f.folio}` : ''}` }),
            el('span', { className: 'muted small', textContent: ` ${F.ESTADOS[f.estado] ?? f.estado} · ${fmt(f.enviado_at ?? f.programado_para)}` }))));
        list.hidden = !items.length;
    }

    return {
        setState, render, renderLead, backfillGreetings,
        /** Lo que la ficha agrega al guardar: nombre para el saludo y pausa. */
        leadExtras(lead, values, leadForm) {
            const extra = {};
            if (field(leadForm, 'contacto_canal').value === 'correo') {
                extra.saludo = { nombre: String(values.nombre ?? '').trim() || null, institucion: String(values.empresa ?? '').trim() || null };
                if (lead) extra.seguimiento_pausado = field(leadForm, 'seguimiento_pausado').checked;
            }
            return extra;
        },
    };
}
