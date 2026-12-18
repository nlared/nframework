// main.js de nframework: registra el service worker (/sw.js: aplicación instalable, página sin conexión y
// notificaciones push) y maneja los botones .js-push-btn de nfPush::button().
// Es una plantilla Twig: no escriba llaves dobles ni llave-gato/llave-porcentaje en el código.
(function () {
  'use strict';

  var applicationServerPublicKey = '{{publicKey}}';
  var swRegistration = null;
  var subscription = null;

  function urlB64ToUint8Array(base64String) {
    var padding = '='.repeat((4 - base64String.length % 4) % 4);
    var base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
    var rawData = window.atob(base64);
    var outputArray = new Uint8Array(rawData.length);
    for (var i = 0; i < rawData.length; ++i) {
      outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
  }

  function isIOS() {
    return /iPad|iPhone|iPod/.test(navigator.userAgent)
      || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  }

  function isStandalone() {
    return navigator.standalone === true
      || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
  }

  // 'ok' | 'unsupported' | 'install' (iOS fuera de la app instalada: Safari solo da push a la app de inicio)
  function support() {
    if (!applicationServerPublicKey || !('serviceWorker' in navigator)) {
      return 'unsupported';
    }
    if (!('PushManager' in window) || !('Notification' in window)) {
      return isIOS() && !isStandalone() ? 'install' : 'unsupported';
    }
    return 'ok';
  }

  function buttons() {
    return Array.prototype.slice.call(document.querySelectorAll('.js-push-btn'));
  }

  function csrf() {
    var b = document.querySelector('.js-push-btn[data-csrf]');
    return b ? b.dataset.csrf : '';
  }

  function post(data) {
    var body = new URLSearchParams(data);
    body.append('CSRFToken', csrf());
    return fetch('/account/push', { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
  }

  function subscriptionJSON(sub) {
    var json = sub.toJSON();
    var enc = (window.PushManager && PushManager.supportedContentEncodings) || ['aesgcm'];
    json.contentEncoding = enc.indexOf('aes128gcm') !== -1 ? 'aes128gcm' : enc[0];
    return JSON.stringify(json);
  }

  function updateButtons() {
    var state = support();
    var denied = state === 'ok' && Notification.permission === 'denied';
    buttons().forEach(function (b) {
      var label = b.querySelector('.js-push-label') || b;
      var text;
      if (state !== 'ok') {
        text = b.dataset[state] || '';
      } else if (denied) {
        text = b.dataset.denied || '';
      } else {
        text = subscription ? b.dataset.on : b.dataset.off;
      }
      label.textContent = text;
      b.disabled = state !== 'ok' || denied || !swRegistration;
      b.classList.toggle('active', !!subscription);
      b.setAttribute('aria-pressed', subscription ? 'true' : 'false');
    });
  }

  // El servidor guarda la suscripción ligada al usuario y a la sesión. Se vuelve a mandar solo si cambia la
  // suscripción o la sesión (data-sync es un hash del id de sesión, que cambia al iniciar sesión).
  function sync() {
    var b = document.querySelector('.js-push-btn[data-sync]');
    if (!b || !subscription) {
      return;
    }
    var key = b.dataset.sync + '|' + subscription.endpoint;
    try {
      if (localStorage.getItem('nfPushSync') === key) {
        return;
      }
    } catch (e) {}
    post({ op: 'subscribe', subscription: subscriptionJSON(subscription) }).then(function (r) {
      if (r.ok) {
        try { localStorage.setItem('nfPushSync', key); } catch (e) {}
      }
    });
  }

  function subscribe() {
    // Notification.requestPermission() debe venir de un clic (Safari y Firefox lo exigen).
    return Notification.requestPermission()
      .then(function (permission) {
        if (permission !== 'granted') {
          throw new Error('permission ' + permission);
        }
        return swRegistration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlB64ToUint8Array(applicationServerPublicKey)
        });
      })
      .then(function (sub) {
        subscription = sub;
        try { localStorage.removeItem('nfPushSync'); } catch (e) {}
        sync();
        return true;
      })
      .catch(function (err) {
        console.warn('nfPush: no se pudo suscribir', err);
        return false;
      })
      .then(function (ok) { updateButtons(); return ok; });
  }

  function unsubscribe() {
    var sub = subscription;
    if (!sub) {
      return Promise.resolve(true);
    }
    return post({ op: 'unsubscribe', endpoint: sub.endpoint })
      .catch(function () {})
      .then(function () { return sub.unsubscribe(); })
      .catch(function (err) { console.warn('nfPush: no se pudo cancelar', err); })
      .then(function () {
        subscription = null;
        try { localStorage.removeItem('nfPushSync'); } catch (e) {}
        updateButtons();
        return true;
      });
  }

  // API para el sitio: nfPush.subscribe(), nfPush.unsubscribe(), nfPush.state(), nfPush.setBadge(n),
  // nfPush.clearBadge(). Evento window 'nf:push' (detail = mensaje) al llegar una notificación con el sitio abierto.
  window.nfPush = {
    support: support,
    state: function () {
      if (support() !== 'ok') { return support(); }
      if (Notification.permission === 'denied') { return 'denied'; }
      return subscription ? 'subscribed' : 'unsubscribed';
    },
    subscribe: function () { return swRegistration ? subscribe() : Promise.resolve(false); },
    unsubscribe: unsubscribe,
    setBadge: function (n) {
      if (navigator.setAppBadge) { return n > 0 ? navigator.setAppBadge(n) : navigator.clearAppBadge(); }
      return Promise.resolve();
    },
    clearBadge: function () {
      return navigator.clearAppBadge ? navigator.clearAppBadge() : Promise.resolve();
    }
  };

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.js-push-btn') : null;
    if (!b || b.disabled) {
      return;
    }
    e.preventDefault();
    b.disabled = true;
    (subscription ? unsubscribe() : subscribe());
  });

  if (!('serviceWorker' in navigator)) {
    document.addEventListener('DOMContentLoaded', updateButtons);
    return;
  }

  navigator.serviceWorker.addEventListener('message', function (e) {
    if (e.data && e.data.type === 'nf:push') {
      window.dispatchEvent(new CustomEvent('nf:push', { detail: e.data.message }));
    }
  });

  navigator.serviceWorker.register('/sw.js')
    .then(function (reg) {
      swRegistration = reg;
      return support() === 'ok' ? reg.pushManager.getSubscription() : null;
    })
    .then(function (sub) {
      subscription = sub;
      // Permiso retirado desde el navegador: la suscripción ya no sirve.
      if (sub && Notification.permission === 'denied') {
        return unsubscribe();
      }
      sync();
    })
    .catch(function (err) {
      console.error('nfPush: service worker', err);
    })
    .then(function () {
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', updateButtons);
      } else {
        updateButtons();
      }
    });
})();
