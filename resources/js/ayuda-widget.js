import * as H from './data/ayuda.js';
import { api } from './lib/http.js';
import { renderAnswer } from './lib/ayuda-render.js';

/*
 * Asistente de ayuda (botón "Ayuda" de la barra superior, en todas las páginas). Pide al servidor las preguntas de
 * su perfil, busca en este navegador y muestra la respuesta con pasos y enlaces. La conversación no se guarda.
 */
const panel = document.querySelector('[data-ayuda]');
const openBtn = document.querySelector('[data-ayuda-open]');
const log = panel.querySelector('[data-ayuda-log]');
const form = panel.querySelector('[data-ayuda-form]');
const input = form.elements.namedItem('q');
let data = null;
let index = null;
let loading = null;
let returnFocus = null;

const el = (tag, props = {}, ...children) => {
    const n = Object.assign(document.createElement(tag), props);
    for (const c of children) if (c !== null && c !== undefined && c !== false) n.append(c);
    return n;
};
const here = () => location.pathname + location.hash;
const send = (body) => api('/api/ayuda/consulta', { body }).catch(() => {});

async function ensureData() {
    if (data) return data;
    loading ??= api('/api/ayuda', { method: 'GET' }).then((d) => {
        data = d;
        index = H.buildIndex(d.articulos);
        return d;
    }).finally(() => (loading = null));
    return loading;
}

function scroll() {
    log.scrollTop = log.scrollHeight;
}

function say(who, ...children) {
    const m = el('div', { className: `ayuda-msg ${who}` }, ...children);
    log.append(m);
    scroll();
    return m;
}

function chips(articles, label) {
    if (!articles.length) return null;
    return el('div', { className: 'ayuda-chips' }, label ? el('p', { className: 'muted small', textContent: label }) : null,
        ...articles.map((a) => el('button', { type: 'button', className: 'chip', textContent: a.titulo, onclick: () => showArticle(a, true) })));
}

function feedback(a) {
    const box = el('div', { className: 'ayuda-vote' }, el('span', { className: 'muted small', textContent: '¿Te sirvió?' }));
    const vote = (util) => {
        api(`/api/ayuda/${a.id}/voto`, { body: { util } }).catch(() => {});
        box.replaceChildren(el('span', { className: 'muted small', textContent: util ? 'Gracias.' : 'Gracias. Lo revisaremos para mejorar esta respuesta.' }));
        if (!util) send({ texto: `[No sirvió] ${a.titulo}`, pagina: here() });
    };
    box.append(
        el('button', { type: 'button', className: 'icon-btn', title: 'Sí, me sirvió', onclick: () => vote(true) }, el('span', { textContent: '👍', ariaHidden: 'true' }), el('span', { className: 'sr', textContent: 'Sí, me sirvió' })),
        el('button', { type: 'button', className: 'icon-btn', title: 'No me sirvió', onclick: () => vote(false) }, el('span', { textContent: '👎', ariaHidden: 'true' }), el('span', { className: 'sr', textContent: 'No me sirvió' })),
    );
    return box;
}

function showArticle(a, asked = false, related = []) {
    if (asked) say('user', el('p', { textContent: a.titulo }));
    say('bot', el('p', { className: 'ayuda-title', textContent: a.titulo }), el('div', { className: 'ayuda-answer' }, renderAnswer(a.respuesta)),
        feedback(a), chips(related, 'También puede servirte:'));
    send({ articulo: a.id });
}

function showTopics() {
    const byCat = new Map();
    for (const a of data.articulos) {
        if (!byCat.has(a.categoria)) byCat.set(a.categoria, []);
        byCat.get(a.categoria).push(a);
    }
    const order = Object.keys(data.categorias);
    const cats = [...byCat.keys()].sort((x, y) => (order.indexOf(x) + 1 || 99) - (order.indexOf(y) + 1 || 99));
    say('bot', el('p', { textContent: 'Estos son los temas que tengo para ti:' }),
        el('div', { className: 'ayuda-topics' }, ...cats.map((c) => el('details', {},
            el('summary', { textContent: `${c} (${byCat.get(c).length})` }),
            chips(byCat.get(c))))));
}

function welcome() {
    const sug = H.suggestionsFor(data.articulos, here(), data.categorias, 4);
    say('bot', el('p', { textContent: `Hola${data.nombre ? ` ${data.nombre}` : ''}, soy el asistente de la bóveda. Escribe tu duda con tus palabras, por ejemplo "cómo comparto una clave".` }),
        chips(sug, 'Preguntas frecuentes en esta sección:'),
        el('button', { type: 'button', className: 'btn small secondary', textContent: 'Ver todos los temas', onclick: showTopics }));
}

async function open() {
    returnFocus = document.activeElement;
    panel.hidden = false;
    openBtn?.setAttribute('aria-expanded', 'true');
    document.body.classList.add('ayuda-open');
    input.focus();
    if (!data) {
        const wait = say('bot', el('p', { className: 'muted', textContent: 'Cargando…' }));
        try {
            await ensureData();
            wait.remove();
            welcome();
        } catch (err) {
            wait.replaceChildren(el('p', { textContent: `No pude cargar la ayuda: ${err.message}` }));
        }
    }
}

function close() {
    panel.hidden = true;
    openBtn?.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('ayuda-open');
    if (returnFocus?.isConnected) returnFocus.focus();
}

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const q = input.value.trim();
    if (!q) return;
    input.value = '';
    say('user', el('p', { textContent: q }));
    try {
        await ensureData();
    } catch (err) {
        return say('bot', el('p', { textContent: `No pude cargar la ayuda: ${err.message}` }));
    }
    const talk = H.smallTalk(q);
    if (talk) return say('bot', el('p', { textContent: talk === 'saludo' ? '¡Hola! ¿En qué te ayudo? Escribe tu duda o revisa los temas.' : '¡De nada! Si tienes otra duda, aquí estoy.' }));
    const r = H.search(index, q);
    if (r.mejor) return showArticle(r.mejor, false, r.relacionadas);
    send({ texto: q, pagina: here() });
    say('bot', el('p', { textContent: 'No encontré una respuesta exacta para eso. Dejé tu pregunta registrada (sin tu nombre) para que el administrador agregue la respuesta.' }),
        chips(r.relacionadas, '¿Quizás buscabas alguna de estas?'),
        el('button', { type: 'button', className: 'btn small secondary', textContent: 'Ver todos los temas', onclick: showTopics }));
});

openBtn?.addEventListener('click', () => (panel.hidden ? open() : close()));
panel.querySelector('[data-ayuda-close]').addEventListener('click', close);
panel.querySelector('[data-ayuda-temas]').addEventListener('click', async () => {
    try {
        await ensureData();
        showTopics();
    } catch { /* el mensaje de carga ya lo indica */ }
});
// los enlaces internos llevan a la pantalla; en pantallas angostas el panel se cierra para verla
log.addEventListener('click', (e) => {
    const a = e.target.closest('a[href^="/"], a[href^="#"]');
    if (a && window.matchMedia('(max-width: 860px)').matches) close();
});
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && !panel.hidden && panel.contains(document.activeElement)) close();
});

export { open, close };
