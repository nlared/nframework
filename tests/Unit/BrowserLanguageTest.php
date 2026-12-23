<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * nfBrowserLanguage(): idioma según Accept-Language.
 */
class BrowserLanguageTest extends TestCase
{
    /** @return list<array{mixed, string}> */
    public static function headers(): array
    {
        return [
            ['es-MX', 'es-MX'],
            ['es-ES', 'es-MX'],
            ['es-419', 'es-MX'],
            ['es', 'es-MX'],
            ['es-MX,es;q=0.9,en;q=0.8', 'es-MX'],
            ['en-US', 'en-US'],
            ['en-US,en;q=0.9', 'en-US'],
            ['en', 'en-US'],
            ['fr', 'en-US'],
            ['*', 'en-US'],
            ['', 'en-US'],
            [null, 'en-US'],
            [str_repeat('x', 500), 'en-US'],
        ];
    }

    #[DataProvider('headers')]
    public function testLanguage(mixed $header, string $expected): void
    {
        $this->assertSame($expected, nfBrowserLanguage($header));
    }
}
