<?php

use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use OTPHP\TOTP;
use Endroid\QrCode\Writer\PngWriter;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require 'include.php';
$loader1 = new \Twig\Loader\FilesystemLoader(__DIR__ . '/templates');
$loader2 = new \Twig\Loader\FilesystemLoader(__DIR__ . '/templates/panda');
$loader3 = new \Twig\Loader\FilesystemLoader($nframework->include_path . '/i18n/' . $nframework->lang);
$loader = new \Twig\Loader\ChainLoader([$loader1, $loader2, $loader3]);
// Plantillas compiladas en la caché local: compilar en cada petición costaba ~20 ms.
// auto_reload las recompila cuando cambia el .html. $config['twig_cache'] = false la desactiva.
$twig = new \Twig\Environment($loader, [
	'cache' => (($config['twig_cache'] ?? true) !== false ? nfCacheDir('twig') : null) ?? false,
	'debug' => !empty($developermode),
	'auto_reload' => true,
]);

function replaceVarsAtUrl($url, $vars)
{
	foreach ($vars as $clave => $valor) {
		// Reemplaza {clave} por el valor codificado
		$url = str_replace("{" . $clave . "}", urlencode((string) $valor), $url);
	}
	return $url;
}

/**
 * Marca la sesión como autenticada (regenerando el id para evitar fijación de sesión), la cierra y devuelve
 * la URL a la que hay que ir: el destino guardado o el inicio correspondiente.
 */
function nfStartLogin(User $user): string
{
	session_regenerate_id(true);
	$_SESSION['user'] = $user->_id;
	unset($_SESSION['tmp_user']);
	$redir = $_SESSION['login_redirect'] ?? '';
	$_SESSION['login_redirect'] = '';
	session_write_close();
	if ($redir != '' && $redir != '/account/login.php' && $redir != '/account/login') {
		$redir = nfSafeRedirect($redir);
		if (strpos($redir, '/') !== 0) {
			$redir .= (str_contains($redir, '?') ? '&' : '?') . 'uid=' . encryptSessionId($user->_id, SESSION_KEY);
		}
		return $redir;
	}
	return $user->in('admins') ? '/admin/' : '/';
}

/**
 * Inicia la sesión del usuario (nfStartLogin()) y redirige.
 */
function nfCompleteLogin(User $user): void
{
	header('Location: ' . nfStartLogin($user));
	exit();
}

/**
 * Activa una llave de recuperación nueva y la devuelve para mostrarla una sola vez (se guarda su hash).
 */
function nfNewRecoveryKey(User $user): string
{
	$key = User::recoveryKeyGenerate();
	$user->twofa_recovery = User::recoveryKeyHash($key);
	return $key;
}

/**
 * Limita el tamaño de imágenes generadas dinámicamente para evitar agotar memoria/CPU.
 */
function nfClampImageSize($size, int $max = 2048): int
{
	return max(1, min($max, (int) $size));
}


//https://github.com/alexdodonov/mezon-router#routing--


$router = new \Mezon\Router\Router();

$router->addRoute('index', function ($route, $variables) {
	global $twig, $nframework, $config, $user;

	$header = nfPage('_header');
	$footer = nfPage('_footer');
	$parallax = nfPage('_parallax');

	$nframework->usecommon = true;

	$page = null;
	if (($config['homepagetype'] ?? '') == 'page') {
		$page = nfPage('_home');
		$nframework->metas['description'] = $page['description'] ?? null;
		$nframework->metas['title'] = $page['title'] ?? null;
		$nframework->metas['keywords'] = $page['keywords'] ?? null;
	}

	// Sitio sin portada (sin index.php, sin página '/' ni _home/_parallax en Admin → Páginas): bienvenida con
	// ligas a la documentación (la local si el document root tiene docs/) y al login.
	if (!is_file($_SERVER['DOCUMENT_ROOT'] . '/index.php') && nfPage('/') === null
		&& empty($page['html']) && empty($parallax['html'])) {
		$docsLocal = is_file($_SERVER['DOCUMENT_ROOT'] . '/docs/index.php');
		echo $twig->load('welcome.html')->render([
			'title' => $nframework->title,
			'docs_url' => $docsLocal ? '/docs/' : 'https://github.com/nlared/nframework/tree/master/docs',
			'docs_external' => !$docsLocal,
			'logged' => $user->isLoggedIn(),
			'admin' => $user->in('admins'),
			'username' => (string) $user->username,
		]);
		return;
	}

	$template = $twig->load('page.html');

	echo $template->render([
		'theme' => $config['theme'],
		'parallaxpage' => $parallax['html'] ?? null,
		'page' => $page['html'] ?? null,
		'header' => renderEmbeddedFunctions((string) ($header['html'] ?? '')),
		'footer' => $footer['html'] ?? null,
		'menu' => nfMetroMenu('_nav'),
		'route' => 'index.php'
	]);
}, 'GET');


$router->addRoute('/main.js', function (string $route, array $p) {
	global $twig, $config, $nframework;
	$js = $twig->load('main.js')->render([
		'publicKey' => nfPush::publicKey(),
	]);
	// Con ?v= (la URL que imprime el framework) el contenido no cambia nunca: un año en caché, sin revalidar.
	// Sin versión, 304 si no cambió.
	$versioned = ($_GET['v'] ?? null) === nfMainJsVersion();
	$nframework->serveContent($js, 'text/javascript; charset=utf-8', $versioned ? 31536000 : 0, $versioned);
}, 'GET');

/**
 * Imprime el formulario de /account/login con las formas de entrar que admite el sitio (User::loginOffer()).
 */
function nfLoginPage(string $msgError): void
{
	global $twig, $config, $nframework;
	$offer = User::loginOffer();
	$has = fn(string $method): bool => in_array($method, $offer['methods'], true);
	// Con un método obligatorio el botón se muestra aunque el registro esté cerrado: quien ya tiene cuenta lo necesita.
	$oauths = [];
	foreach (['google', 'facebook', 'microsoft'] as $provider) {
		$oauths[$provider] = !empty($config[$provider . '_oauth_client_enable']) && $has($provider)
			&& (!empty($config['canregister']) || $offer['restricted']);
	}
	$nframework->usecommon = true;
	echo $twig->load('login.html')->render([
		'nframework' => [
			'themeSwitcher' => $nframework->themeSwitcher()
		],
		'lng' => $nframework->language(),
		'config' => $config, //TODO: Solo pasar lo necesario
		'oauths' => $oauths,
		// La contraseña también hace falta para registrar la primera llave de acceso y para la llave de recuperación.
		'password' => $has('password') || $has('passkey'),
		'signup' => !empty($config['canregister']) && User::loginCanCreate('password'),
		'passkey' => $has('passkey') && nfWebAuthn::available() ? nfWebAuthn::button('login', (string) $nframework->language['passkey_login'], 'button info') : '',
		'msgError' => $msgError
	]);
}

$router->addRoute('/account/login', function (string $route, array $p) {
	global $config, $nframework;
	$msgError = '';
	if (!empty($_POST['login'])) {
		$login = $_POST['login'];
		$user = null;
		if (!nflogAttempt('login:' . $GLOBALS['ip'], 10, 900)) {
			$msgError = 'Demasiados intentos, intente más tarde.';
		} else {
			$user = User::authenticate($login['username'] ?? null, $login['password'] ?? null);
		}

		if ($user !== null && !empty($user->_id)) {
			nflogReset('login:' . $GLOBALS['ip']);
			// active === false: registrada por /account/signup y aún sin confirmar el correo.
			if ((!empty($user->disabled) && $user->disabled == true) || $user->active === false) {
				nfLoginPage('La cuenta no está activada.');
				exit();
			}

			if (!empty($user->twofa_secret) || nfWebAuthn::hasPasskeys($user->info)) {
				session_regenerate_id(true);
				$_SESSION['tmp_user'] = $user->_id;
				header('location: /account/twofa');
				exit();
			}
			nfCompleteLogin($user);
		}
		if ($msgError == '') {
			$msgError = 'Datos incorrectos';
		}
	}
	if (!empty($_GET['login_redirect']) && is_string($_GET['login_redirect'])) {
		$_SESSION['login_redirect'] = (string) decryptSessionId($_GET['login_redirect'], SESSION_KEY);
	}
	if (!empty($_SESSION['user'])) {
		$current = new User(['_id' => $_SESSION['user']]);
		if (!empty($current->_id)) {
			nfCompleteLogin($current);
		}
	}

	if ($msgError === '' && is_string($_SESSION['login_error'] ?? null)) {
		$msgError = $_SESSION['login_error'];
	}
	unset($_SESSION['login_error']);
	nfLoginPage($msgError);
}, ['GET', 'POST']);

$router->addRoute('/account/twofa', function (string $route, array $p) {
	global $twig, $config, $nframework;
	if (empty($_SESSION['tmp_user'])) {
		header('location: /account/login');
		exit();
	}
	$msgError = '';
	$code = is_string($_POST['code'] ?? null) ? trim($_POST['code']) : '';
	$recovery = is_string($_POST['recovery'] ?? null) ? trim($_POST['recovery']) : '';
	$user = new User([
		'_id' => $_SESSION['tmp_user']
	]);
	$hasPasskeys = nfWebAuthn::hasPasskeys($user->info);
	// Si debe entrar con llave de acceso, el código de la app no le sirve: solo se ofrecen la llave y la recuperación.
	$totp = !empty($user->twofa_secret)
		&& !($hasPasskeys && $user->loginMethodStatus() === 'denied' && in_array('passkey', $user->loginMethods(), true));
	if ($code !== '' || $recovery !== '') {
		if (!nflogAttempt('twofa:' . $GLOBALS['ip'], 10, 900)) {
			$msgError = 'Demasiados intentos, intente más tarde.';
		} elseif ($code !== '' && $totp && TOTP::create($user->twofa_secret)->verify((string) preg_replace('/\D/', '', $code))) {
			nfCompleteLogin($user);
		} elseif ($recovery !== '' && (!empty($user->twofa_secret) || $hasPasskeys) && User::recoveryKeyMatches($recovery, $user->twofa_recovery)) {
			// La llave es de un solo uso: se borra junto con el 2FA (también las llaves de acceso, que pudieron
			// perderse con el teléfono) y el usuario lo vuelve a configurar.
			unset($user->twofa_recovery);
			unset($user->twofa_secret);
			nfWebAuthn::remove((string) $user->_id);
			error_log('nframework 2FA: ' . $user->username . ' entró con su llave de recuperación desde ' . $GLOBALS['ip']);
			$_SESSION['login_redirect'] = '/account/security?recovered=1';
			nfCompleteLogin($user);
		} else {
			$msgError = $recovery !== '' ? 'Llave de recuperación incorrecta' : 'Código incorrecto';
		}
	}

	$nframework->usecommon = true;
	$template = $twig->load('twofa.html');
	echo $template->render([
		'nframework' => [
			'themeSwitcher' => $nframework->themeSwitcher()
		],
		'totp' => $totp,
		'passkey' => $hasPasskeys ? nfWebAuthn::button('twofa', (string) $nframework->language['passkey_use'], 'button success') : '',
		'msgError' => $msgError,
		'lng' => $nframework->language(),
	]);
}, ['GET', 'POST']);


