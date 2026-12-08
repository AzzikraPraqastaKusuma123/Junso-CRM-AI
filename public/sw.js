const CACHE_NAME = 'junso-crm-static-v5';
const OFFLINE_URL = '/offline.html';
const STATIC_ASSETS = [
    OFFLINE_URL,
    '/manifest.webmanifest',
    '/icons/junso-app-icon.svg',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE_NAME)
            .then((cache) => cache.addAll(STATIC_ASSETS))
            .catch(() => undefined)
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(keys.filter((k) => k !== CACHE_NAME).map((k) => caches.delete(k))),
            )
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return;
    }

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    // Never intercept auth, public isolated forms, live polling, Inertia partial requests, or CSV/API endpoints.
    if (
        req.headers.has('X-Inertia') ||
        url.pathname.startsWith('/f/') ||
        url.pathname.startsWith('/t/') ||
        url.pathname.startsWith('/affiliates/live') ||
        url.pathname.startsWith('/affiliates/export') ||
        url.pathname.startsWith('/reports/') ||
        url.pathname.startsWith('/inventory/export') ||
        url.pathname.startsWith('/orders/template') ||
        url.pathname.startsWith('/webhooks/') ||
        url.pathname.startsWith('/auth/') ||
        url.pathname === '/login' ||
        url.pathname === '/logout'
    ) {
        return;
    }

    // Network-first navigation with clean branded offline fallback page.
    if (req.mode === 'navigate') {
        event.respondWith(
            fetch(req).catch(async () => {
                const cached = await caches.match(OFFLINE_URL);
                return cached || Response.error();
            }),
        );
        return;
    }

    if (
        url.pathname.startsWith('/build/') ||
        url.pathname.startsWith('/icons/') ||
        url.pathname === '/manifest.webmanifest' ||
        url.pathname === OFFLINE_URL
    ) {
        event.respondWith(
            caches.match(req).then(
                (cached) =>
                    cached ||
                    fetch(req).then((resp) => {
                        if (resp.ok) {
                            const copy = resp.clone();
                            caches.open(CACHE_NAME).then((c) => c.put(req, copy));
                        }
                        return resp;
                    }),
            ),
        );
    }
});
