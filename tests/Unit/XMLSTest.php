<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/class.XMLS.php';

/**
 * XMLS: acceso como arreglo y lectura de un DOMElement. La serialización se prueba en XMLSGeneratorTest.
 */
class XMLSTest extends TestCase
{
    private function lista(): \XMLS
    {
        return new class extends \XMLS {
            public $tagName = 'lista';
            public $containervar = 'elementos';
            public $elementos = [];
        };
    }

    public function testArrayAccessUsesTheContainer(): void
    {
        $lista = $this->lista();
        $lista[] = 'a';
        $lista['clave'] = 'b';

        $this->assertInstanceOf(\ArrayAccess::class, $lista);
        $this->assertSame(['a', 'clave' => 'b'], $lista->elementos);
        $this->assertSame('a', $lista[0]);
        $this->assertTrue(isset($lista['clave']));
        unset($lista['clave']);
        $this->assertFalse(isset($lista['clave']));
        $this->assertNull($lista['clave']);
    }

    public function testArrayAccessWithoutContainer(): void
    {
        $xml = new \XMLS();
        $this->assertFalse(isset($xml[0]));
        $this->assertNull($xml[0]);

        $this->expectException(\RuntimeException::class);
        $xml[] = 'a';
    }

    public function testDeserializeReadsAttributesAndChildren(): void
    {
        $child = new class extends \XMLS {
            public $nombre = '';
        };
        $parent = new class extends \XMLS {
            public $id = '';
            public $persona = [];
        };
        $dom = new \DOMDocument();
        $dom->loadXML('<grupo id="7"><persona nombre="Ana"/><persona nombre="Luis"/></grupo>');

        $parent->deserialize($dom->documentElement, [], ['\\persona' => $child::class]);

        $this->assertSame('grupo', $parent->tagName);
        $this->assertSame('7', $parent->id);
        $this->assertSame(['Ana', 'Luis'], array_map(fn($p) => $p->nombre, $parent->persona));
    }
}
