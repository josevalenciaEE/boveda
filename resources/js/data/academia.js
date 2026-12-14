/**
 * Integración con la Academia Efecto Educativo (ver AcademiaController.php y config/academia.php).
 *
 * Los cambios llegan al servidor y se cifran al recibirlos para la responsable. Aquí, en su navegador:
 *   1. se descifran (llave AES sellada con su llave pública),
 *   2. se crean las bases «Academia · …» la primera vez (ficha con origen, finalidad y base de licitud),
 *   3. cada cambio se guarda como registro: uuid estable por lista y clave de la Academia (crear o actualizar),
 *      conservando lo que el equipo agregó en la Bóveda (comentarios, etiquetas, campos propios),
 *   4. las eliminaciones borran el registro,
 *   5. se avisa al servidor, que borra las entradas incorporadas.
 * Sin dependencias del DOM: recibe api, cifrado y estado por parámetro (así se prueba en Node).
 */

const DESCRIPCION = 'Se actualiza sola desde la Academia Efecto Educativo cada vez que la responsable de la integración abre Bases de datos. '
    + 'Los campos que vienen de la Academia se reemplazan en cada actualización; los comentarios, etiquetas y campos propios agregados aquí se conservan.';
const ORIGEN = 'Academia Efecto Educativo (efectoeducativoacademia.com), sincronización automática';

const usuario = { key: 'c_usuario', label: 'Usuario en la Academia', type: 'text', options: [] };
const num = (key, label) => ({ key, label, type: 'number', options: [] });
const fecha = (key, label) => ({ key, label, type: 'date', options: [] });
const texto = (key, label) => ({ key, label, type: 'text', options: [] });
const opciones = (key, label, options) => ({ key, label, type: 'select', options });
const enlace = (key, label) => ({ key, label, type: 'url', options: [] });

/** Bases que crea la integración. La clave `academia` en la ficha identifica cada una. */
export const BASES = {
    docentes: {
        nombre: 'Academia · Docentes',
        finalidad: 'Registro de las cuentas de la Academia (datos de contacto, fecha de registro, avance, certificados y logros) para el seguimiento de la formación y la relación con los colegios.',
        campos_estandar: ['nombre', 'correo', 'telefono', 'empresa', 'cargo'],
        campos: [usuario, opciones('c_estado_cuenta', 'Estado de la cuenta', ['Activa', 'Desactivada']), fecha('c_fecha_registro', 'Fecha de registro'),
            fecha('c_ultimo_acceso', 'Último acceso'), texto('c_nivel', 'Nivel de trayectoria'), num('c_cursos_asignados', 'Cursos asignados'),
            num('c_cursos_terminados', 'Cursos terminados'), num('c_horas', 'Horas de formación'), num('c_certificados', 'Certificados'),
            num('c_insignias', 'Insignias'), num('c_practicas', 'Prácticas «Lo probé en mi clase»')],
    },
    cursos: {
        nombre: 'Academia · Cursos',
        finalidad: 'Avance de cada docente en cada curso de la Academia: estado, porcentaje, fechas y certificado.',
        campos_estandar: ['nombre', 'correo', 'empresa'],
        campos: [usuario, texto('c_curso', 'Curso'), opciones('c_estado_curso', 'Estado del curso', ['No iniciado', 'En curso', 'Terminado']),
            num('c_avance', 'Avance (%)'), fecha('c_inicio', 'Inicio'), fecha('c_termino', 'Término'), num('c_horas', 'Horas en el curso'),
            texto('c_certificado', 'Código del certificado'), enlace('c_verificacion', 'Verificación')],
    },
    logros: {
        nombre: 'Academia · Logros y certificados',
        finalidad: 'Certificados, insignias y niveles obtenidos en la Academia, con su código y enlace de verificación.',
        campos_estandar: ['nombre', 'correo', 'empresa'],
        campos: [usuario, opciones('c_tipo_logro', 'Tipo', ['Certificado', 'Insignia', 'Nivel']), texto('c_logro', 'Logro'), fecha('c_fecha', 'Fecha'),
            texto('c_codigo', 'Código'), opciones('c_estado_logro', 'Estado', ['Vigente', 'Revocado']), enlace('c_verificacion', 'Verificación')],
    },
    colegios: {
        nombre: 'Academia · Colegios',
        finalidad: 'Resumen por establecimiento de la participación en la Academia (cuentas, actividad, cursos terminados, metas).',
        campos_estandar: ['empresa', 'comuna', 'region'],
        campos: [num('c_cuentas', 'Cuentas activas'), num('c_activas_30', 'Docentes activos (30 días)'), num('c_cursos_terminados', 'Cursos terminados'),
            num('c_certificados', 'Certificados'), num('c_metas_cumplidas', 'Metas cumplidas'), texto('c_delegados', 'Delegados')],
    },
};

