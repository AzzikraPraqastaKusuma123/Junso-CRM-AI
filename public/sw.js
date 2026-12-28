const CACHE_NAME = 'junso-crm-static-v52';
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
            .catch(() => undefined),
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
        url.pathname.startsWith('/klaim-poin') ||
        url.pathname.startsWith('/affiliates/live') ||
        url.pathname.startsWith('/affiliates/tiktok-platform') ||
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

// Notifikasi layar CRM Junso: seluruh modul (NOT, Absensi, Pesanan, Stok, Affiliate, Chat, Asisten AI, Alert), tampil walau aplikasi ditutup.
self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { body: event.data ? event.data.text() : '' };
    }
    const title = data.title || 'CRM Junso';
    // Hanya alamat di situs ini sendiri; alamat seperti //situs-lain ditolak.
    const rawUrl = typeof data.url === 'string' ? data.url.trim() : '';
    const url =
        rawUrl === '#open-assistant-briefing'
            ? '/#open-assistant-briefing'
            : /^\/(?![\/\\])/.test(rawUrl)
              ? rawUrl
              : '/';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            // Ruang chat yang sedang dibuka langsung di layar tidak perlu notifikasi lagi.
            const viewing = clients.some((c) => {
                if (c.visibilityState !== 'visible' || !data.room_id) {
                    return false;
                }
                const u = new URL(c.url);
                return (
                    (u.pathname === '/tasks' && u.searchParams.get('task') === String(data.room_id)) ||
                    (u.pathname === '/update-tim' && u.searchParams.get('room') === String(data.room_id))
                );
            });
            if (viewing) {
                return undefined;
            }
            return self.registration.showNotification(title, {
                body: data.body || '',
                icon: '/icons/icon-192.png',
                badge: '/icons/icon-192.png',
                vibrate: [250, 120, 250],
                tag: data.tag || undefined,
                renotify: Boolean(data.tag),
                data: { url, roomId: data.room_id || null },
            });
        }),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = (event.notification.data && event.notification.data.url) || '/';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            // Tab CRM sudah terbuka: pindahkan ke halaman tujuan (termasuk hash) lalu tampilkan.
            const app = clients.find((c) => {
                try {
                    return new URL(c.url).origin === self.location.origin;
                } catch {
                    return false;
                }
            });
            if (app && 'navigate' in app) {
                // Tanpa penanda app agar tab website biasa tidak berubah jadi mode aplikasi.
                const target = new URL(url, self.location.origin);
                target.searchParams.delete('app');
                return app
                    .navigate(target.pathname + target.search + target.hash)
                    .then((c) => (c || app).focus())
                    .catch(() => self.clients.openWindow(url));
            }
            return self.clients.openWindow(url);
        }),
    );
});
