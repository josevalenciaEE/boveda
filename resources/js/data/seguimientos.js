/**
 * Lógica pura de los seguimientos automáticos al cliente (sin DOM). Se prueba en tests/js/seguimientos.test.mjs.
 * render() replica App\Support\Seguimientos::render para la vista previa de las plantillas.
 */

export const VARIABLES = ['nombre', 'institucion', 'vendedor', 'vendedor_correo', 'empresa', 'folio', 'total', 'vence', 'sitio'];

export const ESTADOS = {
    pendiente: 'Por enviar',
    enviado: 'Enviado',
    omitido: 'Omitido',
    cancelado: 'Cancelado',
    error: 'No se pudo enviar',
};

/** Reemplaza {variables}; lo que va entre [[ ]] se omite si alguna variable de adentro está vacía. */
export function render(text, vars = {}) {
    const value = (k) => String(vars[k] ?? '').trim();
    const out = String(text ?? '').replace(/\[\[([\s\S]*?)\]\]/g, (_, inner) => {
        const names = [...inner.matchAll(/\{(\w+)\}/g)].map((m) => m[1]);
        return names.some((k) => value(k) === '') ? '' : inner;
    });
    return out.replace(/\{(\w+)\}/g, (m, k) => (VARIABLES.includes(k) ? value(k) : m));
}

/** Problemas que el servidor rechazaría: variables desconocidas y corchetes sin cerrar. */
export function templateProblems(text) {
    const s = String(text ?? '');
    const unknown = [...new Set([...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]))].filter((k) => !VARIABLES.includes(k));
    const problems = unknown.map((k) => `Variable desconocida: {${k}}`);
    if ((s.match(/\[\[/g) ?? []).length !== (s.match(/\]\]/g) ?? []).length) problems.push('Hay un [[ sin su ]] (o al revés).');
    return problems;
}

/** Datos de ejemplo para la vista previa de una plantilla. */
export function sampleVars({ vendedor = 'Ana Pérez', empresa = 'Mi Empresa', prefijo = 'COT', now = new Date() } = {}) {
    const vence = new Date(now.getTime() + 20 * 86400000);
    const dd = (n) => String(n).padStart(2, '0');
    return {
        nombre: 'Marta', institucion: 'Colegio Los Andes', vendedor, vendedor_correo: 'ana@empresa.cl', empresa,
        folio: `${prefijo}-${now.getFullYear()}-0001`, total: '$2.500.000', vence: `${dd(vence.getDate())}-${dd(vence.getMonth() + 1)}-${vence.getFullYear()}`, sitio: 'Sitio web',
    };
}

/**
 * Nombre e institución para el saludo, tomados de fichas descifradas: solo prospectos con el correo como canal,
 * que aún no los tienen en el servidor y que esta persona puede editar.
 */
export function greetingsFor(leads, canEdit = () => true) {
    return leads
        .filter((l) => !l.locked && !l.pending && l.contacto_canal === 'correo' && !l.saludo && canEdit(l))
        .map((l) => ({ uuid: l.uuid, nombre: String(l.values?.nombre ?? '').trim() || null, institucion: String(l.values?.empresa ?? '').trim() || null }))
        .filter((g) => g.nombre || g.institucion);
}

/** Cola (por enviar o con error, la más próxima primero) e historial (lo más reciente primero). */
export function splitFollowups(items = []) {
    const queue = items.filter((f) => f.estado === 'pendiente' || f.estado === 'error')
        .sort((a, b) => String(a.programado_para).localeCompare(String(b.programado_para)));
    const history = items.filter((f) => f.estado !== 'pendiente' && f.estado !== 'error')
        .sort((a, b) => String(b.enviado_at ?? b.programado_para).localeCompare(String(a.enviado_at ?? a.programado_para)));
    return { queue, history };
}
