<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/class.Job.php';
require_once __DIR__ . '/../../includes/class.nfPush.php';
require_once __DIR__ . '/../../includes/class.nfPushJob.php';

/**
 * Notificaciones push: validación de la suscripción que manda el navegador, servicios push permitidos, forma del
 * mensaje y qué se hace con cada respuesta del servicio.
 */
class NfPushTest extends TestCase
{
    private const P256DH = 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM';
    private const AUTH = 'tBHItJI5svbpez7KI4CCXg';

    private function sub(string $endpoint = 'https://fcm.googleapis.com/fcm/send/abc:123', array $extra = []): array
    {
        return array_replace_recursive([
            'endpoint' => $endpoint,
            'expirationTime' => null,
            'keys' => ['p256dh' => self::P256DH, 'auth' => self::AUTH],
        ], $extra);
    }

    public function testNormalizeValidSubscription(): void
    {
        $sub = \nfPush::normalizeSubscription($this->sub());
        $this->assertSame([
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc:123',
            'keys' => ['p256dh' => self::P256DH, 'auth' => self::AUTH],
            'contentEncoding' => 'aes128gcm',
        ], $sub);
        // También en JSON, como llega por POST, y con la codificación que declara el navegador.
        $json = json_encode($this->sub('https://updates.push.services.mozilla.com/wpush/v2/x', ['contentEncoding' => 'aesgcm']));
        $this->assertSame('aesgcm', \nfPush::normalizeSubscription($json)['contentEncoding']);
        $this->assertSame('aes128gcm', \nfPush::normalizeSubscription($this->sub(extra: ['contentEncoding' => 'rot13']))['contentEncoding']);
    }

    public function testNormalizeRejectsUnsafeOrBrokenSubscriptions(): void
    {
        $this->assertNull(\nfPush::normalizeSubscription(null));
        $this->assertNull(\nfPush::normalizeSubscription('no es json'));
        $this->assertNull(\nfPush::normalizeSubscription($this->sub('http://fcm.googleapis.com/x')), 'sin https');
        $this->assertNull(\nfPush::normalizeSubscription($this->sub('https://127.0.0.1/x')), 'host interno');
        $this->assertNull(\nfPush::normalizeSubscription($this->sub('https://intranet.local/admin')), 'host desconocido');
        $this->assertNull(\nfPush::normalizeSubscription($this->sub('https://user:pw@fcm.googleapis.com/x')), 'con credenciales');
        $this->assertNull(\nfPush::normalizeSubscription($this->sub(extra: ['keys' => ['p256dh' => 'corta']])));
        $this->assertNull(\nfPush::normalizeSubscription($this->sub(extra: ['keys' => ['auth' => ['$ne' => 1]]])), 'inyección');
        $this->assertNull(\nfPush::normalizeSubscription(['endpoint' => ['$gt' => '']] + $this->sub()));
        $this->assertNull(\nfPush::normalizeSubscription($this->sub('https://fcm.googleapis.com/' . str_repeat('a', 2100))));
    }

    public function testAllowedHosts(): void
    {
        $this->assertTrue(\nfPush::allowedHost('fcm.googleapis.com'));
        $this->assertTrue(\nfPush::allowedHost('updates.push.services.mozilla.com'));
        $this->assertTrue(\nfPush::allowedHost('web.push.apple.com'));
        $this->assertTrue(\nfPush::allowedHost('db5p.notify.windows.com'));
        $this->assertTrue(\nfPush::allowedHost('FCM.googleapis.com.'));
        $this->assertFalse(\nfPush::allowedHost('evilfcm.googleapis.com'), 'sufijo sin punto');
        $this->assertFalse(\nfPush::allowedHost('fcm.googleapis.com.evil.com'));
        $this->assertFalse(\nfPush::allowedHost('push.ejemplo.com'));
        $this->assertTrue(\nfPush::allowedHost('push.ejemplo.com', ['ejemplo.com']));
        $this->assertNotNull(\nfPush::normalizeSubscription($this->sub('https://push.ejemplo.com/x'), ['ejemplo.com']));
    }

    public function testMessage(): void
    {
        $this->assertSame(['title' => 'Mi sitio', 'body' => 'Hola'], \nfPush::message('Hola', 'Mi sitio'));
        $msg = \nfPush::message([
            'title' => '  Pedido  ', 'body' => 'Folio 1', 'url' => '/pedidos?id=1', 'icon' => 'https://cdn.ejemplo.com/i.png',
            'image' => '//evil.com/x.png', 'badge' => 'javascript:alert(1)', 'tag' => 'p1', 'count' => '-3',
            'requireInteraction' => 1, 'silent' => 0, 'data' => ['id' => 1], 'otra' => 'x',
        ]);
        $this->assertSame([
            'title' => 'Pedido', 'body' => 'Folio 1', 'url' => '/pedidos?id=1', 'icon' => 'https://cdn.ejemplo.com/i.png',
            'tag' => 'p1', 'count' => 0, 'requireInteraction' => true, 'data' => ['id' => 1],
        ], $msg);
        $this->assertArrayNotHasKey('url', \nfPush::message(['body' => 'x', 'url' => 'http://otro.com/']));
    }

