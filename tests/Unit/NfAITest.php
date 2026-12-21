<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/class.nfAI.php';
require_once __DIR__ . '/../../includes/class.TablefIA.php';

/**
 * Proveedores de IA: catálogo, normalización, cifrado de llaves y forma de las peticiones/respuestas de
 * OpenAI, compatibles y Gemini (sin llamar a la red). TablefIA: esquema y normalización de la respuesta.
 */
class NfAITest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => ['ok' => ['type' => 'boolean']],
        'required' => ['ok'],
        'additionalProperties' => false,
    ];

    private function provider(string $preset, array $extra = []): array
    {
        $catalog = \nfAI::catalog();
        return \nfAI::normalize($extra + ['id' => $preset, 'preset' => $preset, 'type' => $catalog[$preset]['type'], 'model' => 'modelo-x']);
    }

    public function testCatalogIsConsistent(): void
    {
        foreach (\nfAI::catalog() as $key => $c) {
            $this->assertContains($c['type'], \nfAI::TYPES, $key);
            $this->assertContains($c['json_mode'], $c['json_modes'], $key);
            $this->assertContains($c['key'], ['required', 'optional', 'none'], $key);
            $this->assertNotSame('', $c['label'], $key);
        }
        $this->assertSame('object', \nfAI::catalog()['deepseek']['json_mode']);
    }

    public function testNormalizeFillsDefaults(): void
    {
        $p = \nfAI::normalize(['id' => 'local', 'preset' => 'ollama', 'type' => 'openai_compatible', 'max_tokens' => 10, 'timeout' => 9999]);
        $this->assertSame('http://127.0.0.1:11434/v1', $p['base_url']);
        $this->assertSame('Ollama (local)', $p['name']);
        $this->assertSame('schema', $p['json_mode']);
        $this->assertSame(256, $p['max_tokens']);
        $this->assertSame(600, $p['timeout']);
        $this->assertSame('', $p['effort']);

        // Preset que no corresponde al tipo: se usa el genérico del tipo.
        $p = \nfAI::normalize(['id' => 'x', 'preset' => 'ollama', 'type' => 'openai', 'effort' => 'max', 'json_mode' => 'nada']);
        $this->assertSame('openai', $p['preset']);
        $this->assertSame('', $p['effort'], 'max no es un esfuerzo de OpenAI');
        $this->assertSame('schema', $p['json_mode']);
        $this->assertSame('https://api.openai.com/v1', $p['base_url']);

        $p = \nfAI::normalize(['id' => 'c', 'type' => 'anthropic', 'base_url' => 'https://proxy.local/']);
        $this->assertSame('https://proxy.local', $p['base_url']);
        $this->assertSame('claude-opus-5-5', $p['model']);
    }

    public function testPickDefaultFirstOrById(): void
    {
        $a = ['id' => 'a', 'default' => false];
        $b = ['id' => 'b', 'default' => true];
        $this->assertSame('b', \nfAI::pick([$a, $b])['id']);
        $this->assertSame('a', \nfAI::pick([$a, ['id' => 'c', 'default' => false]])['id']);
        $this->assertSame('a', \nfAI::pick([$a, $b], 'a')['id']);
        try {
            \nfAI::pick([$a], 'z');
            $this->fail('Aceptó un id inexistente');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('«z»', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        \nfAI::pick([]);
    }

    public function testValidationError(): void
    {
        $ok = $this->provider('ollama');
        $this->assertSame('', \nfAI::validationError($ok));
        $this->assertNotSame('', \nfAI::validationError($ok, ['ollama']), 'id repetido');
        $this->assertNotSame('', \nfAI::validationError(['id' => 'Mal Id'] + $ok));
        $this->assertNotSame('', \nfAI::validationError(['base_url' => 'file:///etc/passwd'] + $ok));
        $this->assertNotSame('', \nfAI::validationError(['base_url' => 'https://u:p@host/v1'] + $ok));
        $this->assertNotSame('', \nfAI::validationError(['model' => 'con espacio'] + $ok));
        $this->assertNotSame('', \nfAI::validationError($this->provider('openai')), 'OpenAI exige llave');
        $this->assertSame('', \nfAI::validationError($this->provider('openai', ['api_key' => 'env:OPENAI_API_KEY'])));
    }

    public function testKeyEncryptionRoundTrip(): void
    {
        $secret = random_bytes(32);
        $enc = \nfAI::encryptKey('sk-secreta-1234', $secret);
        $this->assertStringStartsWith('enc:', $enc);
        $this->assertStringNotContainsString('secreta', $enc);
        $this->assertSame('sk-secreta-1234', \nfAI::decryptKey($enc, $secret));
        $this->assertNotSame($enc, \nfAI::encryptKey('sk-secreta-1234', $secret), 'IV aleatorio');
        $this->assertSame('', \nfAI::encryptKey('', $secret));
        $this->assertSame('env:MI_LLAVE', \nfAI::encryptKey('env:MI_LLAVE', $secret));
        putenv('NF_AI_TEST_VAR=valor-env');
        $this->assertSame('valor-env', \nfAI::decryptKey('env:NF_AI_TEST_VAR'));
        putenv('NF_AI_TEST_VAR');
        $this->expectException(\RuntimeException::class);
        \nfAI::decryptKey($enc, random_bytes(32));
    }

    public function testOpenAiRequestWithSchema(): void
    {
        $p = $this->provider('openai', ['effort' => 'low']);
        $r = \nfAI::buildRequest($p, 'sk-1', 'Sistema', 'Usuario', self::SCHEMA, 'mi esquema');
        $this->assertSame('https://api.openai.com/v1/chat/completions', $r['url']);
        $this->assertContains('Authorization: Bearer sk-1', $r['headers']);
        $this->assertSame('modelo-x', $r['body']['model']);
        $this->assertSame([['role' => 'system', 'content' => 'Sistema'], ['role' => 'user', 'content' => 'Usuario']], $r['body']['messages']);
        $this->assertSame(16000, $r['body']['max_completion_tokens']);
        $this->assertArrayNotHasKey('max_tokens', $r['body']);
        $this->assertSame(['type' => 'json_schema', 'json_schema' => ['name' => 'mi_esquema', 'strict' => true, 'schema' => self::SCHEMA]], $r['body']['response_format']);
        $this->assertSame('low', $r['body']['reasoning_effort']);
    }

    public function testCompatibleModes(): void
    {
        $r = \nfAI::buildRequest($this->provider('ollama'), '', 'S', 'U', self::SCHEMA);
        $this->assertSame('http://127.0.0.1:11434/v1/chat/completions', $r['url']);
        $this->assertSame(16000, $r['body']['max_tokens']);
        $this->assertEmpty(preg_grep('/^Authorization/', $r['headers']), 'sin llave no se envía Authorization');

        $r = \nfAI::buildRequest($this->provider('deepseek'), 'k', 'S', 'U', self::SCHEMA);
        $this->assertSame(['type' => 'json_object'], $r['body']['response_format']);
        $this->assertStringContainsString('"additionalProperties":false', $r['body']['messages'][0]['content'], 'el esquema va en las instrucciones');

        $r = \nfAI::buildRequest($this->provider('compatible', ['base_url' => 'http://ia.local/v1', 'json_mode' => 'prompt']), '', 'S', 'U', self::SCHEMA);
        $this->assertArrayNotHasKey('response_format', $r['body']);
        $this->assertStringStartsWith("S\n\nResponda únicamente con un objeto JSON", $r['body']['messages'][0]['content']);
    }

    public function testGeminiRequest(): void
    {
        $object = \nfAI::buildRequest($this->provider('gemini'), 'g-1', 'S', 'U', self::SCHEMA);
        $this->assertSame(['maxOutputTokens' => 16000, 'responseMimeType' => 'application/json'], $object['body']['generationConfig'], 'por omisión, objeto JSON');
        $this->assertStringContainsString('JSON Schema', $object['body']['systemInstruction']['parts'][0]['text']);
        $r = \nfAI::buildRequest($this->provider('gemini', ['model' => 'gemini/x', 'json_mode' => 'schema']), 'g-1', 'S', 'U', self::SCHEMA);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini%2Fx:generateContent', $r['url']);
        $this->assertContains('x-goog-api-key: g-1', $r['headers']);
        $this->assertSame(['parts' => [['text' => 'S']]], $r['body']['systemInstruction'], 'con esquema estricto las instrucciones no cambian');
        $this->assertSame([['role' => 'user', 'parts' => [['text' => 'U']]]], $r['body']['contents']);
        $this->assertSame(['maxOutputTokens' => 16000, 'responseMimeType' => 'application/json', 'responseJsonSchema' => self::SCHEMA], $r['body']['generationConfig']);
    }

    public function testParseOpenAiResponses(): void
    {
        $ok = json_encode([
            'model' => 'gpt-x',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"ok":true}']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 3, 'prompt_tokens_details' => ['cached_tokens' => 4]],
        ]);
        $this->assertSame(['data' => ['ok' => true], 'usage' => ['input' => 10, 'output' => 3, 'cache' => 4], 'model' => 'gpt-x'], \nfAI::parseResponse('openai', 200, $ok));

        $cases = [
            [200, ['choices' => [['finish_reason' => 'stop', 'message' => ['refusal' => 'No', 'content' => null]]]], 'no respondió'],
            [200, ['choices' => [['finish_reason' => 'length', 'message' => ['content' => '{"ok"']]]], 'no terminó'],
            [401, ['error' => ['message' => 'bad key']], 'no es válida'],
            [429, ['error' => ['message' => 'quota']], 'saturado'],
            [400, ['error' => ['message' => 'response_format no soportado']], 'response_format no soportado'],
        ];
        foreach ($cases as [$status, $body, $expected]) {
            try {
                \nfAI::parseResponse('openai_compatible', $status, json_encode($body));
                $this->fail("Aceptó HTTP {$status}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    public function testParseGeminiResponses(): void
    {
        $ok = json_encode([
            'modelVersion' => 'gemini-x',
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [
                ['text' => 'pensando…', 'thought' => true],
                ['text' => '{"ok":'], ['text' => 'false}'],
            ]]]],
            'usageMetadata' => ['promptTokenCount' => 7, 'candidatesTokenCount' => 2, 'thoughtsTokenCount' => 5, 'cachedContentTokenCount' => 1],
        ]);
        $this->assertSame(['data' => ['ok' => false], 'usage' => ['input' => 7, 'output' => 7, 'cache' => 1], 'model' => 'gemini-x'], \nfAI::parseResponse('gemini', 200, $ok));

        foreach ([['promptFeedback' => ['blockReason' => 'SAFETY']], ['candidates' => [['finishReason' => 'SAFETY']]]] as $body) {
            try {
                \nfAI::parseResponse('gemini', 200, json_encode($body));
                $this->fail('Aceptó una respuesta bloqueada');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('no respondió', $e->getMessage());
            }
        }
    }

    public function testExtractJson(): void
    {
        $this->assertSame(['a' => 1], \nfAI::extractJson(' {"a":1} '));
        $this->assertSame(['a' => 1], \nfAI::extractJson("Claro:\n```json\n{\"a\":1}\n```\nListo."));
        $this->assertSame(['a' => ['b' => 2]], \nfAI::extractJson('Respuesta: {"a":{"b":2}} gracias'));
        foreach (['', '[1,2]', 'sin json'] as $bad) {
            try {
                \nfAI::extractJson($bad);
                $this->fail("Aceptó {$bad}");
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testPickByModelSelector(): void
    {
        $a = \nfAI::normalize(['id' => 'anthropic', 'type' => 'anthropic', 'model' => 'claude-opus-5-5', 'models' => 'claude-haiku-5-5, claude-sonnet-5-5 claude-opus-5-5']);
        $o = \nfAI::normalize(['id' => 'ollama', 'preset' => 'ollama', 'type' => 'openai_compatible', 'model' => 'llama3:8b', 'models' => ['qwen3:4b'], 'default' => true]);
        $this->assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5'], $a['models'], 'lista de texto, sin repetir el principal');
        $this->assertSame(['claude-opus-5-5', 'claude-haiku-5-5', 'claude-sonnet-5-5'], \nfAI::models($a));

        $this->assertSame('claude-opus-5-5', \nfAI::pick([$a, $o], 'anthropic')['model']);
        $this->assertSame('claude-haiku-5-5', \nfAI::pick([$a, $o], 'anthropic:claude-haiku-5-5')['model']);
        $this->assertSame('qwen3:4b', \nfAI::pick([$a, $o], 'ollama:qwen3:4b')['model'], 'el modelo puede llevar «:»');
        $p = \nfAI::pick([$a, $o], 'claude-sonnet-5-5');
        $this->assertSame(['anthropic', 'claude-sonnet-5-5'], [$p['id'], $p['model']], 'solo el modelo');
        $this->assertSame('ollama', \nfAI::pick([$a, $o], 'llama3:8b')['id'], 'modelo con «:» sin id');

        $b = ['id' => 'otro', 'model' => 'claude-haiku-5-5', 'models' => [], 'default' => true];
        $this->assertSame('otro', \nfAI::pick([$a, $b], 'claude-haiku-5-5')['id'], 'el predeterminado gana');

        foreach (['anthropic:gpt-x' => 'no está configurado en el proveedor', 'nada' => '«nada»'] as $sel => $msg) {
            try {
                \nfAI::pick([$a, $o], $sel);
                $this->fail("Aceptó {$sel}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
        $this->assertNotSame('', \nfAI::validationError(['models' => ['bien', 'con espacio']] + $o));
        $this->assertSame('', \nfAI::validationError($o));
    }

    public function testEffortAdjustsToProvider(): void
    {
        $anthropic = $this->provider('anthropic');
        $openai = $this->provider('openai');
        $this->assertSame('max', \nfAI::effortFor($anthropic, 'max'));
        $this->assertSame('', \nfAI::effortFor($anthropic, ''));
        $this->assertSame('high', \nfAI::effortFor($openai, 'max'), 'el mayor que no pase del pedido');
        $this->assertSame('high', \nfAI::effortFor($openai, 'xhigh'));
        $this->assertSame('low', \nfAI::effortFor($openai, 'low'));
        $this->assertSame('', \nfAI::effortFor($this->provider('gemini'), 'high'), 'sin esfuerzo en el catálogo');
        $this->assertSame('low', \nfAI::effortFor($openai, 'none'), 'sin nivel menor: el menor del proveedor');
        $this->assertSame('none', \nfAI::effortFor($this->provider('ollama'), 'none'), 'compatibles: tal cual');
        $this->assertSame('low', \nfAI::effortFor($this->provider('ollama'), 'low'));
        $this->assertSame('none', \nfAI::buildRequest(\nfAI::withOptions($this->provider('ollama'), ['effort' => 'none']), '', 'S', 'U', self::SCHEMA)['body']['reasoning_effort']);

        $p = \nfAI::withOptions($openai, ['effort' => 'max', 'model' => 'otro', 'max_tokens' => 500, 'timeout' => 9999]);
        $this->assertSame(['high', 'otro', 500, 600], [$p['effort'], $p['model'], $p['max_tokens'], $p['timeout']]);
        $this->assertSame('medium', \nfAI::withOptions($this->provider('openai', ['effort' => 'medium']), [])['effort'], 'el del proveedor');
        $this->assertSame('high', \nfAI::buildRequest($p, 'k', 'S', 'U', self::SCHEMA)['body']['reasoning_effort']);

        $this->expectException(\RuntimeException::class);
        \nfAI::effortFor($anthropic, 'extremo');
    }

    public function testFiles(): void
    {
        // PNG de 1×1.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
        $path = tempnam(sys_get_temp_dir(), 'nfai') . '.png';
        file_put_contents($path, $png);
        try {
            $f = \nfAI::file($path);
            $this->assertSame(['mime' => 'image/png', 'data' => base64_encode($png), 'name' => basename($path)], $f);
        } finally {
            unlink($path);
        }
        $this->assertSame('image/png', \nfAI::file('data:image/png;base64,' . base64_encode($png))['mime']);
        $pdf = \nfAI::file(['data' => "%PDF-1.4\n%âãÏÓ\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF", 'name' => '../factura.pdf']);
        $this->assertSame(['application/pdf', 'factura.pdf'], [$pdf['mime'], $pdf['name']]);

        foreach (['/no/existe.png', 'data:image/png;base64,***', ['data' => '<?php echo 1;', 'mime' => 'image/png']] as $bad) {
            try {
                \nfAI::file($bad);
                $this->fail('Aceptó un adjunto inválido');
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }

        $img = ['mime' => 'image/png', 'data' => 'QUJD', 'name' => 'a.png'];
        $doc = ['mime' => 'application/pdf', 'data' => 'UERG', 'name' => 'f.pdf'];
        $r = \nfAI::buildRequest($this->provider('openai'), 'k', 'S', 'Lee', self::SCHEMA, 'x', [$img, $doc]);
        $this->assertSame([
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,QUJD']],
            ['type' => 'file', 'file' => ['filename' => 'f.pdf', 'file_data' => 'data:application/pdf;base64,UERG']],
            ['type' => 'text', 'text' => 'Lee'],
        ], $r['body']['messages'][1]['content']);
        $r = \nfAI::buildRequest($this->provider('gemini'), 'k', 'S', 'Lee', self::SCHEMA, 'x', [$img]);
        $this->assertSame([['inlineData' => ['mimeType' => 'image/png', 'data' => 'QUJD']], ['text' => 'Lee']], $r['body']['contents'][0]['parts']);
        $this->assertSame('Lee', \nfAI::anthropicContent('Lee', []));
        $this->assertSame([
            ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/png', 'data' => 'QUJD']],
            ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => 'UERG'], 'title' => 'f.pdf'],
            ['type' => 'text', 'text' => 'Lee'],
        ], \nfAI::anthropicContent('Lee', [$img, $doc]));
    }

    public function testTextMode(): void
    {
        $r = \nfAI::buildRequest($this->provider('deepseek'), 'k', 'S', 'U', null);
        $this->assertArrayNotHasKey('response_format', $r['body']);
        $this->assertSame('S', $r['body']['messages'][0]['content'], 'sin esquema en las instrucciones');
        $r = \nfAI::buildRequest($this->provider('gemini'), 'k', 'S', 'U', null);
        $this->assertSame(['maxOutputTokens' => 16000], $r['body']['generationConfig']);

        $ok = json_encode(['model' => 'm', 'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'Hola']]]]);
        $this->assertSame(['text' => 'Hola', 'usage' => ['input' => 0, 'output' => 0, 'cache' => 0], 'model' => 'm'], \nfAI::parseResponse('openai', 200, $ok, false));
        $this->expectException(\RuntimeException::class);
        \nfAI::parseResponse('openai', 200, json_encode(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => ' ']]]]), false);
    }

    public function testTablefiaAnswerSchemaAndNormalization(): void
    {
        $schema = \TablefIA::answerSchema(['collections' => ['pedidos' => [], 'clientes' => []]]);
        $this->assertSame(['pedidos', 'clientes'], $schema['properties']['coleccion']['enum']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(array_keys($schema['properties']), $schema['required'], 'todos requeridos (modo estricto de OpenAI)');

        // Un modelo sin esquema estricto devuelve el pipeline como arreglo y columnas mezcladas.
        $this->assertSame([
            'coleccion' => 'pedidos',
            'pipeline' => '[{"$match":{"estado":"pagado"}}]',
            'columnas' => ['total'],
            'explicacion' => '',
        ], \TablefIA::normalizeAnswer(['coleccion' => 'pedidos', 'pipeline' => [['$match' => ['estado' => 'pagado']]], 'columnas' => ['total', 3, null]]));
        $this->assertSame(['coleccion' => '', 'pipeline' => '[]', 'columnas' => [], 'explicacion' => ''], \TablefIA::normalizeAnswer([]));
    }
}
