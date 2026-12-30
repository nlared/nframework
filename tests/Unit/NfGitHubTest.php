<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/includes/class.nfGitHub.php';

/** Inicio de sesión en GitHub de Admin → Actualizar, con respuestas simuladas. */
class NfGitHubTest extends TestCase
{
    public function testRepoOnlyFromGitHub(): void
    {
        $this->assertSame(['owner' => 'nlared', 'name' => 'nframework'], \nfGitHub::repo('https://github.com/nlared/nframework.git'));
        $this->assertSame(['owner' => 'a', 'name' => 'b.c'], \nfGitHub::repo('https://usuario@github.com/a/b.c'));
        $this->assertSame(['owner' => 'a', 'name' => 'b'], \nfGitHub::repo('git@github.com:a/b.git'));
        foreach (['git@github.com.ejemplo.com:a/b.git', 'git@gitlab.com:a/b.git', 'https://github.com.ejemplo.com/a/b', 'https://gitlab.com/a/b', ''] as $url) {
            $this->assertNull(\nfGitHub::repo($url), $url);
        }
    }

    public function testTokenUrlAsksOnlyForContents(): void
    {
        parse_str((string) parse_url(\nfGitHub::tokenUrl('nlared', 'nframework sitio'), PHP_URL_QUERY), $q);
        $this->assertSame('write', $q['contents']);
        $this->assertSame('nlared', $q['target_name']);
        $this->assertSame(['name', 'description', 'target_name', 'expires_in', 'contents'], array_keys($q));
    }

    public function testDeviceFlow(): void
    {
        $r = \nfGitHub::deviceStart('Iv1.0123456789', fn () => ['device_code' => 'dc', 'user_code' => 'AB-12', 'verification_uri' => 'https://malo.example', 'interval' => 1]);
        $this->assertSame(['dc', 'AB-12', 'https://github.com/login/device', 5], [$r['device_code'], $r['user_code'], $r['verification_uri'], $r['interval']]);

        $poll = fn (array $answer) => \nfGitHub::devicePoll('Iv1.0123456789', 'dc', fn () => $answer);
        $this->assertSame(['status' => 'pending'], $poll(['error' => 'authorization_pending']));
        $this->assertSame(['status' => 'slow_down', 'interval' => 12], $poll(['error' => 'slow_down', 'interval' => 12]));
        $this->assertSame(['status' => 'ok', 'token' => 'gho_x'], $poll(['access_token' => 'gho_x']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('canceló');
        $poll(['error' => 'access_denied']);
    }

    public function testUser(): void
    {
        $token = 'github_pat_' . str_repeat('a', 30);
        $this->assertSame('ana', \nfGitHub::user($token, function ($url, $data, $headers) use ($token) {
            $this->assertSame(['https://api.github.com/user', ['Authorization: Bearer ' . $token]], [$url, $headers]);
            return ['login' => 'ana'];
        }));
        foreach ([[$token, ['message' => 'Bad credentials']], ["x\r\nHost: y", ['login' => 'ana']]] as [$t, $answer]) {
            try {
                \nfGitHub::user($t, fn () => $answer);
                $this->fail('Se aceptó');
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString($token, $e->getMessage());
            }
        }
    }
}
