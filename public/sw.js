/*
 * Service worker de la app instalable (Calendario sin conexión).
 *  - Guarda la página del calendario y sus archivos para abrirla sin señal.
 *  - Al volver la conexión (Background Sync) sube los cambios pendientes y avisa con una notificación.
 * Nunca guarda respuestas de /api: los datos viven cifrados en IndexedDB (sync-engine.js).
 */
import { sync, resultMessage } from './offline/sync-engine.js';

const CACHE = 'boveda-app-v1';
const PAGE = '/calendario';
const STATIC = /^\/(build\/|offline\/|branding\/|preferencias\.js|marca\.css|manifest\.json|icons\/)/;

self.addEventListener('install', (e) => {
    e.waitUntil(caches.open(CACHE).then((c) => c.addAll(['/offline/sync-engine.js', '/preferencias.js', '/manifest.json'])).catch(() => {}));
    self.skipWaiting();
});

self.addEventListener('activate', (e) => {
    e.waitUntil((async () => {
        for (const k of await caches.keys()) if (k !== CACHE) await caches.delete(k);
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (e) => {
    const url = new URL(e.request.url);
    if (e.request.method !== 'GET' || url.origin !== self.location.origin) return;

    // la página del calendario: primero la red; sin señal, la última copia guardada
    if (e.request.mode === 'navigate' && url.pathname === PAGE) {
        e.respondWith((async () => {
            try {
                const res = await fetch(e.request);
                if (res.ok && !res.redirected) (await caches.open(CACHE)).put(PAGE, res.clone());
                return res;
            } catch {
                return (await caches.match(PAGE)) ?? new Response('<h1>Sin conexión</h1><p>Abre el calendario una vez con señal para usarlo sin conexión.</p>', { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            }
        })());
        return;
    }

    // archivos de la app (con huella en el nombre): primero la copia guardada
    if (STATIC.test(url.pathname)) {
        e.respondWith((async () => {
            const hit = await caches.match(e.request);
            if (hit) return hit;
            const res = await fetch(e.request);
            if (res.ok) (await caches.open(CACHE)).put(e.request, res.clone());
            return res;
        })());
    }
});

// la página pide guardar los archivos que cargó (para abrir sin señal)
self.addEventListener('message', (e) => {
    if (e.data?.type === 'precache' && Array.isArray(e.data.urls)) {
        e.waitUntil(caches.open(CACHE).then((c) => Promise.all(e.data.urls
            .filter((u) => { try { const p = new URL(u, self.location.origin).pathname; return p === PAGE || STATIC.test(p); } catch { return false; } })
            .map((u) => c.add(u).catch(() => {})))));
    }
    if (e.data?.type === 'forget') {
        e.waitUntil(caches.delete(CACHE));
    }
});

async function syncAndNotify() {
    const r = await sync();
    // si la página está abierta, ella muestra el resultado; si no, notificación del sistema
    const clients = await self.clients.matchAll({ type: 'window' });
    for (const c of clients) c.postMessage({ type: 'sync-result', result: r });
    if (r.status !== 'unlinked' && (r.pushed || r.status !== 'ok') && r.status !== 'offline' && clients.every((c) => c.visibilityState !== 'visible')) {
        const { title, body } = resultMessage(r);
        await self.registration.showNotification(title, { body, tag: 'boveda-sync', icon: '/icons/icon-192.png', badge: '/icons/icon-192.png', data: { url: PAGE } });
    }
    if (r.status === 'offline') throw new Error('sin conexión'); // el navegador reintentará
}

self.addEventListener('sync', (e) => {
    if (e.tag === 'boveda-cal-sync') e.waitUntil(syncAndNotify());
});

self.addEventListener('notificationclick', (e) => {
    e.notification.close();
    e.waitUntil((async () => {
        const clients = await self.clients.matchAll({ type: 'window' });
        const open = clients.find((c) => new URL(c.url).pathname === PAGE);
        if (open) return open.focus();
        return self.clients.openWindow(PAGE);
    })());
});
