<?php

/**
 * Notificaciones push (Web Push con VAPID) para el sitio en el navegador o instalado como aplicación (PWA).
 *
 * El navegador se suscribe desde /main.js (botón con clase js-push-btn, ver nfPush::button()) y la suscripción
 * queda en la colección endpoints ligada al usuario; /sw.js muestra la notificación y abre la URL al tocarla.
 * Las llaves VAPID se generan solas la primera vez y se guardan en configs/{_id:'site'}.notifications
 * (o se fijan en config.php). Ver docs/push.php.
 *
 *   $r = nfPush::send($user->_id, ['title' => 'Pedido listo', 'body' => 'Folio 123', 'url' => '/pedidos?id=123']);
 *   // $r = ['sent' => 2, 'failed' => 0, 'removed' => 1]   (removed = suscripciones vencidas que se borraron)
 *   nfPush::queue($idsDeUsuarios, ['title' => 'Aviso', 'body' => '...', 'count' => 3]);   // vía nfPushJob
 *   echo nfPush::button();                                     // activar/desactivar en este dispositivo
 *
 * En iPhone/iPad las notificaciones solo existen con el sitio agregado a la pantalla de inicio (iOS 16.4+).
 *
 * Documento de endpoints: {_id: sha256(endpoint), endpoint, keys: {p256dh, auth}, contentEncoding,
 * user: ObjectId, session, agent, created_at, updated_at}.
 */
class nfPush
{
    /** @var int Bytes máximos del mensaje en JSON (el límite cifrado de Web Push es 4078; se deja margen). */
    public const MAX_PAYLOAD = 3000;
    /** @var int Suscripciones por usuario; al pasar el límite se borran las menos usadas. */
    public const MAX_PER_USER = 20;
    /**
     * @var list<string> Servicios push de los navegadores (sufijo del host del endpoint). Solo a ellos envía el
     *      servidor: el endpoint lo manda el navegador y sin esta lista serviría para hacer peticiones a cualquier host.
     *      Agregue otros en $config['notifications']['hosts'].
     */
    public const PUSH_HOSTS = [
        'fcm.googleapis.com',            // Chrome, Edge (Android), Opera, Samsung Internet
        'android.googleapis.com',
        'push.services.mozilla.com',     // Firefox
        'notify.windows.com',            // Edge (Windows)
        'push.apple.com',                // Safari macOS / iOS (web.push.apple.com)
    ];

    /** @var array{publicKey: string, privateKey: string, subject: string}|null Llaves ya resueltas en esta petición. */
    private static $keys = null;

