<?php

namespace Tests\Unit;

use InvalidArgumentException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use PHPUnit\Framework\TestCase;

/**
 * nfTableSchema::record() y recordFilter(): datos de la API o de la IA → lo que guardaría el formulario.
 */
class NfTableRecordTest extends TestCase
{
    private const ID = '65a000000000000000000001';

    private static function fields(): array
    {
        return \nfTableSchema::normalizeFields([
            ['field' => 'nombre', 'type' => 'inputText', 'required' => true, 'options' => ['uppercase' => true]],
            ['field' => 'correo', 'type' => 'inputText', 'options' => ['validate' => 'email']],
            ['field' => 'total', 'type' => 'inputNumber', 'options' => ['min' => 0, 'max' => 100]],
            ['field' => 'alta', 'type' => 'inputDate'],
            ['field' => 'cita', 'type' => 'inputDateTime'],
            ['field' => 'activo', 'type' => 'inputCheckBox'],
            ['field' => 'estado', 'type' => 'Select', 'items' => "a=Abierto\nc=Cerrado"],
            ['field' => 'permisos', 'type' => 'inputCheckBoxs', 'items' => "leer=Leer\nborrar=Borrar"],
            ['field' => 'cliente', 'type' => 'Select', 'ajax' => ['collection' => 'clientes', 'label' => ['nombre'], 'value' => '_id', 'columns' => ['nombre']]],
            ['field' => 'direccion.cp', 'type' => 'inputText'],
            ['field' => 'partidas', 'type' => 'embededArray', 'subfields' => [
                ['field' => 'producto', 'type' => 'inputText', 'required' => true],
                ['field' => 'cantidad', 'type' => 'inputNumber'],
            ]],
            ['field' => 'folio', 'type' => 'inputText', 'options' => ['readonly' => true]],
            ['field' => 'foto', 'type' => 'inputFile'],
        ]);
    }