/**
 * Variables de las plantillas passkeyadd.html y security.html: si se ofrecen llaves de acceso, si falta confirmar
 * la identidad y con qué, y (con $list) las llaves del usuario.
 *
 * @param User $user usuario con sesión
 * @param bool $list incluye las llaves registradas
 * @return array<string, mixed>
 */
function nfPasskeyView(User $user, bool $list = false): array
{
	global $nframework;
	$lng = $nframework->language;
	$available = nfWebAuthn::available();
	$confirmed = nfWebAuthn::confirmed($user->info);
	if ($available) {
		nfWebAuthn::assets();
	}
	$fmt = fn($d) => $d instanceof MongoDB\BSON\UTCDateTime ? $d->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i') : '';
	return [
		'passkeys' => $available,
		'confirmed' => $confirmed,
		'confirmMethods' => $confirmed ? [] : nfWebAuthn::confirmMethods($user->info),
		'passkeyConfirm' => $available ? nfWebAuthn::button('confirm', (string) $lng['passkey_confirm'], 'button success') : '',
		'passkeyAdd' => $available ? nfWebAuthn::button('register', (string) $lng['passkey_add'], 'button success') : '',
		'passkeyRows' => !$list || !nfWebAuthn::enabled() ? [] : array_map(fn($d) => [
			'id' => (string) $d['_id'],
			'name' => (string) ($d['name'] ?? ''),
			'synced' => !empty($d['backupStatus']),
			'other' => $d['rp'] !== nfWebAuthn::rpId() ? (string) $d['rp'] : '',
			'since' => $fmt($d['created_at'] ?? null),
			'last' => $fmt($d['last_used'] ?? null),
		], nfWebAuthn::all((string) $user->_id)),
	];
}

/**
 * Llaves de acceso (nfWebAuthn, /nframework/js/webauthn.js). Responde JSON a {op, CSRFToken, ...}:
 *  - login-options / login: entrar sin contraseña (invitado).
 *  - twofa-options / twofa: segundo paso, con el usuario pendiente en $_SESSION['tmp_user'].
 *  - confirm-options / confirm, confirm-code, confirm-password: confirmar la identidad del usuario con sesión.
 *  - register-options / register: agregar una llave (requiere haber confirmado).
 */
