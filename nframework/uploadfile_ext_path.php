<?php
// Funciones de inputFile (un archivo con ruta fija extensioninfo.path). Un fallo lanza una excepción:
// /nframework/uploadfile.php muestra un aviso al usuario y la causa a los desarrolladores.
function onupload($filename, $upload)
{
	$path = $upload['extensioninfo']['path'];
	if ($filename !== $path && !rename($filename, $path)) {
		$last = error_get_last();
		@unlink($filename);
		throw new RuntimeException('rename(' . $filename . ', ' . $path . ') falló' . ($last ? ': ' . $last['message'] : '') . '.');
	}
}
function ondelete($filename, $upload): void
{
	$path = $upload['extensioninfo']['path'];
	if (is_file($path) && !unlink($path)) {
		$last = error_get_last();
		throw new RuntimeException('unlink(' . $path . ') falló' . ($last ? ': ' . $last['message'] : '') . '.');
	}
}
function onlist($upload)
{
	$ret = [];
	if (file_exists($upload['extensioninfo']['path'])) {
		$base = basename($upload['extensioninfo']['path']);
		$ret[] = array('id' => 0, 'name' => $base, 'length' => filesize($upload['extensioninfo']['path']));
	}
	return $ret;
}
function ondownload($filename, $upload)
{
	return $upload['extensioninfo']['path'];
}
function oncountcheck($upload)
{
	if (file_exists($upload['extensioninfo']['path'])) {
		return 1;
	}
	return 0;
}
