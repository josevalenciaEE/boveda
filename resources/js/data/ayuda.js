/**
 * Asistente de ayuda: búsqueda en el banco de preguntas y formato de las respuestas (sin DOM).
 * Corre en el navegador sobre las preguntas que el servidor ya filtró por perfil. Se prueba en tests/js/ayuda.test.mjs.
 *
 * La búsqueda no usa IA: normaliza (minúsculas, sin tildes), quita palabras vacías, agrupa sinónimos y formas
 * de un mismo verbo, tolera errores de tipeo y pondera dónde coincide cada palabra (título y variantes pesan más).
 */

const STOP = new Set(`a al algo algun alguna alguno ante antes aqui asi aun bien cada como con cual cuales cuando de del desde
    donde dos el ella ellos en entre era es esa ese eso esta estan este esto estoy fue ha hace hacer hago hay la las le les lo los
    mas me mi mis mucho muy nada ni no nos o otra otro para pero poco por porque puedo puede pueden quiero que quien se segun
    sea ser si sin sobre solo son su sus tambien tengo tiene todo todos tu tus un una uno unos y ya yo debo necesito favor ayuda
    hola gracias saber deseo quisiera podria`.split(/\s+/));

/** Grupos de palabras equivalentes: cualquier forma se cuenta como la primera. */
const GROUPS = [
    ['crear', 'creo', 'cree', 'creando', 'agregar', 'agrego', 'agregue', 'anadir', 'nuevo', 'nueva', 'nuevos', 'nuevas', 'generar', 'armar', 'armo', 'hacer'],
    ['eliminar', 'elimino', 'borrar', 'borro', 'quitar', 'quito', 'sacar', 'saco', 'suprimir', 'remover'],
    ['editar', 'edito', 'modificar', 'modifico', 'corregir', 'actualizar'],
    ['compartir', 'comparto', 'compartido', 'compartidos', 'compartidas', 'compartida'],
    ['clave', 'claves', 'acceso', 'accesos'],
    ['contrasena', 'contrasenas', 'password', 'pass'],
    ['producto', 'productos', 'item', 'items', 'articulo', 'articulos'],
    ['base', 'bases', 'lista', 'listas', 'basededatos', 'planilla'],
    ['registro', 'registros', 'contacto', 'contactos', 'fila', 'filas'],
    ['prospecto', 'prospectos', 'lead', 'leads', 'cliente', 'clientes', 'oportunidad'],
    ['cotizacion', 'cotizaciones', 'presupuesto', 'presupuestos', 'propuesta', 'cotizar', 'cotizo'],
    ['ficha', 'fichas', 'datasheet', 'especificacion'],
    ['usuario', 'usuarios', 'persona', 'personas', 'colaborador', 'colaboradores'],
    ['cuenta', 'cuentas'],
    ['correo', 'correos', 'mail', 'email', 'mails', 'emails'],
    ['enviar', 'envio', 'mandar', 'mando', 'envie', 'enviada'],
    ['importar', 'importo', 'cargar', 'cargo', 'subir', 'subo', 'carga'],
    ['exportar', 'exporto', 'descargar', 'descargo', 'bajar'],
    ['ingresar', 'ingreso', 'entrar', 'entro', 'login', 'iniciar', 'sesion'],
    ['olvide', 'olvido', 'perdi', 'recordar', 'recuperar', 'recupero', 'recuperacion'],
    ['autenticador', 'authenticator', '2fa', 'codigo', 'verificacion', 'factor'],
    ['tarea', 'tareas', 'evento', 'eventos', 'actividad', 'actividades', 'agenda'],
    ['calendario', 'calendarios'],
    ['licitacion', 'licitaciones', 'chilecompra', 'mercadopublico'],
    ['alerta', 'alertas', 'aviso', 'avisos', 'notificacion', 'notificaciones'],
    ['seguimiento', 'seguimientos'],
    ['asignar', 'asigno', 'reasignar', 'reasigno', 'derivar', 'traspasar'],
    ['administrador', 'admin', 'administradores'],
    ['vendedor', 'vendedores', 'ejecutivo', 'ejecutivos'],
    ['catalogo', 'catalogos'],
    ['modulo', 'modulos', 'seccion', 'secciones'],
    ['ver', 'veo', 'mirar', 'revisar', 'reviso', 'aparece', 'encuentro', 'encontrar'],
    ['baja', 'desuscribir', 'desuscribirse'],
    ['oscuro', 'noche', 'dark'],
];
const CANON = new Map();
for (const g of GROUPS) for (const w of g) CANON.set(w, g[0]);

export function normalize(s) {
    return String(s ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/base de datos/g, 'basededatos').replace(/mercado publico/g, 'mercadopublico')
        .replace(/[^a-z0-9ñ]+/g, ' ').trim();
}