$router->addRoute('/account/webauthn', function (string $route, array $p) {
	global $user, $ip;
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	$reply = function (int $code, array $data) {
		http_response_code($code);
		echo json_encode($data);
	};
	$text = fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
	$op = $text('op');
	if (!nfWebAuthn::available()) {
		$reply(404, ['error' => 'Las llaves de acceso no están disponibles en este sitio.']);
		return;
	}
	if (!csrfValidate()) {
		$reply(403, ['error' => 'Formulario caducado, recargue la página.']);
		return;
	}
	$tooMany = ['error' => 'Demasiados intentos, intente más tarde.'];
	try {
		if ($op === 'login-options') {
			$reply(200, ['options' => nfWebAuthn::startAssertion('login')]);
			return;
		}
		if ($op === 'login' || $op === 'twofa' || $op === 'twofa-options') {
			$tmp = $op === 'login' ? '' : (string) ($_SESSION['tmp_user'] ?? '');
			if ($op !== 'login' && $tmp === '') {
				$reply(401, ['error' => 'La sesión caducó, entre de nuevo.']);
				return;
			}
			if ($op === 'twofa-options') {
				$reply(200, ['options' => nfWebAuthn::startAssertion('twofa', $tmp)]);
				return;
			}
			if (!nflogAttempt('webauthn:' . $ip, 10, 900)) {
				$reply(429, $tooMany);
				return;
			}
			$account = new User(['_id' => nfWebAuthn::finishAssertion($op, $text('credential'), $tmp)]);
			if (!$account->isLoggedIn() || !empty($account->disabled) || $account->active === false) {
				$reply(403, ['error' => 'La cuenta no está activada.']);
				return;
			}
			nflogReset('webauthn:' . $ip);
			User::loginMethodAdd((string) $account->_id, 'passkey');
			$reply(200, ['redirect' => nfStartLogin($account)]);
			return;
		}

		if (!$user->isLoggedIn()) {
			$reply(401, ['error' => 'La sesión caducó, entre de nuevo.']);
			return;
		}
		$id = (string) $user->_id;
		if ($op === 'confirm-options') {
			$reply(200, ['options' => nfWebAuthn::startAssertion('confirm', $id)]);
		} elseif (in_array($op, ['confirm', 'confirm-code', 'confirm-password'], true)) {
			if (!nflogAttempt('security:' . $id, 10, 900)) {
				$reply(429, $tooMany);
				return;
			}
			$methods = nfWebAuthn::confirmMethods($user->info);
			if ($op === 'confirm') {
				nfWebAuthn::finishAssertion('confirm', $text('credential'), $id);
			} elseif ($op === 'confirm-code') {
				$code = (string) preg_replace('/\D/', '', $text('code'));
				if (!in_array('code', $methods, true) || strlen($code) !== 6 || !TOTP::createFromSecret((string) $user->twofa_secret)->verify($code, null, 15)) {
					throw new RuntimeException('Código incorrecto. Escriba el código que muestra su app de autenticación.');
				}
			} elseif (!in_array('password', $methods, true) || !nfPasswordVerify($text('password'), $user->password)) {
				throw new RuntimeException('Contraseña incorrecta.');
			}
			nflogReset('security:' . $id);
			nfWebAuthn::confirm($id);
			$reply(200, ['ok' => true]);
		} elseif ($op === 'register-options' || $op === 'register') {
			if (!nfWebAuthn::confirmed($user->info)) {
				$reply(403, ['error' => 'Confirme su identidad para agregar una llave de acceso. Recargue la página.']);
			} elseif ($op === 'register-options') {
				$reply(200, ['options' => nfWebAuthn::startRegistration($user)]);
			} else {
				$first = empty($user->twofa_secret) && !nfWebAuthn::hasPasskeys($user->info);
				nfWebAuthn::finishRegistration($user, $text('credential'), User::describeAgent((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
				// La sesión que registró la llave ya demostró quién es: puede seguir administrando.
				nfWebAuthn::confirm($id);
				User::loginMethodAdd($id, 'passkey');
				$redir = (string) ($_SESSION['login_redirect'] ?? '');
				$_SESSION['login_redirect'] = '';
				$out = ['redirect' => nfSafeRedirect($redir !== '' && !str_starts_with($redir, '/account/') ? $redir : '/account/security')];
				if ($first) {
					$out['recovery'] = nfNewRecoveryKey($user);
				}
				$reply(200, $out);
			}
		} else {
			$reply(400, ['error' => 'Operación no válida.']);
		}
	} catch (RuntimeException $e) {
		// Los errores de MongoDB también son RuntimeException, y su mensaje no es para el usuario.
		if ($e instanceof MongoDB\Driver\Exception\Exception) {
			throw $e;
		}
		$reply(400, ['error' => $e->getMessage()]);
	}
}, 'POST');

/**
 * Activación de la verificación en dos pasos (TOTP) del usuario con sesión. El secreto vive en la sesión
 * hasta que el usuario escribe un código válido; solo entonces se guarda en twofa_secret. include.php
 * envía aquí a quien la tiene obligatoria (Admin → Sitio / Usuarios) y todavía no la activó.
 */
$router->addRoute('/account/twofa-setup', function (string $route, array $p) {
	global $twig, $config, $nframework, $user;
	$user->requireAuth();
	$done = static function () {
		$redir = (string) ($_SESSION['login_redirect'] ?? '');
		$_SESSION['login_redirect'] = '';
		header('Location: ' . nfSafeRedirect($redir !== '' && !str_starts_with($redir, '/account/') ? $redir : '/'));
		exit();
	};
	if (!empty($user->twofa_secret)) {
		$done();
	}
	// Quien ya tiene llaves de acceso confirma con una antes de agregar otro factor.
	if (nfWebAuthn::hasPasskeys($user->info) && !nfWebAuthn::confirmed($user->info)) {
		header('Location: /account/security');
		exit();
	}
	if (empty($_SESSION['twofa_setup']) || !is_string($_SESSION['twofa_setup'])) {
		// 20 bytes (160 bits, lo que recomienda RFC 4226): 32 caracteres, cómodos de capturar a mano.
		$_SESSION['twofa_setup'] = TOTP::generate(null, 20)->getSecret();
	}
	$totp = TOTP::createFromSecret($_SESSION['twofa_setup']);
	$totp->setLabel((string) $user->username);
	$totp->setIssuer((string) ($config['title'] ?? nfSiteHost()));

	$msgError = '';
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$code = is_string($_POST['code'] ?? null) ? preg_replace('/\D/', '', $_POST['code']) : '';
		if (!csrfValidate()) {
			$msgError = 'Formulario caducado, intente de nuevo.';
		} elseif (!nflogAttempt('twofasetup:' . $user->_id, 10, 900)) {
			$msgError = 'Demasiados intentos, intente más tarde.';
		} elseif (strlen($code) === 6 && $totp->verify($code, null, 15)) {
			$user->twofa_secret = $_SESSION['twofa_setup'];
			unset($_SESSION['twofa_setup']);
			nflogReset('twofasetup:' . $user->_id);
			// Llave de recuperación: se muestra una sola vez; se guarda solo su hash.
			$key = nfNewRecoveryKey($user);
			$redir = (string) ($_SESSION['login_redirect'] ?? '');
			$_SESSION['login_redirect'] = '';
			$nframework->usecommon = true;
			echo $twig->load('recoverykey.html')->render([
				'nframework' => ['themeSwitcher' => $nframework->themeSwitcher()],
				'lng' => $nframework->language(),
				'key' => $key,
				'activated' => true,
				'continue' => nfSafeRedirect($redir !== '' && !str_starts_with($redir, '/account/') ? $redir : '/account/security'),
			]);
			return;
		} else {
			$msgError = 'Código incorrecto. Revise que la hora del teléfono sea la correcta.';
		}
	}

	$qr = (new PngWriter())->write(new Endroid\QrCode\QrCode($totp->getProvisioningUri()));
	$nframework->usecommon = true;
	echo $twig->load('twofasetup.html')->render([
		'nframework' => ['themeSwitcher' => $nframework->themeSwitcher()],
		'lng' => $nframework->language(),
		'qr' => $qr->getDataUri(),
		'secret' => trim(chunk_split($_SESSION['twofa_setup'], 4, ' ')),
		'required' => $user->twofaPending(),
		'csrf' => csrfToken('/account/twofa-setup'),
	] + nfPasskeyView($user) + [
		'msgError' => $msgError,
	]);
}, ['GET', 'POST']);

/**
 * Registro de la primera llave de acceso de quien solo puede entrar con ella (User::loginMethodStatus() = enroll).
 * include.php lo envía aquí hasta que la registra.
 */
$router->addRoute('/account/passkey-setup', function (string $route, array $p) {
	global $twig, $nframework, $user;
	$user->requireAuth();
	if ($user->loginMethodStatus() !== 'enroll') {
		header('Location: /account/security');
		exit();
	}
	$nframework->usecommon = true;
	echo $twig->load('passkeysetup.html')->render([
		'nframework' => ['themeSwitcher' => $nframework->themeSwitcher()],
		'lng' => $nframework->language(),
	] + nfPasskeyView($user));
}, 'GET');

/**
 * Seguridad de la cuenta: estado del 2FA, activarlo (/account/twofa-setup), desactivarlo si no es obligatorio
 * y generar una llave de recuperación nueva. Desactivar y regenerar piden un código vigente de la app o haber
 * confirmado la identidad (nfWebAuthn::confirmed()), igual que agregar o eliminar llaves de acceso.
 */
$router->addRoute('/account/security', function (string $route, array $p) {
	global $twig, $config, $nframework, $user;
	$user->requireAuth();
	$totp = !empty($user->twofa_secret);
	$hasPasskeys = nfWebAuthn::hasPasskeys($user->info);
	$msgError = '';
	$msgOk = !empty($_GET['recovered'])
		? 'Entró con su llave de recuperación: se desactivó la verificación en dos pasos. Actívela de nuevo para generar otra llave.'
		: '';

	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
		$code = is_string($_POST['code'] ?? null) ? (string) preg_replace('/\D/', '', $_POST['code']) : '';
		if (!csrfValidate()) {
			$msgError = 'Formulario caducado, intente de nuevo.';
		} elseif ($op === 'pkrename' && nfWebAuthn::enabled()) {
			nfWebAuthn::rename((string) $user->_id, is_string($_POST['id'] ?? null) ? $_POST['id'] : '', is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
			$msgOk = 'Nombre guardado.';
		} elseif ($op === 'pkdelete' && nfWebAuthn::enabled()) {
			$id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
			$usable = array_column(nfWebAuthn::all((string) $user->_id, nfWebAuthn::rpId()), '_id');
			if (!nfWebAuthn::confirmed($user->info)) {
				$msgError = 'Confirme su identidad para eliminar una llave de acceso.';
			} elseif ($user->twofaRequired() && !$totp && $usable === [$id]) {
				$msgError = 'La verificación en dos pasos es obligatoria para su cuenta: agregue otra llave o una app de autenticación antes de eliminar esta.';
			} elseif ($id !== '' && nfWebAuthn::remove((string) $user->_id, $id) > 0) {
				$user = new User(['_id' => $user->_id]);
				$hasPasskeys = nfWebAuthn::hasPasskeys($user->info);
				if (!$totp && !$hasPasskeys) {
					unset($user->twofa_recovery);
				}
				$msgOk = 'Llave de acceso eliminada. Bórrela también de su dispositivo o gestor de contraseñas.';
			}
		} elseif (!in_array($op, ['recovery', 'disable'], true) || (!$totp && ($op === 'disable' || !$hasPasskeys))) {
			$msgError = 'Operación no válida.';
		} elseif (!nflogAttempt('security:' . $user->_id, 10, 900)) {
			$msgError = 'Demasiados intentos, intente más tarde.';
		} elseif (!nfWebAuthn::confirmed($user->info)
			&& (!$totp || strlen($code) !== 6 || !TOTP::createFromSecret((string) $user->twofa_secret)->verify($code, null, 15))) {
			$msgError = !$totp ? 'Confirme su identidad con su llave de acceso.' : 'Código incorrecto. Escriba el código que muestra su app de autenticación.';
		} elseif ($op === 'recovery') {
			nflogReset('security:' . $user->_id);
			$key = nfNewRecoveryKey($user);
			$nframework->usecommon = true;
			echo $twig->load('recoverykey.html')->render([
				'nframework' => ['themeSwitcher' => $nframework->themeSwitcher()],
				'lng' => $nframework->language(),
				'key' => $key,
				'activated' => false,
				'continue' => '/account/security',
			]);
			return;
		} elseif ($user->twofaRequired() && !$hasPasskeys) {
			$msgError = 'La verificación en dos pasos es obligatoria para su cuenta; no se puede desactivar.';
		} else {
			nflogReset('security:' . $user->_id);
			unset($user->twofa_secret);
			$totp = false;
			if (!$hasPasskeys) {
				unset($user->twofa_recovery);
			}
			$msgOk = $hasPasskeys ? 'Se quitó la app de autenticación; sus llaves de acceso siguen activas.' : 'Se desactivó la verificación en dos pasos.';
		}
	}

	$nframework->usecommon = true;
	echo $twig->load('security.html')->render([
		'nframework' => ['themeSwitcher' => $nframework->themeSwitcher()],
		'lng' => $nframework->language(),
		'active' => $totp || $hasPasskeys,
		'totp' => $totp,
		'hasPasskeys' => $hasPasskeys,
		'required' => $user->twofaRequired(),
		'hasRecovery' => !empty($user->twofa_recovery),
		'csrf' => csrfToken('/account/security'),
		'msgError' => $msgError,
		'msgOk' => $msgOk,
	] + nfPasskeyView($user, true) + [
	]);
}, ['GET', 'POST']);

$router->addRoute('/account/signup', function (string $route, array $p) {
	global $twig, $config, $nframework, $m;
	if (!User::loginCanCreate('password')) {
		header('Location: /account/login');
		exit();
	}
	$lng = $nframework->language();
	$msgError = '';
	if (!empty($_POST['signup']) && is_array($_POST['signup'])) {
		$signup = array_map(fn($v) => is_string($v) ? $v : '', $_POST['signup'] + ['username' => '', 'name' => '', 'password' => '', 'confirmpassword' => '']);
		if (!nflogAttempt('signup:' . $GLOBALS['ip'], 5, 3600)) {
			$msgError = 'Demasiados intentos, intente más tarde.';
		} elseif ($signup['password'] != $signup['confirmpassword']) {
			$msgError = 'Las contraseñas no coinciden';
		} elseif (strlen($signup['password']) < NF_PASSWORD_MIN_LENGTH) {
			$msgError = $lng['password_too_short'];
		} elseif (empty($signup['username']) || !filter_var($signup['username'], FILTER_VALIDATE_EMAIL)) {
			$msgError = 'Debe indicar un email válido';
		} else {
			$username = strtolower(trim($signup['username']));
			// Sin distinguir mayúsculas: las cuentas anteriores pueden estar guardadas con mayúsculas.
			$user = new User([
				'username' => new MongoDB\BSON\Regex('^' . preg_quote($username, '/') . '$', 'i'),
			]);
			if (!empty($user->_id)) {
				$msgError = 'Ya existe un usuario con ese email';
			} else {
				$token = bin2hex(random_bytes(16));
				$nuser = User::create([
					'username' => $username,
					'name' => trim($signup['name']),
					'password' => $signup['password'],
					'active' => false,
					'created_at' => time(),
					'updated_at' => time(),
					'sessions' => [],
					'activatetoken' => hash('sha256', $token),
					'activatetokenexp' => time() + (60 * 60 * 24),
				]);
				try {
					$mail = nfMailer();
					$mail->addAddress($nuser->username, $nuser->name);
					$link = 'https://' . nfSiteHost() . '/account/activate?token=' . $token . '&user=' . $nuser->_id;
					$name = htmlspecialchars((string) $nuser->name, ENT_QUOTES, 'UTF-8');
					$mail->Subject = $lng['activate_account_subject'];
					$mail->Body    = str_replace(['{name}', '{link}'], [$name, htmlspecialchars($link, ENT_QUOTES, 'UTF-8')], $lng['activate_account_body']);
					$mail->AltBody = str_replace(['{name}', '{link}'], [(string) $nuser->name, $link], $lng['activate_account_altbody']);
					$mail->send();
					$msgError = $lng['activate_account_sent'];
				} catch (Exception $e) {
					error_log('nframework signup mail: ' . $e->getMessage());
					$msgError = $lng['activate_account_error'];
				}
			}
		}
	}
	$nframework->usecommon = true;
	$template = $twig->load('signup.html');
	echo $template->render([
		'nframework' => [
			'themeSwitcher' => $nframework->themeSwitcher()
		],
		'lng' => $nframework->language(),
		'msgError' => $msgError
	]);
}, ['GET', 'POST']);


$router->addRoute('/account/forgot', function (string $route, array $p) {
	global $twig, $config, $nframework, $m;
	$lng = $nframework->language();
	if (!empty($_POST['login']['username']) && is_string($_POST['login']['username'])) {
		$username = trim($_POST['login']['username']);
		$user = null;
		if (nflogAttempt('forgot:' . $GLOBALS['ip'], 5, 3600)) {
			$user = new User([
				'username' => new MongoDB\BSON\Regex('^' . preg_quote($username, '/') . '$', 'i'),
			]);
		}
		// Mismo mensaje exista o no el usuario, para no permitir enumerar cuentas.
		$msgError = $lng['reset_password_sent'];
		if ($user !== null && !empty($user->_id) && $user->username !== 'guest') {
			$token = bin2hex(random_bytes(16));
			$user->resettoken = hash('sha256', $token);
			$user->resettokenexp = time() + (60 * 60);
			try {
				$mail = nfMailer();
				$mail->addAddress($user->username, (string) $user->name);
				$vars = ['host' => nfSiteHost(), 'token' => $token, 'user' => $user->_id];
				$mail->Subject = $lng['reset_password_subject'];
				$mail->Body    = str_replace('{name}', htmlspecialchars((string) $user->name, ENT_QUOTES, 'UTF-8'), replaceVarsAtUrl($lng['reset_password_body'], $vars));
				$mail->AltBody = str_replace('{name}', (string) $user->name, replaceVarsAtUrl($lng['reset_password_altbody'], $vars));
				$mail->send();
			} catch (Exception $e) {
				error_log('nframework reset mail: ' . $e->getMessage());
			}
		}
	} else {
		$msgError = $lng['must_provide_username'];
	}
	$nframework->usecommon = true;
	$template = $twig->load('forgot.html');
	echo $template->render([
		'nframework' => [
			'themeSwitcher' => $nframework->themeSwitcher()
		],
		'lng' => $lng,
		'msgError' => $msgError
	]);
}, ['GET', 'POST']);

$router->addRoute('/account/reset', function (string $route, array $p) {
	global $twig, $config, $nframework;
	$lng = $nframework->language();
	$msgError = '';
	if (!empty($_GET['token']) && is_string($_GET['token']) && isValidObjectId($_GET['user'] ?? null)) {
		// Los valores se fuerzan a string: un arreglo como token[$ne]=x permitiría saltarse la validación.
		$user = new User([
			'_id' => toMongoId($_GET['user']),
			'resettoken' => hash('sha256', $_GET['token']),
			'resettokenexp' => ['$gt' => time()]
		]);
		if (!empty($user->_id)) {
			$password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
			$confirm = is_string($_POST['confirmpassword'] ?? null) ? $_POST['confirmpassword'] : '';
			if ($password !== '' && $confirm !== '') {
				if ($password !== $confirm) {
					$msgError = $lng['passwords_do_not_match'];
				} elseif (strlen($password) < NF_PASSWORD_MIN_LENGTH) {
					$msgError = $lng['password_too_short'];
				} else {
					$user->password = nfPasswordHash($password);
					$user->resettoken = null;
					$user->resettokenexp = null;
					$user->sessions = [];
					header('location: /account/login');
					exit();
				}
			}
		} else {
			$msgError = $lng['invalid_token'];
		}
	} else {
		$msgError = $lng['no_token_provided'];
	}

	$nframework->usecommon = true;
	$template = $twig->load('reset.html');
	echo $template->render([
		'nframework' => [
			'themeSwitcher' => $nframework->themeSwitcher()
		],
		'lng' => $lng,
		'msgError' => $msgError
	]);
}, ['GET', 'POST']);
$router->addRoute('/account/activate/', function (string $route, array $p) {
	global $twig, $config, $nframework, $javas;
	$nframework->usecommon = true;
	$msgError = '';
	if (!empty($_GET['token']) && is_string($_GET['token']) && isValidObjectId($_GET['user'] ?? null)) {
		// token se fuerza a string: token[$ne]=x iniciaría sesión como cualquier usuario.
		// Se acepta el token con hash (actual) o en claro (enlaces enviados antes del cambio).
		$user = new User([
			'_id' => toMongoId($_GET['user']),
			'activatetoken' => ['$in' => [hash('sha256', $_GET['token']), $_GET['token']]],
			'activatetokenexp' => ['$gt' => time()],
		]);
		if (!empty($user->_id)) {
			$user->activatetoken = null;
			$user->activatetokenexp = null;
			$user->active = true;
			session_regenerate_id(true);
			$_SESSION['user'] = $user->_id;
			User::loginMethodAdd((string) $user->_id, 'password');   // la eligió al registrarse
			session_write_close();
			header('location: /');
			exit();
		} else {
			$user = new User([
				'_id' => toMongoId($_GET['user']),
			]);
			if (!empty($user->_id) && empty($user->activatetoken)) {
				$msgError = 'La cuenta ya está activada';
				$javas->addjs(
					<<<addjs
let timeLeft = 10;
        const timerElement = document.getElementById('timer');

        const countdown = setInterval(() => {
            timeLeft--;
            timerElement.textContent = timeLeft;
            if (timeLeft <= 0) {
                clearInterval(countdown);
                window.location.href = "/"; // Change to your target URL
            }
        }, 1000);
addjs
				);
			} else {
				$msgError = 'Token inválido o caducado';
			}
		}
	} else {
		$msgError = 'No token provided';
	}
	$nframework->usecommon = true;
	$template = $twig->load('messages.html');
	echo $template->render([
		'nframework' => [
			'themeSwitcher' => $nframework->themeSwitcher()
		],
		'lng' => $nframework->language(),
		'msgError' => $msgError
	]);
}, ['GET']);

$router->addRoute('/account/totp-setup', function ($route, $arg) {
	global $user, $m, $config, $nframework;
	$user->requireAuth();

	// Genera el secreto y guárdalo en la base de datos del usuario
	if (empty($user->totp_secret)) {
		$totp = TOTP::create();
		$secret = $totp->getSecret();
		$user->totp_secret = $secret;
		//$user->save();
	} else {
		$secret = $user->totp_secret;
		$totp = TOTP::create($secret);
	}

	$totp->setLabel($user->username);
	$totp->setIssuer($config['title']);
	$uri = $totp->getProvisioningUri();

	// Genera el QR
	$qr = new Endroid\QrCode\QrCode($uri);
	$writer = new PngWriter();
	$result = $writer->write($qr);

	header('Content-Type: image/png');
	echo $result->getString();
}, 'GET');


/**
 * Datos comunes de las plantillas de /account: idioma, selector de tema, token CSRF y mensajes.
 *
 * @param string $action ruta del formulario (para el token CSRF)
 * @param array<string, mixed> $vars variables propias de la página
 * @return array<string, mixed>
 */
function nfAccountView(string $action, array $vars = []): array
{
	global $nframework;
	$nframework->usecommon = true;
	return $vars + [
		'nframework' => ['themeSwitcher' => $nframework->themeSwitcher()],
		'lng' => $nframework->language(),
		'csrf' => csrfToken($action),
		'msgError' => '',
		'msgOk' => '',
	];
}

/**
 * Centro de la cuenta: enlaces a perfil, contraseña, seguridad, sesiones y (admins) panel.
 */
$nfAccountHome = function (string $route, array $p) {
	global $twig, $user;
	$user->requireAuth();
	echo $twig->load('account.html')->render(nfAccountView('/account/', [
		'username' => (string) $user->username,
		'name' => (string) ($user->name ?? ''),
		'avatar' => $user->gravatar(120, 120) . '?v=' . (int) ($user->picture_updated ?? 0),
		'twofa' => !empty($user->twofa_secret) || nfWebAuthn::hasPasskeys($user->info),
		'sessions' => count((array) $user->sessions),
		'admin' => $user->in('admins'),
		// Solo si el crouter.php del sitio declara rutas con nfApi.
		'api' => nfApi::$routes > 0 && nfApiToken::canCreate($user),
		'push' => nfPush::publicKey() !== '',
	]));
};
$router->addRoute('/account', $nfAccountHome, 'GET');
$router->addRoute('/account/', $nfAccountHome, 'GET');

/**
 * Perfil: nombre visible y foto ({_id}.png en User::picturesDir(), 512×512).
 */
$router->addRoute('/account/profile', function (string $route, array $p) {
	global $twig, $user;
	$user->requireAuth();
	$msgError = '';
	$msgOk = '';
	$dir = User::picturesDir();
	$picture = $dir . '/' . $user->_id . '.png';
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
		if (!csrfValidate()) {
			$msgError = 'Formulario caducado, intente de nuevo.';
		} elseif ($op === 'save') {
			$name = is_string($_POST['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $_POST['name'])) : '';
			if (mb_strlen($name) > 120) {
				$msgError = 'El nombre admite como máximo 120 caracteres.';
			} else {
				$user->name = $name;
				$msgOk = 'Perfil guardado.';
			}
			$file = $_FILES['picture'] ?? null;
			if ($msgError === '' && is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
				if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size'] > 5 * 1048576) {
					$msgError = 'No se recibió la foto (máximo 5 MB).';
				} elseif (($virus = ClamAV::uploadError($file['tmp_name'], (string) $file['name'])) !== null) {
					$msgError = $virus;
				} elseif (@getimagesize($file['tmp_name']) === false) {
					$msgError = 'El archivo no es una imagen.';
				} elseif (!is_dir($dir) && !@mkdir($dir, 0775, true) || !is_writable($dir)) {
					error_log('nframework profile: no se puede escribir en ' . $dir);
					$msgError = 'El servidor no puede guardar fotos de perfil; avise al administrador.';
				} else {
					try {
						(new ImageManager(new GdDriver()))->decodePath($file['tmp_name'])->cover(512, 512)->save($picture);
						$user->picture_updated = time();
						$msgOk = 'Perfil y foto guardados.';
					} catch (Throwable $e) {
						$msgError = 'No se pudo procesar la imagen.';
					}
				}
			}
		} elseif ($op === 'deletepicture') {
			if (is_file($picture)) {
				@unlink($picture);
			}
			$user->picture_updated = time();
			$msgOk = 'Se quitó la foto.';
		}
	}
	echo $twig->load('profile.html')->render(nfAccountView('/account/profile', [
		'username' => (string) $user->username,
		'name' => (string) ($user->name ?? ''),
		'avatar' => $user->gravatar(160, 160) . '?v=' . (int) ($user->picture_updated ?? 0),
		'hasPicture' => is_file($picture),
		'msgError' => $msgError,
		'msgOk' => $msgOk,
	]));
}, ['GET', 'POST']);

/**
 * Cambio de contraseña. Pide la actual (salvo cuentas creadas por OAuth sin contraseña) y cierra las demás
 * sesiones del usuario.
 */
$router->addRoute('/account/password', function (string $route, array $p) {
	global $twig, $config, $user, $m;
	$user->requireAuth();
	$hasPassword = !empty($user->password);
	$msgError = '';
	$msgOk = '';
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$current = is_string($_POST['current'] ?? null) ? $_POST['current'] : '';
		$new = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
		$confirm = is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '';
		$mask = is_string($config['passwordmask'] ?? null) ? trim($config['passwordmask']) : '';
		if (!csrfValidate()) {
			$msgError = 'Formulario caducado, intente de nuevo.';
		} elseif (!nflogAttempt('cpassword:' . $user->_id, 10, 900)) {
			$msgError = 'Demasiados intentos, intente más tarde.';
		} elseif ($hasPassword && !nfPasswordVerify($current, $user->password)) {
			$msgError = 'La contraseña actual no es correcta.';
		} elseif ($new !== $confirm) {
			$msgError = 'Las contraseñas nuevas no coinciden.';
		} elseif (strlen($new) < NF_PASSWORD_MIN_LENGTH) {
			$msgError = 'La contraseña debe tener al menos ' . NF_PASSWORD_MIN_LENGTH . ' caracteres.';
		} elseif ($mask !== '' && @preg_match($mask, $new) === 0) {
			$msgError = 'La contraseña no cumple las reglas del sitio.';
		} else {
			nflogReset('cpassword:' . $user->_id);
			$user->password = nfPasswordHash($new);
			$closed = nfAccountCloseSessions($user, array_diff((array) $user->sessions, [session_id()]));
			$hasPassword = true;
			$msgOk = 'Contraseña cambiada.' . ($closed > 0 ? ' Se cerraron ' . $closed . ' sesión(es) en otros dispositivos.' : '');
		}
	}
	echo $twig->load('password.html')->render(nfAccountView('/account/password', [
		'hasPassword' => $hasPassword,
		'minLength' => NF_PASSWORD_MIN_LENGTH,
		'msgError' => $msgError,
		'msgOk' => $msgOk,
	]));
}, ['GET', 'POST']);

/**
 * Cierra sesiones del usuario (ver User::closeSessions()).
 *
 * @param User $user dueño de las sesiones
 * @param array<int, string> $ids ids de sesión que se cierran (solo se aceptan los que son del usuario)
 * @return int sesiones cerradas
 */
function nfAccountCloseSessions(User $user, array $ids): int
{
	return $user->closeSessions($ids);
}

/**
 * Sesiones abiertas: dispositivo, IP, inicio y último uso; cerrar una o todas las demás.
 */
$router->addRoute('/account/sessions', function (string $route, array $p) {
	global $twig, $config, $user, $m;
	$user->requireAuth();
	$msgError = '';
	$msgOk = '';
	$ids = array_values(array_filter((array) $user->sessions, 'is_string'));
	$alive = [];
	foreach ($m->{$config['sitedb']}->sessions->find(['_id' => ['$in' => $ids]], ['projection' => ['last_accessed' => 1]]) as $doc) {
		$alive[(string) $doc['_id']] = $doc['last_accessed'] ?? null;
	}
	// Las que ya expiraron se quitan de la lista del usuario.
	if (count($alive) < count($ids)) {
		nfAccountCloseSessions($user, array_diff($ids, array_keys($alive)));
		$ids = array_keys($alive);
	}

	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
		$token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
		if (!csrfValidate()) {
			$msgError = 'Formulario caducado, intente de nuevo.';
		} elseif ($op === 'others') {
			nfPush::forgetSessions(array_values(array_diff($ids, [session_id()])));
			$closed = nfAccountCloseSessions($user, array_diff($ids, [session_id()]));
			$msgOk = 'Se cerraron ' . $closed . ' sesión(es).';
		} elseif ($op === 'close') {
			foreach ($ids as $id) {
				if ($id !== session_id() && hash_equals(User::sessionToken($id), $token)) {
					nfPush::forgetSessions([$id]);
					nfAccountCloseSessions($user, [$id]);
					$msgOk = 'Sesión cerrada.';
				}
			}
		}
		$ids = array_values(array_filter((array) $user->sessions, 'is_string'));
	}

	$info = $m->{$config['sitedb']}->users->findOne(
		['_id' => toMongoId($user->_id)],
		['projection' => ['sessions_info' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
	)['sessions_info'] ?? [];
	$rows = [];
	foreach ($ids as $id) {
		$i = is_array($info[$id] ?? null) ? $info[$id] : [];
		$last = $alive[$id] ?? null;
		$since = $i['since'] ?? null;
		$rows[] = [
			'token' => User::sessionToken($id),
			'current' => $id === session_id(),
			'device' => User::describeAgent((string) ($i['agent'] ?? '')),
			'ip' => (string) ($i['ip'] ?? ''),
			'since' => $since instanceof MongoDB\BSON\UTCDateTime ? $since->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i') : '',
			'last' => $last instanceof MongoDB\BSON\UTCDateTime ? $last->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i') : '',
			'sort' => $last instanceof MongoDB\BSON\UTCDateTime ? (int) (string) $last : 0,
		];
	}
	usort($rows, fn($a, $b) => [$b['current'], $b['sort']] <=> [$a['current'], $a['sort']]);
	echo $twig->load('sessions.html')->render(nfAccountView('/account/sessions', [
		'rows' => $rows,
		'msgError' => $msgError,
		'msgOk' => $msgOk,
	]));
}, ['GET', 'POST']);
/**
 * Tokens de la API REST (nfApiToken): crear (se muestra una sola vez), ver último uso y revocar. Los scopes
 * que se ofrecen son los que declara el crouter.php del sitio con nfApi.
 */
$router->addRoute('/account/apitokens', function (string $route, array $p) {
	global $twig, $user, $nframework;
	$user->requireAuth();
	$lng = $nframework->language;
	$allowed = nfApiToken::canCreate($user);
	$known = nfApi::scopes();
	$msgError = '';
	$msgOk = '';
	$newToken = '';
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
		if (!csrfValidate()) {
			$msgError = $lng['form_expired'] ?? 'Formulario caducado, intente de nuevo.';
		} elseif ($op === 'revoke') {
			$n = nfApiToken::revoke($user->_id, is_string($_POST['id'] ?? null) ? $_POST['id'] : '');
			$msgOk = $n > 0 ? $lng['apitokens_revoked'] : '';
		} elseif ($op === 'create' && $allowed && nfApi::$routes > 0) {
			$name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
			$days = (int) (is_string($_POST['days'] ?? null) ? $_POST['days'] : 90);
			$scopes = nfApiToken::normalizeScopes(is_array($_POST['scopes'] ?? null) ? $_POST['scopes'] : [], $known);
			if ($name === '') {
				$msgError = $lng['apitokens_name_required'];
			} elseif (!in_array($days, nfApiToken::EXPIRATIONS, true)) {
				$msgError = $lng['apitokens_expires_invalid'];
			} elseif ($scopes === [] && $known !== []) {
				$msgError = $lng['apitokens_scopes_required'];
			} elseif (count(nfApiToken::forUser($user->_id)) >= 50) {
				$msgError = $lng['apitokens_too_many'];
			} else {
				$newToken = nfApiToken::create($user->_id, $name, $scopes, $days)['token'];
			}
		}
	}
	$fmt = fn($d) => $d instanceof MongoDB\BSON\UTCDateTime ? $d->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i') : '';
	$rows = array_map(fn($t) => [
		'id' => (string) $t['_id'],
		'name' => (string) ($t['name'] ?? ''),
		'hint' => (string) ($t['hint'] ?? ''),
		'scopes' => implode(', ', (array) ($t['scopes'] ?? [])),
		'created' => $fmt($t['created_at'] ?? null),
		'expires' => $fmt($t['expires_at'] ?? null),
		'expired' => !nfApiToken::usable($t),
		'last' => $fmt($t['last_used_at'] ?? null),
		'ip' => (string) ($t['last_ip'] ?? ''),
	], nfApiToken::forUser($user->_id));
	echo $twig->load('apitokens.html')->render(nfAccountView('/account/apitokens', [
		'rows' => $rows,
		'enabled' => nfApi::$routes > 0,
		'allowed' => $allowed,
		'scopes' => array_map(fn($s) => ['name' => $s, 'description' => nfApi::$scopes[$s] ?? ''], $known),
		'expirations' => nfApiToken::EXPIRATIONS,
		'newToken' => $newToken,
		'msgError' => $msgError,
		'msgOk' => $msgOk,
	]));
}, ['GET', 'POST']);



$router->addRoute('/account/logout', function (string $route, array $p) {
	global $twig, $config, $nframework, $user, $m;
	$tmp = (array)$user->sessions;
	//unset($tmp[session_id()]);
	$tmp = array_diff($tmp, [session_id()]);

	// Este dispositivo deja de recibir notificaciones push de la cuenta.
	nfPush::forgetSessions([session_id()]);
	$user->sessions = $tmp;
	if (!empty($user->_id) && preg_match('/^[A-Za-z0-9,\-]+$/', session_id())) {
		$m->{$config['sitedb']}->users->updateOne(['_id' => toMongoId($user->_id)], ['$unset' => ['sessions_info.' . session_id() => '']]);
	}

	unset($user);
	unset($_SESSION['user']);
	unset($_SESSION['emisor']);
	unset($_SESSION['primerinicio']);
	session_regenerate_id(true);
	if (session_status() == PHP_SESSION_NONE) {
		session_start();
	}
	session_destroy();
	header('Location: ' . nfSafeRedirect($_GET['to'] ?? '/'));
	exit();
}, ['GET', 'POST']);

$router->addRoute('/login-google/oauth', function (string $route, array $p) {
	global $twig, $config, $nframework, $m;
	require 'google/oauth.php';
}, ['GET', 'POST']);

$router->addRoute('/login-facebook/oauth', function (string $route, array $p) {
	global $twig, $config, $nframework, $m;
	require 'facebook/oauth.php';
}, ['GET', 'POST']);

$router->addRoute('/login-microsoft/oauth', function (string $route, array $p) {
	global $twig, $config, $nframework, $m;
	require 'ms/oauth.php';
}, ['GET', 'POST']);

$router->addRoute('/.well-known/microsoft-identity-association.json', function (string $route, array $p) {
	global $config;
	header('Content-Type: application/json; charset=utf-8');
	echo '{
  "associatedApplications": [
    {
      "applicationId": "' . $config['microsoft_oauth_client_id'] . '"
    }
  ]
}';
}, ['GET']);

