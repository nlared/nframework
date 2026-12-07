<?php
/*
 * Endpoint de inputFile / inputFiles: lista, sube y borra archivos con la configuración que el control guardó en
 * $_SESSION['uploads4'][mid]. Responde siempre JSON:
 *   error   '' si todo salió bien; si no, el mensaje que se muestra al usuario.
 *   detail  solo con $developermode (grupo developers): causa técnica (rutas, php.ini, excepción).
 * Los errores del servidor (no los del usuario) se registran además con error_log().
 */
set_time_limit(0);
require 'include.php';
header('Content-Type: application/json');

/**
 * Respuesta de error: mensaje para el usuario y detalle técnico (solo para desarrolladores).
 *
 * @param string $error Mensaje que verá el usuario.
 * @param string $detail Causa técnica; se envía solo con $developermode.
 * @param bool $log true = falla del servidor o de la configuración: se registra con error_log().
 * @return array{error: string, onresult: array<int, mixed>, detail?: string}
 */
function nfUploadFail(string $error, string $detail = '', bool $log = false): array
{
	global $developermode;
	if ($log && $detail !== '') {
		error_log('nframework upload (' . (is_string($_POST['mid'] ?? null) ? $_POST['mid'] : '') . '): ' . $detail);
	}
	$result = ['error' => $error, 'onresult' => []];
	if (!empty($developermode) && $detail !== '') {
		$result['detail'] = $detail;
	}
	return $result;
}

/**
 * Último error de PHP como texto, para el detalle técnico.
 */
function nfUploadLastError(): string
{
	$last = error_get_last();
	return $last ? ' (' . $last['message'] . ')' : '';
}

function isValidFilename(string $filename, array $upload): bool
{
	// Ver nfValidUploadFilename() en includes/functions.php; 'allowext' sale de la sesión, no del navegador.
	return nfValidUploadFilename($filename, (array) ($upload['allowext'] ?? []), (string) ($upload['dir'] ?? ''));
}

/**
 * Mensaje para un nombre rechazado por nfValidUploadFilename().
 */
function nfUploadInvalidName(string $filename, array $upload): array
{
	return nfUploadFail(
		'No se acepta el nombre «' . $filename . '». Quite los caracteres especiales (# % + ! $ ; : \' " ...) '
		. 'o la extensión de programa (.php, .exe, .sh...) y vuelva a intentarlo.',
		'nfValidUploadFilename() rechazó «' . $filename . '» (allowext: '
		. json_encode(array_values((array) ($upload['allowext'] ?? []))) . ', dir: ' . ($upload['dir'] ?? '') . ').'
	);
}

function sanitizeFilename(string $filename): string
{
	$encoding = mb_detect_encoding($filename, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);
	if ($encoding && $encoding !== 'UTF-8') {
		$filename = mb_convert_encoding($filename, 'UTF-8', $encoding);
	}
	return $filename;
}

/**
 * Llama una función del control (onupload, ondelete, onlist, oncountcheck). Si no existe, lanza una excepción
 * con la causa. Si devuelve ['error' => 'texto'], ese texto se muestra al usuario (rechazo desde el sitio).
 *
 * @return mixed
 */
function nfUploadCallback(array $upload, string $name, array $args)
{
	if (!is_callable($upload[$name])) {
		throw new RuntimeException($name . ' = ' . json_encode($upload[$name]) . ' no es una función'
			. (empty($upload['extension']) ? ' (no se indicó extension)' : ' definida en ' . $upload['extension']) . '.');
	}
	return call_user_func_array($upload[$name], $args);
}

/**
 * Texto de error que una función del control devolvió como ['error' => 'texto'], o ''.
 *
 * @param mixed $returned
 */
function nfUploadCallbackError($returned): string
{
	return is_array($returned) && is_string($returned['error'] ?? null) ? $returned['error'] : '';
}

function handleFileUpload(array $upload): array
{
	$currentTime = time();
	if ($currentTime < $upload['limit_time_start'] || $currentTime > $upload['limit_time_end']) {
		return nfUploadFail(
			'El tiempo para subir archivos terminó; recargue la página.',
			'Ventana limit_time_start/limit_time_end: ' . date('Y-m-d H:i:s', (int) $upload['limit_time_start'])
			. ' a ' . date('Y-m-d H:i:s', (int) $upload['limit_time_end']) . ', ahora ' . date('Y-m-d H:i:s', $currentTime) . '.'
		);
	}

	if (!empty($upload['extension'])) {
		if (!is_file($upload['extension'])) {
			return nfUploadFail(
				'El control de archivos está mal configurado; avise al administrador.',
				'No existe el archivo extension: ' . $upload['extension'] . '.',
				true
			);
		}
		require_once $upload['extension'];
	}

	if (!empty($_POST['delete'])) {
		return handleFileDelete($upload);
	}

	if (!isset($_FILES[$upload['formname']]['tmp_name'])) {
		return [
			'error' => '',
			'onresult' => [],
			'files' => getFileList($upload),
		];
	}

	return handleFileUploadProcess($upload);
}

