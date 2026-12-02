<?php
/**
 * CFDI: los comprobantes importados antes de 2026.5 no tienen Impuestos, CfdiRelacionados, InformacionGlobal ni los
 * nodos hijos de cada concepto. Se agregan desde los XML guardados en comprobantes/xmls (ver sat/cfdireconstruir.php).
 */
return [
    'version' => '2026.5',
    'description' => 'CFDI: agrega impuestos, relacionados e información global a los comprobantes ya importados',
    'up' => function (MongoDB\Database $db, callable $log, array $ctx): void {
        if ($db->sat_comprobantes->findOne([], ['projection' => ['_id' => 1]]) === null) {
            return;
        }
        $docroot = rtrim((string) ($ctx['docroot'] ?? $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
        $carpeta = $docroot . '/comprobantes/xmls';
        // Sin la carpeta lo más probable es un --docroot equivocado: se falla para que la migración quede pendiente.
        if ($docroot === '' || !is_dir($carpeta)) {
            throw new RuntimeException("No existe $carpeta. Indique --docroot=<document root del sitio>, o cree la carpeta vacía si el sitio ya no conserva los XML.");
        }
        require_once dirname(__DIR__) . '/sat/cfdireconstruir.php';
        // Los workers de descarga guardaron un tiempo los XML en la carpeta del framework (ver processExtractedFile()).
        $r = cfdiReconstruir($db->sat_comprobantes, array_unique([$carpeta, dirname(__DIR__) . '/comprobantes/xmls']), $log);
        $log("{$r['revisados']} comprobante(s): {$r['actualizados']} actualizados, {$r['sin_xml']} sin XML, {$r['con_errores']} con error");
    },
];