// favicon.ico a partir del logo del sitio. Un favicon.ico en el document root lo entrega nginx antes de llegar aquí.
$router->addRoute('/favicon.ico', function (string $route, array $p) {
	global $nframework;
	$logo = nfLogoPath();
	if (!is_file($logo)) {
		http_response_code(404);
		return;
	}
	$dir = 'img/nf/config/';
	$dst = $dir . pathinfo($logo, PATHINFO_FILENAME) . '_favicon.ico';
	if (!file_exists($dst) || filemtime($dst) < filemtime($logo)) {
		if (!file_exists($dir)) {
			mkdir($dir, 0777, true);
		}
		$manager = new ImageManager(new GdDriver());
		$pngs = [];
		foreach ([16, 32, 48] as $size) {
			$pngs[$size] = (string) $manager->decodePath($logo)->cover($size, $size)->encode(new \Intervention\Image\Encoders\PngEncoder());
		}
		file_put_contents($dst, nfPngToIco($pngs));
	}
	$nframework->serveFile($dst, 'image/x-icon', 86400, true);
}, 'GET');

$router->addRoute('/robots.txt', function ($route, $variables) {
	global $_SERVER;
	header('Content-Type: text/plain');
	echo 'User-agent: *
Disallow: 
Disallow: /nframework/
Disallow: /account/
Sitemap: https://' . nfSiteHost() . '/sitemap.xml';
});