/** Raíz sencilla: plural y forma canónica de su grupo. */
export function stem(w) {
    if (CANON.has(w)) return CANON.get(w);
    let s = w;
    if (s.length > 4 && s.endsWith('es') && !CANON.has(s.slice(0, -1))) s = s.slice(0, -2);
    else if (s.length > 3 && s.endsWith('s')) s = s.slice(0, -1);
    return CANON.get(s) ?? s;
}

export function tokens(text) {
    return normalize(text).split(' ').filter((w) => w && w.length > 1 && !STOP.has(w)).map(stem);
}

function lev(a, b, max) {
    if (Math.abs(a.length - b.length) > max) return max + 1;
    let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
    for (let i = 1; i <= a.length; i++) {
        const cur = [i];
        let best = i;
        for (let j = 1; j <= b.length; j++) {
            cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
            best = Math.min(best, cur[j]);
        }
        if (best > max) return max + 1;
        prev = cur;
    }
    return prev[b.length];
}

/** Parecido entre dos palabras ya normalizadas: 1 igual, 0,85 misma raíz, 0,7 error de tipeo. */
export function similar(a, b) {
    if (a === b) return 1;
    const min = Math.min(a.length, b.length);
    if (min >= 4) {
        let p = 0;
        while (p < min && a[p] === b[p]) p++;
        if (p >= Math.max(5, min - 2)) return 0.85;
    }
    if (min >= 5 && lev(a, b, min >= 8 ? 2 : 1) <= (min >= 8 ? 2 : 1)) return 0.7;
    return 0;
}

const FIELDS = [['titulo', 3], ['variantes', 3], ['categoria', 1.2], ['respuesta', 0.6]];

/** Prepara el índice una vez (al abrir el asistente). */
export function buildIndex(articles) {
    const docs = articles.map((a) => ({
        a,
        // pares de palabras seguidas en título y variantes (premian que la frase coincida, no solo las palabras)
        pares: new Set([a.titulo, ...(a.variantes ?? [])].flatMap((t) => { const k = tokens(t); return k.slice(1).map((w, i) => `${k[i]} ${w}`); })),
        f: {
            titulo: new Set(tokens(a.titulo)),
            variantes: new Set(tokens((a.variantes ?? []).join(' '))),
            categoria: new Set(tokens(a.categoria)),
            respuesta: new Set(tokens(String(a.respuesta ?? '').replace(/\]\([^)]*\)/g, ']'))),
        },
    }));
    const df = new Map();
    for (const d of docs) {
        const all = new Set([...d.f.titulo, ...d.f.variantes, ...d.f.categoria, ...d.f.respuesta]);
        d.all = all;
        for (const w of all) df.set(w, (df.get(w) ?? 0) + 1);
    }
    return { docs, df, vocab: [...df.keys()], n: docs.length };
}

/**
 * Busca la pregunta que mejor responde. Devuelve { mejor, relacionadas, puntaje } o mejor = null si nada alcanza.
 * puntaje: cuánto de lo escrito quedó cubierto (0 a 1), ponderado por lo poco comunes que son las palabras.
 */
export function search(index, query, { umbral = 0.42, max = 3 } = {}) {
    const q = [...new Set(tokens(query))];
    if (!q.length || !index.n) return { mejor: null, relacionadas: [], puntaje: 0, palabras: q };
    const idf = (w) => Math.log(1 + index.n / (index.df.get(w) ?? 0.5));
    // palabras desconocidas: se buscan parecidas en el vocabulario (errores de tipeo)
    const expand = new Map(q.map((w) => [w, index.df.has(w) ? [[w, 1]] : index.vocab.map((v) => [v, similar(w, v)]).filter(([, s]) => s > 0).sort((x, y) => y[1] - x[1]).slice(0, 3)]));
    const weightOf = (w) => (expand.get(w).length ? Math.max(...expand.get(w).map(([v]) => idf(v))) : Math.log(1 + index.n) * 0.5);
    const total = q.reduce((s, w) => s + weightOf(w), 0);
    // una palabra cuenta como coincidencia fuerte si aparece en título o variantes (peso completo)
    const idfMin = (w) => weightOf(w);

    const scored = index.docs.map((d) => {
        let got = 0;
        let strong = false;
        let fuerte = 0;
        for (const w of q) {
            let best = 0;
            for (const [v, sim0] of expand.get(w)) {
                for (const [field, weight] of FIELDS) {
                    const set = d.f[field];
                    let sim = set.has(v) ? sim0 : 0;
                    if (!sim && v.length >= 4) for (const t of set) { const s = similar(v, t) * sim0; if (s > sim) sim = s; if (sim >= 0.85) break; }
                    if (sim) {
                        const val = sim * (weight / 3) * idf(v);
                        if (val > best) best = val;
                        if (weight >= 3 && sim >= 0.7) strong = true;
                    }
                }
            }
            got += Math.min(best, weightOf(w));
            if (best >= idfMin(w) * 0.7) fuerte++;
        }
        const qt = tokens(query);
        const pares = qt.slice(1).filter((w, i) => d.pares.has(`${qt[i]} ${w}`)).length;
        return { a: d.a, s: total ? got / total : 0, strong, fuerte, pares };
    }).filter((x) => x.s > 0).map((x) => ({ ...x, r: x.s + 0.04 * x.fuerte + 0.08 * x.pares }))
        .sort((x, y) => y.r - x.r || (y.a.consultas ?? 0) - (x.a.consultas ?? 0));

    const top = scored[0];
    const ok = top && top.strong && top.s >= umbral;
    const rel = scored.slice(ok ? 1 : 0).filter((x) => x.s >= umbral * 0.6).slice(0, max).map((x) => x.a);
    return { mejor: ok ? top.a : null, relacionadas: rel, puntaje: top?.s ?? 0, palabras: q };
}

