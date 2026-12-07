<?php
/*
 * Descarga (o vista, con preview=1) de un archivo de inputFile / inputFiles: ligas "Descargar" y "Ver" de la lista.
 * Solo entrega archivos del control registrado en $_SESSION['uploads4'][mid] y dentro de su carpeta; inputFile
 * entrega siempre su ruta fija (ondownload). Si algo falla muestra una página con el motivo y, para el grupo
 * developers, el detalle técnico.
 */
$nfshutdowndisable = true;
$nfjavaobfuscatedisable = true;
require 'include.php';

/**
 * Página de error de la descarga (la abre window.open, así que el usuario la ve).
 */
function nfDownloadFail(int $status, string $message, string $detail = ''): void
{
	global $developermode;
	if ($detail !== '' && $status >= 500) {
		error_log('nframework download: ' . $detail);
	}
	http_response_code($status);
	header('Content-Type: text/html; charset=utf-8');
	header('Cache-Control: no-store');
	header('X-Content-Type-Options: nosniff');
	echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
		. '<title>Archivo no disponible</title></head><body style="font-family:system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem">'
		. '<h2 style="color:#c0392b">No se pudo abrir el archivo</h2><p>' . htmlspecialchars($message) . '</p>';
	if (!empty($developermode) && $detail !== '') {
		echo '<pre style="white-space:pre-wrap;background:#f4f4f4;padding:1rem">' . htmlspecialchars($detail) . '</pre>';
	}
	echo '</body></html>';
	exit;
}

$mid = is_string($_GET['mid'] ?? null) ? $_GET['mid'] : '';
$upload = $_SESSION['uploads4'][$mid] ?? null;
if (!is_array($upload)) {
	nfDownloadFail(410, 'La sesión del formulario caducó; recargue la página e intente de nuevo.',
		'mid ' . json_encode($mid) . " no está en \$_SESSION['uploads4'].");
}
$preview = !empty($_GET['preview']);
if ($preview ? empty($upload['preview']) : empty($upload['download'])) {
	nfDownloadFail(403, 'No tiene permiso para ' . ($preview ? 'ver' : 'descargar') . ' este archivo.',
		'El control tiene ' . ($preview ? 'preview' : 'download') . ' = false.');
}

try {
	if (!empty($upload['extension'])) {
		if (!is_file($upload['extension'])) {
			nfDownloadFail(500, 'El control de archivos está mal configurado; avise al administrador.',
				'No existe el archivo extension: ' . $upload['extension'] . '.');
		}
		require_once $upload['extension'];
	}
	$file = basename(rawurldecode(is_string($_GET['file'] ?? null) ? $_GET['file'] : ''));
	if (isset($upload['extensioninfo']['path'])) {
		$path = (string) $upload['extensioninfo']['path'];   // inputFile: una sola ruta fija
	} else {
		if ($file === '' || $file[0] === '.') {
			nfDownloadFail(400, 'Nombre de archivo inválido.', 'file = ' . json_encode($_GET['file'] ?? null) . '.');
		}
		$path = rtrim((string) $upload['dir'], '/') . '/' . $file;
		if (!empty($upload['ondownload']) && is_callable($upload['ondownload'])) {
			$path = (string) call_user_func($upload['ondownload'], $path, $upload);
		}
	}
} catch (Throwable $e) {
	nfDownloadFail(500, 'No se pudo abrir el archivo; avise al administrador.',
		get_class($e) . ': ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
}

if (!is_file($path)) {
	nfDownloadFail(404, 'El archivo ya no existe; recargue la página.', 'No existe ' . $path . '.');
}
if (!is_readable($path)) {
	nfDownloadFail(500, 'No se pudo leer el archivo; avise al administrador.', 'Sin permiso de lectura en ' . $path . '.');
}

$mime = mime_content_type($path) ?: 'application/octet-stream';
// Vista en el navegador solo para tipos que no ejecutan código (html, svg y xml se descargan).
$inline = $preview && preg_match('#^(image/(png|jpe?g|gif|webp|avif|bmp)|application/pdf|text/plain|audio/|video/)#', $mime);
$name = basename($path);
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addcslashes($name, '"\\')
	. '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
