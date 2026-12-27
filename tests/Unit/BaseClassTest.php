<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Base;

/**
 * Test suite for Base and baseInput classes
 */
class BaseClassTest extends TestCase
{
    /**
     * Test Base class instantiation with options
     */
    public function testBaseConstructorWithOptions(): void
    {
        $options = [
            'name' => 'test_name',
            'value' => 'test_value',
            'id' => 'test_id'
        ];

        $base = new Base($options);

        $this->assertEquals('test_name', $base->name);
        $this->assertEquals('test_value', $base->value);
        $this->assertEquals('test_id', $base->id);
    }

    /**
     * Test Base class with empty options
     */
    public function testBaseConstructorEmpty(): void
    {
        $base = new Base();
        $this->assertIsArray($base->tags);
        $this->assertEmpty($base->tags);
    }

    /**
     * Test Base class dynamic property assignment
     */
    public function testBaseDynamicProperties(): void
    {
        $base = new Base([
            'custom_prop' => 'custom_value',
            'another_prop' => 123
        ]);

        $this->assertEquals('custom_value', $base->custom_prop);
        $this->assertEquals(123, $base->another_prop);
    }
}
