<?php

namespace Tests\Unit;

use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BaseStorageTest.php';   // FakeMongoCollection
require_once dirname(__DIR__, 2) . '/includes/class.Denue.php';
require_once dirname(__DIR__, 2) . '/includes/class.address.php';
require_once dirname(__DIR__, 2) . '/includes/class.embededArray.php';

/**
 * Al limpiar un control y guardar, el campo se elimina del documento.
 */
class ClearedFieldsTest extends TestCase
{
    private const ID = '65a000000000000000000001';

    protected function tearDown(): void
    {
        $_POST = [];
    }

    /** @param array<string, mixed> $doc */
    private static function collection(array $doc): FakeMongoCollection
    {
        $collection = new FakeMongoCollection();
        $collection->updateOne(['_id' => new ObjectId(self::ID)], ['$set' => $doc]);
        $collection->updates = [];
        return $collection;
    }

    private static function dataset(FakeMongoCollection $collection): \dataset
    {
        return new \dataset(['collection' => $collection, '_id' => self::ID, 'nameprefix' => 'f']);
    }

    /**
     * Guarda un control sobre un documento y devuelve cómo quedó.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function saveOne(string $class, array $options, array $doc, array $post): array
    {
        $collection = self::collection($doc);
        $dataset = self::dataset($collection);
        new $class($options + ['dataset' => &$dataset, 'field' => 'c']);
        $_POST['f'] = $post;
        $this->assertFalse($dataset->save());
        return $collection->raw(self::ID);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: mixed, 3: mixed}> */
    public static function clearedControls(): array
    {
        return [
            'inputText' => ['inputText', [], 'x', ''],
            'inputHidden' => ['inputHidden', [], 'x', ''],
            'textArea' => ['textArea', [], 'x', ''],
            'inputMCE' => ['inputMCE', [], 'x', ''],
            'inputNumber' => ['inputNumber', [], 5, ''],
            'inputSpinner' => ['inputSpinner', [], 5, ''],
            'inputRating' => ['inputRating', [], 3, ''],
            'inputColor' => ['inputColor', [], '#ffffff', ''],
            'inputDate' => ['inputDate', [], '2026-01-01', ''],
            'inputTime' => ['inputTime', [], '10:00', ''],
            'inputDateTime' => ['inputDateTime', [], '2026-01-01T10:00', ''],
            'Select' => ['Select', [], 'a', ''],
            'Select mongoid' => ['Select', ['format' => \Select::formatMongoID], self::ID, ''],
            'Select múltiple' => ['Select', ['multiple' => true], ['a'], null],
            'SelectIcon múltiple' => ['SelectIcon', ['multiple' => true], ['a'], null],
            'inputCheckBoxs' => ['inputCheckBoxs', [], ['leer' => true], null],
            'inputRadios' => ['inputRadios', [], 'a', null],
            'mapmarker' => ['mapmarker', [], ['lat' => '1', 'lng' => '2'], ['lat' => '', 'lng' => '']],
            'mapmarker GeoJSON' => ['mapmarker', ['type' => \mapmarker::GeoJSON], ['type' => 'Point', 'coordinates' => [2.0, 1.0]], ['lat' => '', 'lng' => '']],
            'inputaddress' => ['inputaddress', [], ['street' => 'A'], ['street' => '', 'lat' => '', 'lng' => '']],
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('clearedControls')]
    public function testClearedControlRemovesTheField(string $class, array $options, mixed $stored, mixed $sent): void
    {
        $doc = $this->saveOne($class, $options, ['c' => $stored, 'otro' => 1], $sent === null ? [] : ['c' => $sent]);

        $this->assertArrayNotHasKey('c', $doc);
        $this->assertSame(1, $doc['otro']);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('clearedControls')]
    public function testClearedControlRemovesTheSubfield(string $class, array $options, mixed $stored, mixed $sent): void
    {
        $doc = $this->saveOne($class, ['field' => 'p.c'] + $options, ['p' => ['c' => $stored, 'otro' => 1]], $sent === null ? [] : ['p.c' => $sent]);

        $this->assertSame(['otro' => 1], $doc['p']);
    }

    public function testZeroAndUncheckedBoxAreValues(): void
    {
        $this->assertSame(0, $this->saveOne('inputNumber', ['validate' => 'integer'], ['c' => 5], ['c' => '0'])['c']);
        $this->assertFalse($this->saveOne('inputCheckBox', [], ['c' => true], [])['c']);
        $this->assertFalse($this->saveOne('inputCheckBox', ['field' => 'p.c'], ['p' => ['c' => true]], [])['p']['c']);
    }

    public function testClearedTextDoesNotRecoverItsDefault(): void
    {
        $collection = self::collection(['c' => 'x']);
        $dataset = self::dataset($collection);
        new \inputText(['dataset' => &$dataset, 'field' => 'c', 'default' => 'Z']);
        $_POST['f'] = ['c' => ''];
        $dataset->save();

        $reloaded = self::dataset($collection);
        $this->assertSame('', (new \inputText(['dataset' => &$reloaded, 'field' => 'c', 'default' => 'Z']))->value);
    }

    public function testControlsThatSendNothingKeepTheStoredValue(): void
    {
        foreach (['label' => [], 'inputFile' => ['path' => '/tmp/x'], 'inputFiles' => ['dir' => '/tmp']] as $class => $options) {
            $this->assertSame('x', $this->saveOne($class, $options, ['c' => 'x'], [])['c'], $class);
        }
    }

    public function testSaveWritesOnlyTheFormFieldsAndPageChanges(): void
    {
        $collection = self::collection(['c' => 'x', 'ajeno' => 1, 'anidado' => ['a' => 1]]);
        $dataset = self::dataset($collection);
        new \inputText(['dataset' => &$dataset, 'field' => 'c']);
        $dataset->info['total'] = 9;
        $dataset->info['anidado']['a'] = 2;
        $_POST['f'] = ['c' => 'y'];
        $dataset->save();

        $set = $collection->updates[0]['$set'];
        ksort($set);
        $this->assertSame(['anidado', 'c', 'total'], array_keys($set));
        $this->assertSame(2, $collection->raw(self::ID)['anidado']['a']);
    }

    public function testAddressOmitsClearedSubfields(): void
    {
        $doc = $this->saveOne('inputaddress', [], ['c' => ['street' => 'A', 'external_number' => '12', 'lat' => 1.5, 'lng' => 2.5]],
            ['c' => ['street' => 'A', 'external_number' => '', 'lat' => '1.5', 'lng' => '2.5']]);

        $this->assertSame(['street' => 'A', 'lat' => 1.5, 'lng' => 2.5], $doc['c']);
    }

    public function testAddressFrozenFieldsIgnoreTheBrowser(): void
    {
        $sent = ['c' => ['country' => 'HACK', 'street' => 'B']];

        $this->assertSame('México', $this->saveOne('inputaddress', ['frozen' => ['country']], ['c' => ['country' => 'México']], $sent)['c']['country']);
        $this->assertSame('Chile', $this->saveOne('inputaddress', ['frozen' => ['country'], 'defaults' => ['country' => 'Chile']], [], $sent)['c']['country']);
        $this->assertArrayNotHasKey('country', $this->saveOne('inputaddress', ['frozen' => ['country']], [], $sent)['c']);
    }

    public function testAddressDefaultsOnlyFillANewAddress(): void
    {
        $value = function (array $options): string {
            $html = (string) new \inputaddress($options + ['name' => 'd', 'showmap' => false, 'denue' => false, 'defaults' => ['external_number' => '99']]);
            preg_match('/id="d_external_number".*?value="([^"]*)"/s', $html, $match);
            $this->assertStringContainsString('name="d[lat]" value=""', $html);   // startpoint no se envía
            return $match[1];
        };

        $this->assertSame('99', $value([]));
        $this->assertSame('', $value(['value' => ['street' => 'A']]));
        $this->assertSame('99', $value(['value' => ['street' => 'A'], 'frozen' => ['external_number']]));
    }

    public function testMapmarkerValidation(): void
    {
        $map = new \mapmarker(['name' => 'u', 'required' => true]);

        $this->assertFalse($map->is_valid(['lat' => '', 'lng' => '']));
        $this->assertFalse($map->is_valid(['lat' => 'x', 'lng' => '1']));
        $this->assertTrue($map->is_valid(['lat' => '0', 'lng' => '-100.5']));
    }

    public function testEmbeddedMissingFields(): void
    {
        $rules = [
            'activo' => ['class' => 'inputCheckBox'],
            'tipo' => ['class' => 'inputRadios', 'clearable' => true],
            'nombre' => ['class' => 'inputText', 'clearable' => false],
        ];

        $this->assertSame(['activo' => false, 'tipo' => null], \embededArray::addMissing($rules, []));
        $this->assertSame('a', \embededArray::addMissing($rules, ['tipo' => 'a'])['tipo']);
        $this->assertSame(['nombre' => 'x', 'tipo' => '', 'activo' => ''], \embededArray::itemForDialog($rules, ['nombre' => 'x', 'tipo' => null]));
        $this->assertTrue(\embededArray::isEmptyValue(''));
        $this->assertFalse(\embededArray::isEmptyValue(0));
        $this->assertFalse(\embededArray::isEmptyValue(false));
    }
}