$router->addRoute('/sitemap.xml', function ($route, $variables) {
	global $m, $config;
	header("Content-type: text/xml; charset=utf-8");
	$urls = [];
	$base = 'https://' . nfSiteHost();
	foreach ($m->{$config['sitedb']}->pages->distinct('path') as $path) {
		if (!is_string($path) || $path === '' || $path[0] === '_') {
			continue;
		}
		$urls[] = '<url>
  <loc>' . htmlspecialchars($base . '/' . ltrim($path, '/'), ENT_XML1, 'UTF-8') . '</loc>
</url>';
	}
	echo '<?xml version="1.0" encoding="UTF-8"?>
<urlset
      xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
      xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:schemaLocation="http://www.sitemaps.org/schemas/sitemap/0.9
            http://www.sitemaps.org/schemas/sitemap/0.9/sitemap.xsd">
<!-- created by nframework5 -->
' . implode("\n", $urls) . '

</urlset>';
}, 'GET');


// Validación HTTP-01 de Let's Encrypt: el cliente ACME (certbot --webroot, acme.sh, ...) deja el
// token en $config['acme_challenge_dir'] y aquí solo se sirve. Sin esa opción responde 404.
$router->addRoute('/.well-known/acme-challenge/[s:filename]', function ($route, $variables) {
	global $config;
	$dir = rtrim((string) ($config['acme_challenge_dir'] ?? ''), '/');
	$file = (string) $variables['filename'];
	if ($dir === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $file) || !is_file($dir . '/' . $file)) {
		http_response_code(404);
		return;
	}
	header('Content-Type: text/plain');
	readfile($dir . '/' . $file);
}, 'GET');


