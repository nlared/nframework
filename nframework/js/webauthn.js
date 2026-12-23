/* Llaves de acceso (passkeys). Botones de nfWebAuthn::button(): data-nf-webauthn="login|twofa|register|confirm";
   el formulario data-nf-webauthn-confirm confirma con código o contraseña. Ver docs/passkeys.php. */
(function () {
	'use strict';
	var URL_API = '/account/webauthn';

	function config() { return window.nfWebAuthnConfig || {csrf: '', texts: {}}; }
	function text(key) { return config().texts[key] || key; }
	function decode(s) {
		s = s.replace(/-/g, '+').replace(/_/g, '/');
		return Uint8Array.from(atob(s), function (c) { return c.charCodeAt(0); });
	}
	function encode(buffer) {
		var s = '';
		new Uint8Array(buffer).forEach(function (b) { s += String.fromCharCode(b); });
		return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
	}
	function post(data) {
		data.CSRFToken = config().csrf;
		return fetch(URL_API, {method: 'POST', credentials: 'same-origin', body: new URLSearchParams(data)}).then(function (r) {
			return r.json().catch(function () { return {error: text('failed')}; });
		}).then(function (r) {
			if (r.error) {
				var e = new Error(r.error);
				e.shown = true;
				throw e;
			}
			return r;
		});
	}
	function descriptors(list) {
		return (list || []).map(function (c) { return Object.assign({}, c, {id: decode(c.id)}); });
	}
	function create(o) {
		return navigator.credentials.create({publicKey: Object.assign({}, o, {
			challenge: decode(o.challenge),
			user: Object.assign({}, o.user, {id: decode(o.user.id)}),
			excludeCredentials: descriptors(o.excludeCredentials)
		})}).then(function (c) {
			return JSON.stringify({id: c.id, rawId: encode(c.rawId), type: c.type, clientExtensionResults: {}, response: {
				clientDataJSON: encode(c.response.clientDataJSON),
				attestationObject: encode(c.response.attestationObject),
				transports: c.response.getTransports ? c.response.getTransports() : []
			}});
		});
	}
	function get(o) {
		return navigator.credentials.get({publicKey: Object.assign({}, o, {
			challenge: decode(o.challenge),
			allowCredentials: descriptors(o.allowCredentials)
		})}).then(function (c) {
			return JSON.stringify({id: c.id, rawId: encode(c.rawId), type: c.type, clientExtensionResults: {}, response: {
				clientDataJSON: encode(c.response.clientDataJSON),
				authenticatorData: encode(c.response.authenticatorData),
				signature: encode(c.response.signature),
				userHandle: c.response.userHandle ? encode(c.response.userHandle) : null
			}});
		});
	}
	function go(r) {
		if (r.redirect) { location.assign(r.redirect); } else { location.reload(); }
	}
	// La llave de recuperación solo se muestra esta vez.
	function finish(r) {
		if (!r.recovery) { return go(r); }
		var box = document.createElement('div');
		var info = document.createElement('p');
		var key = document.createElement('code');
		info.textContent = text('recovery_info');
		key.textContent = r.recovery;
		key.style.cssText = 'font-size:1.2rem;user-select:all;word-break:break-all';
		box.append(info, key);
		return Swal.fire({title: text('recovery_title'), html: box, icon: 'success', allowOutsideClick: false,
			allowEscapeKey: false, confirmButtonText: text('recovery_saved')}).then(function () { go(r); });
	}
	function fail(e) {
		var message = text('failed');
		if (e && e.shown) { message = e.message; }
		else if (e && e.name === 'NotAllowedError') { message = text('cancelled'); }
		else if (e && e.name === 'InvalidStateError') { message = text('exists'); }
		else if (window.console) { console.error(e); }
		Swal.fire({text: message, icon: 'error'});
	}
	function run(action) {
		if (!window.PublicKeyCredential || !navigator.credentials) {
			return Promise.reject(Object.assign(new Error(text('unsupported')), {shown: true}));
		}
		return post({op: action + '-options'}).then(function (r) {
			return action === 'register' ? create(r.options) : get(r.options);
		}).then(function (credential) {
			return post({op: action, credential: credential});
		}).then(finish);
	}

	document.addEventListener('click', function (e) {
		var button = e.target.closest ? e.target.closest('[data-nf-webauthn]') : null;
		if (!button || button.disabled) { return; }
		e.preventDefault();
		button.disabled = true;
		run(button.getAttribute('data-nf-webauthn')).catch(fail).finally(function () { button.disabled = false; });
	});
	document.addEventListener('submit', function (e) {
		if (!e.target.matches('[data-nf-webauthn-confirm]')) { return; }
		e.preventDefault();
		var field = e.target.querySelector('[name=code],[name=password]');
		var data = {op: 'confirm-' + field.name};
		data[field.name] = field.value;
		post(data).then(go).catch(fail);
	});
	window.nfWebAuthn = {run: run};
})();
