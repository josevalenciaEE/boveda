import * as C from '../crypto/vault-crypto.js';
import { readConfig, status } from '../lib/ui.js';

/*
 * Formulario público del buzón de prospectos (se incrusta con <iframe> en los sitios de la empresa).
 * Los datos se cifran AQUÍ, en el navegador del visitante: llave AES nueva por envío, sellada con RSA-OAEP para
 * cada supervisor de Ventas y para la organización. Al servidor solo llegan el sobre cifrado, el país, el canal
 * elegido con su dato (para poder contactar) y la aceptación. Ni el sitio web ni el servidor leen el resto.
 */

const root = document.getElementById('buzon');
const cfg = readConfig(root);
const form = root.querySelector('[data-form]');
const field = (name) => form.elements.namedItem(name);

export const inboxAad = (uuid) => `inbox:${uuid}`;

/**
 * Altura para el sitio que incrusta el formulario (snippet opcional de buzon:sitios).
 * Se mide el contenido (#buzon), no la página: la página mide al menos lo que mide el iframe, así que
 * informarla haría crecer el iframe sin fin. Solo se avisa cuando la altura cambia de verdad.
 */
let lastHeight = 0;
function reportHeight() {
    const h = Math.ceil(root.getBoundingClientRect().height);
    if (!h || Math.abs(h - lastHeight) < 2) return;
    lastHeight = h;
    try {
        window.parent?.postMessage({ buzonAltura: h }, '*');
    } catch {
        /* sin sitio padre */
    }
}

function setup() {
    const pais = field('pais');
    for (const [code, name] of Object.entries(cfg.paises ?? {})) pais.append(new Option(name, code));
    pais.append(new Option('Otro', 'XX'));
    if (cfg.intereses?.length) {
        const sel = document.createElement('select');
        sel.name = 'interes';
        sel.append(new Option('Elegir…', ''), ...cfg.intereses.map((i) => new Option(i, i)));
        field('interes').replaceWith(sel);
    }
    const link = root.querySelector('[data-policy-link]');
    link.href = cfg.politica_url;
    reportHeight();
    new ResizeObserver(reportHeight).observe(root);
}

const isEmail = (v) => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v);
const isPhone = (v) => /^\+?[\d\s().-]{6,20}$/.test(v);

export function readForm(f) {
    const v = (n) => String(f.elements.namedItem(n)?.value ?? '').trim();
    return {
        nombre: v('nombre'), institucion: v('institucion'), cargo: v('cargo'), pais: v('pais'),
        correo: v('correo'), whatsapp: v('whatsapp'), interes: v('interes'), mensaje: v('mensaje'), canal: v('canal'),
    };
}

export function problem(d, consent) {
    if (!d.nombre) return 'Escribe tu nombre.';
    if (!d.institucion) return 'Escribe tu institución.';
    if (!d.pais) return 'Elige tu país.';
    if (d.correo && !isEmail(d.correo)) return 'Revisa tu correo.';
    if (d.whatsapp && !isPhone(d.whatsapp)) return 'Revisa tu número: solo números, espacios y +.';
    if (d.canal === 'correo' && !d.correo) return 'Escribe tu correo para contactarte por esa vía.';
    if (d.canal !== 'correo' && !d.whatsapp) return 'Escribe tu número para contactarte por WhatsApp o teléfono.';
    if (!consent) return 'Para enviar, acepta la política de privacidad.';
    return null;
}

/** Cifra el envío para cada llave pública (supervisores y organización). */
export async function sealSubmission(d, keys, uuid, pagina) {
    const key = await C.generateSymKey();
    const { pais, canal, ...rest } = d;
    const ciphertext = await C.encryptJson(key, { ...rest, pais, canal, pagina }, inboxAad(uuid));
    const llaves = {};
    for (const k of keys) llaves[k.id] = await C.sealForPublicKey(k.public_key, key);
    return { ciphertext, llaves };
}

form?.addEventListener('submit', async (e) => {
    e.preventDefault();
    const d = readForm(form);
    const err = problem(d, field('consentimiento').checked);
    if (err) {
        status(form, err, 'error');
        reportHeight();
        return;
    }
    const btn = form.querySelector('button[type=submit]');
    btn.disabled = true;
    status(form, 'Enviando…');
    try {
        const uuid = crypto.randomUUID();
        const { ciphertext, llaves } = await sealSubmission(d, cfg.llaves, uuid, document.referrer || '');
        const res = await fetch(cfg.enviar_url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({
                token: cfg.token, website: field('website').value, uuid, ciphertext, llaves,
                pais: d.pais === 'XX' ? null : d.pais, canal: d.canal, dato: d.canal === 'correo' ? d.correo : d.whatsapp, consentimiento: true,
            }),
        });
        if (!res.ok) {
            const body = await res.json().catch(() => ({}));
            throw new Error(body.message || 'No se pudo enviar. Intenta de nuevo en unos minutos.');
        }
        form.hidden = true;
        form.reset();
        const done = root.querySelector('[data-done]');
        done.hidden = false;
        done.focus();
    } catch (error) {
        status(form, error.message, 'error');
        btn.disabled = false;
    }
    reportHeight();
});

if (form && cfg.disponible) setup();
