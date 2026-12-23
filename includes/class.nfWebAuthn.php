<?php

use Cose\Algorithm\Manager;
use Cose\Algorithm\Signature\ECDSA\ES256;
use Cose\Algorithm\Signature\RSA\RS256;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Llaves de acceso (passkeys, WebAuthn/FIDO2): entrar con huella, rostro, PIN o una llave física, sin contraseña,
 * o usarlas como segundo paso. Se activa en Admin → Sitio ($config['webauthn']) y cada usuario las administra en
 * /account/security. Las rutas viven en nframework/router.php (/account/webauthn) y el navegador usa
 * /nframework/js/webauthn.js. Ver docs/passkeys.php.
 *
 *   if (nfWebAuthn::available()) { echo nfWebAuthn::button('login', 'Entrar con llave de acceso'); }
 *   if (nfWebAuthn::hasPasskeys($user->info)) { ... }
 *
 * Siempre se exige verificación del usuario (biometría o PIN), así que una llave cuenta como dos factores y
 * cumple el 2FA obligatorio. Cada llave queda ligada al dominio de $config['url'] (rpId()): si el sitio cambia de
 * dominio, las anteriores dejan de servir y de contar.
 *
 * Documento de webauthn: {_id: id de la credencial en base64url, user: ObjectId, rp, publicKey: Binary, counter,
 * transports, aaguid, backupEligible, backupStatus, name, created_at, last_used}. En users.passkeys queda la
 * lista de dominios en los que el usuario tiene alguna llave, para no consultar la colección en cada página.
 */
class nfWebAuthn
{
    /** @var int Llaves por usuario. */
    public const MAX_PER_USER = 20;
    /** @var int Segundos que vale un reto. */
    public const CHALLENGE_TTL = 300;
    /** @var int Segundos que vale la confirmación de identidad antes de cambiar la seguridad de la cuenta. */
    public const CONFIRM_TTL = 600;

    /**
     * true si el administrador activó las llaves de acceso en Admin → Sitio.
     *
     * @global class_config $config
     * @return bool
     */
    public static function enabled(): bool
    {
        global $config;
        return !empty($config['webauthn']);
    }

    /**
     * true si se pueden usar en esta petición: activadas, con la librería instalada y abriendo el sitio por el
     * dominio de $config['url'] (el navegador rechaza cualquier otro).
     *
     * @return bool
     */
    public static function available(): bool
    {
        $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return self::enabled() && self::rpId() !== '' && $host === self::rpId() && class_exists(CredentialRecord::class);
    }

    /**
     * Dominio al que quedan ligadas las llaves: el de $config['url']. Nunca se toma de la cabecera Host.
     *
     * @global class_config $config
     * @return string '' si falta $config['url']
     */
    public static function rpId(): string
    {
        global $config;
        return strtolower((string) parse_url((string) ($config['url'] ?? ''), PHP_URL_HOST));
    }