    /**
     * Llaves VAPID del sitio. Si faltan, las genera una sola vez y las guarda en configs/site (dos procesos a la
     * vez terminan con las mismas: gana el primero que escribe).
     *
     * @global class_config $config
     * @global MongoDB\Client $m
     * @return array{publicKey: string, privateKey: string, subject: string} publicKey vacío si no se pudieron generar.
     */
    public static function keys()
    {
        global $config, $m;
        if (self::$keys !== null) {
            return self::$keys;
        }
        $conf = is_array($config['notifications'] ?? null) ? $config['notifications'] : [];
        if (empty($conf['publicKey']) || empty($conf['privateKey'])) {
            try {
                $new = Minishlink\WebPush\VAPID::createVapidKeys();
                $configs = $m->{$config['sitedb']}->configs;
                try {
                    $configs->updateOne(
                        ['_id' => 'site', '$or' => [['notifications.privateKey' => ['$exists' => false]], ['notifications.privateKey' => '']]],
                        ['$set' => ['notifications.publicKey' => $new['publicKey'], 'notifications.privateKey' => $new['privateKey']]],
                        ['upsert' => true]
                    );
                } catch (MongoDB\Driver\Exception\ServerException $e) {
                    // E11000: el documento site ya existe y otro proceso ya guardó sus llaves.
                    if ($e->getCode() !== 11000) {
                        throw $e;
                    }
                }
                $doc = $configs->findOne(['_id' => 'site'], ['projection' => ['notifications' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array']]);
                $conf = array_merge($conf, is_array($doc['notifications'] ?? null) ? $doc['notifications'] : []);
                $config['notifications'] = $conf;
                nfCacheForget('configs');
            } catch (Throwable $e) {
                error_log('nfPush: no se pudieron generar las llaves VAPID: ' . $e->getMessage());
                $conf = ['publicKey' => '', 'privateKey' => ''] + $conf;
            }
        }
        return self::$keys = [
            'publicKey' => (string) ($conf['publicKey'] ?? ''),
            'privateKey' => (string) ($conf['privateKey'] ?? ''),
            'subject' => self::subject($conf, $config),
        ];
    }

    /**
     * Genera llaves VAPID nuevas y borra todas las suscripciones (las del par anterior ya no sirven: cada
     * navegador debe volver a activar las notificaciones). Para cuando la llave privada se filtró.
     *
     * @global class_config $config
     * @global MongoDB\Client $m
     * @return int Suscripciones borradas.
     * @throws Throwable Si no se pudieron generar o guardar.
     */
    public static function regenerate()
    {
        global $config, $m;
        $new = Minishlink\WebPush\VAPID::createVapidKeys();
        $db = $m->{$config['sitedb']};
        $db->configs->updateOne(
            ['_id' => 'site'],
            ['$set' => ['notifications.publicKey' => $new['publicKey'], 'notifications.privateKey' => $new['privateKey']]],
            ['upsert' => true]
        );
        nfCacheForget('configs');
        $conf = is_array($config['notifications'] ?? null) ? $config['notifications'] : [];
        $config['notifications'] = array_merge($conf, $new);
        self::$keys = null;
        return $db->endpoints->deleteMany([])->getDeletedCount();
    }

    /**
     * Llave pública VAPID (la que usa el navegador para suscribirse); '' si no hay.
     *
     * @return string
     */
    public static function publicKey()
    {
        return self::keys()['publicKey'];
    }

    /**
     * Contacto VAPID para los servicios push: notifications.subject, si no mailto: del webmaster, si no la URL del
     * sitio.
     *
     * @param array<string, mixed> $conf $config['notifications'].
     * @param array<string, mixed>|ArrayAccess<string, mixed> $config Configuración del sitio (email, url).
     * @return string mailto:... o https://...
     */
    public static function subject($conf, $config)
    {
        $subject = trim((string) ($conf['subject'] ?? ''));
        if ($subject !== '' && !preg_match('#^(mailto:|https://)#i', $subject)) {
            $subject = filter_var($subject, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $subject : '';
        }
        if ($subject === '' && filter_var((string) ($config['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            $subject = 'mailto:' . $config['email'];
        }
        if ($subject === '') {
            $url = (string) ($config['url'] ?? '');
            $subject = str_starts_with($url, 'https://') ? rtrim($url, '/') : 'https://' . ($config['cookie_domain'] ?? 'localhost');
        }
        return $subject;
    }

    /**
     * Valida la suscripción que manda el navegador (PushSubscription.toJSON() más contentEncoding).
     *
     * @param mixed $raw Arreglo o JSON en texto.
     * @param list<string> $extraHosts Servicios push adicionales (sufijos de host).
     * @return array{endpoint: string, keys: array{p256dh: string, auth: string}, contentEncoding: string}|null
     *         null si no es válida o el host no es un servicio push conocido.
     */
    public static function normalizeSubscription($raw, array $extraHosts = [])
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw)) {
            return null;
        }
        $endpoint = $raw['endpoint'] ?? null;
        $p256dh = $raw['keys']['p256dh'] ?? null;
        $auth = $raw['keys']['auth'] ?? null;
        if (!is_string($endpoint) || !is_string($p256dh) || !is_string($auth) || strlen($endpoint) > 2048) {
            return null;
        }
        $parts = parse_url($endpoint);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || !self::allowedHost($parts['host'], $extraHosts)) {
            return null;
        }
        // p256dh: punto P-256 sin comprimir (65 bytes = 87 caracteres base64url); auth: 16 bytes (22).
        if (!preg_match('/^[A-Za-z0-9_\-]{80,100}={0,2}$/', $p256dh) || !preg_match('/^[A-Za-z0-9_\-]{16,32}={0,2}$/', $auth)) {
            return null;
        }
        $encoding = $raw['contentEncoding'] ?? 'aes128gcm';
        return [
            'endpoint' => $endpoint,
            'keys' => ['p256dh' => rtrim($p256dh, '='), 'auth' => rtrim($auth, '=')],
            'contentEncoding' => in_array($encoding, ['aes128gcm', 'aesgcm'], true) ? $encoding : 'aes128gcm',
        ];
    }

    /**
     * ¿El host es uno de los servicios push permitidos (igual o subdominio)?
     *
     * @param string $host
     * @param list<string> $extraHosts Sufijos adicionales.
     * @return bool
     */
    public static function allowedHost($host, array $extraHosts = [])
    {
        $host = strtolower(rtrim($host, '.'));
        foreach (array_merge(self::PUSH_HOSTS, $extraHosts) as $suffix) {
            $suffix = strtolower(trim((string) $suffix, '. '));
            if ($suffix !== '' && ($host === $suffix || str_ends_with($host, '.' . $suffix))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Servicios push adicionales de $config['notifications']['hosts'].
     *
     * @global class_config $config
     * @return list<string>
     */
    public static function extraHosts()
    {
        global $config;
        $hosts = $config['notifications']['hosts'] ?? [];
        return is_array($hosts) ? array_values(array_filter($hosts, 'is_string')) : [];
    }

    /**
     * _id del documento de una suscripción.
     *
     * @param string $endpoint
     * @return string sha256 en hexadecimal.
     */
    public static function id($endpoint)
    {
        return hash('sha256', (string) $endpoint);
    }

    /**
     * Guarda (o actualiza) la suscripción de este navegador para $userId. Si el usuario pasa de MAX_PER_USER
     * se borran las que llevan más tiempo sin actualizarse.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param array{endpoint: string, keys: array{p256dh: string, auth: string}, contentEncoding: string} $sub De normalizeSubscription().
     * @param MongoDB\BSON\ObjectId|string $userId
     * @param string $sessionId Sesión que la registró (al cerrarla se borra la suscripción).
     * @param string $agent User-Agent.
     * @return string _id de la suscripción.
     */
    public static function subscribe(array $sub, $userId, $sessionId = '', $agent = '')
    {
        global $m, $config;
        $coll = $m->{$config['sitedb']}->endpoints;
        $id = self::id($sub['endpoint']);
        $now = new MongoDB\BSON\UTCDateTime();
        $coll->updateOne(['_id' => $id], [
            '$set' => [
                'endpoint' => $sub['endpoint'],
                'keys' => $sub['keys'],
                'contentEncoding' => $sub['contentEncoding'],
                'user' => toMongoId($userId),
                'session' => (string) $sessionId,
                'agent' => mb_substr((string) $agent, 0, 300),
                'updated_at' => $now,
            ],
            '$setOnInsert' => ['created_at' => $now],
        ], ['upsert' => true]);
        $extra = $coll->find(['user' => toMongoId($userId)], [
            'projection' => ['_id' => 1], 'sort' => ['updated_at' => -1], 'skip' => self::MAX_PER_USER,
        ]);
        $old = array_map(fn ($d) => $d['_id'], iterator_to_array($extra, false));
        if ($old !== []) {
            $coll->deleteMany(['_id' => ['$in' => $old]]);
        }
        return $id;
    }

    /**
     * Cambia el endpoint de una suscripción que el navegador renovó (evento pushsubscriptionchange del service
     * worker). Conocer el endpoint anterior prueba que la petición viene de ese navegador.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $oldEndpoint
     * @param array{endpoint: string, keys: array{p256dh: string, auth: string}, contentEncoding: string} $sub Nueva, de normalizeSubscription().
     * @return bool false si la anterior no existe.
     */
    public static function renew($oldEndpoint, array $sub)
    {
        global $m, $config;
        $coll = $m->{$config['sitedb']}->endpoints;
        $old = $coll->findOne(['_id' => self::id($oldEndpoint)], ['typeMap' => ['root' => 'array', 'document' => 'array']]);
        if (empty($old['user'])) {
            return false;
        }
        $coll->deleteOne(['_id' => $old['_id']]);
        self::subscribe($sub, $old['user'], (string) ($old['session'] ?? ''), (string) ($old['agent'] ?? ''));
        return true;
    }

    /**
     * Borra la suscripción de $endpoint (solo si es de $userId, cuando se indica).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $endpoint
     * @param MongoDB\BSON\ObjectId|string|null $userId
     * @return int Borradas.
     */
    public static function unsubscribe($endpoint, $userId = null)
    {
        global $m, $config;
        $filter = ['_id' => self::id($endpoint)];
        if ($userId !== null) {
            $filter['user'] = toMongoId($userId);
        }
        return $m->{$config['sitedb']}->endpoints->deleteOne($filter)->getDeletedCount();
    }

    /**
     * Borra una suscripción del usuario por su _id (lista de dispositivos de /account/notifications).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $id _id (sha256 hexadecimal).
     * @param MongoDB\BSON\ObjectId|string $userId
     * @return int Borradas.
     */
    public static function removeDevice($id, $userId)
    {
        global $m, $config;
        if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/', $id)) {
            return 0;
        }
        return $m->{$config['sitedb']}->endpoints->deleteOne(['_id' => $id, 'user' => toMongoId($userId)])->getDeletedCount();
    }

    /**
     * Borra las suscripciones registradas por estas sesiones (al cerrar sesión: ese dispositivo deja de recibir).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param array<int, string> $sessionIds
     * @return void
     */
    public static function forgetSessions(array $sessionIds)
    {
        global $m, $config;
        $sessionIds = array_values(array_filter($sessionIds, fn ($s) => is_string($s) && $s !== ''));
        if ($sessionIds !== []) {
            $m->{$config['sitedb']}->endpoints->deleteMany(['session' => ['$in' => $sessionIds]]);
        }
    }

    /**
     * Suscripciones de un usuario, la más reciente primero (para /account/notifications).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param MongoDB\BSON\ObjectId|string $userId
     * @return list<array<string, mixed>>
     */
    public static function devices($userId)
    {
        global $m, $config;
        return iterator_to_array($m->{$config['sitedb']}->endpoints->find(
            ['user' => toMongoId($userId)],
            ['sort' => ['updated_at' => -1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
        ), false);
    }

    /**
     * Normaliza un mensaje. Texto = cuerpo. Claves: title, body, url (ruta del sitio o URL https), icon, image,
     * badge (imagen monocroma para la barra de Android), tag (reemplaza a la notificación con el mismo tag),
     * count (número en el ícono de la app instalada; 0 lo quita), requireInteraction, silent, data (arreglo libre).
     *
     * @param string|array<string, mixed> $message
     * @param string $defaultTitle Título si el mensaje no trae (normalmente el nombre del sitio).
     * @return array<string, mixed>
     * @throws InvalidArgumentException Sin título ni cuerpo, o demasiado grande.
     */
    public static function message($message, $defaultTitle = '')
    {
        if (is_string($message)) {
            $message = ['body' => $message];
        }
        if (!is_array($message)) {
            throw new InvalidArgumentException('nfPush: el mensaje debe ser texto o arreglo.');
        }
        $text = static fn ($v, int $max) => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : '';
        $out = [
            'title' => $text($message['title'] ?? '', 120),
            'body' => $text($message['body'] ?? '', 1000),
        ];
        if ($out['title'] === '' && $out['body'] === '') {
            throw new InvalidArgumentException('nfPush: el mensaje necesita title o body.');
        }
        if ($out['title'] === '') {
            $out['title'] = $text($defaultTitle, 120);
        }
        foreach (['url', 'icon', 'image', 'badge'] as $key) {
            $url = $text($message[$key] ?? '', 1000);
            if ($url !== '' && (preg_match('#^/(?!/)#', $url) || str_starts_with($url, 'https://'))) {
                $out[$key] = $url;
            }
        }
        if (isset($message['tag'])) {
            $out['tag'] = $text($message['tag'], 100);
        }
        if (isset($message['count']) && is_numeric($message['count'])) {
            $out['count'] = max(0, (int) $message['count']);
        }
        foreach (['requireInteraction', 'silent'] as $key) {
            if (!empty($message[$key])) {
                $out[$key] = true;
            }
        }
        if (isset($message['data']) && is_array($message['data'])) {
            $out['data'] = $message['data'];
        }
        $out = array_filter($out, fn ($v) => $v !== '');
        // Lo que no cabe se recorta del cuerpo; si aun así no cabe (data enorme) es un error del que llama.
        while (strlen(self::encode($out)) > self::MAX_PAYLOAD && mb_strlen($out['body'] ?? '') > 20) {
            $out['body'] = mb_substr($out['body'], 0, (int) (mb_strlen($out['body']) * 0.8)) . '…';
        }
        if (strlen(self::encode($out)) > self::MAX_PAYLOAD) {
            throw new InvalidArgumentException('nfPush: el mensaje pasa de ' . self::MAX_PAYLOAD . ' bytes.');
        }
        return $out;
    }

    /**
     * JSON que recibe el service worker.
     *
     * @param array<string, mixed> $message De message().
     * @return string
     */
    public static function encode(array $message)
    {
        return (string) json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Qué hacer con una suscripción según la respuesta del servicio push.
     *
     * @param int|null $status Código HTTP (null = sin respuesta: red, DNS, tiempo agotado).
     * @return string 'sent' | 'expired' (404/410: el navegador la canceló, se borra) | 'failed' (se conserva).
     */
    public static function outcome($status)
    {
        if ($status !== null && $status >= 200 && $status < 300) {
            return 'sent';
        }
        return in_array($status, [404, 410], true) ? 'expired' : 'failed';
    }

    /**
     * Ids de usuario (ObjectId, texto o lista) como lista de ObjectId válidos y sin repetir.
     *
     * @param mixed $users
     * @return list<MongoDB\BSON\ObjectId>
     */
    public static function userIds($users)
    {
        $ids = [];
        foreach (is_array($users) ? $users : [$users] as $u) {
            if ($u instanceof MongoDB\BSON\ObjectId) {
                $ids[(string) $u] = $u;
            } elseif (is_string($u) && preg_match('/^[a-f0-9]{24}$/i', $u)) {
                $ids[strtolower($u)] = new MongoDB\BSON\ObjectId($u);
            }
        }
        return array_values($ids);
    }

    /**
     * Envía ahora el mensaje a todos los dispositivos suscritos de los usuarios. Borra las suscripciones vencidas.
     * Para muchos destinatarios o desde una página use queue(): cada envío es una petición HTTP al servicio push.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param MongoDB\BSON\ObjectId|string|array<MongoDB\BSON\ObjectId|string> $users
     * @param string|array<string, mixed> $message Ver message().
     * @param array{ttl?: int, urgency?: string, topic?: string, timeout?: int} $options ttl = segundos que el
     *        servicio guarda el mensaje si el dispositivo está apagado (por omisión 1 día); urgency very-low|low|normal|high;
     *        topic = el servicio guarda solo el último mensaje con el mismo topic (máx. 32 caracteres base64url).
     * @return array{sent: int, failed: int, removed: int, errors: list<string>}
     * @throws InvalidArgumentException Mensaje inválido.
     */
    public static function send($users, $message, array $options = [])
    {
        global $m, $config;
        $msg = self::message($message, (string) ($config['title'] ?? ''));
        $ids = self::userIds($users);
        if ($ids === []) {
            return ['sent' => 0, 'failed' => 0, 'removed' => 0, 'errors' => []];
        }
        $subs = $m->{$config['sitedb']}->endpoints->find(
            ['user' => ['$in' => $ids]],
            ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
        );
        return self::deliver($subs, $msg, $options);
    }

    /**
     * Envía ahora el mensaje solo a estos dispositivos (_id de endpoints, sha256 hexadecimal), p. ej. desde
     * Admin → Notificaciones.
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param list<string> $deviceIds
     * @param string|array<string, mixed> $message Ver message().
     * @param array{ttl?: int, urgency?: string, topic?: string, timeout?: int} $options Ver send().
     * @return array{sent: int, failed: int, removed: int, errors: list<string>}
     * @throws InvalidArgumentException Mensaje inválido.
     */
    public static function sendToDevices(array $deviceIds, $message, array $options = [])
    {
        global $m, $config;
        $msg = self::message($message, (string) ($config['title'] ?? ''));
        $ids = self::deviceIds($deviceIds);
        if ($ids === []) {
            return ['sent' => 0, 'failed' => 0, 'removed' => 0, 'errors' => []];
        }
        $subs = $m->{$config['sitedb']}->endpoints->find(
            ['_id' => ['$in' => $ids]],
            ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
        );
        return self::deliver($subs, $msg, $options);
    }

    /**
     * Ids de dispositivo válidos (sha256 hexadecimal) y sin repetir.
     *
     * @param mixed $ids
     * @return list<string>
     */
    public static function deviceIds($ids)
    {
        $out = [];
        foreach (is_array($ids) ? $ids : [$ids] as $id) {
            if (is_string($id) && preg_match('/^[a-f0-9]{64}$/', $id)) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    /**
     * Ids de usuario de la columna $column de un resultado tabular (filas de TablefIA::run()).
     *
     * @param list<string> $columns Nombres de las columnas, en el orden de cada fila.
     * @param list<list<mixed>> $rows
     * @param string $column Columna con el _id del usuario.
     * @return list<MongoDB\BSON\ObjectId>
     * @throws InvalidArgumentException Si la columna no está en el resultado.
     */
    public static function idsFromRows(array $columns, array $rows, $column = '_id')
    {
        $index = array_search($column, $columns, true);
        if ($index === false) {
            throw new InvalidArgumentException("el resultado no tiene la columna {$column} con el _id del usuario");
        }
        return self::userIds(array_map(fn ($row) => is_array($row) ? ($row[$index] ?? null) : null, $rows));
    }

    /**
     * Envía un mensaje ya normalizado a las suscripciones indicadas (documentos de endpoints).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param iterable<array<string, mixed>> $subs
     * @param array<string, mixed> $msg De message().
     * @param array{ttl?: int, urgency?: string, topic?: string, timeout?: int} $options Ver send().
     * @return array{sent: int, failed: int, removed: int, errors: list<string>}
     */
    public static function deliver($subs, array $msg, array $options = [])
    {
        global $m, $config;
        $result = ['sent' => 0, 'failed' => 0, 'removed' => 0, 'errors' => []];
        $keys = self::keys();
        if ($keys['publicKey'] === '' || $keys['privateKey'] === '') {
            $result['errors'][] = 'Sin llaves VAPID.';
            return $result;
        }
        $pushOptions = ['TTL' => max(0, (int) ($options['ttl'] ?? 86400))];
        if (in_array($options['urgency'] ?? null, ['very-low', 'low', 'normal', 'high'], true)) {
            $pushOptions['urgency'] = $options['urgency'];
        }
        if (isset($options['topic']) && preg_match('/^[A-Za-z0-9_\-]{1,32}$/', (string) $options['topic'])) {
            $pushOptions['topic'] = (string) $options['topic'];
        }
        $client = new GuzzleHttp\Client(['timeout' => (int) ($options['timeout'] ?? 20), 'connect_timeout' => 10]);
        $webPush = new Minishlink\WebPush\WebPush(
            ['VAPID' => $keys],
            $pushOptions,
            $client,
            null,
            null,
            null,
            new Psr\Log\NullLogger()   // sin GMP/BCMath la librería avisa con E_USER_NOTICE en cada página
        );
        $webPush->setReuseVAPIDHeaders(true);
        $payload = self::encode($msg);
        $extraHosts = self::extraHosts();
        $byEndpoint = [];
        foreach ($subs as $doc) {
            $sub = self::normalizeSubscription($doc, $extraHosts);
            if ($sub === null) {
                $result['failed']++;
                continue;
            }
            $byEndpoint[$sub['endpoint']] = $doc['_id'] ?? self::id($sub['endpoint']);
            try {
                $webPush->queueNotification(Minishlink\WebPush\Subscription::create($sub), $payload);
            } catch (Throwable $e) {
                $result['failed']++;
                $result['errors'][] = $e->getMessage();
            }
        }
        $expired = [];
        if ($byEndpoint !== []) {
            foreach ($webPush->flush() as $report) {
                /** @var Minishlink\WebPush\MessageSentReport $report */
                $response = $report->getResponse();
                $outcome = $report->isSuccess() ? 'sent' : self::outcome($response ? $response->getStatusCode() : null);
                if ($outcome === 'sent') {
                    $result['sent']++;
                    continue;
                }
                $result['failed']++;
                if ($outcome === 'expired') {
                    $expired[] = $byEndpoint[$report->getEndpoint()] ?? self::id($report->getEndpoint());
                } else {
                    $result['errors'][] = parse_url($report->getEndpoint(), PHP_URL_HOST) . ': ' . $report->getReason();
                }
            }
        }
        if ($expired !== []) {
            $result['removed'] = $m->{$config['sitedb']}->endpoints->deleteMany(['_id' => ['$in' => $expired]])->getDeletedCount();
        }
        if ($result['errors'] !== []) {
            error_log('nfPush: ' . implode(' | ', array_slice($result['errors'], 0, 5)));
        }
        return $result;
    }

    /**
     * Encola el envío (nfPushJob en la cola default): la página no espera a los servicios push y un fallo de red
     * se reintenta. Requiere un worker: php includes/job_worker.php default.
     *
     * @global class_config $config
     * @param MongoDB\BSON\ObjectId|string|array<MongoDB\BSON\ObjectId|string> $users
     * @param string|array<string, mixed> $message Ver message().
     * @param array{ttl?: int, urgency?: string, topic?: string} $options Ver send().
     * @return void
     * @throws InvalidArgumentException Mensaje inválido (se valida antes de encolar).
     */
    public static function queue($users, $message, array $options = [])
    {
        global $config;
        $msg = self::message($message, (string) ($config['title'] ?? ''));
        $ids = array_map('strval', self::userIds($users));
        if ($ids !== []) {
            nfPushJob::dispatch(['users' => $ids, 'message' => $msg, 'options' => $options]);
        }
    }

    /**
     * Botón para activar o desactivar las notificaciones en este dispositivo (lo maneja /main.js). Solo para
     * usuarios con sesión; '' para invitados.
     *
     * @global User $user
     * @global class_nframework $nframework
     * @param string $class Clases CSS del botón.
     * @return string HTML.
     */
    public static function button($class = 'button')
    {
        global $user, $nframework;
        if (!isset($user) || !$user->isLoggedIn()) {
            return '';
        }
        $lng = $nframework->language ?? [];
        $attrs = [
            'class' => trim($class . ' js-push-btn'),
            'type' => 'button',
            'disabled' => 'disabled',
            // Cambia al iniciar sesión (nuevo id de sesión): main.js vuelve a registrar la suscripción.
            'data-sync' => substr(hash('sha256', session_id()), 0, 16),
            'data-csrf' => csrfToken('/account/push'),
            'data-on' => $lng['push_disable'] ?? 'Desactivar notificaciones',
            'data-off' => $lng['push_enable'] ?? 'Activar notificaciones',
            'data-denied' => $lng['push_denied'] ?? 'Notificaciones bloqueadas en el navegador',
            'data-install' => $lng['push_install'] ?? 'Agregue el sitio a la pantalla de inicio para recibir notificaciones',
            'data-unsupported' => $lng['push_unsupported'] ?? 'Este navegador no admite notificaciones',
        ];
        $html = '';
        foreach ($attrs as $k => $v) {
            $html .= ' ' . $k . '="' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '"';
        }
        return '<button' . $html . '><span class="mif-bell"></span>&nbsp;<span class="js-push-label">'
            . htmlspecialchars($attrs['data-off'], ENT_QUOTES, 'UTF-8') . '</span></button>';
    }
}
