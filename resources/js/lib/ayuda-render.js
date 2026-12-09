import { parseAnswer } from '../data/ayuda.js';

/**
 * Convierte una respuesta del asistente (pasos, viñetas, **negrita**, [enlace](/ruta)) en nodos del DOM, sin innerHTML.
 * Los enlaces internos abren en la misma pestaña; los externos (https) en otra.
 */
export function renderAnswer(text, doc = document) {
    const frag = doc.createDocumentFragment();
    const parts = (list, parent) => {
        for (const p of list) {
            if (p.t === 'b') parent.append(Object.assign(doc.createElement('strong'), { textContent: p.v }));
            else if (p.t === 'code') parent.append(Object.assign(doc.createElement('code'), { textContent: p.v }));
            else if (p.t === 'a') {
                const a = Object.assign(doc.createElement('a'), { href: p.href, textContent: p.v });
                if (/^https:/i.test(p.href)) Object.assign(a, { target: '_blank', rel: 'noopener noreferrer' });
                parent.append(a);
            } else parent.append(doc.createTextNode(p.v));
        }
    };
    for (const b of parseAnswer(text)) {
        if (b.t === 'p') {
            const p = doc.createElement('p');
            parts(b.parts, p);
            frag.append(p);
        } else {
            const l = doc.createElement(b.t);
            for (const it of b.items) {
                const li = doc.createElement('li');
                parts(it, li);
                l.append(li);
            }
            frag.append(l);
        }
    }
    return frag;
}