    /**
     * Origen que debe reportar el navegador. Siempre https, salvo localhost.
     *
     * @global class_config $config
     * @return string p. ej. https://www.ejemplo.com
     */
    public static function origin(): string
    {
        global $config;
        $url = parse_url((string) ($config['url'] ?? '')) ?: [];
        $scheme = self::rpId() === 'localhost' ? ($url['scheme'] ?? 'http') : 'https';
        return $scheme . '://' . self::rpId() . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    /**
     * true si el usuario tiene alguna llave que sirva en este sitio.
     *
     * @param array<string, mixed> $info documento del usuario (campo passkeys)
     * @return bool
     */
    public static function hasPasskeys(array $info): bool
    {
        return self::enabled() && self::rpId() !== '' && in_array(self::rpId(), (array) ($info['passkeys'] ?? []), true);
    }

    /**
     * Botón que inicia la operación en el navegador y registra el JS necesario.
     *
     * @param string $action login | twofa | register | confirm
     * @param string $caption texto del botón (se escapa)
     * @param string $class clases CSS
     * @return string HTML
     */
    public static function button(string $action, string $caption, string $class = 'button primary'): string
    {
        self::assets();
        return '<button type="button" class="' . htmlspecialchars($class) . '" data-nf-webauthn="' . htmlspecialchars($action) . '">'
            . '<span class="mif-key"></span>&nbsp;' . htmlspecialchars($caption) . '</button>';
    }

    /**
     * Registra /nframework/js/webauthn.js con su token CSRF y sus textos.
     *
     * @global class_nframework $nframework
     * @global Javas $javas
     * @return void
     */
    public static function assets(): void
    {
        global $nframework, $javas;
        $nframework->jss['140webauthn'] = '/nframework/js/webauthn.js?v=' . @filemtime(dirname(__DIR__) . '/nframework/js/webauthn.js');
        $lng = $nframework->language;
        $texts = [];
        foreach (['unsupported', 'cancelled', 'exists', 'failed', 'recovery_title', 'recovery_info', 'recovery_saved'] as $key) {
            $texts[$key] = (string) ($lng['passkey_js_' . $key] ?? $key);
        }
        $javas->addjs('window.nfWebAuthnConfig = ' . json_encode(['csrf' => csrfToken('/account/webauthn'), 'texts' => $texts], JSON_HEX_TAG) . ';', 'general');
    }

    /**
     * Crea un reto de un solo uso y lo deja en la sesión.
     *
     * @param string $purpose login | twofa | register | confirm
     * @param string $userId usuario al que queda ligado; '' = cualquiera (login)
     * @return string 32 bytes
     */
    public static function newChallenge(string $purpose, string $userId = ''): string
    {
        $challenge = random_bytes(32);
        $_SESSION['webauthn'] = [
            'purpose' => $purpose,
            'user' => $userId,
            'challenge' => base64_encode($challenge),
            'exp' => time() + self::CHALLENGE_TTL,
        ];
        return $challenge;
    }

    /**
     * Toma el reto de la sesión y lo borra: sirva o no, no se puede volver a usar.
     *
     * @param string $purpose debe ser el mismo con el que se creó
     * @param string $userId debe ser el mismo con el que se creó
     * @return string 32 bytes
     * @throws RuntimeException Si no existe, caducó o es de otra operación.
     */
    public static function takeChallenge(string $purpose, string $userId = ''): string
    {
        $c = $_SESSION['webauthn'] ?? null;
        unset($_SESSION['webauthn']);
        if (!is_array($c) || ($c['purpose'] ?? '') !== $purpose || ($c['user'] ?? null) !== $userId || ($c['exp'] ?? 0) < time()) {
            throw new RuntimeException('La solicitud caducó, intente de nuevo.');
        }
        return (string) base64_decode((string) $c['challenge']);
    }

    /**
     * Opciones para registrar una llave.
     *
     * @param string $challenge
     * @param string $rpId dominio
     * @param string $rpName nombre del sitio
     * @param string $userId _id en texto
     * @param string $username
     * @param list<string> $exclude ids (base64url) de las llaves que ya tiene
     * @return PublicKeyCredentialCreationOptions
     */
    public static function creationOptions(string $challenge, string $rpId, string $rpName, string $userId, string $username, array $exclude = []): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($rpName !== '' ? $rpName : $rpId, $rpId),
            PublicKeyCredentialUserEntity::create($username, $userId, $username),
            $challenge,
            [PublicKeyCredentialParameters::createPk(ES256::ID), PublicKeyCredentialParameters::createPk(RS256::ID)],
            AuthenticatorSelectionCriteria::create(
                null,
                AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED
            ),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            self::descriptors($exclude),
            self::CHALLENGE_TTL * 1000
        );
    }

    /**
     * Opciones para firmar con una llave.
     *
     * @param string $challenge
     * @param string $rpId dominio
     * @param list<string> $allow ids (base64url) aceptados; [] = el navegador ofrece las que tenga
     * @return PublicKeyCredentialRequestOptions
     */
    public static function requestOptions(string $challenge, string $rpId, array $allow = []): PublicKeyCredentialRequestOptions
    {
        return PublicKeyCredentialRequestOptions::create(
            $challenge,
            $rpId,
            self::descriptors($allow),
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            self::CHALLENGE_TTL * 1000
        );
    }

    /**
     * Opciones como arreglo para json_encode() (bytes en base64url, sin nulos).
     *
     * @param PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options
     * @return array<string, mixed>
     */
    public static function toArray($options): array
    {
        return json_decode(self::serializer()->serialize($options, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]), true);
    }

    /**
     * Verifica la respuesta de navigator.credentials.create().
     *
     * @param string $json credencial que envió el navegador
     * @param PublicKeyCredentialCreationOptions $options las mismas con las que se pidió
     * @param string $origin origen aceptado
     * @return CredentialRecord
     * @throws Throwable Si algo no coincide.
     */
    public static function verifyRegistration(string $json, PublicKeyCredentialCreationOptions $options, string $origin): CredentialRecord
    {
        $credential = self::serializer()->deserialize($json, PublicKeyCredential::class, 'json');
        if (!$credential->response instanceof AuthenticatorAttestationResponse) {
            throw new RuntimeException('Respuesta de registro inválida.');
        }
        return AuthenticatorAttestationResponseValidator::create(self::ceremony($origin)->creationCeremony())
            ->check($credential->response, $options, (string) $options->rp->id);
    }

    /**
     * Verifica la respuesta de navigator.credentials.get() contra la llave guardada.
     *
     * @param string $json credencial que envió el navegador
     * @param PublicKeyCredentialRequestOptions $options las mismas con las que se pidió
     * @param array<string, mixed> $doc documento de la colección webauthn
     * @param string $origin origen aceptado
     * @param string|null $userId usuario ya identificado; null = lo identifica la propia llave
     * @return CredentialRecord con el contador y el respaldo actualizados
     * @throws Throwable Si la firma, el reto, el dominio, el origen, el usuario o el contador no coinciden.
     */
    public static function verifyAssertion(string $json, PublicKeyCredentialRequestOptions $options, array $doc, string $origin, ?string $userId = null): CredentialRecord
    {
        $credential = self::serializer()->deserialize($json, PublicKeyCredential::class, 'json');
        $record = self::toRecord($doc);
        if (!$credential->response instanceof AuthenticatorAssertionResponse || !hash_equals($record->publicKeyCredentialId, $credential->rawId)) {
            throw new RuntimeException('Respuesta de autenticación inválida.');
        }
        return AuthenticatorAssertionResponseValidator::create(self::ceremony($origin)->requestCeremony())
            ->check($record, $credential->response, $options, (string) $options->rpId, $userId);
    }

    /**
     * Opciones de registro para el usuario, con un reto nuevo en la sesión.
     *
     * @global class_config $config
     * @param User $user
     * @return array<string, mixed>
     */
    public static function startRegistration($user): array
    {
        global $config;
        $id = (string) $user->_id;
        $exclude = array_column(self::all($id), '_id');
        return self::toArray(self::creationOptions(self::newChallenge('register', $id), self::rpId(), (string) ($config['title'] ?? ''), $id, (string) $user->username, $exclude));
    }

    /**
     * Verifica y guarda la llave nueva del usuario.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param User $user
     * @param string $json credencial que envió el navegador
     * @param string $name nombre para reconocerla
     * @return void
     * @throws RuntimeException Con un mensaje apto para el usuario.
     */
    public static function finishRegistration($user, string $json, string $name): void
    {
        global $m, $config;
        $id = (string) $user->_id;
        $options = self::creationOptions(self::takeChallenge('register', $id), self::rpId(), (string) ($config['title'] ?? ''), $id, (string) $user->username);
        if (count(self::all($id)) >= self::MAX_PER_USER) {
            throw new RuntimeException('Tiene demasiadas llaves de acceso; elimine las que ya no use.');
        }
        try {
            $record = self::verifyRegistration($json, $options, self::origin());
        } catch (Throwable $e) {
            error_log('nfWebAuthn registro: ' . $e->getMessage());
            throw new RuntimeException('No se pudo verificar la llave de acceso.');
        }
        try {
            $m->{$config['sitedb']}->webauthn->insertOne(self::toDocument($record, self::rpId(), self::cleanName($name)));
        } catch (MongoDB\Driver\Exception\ServerException $e) {
            if ($e->getCode() !== 11000) {
                throw $e;
            }
            throw new RuntimeException('Esa llave de acceso ya está registrada.');
        }
        self::syncUser($id);
    }

    /**
     * Opciones para firmar, con un reto nuevo en la sesión.
     *
     * @param string $purpose login | twofa | confirm
     * @param string $userId '' en login: el navegador ofrece las llaves del sitio y no se revela quién tiene
     * @return array<string, mixed>
     */
    public static function startAssertion(string $purpose, string $userId = ''): array
    {
        $allow = $userId === '' ? [] : array_column(self::all($userId, self::rpId()), '_id');
        return self::toArray(self::requestOptions(self::newChallenge($purpose, $userId), self::rpId(), $allow));
    }

    /**
     * Verifica la firma y actualiza contador y último uso.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $purpose el mismo de startAssertion()
     * @param string $json credencial que envió el navegador
     * @param string $userId el mismo de startAssertion()
     * @return string _id del dueño de la llave
     * @throws RuntimeException Con un mensaje apto para el usuario.
     */
    public static function finishAssertion(string $purpose, string $json, string $userId = ''): string
    {
        global $m, $config;
        $options = self::requestOptions(self::takeChallenge($purpose, $userId), self::rpId());
        $data = json_decode($json, true);
        $credentialId = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : '';
        $filter = ['_id' => $credentialId, 'rp' => self::rpId()];
        if ($userId !== '') {
            $filter['user'] = toMongoId($userId);
        }
        $collection = $m->{$config['sitedb']}->webauthn;
        $doc = $credentialId === '' ? null : $collection->findOne($filter, ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]);
        if ($doc === null) {
            throw new RuntimeException('Esa llave de acceso no está registrada en este sitio.');
        }
        try {
            $record = self::verifyAssertion($json, $options, $doc, self::origin(), $userId === '' ? null : $userId);
        } catch (Throwable $e) {
            error_log('nfWebAuthn firma (' . $purpose . '): ' . $e->getMessage());
            throw new RuntimeException('No se pudo verificar la llave de acceso.');
        }
        $collection->updateOne(['_id' => $credentialId], ['$set' => [
            'counter' => $record->counter,
            'backupEligible' => $record->backupEligible,
            'backupStatus' => $record->backupStatus,
            'last_used' => new MongoDB\BSON\UTCDateTime(),
        ]]);
        return (string) $doc['user'];
    }

    /**
     * Llaves del usuario, de la más antigua a la más reciente.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $userId
     * @param string $rpId solo las de este dominio; '' = todas
     * @return list<array<string, mixed>>
     */
    public static function all(string $userId, string $rpId = ''): array
    {
        global $m, $config;
        if (!isValidObjectId($userId)) {
            return [];
        }
        return $m->{$config['sitedb']}->webauthn->find(
            ['user' => toMongoId($userId)] + ($rpId !== '' ? ['rp' => $rpId] : []),
            ['projection' => ['publicKey' => 0], 'sort' => ['created_at' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
        )->toArray();
    }

    /**
     * Cambia el nombre de una llave del usuario.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $userId
     * @param string $credentialId
     * @param string $name
     * @return void
     */
    public static function rename(string $userId, string $credentialId, string $name): void
    {
        global $m, $config;
        $m->{$config['sitedb']}->webauthn->updateOne(['_id' => $credentialId, 'user' => toMongoId($userId)], ['$set' => ['name' => self::cleanName($name)]]);
    }

    /**
     * Elimina una llave del usuario, o todas.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $userId
     * @param string|null $credentialId null = todas (restablecer el 2FA, borrar el usuario)
     * @return int eliminadas
     */
    public static function remove(string $userId, ?string $credentialId = null): int
    {
        global $m, $config;
        $filter = ['user' => toMongoId($userId)] + ($credentialId !== null ? ['_id' => $credentialId] : []);
        $n = $m->{$config['sitedb']}->webauthn->deleteMany($filter)->getDeletedCount();
        self::syncUser($userId);
        return $n;
    }

    /**
     * Recalcula users.passkeys con los dominios en los que el usuario tiene llaves.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $userId
     * @return void
     */
    private static function syncUser(string $userId): void
    {
        global $m, $config;
        $rps = array_values(array_unique(array_column(self::all($userId), 'rp')));
        $m->{$config['sitedb']}->users->updateOne(
            ['_id' => toMongoId($userId)],
            $rps === [] ? ['$unset' => ['passkeys' => '']] : ['$set' => ['passkeys' => $rps]]
        );
    }

    /**
     * Formas en que el usuario puede confirmar que es él antes de cambiar su seguridad. Con un segundo factor
     * activo la contraseña no basta; [] = la cuenta no tiene con qué confirmar (OAuth sin contraseña ni 2FA).
     *
     * @param array<string, mixed> $info documento del usuario
     * @return list<string> passkey, code o password
     */
    public static function confirmMethods(array $info): array
    {
        $methods = [];
        if (self::hasPasskeys($info)) {
            $methods[] = 'passkey';
        }
        if (!empty($info['twofa_secret'])) {
            $methods[] = 'code';
        }
        return $methods === [] && !empty($info['password']) ? ['password'] : $methods;
    }

    /**
     * Anota en la sesión que el usuario acaba de confirmar su identidad.
     *
     * @param string $userId
     * @return void
     */
    public static function confirm(string $userId): void
    {
        $_SESSION['webauthn_confirmed'] = ['user' => $userId, 'until' => time() + self::CONFIRM_TTL];
    }

    /**
     * true si el usuario confirmó su identidad hace menos de CONFIRM_TTL, o si no tiene con qué confirmarla.
     *
     * @param array<string, mixed> $info documento del usuario
     * @return bool
     */
    public static function confirmed(array $info): bool
    {
        $c = $_SESSION['webauthn_confirmed'] ?? null;
        return self::confirmMethods($info) === []
            || (is_array($c) && $c['user'] === (string) ($info['_id'] ?? '') && $c['until'] >= time());
    }

    /**
     * Documento que se guarda en la colección webauthn.
     *
     * @param CredentialRecord $record
     * @param string $rpId
     * @param string $name
     * @return array<string, mixed>
     */
    public static function toDocument(CredentialRecord $record, string $rpId, string $name): array
    {
        $now = new MongoDB\BSON\UTCDateTime();
        return [
            '_id' => self::b64($record->publicKeyCredentialId),
            'user' => toMongoId($record->userHandle),
            'rp' => $rpId,
            'publicKey' => new MongoDB\BSON\Binary($record->credentialPublicKey, MongoDB\BSON\Binary::TYPE_GENERIC),
            'counter' => $record->counter,
            'transports' => array_values(array_filter($record->transports, 'is_string')),
            'aaguid' => $record->aaguid->toRfc4122(),
            'backupEligible' => $record->backupEligible,
            'backupStatus' => $record->backupStatus,
            'name' => $name,
            'created_at' => $now,
            'last_used' => null,
        ];
    }

    /**
     * Inverso de toDocument().
     *
     * @param array<string, mixed> $doc
     * @return CredentialRecord
     */
    private static function toRecord(array $doc): CredentialRecord
    {
        return CredentialRecord::create(
            self::unb64((string) $doc['_id']),
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            (array) ($doc['transports'] ?? []),
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString((string) $doc['aaguid']),
            $doc['publicKey']->getData(),
            (string) $doc['user'],
            (int) $doc['counter'],
            null,
            $doc['backupEligible'] ?? null,
            $doc['backupStatus'] ?? null,
            true
        );
    }

    /**
     * @param list<string> $ids ids en base64url
     * @return list<PublicKeyCredentialDescriptor>
     */
    private static function descriptors(array $ids): array
    {
        return array_map(fn ($id) => PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, self::unb64($id)), $ids);
    }

    /**
     * @param string $origin único origen aceptado
     * @return CeremonyStepManagerFactory
     */
    private static function ceremony(string $origin): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAlgorithmManager(Manager::create()->add(ES256::create(), RS256::create()));
        $factory->setAllowedOrigins([$origin]);
        return $factory;
    }

    /**
     * @return SerializerInterface
     */
    private static function serializer(): SerializerInterface
    {
        static $serializer = null;
        return $serializer ??= (new WebauthnSerializerFactory(new AttestationStatementSupportManager([new NoneAttestationStatementSupport()])))->create();
    }

    /**
     * @param string $name
     * @return string sin caracteres de control, máximo 60
     */
    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($name)));
        return $name === '' ? 'Llave de acceso' : mb_substr($name, 0, 60);
    }

    /**
     * @param string $bytes
     * @return string base64url sin relleno
     */
    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * @param string $text base64url
     * @return string bytes
     */
    private static function unb64(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'));
    }
}