$router->addRoute('/images/config/[i:size]/logo.png', function (string $route, array $p) {
	global $m, $config, $nframework;
	$logo = nfLogoPath();
	if (!is_file($logo)) {
		http_response_code(404);
		return;
	}
	$dir = 'img/nf/config/';
	$p['size'] = nfClampImageSize($p['size']);
	// Nombre distinto para el logo por omisión: al borrar el del sitio no se sirve la copia vieja.
	$dst = $dir . '/' . pathinfo($logo, PATHINFO_FILENAME) . '_' . $p['size'] . '.png';
	if (!file_exists($dst) || filemtime($dst) < filemtime($logo)) {
		if (!file_exists($dir)) {
			mkdir($dir, 0777, true);
		}
		$manager = new ImageManager(new GdDriver());
		$img = $manager->decodePath($logo);
		$img->cover($p['size'], $p['size']);
		$img->save($dst);
	}
	// El logo es igual para todos: el navegador y los proxies lo reutilizan un día.
	$nframework->serveFile($dst, 'image/png', 86400, true);
}, 'GET');

/**
 * Sirve la página $page de un PDF registrado en $_SESSION['frompdf'][$id] como imagen.
 * La imagen se guarda en $options['directory'] y se regenera si el PDF cambia; con
 * 'deletefile' se borra tras enviarla y con 'deletedirectory' se elimina la carpeta si queda vacía.
 */
function nfServePdfPage(string $id, int $width, int $page, string $format): void
{
	global $nframework;
	$formats = [
		'png' => [\Spatie\PdfToImage\Enums\OutputFormat::Png, 'image/png'],
		'jpg' => [\Spatie\PdfToImage\Enums\OutputFormat::Jpg, 'image/jpeg'],
		'webp' => [\Spatie\PdfToImage\Enums\OutputFormat::Webp, 'image/webp'],
		'avif' => [\Spatie\PdfToImage\Enums\OutputFormat::Png, 'image/avif'],
	];
	$options = $_SESSION['frompdf'][$id] ?? null;
	if (!is_array($options) || empty($options['filename']) || !is_file($options['filename']) || $page < 1) {
		http_response_code(404);
		return;
	}
	if ($format === 'avif' && !nfSupportsAvif()) {
		http_response_code(501);
		return;
	}
	$dir = rtrim((string) ($options['directory'] ?? ''), '/');
	if ($dir === '') {
		$dir = sys_get_temp_dir() . '/nffrompdf_' . md5($options['filename']);
	}
	$width = nfClampImageSize($width);
	$dst = $dir . '/' . $page . '_' . $width . '.' . $format;
	if (!is_file($dst) || filemtime($dst) < filemtime($options['filename'])) {
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		// AVIF: Spatie no lo genera; se renderiza un PNG intermedio y GD lo convierte.
		$renderedFile = $format === 'avif' ? $dst . '.png' : $dst;
		try {
			$pdf = new \Spatie\PdfToImage\Pdf($options['filename']);
			$pdf->format($formats[$format][0]);
			if ($format === 'jpg') {
				$pdf->resolution(150);
			}
			$pdf->selectPage($page)->size($width)->save($renderedFile);
			if ($format === 'avif') {
				$manager = new ImageManager(new GdDriver());
				$manager->decodePath($renderedFile)->save($dst);
				unlink($renderedFile);
			}
		} catch (\Throwable $e) {
			// Si el PNG intermedio existe, el PDF se leyó bien y falló la conversión a AVIF → 500.
			// Página fuera de rango o PDF dañado → 404.
			$conversionFailed = $format === 'avif' && is_file($renderedFile);
			if ($conversionFailed) {
				unlink($renderedFile);
			}
			error_log('nframework frompdf: ' . $e->getMessage());
			http_response_code($conversionFailed ? 500 : 404);
			return;
		}
	}
	$deleteAfter = !empty($options['deletefile']);
	// Si la imagen se borra al enviarla no tiene sentido que el navegador la revalide.
	$nframework->serveFile($dst, $formats[$format][1], $deleteAfter ? null : 0);
	if ($deleteAfter) {
		unlink($dst);
	}
	if (!empty($options['deletedirectory'])) {
		@rmdir($dir);
	}
}

foreach (['png', 'jpg', 'webp', 'avif'] as $nfPdfFormat) {
	$router->addRoute('/images/frompdf/[s:id]/[i:w]/[i:h]/[i:p].' . $nfPdfFormat, function (string $route, array $p) use ($nfPdfFormat) {
		nfServePdfPage((string) $p['id'], (int) $p['w'], (int) $p['p'], $nfPdfFormat);
	}, 'GET');
}

$router->addRoute('/images/frompdf/[s:id]/info.json', function (string $route, array $p) {
	global $nframework;
	$nframework->isAjax = false;
	$options = $_SESSION['frompdf'][$p['id']] ?? null;
	if (!is_array($options) || empty($options['filename']) || !is_file($options['filename'])) {
		http_response_code(404);
		return;
	}
	// Ghostscript cuenta páginas mucho más rápido que Imagick; si falla se usa pageCount().
	$cmd = 'gs -q -dNODISPLAY --permit-file-read=' . escapeshellarg($options['filename']) . ' -c '
		. escapeshellarg('(' . addcslashes($options['filename'], '()\\') . ') (r) file runpdfbegin pdfpagecount = quit') . ' 2>&1';
	$out = trim(shell_exec($cmd) ?? '');
	if (ctype_digit($out)) {
		$count = (int) $out;
	} else {
		$count = (new \Spatie\PdfToImage\Pdf($options['filename']))->pageCount();
	}
	header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
	header("Pragma: no-cache");
	header('Content-Type: application/json');
	echo json_encode(['numberOfPages' => $count]);
}, 'GET');

