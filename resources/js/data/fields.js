/** Campos estándar de las bases de datos (los más usados en CRM y bases comerciales). */
export const STANDARD_FIELDS = [
    { key: 'nombre', label: 'Nombre', type: 'text', group: 'Persona' },
    { key: 'apellido', label: 'Apellido', type: 'text', group: 'Persona' },
    { key: 'rut', label: 'RUT', type: 'rut', group: 'Persona' },
    { key: 'cargo', label: 'Cargo', type: 'text', group: 'Persona' },
    { key: 'empresa', label: 'Empresa', type: 'text', group: 'Empresa' },
    { key: 'rubro', label: 'Rubro', type: 'text', group: 'Empresa' },
    { key: 'sitio_web', label: 'Sitio web', type: 'url', group: 'Empresa' },
    { key: 'correo', label: 'Correo', type: 'email', group: 'Contacto' },
    { key: 'telefono', label: 'Teléfono', type: 'tel', group: 'Contacto' },
    { key: 'celular', label: 'Celular / WhatsApp', type: 'tel', group: 'Contacto' },
    { key: 'linkedin', label: 'LinkedIn', type: 'url', group: 'Contacto' },
    { key: 'direccion', label: 'Dirección', type: 'text', group: 'Ubicación' },
    { key: 'comuna', label: 'Comuna / Ciudad', type: 'text', group: 'Ubicación' },
    { key: 'region', label: 'Región', type: 'text', group: 'Ubicación' },
    { key: 'pais', label: 'País', type: 'text', group: 'Ubicación' },
    { key: 'etiquetas', label: 'Etiquetas', type: 'text', group: 'Gestión' },
    { key: 'estado', label: 'Estado', type: 'select', options: ['Prospecto', 'Cliente', 'Inactivo'], group: 'Gestión' },
    { key: 'fecha_consentimiento', label: 'Fecha de consentimiento', type: 'date', group: 'Gestión' },
];
export const COMMENTS_FIELD = { key: 'comentarios', label: 'Comentarios', type: 'textarea', group: 'Gestión' };

export const CUSTOM_TYPES = {
    text: 'Texto', number: 'Número', date: 'Fecha', email: 'Correo', tel: 'Teléfono', url: 'Enlace', select: 'Lista de opciones', bool: 'Sí / No',
};

export const LEGAL_BASES = [
    'Consentimiento del titular',
    'Ejecución de un contrato',
    'Interés legítimo',
    'Obligación legal',
    'Fuente de acceso público',
    'Otra',
];

export const DEFAULT_VISIBLE = ['nombre', 'apellido', 'empresa', 'cargo', 'correo', 'telefono', 'celular', 'comuna', 'estado'];

/** Campos activos de una lista, en orden: estándar visibles + personalizados + comentarios al final. */
export function listFields(meta) {
    const visible = new Set(meta?.campos_estandar ?? DEFAULT_VISIBLE);
    const custom = (meta?.campos ?? []).map((c) => ({ ...c, custom: true }));
    return [...STANDARD_FIELDS.filter((f) => visible.has(f.key)), ...custom, COMMENTS_FIELD];
}

/** Sinónimos para emparejar columnas importadas con campos estándar. */
const SYNONYMS = {
    nombre: ['nombre', 'nombres', 'name', 'first name', 'firstname', 'primer nombre', 'nombre completo', 'full name'],
    apellido: ['apellido', 'apellidos', 'last name', 'lastname', 'surname'],
    rut: ['rut', 'run', 'rut empresa', 'dni', 'documento'],
    cargo: ['cargo', 'puesto', 'job title', 'title', 'position'],
    empresa: ['empresa', 'compañia', 'compañía', 'company', 'organizacion', 'organización', 'razon social', 'razón social', 'colegio', 'institucion', 'institución'],
    rubro: ['rubro', 'industria', 'industry', 'sector'],
    sitio_web: ['sitio web', 'web', 'website', 'pagina web', 'página web', 'url'],
    correo: ['correo', 'email', 'e-mail', 'mail', 'correo electronico', 'correo electrónico'],
    telefono: ['telefono', 'teléfono', 'phone', 'fono', 'tel'],
    celular: ['celular', 'movil', 'móvil', 'mobile', 'whatsapp', 'cel'],
    linkedin: ['linkedin'],
    direccion: ['direccion', 'dirección', 'address', 'domicilio'],
    comuna: ['comuna', 'ciudad', 'city', 'localidad'],
    region: ['region', 'región', 'estado/provincia', 'provincia', 'state'],
    pais: ['pais', 'país', 'country'],
    etiquetas: ['etiquetas', 'tags', 'etiqueta', 'segmento'],
    estado: ['estado', 'status'],
    fecha_consentimiento: ['fecha de consentimiento', 'consentimiento', 'opt-in', 'optin'],
    comentarios: ['comentarios', 'comentario', 'notas', 'nota', 'observaciones', 'notes', 'comments'],
};

const norm = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[_\-.]+/g, ' ').trim();

/** Sugiere a qué campo corresponde un encabezado. Devuelve la key o null. */
export function guessField(header, customFields = []) {
    const h = norm(header);
    if (!h) return null;
    for (const c of customFields) if (norm(c.label) === h) return c.key;
    for (const [key, list] of Object.entries(SYNONYMS)) if (list.some((s) => norm(s) === h)) return key;
    return null;
}

/** Identificador para un campo personalizado nuevo. */
export function newFieldKey(label, existing = []) {
    const base = 'c_' + (norm(label).replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '') || 'campo');
    let key = base.slice(0, 40);
    let i = 2;
    while (existing.includes(key)) key = `${base.slice(0, 36)}_${i++}`;
    return key;
}

export const isEmail = (v) => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(String(v || '').trim());
export const isPhone = (v) => /^\+?[\d\s().-]{6,20}$/.test(String(v || '').trim());
