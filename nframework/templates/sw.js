// Service worker de nframework: notificaciones push y una página sin conexión.
// Solo intercepta la navegación entre páginas. El resto (CSS, JS, imágenes, AJAX) va directo a la red: antes
// toda petición GET pasaba por aquí y en las herramientas del navegador cada recurso aparecía dos veces.
const CACHE = 'nf-offline-v2';
const OFFLINE_URL = '/__offline';
const OFFLINE_HTML = '<!doctype html><html lang="es"><head><meta charset="utf-8">'
  + '<meta name="viewport" content="width=device-width, initial-scale=1"><title>Sin conexión</title>'
  + '<style>body{font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;'
  + 'min-height:100vh;margin:0;color:#333;text-align:center}button{padding:.6em 1.2em;font-size:1em}</style>'
  + '</head><body><div><h1>Sin conexión</h1><p>Revise su conexión a internet e intente de nuevo.</p>'
  + '<button onclick="location.reload()">Reintentar</button></div></body></html>';

self.addEventListener('install', function (event) {
  // La página sin conexión se genera aquí mismo: no depende de que una URL del sitio o de un CDN responda.
  event.waitUntil(
    caches.open(CACHE)
      .then(function (cache) {
        return cache.put(OFFLINE_URL, new Response(OFFLINE_HTML, { headers: { 'Content-Type': 'text/html; charset=utf-8' } }));
      })
      .then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  // Borra cachés de versiones anteriores (la vieja 'offline') y toma el control de las pestañas abiertas.
  event.waitUntil(
    caches.keys()
      .then(function (keys) {
        return Promise.all(keys.filter(function (key) { return key !== CACHE; }).map(function (key) { return caches.delete(key); }));
      })
      .then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (event) {
  if (event.request.mode !== 'navigate') {
    return;   // sin respondWith: el navegador hace la petición normal
  }
  event.respondWith(
    fetch(event.request).catch(function () {
      return caches.match(OFFLINE_URL);
    })
  );
});

// ---------------------------------------------------------------- notificaciones push
// Mensaje de nfPush::message(): {title, body, url, icon, image, badge, tag, count, requireInteraction, silent, data}.
// Es una plantilla Twig: no escriba llaves dobles ni llave-gato/llave-porcentaje en el código.

const applicationServerPublicKey = '{{publicKey}}';
const DEFAULT_ICON = '/images/config/192/logo.png';

function urlB64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - base64String.length % 4) % 4);
  const base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
  const rawData = self.atob(base64);
  const outputArray = new Uint8Array(rawData.length);
  for (let i = 0; i < rawData.length; ++i) {
    outputArray[i] = rawData.charCodeAt(i);
  }
  return outputArray;
}

// Solo URLs del propio sitio: una notificación no debe abrir otro dominio.
function sameOriginUrl(url) {
  try {
    const u = new URL(url || '/', self.location.origin);
    return u.origin === self.location.origin ? u.href : self.location.origin + '/';
  } catch (e) {
    return self.location.origin + '/';
  }
}

self.addEventListener('push', function (event) {
  let data = {};
  const text = event.data ? event.data.text() : '';
  try {
    data = JSON.parse(text) || {};
  } catch (e) {
    data = { body: text };
  }
  const title = data.title || self.location.hostname;
  const options = {
    body: data.body || '',
    icon: data.icon || DEFAULT_ICON,
    data: { url: sameOriginUrl(data.url), extra: data.data || null },
    timestamp: Date.now()
  };
  if (data.image) { options.image = data.image; }
  if (data.badge) { options.badge = data.badge; }
  if (data.tag) { options.tag = data.tag; options.renotify = true; }
  if (data.requireInteraction) { options.requireInteraction = true; }
  if (data.silent) { options.silent = true; }

  const tasks = [self.registration.showNotification(title, options)];
  // Número en el ícono de la aplicación instalada (Chrome/Edge escritorio, Android según el lanzador, iOS 16.4+).
  if (typeof data.count === 'number' && self.navigator.setAppBadge) {
    tasks.push((data.count > 0 ? self.navigator.setAppBadge(data.count) : self.navigator.clearAppBadge()).catch(function () {}));
  }
  // Las pestañas abiertas reciben el mensaje (evento window 'nf:push' de main.js) para actualizar la página.
  tasks.push(self.clients.matchAll({ type: 'window' }).then(function (clients) {
    clients.forEach(function (c) { c.postMessage({ type: 'nf:push', message: data }); });
  }));
  event.waitUntil(Promise.all(tasks));
});

// Al tocarla: enfoca la ventana que ya muestra esa URL; si no, cualquier ventana del sitio (la aplicación
// instalada) navegando a la URL; si no hay ninguna, abre una.
self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  const url = sameOriginUrl(event.notification.data && event.notification.data.url);
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
      for (const c of clients) {
        if (c.url === url && 'focus' in c) {
          return c.focus();
        }
      }
      for (const c of clients) {
        if ('focus' in c && 'navigate' in c) {
          return c.focus().then(function (fc) { return (fc || c).navigate(url); }).catch(function () {
            return self.clients.openWindow(url);
          });
        }
      }
      return self.clients.openWindow(url);
    })
  );
});

// El navegador renovó o venció la suscripción: se registra la nueva. El endpoint anterior prueba al servidor que es
// el mismo navegador (no hay token CSRF en el service worker); sin él, vale la cookie de sesión.
self.addEventListener('pushsubscriptionchange', function (event) {
  const oldEndpoint = event.oldSubscription ? event.oldSubscription.endpoint : '';
  const renewed = event.newSubscription
    ? Promise.resolve(event.newSubscription)
    : self.registration.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlB64ToUint8Array(applicationServerPublicKey)
    });
  event.waitUntil(
    renewed.then(function (sub) {
      const json = sub.toJSON();
      const enc = (self.PushManager && self.PushManager.supportedContentEncodings) || ['aesgcm'];
      json.contentEncoding = enc.indexOf('aes128gcm') !== -1 ? 'aes128gcm' : enc[0];
      const body = new URLSearchParams({ op: 'renew', old: oldEndpoint, subscription: JSON.stringify(json) });
      return fetch('/account/push', { method: 'POST', body: body, credentials: 'same-origin' });
    }).catch(function (err) {
      console.warn('nfPush: no se pudo renovar la suscripción', err);
    })
  );
});
