self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
    if (event.request.mode === 'navigate') {
        event.respondWith(
            fetch(event.request).catch(
                () =>
                    new Response(
                        'Connexion internet requise pour charger cette page.',
                        {
                            status: 503,
                            headers: {
                                'Content-Type': 'text/plain; charset=utf-8',
                            },
                        },
                    ),
            ),
        );
    }
});

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = {
            title: 'Nouvelle commande',
            body: event.data ? event.data.text() : 'Une nouvelle commande vient d\'arriver.',
        };
    }

    const title = data.title || 'Nouvelle commande';
    const options = {
        body: data.body || '',
        icon: '/icons/icon-192.png',
        badge: '/icons/icon-192.png',
        vibrate: [250, 100, 250, 100, 250],
        requireInteraction: true,
        tag: data.tag || 'kitchen-order',
        renotify: true,
        data: {
            url: data.url || '/admin/kitchen',
            orderId: data.order_id || null,
        },
    };

    event.waitUntil(
        Promise.all([
            self.registration.showNotification(title, options),
            self.clients
                .matchAll({ type: 'window', includeUncontrolled: true })
                .then((clientList) => {
                    for (const client of clientList) {
                        client.postMessage({
                            type: 'NEW_ORDER_PUSH',
                            payload: data,
                        });
                    }
                }),
        ]),
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const targetUrl = (event.notification.data && event.notification.data.url) || '/admin/kitchen';

    event.waitUntil(
        self.clients
            .matchAll({ type: 'window', includeUncontrolled: true })
            .then((clientList) => {
                for (const client of clientList) {
                    if (client.url.includes('/admin/kitchen') && 'focus' in client) {
                        return client.focus();
                    }
                }
                if (self.clients.openWindow) {
                    return self.clients.openWindow(targetUrl);
                }
            }),
    );
});
