<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/class.Table.php';
require_once __DIR__ . '/../../includes/class.Tablef.php';

/**
 * Table y TableF: HTML, JavaScript de inicio y consulta que se guarda en la sesión (sin MongoDB).
 */
class TableTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['nframework', 'javas'] as $name) {
            $this->saved[$name] = $GLOBALS[$name] ?? null;
        }
        $_SESSION = [];
        $GLOBALS['nframework'] = new class {
            public array $csss = [];
            public array $jss = [];
            public string $lang = 'es-MX';
            public array $languages = ['es-MX' => ['datatables' => []]];
            private int $count = 0;
            public function addjqueryui(): void {}
            public function counters(string $v): int
            {
                return $this->count++;
            }
        };
        $GLOBALS['javas'] = new class {
            public string $js = '';
            public function addjs($js, $where = 'general'): void
            {
                $this->js .= $js;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $GLOBALS[$name] = $value;
        }
        $_SESSION = [];
    }

    private function ajaxTable(): \Table
    {
        $table = new \Table();
        $table->Ajax([
            'id' => 'tabla1', 'db' => 'pruebas', 'collection' => 'productos',
            'header' => '<th>Nombre</th><th>Precio</th>', 'columns' => ['nombre', 'precio'],
            'pipeline' => [['$match' => ['activo' => true]]],
        ]);
        return $table;
    }

    public function testRendersPhpRows(): void
    {
        $table = new \Table(['header' => '<th>A</th><th>B</th>']);
        $table->data[] = ['uno', 'dos'];
        $html = (string) $table;

        $this->assertStringContainsString('<table id="DataTables_Table_0"', $html);
        $this->assertStringContainsString('<thead><th>A</th><th>B</th></thead>', $html);
        $this->assertStringContainsString('<tbody><tr><td>uno</td><td>dos</td></tr></tbody>', $html);
        $this->assertStringContainsString('datatables["DataTables_Table_0"]=', $GLOBALS['javas']->js);
        $this->assertSame('DataTables_Table_1', (new \Table())->id);
    }

    public function testAjaxKeepsTheQueryInTheSession(): void
    {
        $html = (string) $this->ajaxTable();

        $saved = $_SESSION['datatable']['tabla1'];
        $this->assertSame('productos', $saved['collection']);
        $this->assertSame([['$match' => ['activo' => true]]], $saved['pipeline']);
        $this->assertStringNotContainsString('<tbody>', $html);
        $this->assertStringContainsString('/nframework/datatable.php?id=tabla1', $GLOBALS['javas']->js);
        $this->assertStringNotContainsString('productos', $html . $GLOBALS['javas']->js, 'La consulta no llega al navegador');
    }

    public function testTableFKeepsOriginalPipelineAndTitles(): void
    {
        $filters = [['id' => 'nombre', 'label' => 'Nombre', 'type' => 'string']];
        $tablef = new \TableF(['table' => $this->ajaxTable(), 'filters' => $filters]);
        $this->assertStringContainsString('/nframework/datatablee.php?id=tabla1&type=csv', (string) $tablef);

        $saved = $_SESSION['datatable']['tabla1'];
        $this->assertSame($saved['pipeline'], $saved['original']);
        $this->assertSame($filters, $saved['filters']);
        $this->assertSame(['Nombre', 'Precio'], $saved['titles']);
    }
}