// Vista previa (primera página) del PDF de un control inputFile con 'preview' habilitado.
$router->addRoute('/images/[s:id]/[i:w]/[i:h]/preview.png', function (string $route, array $p) {
	$upload = $_SESSION['uploads4'][$p['id']] ?? null;
	$filename = $upload['extensioninfo']['path'] ?? '';
	if (empty($upload['preview']) || !is_string($filename) || !is_file($filename)
		|| strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'pdf') {
		http_response_code(404);
		return;
	}
	$dst = tempnam(sys_get_temp_dir(), 'pdftopng');
	try {
		$pdf = new \Spatie\PdfToImage\Pdf($filename);
		$pdf->format(\Spatie\PdfToImage\Enums\OutputFormat::Png);
		$pdf->selectPage(1)->size(nfClampImageSize($p['w']))->save($dst . '.png');
	} catch (\Throwable $e) {
		error_log('nframework preview: ' . $e->getMessage());
		@unlink($dst);
		http_response_code(404);
		return;
	}
	global $nframework;
	$nframework->serveFile($dst . '.png', 'image/png', null);
	unlink($dst . '.png');
	unlink($dst);
}, 'GET');

$router->addRoute('/images/config/[i:w]/[i:h]/logo.png', function (string $route, array $p) {
	global $m, $config, $nframework;
	$dir = 'img/nf/config/';
	$p['w'] = nfClampImageSize($p['w']);
	$p['h'] = nfClampImageSize($p['h']);
	// $config['image'] puede ser una URL: filemtime() fallaría y el logo se regeneraría en cada petición.
	$src = (!empty($config['image']) && is_file($config['image'])) ? $config['image'] : nfLogoPath();
	// Nombre distinto por origen: al cambiar de imagen no se sirve la copia generada con la anterior.
	$dst = $dir . '/' . pathinfo($src, PATHINFO_FILENAME) . '_' . $p['w'] . 'x' . $p['h'] . '.png';
	if (!is_file($src)) {
		http_response_code(404);
		return;
	}
	if (!file_exists($dst) || filemtime($dst) < filemtime($src)) {
		if (!file_exists($dir)) {
			mkdir($dir, 0777, true);
		}
		$manager = new ImageManager(new GdDriver());
		$img = $manager->decodePath($src);
		$img->cover($p['w'], $p['h']);
		$img->save($dst);
	}
	$nframework->serveFile($dst, 'image/png', 86400, true);
}, 'GET');

$router->addRoute('/images/resize/[s:id]/[i:w]/[i:h]/[s:file]', function (string $route, array $p) {
	global $nframework;
	if (isset($_SESSION['imagesresize'][$p['id']])) {
		$conf = $_SESSION['imagesresize'][$p['id']];
		$filename = basename($p['file']);
		if ($filename === '' || $filename[0] === '.') {
			http_response_code(404);
			return;
		}
		$p['w'] = nfClampImageSize($p['w']);
		$p['h'] = nfClampImageSize($p['h']);
		$actualizar = false;
		$pos = strrpos($filename, '.');
		$name = substr($filename, 0, $pos);
		$ext = substr($filename, $pos);
		$dst = $conf['dst'] . '/' . $name . '_' . $p['w'] . 'x' . $p['h'] . $ext;
		$src = $conf['src'] . '/' . $filename;
		//echo "$name  $ext $dst";


		if (!file_exists($dst)) {
			if (!file_exists($conf['dst'])) {
				mkdir($conf['dst'], 0777, true);
			}
			$actualizar = true;
		} else {
			$lasttimedst = filemtime($dst);
			$lasttimesrc = filemtime($src);
			if ($lasttimedst < $lasttimesrc) {
				$actualizar = true;
			}
		}
		if ($actualizar) {
			$manager = new ImageManager(new GdDriver());
			if (!file_exists($src)) {
				$src = $conf['default'];
			}
			$img = $manager->decodePath($src);
			$img->cover($p['w'], $p['h']);
			$img->save($dst);
			$lasttimedst = filemtime($dst);
		}

		// 'maxage' en la configuración de la sesión: segundos sin revalidar (por defecto revalida siempre).
		$nframework->serveFile($dst, 'image/png', (int) ($conf['maxage'] ?? 0));
	} else {
		http_response_code(404);
	}
}, 'GET');
/**
 * Silueta genérica (PNG de 256 px) para usuarios sin foto; se genera una vez en $dir.
 */
function nfDefaultAvatar(string $dir): string
{
	$file = $dir . '/_default.png';
	if (!is_file($file) && function_exists('imagecreatetruecolor')) {
		$img = imagecreatetruecolor(256, 256);
		$bg = imagecolorallocate($img, 0xe3, 0xe7, 0xec);
		$fg = imagecolorallocate($img, 0x9a, 0xa5, 0xb1);
		imagefill($img, 0, 0, $bg);
		imagefilledellipse($img, 128, 100, 96, 96, $fg);    // cabeza
		imagefilledellipse($img, 128, 250, 190, 160, $fg);  // hombros
		$tmp = $file . '.' . getmypid() . '.tmp';
		if (imagepng($img, $tmp)) {
			rename($tmp, $file);
		}
		imagedestroy($img);
	}
	return $file;
}

/**
 * Configuración de /images/pngto{formato}/{id}/...: la registrada en $_SESSION['imagesresize'][$id] o,
 * para 'users' (fotos de perfil, ver User::gravatar()), la integrada: {_id}.png en
 * $config['users_pictures'] (por omisión $DOCUMENT_ROOT/img/nf/users) y una silueta si no hay foto.
 * Un sitio que registre su propio 'users' en la sesión la reemplaza.
 */
function nfConvertedImageConf(string $id): ?array
{
	global $config;
	if (isset($_SESSION['imagesresize'][$id]) && is_array($_SESSION['imagesresize'][$id])) {
		return $_SESSION['imagesresize'][$id];
	}
	if ($id !== 'users' || ($cache = nfCacheDir('avatars')) === null) {
		return null;
	}
	return [
		'src' => User::picturesDir(),
		'dst' => $cache,
		'default' => nfDefaultAvatar($cache),
		'maxage' => 300,
		'namepattern' => '/^[a-f\d]{24}$/i',
	];
}

function nfServeConvertedImage(array $p, string $format): void
{
	global $nframework;
	$conf = nfConvertedImageConf((string) $p['id']);
	$filename = basename((string) $p['file']);
	$pos = strrpos($filename, '.');
	$name = $pos === false ? $filename : substr($filename, 0, $pos);
	if ($conf === null || $name === '' || $filename[0] === '.'
		|| (!empty($conf['namepattern']) && !preg_match($conf['namepattern'], $name))) {
		http_response_code(404);
		return;
	}
	$supported = $format === 'avif'
		? nfSupportsAvif()
		: function_exists('imagewebp') && !empty(gd_info()['WebP Support']);
	if (!$supported) {
		http_response_code(501);
		return;
	}
	$w = nfClampImageSize($p['w']);
	$h = nfClampImageSize($p['h']);
	$src = $conf['src'] . '/' . $name . '.png';
	$dst = $conf['dst'] . '/' . $name . '_' . $w . 'x' . $h . '.' . $format;
	if (!is_file($src)) {
		// Sin original: la imagen por omisión, con una sola copia por tamaño para todos los que no tienen.
		$src = (string) ($conf['default'] ?? '');
		$dst = $conf['dst'] . '/_default_' . $w . 'x' . $h . '.' . $format;
	}
	if ($src === '' || !is_file($src)) {
		http_response_code(404);
		return;
	}
	// Se regenera si no existe o si el original es más reciente.
	if (!is_file($dst) || filemtime($dst) < filemtime($src)) {
		if (!is_dir($conf['dst'])) {
			mkdir($conf['dst'], 0777, true);
		}
		$manager = new ImageManager(new GdDriver());
		$manager->decodePath($src)->cover($w, $h)->save($dst);
	}
	$nframework->serveFile($dst, 'image/' . $format, (int) ($conf['maxage'] ?? 0));
}

$router->addRoute('/images/pngtowebp/[s:id]/[i:w]/[i:h]/[s:file]', function (string $route, array $p) {
	nfServeConvertedImage($p, 'webp');
}, 'GET');
$router->addRoute('/images/pngtoavif/[s:id]/[i:w]/[i:h]/[s:file]', function (string $route, array $p) {
	nfServeConvertedImage($p, 'avif');
}, 'GET');



