<?php
require 'common.php';

if ($nframework->isAjax()) {
	if (!csrfValidate()) {
		$result = ['error' => 'Formulario caducado, recargue la página.'];
	} elseif (($_POST['op'] ?? '') === 'turno') {
		$result = ['error' => false, 'js' => nfSpeakJs('Turno ' . random_int(1, 99) . ', pase a la ventanilla 3', ['interrupt' => true])];
	}
	return;
}
?>
<div class="container">
	<?= docHeader('Voz: lectura y dictado', '<code>speak()</code> y <code>nfSpeech</code> leen texto con las voces del navegador (<a href="https://developer.mozilla.org/es/docs/Web/API/SpeechSynthesis" target="_blank" rel="noopener">Web Speech API</a>). No requiere servicios ni llaves, y ya está cargado en toda página con <code>usecommon</code>.') ?>

	<h3>Probar</h3>
	<textarea id="vozTexto" data-role="textarea">Hola, esto es nframework. Este texto se lee con la voz que elija.</textarea>
	<div class="row mt-2">
		<div class="cell-md-6"><label for="vozVoz">Voz</label><select id="vozVoz" class="w-100"><option value="">Automática (es-MX)</option></select></div>
		<div class="cell-md-3"><label for="vozVel">Velocidad</label><input id="vozVel" type="range" min="0.5" max="2" step="0.1" value="1" class="w-100"></div>
		<div class="cell-md-3"><label for="vozTono">Tono</label><input id="vozTono" type="range" min="0" max="2" step="0.1" value="1" class="w-100"></div>
	</div>
	<p>
		<button type="button" class="button primary" id="vozLeer"><span class="mif-volume-high"></span> Leer</button>
		<button type="button" class="button" onclick="nfSpeech.pause()">Pausar</button>
		<button type="button" class="button" onclick="nfSpeech.resume()">Continuar</button>
		<button type="button" class="button" onclick="nfSpeech.cancel()">Detener</button>
		<span id="vozEstado"></span>
	</p>
	<script>
	$(function () {
		if (!nfSpeech.supported) { $('#vozEstado').text('Este navegador no admite texto a voz.'); return; }
		nfSpeech.voices().then(function (voces) {
			voces.forEach(function (v) { $('#vozVoz').append($('<option>').val(v.name).text(v.name + ' (' + v.lang + ')')); });
			if (!voces.length) { $('#vozEstado').text('El sistema no tiene voces instaladas.'); }
		});
		$('#vozLeer').on('click', function () {
			$('#vozEstado').text('Leyendo…');
			speak($('#vozTexto').val(), {voice: $('#vozVoz').val(), rate: $('#vozVel').val(), pitch: $('#vozTono').val(), interrupt: true},
				function (error) { $('#vozEstado').text(error ? 'Interrumpido: ' + error.error : 'Terminó'); });
		});
	});
	</script>

	<h3>Botones sin JavaScript</h3>
	<p id="vozParrafo">Un botón con <code>data-nf-speak-target</code> lee el contenido de otro elemento; al pulsarlo de nuevo se detiene.</p>
	<button type="button" class="button" data-nf-speak-target="#vozParrafo"><span class="mif-volume-high"></span> Escuchar el párrafo</button>
	<button type="button" class="button" data-nf-speak="Good morning" data-lang="en-US" data-rate="0.8">Good morning</button>
	<?= docCode(<<<'PHP'
<button type="button" class="button" data-nf-speak-target="#aviso">Escuchar</button>
<button type="button" class="button" data-nf-speak="<?= htmlspecialchars($texto) ?>" data-lang="en-US" data-rate="0.8">Listen</button>
<!-- También data-voice, data-pitch y data-volume. Mientras lee tiene la clase active y aria-pressed="true". -->
PHP) ?>

	<h3>Desde PHP</h3>
	<?= secureform() ?>
		<button class="button secureop" value="turno">Llamar un turno (AJAX)</button>
	</form>
	<?= docCode(<<<'PHP'
// Al terminar de cargar la página:
speak('Su turno es el 25');
speak('Your turn is 25', ['lang' => 'en-US', 'rate' => 0.9]);

// En una respuesta AJAX:
$result = ['error' => false, 'js' => nfSpeakJs('Turno ' . $turno, ['interrupt' => true])];
PHP) ?>

	<h3>Desde JavaScript</h3>
	<?= docCode(<<<'JS'
speak('Hola');
speak('Hola', function (error) { /* terminó; error si no se pudo leer o se canceló */ });
speak('Hola', {rate: 1.2, interrupt: true}, function (error) { });

nfSpeech.defaults.lang = 'en-US';      // para toda la página
nfSpeech.voices('es').then(function (voces) { });   // voces instaladas de un idioma
nfSpeech.cancel(); nfSpeech.pause(); nfSpeech.resume();
nfSpeech.supported; nfSpeech.isSpeaking(); nfSpeech.isBlocked();
JS, 'javascript') ?>
	<table class="table compact">
		<thead><tr><th>Opción</th><th>Por defecto</th><th></th></tr></thead>
		<tbody>
			<tr><td><code>lang</code></td><td><code>es-MX</code></td><td>Idioma. Sin una voz de ese país se usa otra del mismo idioma.</td></tr>
			<tr><td><code>voice</code></td><td></td><td>Nombre de la voz. Cambian según el sistema y el navegador; si no existe se elige por idioma.</td></tr>
			<tr><td><code>rate</code></td><td>1</td><td>Velocidad, de 0.1 a 10.</td></tr>
			<tr><td><code>pitch</code></td><td>1</td><td>Tono, de 0 a 2.</td></tr>
			<tr><td><code>volume</code></td><td>1</td><td>Volumen, de 0 a 1.</td></tr>
			<tr><td><code>interrupt</code></td><td>false</td><td>Detener lo que se esté leyendo; si no, el texto espera su turno.</td></tr>
		</tbody>
	</table>

	<h3>Dictado</h3>
	<p>Un botón con <code>data-nf-dictate</code> escribe en el campo indicado lo que el usuario dice; al pulsarlo de nuevo, o al hacer una pausa, termina.</p>
	<div class="d-flex"><textarea id="dictado" data-role="textarea" placeholder="Pulse el micrófono y hable"></textarea>
	<button type="button" class="button ml-2" data-nf-dictate="#dictado" title="Dictar" aria-label="Dictar"><span class="mif-mic"></span></button></div>
	<?= docCode(<<<'JS'
<button type="button" class="button" data-nf-dictate="#notas" data-lang="es-MX">Dictar</button>
<!-- data-continuous: no termina con las pausas -->

nfSpeech.canListen;                    // false en Firefox: el botón se oculta solo
nfSpeech.listen({
    lang: 'es-MX',
    onresult: function (texto, final) { },
    onend: function (error) { }        // null si terminó bien; 'not-allowed', 'no-speech', 'network'...
});
nfSpeech.stopListening();
JS, 'javascript') ?>
	<p>Requiere HTTPS y permiso de micrófono. Chrome y Edge envían el audio a su servicio de reconocimiento: no lo use para datos que no deban salir del equipo. <a href="prompt.php"><code>nfPrompt</code></a> ya lo incluye.</p>

	<h3>Límites</h3>
	<ul>
		<li>Los navegadores pueden impedir el audio hasta que el usuario interactúa con la página. Lo pendiente (hasta 5 lecturas, las más recientes) se lee con el primer clic o tecla. En una pantalla de turnos, haga un clic al abrirla.</li>
		<li>Las voces las pone el dispositivo: algunos Linux no traen ninguna. Muestre siempre también el texto.</li>
		<li>Algunas voces (las «Google» de Chrome, por ejemplo) son remotas: el texto sale del equipo. Para datos sensibles elija una con <code>localService</code> en <code>true</code>.</li>
		<li>En Android, pausar puede equivaler a detener.</li>
	</ul>
</div>
