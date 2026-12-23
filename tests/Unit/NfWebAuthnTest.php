<?php

namespace Tests\Unit;

use nfWebAuthn;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SoftAuthenticator.php';

/**
 * Llaves de acceso: ceremonias completas con un autenticador simulado, y reglas de reto y confirmación.
 */
class NfWebAuthnTest extends TestCase
{
    private const USER = '65a1b2c3d4e5f60718293a4b';
    private const RP = 'www.ejemplo.com';
    private const ORIGIN = 'https://www.ejemplo.com';

    private mixed $config;
    private array $session;
    private ?string $host;

    protected function setUp(): void
    {
        $this->config = $GLOBALS['config'];
        $this->session = $_SESSION ?? [];
        $this->host = $_SERVER['HTTP_HOST'] ?? null;
        $GLOBALS['config']['webauthn'] = true;
        $GLOBALS['config']['url'] = self::ORIGIN;
        $_SERVER['HTTP_HOST'] = self::RP;
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['config'] = $this->config;
        $_SESSION = $this->session;
        $_SERVER['HTTP_HOST'] = $this->host;
    }

    /** @return array<string, mixed> Documento guardado tras registrar $key. */
    private function register(SoftAuthenticator $key): array
    {
        $options = nfWebAuthn::creationOptions(random_bytes(32), self::RP, 'Ejemplo', self::USER, 'ana@ejemplo.com');
        $record = nfWebAuthn::verifyRegistration($key->create(nfWebAuthn::toArray($options)), $options, self::ORIGIN);
        return nfWebAuthn::toDocument($record, self::RP, 'Mi llave');
    }

    public function testCreationOptionsForBrowser(): void
    {
        $o = nfWebAuthn::toArray(nfWebAuthn::creationOptions('reto', self::RP, 'Ejemplo', self::USER, 'ana@ejemplo.com', ['AQID']));
        $this->assertSame(SoftAuthenticator::b64('reto'), $o['challenge']);
        $this->assertEquals(['name' => 'Ejemplo', 'id' => self::RP], $o['rp']);
        $this->assertSame(SoftAuthenticator::b64(self::USER), $o['user']['id']);
        $this->assertSame([-7, -257], array_column($o['pubKeyCredParams'], 'alg'));
        $this->assertSame('required', $o['authenticatorSelection']['userVerification']);
        $this->assertSame('required', $o['authenticatorSelection']['residentKey']);
        $this->assertSame('none', $o['attestation']);
        $this->assertSame('AQID', $o['excludeCredentials'][0]['id']);
    }

    public function testRegisterAndSign(): void
    {
        $key = new SoftAuthenticator(self::ORIGIN, self::RP);
        $doc = $this->register($key);
        $this->assertSame(SoftAuthenticator::b64($key->id), $doc['_id']);
        $this->assertSame(self::USER, (string) $doc['user']);
        $this->assertSame(['internal'], $doc['transports']);

        $options = nfWebAuthn::requestOptions(random_bytes(32), self::RP);
        $json = $key->get(nfWebAuthn::toArray($options), self::USER);
        $record = nfWebAuthn::verifyAssertion($json, $options, $doc, self::ORIGIN);
        $this->assertSame(1, $record->counter);
        // Segundo paso: el usuario ya se conoce y el navegador puede omitir userHandle.
        nfWebAuthn::verifyAssertion($key->get(nfWebAuthn::toArray($options), null), $options, $doc, self::ORIGIN, self::USER);
    }

    /** @return array<string, array{callable}> */
    public static function forgeries(): array
    {
        return [
            'otro origen' => [fn ($k) => $k->origin = 'https://phishing.com'],
            'subdominio' => [fn ($k) => $k->origin = 'https://x.www.ejemplo.com'],
            'http' => [fn ($k) => $k->origin = 'http://www.ejemplo.com'],
            'otro dominio (rpId)' => [fn ($k) => $k->rpId = 'phishing.com'],
            'sin verificar al usuario' => [fn ($k) => $k->flags = 0x01],
        ];
    }

    #[DataProvider('forgeries')]
    public function testRejectsForgedAssertion(callable $change): void
    {
        $key = new SoftAuthenticator(self::ORIGIN, self::RP);
        $doc = $this->register($key);
        $options = nfWebAuthn::requestOptions(random_bytes(32), self::RP);
        $change($key);
        $this->expectException(\Throwable::class);
        nfWebAuthn::verifyAssertion($key->get(nfWebAuthn::toArray($options), self::USER), $options, $doc, self::ORIGIN);
    }

    #[DataProvider('forgeries')]
    public function testRejectsForgedRegistration(callable $change): void
    {
        $key = new SoftAuthenticator(self::ORIGIN, self::RP);
        $change($key);
        $this->expectException(\Throwable::class);
        $this->register($key);
    }

    private function assertRejected(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('Se aceptó una respuesta inválida.');
    }