$router->addRoute('/nf.webmanifest', function (string $route, array $p) {
	global $config, $nframework;
	$icons = [];
	foreach ([72, 96, 144, 192, 256, 384, 512, 1024] as $size) {
		$icons[] = [
			'src' => 'https://' . nfSiteHost() . '/images/config/' . $size . '/logo.png',
			'sizes' => $size . 'x' . $size,
			'type' => 'image/png',
			'purpose' => 'any',
		];
	}
	$nframework->serveContent(json_encode([
		'name' => (string) $config['title'],
		'short_name' => (string) $config['shortname'],
		'id' => (string) $config['shortname'],
		'theme_color' => $config['manifest']['theme_color'],
		'background_color' => $config['manifest']['background_color'],
		'display' => 'standalone',
		'scope' => '/',
		'start_url' => '/',
		'description' => str_replace(["\n", "\r"], '', (string) $config['description']),
		'orientation' => 'any',
		'launch_handler' => ['client_mode' => 'auto'],
		'edge_side_panel' => ['preferred_width' => 1],
		'categories' => ['education'],
		'dir' => 'auto',
		'lang' => 'es',
		'prefer_related_applications' => false,
		'iarc_rating_id' => '16+',
		'icons' => $icons,
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/manifest+json; charset=utf-8', 3600, true);
	//72, 96, 144, 192, 256, 384, 512

}, 'GET');

/**
 * Suscripción push de este navegador (la usan /main.js y /sw.js); responde JSON {ok, error}.
 * - op=subscribe | unsubscribe: requiere sesión y CSRFToken (csrfToken('/account/push'), atributo data-csrf de
 *   nfPush::button()). subscription = PushSubscription en JSON; unsubscribe recibe endpoint.
 * - op=renew: el service worker cuando el navegador cambia la suscripción (pushsubscriptionchange). No tiene
 *   token: prueba que es el mismo navegador con el endpoint anterior (old) o, si no lo hay, con la sesión.
 */
$router->addRoute('/account/push', function (string $route, array $p) {
	global $user, $ip;
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	$reply = function (int $code, string $error = '') {
		http_response_code($code);
		echo json_encode(['ok' => $error === '', 'error' => $error ?: null]);
	};
	$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
	$sub = nfPush::normalizeSubscription(is_string($_POST['subscription'] ?? null) ? $_POST['subscription'] : null, nfPush::extraHosts());
	$agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

	if ($op === 'renew') {
		$old = is_string($_POST['old'] ?? null) ? $_POST['old'] : '';
		if (!nflogAttempt('pushrenew:' . $ip, 30, 3600)) {
			$reply(429, 'too_many');
		} elseif ($sub === null) {
			$reply(400, 'invalid_subscription');
		} elseif ($old !== '' && nfPush::renew($old, $sub)) {
			$reply(200);
		} elseif ($user->isLoggedIn()) {
			nfPush::subscribe($sub, $user->_id, session_id(), $agent);
			$reply(200);
		} else {
			$reply(404, 'unknown_subscription');
		}
		return;
	}
	if (!$user->isLoggedIn()) {
		$reply(401, 'login_required');
	} elseif (!csrfValidate()) {
		$reply(403, 'csrf');
	} elseif ($op === 'subscribe') {
		if ($sub === null) {
			$reply(400, 'invalid_subscription');
		} elseif (!nflogAttempt('pushsub:' . $user->_id, 30, 3600)) {
			$reply(429, 'too_many');
		} else {
			nfPush::subscribe($sub, $user->_id, session_id(), $agent);
			$reply(200);
		}
	} elseif ($op === 'unsubscribe') {
		$endpoint = is_string($_POST['endpoint'] ?? null) ? $_POST['endpoint'] : '';
		nfPush::unsubscribe($endpoint, $user->_id);
		$reply(200);
	} else {
		$reply(400, 'invalid_op');
	}
}, 'POST');

/**
 * Notificaciones push de la cuenta: activar/desactivar en este dispositivo, dispositivos suscritos (quitar
 * uno) y enviar una notificación de prueba.
 */
$router->addRoute('/account/notifications', function (string $route, array $p) {
	global $twig, $user, $nframework;
	$user->requireAuth();
	$lng = $nframework->language;
	$msgError = '';
	$msgOk = '';
	if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
		$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
		if (!csrfValidate()) {
			$msgError = $lng['form_expired'] ?? 'Formulario caducado, intente de nuevo.';
		} elseif ($op === 'remove') {
			if (nfPush::removeDevice(is_string($_POST['id'] ?? null) ? $_POST['id'] : '', $user->_id) > 0) {
				$msgOk = $lng['push_removed'] ?? 'Dispositivo quitado.';
			}
		} elseif ($op === 'test') {
			if (!nflogAttempt('pushtest:' . $user->_id, 5, 900)) {
				$msgError = $lng['push_test_wait'] ?? 'Demasiadas pruebas seguidas; espere 15 minutos.';
			} else {
				try {
					$r = nfPush::send($user->_id, [
						'title' => $lng['push_test_title'] ?? 'Notificación de prueba',
						'body' => $lng['push_test_body'] ?? 'Las notificaciones de este sitio funcionan en este dispositivo.',
						'url' => '/account/notifications',
						'tag' => 'nf-test',
					], ['urgency' => 'high', 'ttl' => 300]);
					if ($r['sent'] > 0) {
						$msgOk = sprintf($lng['push_test_sent'] ?? 'Enviada a %d dispositivo(s).', $r['sent']);
					} else {
						$msgError = $lng['push_test_none'] ?? 'No hay dispositivos que la recibieran. Active las notificaciones en este dispositivo.';
					}
				} catch (Throwable $e) {
					error_log('nfPush test: ' . $e->getMessage());
					$msgError = $lng['push_test_error'] ?? 'No se pudo enviar la notificación.';
				}
			}
		}
	}
	$fmt = fn($d) => $d instanceof MongoDB\BSON\UTCDateTime ? $d->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i') : '';
	$rows = array_map(fn($d) => [
		'id' => (string) $d['_id'],
		'device' => User::describeAgent((string) ($d['agent'] ?? '')),
		'service' => (string) parse_url((string) ($d['endpoint'] ?? ''), PHP_URL_HOST),
		'current' => ($d['session'] ?? '') === session_id(),
		'since' => $fmt($d['created_at'] ?? null),
		'last' => $fmt($d['updated_at'] ?? null),
	], nfPush::devices($user->_id));
	echo $twig->load('notifications.html')->render(nfAccountView('/account/notifications', [
		'rows' => $rows,
		'enabled' => nfPush::publicKey() !== '',
		'button' => nfPush::button('button primary'),
		'msgError' => $msgError,
		'msgOk' => $msgOk,
	]));
}, ['GET', 'POST']);

$router->addRoute('/privacy', function (string $route, array $p) {
	global $nframework, $twig, $config, $m;
	$nframework->usecommon = true;
	$page = $m->{$config['sitedb']}->pages->findOne(['title' => 'Privacidad']);
	if (empty($page)) {
		$template = $twig->load('privacy.html');
		$body = $template->render(['config' => $config]);
		echo $body;
	} else {
		echo $page['html'];
	}
}, 'GET');

$router->addRoute('/terms', function (string $route, array $p) {
	global $nframework, $twig, $config, $m;
	$nframework->usecommon = true;
	$page = $m->{$config['sitedb']}->pages->findOne(['title' => 'Terms']);
	if (empty($page)) {
		$template = $twig->load('terms.html');
		$body = $template->render(['config' => $config]);
		echo $body;
	} else {
		echo $page['html'];
	}
}, 'GET');

$router->addRoute('/righttoforget', function (string $route, array $p) {
	global $nframework, $twig, $config, $m;
	$nframework->usecommon = true;
	$page = $m->{$config['sitedb']}->pages->findOne(['title' => 'righttoforget']);
	if (empty($page)) {
		$template = $twig->load('righttoforget.html');
		$body = $template->render(['config' => $config]);
		echo $body;
	} else {
		echo $page['html'];
	}
}, 'GET');



$router->addRoute('/privacidad', function (string $route, array $p) {
	global $nframework, $twig, $config, $m;
	$page = $m->{$config['sitedb']}->pages->findOne(['title' => 'Privacidad']);
	echo $page['html'];
}, 'GET');

$router->addRoute('/sw.js', function (string $route, array $p) {
	global $nframework, $twig, $config;
	$js = $twig->load('sw.js')->render([
		'publicKey' => nfPush::publicKey(),
	]);
	// El navegador revisa el service worker al navegar; con ETag la respuesta es un 304 vacío.
	$nframework->serveContent($js, 'application/javascript; charset=utf-8');
}, 'GET');

// Rutas de las páginas de Admin → Páginas, en la caché local (se vacía al guardar desde el panel).
$nfPagePaths = nfCacheRemember('pagepaths', nfCacheTtl(), fn() => array_values(array_filter(
	iterator_to_array($m->{$config['sitedb']}->pages->distinct('path'), false),
	'is_string'
)));
foreach ($nfPagePaths as $d) {
	// Las páginas que empiezan con '_' (_header, _footer, _home, _404...) son fragmentos, no rutas públicas.
	if (!is_string($d) || $d === '' || $d[0] === '_') {
		continue;
	}
	$router->addRoute($d, function ($route, $arg) use ($d) {
		global $config, $nframework, $twig;
		$page = nfPage($d);
		$nframework->metas['description'] = $page['description'] ?? null;
		$nframework->metas['title'] = $page['title'] ?? null;
		$nframework->metas['keywords'] = $page['keywords'] ?? null;

		$header = nfPage('_header');
		$footer = nfPage('_footer');
		$nframework->usecommon = true;
		$template = $twig->load('page.html');

		echo $template->render([
			'theme' => $config['theme'],
			'page' => $page['html'] ?? null,
			'header' => renderEmbeddedFunctions((string) ($header['html'] ?? '')),
			'footer' => $footer['html'] ?? null,
			'menu' => nfMetroMenu('_nav'),
			'route' => $route,
		]);
	}, 'GET');
}
$router->addRoute('/nftables/[s:collection]/', function (string $route, array $p) {
	global $m, $config, $nframework, $javas, $user;
	requireGroup('admins', 'nftables');

	require 'nftable.php';
}, ['GET', 'POST']);

$router->addRoute('/nftables/[s:collection]/import', function (string $route, array $p) {
	global $m, $config, $nframework, $javas, $result, $user;
	requireGroup('admins', 'nftables');
	require 'nfimport.php';
}, ['GET', 'POST']);

$router->addRoute('/nftables/[s:collection]/[s:id]', function (string $route, array $p) {
	global $m, $config, $nframework, $javas, $result, $user;
	requireGroup('admins', 'nftables');
	require 'nfdialog.php';
}, ['GET', 'POST']);
$router->addRoute('/nftables/[s:collection]/[s:id]', function (string $route, array $p) {
	global $m, $config, $user;
	requireGroup('admins', 'nftables');
	$tabla = $m->{$config['sitedb']}->nftables->findOne(['nfcollection' => $p['collection']]);
	if ($tabla && isValidObjectId($p['id'])) {
		$m->{$config['sitedb']}->{$tabla->nfcollection}->deleteOne(['_id' => tomongoid($p['id'])]);
	}
},  'DELETE');
