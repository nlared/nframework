/* Pruebas de nframework/js/speech.js con un speechSynthesis simulado. Las ejecuta tests/Unit/SpeechTest.php;
   directo: node tests/js/speech.test.js */
'use strict';
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../nframework/js/speech.js'), 'utf8');

function load({supported = true, voices = [], ready = true, dictation = false} = {}) {
	const env = {spoken: [], cancels: 0, listeners: {click: [], keydown: [], DOMContentLoaded: []}, target: null, now: 0, voiceEvents: new Set()};
	const synth = {
		speaking: false, pending: false,
		getVoices: () => (ready ? voices : []),
		speak(u) { env.spoken.push(u); this.speaking = true; },
		cancel() { env.cancels++; this.speaking = false; },
		pause() {}, resume() {},
		addEventListener: (n, f) => env.voiceEvents.add(f),
		removeEventListener: (n, f) => env.voiceEvents.delete(f)
	};
	const window = supported ? {speechSynthesis: synth, SpeechSynthesisUtterance: function (text) { this.text = text; }} : {};
	if (dictation) {
		window.webkitSpeechRecognition = function () {
			env.rec = this;
			this.start = () => { this.started = true; };
			this.stop = this.abort = () => this.onend();
		};
	}
	window.Event = function (type) { this.type = type; };
	window.toast = (text) => { env.toast = text; };
	const document = {
		readyState: 'loading',
		querySelectorAll: () => env.dictateButtons || [],
		addEventListener: (n, f) => env.listeners[n].push(f),
		querySelector: () => env.target
	};
	vm.runInNewContext(source, {window, document, setTimeout, clearTimeout, Date: {now: () => env.now},
		console: {warn() {}, error() {}}});
	env.window = window;
	env.synth = synth;
	env.loadVoices = () => { ready = true; [...env.voiceEvents].forEach((f) => f()); };
	env.last = () => env.spoken[env.spoken.length - 1];
	env.end = () => { const u = env.last(); synth.speaking = false; u.onstart(); u.onend(); };
	env.fail = (error) => { synth.speaking = false; env.last().onerror({error}); };
	env.click = (button) => env.listeners.click.forEach((f) => f({target: {closest: (s) => (button && ('data-nf-dictate' in button.attrs) === s.includes('dictate') ? button : null)}}));
	return env;
}
function fakeButton(attrs) {
	return {attrs, active: false, getAttribute: (k) => attrs[k] ?? null, setAttribute: (k, v) => { attrs[k] = v; },
		classList: {add() { this.on = true; }, remove() { this.on = false; }, contains() { return this.on; }, on: false},
		hasAttribute: (k) => k in attrs, style: {}};
}
const es = {name: 'Mónica', lang: 'es-ES', voiceURI: 'monica'};
const mx = {name: 'Paulina', lang: 'es_MX', voiceURI: 'paulina'};
const en = {name: 'Samantha', lang: 'en-US', voiceURI: 'samantha'};

