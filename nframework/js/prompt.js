/* nfPrompt({id, token, speak, lang}): conversación del componente nfPrompt. El dictado (data-nf-dictate) y la lectura
   (data-nf-speak) los pone speech.js. Todo lo que llega del servidor se inserta como texto, nunca como HTML. */
(function () {
	'use strict';
	var URL_API = '/nframework/prompt.php';
	var OPS = {create: 'Crear', update: 'Modificar', 'delete': 'Borrar'};

	function el(tag, className, text) {
		var e = document.createElement(tag);
		if (className) { e.className = className; }
		if (text !== undefined && text !== null) { e.textContent = String(text); }
		return e;
	}
	function table(columns, rows, oldColumn) {
		var box = el('div', 'nfprompt-scroll'), t = el('table', 'table compact striped'), head = el('tr'), body = el('tbody');
		columns.forEach(function (c) { head.appendChild(el('th', '', c)); });
		rows.forEach(function (r) {
			var tr = el('tr');
			r.forEach(function (v, i) { tr.appendChild(el('td', i === oldColumn ? 'nfprompt-old' : '', v)); });
			body.appendChild(tr);
		});
		t.appendChild(el('thead')).appendChild(head);
		t.appendChild(body);
		box.appendChild(t);
		return box;
	}

	window.nfPrompt = function (o) {
		var root = document.getElementById(o.id + '_nfprompt');
		if (!root) { return; }
		var log = root.querySelector('.nfprompt-log'), input = root.querySelector('.nfprompt-text'), send = root.querySelector('.nfprompt-send');
		var busy = false;

		function post(data) {
			return new Promise(function (resolve, reject) {
				$.post(URL_API, $.extend({id: o.id, token: o.token}, data), null, 'json').done(function (r) {
					if (!r || r.error) { reject(new Error(r && r.error || 'Respuesta vacía del servidor.')); } else { resolve(r); }
				}).fail(function (x) {
					reject(new Error(x.responseJSON && x.responseJSON.error || 'No se pudo completar la solicitud.'));
				});
			});
		}
		function message(className, text) {
			var box = el('div', 'nfprompt-msg ' + className);
			box.appendChild(el('p', '', text));
			log.appendChild(box);
			log.scrollTop = log.scrollHeight;
			return box;
		}
		function proposal(box, r) {
			r.operations.forEach(function (op) {
				var div = el('div', 'nfprompt-op');
				div.appendChild(el('strong', '', OPS[op.op] + ': ' + op.titulo));
				var rows = op.cambios.map(function (c) {
					return op.op === 'update' ? [c.campo, c.antes, c.despues] : [c.campo, op.op === 'delete' ? c.antes : c.despues];
				});
				div.appendChild(table(op.op === 'update' ? ['Campo', 'Antes', 'Después'] : ['Campo', 'Valor'], rows, op.op === 'create' ? -1 : 1));
				box.appendChild(div);
			});
			var actions = el('div', 'nfprompt-actions');
			var removes = r.operations.some(function (op) { return op.op === 'delete'; });
			var yes = el('button', 'button ' + (removes ? 'alert' : 'success'), removes ? 'Confirmar y borrar' : 'Aplicar cambios');
			var no = el('button', 'button', 'Descartar');
			yes.type = no.type = 'button';
			function finish(op) {
				yes.disabled = no.disabled = true;
				post({op: op, proposal: r.proposal}).then(function (done) {
					actions.textContent = op === 'confirm' ? 'Cambios aplicados.' : 'Propuesta descartada.';
					if (op === 'confirm') { $(root).trigger('nfprompt:applied', [done.applied]); }
				}).catch(function (e) {
					actions.textContent = '';
					actions.appendChild(el('span', 'nfprompt-error', e.message));
				});
			}
			yes.addEventListener('click', function () { finish('confirm'); });
			no.addEventListener('click', function () { finish('discard'); });
			actions.appendChild(yes);
			actions.appendChild(no);
			box.appendChild(actions);
		}
		function ask() {
			var text = input.value.trim();
			if (busy || !text) { return; }
			if (window.nfSpeech) { nfSpeech.stopListening(true); }
			busy = send.disabled = true;
			input.value = '';
			message('nfprompt-user', text);
			var wait = message('', 'Pensando…');
			post({op: 'ask', message: text}).then(function (r) {
				wait.remove();
				var box = message('nfprompt-ai', r.answer);
				if (r.table && r.table.rows.length) {
					box.appendChild(table(r.table.columns, r.table.rows));
					if (r.table.truncated) { box.appendChild(el('small', '', 'Se muestran las primeras ' + r.table.rows.length + ' filas.')); }
				}
				if (r.proposal) { proposal(box, r); }
				if (o.speak && window.nfSpeech && nfSpeech.supported && r.answer) {
					var listen = el('button', 'button small flat');
					listen.type = 'button';
					listen.title = 'Escuchar';
					listen.setAttribute('aria-label', 'Escuchar');
					listen.setAttribute('data-nf-speak', r.answer);
					listen.setAttribute('data-lang', o.lang);
					listen.appendChild(el('span', 'mif-volume-high'));
					box.appendChild(listen);
				}
				log.scrollTop = log.scrollHeight;
				$(root).trigger('nfprompt:answer', [r]);
			}).catch(function (e) {
				wait.remove();
				message('nfprompt-error', e.message);
				if (!input.value) { input.value = text; }
			}).then(function () {
				busy = send.disabled = false;
				input.focus();
			});
		}
		send.addEventListener('click', ask);
		input.addEventListener('keydown', function (e) {
			// isComposing: Enter que acepta una sugerencia del teclado (acentos, chino, japonés).
			if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(); }
		});
		root.querySelector('.nfprompt-reset').addEventListener('click', function () {
			if (busy) { return; }
			post({op: 'reset'}).then(function () { log.textContent = ''; }).catch(function (e) { message('nfprompt-error', e.message); });
		});
	};
})();
