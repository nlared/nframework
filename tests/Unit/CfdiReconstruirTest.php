<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../sat/cfdireconstruir.php';

/** sat_comprobantes en memoria: find() y bulkWrite() con $set. */
class CfdiMemoryCollection
{
    /** @var list<array<mixed>> */
    public array $writes = [];

    /** @param list<array<string, mixed>> $docs */
    public function __construct(public array $docs)
    {
    }

    public function find($filter = [], $options = [])
    {
        return $this->docs;
    }

    public function bulkWrite($ops, $options = [])
    {
        foreach ($ops as $op) {
            [$filter, $update] = $op['updateOne'];
            $this->writes[] = $update['$set'];
            foreach ($this->docs as &$doc) {
                if ($doc['_id'] === $filter['_id']) {
                    foreach ($update['$set'] as $ruta => $valor) {
                        if ($ruta === 'Conceptos.Concepto') {
                            $doc['Conceptos']['Concepto'] = $valor;
                        } else {
                            $doc[$ruta] = $valor;
                        }
                    }
                }
            }
            unset($doc);
        }
    }
}

class CfdiReconstruirTest extends TestCase
{
    private const UUID = '11111111-2222-3333-4444-555555555555';
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/nf_cfdi_' . bin2hex(random_bytes(4));
        mkdir($this->tmp . '/AAA010101AAA', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmp . '/*/*') as $f) {
            unlink($f);
        }
        rmdir($this->tmp . '/AAA010101AAA');
        rmdir($this->tmp);
    }

    private function xml(string $uuid = self::UUID): void
    {
        $imp = '<cfdi:Impuestos TotalImpuestosTrasladados="160"><cfdi:Traslados><cfdi:Traslado Base="1000" Importe="160"/></cfdi:Traslados></cfdi:Impuestos>';
        file_put_contents($this->tmp . '/AAA010101AAA/' . self::UUID . '.xml', '<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4">'
            . '<cfdi:CfdiRelacionados TipoRelacion="04"/><cfdi:Emisor Rfc="AAA010101AAA"/>'
            . '<cfdi:Conceptos><cfdi:Concepto Descripcion="Servicio" Importe="1000">' . $imp . '</cfdi:Concepto></cfdi:Conceptos>' . $imp
            . '<cfdi:Complemento><tfd:TimbreFiscalDigital xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" UUID="' . $uuid . '"/></cfdi:Complemento></cfdi:Comprobante>');
    }

    /** @param array<string, mixed> $extra */
    private function doc(array $extra = []): array
    {
        return $extra + [
            '_id' => 1, 'Emisor' => ['Rfc' => 'AAA010101AAA'], 'Impuestos' => '', 'CfdiRelacionados' => [], 'nota' => 'sitio',
            'Conceptos' => ['Concepto' => [['Descripcion' => 'Servicio', 'Importe' => 1000.0, 'cuenta' => '601']]],
            'Complemento' => ['TimbreFiscalDigital' => ['UUID' => self::UUID]],
            'tipos_version' => 1,
        ];
    }

    public function testAgregaLoQueFaltaYConservaLoDelSitio(): void
    {
        $this->xml();
        $col = new CfdiMemoryCollection([$this->doc()]);

        $r = cfdiReconstruir($col, [$this->tmp]);

        $this->assertSame(['revisados' => 1, 'actualizados' => 1, 'sin_xml' => 0, 'con_errores' => 0], $r);
        $doc = $col->docs[0];
        $this->assertSame(160.0, $doc['Impuestos']['TotalImpuestosTrasladados']);
        $this->assertSame('04', $doc['CfdiRelacionados']['TipoRelacion']);
        $this->assertSame(1000.0, $doc['Conceptos']['Concepto'][0]['Impuestos']['Traslados']['Traslado']['Base']);
        $this->assertSame('601', $doc['Conceptos']['Concepto'][0]['cuenta']);
        $this->assertSame(['CfdiRelacionados', 'Impuestos', 'Conceptos.Concepto'], array_keys($col->writes[0]));

        // Segunda pasada: no hay nada que escribir.
        $this->assertSame(0, cfdiReconstruir($col, [$this->tmp])['actualizados']);
        $this->assertCount(1, $col->writes);
    }

    public function testNoTocaLosQueNoCorresponden(): void
    {
        $this->xml();
        $c = ['Descripcion' => 'Servicio'];
        $col = new CfdiMemoryCollection([
            $this->doc(['Conceptos' => ['Concepto' => [$c, $c]]]),
            $this->doc(['Conceptos' => ['Concepto' => [['Descripcion' => 'Otro']]]]),
            $this->doc(['Emisor' => ['Rfc' => '../AAA010101AAA']]),
            $this->doc(['Emisor' => ['Rfc' => 'BBB010101BBB']]),
        ]);
        $log = [];
        $r = cfdiReconstruir($col, [$this->tmp], function ($m) use (&$log) { $log[] = $m; });

        $this->assertSame(['revisados' => 4, 'actualizados' => 0, 'sin_xml' => 2, 'con_errores' => 2], $r);
        $this->assertCount(4, $log);
        $this->assertSame([], $col->writes);
    }

    public function testRechazaXmlConOtroUuid(): void
    {
        $this->xml('99999999-2222-3333-4444-555555555555');
        $this->assertSame(1, cfdiReconstruir(new CfdiMemoryCollection([$this->doc()]), [$this->tmp])['con_errores']);
    }

    public function testConceptoUnicoGuardadoComoObjeto(): void
    {
        $this->xml();
        $col = new CfdiMemoryCollection([$this->doc(['Conceptos' => ['Concepto' => ['Descripcion' => 'Servicio']]])]);
        cfdiReconstruir($col, [$this->tmp]);
        $this->assertSame(160.0, $col->docs[0]['Conceptos']['Concepto']['Impuestos']['Traslados']['Traslado']['Importe']);
    }
}
