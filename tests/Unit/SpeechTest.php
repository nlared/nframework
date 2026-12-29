<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Texto a voz: nfSpeakJs() y nframework/js/speech.js (este último con node, si está instalado).
 */
class SpeechTest extends TestCase
{
    public function testWithoutOptionsKeepsTheSimpleCall(): void
    {
        $this->assertSame('speak("Su turno es el 25");', nfSpeakJs('Su turno es el 25'));
    }

    public function testKeepsOnlyKnownOptionsWithTheirType(): void
    {
        $js = nfSpeakJs('Hola', [
            'lang' => 'en-US', 'voice' => 'Paulina', 'rate' => '1.5', 'pitch' => 'x', 'volume' => 0,
            'interrupt' => 1, 'onend' => 'alert(1)', 'extra' => ['a'],
        ]);
        $this->assertSame('speak("Hola", {"lang":"en-US","voice":"Paulina","rate":1.5,"volume":0,"interrupt":true});', $js);
    }

    public function testEscapesTheText(): void
    {
        $js = nfSpeakJs("\"); alert(1); </script><script>");
        $this->assertStringNotContainsString('</script>', $js);
        $this->assertStringStartsWith('speak("\\"); alert(1);', $js);
        $this->assertStringStartsWith('speak("', nfSpeakJs("inv\xE1lido"), 'UTF-8 inválido no debe romper el JS');
    }

    public function testJavascript(): void
    {
        exec('command -v node', $found, $missing);
        if ($missing !== 0) {
            $this->markTestSkipped('Requiere node.');
        }
        exec('node ' . escapeshellarg(dirname(__DIR__) . '/js/speech.test.js') . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }
}