/** Ficha de una base nueva (los textos legales se pueden ajustar después en «Editar ficha»). */
export function fichaNueva(tipo) {
    const b = BASES[tipo];
    return {
        nombre: b.nombre,
        descripcion: DESCRIPCION,
        origen: ORIGEN,
        finalidad: b.finalidad,
        base_licitud: 'Ejecución de un contrato',
        conservar_hasta: '',
        campos_estandar: [...b.campos_estandar],
        campos: b.campos.map((c) => ({ ...c, options: [...c.options] })),
        campos_ocultos: [],
        academia: tipo,
    };
}

/** Agrega a una ficha existente los campos que la Academia envía y falten (no quita nada). */
export function completarFicha(meta, tipo) {
    const b = BASES[tipo];
    const out = { ...meta, campos_estandar: [...(meta.campos_estandar ?? [])], campos: [...(meta.campos ?? [])] };
    let cambio = false;
    for (const k of b.campos_estandar) if (!out.campos_estandar.includes(k)) { out.campos_estandar.push(k); cambio = true; }
    for (const c of b.campos) if (!out.campos.some((x) => x.key === c.key)) { out.campos.push({ ...c, options: [...c.options] }); cambio = true; }
    return cambio ? out : null;
}

/** Campos que la Academia escribe en cada tipo (lo demás del registro se conserva). */
export const camposAcademia = (tipo) => [...BASES[tipo].campos_estandar, ...BASES[tipo].campos.map((c) => c.key)];

/** uuid estable para (lista, clave): el mismo registro se actualiza en cada envío. */
export async function uuidRegistro(listUuid, clave) {
    const h = new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(`academia:${listUuid}:${clave}`)));
    h[6] = (h[6] & 0x0f) | 0x50; // versión 5 (derivado de un nombre)
    h[8] = (h[8] & 0x3f) | 0x80; // variante RFC 4122
    const x = [...h.slice(0, 16)].map((b) => b.toString(16).padStart(2, '0')).join('');
    return `${x.slice(0, 8)}-${x.slice(8, 12)}-${x.slice(12, 16)}-${x.slice(16, 20)}-${x.slice(20, 32)}`;
}

/** Une los valores nuevos con el registro anterior: la Academia manda en sus campos; el resto se conserva. */
export function unirValores(anterior, valores, tipo) {
    const propios = new Set(camposAcademia(tipo));
    const out = {};
    for (const [k, v] of Object.entries(anterior ?? {})) if (!propios.has(k)) out[k] = v;
    for (const [k, v] of Object.entries(valores ?? {})) if (propios.has(k) && v !== '' && v !== null && v !== undefined) out[k] = String(v);
    return out;
}

/**
 * Incorpora los cambios pendientes. deps:
 *   api(url, {method, body}), C (vault-crypto), L (lists-crypto), S { vaultKey, privateKey, lists },
 *   cfg { academia: { pendientes_url, procesados_url }, batch }, recargarListas(): Promise, avance(texto)
 * Devuelve { incorporados, creados, actualizados, eliminados, fallidos, sinLlave, basesNuevas }.
 */