    public function testRejectsWrongChallengeUserKeyAndCounter(): void
    {
        $key = new SoftAuthenticator(self::ORIGIN, self::RP);
        $doc = $this->register($key);
        $options = nfWebAuthn::requestOptions(random_bytes(32), self::RP);
        $array = nfWebAuthn::toArray($options);
        $other = nfWebAuthn::requestOptions(random_bytes(32), self::RP);
        $this->assertRejected(fn () => nfWebAuthn::verifyAssertion($key->get($array, self::USER), $other, $doc, self::ORIGIN));
        // userHandle de otra cuenta, ausente en login, o llave de otro usuario en el segundo paso.
        $this->assertRejected(fn () => nfWebAuthn::verifyAssertion($key->get($array, str_repeat('a', 24)), $options, $doc, self::ORIGIN));
        $this->assertRejected(fn () => nfWebAuthn::verifyAssertion($key->get($array, null), $options, $doc, self::ORIGIN));
        $this->assertRejected(fn () => nfWebAuthn::verifyAssertion($key->get($array, null), $options, $doc, self::ORIGIN, str_repeat('a', 24)));
        // Firma de otra llave que dice ser esta.
        $fake = new SoftAuthenticator(self::ORIGIN, self::RP);
        $fake->id = $key->id;
        $this->assertRejected(fn () => nfWebAuthn::verifyAssertion($fake->get($array, self::USER), $options, $doc, self::ORIGIN));
        // Contador que no avanza: posible llave clonada.
        $this->assertRejected(fn () => nfWebAuthn::verifyAssertion($key->get($array, self::USER), $options, ['counter' => 999] + $doc, self::ORIGIN));
    }

    public function testChallengeIsSingleUseAndBound(): void
    {
        $challenge = nfWebAuthn::newChallenge('login');
        $this->assertSame($challenge, nfWebAuthn::takeChallenge('login'));
        $this->assertRejected(fn () => nfWebAuthn::takeChallenge('login'));

        nfWebAuthn::newChallenge('login');
        $this->assertRejected(fn () => nfWebAuthn::takeChallenge('confirm', self::USER));
        $this->assertArrayNotHasKey('webauthn', $_SESSION);

        nfWebAuthn::newChallenge('twofa', self::USER);
        $this->assertRejected(fn () => nfWebAuthn::takeChallenge('twofa', str_repeat('a', 24)));

        nfWebAuthn::newChallenge('login');
        $_SESSION['webauthn']['exp'] = time() - 1;
        $this->assertRejected(fn () => nfWebAuthn::takeChallenge('login'));
    }

    public function testAvailabilityFollowsConfigAndDomain(): void
    {
        $info = ['passkeys' => [self::RP]];
        $this->assertTrue(nfWebAuthn::available());
        $this->assertTrue(nfWebAuthn::hasPasskeys($info));
        $this->assertFalse(nfWebAuthn::hasPasskeys(['passkeys' => ['otro.com']]));
        $this->assertFalse(nfWebAuthn::hasPasskeys([]));

        $_SERVER['HTTP_HOST'] = 'otro.com';
        $this->assertFalse(nfWebAuthn::available());
        // El segundo factor no depende de la cabecera Host.
        $this->assertTrue(nfWebAuthn::hasPasskeys($info));

        $GLOBALS['config']['url'] = 'http://localhost:8080/';
        $this->assertSame('http://localhost:8080', nfWebAuthn::origin());
        $GLOBALS['config']['url'] = 'http://www.ejemplo.com';
        $this->assertSame(self::ORIGIN, nfWebAuthn::origin());

        $GLOBALS['config']['webauthn'] = '';
        $this->assertFalse(nfWebAuthn::hasPasskeys($info));
        $_SERVER['HTTP_HOST'] = self::RP;
        $this->assertFalse(nfWebAuthn::available());
    }

    public function testConfirmMethodsNeverFallBackToPasswordWithTwoFactors(): void
    {
        $info = ['_id' => self::USER, 'password' => 'hash'];
        $this->assertSame(['password'], nfWebAuthn::confirmMethods($info));
        $this->assertSame(['code'], nfWebAuthn::confirmMethods($info + ['twofa_secret' => 'X']));
        $this->assertSame(['passkey'], nfWebAuthn::confirmMethods($info + ['passkeys' => [self::RP]]));
        $this->assertSame(['passkey', 'code'], nfWebAuthn::confirmMethods($info + ['passkeys' => [self::RP], 'twofa_secret' => 'X']));

        $this->assertTrue(nfWebAuthn::confirmed(['_id' => self::USER]));
        $this->assertFalse(nfWebAuthn::confirmed($info));
        nfWebAuthn::confirm(str_repeat('a', 24));
        $this->assertFalse(nfWebAuthn::confirmed($info));
        nfWebAuthn::confirm(self::USER);
        $this->assertTrue(nfWebAuthn::confirmed($info));
        $_SESSION['webauthn_confirmed']['until'] = time() - 1;
        $this->assertFalse(nfWebAuthn::confirmed($info));
    }
}
