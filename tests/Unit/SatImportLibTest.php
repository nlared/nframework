<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/class.XMLS.php';
require_once __DIR__ . '/../../sat/importlib.php';

class SatImportLibTest extends TestCase
{
  private function hidratar(string $hijos): \SAT\Generated\cfdv40\Comprobante
  {
    $dom = new \DOMDocument();
    $dom->loadXML('<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" Total="1160">' . $hijos . '</cfdi:Comprobante>');
    $cfdi = new \SAT\Generated\cfdv40\Comprobante();
    hydrateCfdiFromDom($dom, $cfdi);
    return $cfdi;
  }

  public function testCopiaImpuestosRelacionadosEInformacionGlobal(): void
  {
    $cfdi = $this->hidratar(
      '<cfdi:InformacionGlobal Periodicidad="01" Meses="02" Año="2026"/>'
      . '<cfdi:CfdiRelacionados TipoRelacion="04"><cfdi:CfdiRelacionado UUID="u1"/><cfdi:CfdiRelacionado UUID="u2"/></cfdi:CfdiRelacionados>'
      . '<cfdi:Conceptos><cfdi:Concepto Importe="1000"><cfdi:Impuestos><cfdi:Traslados>'
      . '<cfdi:Traslado Base="600" Importe="96"/><cfdi:Traslado Base="400" Importe="64"/>'
      . '</cfdi:Traslados></cfdi:Impuestos></cfdi:Concepto></cfdi:Conceptos>'
      . '<cfdi:Impuestos TotalImpuestosTrasladados="160"><cfdi:Traslados><cfdi:Traslado Base="1000" Importe="160"/></cfdi:Traslados></cfdi:Impuestos>'
    );

    $this->assertSame('2026', $cfdi->InformacionGlobal->{'Año'});
    $this->assertSame('04', $cfdi->CfdiRelacionados->TipoRelacion);
    $this->assertSame('u2', $cfdi->CfdiRelacionados->CfdiRelacionado[1]->UUID);
    $this->assertSame('1000', $cfdi->Conceptos->Concepto[0]->Importe);
    $this->assertSame('64', $cfdi->Conceptos->Concepto[0]->Impuestos->Traslados->Traslado[1]->Importe);
    // El nodo del comprobante, no el del concepto.
    $this->assertSame('160', $cfdi->Impuestos->TotalImpuestosTrasladados);
    $this->assertSame('1000', $cfdi->Impuestos->Traslados->Traslado->Base);
  }

  public function testCfdiRelacionadosRepetidoYNodosAusentes(): void
  {
    $cfdi = $this->hidratar('<cfdi:CfdiRelacionados TipoRelacion="04"/><cfdi:CfdiRelacionados TipoRelacion="07"/>');

    $this->assertSame('07', $cfdi->CfdiRelacionados[1]->TipoRelacion);
    $this->assertSame('', $cfdi->Impuestos);
    $this->assertSame('', $cfdi->InformacionGlobal);
  }

  /**
   * Importa un CFDI mínimo en un sitio temporal con una colección falsa.
   *
   * @param bool $bloqueado Pone una carpeta en la ruta del XML para que no se pueda escribir (falla incluso como root).
   * @return array{error: ?string, insertados: int, guardado: bool}
   */
  private function importar(bool $bloqueado): array
  {
    $sitio = sys_get_temp_dir() . '/' . uniqid('satimport_', true);
    $destino = $sitio . '/comprobantes/xmls/AAA010101AAA/uuid-1.xml';
    mkdir($bloqueado ? $destino : $sitio . '/comprobantes', 0777, true);
    $origen = $sitio . '/origen.xml';
    file_put_contents($origen, '<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" Total="1160">'
      . '<cfdi:Emisor Rfc="AAA010101AAA"/><cfdi:Complemento>'
      . '<tfd:TimbreFiscalDigital xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" UUID="uuid-1"/>'
      . '</cfdi:Complemento></cfdi:Comprobante>');

    $coleccion = new class {
      public int $insertados = 0;

      public function findOne(...$args): mixed
      {
        return null;
      }

      public function insertOne($documento): object
      {
        $this->insertados++;
        return new class {
          public function getInsertedId(): string
          {
            return 'id';
          }
        };
      }
    };

    $previos = [$GLOBALS['m'] ?? null, $GLOBALS['config'] ?? null, $_SERVER['DOCUMENT_ROOT'] ?? null];
    $GLOBALS['m'] = (object) ['pruebas' => (object) ['sat_comprobantes' => $coleccion]];
    $GLOBALS['config'] = ['sitedb' => 'pruebas'];
    $_SERVER['DOCUMENT_ROOT'] = $sitio;
    $error = null;
    ob_start();
    try {
      processExtractedFile($origen);
    } catch (\RuntimeException $e) {
      $error = $e->getMessage();
    } finally {
      ob_end_clean();
      [$GLOBALS['m'], $GLOBALS['config'], $docroot] = $previos;
      if ($docroot === null) {
        unset($_SERVER['DOCUMENT_ROOT']);
      } else {
        $_SERVER['DOCUMENT_ROOT'] = $docroot;
      }
      $guardado = is_file($destino);
      delTree($sitio);
    }
    return ['error' => $error, 'insertados' => $coleccion->insertados, 'guardado' => $guardado];
  }

  public function testNoRegistraElCfdiSiNoSePuedeGuardarElXml(): void
  {
    $r = $this->importar(true);

    $this->assertStringStartsWith('No se pudo guardar el XML en ', (string) $r['error']);
    $this->assertSame(0, $r['insertados']);
  }

  public function testGuardaElXmlYRegistraElCfdi(): void
  {
    $this->assertSame(['error' => null, 'insertados' => 1, 'guardado' => true], $this->importar(false));
  }
}
