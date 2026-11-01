const CACHE_NAME = 'pachin-ui-v2';

self.addEventListener('install', (event) => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(clients.claim());
});

self.addEventListener('fetch', (event) => {
    // فقط درخواست‌های GET را مدیریت کن
    if (event.request.method !== 'GET') return;

    // برای درخواست manifest.json، مستقیماً به شبکه برو و در صورت خطا، چیزی برنگردان (اجازه بده مرورگر خودش مدیریت کند)
    if (event.request.url.includes('/manifest.json')) {
        // به جای استفاده از fetch که ممکن است خطا بدهد، اصلاً این درخواست را رهگیری نکن
        // یعنی event.respondWith را صدا نزن تا مرورگر خودش درخواست را بفرستد
        return;
    }

    event.respondWith(
        fetch(event.request)
            .then((networkResponse) => {
                if (networkResponse && networkResponse.status === 200 && event.request.url.startsWith('http')) {
                    const responseToCache = networkResponse.clone();
                    caches.open(CACHE_NAME).then((cache) => {
                        cache.put(event.request, responseToCache);
                    });
                }
                return networkResponse;
            })
            .catch(() => {
                return caches.match(event.request).then((cachedResponse) => {
                    return cachedResponse || new Response('', { status: 404, statusText: 'Not Found' });
                });
            })
    );
});