<?php

/**
 * Usuario de la colección users; el actual está en $user (el invitado tiene username = 'guest'). Los campos
 * del documento se leen como propiedades ($user->email) o como arreglo ($user['email']); _id se devuelve como
 * texto. Asignar una propiedad la guarda de inmediato con $set y unset() hace $unset; username y _id no se
 * pueden cambiar así. Las contraseñas nunca se buscan en la base: se verifican con nfPasswordVerify().
 *
 *   $user->requireAuth();
 *   if ($user->in('admins') || $user->can('reportes')) { ... }
 *   $user->telefono = $tel;                       // updateOne inmediato
 *   $otro = new User(['username' => $correo]);    // o ['_id' => $id]
 *   $u = User::authenticate($correo, $clave);     // User|null
 *
 * @implements ArrayAccess<string, mixed>
 * @property-read string $_id Id del usuario en texto ('' si no existe).
 * @property-read string $fullname nombres + primerap + segundoap.
 * @property string $username
 * @property mixed $permissions Mapa permiso => bool (ver can()).
 */
class User implements ArrayAccess
{
    /** @var array<string, mixed> Documento del usuario (con _id en texto); [] si no se encontró. */
    public $info;
    /** @var MongoDB\Client */
    private $m;
    /** @var string Base del sitio. */
    private $db;
    /** @var array<string, true>|null Grupos del usuario, cargados una vez por petición. */
    private ?array $groupCache = null;
    /** @var Notifications */
    public $notifications;
    /**
     * Busca el usuario con los criterios de $info (findOne en users). Un _id en texto se convierte a ObjectId;
     * 'password' no se consulta: se verifica contra el hash. Si no hay coincidencia el objeto queda vacío
     * (isLoggedIn() = false).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param array<string, mixed> $info Filtro: ['_id' => $id], ['username' => $correo], opcionalmente con 'password'.
     */
    public function __construct($info)
    {
        global $m, $config;
        $this->m = $m;
        $this->info = [];
        $find = $info;
        if ($config['sitedb'] != '') {
            $this->db = $config['sitedb']; // /checar usuario no injection
            if (isset($info['_id'])) {
                // Se busca con el ObjectId: antes $find conservaba el texto y new User(['_id' => '...'])
                // (p.ej. /account/twofa con $_SESSION['tmp_user']) nunca encontraba al usuario.
                if (isValidObjectId($info['_id'])) {
                    $find['_id'] = tomongoid($info['_id']);
                }
            }
            $password = null;
            if (array_key_exists('password', $find)) {
                // La contraseña nunca se busca en la base de datos: se verifica después con nfPasswordVerify().
                $password = (string) $find['password'];
                unset($find['password']);
            }
            $info = $this->m->{$config['sitedb']}->users->findOne($find);
            if (!empty($info) && $password !== null && !nfPasswordVerify($password, $info['password'] ?? null)) {
                $info = null;
            }
            if (! empty($info)) {
                $id = (string) $info->_id;
                $this->info = mongotoarray($info);
                $this->info['_id'] = $id;
                if (! empty($this->info['activationcode']) && $this->info['activationcode'] != $info['activationcode']) {
                    header('Location: /account/activate');
                    exit();
                }
            }
        }
        $this->notifications = new Notifications;
    }
    /**
     * Autentica por usuario (sin distinguir mayúsculas) y contraseña.
     * Si el hash almacenado es legado (sha512 sin sal) se migra a password_hash().
     * Anota 'password' como método demostrado en la sesión (loginMethodAdd()).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @param string $username
     * @param string $password Contraseña en claro.
     * @return User|null null si no existe o la contraseña no coincide.
     */
    public static function authenticate($username, $password): ?User
    {
        global $m, $config;
        if (!is_string($username) || !is_string($password) || trim($username) === '' || $password === '') {
            return null;
        }
        $doc = $m->{$config['sitedb']}->users->findOne([
            'username' => new MongoDB\BSON\Regex('^' . preg_quote(trim($username), '/') . '$', 'i'),
        ]);
        if (empty($doc) || $doc['username'] === 'guest') {
            return null;
        }
        $stored = $doc['password'] ?? null;
        if (!nfPasswordVerify($password, $stored) && !nfPasswordVerify(trim($password), $stored)) {
            return null;
        }
        if (password_needs_rehash((string) $stored, PASSWORD_DEFAULT)) {
            $m->{$config['sitedb']}->users->updateOne(['_id' => $doc['_id']], ['$set' => ['password' => nfPasswordHash($password)]]);
        }
        self::loginMethodAdd((string) $doc['_id'], 'password');
        return new User(['_id' => $doc['_id']]);
    }