const tests = {
	'speak(texto, callback) sigue funcionando'() {
		const e = load();
		const calls = [];
		e.window.speak('Hola', (err) => calls.push(err));
		assert.equal(e.last().text, 'Hola');
		assert.equal(e.last().lang, 'es-MX');
		e.end();
		assert.deepEqual(calls, [undefined]);
	},
	'las lecturas se encolan en orden'() {
		const e = load();
		e.window.speak('uno'); e.window.speak('dos');
		assert.equal(e.spoken.length, 1);
		e.end();
		assert.equal(e.last().text, 'dos');
	},
	'elige la voz por nombre, idioma exacto o mismo idioma'() {
		const e = load({voices: [en, es, mx]});
		e.window.speak('a'); assert.equal(e.last().voice, mx); assert.equal(e.last().lang, 'es-MX'); e.end();
		e.window.speak('b', {voice: 'Mónica'}); assert.equal(e.last().voice, es); e.end();
		e.window.speak('c', {lang: 'en-GB'}); assert.equal(e.last().voice, en); e.end();
		e.window.speak('d', {lang: 'fr-FR'}); assert.equal(e.last().voice, undefined); assert.equal(e.last().lang, 'fr-FR');
	},
	'espera las voces si se pidió una por nombre'() {
		const e = load({voices: [mx], ready: false});
		e.window.speak('a', {voice: 'Paulina'});
		assert.equal(e.spoken.length, 0);
		e.loadVoices();
		assert.equal(e.last().voice, mx);
	},
	'limita velocidad, tono y volumen'() {
		const e = load();
		e.window.speak('a', {rate: 99, pitch: -1, volume: 'x'});
		assert.deepEqual([e.last().rate, e.last().pitch, e.last().volume], [10, 0, 1]);
	},
	'parte los textos largos sin perder contenido y avisa una vez'() {
		const e = load();
		const text = ('Una frase de prueba con total de 3.5 pesos. '.repeat(20) + 'x'.repeat(450)).trim();
		let calls = 0;
		e.window.speak(text, () => calls++);
		while (e.window.nfSpeech.isSpeaking()) { e.end(); }
		assert.ok(e.spoken.length > 4);
		assert.ok(e.spoken.every((u) => u.text.length <= 200));
		assert.equal(e.spoken.map((u) => u.text).join('').replace(/ /g, ''), text.replace(/ /g, ''));
		assert.equal(calls, 1);
	},
	'bloqueado por el navegador: reintenta al interactuar'() {
		const e = load();
		const errors = [];
		for (let i = 1; i <= 3; i++) { e.window.speak('t' + i, (err) => errors.push(err)); }
		e.fail('not-allowed');
		assert.ok(e.window.nfSpeech.isBlocked());
		for (let i = 4; i <= 7; i++) { e.window.speak('t' + i, (err) => errors.push(err)); }
		assert.deepEqual(errors.map((x) => x.error), ['not-allowed', 'not-allowed']);
		e.click();
		assert.equal(e.last().text, 't3');
	},
	'lectura ignorada sin aviso: se reintenta al interactuar'() {
		const e = load();
		e.window.speak('a');
		e.synth.speaking = false; e.now = 5000;
		e.click();
		assert.equal(e.spoken.length, 2);
		assert.equal(e.last().text, 'a');
	},
	'interrupt y cancel avisan a las lecturas descartadas'() {
		const e = load();
		const errors = [];
		e.window.speak('a', (err) => errors.push(err.error));
		const old = e.last();
		e.window.speak('b', {interrupt: true});
		assert.deepEqual(errors, ['canceled']);
		old.onerror({error: 'interrupted'});   // llega tarde: no debe afectar a la nueva
		assert.ok(e.window.nfSpeech.isSpeaking());
		e.window.nfSpeech.cancel();
		assert.ok(!e.window.nfSpeech.isSpeaking());
	},
	'un error no detiene la cola'() {
		const e = load();
		e.window.speak('a', () => { throw new Error('callback'); }); e.window.speak('b');
		e.fail('synthesis-failed');
		assert.equal(e.last().text, 'b');
	},
	'botón: lee, y al repetir detiene'() {
		const e = load();
		const b = fakeButton({'data-nf-speak': 'Hola', 'data-rate': '1.5'});
		e.click(b);
		assert.equal(e.last().text, 'Hola'); assert.equal(e.last().rate, 1.5); assert.ok(b.classList.on);
		e.click(b);
		assert.ok(!b.classList.on); assert.ok(!e.window.nfSpeech.isSpeaking()); assert.equal(e.spoken.length, 1);
		e.target = {innerText: 'Contenido'};
		const c = fakeButton({'data-nf-speak-target': '#x'});
		e.click(c); assert.equal(e.last().text, 'Contenido');
		e.click(b); assert.ok(!c.classList.on); assert.ok(b.classList.on);
		e.end(); assert.ok(!b.classList.on);
	},
	'dictado: agrega al texto del campo y sustituye los resultados parciales'() {
		const e = load({dictation: true});
		const events = [];
		e.target = {value: 'Hola ', dispatchEvent: (ev) => events.push(ev.type)};
		const b = fakeButton({'data-nf-dictate': '#x', 'data-lang': 'en-US'});
		e.window.speak('leyendo');
		e.click(b);
		assert.ok(e.rec.started && b.classList.on && e.window.nfSpeech.isListening());
		assert.ok(!e.window.nfSpeech.isSpeaking());
		assert.equal(e.rec.lang, 'en-US');
		const r = (text, isFinal) => Object.assign([{transcript: text}], {isFinal});
		e.rec.onresult({results: [r('bue', false)]});
		e.rec.onresult({results: [r('buenos días', true), r(' a todos', false)]});
		assert.equal(e.target.value, 'Hola buenos días a todos');
		e.click(b);
		assert.ok(!b.classList.on && !e.window.nfSpeech.isListening());
		assert.deepEqual(events, ['input', 'input', 'change']);
		e.rec.onresult({results: [r('tarde', true)]});   // después de terminar no debe escribir
		assert.equal(e.target.value, 'Hola buenos días a todos');
	},
	'dictado: sin permiso de micrófono avisa'() {
		const e = load({dictation: true});
		e.target = {value: '', dispatchEvent() {}};
		const b = fakeButton({'data-nf-dictate': '#x'});
		e.click(b);
		e.rec.onerror({error: 'not-allowed'}); e.rec.onend();
		assert.ok(/micrófono/.test(e.toast)); assert.ok(!b.classList.on);
	},
	'dictado: sin soporte oculta los botones'() {
		const e = load();
		const b = fakeButton({'data-nf-dictate': '#x'});
		e.dictateButtons = [b];
		e.listeners.DOMContentLoaded.forEach((f) => f());
		assert.equal(b.hidden, true);
		let error;
		e.window.nfSpeech.listen({onend: (x) => { error = x; }});
		assert.equal(error, 'not-supported');
	},
	'sin soporte avisa al callback'() {
		const e = load({supported: false});
		let error;
		e.window.speak('a', (err) => { error = err.error; });
		assert.equal(error, 'not-supported');
		assert.equal(e.window.nfSpeech.supported, false);
		e.window.nfSpeech.cancel();
	}
};
for (const [name, test] of Object.entries(tests)) {
	try { test(); } catch (e) { console.error('FALLA: ' + name + '\n' + e.stack); process.exitCode = 1; }
}
if (!process.exitCode) { console.log(Object.keys(tests).length + ' pruebas correctas'); }