    public function testMessageSizeLimits(): void
    {
        $msg = \nfPush::message(['title' => 'T', 'body' => str_repeat('ñ', 5000)]);
        $this->assertLessThanOrEqual(\nfPush::MAX_PAYLOAD, strlen(\nfPush::encode($msg)));
        $this->assertLessThanOrEqual(1001, mb_strlen($msg['body']));

        $this->expectException(\InvalidArgumentException::class);
        \nfPush::message(['title' => 'T', 'data' => ['x' => str_repeat('a', 5000)]]);
    }

    public function testMessageNeedsText(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \nfPush::message(['url' => '/x'], 'Sitio');
    }

    public function testOutcome(): void
    {
        $this->assertSame('sent', \nfPush::outcome(201));
        $this->assertSame('expired', \nfPush::outcome(410));
        $this->assertSame('expired', \nfPush::outcome(404));
        $this->assertSame('failed', \nfPush::outcome(429));
        $this->assertSame('failed', \nfPush::outcome(500));
        $this->assertSame('failed', \nfPush::outcome(null), 'sin respuesta: se conserva');
    }

    public function testUserIdsAndId(): void
    {
        $oid = new \MongoDB\BSON\ObjectId('64b7f0c2a1b2c3d4e5f60718');
        $ids = \nfPush::userIds([$oid, '64b7f0c2a1b2c3d4e5f60718', '64B7F0C2A1B2C3D4E5F60719', 'x', ['$ne' => 1], null]);
        $this->assertSame(['64b7f0c2a1b2c3d4e5f60718', '64b7f0c2a1b2c3d4e5f60719'], array_map('strval', $ids));
        $this->assertSame(hash('sha256', 'https://a'), \nfPush::id('https://a'));
    }

    public function testDeviceIds(): void
    {
        $a = str_repeat('a', 64);
        $this->assertSame([$a], \nfPush::deviceIds([$a, $a, 'corto', str_repeat('A', 64), ['$ne' => 1], null]));
        $this->assertSame([$a], \nfPush::deviceIds($a));
    }

    public function testIdsFromRows(): void
    {
        $rows = [['64b7f0c2a1b2c3d4e5f60718', 'ana'], ['64b7f0c2a1b2c3d4e5f60719', 'luis'], ['x', 'otro'], ['64b7f0c2a1b2c3d4e5f60718', 'ana']];
        $ids = \nfPush::idsFromRows(['_id', 'username'], $rows);
        $this->assertSame(['64b7f0c2a1b2c3d4e5f60718', '64b7f0c2a1b2c3d4e5f60719'], array_map('strval', $ids));
        $this->assertSame(['64b7f0c2a1b2c3d4e5f60719'], array_map('strval', \nfPush::idsFromRows(['username', 'uid'], [['a', '64b7f0c2a1b2c3d4e5f60719']], 'uid')));

        $this->expectException(\InvalidArgumentException::class);
        \nfPush::idsFromRows(['username', 'total'], $rows);
    }

    public function testSubject(): void
    {
        $this->assertSame('mailto:yo@ejemplo.com', \nfPush::subject(['subject' => 'yo@ejemplo.com'], []));
        $this->assertSame('https://www.ejemplo.com', \nfPush::subject(['subject' => 'https://www.ejemplo.com'], []));
        $this->assertSame('mailto:web@ejemplo.com', \nfPush::subject(['subject' => 'basura'], ['email' => 'web@ejemplo.com']));
        $this->assertSame('https://www.ejemplo.com', \nfPush::subject([], ['url' => 'https://www.ejemplo.com/']));
        $this->assertSame('https://dev.ejemplo.local', \nfPush::subject([], ['url' => 'http://dev.ejemplo.local', 'cookie_domain' => 'dev.ejemplo.local']));
    }

    public function testJobDocument(): void
    {
        $job = new \nfPushJob(['users' => ['64b7f0c2a1b2c3d4e5f60718'], 'message' => ['title' => 'x']]);
        $doc = $job->toJobDocument(1000);
        $this->assertSame('nfPushJob', $doc['class']);
        $this->assertSame('default', $doc['queue']);
        $this->assertSame(['title' => 'x'], $doc['payload']['message']);
    }
}
