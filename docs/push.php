<?php
require 'common.php';

// Demostración: enviarse una notificación a uno mismo.
if ($nframework->isAjax()) {
	if (!csrfValidate()) {
		$result = ['error' => 'Formulario caducado, recargue la página.'];
	} elseif (!$user->isLoggedIn()) {
		$result = ['error' => 'Inicie sesión para recibir notificaciones.'];
	} elseif (($_POST['op'] ?? '') === 'probar') {
		if (!nflogAttempt('pushdoc:' . $user->_id, 5, 900)) {
			$result = ['error' => 'Demasiadas pruebas seguidas; espere 15 minutos.'];
		} else {
			$r = nfPush::send($user->_id, [
				'title' => 'Hola desde docs/push.php',
				'body' => 'Enviada a las ' . date('H:i:s') . '. Tóquela para volver a esta página.',
				'url' => '/docs/push.php',
				'tag' => 'nf-docs',
				'count' => 1,
			], ['urgency' => 'high', 'ttl' => 300]);
			$result = $r['sent'] > 0
				? ['error' => false, 'ids' => ['pushEstado' => 'Enviada a ' . $r['sent'] . ' dispositivo(s).']]
				: ['error' => 'Ningún dispositivo la recibió: active las notificaciones con el botón.'];
		}
	}
	return;
}
?>
<div class="container">
	<?= docHeader('Notificaciones push', '<code>nfPush</code> envía avisos al navegador o a la aplicación instalada (PWA) aunque el sitio esté cerrado, con <a href="https://developer.mozilla.org/es/docs/Web/API/Push_API" target="_blank" rel="noopener">Web Push</a> y llaves VAPID. No requiere Firebase ni cuentas externas: el servidor envía directo al servicio push de cada navegador (Google, Mozilla, Apple, Microsoft).') ?>

	<h3>En vivo</h3>
	<div class="card p-4">
		<?php if ($user->isLoggedIn()) { ?>
			<?= secureform() ?>
				<p class="d-flex flex-wrap gap-2 m-0">
					<?= nfPush::button('button') ?>
					<button class="button primary secureop" value="probar"><span class="mif-paper-plane"></span>&nbsp;Enviarme una notificación</button>
				</p>
				<p class="text-small fg-gray mb-0" id="pushEstado">Primero active las notificaciones en este dispositivo; después envíese una. Estado: <b id="pushState">…</b></p>
			</form>
			<script>
			$(function () {
				function estado() { $('#pushState').text(window.nfPush ? nfPush.state() : 'sin main.js'); }
				setTimeout(estado, 800);
				$(document).on('click', '.js-push-btn', function () { setTimeout(estado, 1500); });
				window.addEventListener('nf:push', function (e) { notify('Llegó con la página abierta', e.detail.body || ''); });
			});
			</script>
		<?php } else { ?>
			<p class="m-0"><a href="/account/login">Inicie sesión</a> para probar: las suscripciones son de un usuario.</p>
		<?php } ?>
	</div>

	<h3>Cómo funciona</h3>
	<ol>
		<li>La plantilla enlaza <code>/nf.webmanifest</code> (aplicación instalable) y <code>/main.js</code>, que registra el service worker <code>/sw.js</code>.</li>
		<li>Las llaves VAPID se generan solas la primera vez y quedan en <code>configs/{_id:'site'}.notifications</code>; el contacto se edita en Admin → Sitio → Notificaciones push. Para compartirlas entre servidores defínalas en <code>config.php</code> (<code>notifications</code> → <code>publicKey</code>, <code>privateKey</code>, <code>subject</code>).</li>
		<li>El usuario toca el botón (<code>nfPush::button()</code>, que ya está en el menú del usuario y en <code>/account/notifications</code>): el navegador pide permiso y la suscripción se guarda en la colección <code>endpoints</code>, una por dispositivo, ligada al usuario y a la sesión.</li>
		<li>El código del sitio llama <code>nfPush::send()</code> o <code>nfPush::queue()</code>; <code>/sw.js</code> muestra la notificación y al tocarla enfoca la ventana del sitio (o la abre) en <code>url</code>.</li>
		<li>Al cerrar sesión (o cerrar esa sesión desde <code>/account/sessions</code>) el dispositivo deja de recibir. Las suscripciones que el servicio push declara vencidas (404/410) se borran al enviar; si el navegador la renueva, <code>/sw.js</code> la actualiza solo.</li>
	</ol>

	<h3>Enviar</h3>
	<?= docCode(<<<'PHP'
<?php
// A uno o varios usuarios (ObjectId o texto): todos sus dispositivos suscritos.
$r = nfPush::send($pedido['owner'], [
    'title' => 'Pedido listo',            // vacío = nombre del sitio
    'body'  => 'Folio ' . $pedido['folio'],
    'url'   => '/pedidos/ver.php?_id=' . $pedido['_id'],   // ruta del sitio (no abre otros dominios)
    'tag'   => 'pedido-' . $pedido['_id'],                  // reemplaza a la anterior con el mismo tag
    'count' => $pendientes,                                 // número en el ícono de la app (0 lo quita)
]);
// $r = ['sent' => 2, 'failed' => 0, 'removed' => 1, 'errors' => []]

// Recomendado desde una página: se encola (nfPushJob, cola default) y la petición no espera a los servicios push.
nfPush::queue($idsDeUsuarios, ['title' => 'Aviso', 'body' => 'Hay una actualización', 'url' => '/avisos']);

// Opciones: ttl (segundos que el servicio guarda el mensaje si el dispositivo está apagado; 1 día por omisión),
// urgency (very-low|low|normal|high) y topic (solo el último mensaje con el mismo topic espera en el servicio).
nfPush::send($id, 'Texto simple: es el cuerpo', ['ttl' => 600, 'urgency' => 'high']);

// Solo a ciertos dispositivos (_id de endpoints, p. ej. de nfPush::devices($userId)).
nfPush::sendToDevices([$idDispositivo], ['title' => 'Prueba']);
PHP) ?>
	<table class="table compact">
		<thead><tr><th>Clave del mensaje</th><th></th></tr></thead>
		<tbody>
			<tr><td><code>title</code>, <code>body</code></td><td>Texto (máx. 120 y 1000 caracteres). Hace falta uno de los dos.</td></tr>
			<tr><td><code>url</code></td><td>Página que se abre al tocarla: ruta del sitio (<code>/x</code>). Por omisión <code>/</code>.</td></tr>
			<tr><td><code>icon</code>, <code>image</code>, <code>badge</code></td><td>Ícono (por omisión el logo de 192 px), imagen grande y figura monocroma para la barra de Android. Rutas del sitio o https.</td></tr>
			<tr><td><code>tag</code></td><td>Agrupa: una nueva con el mismo tag reemplaza a la anterior (y vuelve a sonar).</td></tr>
			<tr><td><code>count</code></td><td>Número en el ícono de la aplicación instalada (Badging API); 0 lo quita.</td></tr>
			<tr><td><code>requireInteraction</code>, <code>silent</code></td><td>Que no se oculte sola / sin sonido ni vibración.</td></tr>
			<tr><td><code>data</code></td><td>Arreglo libre que reciben las páginas abiertas en el evento <code>nf:push</code>.</td></tr>
		</tbody>
	</table>
	<p>El mensaje cifrado no puede pasar de unos 4 KB: <code>nfPush::message()</code> recorta el cuerpo y lanza <code>InvalidArgumentException</code> si aun así no cabe. Mande un id en <code>url</code> o <code>data</code>, no el documento.</p>

	<h3>Navegador</h3>
	<?= docCode(<<<'PHP'
<?= nfPush::button('button primary') ?>   <!-- activar/desactivar en este dispositivo; '' para invitados -->
PHP) ?>
	<?= docCode(<<<'JS'
nfPush.state();          // 'subscribed' | 'unsubscribed' | 'denied' | 'install' (iOS sin instalar) | 'unsupported'
nfPush.subscribe();      // desde un clic: pide permiso y registra (Promise<bool>)
nfPush.unsubscribe();
nfPush.clearBadge();     // quita el número del ícono de la app, p. ej. al ver la bandeja
window.addEventListener('nf:push', function (e) {   // llegó una con el sitio abierto
    console.log(e.detail.title, e.detail.data);
});
JS, 'javascript') ?>

	<h3>Desde el panel</h3>
	<p><a href="/admin/push/">Admin → Notificaciones</a> envía un mensaje (título, texto, enlace, imagen, tag, número en el ícono, urgencia y vigencia) a:</p>
	<ul>
		<li><b>Usuarios</b> o <b>grupos</b> elegidos: todos sus dispositivos suscritos.</li>
		<li><b>Dispositivos</b> concretos (<code>nfPush::sendToDevices()</code>).</li>
		<li><b>Todos los suscritos</b>.</li>
		<li><b>Filtro con IA</b>: un <a href="tablefia.php"><code>TablefIA</code></a> sobre <code>users</code> (con sus grupos y dispositivos; contraseñas, sesiones y tokens ocultos) convierte «usuarios del grupo ventas con Android» en una consulta. Se envía a los usuarios que liste (columna <code>_id</code>); el servidor valida y ejecuta de nuevo la consulta guardada al enviar. Requiere un proveedor en Admin → IA.</li>
	</ul>
	<p>Antes de enviar muestra cuántos usuarios y dispositivos alcanzará. Hasta 300 dispositivos se envía en la misma petición y se ve el resultado; con más, se encola en lotes (<code>nfPushJob</code>, cola <code>default</code>). Cada envío queda en la colección <code>nfpushlog</code> y en el historial de la página.</p>

	<h3>iPhone y iPad</h3>
	<p>Safari en iOS/iPadOS 16.4 o posterior solo da notificaciones a la <b>aplicación agregada a la pantalla de inicio</b> (Compartir → «Agregar a pantalla de inicio»), no a la pestaña de Safari. Por eso el botón dice «Agregue el sitio a la pantalla de inicio…» en Safari y se activa al abrir la app. El sitio necesita HTTPS y el manifest enlazado (<code>$nframework->manifest</code>, por omisión <code>/nf.webmanifest</code>; <code>''</code> si el sitio enlaza el suyo).</p>

	<h3>Seguridad</h3>
	<ul>
		<li>Solo se aceptan endpoints de los servicios push de los navegadores (<code>nfPush::PUSH_HOSTS</code>; agregue otros en <code>notifications.hosts</code>): el endpoint lo manda el navegador y el servidor hace un POST a esa dirección.</li>
		<li><code>/account/push</code> pide sesión y token CSRF (el botón lo trae en <code>data-csrf</code>). La renovación desde el service worker no tiene token: demuestra que es el mismo navegador con el endpoint anterior.</li>
		<li>Si la llave privada se filtra: Admin → Sitio → «Generar llaves nuevas» (borra todas las suscripciones; cada usuario vuelve a activarlas).</li>
		<li>Instale GMP o BCMath en PHP: sin ellas cifrar cada mensaje es mucho más lento (Admin → Sistema lo avisa).</li>
	</ul>
</div>
