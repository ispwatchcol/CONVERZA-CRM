/*
 * Service worker de Converza — SOLO notificaciones push.
 *
 * No cachea nada ni intercepta peticiones (no hay listener de 'fetch'): el
 * panel siempre se carga del servidor. Un SW que cachea puede dejar a un asesor
 * viendo una versión vieja del panel sin que nadie lo note; acá no hace falta.
 *
 * Lo registra resources/js/push.js. Ver docs/arquitectura.md §7.1.
 */

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

/** ¿Este dispositivo recibe por Apple (Safari / iPhone)? */
async function esApple() {
    try {
        const sub = await self.registration.pushManager.getSubscription();
        return !!sub && sub.endpoint.includes('push.apple.com');
    } catch {
        return false;
    }
}

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch {
        data = { body: event.data ? event.data.text() : '' };
    }

    const title = data.title || 'Converza';
    const options = {
        body: data.body || '',
        // El ?v= cambia con el logo (ver resources/views/app.blade.php).
        icon: '/icons/icon-192.png?v=2',
        // Ícono monocromo de la barra de estado de Android.
        badge: '/icons/badge-96.png?v=2',
        data: { url: data.url || '/chat' },
    };
    // Misma etiqueta = una notificación por chat que se actualiza, no una pila.
    // renotify sin tag es un error en Chrome: van juntos.
    if (data.tag) {
        options.tag = data.tag;
        options.renotify = !!data.renotify;
    }

    event.waitUntil((async () => {
        const ventanas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

        // El chat abierto refresca ya, sin esperar su consulta de cada 5 s.
        ventanas.forEach((c) => c.postMessage({ type: 'converza:push' }));

        // Si el asesor está mirando el chat (ventana con foco), el propio chat
        // ya suena y parpadea: una notificación del sistema encima sobra.
        // En Apple siempre se muestra: Safari revoca el permiso a los sitios
        // que reciben push sin mostrar nada.
        const mirandoElChat = ventanas.some((c) => c.focused && new URL(c.url).pathname.startsWith('/chat'));
        if (mirandoElChat && !(await esApple())) return;

        await self.registration.showNotification(title, options);
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const destino = new URL(event.notification.data?.url || '/chat', self.location.origin).href;

    event.waitUntil((async () => {
        const ventanas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

        // Reusar una ventana del panel en vez de abrir otra pestaña cada vez.
        const ventana = ventanas.find((c) => new URL(c.url).origin === self.location.origin);

        if (!ventana) {
            await self.clients.openWindow(destino);
            return;
        }

        try {
            await ventana.focus();
        } catch {
            // Algunos navegadores no dejan enfocar: igual se navega.
        }

        try {
            await ventana.navigate(destino);
        } catch {
            // navigate() solo funciona en ventanas que este SW controla; si no,
            // le pide a la página que navegue ella (resources/js/push.js).
            ventana.postMessage({ type: 'converza:open', url: destino });
        }
    })());
});