    /**
     * Formas de iniciar sesión que se pueden exigir (Admin → Sitio y Admin → Usuarios).
     */
    public const LOGIN_METHODS = [
        'password' => 'Usuario y contraseña',
        'passkey' => 'Llave de acceso (passkey)',
        'google' => 'Google',
        'facebook' => 'Facebook',
        'microsoft' => 'Microsoft',
    ];

    /**
     * Lista de métodos a partir de lo guardado por inputCheckBoxs (['google' => true]) o de una lista (['google']).
     *
     * @param mixed $value
     * @return list<string> claves de LOGIN_METHODS; [] = cualquiera
     */
    public static function loginMethodsList($value): array
    {
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        }
        $value = is_array($value) ? $value : [];
        $chosen = array_is_list($value) ? $value : array_keys(array_filter($value, fn($v) => $v === true || $v === 'on'));
        return array_values(array_filter(array_keys(self::LOGIN_METHODS), fn($k) => in_array($k, $chosen, true)));
    }

    /**
     * Métodos con los que este usuario puede entrar: los suyos (login_methods, Admin → Usuarios) sustituyen a los
     * del sitio ($config['login_methods'], Admin → Sitio). $config['login_methods_disable'] en config.php suspende
     * la regla, para recuperar el acceso si nadie puede entrar.
     *
     * @global class_config $config
     * @return list<string> vacía = cualquiera
     */
    public function loginMethods(): array
    {
        global $config;
        if (!empty($config['login_methods_disable'])) {
            return [];
        }
        return self::loginMethodsList($this->info['login_methods'] ?? null) ?: self::loginMethodsList($config['login_methods'] ?? null);
    }

    /**
     * Regla del método obligatorio, sin sesión ni configuración global.
     *
     * @param list<string> $allowed métodos permitidos; [] = cualquiera
     * @param list<string> $used métodos demostrados en esta sesión
     * @param bool $hasPasskeys tiene una llave de acceso útil en este sitio
     * @return 'ok'|'enroll'|'denied' enroll = solo se admite llave de acceso y aún no tiene: debe registrarla
     */
    public static function loginMethodStatusFor(array $allowed, array $used, bool $hasPasskeys): string
    {
        if ($allowed === [] || array_intersect($allowed, $used) !== []) {
            return 'ok';
        }
        return $allowed === ['passkey'] && !$hasPasskeys ? 'enroll' : 'denied';
    }

    /**
     * Estado del usuario ante el método de inicio de sesión obligatorio. include.php lo revisa en cada petición.
     *
     * @return 'ok'|'enroll'|'denied'
     */
    public function loginMethodStatus(): string
    {
        return self::loginMethodStatusFor(
            $this->loginMethods(),
            self::loginMethodsUsed((string) ($this->info['_id'] ?? '')),
            nfWebAuthn::hasPasskeys((array) $this->info)
        );
    }

    /**
     * Anota en la sesión que el usuario demostró su identidad con $method. User::authenticate(), las llaves de acceso
     * y los inicios por OAuth ya lo hacen; un inicio de sesión propio del sitio lo llama junto con $_SESSION['user'].
     *
     *   $_SESSION['user'] = (string) $id;
     *   User::loginMethodAdd((string) $id, 'password');
     *
     * @param string $userId
     * @param string $method clave de LOGIN_METHODS
     * @return void
     */
    public static function loginMethodAdd(string $userId, string $method): void
    {
        // Ligado al usuario: lo que demostró una cuenta no vale para otra que entre en la misma sesión.
        $_SESSION['login_methods'] = [
            'user' => $userId,
            'methods' => array_values(array_unique([...self::loginMethodsUsed($userId), $method])),
        ];
    }

    /**
     * Métodos que el usuario demostró en esta sesión.
     *
     * @param string $userId
     * @return list<string>
     */
    public static function loginMethodsUsed(string $userId): array
    {
        $s = $_SESSION['login_methods'] ?? null;
        return $userId !== '' && is_array($s) && ($s['user'] ?? '') === $userId ? (array) $s['methods'] : [];
    }

    /**
     * Métodos que el sitio puede atender con la configuración dada.
     *
     * @param array<string, mixed>|ArrayAccess<string, mixed> $config
     * @param bool $passkeys llaves de acceso activadas y con dominio
     * @return list<string>
     */
    public static function loginMethodsAvailable($config, bool $passkeys): array
    {
        $out = $passkeys ? ['password', 'passkey'] : ['password'];
        foreach (['google', 'facebook', 'microsoft'] as $p) {
            if (!empty($config[$p . '_oauth_client_enable']) && !empty($config[$p . '_oauth_client_id'])) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * Métodos exigidos a algún usuario en particular (Admin → Usuarios).
     *
     * @global MongoDB\Client $m
     * @global class_config $config
     * @return list<string>
     */
    public static function loginMethodsByUser(): array
    {
        global $m, $config;
        $users = $m->{$config['sitedb']}->users;
        return array_values(array_filter(
            array_keys(self::LOGIN_METHODS),
            fn($k) => $users->findOne(['login_methods.' . $k => true], ['projection' => ['_id' => 1]]) !== null
        ));
    }

    /**
     * Qué ofrece /account/login. Con métodos obligatorios en el sitio se muestran esos y los que tenga asignados algún
     * usuario; la página no sabe todavía quién va a entrar.
     *
     * @param list<string> $site métodos del sitio; [] = cualquiera
     * @param list<string> $byUser resultado de loginMethodsByUser()
     * @return array{restricted: bool, methods: list<string>} restricted = hay alguna regla en uso
     */
    public static function loginMethodsOffered(array $site, array $byUser): array
    {
        return [
            'restricted' => $site !== [] || $byUser !== [],
            'methods' => $site === [] ? array_keys(self::LOGIN_METHODS) : self::loginMethodsList([...$site, ...$byUser]),
        ];
    }

    /**
     * loginMethodsOffered() con la configuración del sitio (en caché).
     *
     * @global class_config $config
     * @return array{restricted: bool, methods: list<string>}
     */
    public static function loginOffer(): array
    {
        global $config;
        if (!empty($config['login_methods_disable'])) {
            return self::loginMethodsOffered([], []);
        }
        $byUser = nfCacheRemember('login_methods_users', nfCacheTtl(), fn() => self::loginMethodsByUser());
        return self::loginMethodsOffered(self::loginMethodsList($config['login_methods'] ?? null), $byUser);
    }

    /**
     * true si un visitante sin cuenta puede crearla con $method. Mientras no haya métodos obligatorios los inicios por
     * OAuth crean la cuenta como siempre; con ellos respeta el registro abierto y los métodos del sitio.
     *
     * @global class_config $config
     * @param string $method clave de LOGIN_METHODS
     * @return bool
     */
    public static function loginCanCreate(string $method): bool
    {
        global $config;
        if (!self::loginOffer()['restricted']) {
            return true;
        }
        $site = self::loginMethodsList($config['login_methods'] ?? null);
        // Con solo llave de acceso la cuenta nace con contraseña y registra la llave al entrar.
        return !empty($config['canregister'])
            && ($site === [] || in_array($method, $site, true) || ($method === 'password' && $site === ['passkey']));
    }

    /**
     * Revisa los métodos que un administrador quiere exigir, para que nadie quede fuera por un descuido.
     *
     * @param list<string> $chosen métodos elegidos
     * @param list<string> $available métodos que el sitio puede atender
     * @param list<string>|null $used métodos con los que entró el administrador, si la regla se aplicará a él
     * @return string '' si se puede guardar
     */
    public static function loginMethodsError(array $chosen, array $available, ?array $used = null): string
    {
        if ($chosen === []) {
            return '';
        }
        $off = array_diff($chosen, $available);
        if ($off !== []) {
            return 'Active y configure primero: ' . self::loginMethodsText($off) . '.';
        }
        if ($used !== null && array_intersect($chosen, $used) === []) {
            return 'Esta regla se aplicaría también a usted y cerraría su sesión. Entre primero con: ' . self::loginMethodsText($chosen)
                . (in_array('passkey', $chosen, true) ? ' (o registre una llave de acceso en /account/security)' : '') . '.';
        }
        return '';
    }

    /**
     * Impide apagar un método que el sitio o algún usuario tiene como obligatorio.
     *
     * @param list<string> $available métodos que quedarían disponibles
     * @param list<string> $required métodos exigidos por el sitio o por usuario
     * @return string '' si se puede guardar
     */
    public static function loginMethodsOffError(array $available, array $required): string
    {
        $off = array_diff($required, $available);
        return $off === [] ? '' : 'No se puede desactivar ' . self::loginMethodsText($off)
            . ': el sitio o algún usuario lo tiene como inicio de sesión obligatorio (Admin → Sitio o Admin → Usuarios).';
    }

    /**
     * Nombres de los métodos para mostrar, en el idioma del usuario si existe.
     *
     * @global class_nframework $nframework
     * @param array<string> $methods
     * @return string
     */
    public static function loginMethodsText(array $methods): string
    {
        global $nframework;
        $lng = $nframework->language ?? [];
        return implode(', ', array_map(fn($k) => $lng['login_method_' . $k] ?? self::LOGIN_METHODS[$k] ?? $k, $methods));
    }

    /**
     * true si hay un usuario real (no el invitado 'guest').
     *
     * @return bool
     */
    public  function isLoggedIn(): bool
    {
        return !empty($this->info['username']) && $this->info['username'] != 'guest';
    }
    /**
     * true si el usuario debe activar la verificación en dos pasos (TOTP o llave de acceso) y aún no lo hace: el sitio la exige
     * a todos ($config['twofa_required'], Admin → Sitio) o solo a él (campo twofa_required, Admin → Usuarios).
     * include.php lo usa para retenerlo en /account/twofa-setup hasta que la active.
     *
     * @global class_config $config
     * @return bool
     */
    public function twofaPending(): bool
    {
        global $config;
        return $this->isLoggedIn() && self::twofaPendingFor(!empty($config['twofa_required']), (array) $this->info, nfWebAuthn::hasPasskeys((array) $this->info));
    }

    /**
     * true si el sitio o un administrador le exigen 2FA a este usuario (aunque ya lo tenga activo): entonces no
     * puede desactivarlo desde /account/security.
     *
     * @global class_config $config
     * @return bool
     */
    public function twofaRequired(): bool
    {
        global $config;
        return !empty($config['twofa_required']) || !empty($this->info['twofa_required']);
    }

    /**
     * Llave de recuperación nueva: 20 caracteres (100 bits) sin letras ambiguas, en grupos de 5
     * (p. ej. «K7Q2M-9XHTR-4BDWZ-P3NFC»). Se muestra una vez; guarde solo recoveryKeyHash().
     *
     * @return string
     */
    public static function recoveryKeyGenerate(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $key = '';
        for ($i = 0; $i < 20; $i++) {
            $key .= $alphabet[random_int(0, 31)];
        }
        return implode('-', str_split($key, 5));
    }

    /**
     * Hash con el que se guarda la llave (twofa_recovery). Ignora mayúsculas, espacios y guiones.
     *
     * @param string $key llave tal como la escribe el usuario
     * @return string sha256 en hexadecimal, o '' si no tiene el largo de una llave
     */
    public static function recoveryKeyHash(string $key): string
    {
        $key = strtoupper((string) preg_replace('/[\s\-]/', '', $key));
        return preg_match('/^[A-HJ-NP-Z2-9]{20}$/', $key) ? hash('sha256', $key) : '';
    }

    /**
     * true si $key es la llave de recuperación cuyo hash es $hash.
     *
     * @param string $key llave escrita por el usuario
     * @param mixed $hash valor guardado en twofa_recovery
     * @return bool
     */
    public static function recoveryKeyMatches(string $key, $hash): bool
    {
        $computed = self::recoveryKeyHash($key);
        return $computed !== '' && is_string($hash) && $hash !== '' && hash_equals($hash, $computed);
    }

    /**
     * Carpeta de las fotos de perfil ({_id}.png): $config['users_pictures'] o $DOCUMENT_ROOT/img/nf/users.
     * La usan /account/profile (al subir) y /images/pngto{formato}/users/ (al servir, ver gravatar()).
     *
     * @global class_config $config
     * @return string sin diagonal final
     */
    public static function picturesDir(): string
    {
        global $config;
        $dir = (string) ($config['users_pictures'] ?? '');
        if ($dir === '') {
            $dir = ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/img/nf/users';
        }
        return rtrim($dir, '/');
    }

    /**
     * Identificador público de una sesión para /account/sessions: el id real es la credencial de la sesión
     * y nunca se envía al navegador.
     *
     * @param string $sessionId id de la sesión (colección sessions)
     * @return string 20 caracteres hexadecimales
     */
    public static function sessionToken(string $sessionId): string
    {
        return substr(hash('sha256', 'nfsession:' . $sessionId), 0, 20);
    }

    /**
     * Descripción corta de un User-Agent («Chrome en Windows»), para la lista de sesiones.
     *
     * @param string $agent cabecera User-Agent
     * @return string
     */
    public static function describeAgent(string $agent): string
    {
        $browsers = ['Edg/' => 'Edge', 'OPR/' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Firefox/' => 'Firefox',
            'CriOS' => 'Chrome', 'Chrome/' => 'Chrome', 'FxiOS' => 'Firefox', 'Safari/' => 'Safari'];
        $systems = ['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows',
            'Mac OS X' => 'macOS', 'CrOS' => 'ChromeOS', 'Linux' => 'Linux'];
        $find = static function (array $map) use ($agent): string {
            foreach ($map as $needle => $name) {
                if (str_contains($agent, $needle)) {
                    return $name;
                }
            }
            return '';
        };
        $browser = $find($browsers);
        $system = $find($systems);
        if ($browser === '' && $system === '') {
            return $agent === '' ? 'Desconocido' : mb_substr($agent, 0, 60);
        }
        return trim($browser . ($browser !== '' && $system !== '' ? ' en ' : '') . $system);
    }

    /**
     * Clasifica las sesiones del usuario sin tocar MongoDB (lo usa sessionsReport()).
     *
     * - `active`: el documento existe en `sessions` y su último uso está dentro de `session.gc_maxlifetime`.
     * - `idle`: el documento existe pero rebasó ese tiempo; MongoSessionHandler no revisa la antigüedad al
     *   leer, así que **sigue valiendo** hasta que la purga (gc) lo borre.
     * - `gone`: está en la lista del usuario pero ya no en `sessions` (expiró y se purgó, o se cerró).
     *
     * Ejemplo:
     * ```php
     * $rows = User::sessionRows(['abc'], ['abc' => 1700000000], ['abc' => ['ip' => '1.2.3.4']], 1440, time());
     * ```
     *
     * @param array<int, string> $ids ids de sesión de la lista del usuario (`users.sessions`)
     * @param array<string, int|null> $alive id => último uso (segundos Unix) de los que existen en `sessions`
     * @param array<string, array{ip?: string, agent?: string, since?: int|null}> $info `users.sessions_info`
     *        (since en segundos Unix)
     * @param int $maxLifetime segundos de `session.gc_maxlifetime`
     * @param int $now segundos Unix actuales
     * @param string $currentId id de la sesión de quien consulta (se marca `current`)
     * @return array<int, array{id: string, token: string, current: bool, status: string, device: string, agent: string,
     *         ip: string, since: int|null, last: int|null, expires: int|null}> activas primero, luego inactivas y
     *         terminadas; dentro de cada grupo, la de uso más reciente primero.
     */
    public static function sessionRows(array $ids, array $alive, array $info, int $maxLifetime, int $now, string $currentId = ''): array
    {
        $rows = [];
        foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
            $i = is_array($info[$id] ?? null) ? $info[$id] : [];
            $exists = array_key_exists($id, $alive);
            $last = $exists && $alive[$id] !== null ? (int) $alive[$id] : null;
            if (!$exists) {
                $status = 'gone';
            } elseif ($last !== null && $now - $last > $maxLifetime) {
                $status = 'idle';
            } else {
                $status = 'active';
            }
            $agent = (string) ($i['agent'] ?? '');
            $rows[] = [
                'id' => $id,
                'token' => self::sessionToken($id),
                'current' => $currentId !== '' && $id === $currentId,
                'status' => $status,
                'device' => self::describeAgent($agent),
                'agent' => $agent,
                'ip' => (string) ($i['ip'] ?? ''),
                'since' => isset($i['since']) ? (int) $i['since'] : null,
                'last' => $last,
                'expires' => $last !== null ? $last + $maxLifetime : null,
            ];
        }
        $order = ['active' => 0, 'idle' => 1, 'gone' => 2];
        usort($rows, fn($a, $b) => [$order[$a['status']], !$a['current'], -($a['last'] ?? $a['since'] ?? 0)]
            <=> [$order[$b['status']], !$b['current'], -($b['last'] ?? $b['since'] ?? 0)]);
        return $rows;
    }

    /**
     * Sesiones del usuario con su estado (activa, inactiva o terminada), dispositivo, IP, inicio, último uso y
     * caducidad. Ver sessionRows().
     *
     * @return array<int, array{id: string, token: string, current: bool, status: string, device: string, agent: string,
     *         ip: string, since: int|null, last: int|null, expires: int|null}>
     */
    public function sessionsReport(): array
    {
        if (empty($this->info['_id'])) {
            return [];
        }
        $db = $this->m->{$this->db};
        $doc = $db->users->findOne(
            ['_id' => tomongoid($this->info['_id'])],
            ['projection' => ['sessions' => 1, 'sessions_info' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']]
        ) ?? [];
        $ids = array_values(array_filter((array) ($doc['sessions'] ?? []), 'is_string'));
        $alive = [];
        if ($ids !== []) {
            foreach ($db->sessions->find(['_id' => ['$in' => $ids]], ['projection' => ['last_accessed' => 1]]) as $s) {
                $last = $s['last_accessed'] ?? null;
                $alive[(string) $s['_id']] = $last instanceof MongoDB\BSON\UTCDateTime ? (int) floor((int) (string) $last / 1000) : null;
            }
        }
        $info = [];
        foreach ((array) ($doc['sessions_info'] ?? []) as $id => $i) {
            if (is_array($i)) {
                $since = $i['since'] ?? null;
                $i['since'] = $since instanceof MongoDB\BSON\UTCDateTime ? (int) floor((int) (string) $since / 1000) : null;
                $info[(string) $id] = $i;
            }
        }
        $current = session_status() === PHP_SESSION_ACTIVE ? (string) session_id() : '';
        return self::sessionRows($ids, $alive, $info, (int) ini_get('session.gc_maxlifetime') ?: 1440, time(), $current);
    }

    /**
     * Cierra sesiones del usuario: las borra de `sessions` (dejan de valer de inmediato), de su lista
     * (`users.sessions`) y de `users.sessions_info`. Solo se aceptan ids que sean del usuario.
     *
     * ```php
     * $user->closeSessions(array_diff((array) $user->sessions, [session_id()]));   // todas menos la actual
     * ```
     *
     * @param array<int, string> $ids ids de sesión
     * @return int sesiones quitadas de la lista
     */
    public function closeSessions(array $ids): int
    {
        if (empty($this->info['_id'])) {
            return 0;
        }
        $ids = array_values(array_intersect(array_filter((array) ($this->info['sessions'] ?? []), 'is_string'), $ids));
        if ($ids === []) {
            return 0;
        }
        $db = $this->m->{$this->db};
        $db->sessions->deleteMany(['_id' => ['$in' => $ids]]);
        $unset = [];
        foreach ($ids as $id) {
            if (preg_match('/^[A-Za-z0-9,\-]+$/', $id)) {
                $unset['sessions_info.' . $id] = '';
            }
        }
        $update = ['$pull' => ['sessions' => ['$in' => $ids]]];
        if ($unset !== []) {
            $update['$unset'] = $unset;
        }
        $db->users->updateOne(['_id' => tomongoid($this->info['_id'])], $update);
        $this->info['sessions'] = array_values(array_diff((array) $this->info['sessions'], $ids));
        return count($ids);
    }

    /**
     * Regla de twofaPending() sin depender de la sesión ni de la configuración global.
     *
     * @param bool $siteRequired el sitio exige 2FA a todos
     * @param array<string, mixed> $info documento del usuario (twofa_required, twofa_secret)
     * @param bool $hasPasskeys tiene una llave de acceso útil en este sitio: también cumple el requisito
     * @return bool
     */
    public static function twofaPendingFor(bool $siteRequired, array $info, bool $hasPasskeys = false): bool
    {
        return ($siteRequired || !empty($info['twofa_required'])) && empty($info['twofa_secret']) && !$hasPasskeys;
    }

    /**
     * Rutas que un usuario con 2FA pendiente (o que debe registrar una llave de acceso) puede abrir: la activación,
     * salir y recursos de la plantilla.
     *
     * @param string $path ruta de la petición (sin query)
     * @return bool
     */
    public static function twofaExemptPath(string $path): bool
    {
        if (in_array($path, ['/account/twofa-setup', '/account/webauthn', '/account/logout', '/main.js', '/sw.js', '/manifest.json', '/nf.webmanifest', '/favicon.ico', '/robots.txt'], true)) {
            return true;
        }
        return str_starts_with($path, '/images/');
    }

    /**
     * Sin sesión guarda la URL actual en $_SESSION['login_redirect'], redirige a /account/login y termina.
     *
     * @return void
     */
    public function requireAuth()
    {
        if (!$this->isLoggedIn()) {
            $_SESSION['login_redirect'] = $_SERVER['REQUEST_URI'] ?? '/';
            header('Location: /account/login');
            exit();
        }
    }

    /**
     * Valor booleano de permissions[$verb] del documento del usuario (acepta true/false, 1/0, 'true'/'false',
     * 'on'/'off'). false si no existe.
     *
     * @param string $verb Nombre del permiso.
     * @return bool
     */
    public function can($verb)
    {
        $val = isset($this->info['permissions']) && array_key_exists($verb, (array)$this->info['permissions'])
            ? $this->info['permissions'][$verb]
            : false;
        // Support common boolean representations (true/false, 1/0, "true"/"false", "on"/"off")
        $filtered = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $filtered === null ? (bool) $val : $filtered;
    }

    /**
     * true si el usuario está en el grupo $verb (colección usersgroups, campo users). Los grupos se consultan una
     * sola vez por petición.
     *
     * @global class_config $config
     * @param string $verb Nombre del grupo ('admins', 'developers'...).
     * @return bool
     */
    public function in($verb)
    {
        global $config;
        if (empty($this->info['_id'])) {
            return false;
        }
        // Una sola consulta por petición trae todos los grupos del usuario; in('admins'),
        // in('developers'), etc. se responden después sin volver a MongoDB.
        if ($this->groupCache === null) {
            $this->groupCache = [];
            foreach ($this->m->{$config['sitedb']}->usersgroups->find(
                ['users' => tomongoid($this->info['_id'])],
                ['projection' => ['_id' => 0, 'name' => 1]]
            ) as $group) {
                $this->groupCache[(string) ($group['name'] ?? '')] = true;
            }
        }
        return isset($this->groupCache[(string) $verb]);
    }

    /**
     * Inserta un usuario: username en minúsculas y password con nfPasswordHash(). No valida duplicados ni longitud
     * (NF_PASSWORD_MIN_LENGTH): hágalo antes.
     *
     * @global class_config $config
     * @global MongoDB\Client $m
     * @param array<string, mixed> $info Con 'username' y 'password' en claro, más los campos que se quieran guardar.
     * @return User
     */
    public static function create($info): User
    {
        global $config, $m;
        $info['username'] = strtolower($info['username']);
        $info['password'] = nfPasswordHash((string) $info['password']);
        $info['_id'] = new MongoDB\BSON\ObjectId();
        $m->{$config['sitedb']}->users->insertOne($info);
        return new User(['_id' =>  $info['_id']]);
    }

    /**
     * Documento completo del usuario como arreglo.
     *
     * @return array<string, mixed>
     */
    public function data()
    {
        return $this->info;
    }

    /**
     * URL de la foto de perfil ($height = $width si se omite). Usa AVIF o WebP según el navegador
     * (nfImageFormat()); la ruta /images/pngto{formato}/users/ la sirve nframework/router.php.
     *
     * @param int $width
     * @param int|null $height
     * @return string URL relativa.
     */
    public function gravatar($width = 32, $height = null)
    {
        $width = max(1, min(2048, (int) $width ?: 32));
        $height = $height === null || $height === '' ? $width : max(1, min(2048, (int) $height ?: $width));
        $format = nfImageFormat();
        return '/images/pngto' . $format . '/users/' . $width . '/' . $height . '/' . $this->info['_id'] . '.' . $format;
    }

    /**
     * Enlace del menú de usuario que lleva a /admin/; vacío si el usuario no está en el grupo admins
     * (admin/common2.php vuelve a comprobarlo al entrar).
     *
     * @return string HTML.
     */
    public function adminMenuButton(): string
    {
        if (!$this->in('admins')) {
            return '';
        }
        return <<<HTML
                        <a href="/admin/" class="button flat-button fg-black">
                            <span class="mif-cog"></span>&nbsp;Administración</a>
HTML;
    }

    /**
     * HTML del menú de usuario de la plantilla: iniciar sesión / registro para invitados; perfil, notificaciones
     * push (nfPush::button()), tema y cerrar sesión para usuarios, y un botón a /admin/ para el grupo admins.
     *
     * @global string $themecolor
     * @global class_config $config
     * @global ThemeSwitcher $themeswitcher
     * @return string HTML.
     */
    public function usermenu()
    {
        global $themecolor, $config, $themeswitcher;
        $addtheme = ' ' . $themecolor;
        $csrfToken = csrfToken('/account/login');
        $registerButton = '';
        if ($this->info['username'] != 'guest' && $this->info['username'] != '') {
            $safeUsername = htmlspecialchars((string) $this->info['username'], ENT_QUOTES, 'UTF-8');
            $avatar32 = htmlspecialchars($this->gravatar(32), ENT_QUOTES, 'UTF-8');
            $avatar120 = htmlspecialchars($this->gravatar(120), ENT_QUOTES, 'UTF-8');
            $adminButton = $this->adminMenuButton();
            // Activar/desactivar notificaciones push en este dispositivo (lo maneja /main.js).
            $pushButton = nfPush::publicKey() !== '' ? nfPush::button('button flat-button fg-black') : '';
            $result = <<<HTML
                <a href="#" class="app-bar-item">
                    <img src="{$avatar32}" alt="user picture" class="avatar">
                    <span class="ml-2 app-bar-name">{$safeUsername}</span>
                </a>
                <div class="d-menu context drop-down place-right" data-role="dropdown" data-stay-on-click="true" id="logindrop">
                    <div class="p-3 bg-white fg-black text-center" style="width:300px">
                        <img src="{$avatar120}" alt="user picture" class="avatar">
                        <div class="h4 mb-0">{$safeUsername}</div>
                        <div>{$this->title}</div>
                    </div>
                    <div class="bg-white d-flex flex-justify-between flex-equal-items p-2">
                        <a href="/account/" class="button flat-button fg-black">
                            <span class="mif-profile icon"></span>&nbsp;Mi cuenta</a>
                        <a href="/account/password" class="button flat-button fg-black">
                            <span class="mif-key"></span>&nbspContraseña</a>
                    </div>
                    <div class="bg-white d-flex flex-justify-between flex-equal-items p-2">
                        <a href="/account/security" class="button flat-button fg-black">
                            <span class="mif-security"></span>&nbsp;Seguridad</a>
                        {$adminButton}
                    </div>
                    <div class="bg-white d-flex flex-justify-between flex-equal-items p-2">
                        {$pushButton}
                    </div>
                    <div class="bg-white d-flex flex-justify-between flex-equal-items p-2">
                        {$themeswitcher}
                    </div>
                    <div class="bg-white d-flex flex-justify-between flex-equal-items p-2 bg-light">
                        <a href="#" class="button fg-black mr-1">
                            <span class="mif-bug"></span>&nbsp;Reportar un problema</a>
                        <a href="/account/logout" class="button fg-black">
                            <span class="mif-exit"></span>&nbsp;Salir</a>
                    </div>
                </div>
HTML;
        } else {
            $result = <<<HTML
<a href="#" class="app-bar-item">
    <span class="mif-enter icon"></span>
    <span class="visible-md">&nbsp;Iniciar</span>
</a>
<div class="d-menu context drop-down place-right" data-role="dropdown" data-stay-on-click="true" id="logindrop">
    <div class="p-3 " style="width:300px">
        <form method="POST" data-role="validator" action="/account/login">
            <input type="hidden" name="CSRFToken" value="{$csrfToken}">
            <h4 class="text-light">Iniciar sesión...</h4>
            <div class="frm-group">
                <label>Usuario</label>
                <input name="login[username]" data-role="input" data-prepend="<span class='mif-account-circle'></span>"  
                type="text" data-validate="required">
            </div>
            <div class="frm-group">
                <label>Contraseña</label>
                <input name="login[password]" data-role="input" data-prepend="<span class='mif-lock'></span>" 
                type="password" data-validate="required">
            </div>
            <label class="input-control checkbox small-check">
                <input name="login[remember]" type="checkbox">
                <span class="check"></span>
                <span class="caption">Recordar me</span>
            </label>
            {$themeswitcher}
            <div class="d-inline-flex">
                <button type="button" class="button" onclick="Metro.getPlugin('#logindrop','dropdown').close();">Cerrar</button>
                {$registerButton}
                <button name="op" value="Iniciar" class="button" type="submit">Iniciar</button>
            </div>
        </form>
    </div>
</div>
HTML;
        }

        return $result;
    }

    /**
     * @param string $name
     * @return bool
     */
    public function __isset($name)
    {
        return isset($this->info[$name]);
    }

    /**
     * Guarda el campo en memoria y en MongoDB ($set) si cambió. username y _id se ignoran.
     *
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set($name, $value)
    {
        switch ($name) {
            case 'username':
            case '_id':
                return true;
                break;
            default:
                if (($this->info[$name] ?? null) != $value) {
                    $this->info[$name] = $value;
                    $this->m->{$this->db}->users->updateOne(
                        ['_id' => tomongoid($this->info['_id'])],
                        ['$set' => [$name => $value]]
                    );
                }
        }
    }

    /**
     * Quita el campo en memoria y en MongoDB ($unset). username y _id se ignoran.
     *
     * @param string $name
     * @return void
     */
    public function __unset($name)
    {
        switch ($name) {
            case 'username':
            case '_id':
                return true;
                break;
            default:
                unset($this->info[$name]);
                $this->m->{$this->db}->users->updateOne(
                    ['_id' => tomongoid($this->info['_id'])],
                    ['$unset' => [$name => '']]
                );
        }
    }

    /**
     * @param string $name Campo del documento, '_id' (texto) o 'fullname'.
     * @return mixed null si el campo no existe.
     */
    public function __get($name)
    {
        $result = null;
        switch ($name) {
            case 'fullname':
                $result = $this->info['nombres'] . ' ' .
                    $this->info['primerap'] . ' ' .
                    $this->info['segundoap'];
                break;
            case '':
                $result = false;
                break;
            case '_id':
                $result = (string) $this->info['_id'];
                break;
            default:
                // if ($this->info)) {
                if (array_key_exists($name, $this->info)) {
                    //     if (property_exists( $this->info,$name)) {
                    $result = $this->info[$name];
                    //   }
                }
        }

        return $result;
    }

    /**
     * @return array{db: string, info: array<string, mixed>}
     */
    public function __debugInfo()
    {
        return [
            'db' => $this->db,
            'info' => $this->info,
        ];
    }

    /**
     * Igual que __set(): $user['campo'] = $valor.
     *
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function offsetSet(mixed $name, mixed $value): void
    {
        // Antes filtraba por el _id en texto y no guardaba nada en MongoDB.
        $this->__set((string) $name, $value);
    }

    /**
     * @param string $name
     * @return bool
     */
    public function offsetExists(mixed $name): bool
    {
        return isset($this->info[$name]);
    }

    /**
     * Igual que __unset(): unset($user['campo']).
     *
     * @param string $name
     * @return void
     */
    public function offsetUnset(mixed $name): void
    {
        $this->__unset((string) $name);
    }

    /**
     * Igual que __get(): $user['campo'].
     *
     * @param string $name
     * @return mixed
     */
    public function offsetGet(mixed $name): mixed
    {
        return $this->__get((string) $name);
    }
}
