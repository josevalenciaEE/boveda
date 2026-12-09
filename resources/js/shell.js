/* Comportamiento común: tema, tamaño de letra y menú lateral. */
import { clearVaultKey } from './lib/session-keys.js';

const html = document.documentElement;
const FONT_LABELS = ['100%', '112%', '125%', '140%'];

function store(key, value) {
    try {
        if (value === null) localStorage.removeItem(key);
        else localStorage.setItem(key, value);
    } catch {
        /* navegador sin almacenamiento: el cambio dura hasta recargar */
    }
}

function applyTheme(theme) {
    if (theme === 'light' || theme === 'dark') html.setAttribute('data-theme', theme);
    else html.removeAttribute('data-theme');
    document.querySelectorAll('[data-theme-set]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.themeSet === (theme || 'system'))));
}

function applyFont(level) {
    const n = Math.max(0, Math.min(3, Number(level) || 0));
    if (n === 0) html.removeAttribute('data-font');
    else html.setAttribute('data-font', String(n));
    document.querySelectorAll('[data-font-label]').forEach((o) => (o.textContent = FONT_LABELS[n]));
    document.querySelectorAll('[data-font-step="-1"]').forEach((b) => (b.disabled = n === 0));
    document.querySelectorAll('[data-font-step="1"]').forEach((b) => (b.disabled = n === 3));
    return n;
}

applyTheme(html.getAttribute('data-theme'));
let font = applyFont(html.getAttribute('data-font'));

document.addEventListener('click', (e) => {
    const t = e.target.closest('[data-theme-set]');
    if (t) {
        const theme = t.dataset.themeSet;
        applyTheme(theme);
        store('bv.tema', theme === 'system' ? null : theme);
        return;
    }
    const f = e.target.closest('[data-font-step]');
    if (f) {
        font = applyFont(font + Number(f.dataset.fontStep));
        store('bv.letra', font === 0 ? null : String(font));
    }
});

// Menú lateral: en escritorio se colapsa a íconos; en móvil se abre como cajón
const sidebar = document.querySelector('[data-sidebar]');
const scrim = document.querySelector('[data-scrim]');
const menuBtn = document.querySelector('[data-menu]');
const menuLabel = document.querySelector('[data-menu-label]');
const mobile = window.matchMedia('(max-width: 860px)');

function syncMenuButton() {
    if (!menuBtn) return;
    const label = mobile.matches
        ? (sidebar.classList.contains('open') ? 'Cerrar menú' : 'Abrir menú')
        : (html.getAttribute('data-sidebar') === 'collapsed' ? 'Mostrar menú lateral' : 'Ocultar menú lateral');
    const expanded = mobile.matches ? sidebar.classList.contains('open') : html.getAttribute('data-sidebar') !== 'collapsed';
    menuBtn.title = label;
    menuBtn.setAttribute('aria-expanded', String(expanded));
    if (menuLabel) menuLabel.textContent = label;
}

function setDrawer(open) {
    if (!sidebar) return;
    sidebar.classList.toggle('open', open);
    scrim.hidden = !open;
    document.body.classList.toggle('menu-open', open);
    syncMenuButton();
    if (open) sidebar.querySelector('[data-menu-close]')?.focus();
    else if (mobile.matches) menuBtn?.focus();
}

function setCollapsed(collapsed) {
    if (collapsed) html.setAttribute('data-sidebar', 'collapsed');
    else html.removeAttribute('data-sidebar');
    store('bv.menu', collapsed ? 'colapsado' : null);
    syncMenuButton();
}

menuBtn?.addEventListener('click', () => {
    if (mobile.matches) setDrawer(!sidebar.classList.contains('open'));
    else setCollapsed(html.getAttribute('data-sidebar') !== 'collapsed');
});
document.querySelector('[data-menu-close]')?.addEventListener('click', () => setDrawer(false));
scrim?.addEventListener('click', () => setDrawer(false));
sidebar?.addEventListener('click', (e) => {
    if (mobile.matches && e.target.closest('a')) setDrawer(false);
});
mobile.addEventListener?.('change', () => {
    setDrawer(false);
    syncMenuButton();
});
syncMenuButton();

// Accesibilidad en pantallas angostas: los controles se abren desde el botón "Aa"
const a11yWrap = document.querySelector('[data-a11y-wrap]');
const a11yToggle = document.querySelector('[data-a11y-toggle]');
function setA11y(open) {
    a11yWrap?.classList.toggle('open', open);
    a11yToggle?.setAttribute('aria-expanded', String(open));
}
a11yToggle?.addEventListener('click', (e) => {
    e.stopPropagation();
    setA11y(!a11yWrap.classList.contains('open'));
});
document.addEventListener('click', (e) => {
    if (a11yWrap?.classList.contains('open') && !e.target.closest('[data-a11y-wrap]')) setA11y(false);
});

document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    if (sidebar?.classList.contains('open')) setDrawer(false);
    if (a11yWrap?.classList.contains('open')) {
        setA11y(false);
        a11yToggle?.focus();
    }
});

// Al salir se borra la llave de la bóveda de esta pestaña
document.querySelector('[data-logout]')?.addEventListener('submit', () => clearVaultKey());

// Asistente de ayuda: se carga solo en páginas con sesión, al primer uso
if (document.querySelector('[data-ayuda]')) {
    document.querySelector('[data-ayuda-open]')?.addEventListener('click', () => {
        import('./ayuda-widget.js').then((m) => m.open());
    }, { once: true });
}
