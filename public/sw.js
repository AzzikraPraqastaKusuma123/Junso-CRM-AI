const CACHE_NAME = 'junso-crm-static-v1';
const STATIC_ASSETS = ['/manifest.webmanifest', '/icons/junso-app-icon.svg', '/icons/icon-192.png'];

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

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return;
    }

    const url = new URL(req.url);
    if (url.origin !== self.location.origin) {
        return;
    }

    // Never intercept auth, Inertia partial requests, or CSV/API endpoints.
    if (
        req.headers.has('X-Inertia') ||
        url.pathname.startsWith('/reports/') ||
        url.pathname.startsWith('/webhooks/') ||
        url.pathname === '/login' ||
        url.pathname === '/logout'
    ) {
        return;
    }

    if (
        url.pathname.startsWith('/build/') ||
        url.pathname.startsWith('/icons/') ||
        url.pathname === '/manifest.webmanifest'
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
