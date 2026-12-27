<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Test suite for helper functions
 */
class HelperFunctionsTest extends TestCase
{
    /**
     * Test booltotag function with true value
     */
    public function testBooltotagTrue(): void
    {
        $result = booltotag('disabled', true);
        $this->assertEquals(' disabled="true"', $result);
    }

    /**
     * Test booltotag function with false value
     */
    public function testBooltotagFalse(): void
    {
        $result = booltotag('disabled', false);
        $this->assertEquals(' disabled="false"', $result);
    }

    /**
     * Test strtotag function with value
     */
    public function testStrtotagWithValue(): void
    {
        $result = strtotag('id', 'myId');
        $this->assertEquals(' id="myId"', $result);
    }

    /**
     * Test strtotag function with empty value
     */
    public function testStrtotagEmpty(): void
    {
        $result = strtotag('id', '');
        $this->assertEquals('', $result);
    }

    /**
     * Test strtotag function with null value
     */
    public function testStrtotagNull(): void
    {
        $result = strtotag('id', null);
        $this->assertEquals('', $result);
    }

    /**
     * Test icontotag function with value
     */
    public function testIcontotagWithValue(): void
    {
        $result = icontotag('data-icon', 'fa fa-home');
        $this->assertEquals(' data-icon="fa fa-home"', $result);
    }

    /**
     * Test icontotag function with quotes in value
     */
    public function testIcontotagWithQuotes(): void
    {
        $result = icontotag('data-icon', 'icon with "quotes"');
        $this->assertEquals(' data-icon="icon with \'quotes\'"', $result);
    }

    /**
     * Test icontotag function with empty tag
     */
    public function testIcontotagEmptyTag(): void
    {
        $result = icontotag('', 'value');
        $this->assertEquals('', $result);
    }
}
