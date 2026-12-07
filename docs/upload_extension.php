<?php
/*
 * Extensión de carga usada por files.php: uploadfile.php incluye este archivo y llama a las
 * funciones indicadas en 'onupload' y 'ondelete' con la ruta del archivo y la configuración del control.
 * Devuelven un valor que se envía al navegador en `onresult`. Para avisar un error al usuario devuelva
 * ['error' => 'texto'] (onupload además descarta el archivo); una excepción muestra un aviso genérico y,
 * a los desarrolladores, la causa.
 */

/**
 * Se ejecuta después de guardar cada archivo subido.
 */
function subir(string $archivo, array $opciones)
{
	// Ejemplo: registrar la carga y devolver datos al navegador.
	file_put_contents(__DIR__ . '/tmp/cargas.log', date('c') . ' subido ' . basename($archivo) . "\n", FILE_APPEND);
	return ['nombre' => basename($archivo), 'bytes' => filesize($archivo)];
}

/**
 * Reemplaza el borrado estándar: si se define 'ondelete', esta función debe eliminar el archivo.
 */
function borrar(string $archivo, array $opciones)
{
	if (!is_file($archivo)) {
		return ['error' => 'El archivo «' . basename($archivo) . '» ya no existe.'];
	}
	if (!unlink($archivo)) {
		throw new RuntimeException('unlink(' . $archivo . ') falló.');
	}
	file_put_contents(__DIR__ . '/tmp/cargas.log', date('c') . ' borrado ' . basename($archivo) . "\n", FILE_APPEND);
	return true;
}
