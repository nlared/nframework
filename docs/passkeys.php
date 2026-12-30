<?php
require 'common.php';
?>
<div class="container">
	<?= docHeader('Llaves de acceso (passkeys)', '<code>nfWebAuthn</code> permite entrar con huella, rostro, PIN o una llave física en lugar de la contraseña, con <a href="https://developer.mozilla.org/es/docs/Web/API/Web_Authentication_API" target="_blank" rel="noopener">WebAuthn</a> (FIDO2). El servidor solo guarda una llave pública, y el navegador no la usa en un sitio falso.') ?>

	<h3>Estado en este sitio</h3>
	<div class="card p-4">
		<table class="table compact m-0">
			<tbody>
				<tr><td>Activadas (Admin → Sitio)</td><td><?= nfWebAuthn::enabled() ? 'Sí' : 'No' ?></td></tr>
				<tr><td>Dominio de las llaves (<code>nfWebAuthn::rpId()</code>)</td><td><code><?= htmlspecialchars(nfWebAuthn::rpId() ?: 'falta $config[\'url\']') ?></code></td></tr>
				<tr><td>Se pueden usar en esta página (<code>available()</code>)</td><td><?= nfWebAuthn::available() ? 'Sí' : 'No' ?></td></tr>
				<tr><td>Usted tiene alguna (<code>hasPasskeys()</code>)</td><td><?= nfWebAuthn::hasPasskeys((array) $user->info) ? 'Sí' : 'No' ?></td></tr>
			</tbody>
		</table>
		<p class="mb-0"><a href="/account/security">Administrar mis llaves</a></p>
	</div>

	<h3>Activarlas</h3>
	<ol>
		<li>Instale la dependencia <code>web-auth/webauthn-lib</code> (Admin → Actualizar framework → Composer).</li>
		<li>En Admin → Sitio escriba la <b>URL pública</b> y marque <b>Permitir llaves de acceso</b>. También se puede en <code>config.php</code>: <code>'webauthn' => true</code>.</li>
		<li>El sitio debe abrirse con <b>HTTPS</b> y un certificado que el navegador acepte; solo <code>localhost</code> funciona sin él.</li>
	</ol>

	<h3>Cómo funciona</h3>
	<ul>
		<li><b>Registrar:</b> en <code>/account/security</code>, o en <code>/account/twofa-setup</code> cuando el 2FA es obligatorio. Antes se confirma la identidad: con una llave o el código de la app si la cuenta ya tiene 2FA, o con la contraseña. La confirmación vale 10 minutos.</li>
		<li><b>Entrar sin contraseña:</b> el botón de <code>/account/login</code>. No pide código: el dispositivo ya verificó a la persona.</li>
		<li><b>Segundo paso:</b> quien tiene una llave también tiene 2FA. Al entrar con contraseña u OAuth, <code>/account/twofa</code> pide la llave, el código (si tiene app) o la llave de recuperación.</li>
		<li><b>Exigirlas:</b> Admin → Sitio o Admin → Usuarios pueden pedir que se entre con llave de acceso (<a href="user.php">Usuarios</a>, «Inicio de sesión obligatorio»).</li>
		<li><b>Recuperación:</b> con el primer factor se genera una llave de recuperación que se muestra una vez. Usarla borra la app y <b>todas</b> las llaves de acceso. Un administrador hace lo mismo en Admin → Usuarios → «Restablecer 2FA».</li>
		<li><b>Cambio de dominio:</b> las llaves solo sirven en el dominio donde se registraron. Si cambia la URL pública dejan de contar como 2FA y hay que registrar otras. En multisitio cada sitio tiene las suyas.</li>
	</ul>

	<h3>Usarlas desde el código</h3>
	<?= docCode(<<<'PHP'
<?php
// Botón para entrar en una página propia (registra el JS; al terminar va a donde iría /account/login).
if (nfWebAuthn::available()) {
    echo nfWebAuthn::button('login', 'Entrar con llave de acceso');
}

// ¿Tiene segundo factor?
$dosFactores = !empty($user->twofa_secret) || nfWebAuthn::hasPasskeys($user->info);

// Inicio de sesión propio: pide la llave o el código si el usuario los tiene.
$_SESSION['user'] = (string) $id;
nfTwofaChallenge($_SESSION['user']);

// Exigir que el usuario confirme que es él antes de algo delicado.
if (!nfWebAuthn::confirmed($user->info)) {
    header('Location: /account/security');
    exit();
}

nfWebAuthn::all($user->_id);      // sus llaves: name, rp, created_at, last_used, backupStatus...
nfWebAuthn::remove($user->_id);   // borra todas
PHP) ?>

	<h3>Seguridad</h3>
	<ul>
		<li>Cada reto es aleatorio, vale 5 minutos, sirve una vez y queda ligado a la sesión, la operación y el usuario.</li>
		<li>Se comprueban firma, origen exacto, dominio, verificación del usuario y contador (un contador que retrocede indica una llave clonada).</li>
		<li>El dominio y el origen salen de <code>$config['url']</code>, nunca de la cabecera <code>Host</code>.</li>
		<li>No se pide el modelo del dispositivo (<code>attestation: none</code>).</li>
		<li>Las rutas usan token CSRF y límite de intentos.</li>
	</ul>
</div>
