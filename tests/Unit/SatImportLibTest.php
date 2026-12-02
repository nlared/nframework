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
}
