<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * PHPUnit solo ejecuta la clase que se llama como su archivo e ignora las demás sin avisar.
 */
class TestSuiteTest extends TestCase
{
    public function testEachFileHasOnlyItsOwnTestClass(): void
    {
        foreach (glob(dirname(__DIR__) . '/{Unit,Feature}/*Test.php', GLOB_BRACE) as $file) {
            preg_match_all('/^(?:final\s+|abstract\s+)*class\s+(\w+)\s+extends\s+\\\\?(?:\w+\\\\)*TestCase\b/m', (string) file_get_contents($file), $found);
            $this->assertSame([basename($file, '.php')], $found[1], $file . ': una clase de prueba por archivo, con el nombre del archivo');
        }
    }
}