function handleFileDelete(array $upload): array
{
	if (!$upload['delete']) {
		return nfUploadFail('No tiene permiso para eliminar archivos aquí.', 'El control tiene delete = false.');
	}

	$filename = sanitizeFilename(rawurldecode((string) ($_POST['file'] ?? '')));

	// inputFile no envía nombre: su ondelete trabaja sobre la ruta fija (extensioninfo.path).
	$fixedPath = $filename === '' && !empty($upload['ondelete']) && isset($upload['extensioninfo']['path']);
	if (!$fixedPath && !isValidFilename($filename, $upload)) {
		return nfUploadInvalidName($filename, $upload);
	}

	$fullPath = rtrim($upload['dir'], '/') . '/' . $filename;
	if (!empty($upload['ondelete'])) {
		$returned = nfUploadCallback($upload, 'ondelete', [$fullPath, $upload]);
		if (($callbackError = nfUploadCallbackError($returned)) !== '') {
			return nfUploadFail($callbackError);
		}
		return ['error' => '', 'onresult' => [$returned]];
	}
	if (!is_file($fullPath)) {
		return nfUploadFail('El archivo «' . $filename . '» ya no existe.', 'No existe ' . $fullPath . '.');
	}
	if (!unlink($fullPath)) {
		return nfUploadFail('No se pudo eliminar el archivo.', 'unlink(' . $fullPath . ') falló' . nfUploadLastError() . '.', true);
	}
	return ['error' => '', 'onresult' => []];
}

