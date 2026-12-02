<?php
/**
 * Reconstrucción de sat_comprobantes desde los XML guardados.
 *
 * Antes de la versión 2026.5 hydrateCfdiFromDom() descartaba los hijos de cada Concepto y los nodos Impuestos,
 * CfdiRelacionados e InformacionGlobal. Aquí se vuelve a leer comprobantes/xmls/<RFC>/<UUID>.xml y se agrega solo
 * lo que falta: lo que el documento ya tiene (incluso campos propios del sitio) no se modifica.
 * Lo usa upgrades/20261202_cfdi_impuestos.php; se puede correr varias veces.
 */
require_once __DIR__ . '/../includes/class.XMLS.php';
require_once __DIR__ . '/importlib.php';

/**
 * Agrega a un documento los nodos que faltan, tomados del CFDI leído del XML.
 *
 * @param array<string, mixed> $doc Documento de sat_comprobantes leído con typeMap de arreglos.
 * @param array<string, mixed> $xml El CFDI del XML como arreglo (ver cfdiLeerXml()).
 * @return array<string, mixed> El documento completado; idéntico a $doc si no falta nada.
 * @throws RuntimeException Si los conceptos del documento no corresponden a los del XML.
 */
function cfdiCompletarDocumento(array $doc, array $xml): array
{
    $vacio = fn($valor): bool => $valor === null || $valor === '' || $valor === [];

    foreach (['InformacionGlobal', 'CfdiRelacionados', 'Impuestos'] as $campo) {
        if ($vacio($doc[$campo] ?? null) && !$vacio($xml[$campo] ?? null)) {
            $doc[$campo] = $xml[$campo];
        }
    }

    $nuevos = $xml['Conceptos']['Concepto'] ?? [];
    if ($nuevos === []) {
        return $doc;
    }
    $actuales = $doc['Conceptos']['Concepto'] ?? null;
    if (!is_array($actuales)) {
        throw new RuntimeException('el documento no tiene Conceptos.Concepto');
    }
    // Un solo concepto puede estar guardado como objeto en lugar de lista.
    $esLista = array_is_list($actuales);
    $lista = $esLista ? $actuales : [$actuales];
    if (count($lista) !== count($nuevos)) {
        throw new RuntimeException('tiene ' . count($lista) . ' concepto(s) y el XML ' . count($nuevos));
    }
    foreach ($nuevos as $i => $nuevo) {
        // La lista se guardó en el orden del XML; si el sitio la reordenó no se puede saber cuál es cuál.
        foreach (['ClaveProdServ', 'Descripcion'] as $campo) {
            if (isset($lista[$i][$campo], $nuevo[$campo]) && (string) $lista[$i][$campo] !== $nuevo[$campo]) {
                throw new RuntimeException("el concepto $i no coincide con el XML en $campo");
            }
        }
        // Solo los nodos hijos: los atributos siempre se guardaron (y '' ya normalizado es null).
        foreach ($nuevo as $campo => $valor) {
            if (is_array($valor) && !$vacio($valor) && $vacio($lista[$i][$campo] ?? null)) {
                $lista[$i][$campo] = $valor;
            }
        }
    }
    $doc['Conceptos']['Concepto'] = $esLista ? $lista : $lista[0];
    return $doc;
}

/**
 * Lee un CFDI y lo devuelve como arreglo, con los valores en texto.
 *
 * @param string $file
 * @param string $uuid UUID que debe tener.
 * @return array<string, mixed>
 * @throws RuntimeException Si no es un CFDI legible o su UUID no es $uuid.
 */