export async function incorporarAcademia(deps) {
    const { api, C, L, S, cfg, recargarListas, avance = () => {} } = deps;
    const r = { incorporados: 0, creados: 0, actualizados: 0, eliminados: 0, fallidos: 0, sinLlave: 0, basesNuevas: 0 };
    const llaves = new Map();
    for (let vuelta = 0; vuelta < 30; vuelta++) {
        const res = await api(cfg.academia.pendientes_url, { method: 'GET' });
        r.sinLlave = res.sin_llave ?? 0;
        if (!res.items?.length) break;
        const antes = { creados: r.creados, actualizados: r.actualizados, eliminados: r.eliminados };
        avance(`Incorporando ${res.total.toLocaleString('es-CL')} cambios de la Academia…`);

        // 1) descifrar
        const porTipo = new Map();
        const listos = [];
        for (const e of res.items) {
            try {
                if (!llaves.has(e.llave)) llaves.set(e.llave, await C.openSealed(S.privateKey, e.llave));
                const d = await C.decryptJson(llaves.get(e.llave), e.ciphertext, `academia:${e.uuid}`);
                if (!BASES[d.tipo] || d.tipo !== e.tipo) throw new Error('tipo');
                if (!porTipo.has(d.tipo)) porTipo.set(d.tipo, []);
                porTipo.get(d.tipo).push({ entrada: e.uuid, ...d });
            } catch {
                r.fallidos++;
            }
        }

        // 2) por cada tipo: base, registros y eliminaciones
        for (const [tipo, cambios] of porTipo) {
            let lista = S.lists.find((l) => !l.error && l.permission === 'owner' && l.meta?.academia === tipo);
            if (!lista) {
                const uuid = crypto.randomUUID();
                const { payload } = await L.createList(S.vaultKey, uuid, fichaNueva(tipo));
                await api('/api/listas', { body: payload });
                await recargarListas();
                lista = S.lists.find((l) => l.uuid === uuid);
                r.basesNuevas++;
            } else {
                const completa = completarFicha(lista.meta, tipo);
                if (completa) {
                    const meta_ciphertext = await L.encryptMeta(lista.key, lista.uuid, completa);
                    const u = await api(`/api/listas/${lista.uuid}`, { method: 'PUT', body: { meta_ciphertext, revision: lista.revision } });
                    Object.assign(lista, { meta: completa, revision: u.revision });
                }
            }

            // registros anteriores (para conservar comentarios y campos propios)
            const ids = new Map();
            for (const c of cambios) ids.set(c.clave, await uuidRegistro(lista.uuid, c.clave));
            const previos = new Map();
            if (cambios.some((c) => !c.eliminado)) {
                const todos = await api(`/api/listas/${lista.uuid}/registros`, { method: 'GET' });
                const buscados = new Set(ids.values());
                for (const rec of todos.records ?? []) {
                    if (!buscados.has(rec.uuid)) continue;
                    try {
                        previos.set(rec.uuid, await L.decryptRecord(lista.key, lista.uuid, rec.uuid, rec.ciphertext));
                    } catch {
                        previos.set(rec.uuid, {});
                    }
                }
            }

            const guardar = [];
            const borrar = [];
            const hechos = [];
            for (const c of cambios) {
                const uuid = ids.get(c.clave);
                if (c.eliminado) {
                    borrar.push(uuid);
                } else {
                    const values = unirValores(previos.get(uuid), c.valores, tipo);
                    guardar.push({ uuid, ciphertext: await L.encryptRecord(lista.key, lista.uuid, uuid, values) });
                }
                hechos.push(c.entrada);
            }
            for (let i = 0; i < guardar.length; i += cfg.batch ?? 500) {
                const u = await api(`/api/listas/${lista.uuid}/registros`, { body: { records: guardar.slice(i, i + (cfg.batch ?? 500)), origen: 'academia' } });
                r.creados += u.created ?? 0;
                r.actualizados += u.updated ?? 0;
            }
            for (let i = 0; i < borrar.length; i += 1000) {
                const u = await api(`/api/listas/${lista.uuid}/registros/eliminar`, { body: { uuids: borrar.slice(i, i + 1000) } });
                r.eliminados += u.deleted ?? 0;
            }
            listos.push(...hechos);
        }

        // 3) borrar del servidor lo incorporado
        for (let i = 0; i < listos.length; i += 1000) {
            // los totales de esta vuelta van una sola vez (en el primer lote), para que Auditoría no los sume dos veces
            const totales = i === 0 ? { creados: r.creados - antes.creados, actualizados: r.actualizados - antes.actualizados, eliminados: r.eliminados - antes.eliminados } : {};
            await api(cfg.academia.procesados_url, { body: { uuids: listos.slice(i, i + 1000), ...totales } });
        }
        r.incorporados += listos.length;
        if (!listos.length || res.items.length < 1000) break;
    }
    return r;
}

/** Texto del aviso al terminar. */
export function resumenAcademia(r) {
    const n = (x, uno, varios) => `${x.toLocaleString('es-CL')} ${x === 1 ? uno : varios}`;
    const partes = [];
    if (r.incorporados) {
        partes.push(`Academia: ${n(r.incorporados, 'cambio incorporado', 'cambios incorporados')} (${n(r.creados, 'registro nuevo', 'registros nuevos')}, ${n(r.actualizados, 'actualizado', 'actualizados')}, ${n(r.eliminados, 'eliminado', 'eliminados')}).`);
    }
    if (r.basesNuevas) partes.push(`Se ${r.basesNuevas === 1 ? 'creó 1 base' : `crearon ${r.basesNuevas} bases`} «Academia · …».`);
    if (r.fallidos) partes.push(`${n(r.fallidos, 'cambio no se pudo', 'cambios no se pudieron')} descifrar y sigue${r.fallidos === 1 ? '' : 'n'} pendiente${r.fallidos === 1 ? '' : 's'}.`);
    if (r.sinLlave) partes.push(`${n(r.sinLlave, 'cambio está cifrado', 'cambios están cifrados')} para otra responsable: pide en el Gestor de la Academia «Reenviar todo».`);
    return partes.join(' ');
}