function handleFileUploadProcess(array $upload): array
{
	$directorio = $upload['dir'];
	$ufile = $_FILES[$upload['formname']];

	if (is_array($ufile['tmp_name'])) {
		return nfUploadFail('Suba los archivos de uno en uno.', 'Llegó un arreglo en $_FILES[' . $upload['formname'] . '].');
	}
	if ($ufile['error'] !== UPLOAD_ERR_OK || empty($ufile['tmp_name'])) {
		$message = nfUploadErrorMessage((int) $ufile['error']);
		$serverSide = in_array($ufile['error'], [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true);
		return nfUploadFail($message['error'] ?: 'No se recibió el archivo.', $message['detail'], $serverSide);
	}

	$filename = sanitizeFilename(rawurldecode($ufile['name']));
	if (!isValidFilename($filename, $upload)) {
		unlink($ufile['tmp_name']);
		return nfUploadInvalidName($filename, $upload);
	}

	if (!empty($upload['sizelimit']) && $ufile['size'] > $upload['sizelimit']) {
		unlink($ufile['tmp_name']);
		return nfUploadFail(
			'«' . $filename . '» pesa ' . formatSize($ufile['size']) . '; el máximo es ' . formatSize($upload['sizelimit']) . '.'
		);
	}

	// Check file count limit
	if ($upload['countlimit'] > 0) {
		if (!empty($upload['oncountcheck'])) {
			// oncountcheck($upload) devuelve true si todavía se puede subir.
			$canUpload = (bool) nfUploadCallback($upload, 'oncountcheck', [$upload]);
		} else {
			$existingFiles = is_dir($directorio) ? array_diff(scandir($directorio) ?: [], ['.', '..']) : [];
			$canUpload = count($existingFiles) < $upload['countlimit'];
		}
		if (!$canUpload) {
			unlink($ufile['tmp_name']);
			return nfUploadFail('Ya se alcanzó el máximo de ' . (int) $upload['countlimit'] . ' archivo(s); elimine alguno para subir otro.');
		}
	}

	// Create directory if needed
	if (!is_dir($directorio)) {
		if (empty($upload['create_dir'])) {
			return nfUploadFail(
				'No se pudo guardar el archivo; avise al administrador.',
				'La carpeta destino no existe: ' . $directorio . " (agregue 'create_dir' => true o créela).",
				true
			);
		}
		if (!mkdir($directorio, 0755, true) && !is_dir($directorio)) {
			return nfUploadFail(
				'No se pudo guardar el archivo; avise al administrador.',
				'mkdir(' . $directorio . ') falló' . nfUploadLastError() . '.',
				true
			);
		}
	}
	if (!is_writable($directorio)) {
		return nfUploadFail(
			'No se pudo guardar el archivo; avise al administrador.',
			'Sin permiso de escritura en ' . $directorio . ' para el usuario de PHP'
			. (function_exists('posix_geteuid') ? ' (' . (posix_getpwuid(posix_geteuid())['name'] ?? posix_geteuid()) . ')' : '') . '.',
			true
		);
	}

	$fullPath = rtrim($directorio, '/') . '/' . $filename;

	// Antivirus (Admin → Antivirus): un archivo infectado se borra y no llega al directorio destino.
	if (($virusError = ClamAV::uploadError($ufile['tmp_name'], $filename)) !== null) {
		if (is_file($ufile['tmp_name'])) {
			unlink($ufile['tmp_name']);
		}
		return nfUploadFail($virusError);
	}

	if (!move_uploaded_file($ufile['tmp_name'], $fullPath)) {
		return nfUploadFail(
			'No se pudo guardar el archivo; avise al administrador.',
			'move_uploaded_file(' . $ufile['tmp_name'] . ', ' . $fullPath . ') falló' . nfUploadLastError() . '.',
			true
		);
	}

	$onresult = [];
	if (!empty($upload['onupload'])) {
		$returned = nfUploadCallback($upload, 'onupload', [$fullPath, $upload]);
		if (($callbackError = nfUploadCallbackError($returned)) !== '') {
			// onupload rechazó el archivo: no se queda en la carpeta.
			if (is_file($fullPath)) {
				unlink($fullPath);
			}
			return nfUploadFail($callbackError);
		}
		$onresult[] = $returned;
	}

	return ['error' => '', 'onresult' => $onresult];
}

function getFileList(array $upload): array
{
	if (!empty($upload['onlist'])) {
		return (array) nfUploadCallback($upload, 'onlist', [$upload]);
	}

	$directorio = $upload['dir'];
	if (empty($directorio) || !is_dir($directorio)) {
		return [];
	}

	$files = array_diff(scandir($directorio) ?: [], ['.', '..']);
	$result = [];

	foreach ($files as $index => $file) {
		$fullPath = $directorio . '/' . $file;
		if (!is_file($fullPath)) {
			continue;
		}
		$result[] = [
			'id' => $index,
			'name' => $file,
			'length' => filesize($fullPath),
		];
	}
	return $result;
}

// Main execution
$mid = $_POST['mid'] ?? null;
if ($mid === null && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
	// PHP descarta todo el POST (incluido mid) cuando la petición supera post_max_size.
	$postMax = (string) ini_get('post_max_size');
	$result = nfUploadFail(
		'El archivo es más grande de lo que acepta el servidor (máximo ' . formatSize(nfIniBytes($postMax), 0) . ').',
		'La petición mide ' . formatSize((int) $_SERVER['CONTENT_LENGTH']) . ' y supera post_max_size = ' . $postMax
		. ' de php.ini (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').'
	);
	return;
}
if (!is_string($mid) || !isset($_SESSION['uploads4'][$mid])) {
	$result = nfUploadFail(
		'La sesión del formulario caducó; recargue la página e intente de nuevo.',
		'mid ' . json_encode($mid) . " no está en \$_SESSION['uploads4'] (sesión expirada o cerrada, "
		. 'o la página que imprimió el control se abrió con otra sesión).'
	);
	return;
}

$upload = $_SESSION['uploads4'][$mid];
try {
	$uploadResult = handleFileUpload($upload);
	$files = array_key_exists('files', $uploadResult) ? $uploadResult['files'] : getFileList($upload);
} catch (Throwable $e) {
	$uploadResult = nfUploadFail(
		'No se pudo completar la operación con el archivo; avise al administrador.',
		get_class($e) . ': ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine(),
		true
	);
	try {
		$files = getFileList($upload);
	} catch (Throwable $e) {
		$files = [];
	}
}

$result = [
	// No se exponen rutas del servidor (dir, extension, extensioninfo) al navegador.
	'conf' => array_diff_key($upload, array_flip(['dir', 'extension', 'extensioninfo', 'onupload', 'ondelete', 'onlist', 'oncountcheck', 'ondownload'])),
	'delete' => $upload['delete'],
	'download' => $upload['download'],
	'preview' => !empty($upload['preview']),
	'files' => $files,
	'onresult' => $uploadResult['onresult'],
	'error' => $uploadResult['error'],
];
if (isset($uploadResult['detail'])) {
	$result['detail'] = $uploadResult['detail'];
}
