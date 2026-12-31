// Cache only public, versioned assets. Authenticated responses stay on the network.
const cacheName = 'visionlab-static-v3';
self.addEventListener('install', event => event.waitUntil((async () => {
    const cache = await caches.open(cacheName);
    const manifest = await fetch('/build/manifest.json', { cache: 'no-store' });
    if (!manifest.ok) throw new Error('No asset manifest');
    const entries = await manifest.json();
    const assets = new Set(['/manifest.json', '/icon-192.png', '/icon-512.png']);
    function include(key) {
        const item = entries[key];
        if (!item || assets.has('/build/' + item.file)) return;
        assets.add('/build/' + item.file);
        (item.css || []).forEach(file => assets.add('/build/' + file));
        (item.imports || []).forEach(include);
    }
    include('resources/js/app.tsx');
    include('resources/js/Pages/Public/Offline.tsx');
    await cache.addAll([...assets]);
    const app = entries['resources/js/app.tsx'];
    const styles = (app.css || []).map(file => '<link rel="stylesheet" href="/build/' + file + '">').join('');
    const shell = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' +
        styles + '<title>VisionLab offline</title><body><div id="app"></div><script type="module" src="/build/' + app.file + '"></script></body></html>';
    await cache.put('/offline-shell', new Response(shell, { headers: { 'Content-Type': 'text/html' } }));
    await self.skipWaiting();
})()));
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
self.addEventListener('fetch', event => {
    const url = new URL(event.request.url);
    if (event.request.method !== 'GET' || url.origin !== self.location.origin || url.pathname.startsWith('/ide/')) return;
    if (url.pathname.startsWith('/build/assets/')) {
        event.respondWith(caches.match(event.request).then(hit => hit || fetch(event.request)));
    } else if (event.request.mode === 'navigate' && !url.pathname.startsWith('/api/')) {
        event.respondWith(fetch(event.request).catch(() => caches.match('/offline-shell')));
    }
});
self.addEventListener('push', event => {
    if (!event.data) return;
    const { title, body, data } = event.data.json();
    event.waitUntil(self.registration.showNotification(title || 'VisionLab', { body, data, icon: '/icon-192.png' }));
});
self.addEventListener('notificationclick', event => {
    event.notification.close();
    const url = new URL(event.notification.data?.url || '/dashboard', self.location.origin);
    if (url.origin === self.location.origin) event.waitUntil(self.clients.openWindow(url.href));
});
