/* Texto a voz con las voces del navegador (Web Speech API, speechSynthesis): speak() y nfSpeech.
   Botones sin JS: data-nf-speak="texto" o data-nf-speak-target="#selector". Ver docs/speech.php. */
(function () {
	'use strict';
	var synth = window.speechSynthesis;
	var supported = !!(synth && window.SpeechSynthesisUtterance);
	var MAX_CHARS = 200;      // Chrome corta las voces remotas a los ~15 s: los textos largos se leen por partes
	var MAX_BLOCKED = 5;      // lecturas que se conservan mientras el navegador no permite audio
	var STALE_MS = 2000;
	var VOICES_WAIT_MS = 1000;

	var queue = [];           // lecturas pendientes; la primera es la actual
	var utter = null;         // fragmento entregado al navegador (la referencia evita que Chrome pierda onend)
	var utterAt = 0;
	var started = false;
	var blocked = false;      // el navegador exige una interacción del usuario antes de hablar
	var waitingVoices = false;
	var activeButton = null;

	function split(text) {
		var parts = [], rest = String(text === null || text === undefined ? '' : text).replace(/\s+/g, ' ').trim();
		while (rest.length > MAX_CHARS) {
			var chunk = rest.slice(0, MAX_CHARS);
			var m = /^[\s\S]*[.!?…;:](?=\s)/.exec(chunk) || /^[\s\S]*,(?=\s)/.exec(chunk) || /^[\s\S]*(?=\s)/.exec(chunk);
			var cut = m && m[0].length ? m[0].length : MAX_CHARS;
			parts.push(rest.slice(0, cut));
			rest = rest.slice(cut).trim();
		}
		if (rest) { parts.push(rest); }
		return parts;
	}
	function langKey(lang) { return String(lang || '').replace('_', '-').toLowerCase(); }
	function voices(lang) {
		var list = supported ? Array.prototype.slice.call(synth.getVoices() || []) : [];
		var base = langKey(lang).split('-')[0];
		return base ? list.filter(function (v) { return langKey(v.lang).split('-')[0] === base; }) : list;
	}
	function findVoice(options) {
		if (options.voice) {
			var named = voices().filter(function (v) { return v.name === options.voice || v.voiceURI === options.voice; })[0];
			if (named) { return named; }
		}
		// Sin voz del idioma exacto (es-MX) se usa otra del mismo idioma (es-ES) en vez de la predeterminada.
		var same = voices(options.lang);
		return same.filter(function (v) { return langKey(v.lang) === langKey(options.lang); })[0] || same[0] || null;
	}
	function number(value, min, max) {
		value = parseFloat(value);
		return isFinite(value) ? Math.min(max, Math.max(min, value)) : 1;
	}
	function finish(job, error) {
		if (!job.callback) { return; }
		// Un error en el callback no debe detener la cola.
		try { if (error) { job.callback(error); } else { job.callback(); } } catch (e) { console.error(e); }
	}
	function next() {
		if (utter || blocked || waitingVoices || !queue.length) { return; }
		var job = queue[0];
		if (job.options.voice && !job.waited && !voices().length) {
			// Chrome carga las voces de forma asíncrona: sin esperarlas no se encontraría la pedida.
			job.waited = true;
			waitingVoices = true;
			var timer, resume = function () {
				clearTimeout(timer);
				synth.removeEventListener && synth.removeEventListener('voiceschanged', resume);
				waitingVoices = false;
				next();
			};
			timer = setTimeout(resume, VOICES_WAIT_MS);
			synth.addEventListener && synth.addEventListener('voiceschanged', resume);
			return;
		}
		var u = new window.SpeechSynthesisUtterance(job.parts[job.index]);
		var voice = findVoice(job.options);
		if (voice) { u.voice = voice; }
		u.lang = voice ? voice.lang.replace('_', '-') : job.options.lang;
		u.rate = number(job.options.rate, 0.1, 10);
		u.pitch = number(job.options.pitch, 0, 2);
		u.volume = number(job.options.volume, 0, 1);
		u.onstart = function () { if (u === utter) { started = true; } };
		u.onend = function () { if (u === utter) { advance(); } };
		u.onerror = function (e) {
			if (u !== utter) { return; }
			utter = null;
			if (e && e.error === 'not-allowed') {
				blocked = true;       // se conserva y se reintenta con la primera interacción
				trimBlocked();
				return;
			}
			queue.shift();
			finish(job, e || {type: 'error', error: 'synthesis-failed'});
			next();
		};
		utter = u;
		utterAt = Date.now();
		started = false;
		synth.speak(u);
	}
	function advance() {
		var job = queue[0];
		utter = null;
		job.index++;
		if (job.index >= job.parts.length) {
			queue.shift();
			finish(job);
		}
		next();
	}
	function trimBlocked() {
		while (queue.length > MAX_BLOCKED) { finish(queue.shift(), {type: 'error', error: 'not-allowed'}); }
	}
	function cancel() {
		var jobs = queue;
		queue = [];
		utter = null;
		if (supported) {
			synth.cancel();
			synth.resume();           // en Chrome la pausa sobrevive a cancel()
		}
		jobs.forEach(function (job) { finish(job, {type: 'error', error: 'canceled'}); });
	}
	/* speak(texto), speak(texto, callback), speak(texto, opciones) o speak(texto, opciones, callback) */
	function speak(text, options, callback) {
		if (typeof options === 'function') { callback = options; options = null; }
		var job = {parts: split(text), index: 0, callback: callback, options: Object.assign({}, nfSpeech.defaults, options || {})};
		if (!supported) {
			console.warn('Este navegador no admite texto a voz (speechSynthesis).');
			finish(job, {type: 'error', error: 'not-supported'});
			return;
		}
		if (job.options.interrupt) { cancel(); }
		if (!job.parts.length) { finish(job); return; }
		// Algunos navegadores no siempre avisan que terminaron: sin esto la cola quedaría detenida.
		if (utter && !synth.speaking && !synth.pending && Date.now() - utterAt > STALE_MS) {
			if (started) { advance(); } else { utter = null; }
		}
		queue.push(job);
		if (blocked) { trimBlocked(); }
		next();
	}
	function unlock() {
		if (blocked) {
			blocked = false;
		} else if (utter && !started && !synth.speaking && Date.now() - utterAt > STALE_MS) {
			utter = null;             // Safari ignora sin avisar lo que se pide antes de interactuar
			synth.cancel();
		}
		next();
	}

	function buttonText(button) {
		var selector = button.getAttribute('data-nf-speak-target');
		if (!selector) { return button.getAttribute('data-nf-speak'); }
		var target = document.querySelector(selector);
		if (!target) { return ''; }
		return 'value' in target && typeof target.value === 'string' ? target.value : (target.innerText || target.textContent);
	}
	function release(button) {
		if (activeButton !== button) { return; }
		activeButton = null;
		button.classList.remove('active');
		button.setAttribute('aria-pressed', 'false');
	}
	function toggle(button) {
		var stop = activeButton === button;
		cancel();                     // libera también el botón activo
		if (stop) { return; }
		var options = {};
		['lang', 'voice', 'rate', 'pitch', 'volume'].forEach(function (key) {
			var value = button.getAttribute('data-' + key);
			if (value) { options[key] = value; }
		});
		activeButton = button;
		button.classList.add('active');
		button.setAttribute('aria-pressed', 'true');
		speak(buttonText(button), options, function () { release(button); });
	}

	var nfSpeech = {
		supported: supported,
		defaults: {lang: 'es-MX', voice: '', rate: 1, pitch: 1, volume: 1, interrupt: false},
		speak: speak,
		cancel: cancel,
		pause: function () { if (supported) { synth.pause(); } },
		resume: function () { if (supported) { synth.resume(); } },
		isSpeaking: function () { return queue.length > 0; },
		isBlocked: function () { return blocked; },
		/* Promesa con las voces instaladas; lang = 'es' o 'es-MX' filtra por idioma. */
		voices: function (lang) {
			return new Promise(function (resolve) {
				if (!supported || voices().length || !synth.addEventListener) { resolve(voices(lang)); return; }
				var timer, done = function () {
					clearTimeout(timer);
					synth.removeEventListener('voiceschanged', done);
					resolve(voices(lang));
				};
				timer = setTimeout(done, VOICES_WAIT_MS);
				synth.addEventListener('voiceschanged', done);
			});
		}
	};
	window.nfSpeech = nfSpeech;
	window.speak = speak;

	if (supported) {
		synth.getVoices();            // inicia la carga de voces
		document.addEventListener('click', unlock, true);
		document.addEventListener('keydown', unlock, true);
	}
	document.addEventListener('click', function (e) {
		var button = e.target.closest && e.target.closest('[data-nf-speak], [data-nf-speak-target]');
		if (button) { toggle(button); }
	});
})();