function cfdiLeerXml(string $file, string $uuid): array
{
    $previo = libxml_use_internal_errors(true);
    try {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (!$dom->load($file, LIBXML_NONET) || $dom->documentElement?->localName !== 'Comprobante') {
            throw new RuntimeException('el XML no es un CFDI legible');
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previo);
    }
    $cfdi = new SAT\Generated\cfdv40\Comprobante();
    hydrateCfdiFromDom($dom, $cfdi);
    if (strcasecmp(extractCfdiUuid($cfdi), $uuid) !== 0) {
        throw new RuntimeException('el UUID del XML es otro');
    }
    return json_decode(json_encode($cfdi, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Completa los documentos de la colección con lo que se lea de sus XML. Los que no tienen XML, o cuyo XML no
 * corresponde, se anotan en $log y se quedan como están.
 *
 * @param MongoDB\Collection $coleccion sat_comprobantes del sitio.
 * @param list<string> $carpetas Carpetas comprobantes/xmls donde buscar, en orden.
 * @param callable|null $log function(string $mensaje): void
 * @return array{revisados: int, actualizados: int, sin_xml: int, con_errores: int}
 */
function cfdiReconstruir($coleccion, array $carpetas, ?callable $log = null): array
{
    $log ??= fn(string $mensaje) => null;
    $resumen = ['revisados' => 0, 'actualizados' => 0, 'sin_xml' => 0, 'con_errores' => 0];
    // nfUpgrader guarda 20,000 caracteres de salida: se listan los primeros avisos y al final los totales.
    $avisos = 0;
    $avisar = function (string $mensaje) use (&$avisos, $log): void {
        if (++$avisos <= 100) {
            $log($mensaje);
        }
    };
    $lote = [];
    $enviar = function () use (&$lote, $coleccion): void {
        if ($lote) {
            $coleccion->bulkWrite($lote, ['ordered' => false]);
        }
        $lote = [];
    };

    $cursor = $coleccion->find([], [
        'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        'noCursorTimeout' => true,
    ]);
    foreach ($cursor as $doc) {
        $resumen['revisados']++;
        $timbre = $doc['Complemento']['TimbreFiscalDigital'] ?? [];
        $timbre = is_array($timbre) && array_is_list($timbre) ? ($timbre[0] ?? []) : $timbre;
        $uuid = is_array($timbre) ? trim((string) ($timbre['UUID'] ?? $timbre['Uuid'] ?? '')) : '';
        $rfc = is_array($doc['Emisor'] ?? null) ? trim((string) ($doc['Emisor']['Rfc'] ?? '')) : '';
        $nombre = $uuid !== '' ? $uuid : (string) $doc['_id'];

        // RFC y UUID forman la ruta: se aceptan solo con su formato.
        $file = null;
        if (preg_match('/^[A-Z0-9Ñ&]{12,13}$/iuD', $rfc) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $uuid)) {
            foreach ($carpetas as $carpeta) {
                if (is_file("$carpeta/$rfc/$uuid.xml")) {
                    $file = "$carpeta/$rfc/$uuid.xml";
                    break;
                }
            }
        }
        if ($file === null) {
            $resumen['sin_xml']++;
            $avisar("$nombre: no se encontró su XML");
            continue;
        }

        try {
            $completo = cfdiCompletarDocumento($doc, cfdiLeerXml($file, $uuid));
        } catch (RuntimeException | JsonException $e) {
            $resumen['con_errores']++;
            $avisar("$nombre: " . $e->getMessage());
            continue;
        }
        if ($completo === $doc) {
            continue;
        }
        $tipos = cfdiTiposDocumento($completo);
        // Solo lo reconstruido. tipos_version no se toca: el resto del documento lo convierte
        // cfdiNormalizarPendientes().
        $set = [];
        foreach (['InformacionGlobal', 'CfdiRelacionados', 'Impuestos'] as $campo) {
            if (($completo[$campo] ?? null) !== ($doc[$campo] ?? null)) {
                $set[$campo] = $tipos['set'][$campo] ?? $completo[$campo];
            }
        }
        if (($completo['Conceptos'] ?? null) !== ($doc['Conceptos'] ?? null)) {
            $set['Conceptos.Concepto'] = $tipos['set']['Conceptos.Concepto'];
        }
        $lote[] = ['updateOne' => [['_id' => $doc['_id']], ['$set' => $set]]];
        $resumen['actualizados']++;
        if (count($lote) >= 500) {
            $enviar();
        }
    }
    $enviar();
    if ($avisos > 100) {
        $log('... y ' . ($avisos - 100) . ' aviso(s) más');
    }
    return $resumen;
}