/** Saludos y agradecimientos: respuesta amable sin buscar. */
export function smallTalk(text) {
    const t = normalize(text);
    if (/^(hola|buenas|buenos dias|buenas tardes|buenas noches|hey|holi)( .*)?$/.test(t) && t.split(' ').length <= 4) return 'saludo';
    if (/^(gracias|muchas gracias|ok gracias|genial|perfecto|listo)( .*)?$/.test(t) && t.split(' ').length <= 4) return 'gracias';
    return null;
}

/** Preguntas sugeridas para la página actual: primero las de su categoría, luego las más consultadas. */
export function suggestionsFor(articles, path, categorias = {}, max = 4) {
    const cats = Object.entries(categorias).filter(([, rutas]) => rutas.some((r) => r && path.startsWith(r.split('#')[0]) && (!r.includes('#') || path.endsWith(r.slice(r.indexOf('#')))))).map(([c]) => c);
    const inCat = articles.filter((a) => cats.includes(a.categoria));
    const rest = articles.filter((a) => !cats.includes(a.categoria)).sort((x, y) => (y.consultas ?? 0) - (x.consultas ?? 0));
    return [...inCat, ...rest].slice(0, max);
}

/* ───────── formato de las respuestas ───────── */

/** Enlaces permitidos: rutas internas (/…, #…) o https. */
export function safeHref(url) {
    const u = String(url ?? '').trim();
    return /^\/(?!\/)/.test(u) || /^#/.test(u) || /^https:\/\/[^\s]+$/i.test(u) ? u : null;
}

/** Texto en línea → partes: { t: 'text'|'b'|'code'|'a', v, href }. */
export function inline(text) {
    const out = [];
    const re = /\*\*(.+?)\*\*|`([^`]+)`|\[([^\]]+)\]\(([^)\s]+)\)/g;
    let last = 0;
    let m;
    const s = String(text ?? '');
    while ((m = re.exec(s))) {
        if (m.index > last) out.push({ t: 'text', v: s.slice(last, m.index) });
        if (m[1] !== undefined) out.push({ t: 'b', v: m[1] });
        else if (m[2] !== undefined) out.push({ t: 'code', v: m[2] });
        else {
            const href = safeHref(m[4]);
            out.push(href ? { t: 'a', v: m[3], href } : { t: 'text', v: m[3] });
        }
        last = re.lastIndex;
    }
    if (last < s.length) out.push({ t: 'text', v: s.slice(last) });
    return out;
}

/** Respuesta → bloques: { t: 'p', parts } | { t: 'ol'|'ul', items: [parts] }. */
export function parseAnswer(text) {
    const blocks = [];
    let list = null;
    for (const raw of String(text ?? '').replace(/\r/g, '').split('\n')) {
        const line = raw.trim();
        const ol = line.match(/^\d+[.)]\s+(.*)$/);
        const ul = line.match(/^[-•*]\s+(.*)$/);
        if (ol || ul) {
            const t = ol ? 'ol' : 'ul';
            if (!list || list.t !== t) blocks.push((list = { t, items: [] }));
            list.items.push(inline((ol ?? ul)[1]));
        } else if (!line) {
            list = null;
        } else {
            list = null;
            const prev = blocks[blocks.length - 1];
            if (prev?.t === 'p' && raw === line && prev.open) prev.parts.push({ t: 'text', v: ' ' }, ...inline(line));
            else blocks.push({ t: 'p', parts: inline(line), open: true });
        }
    }
    for (const b of blocks) delete b.open;
    return blocks;
}

/** Texto plano de una respuesta (para buscar o para lectores de pantalla). */
export function plain(text) {
    return parseAnswer(text).map((b) => (b.t === 'p' ? b.parts.map((p) => p.v).join('') : b.items.map((i) => i.map((p) => p.v).join('')).join('. '))).join('\n');
}
