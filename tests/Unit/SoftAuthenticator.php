<?php

namespace Tests\Unit;

/**
 * Autenticador WebAuthn por software (ES256, attestation none) para probar nfWebAuthn sin navegador.
 */
class SoftAuthenticator
{
    public string $id;
    public int $counter = 0;
    /** UP | UV. */
    public int $flags = 0x05;
    private \OpenSSLAsymmetricKey $key;

    public function __construct(public string $origin, public string $rpId)
    {
        $this->id = random_bytes(32);
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    public static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Respuesta de navigator.credentials.create() a las opciones (arreglo de nfWebAuthn::toArray()). */
    public function create(array $options): string
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];
        // COSE_Key {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
            . "\x22\x58\x20" . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $auth = $this->authData(0x40) . str_repeat("\0", 16) . pack('n', strlen($this->id)) . $this->id . $cose;
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($auth)) . $auth;
        return $this->credential([
            'clientDataJSON' => self::b64($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => self::b64($attestation),
            'transports' => ['internal'],
        ]);
    }

    /** Respuesta de navigator.credentials.get(). */
    public function get(array $options, ?string $userHandle): string
    {
        $this->counter++;
        $client = $this->clientData('webauthn.get', $options['challenge']);
        $auth = $this->authData();
        openssl_sign($auth . hash('sha256', $client, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        return $this->credential([
            'clientDataJSON' => self::b64($client),
            'authenticatorData' => self::b64($auth),
            'signature' => self::b64($signature),
            'userHandle' => $userHandle === null ? null : self::b64($userHandle),
        ]);
    }

    private function authData(int $extraFlags = 0): string
    {
        return hash('sha256', $this->rpId, true) . chr($this->flags | $extraFlags) . pack('N', $this->counter);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    private function credential(array $response): string
    {
        return json_encode(['id' => self::b64($this->id), 'rawId' => self::b64($this->id), 'type' => 'public-key',
            'clientExtensionResults' => new \stdClass(), 'response' => $response]);
    }
}