    public function testConvertsLikeTheForm(): void
    {
        $r = \nfTableSchema::record(self::fields(), [
            'nombre' => ' ana ', 'correo' => 'a@b.mx', 'total' => 12.5, 'alta' => '2026-12-29', 'cita' => '2026-12-29T10:30:00-06:00',
            'activo' => 'sí', 'estado' => 'a', 'permisos' => ['leer'], 'cliente' => self::ID,
            'direccion' => ['cp' => '01234'], 'partidas' => [['producto' => 'Papel', 'cantidad' => '3']],
        ]);

        $this->assertSame([], $r['errors']);
        $set = $r['set'];
        $this->assertSame('ANA', $set['nombre']);
        $this->assertSame(12.5, $set['total']);
        $this->assertEquals(new UTCDateTime(strtotime('2026-12-29 00:00 UTC') * 1000), $set['alta']);
        $this->assertEquals(new UTCDateTime(strtotime('2026-12-29 16:30 UTC') * 1000), $set['cita']);
        $this->assertTrue($set['activo']);
        $this->assertSame(['leer' => true], $set['permisos']);
        $this->assertEquals(new ObjectId(self::ID), $set['cliente']);
        $this->assertSame('01234', $set['direccion.cp']);
        $this->assertSame([['producto' => 'Papel', 'cantidad' => 3.0]], $set['partidas']);
        $this->assertSame([['field' => 'cliente', 'collection' => 'clientes', 'value' => '_id', 'values' => [self::ID]]], $r['refs']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalid(): array
    {
        return [
            'operador de MongoDB' => [['correo' => ['$ne' => 1]], 'correo'],
            'campo desconocido' => [['rol' => 'admin'], 'rol'],
            'subcampo desconocido' => [['direccion' => ['x' => 1]], 'direccion.x'],
            'correo' => [['correo' => 'no'], 'correo'],
            'fuera de rango' => [['total' => 101], 'total'],
            'no es número' => [['total' => 'doce'], 'total'],
            'fecha imposible' => [['alta' => '2026-02-30'], 'alta'],
            'hora faltante' => [['cita' => '2026-02-20'], 'cita'],
            'opción' => [['estado' => 'x'], 'estado'],
            'casilla' => [['permisos' => ['root']], 'permisos'],
            'referencia' => [['cliente' => 'Ana'], 'cliente'],
            'solo lectura' => [['folio' => '1'], 'folio'],
            'archivo' => [['foto' => 'x'], 'foto'],
            'elemento embebido' => [['partidas' => [['producto' => 'a', 'x' => 1]]], 'partidas'],
            'embebido requerido' => [['partidas' => [['cantidad' => 1]]], 'partidas'],
            'borrar requerido' => [['nombre' => null], 'nombre'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testRejects(array $data, string $field): void
    {
        $r = \nfTableSchema::record(self::fields(), $data, true);
        $this->assertSame([$field], array_keys($r['errors']));
        $this->assertSame([], $r['set']);
    }

    public function testPartialOnlyTouchesWhatItReceives(): void
    {
        $r = \nfTableSchema::record(self::fields(), ['correo' => null, 'total' => 0], true);
        $this->assertSame(['correo'], $r['unset']);
        $this->assertSame(['total' => 0.0], $r['set']);

        $full = \nfTableSchema::record(self::fields(), []);
        $this->assertSame(['nombre' => 'Requerido.'], $full['errors']);
        $this->assertSame(['activo' => false], $full['set']);
    }

    public function testReadableDropsCredentials(): void
    {
        $fields = \nfTableSchema::normalizeFields([['field' => 'nombre', 'type' => 'inputText'], ['field' => 'api_token', 'type' => 'inputText']]);
        $this->assertSame(['nombre'], array_column(\nfTableSchema::readable($fields), 'field'));
    }

    public function testFilterConvertsValues(): void
    {
        $filter = \nfTableSchema::recordFilter(self::fields(), [
            'total' => ['gte' => '10', 'lt' => '500'], 'cliente' => self::ID, 'activo' => 'true', 'permisos' => 'leer', 'alta' => '2026-12-29',
        ]);
        $this->assertSame(['$gte' => 10.0, '$lt' => 500.0], $filter['total']);
        $this->assertEquals(['$eq' => new ObjectId(self::ID)], $filter['cliente']);
        $this->assertSame(['$eq' => true], $filter['activo']);
        $this->assertSame(['$eq' => true], $filter['permisos.leer']);
        $this->assertInstanceOf(UTCDateTime::class, $filter['alta']['$eq']);
    }

    public function testFilterRejectsOperatorsAndUnknownFields(): void
    {
        foreach ([['total' => ['$gt' => 1]], ['password' => 'x'], ['$where' => '1'], ['total' => ['gt' => ['a']]], ['foto' => 'x']] as $input) {
            try {
                \nfTableSchema::recordFilter(self::fields(), $input);
                $this->fail(json_encode($input));
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Leída de MongoDB la definición trae BSONDocument/BSONArray: las opciones del campo no deben perderse. */
    public function testDefinitionReadFromMongoKeepsOptions(): void
    {
        $doc = fn (array $d) => new \MongoDB\Model\BSONDocument($d);
        $list = fn (array $d) => new \MongoDB\Model\BSONArray($d);
        $fields = \nfTableSchema::normalizeFields($list([
            $doc(['field' => 'correo', 'type' => 'inputText', 'options' => $doc(['validate' => 'email'])]),
            $doc(['field' => 'total', 'type' => 'inputNumber', 'options' => $doc(['min' => 0, 'max' => 100])]),
            $doc(['field' => 'folio', 'type' => 'inputText', 'options' => $doc(['readonly' => true])]),
            $doc(['field' => 'ciudad', 'type' => 'inputText', 'suggest' => $doc(['mode' => 'self'])]),
            $doc(['field' => 'partidas', 'type' => 'embededArray', 'subfields' => $list([
                $doc(['field' => 'cantidad', 'type' => 'inputNumber', 'options' => $doc(['min' => 1])]),
            ])]),
        ]));

        $this->assertSame('self', $fields[3]['suggest']['mode'] ?? null);
        $this->assertEquals(1, $fields[4]['subfields'][0]['options']['min'] ?? null);
        $errors = \nfTableSchema::record($fields, ['correo' => 'no', 'total' => 500, 'folio' => 'X'])['errors'];
        $this->assertSame(['correo', 'total', 'folio'], array_keys($errors));
    }
}
