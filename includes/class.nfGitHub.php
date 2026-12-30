<?php

/**
 * Inicio de sesión en GitHub para Admin → Actualizar, sin escribir usuario ni contraseña de GitHub en el sitio:
 *  - tokenUrl(): página de GitHub para crear un token de acceso personal con nombre, vigencia y permisos ya
 *    elegidos; no requiere configurar nada. user() averigua a quién pertenece.
 *  - deviceStart() / devicePoll(): inicio por código (OAuth device flow). El administrador escribe en GitHub el código
 *    que ve en pantalla. Requiere el Client ID (es público, no hay client secret) de una OAuth App con «Enable
 *    Device Flow», en $config['github_client_id'].
 *
 * El token no se guarda en el servidor: se entrega al navegador, que lo envía en cada operación (ver nfGit).
 *
 *   $r = nfGitHub::deviceStart($config['github_client_id']);        // muestre $r['user_code'] y $r['verification_uri']
 *   $r = nfGitHub::devicePoll($clientId, $r['device_code']);        // cada $r['interval'] segundos
 *   if ($r['status'] === 'ok') { $login = nfGitHub::user($r['token']); }
 */
class nfGitHub
{
    /** Permiso que se pide al iniciar por código: leer y escribir los repositorios del usuario. */
    public const SCOPE = 'repo';
    /** Días de vigencia que se proponen para el token personal. */
    public const TOKEN_DAYS = 90;

    /**
     * Dueño y nombre de un remoto de github.com, HTTPS o SSH (con credenciales nfGit usa HTTPS); null si es otro servidor.
     *
     * @param string $url
     * @return array{owner: string, name: string}|null
     */
    public static function repo(string $url): ?array
    {
        return preg_match('~^(?:https://(?:[^/@]+@)?github\.com/|ssh://git@github\.com/|git@github\.com:)([A-Za-z0-9-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?$~i', $url, $m)
            ? ['owner' => $m[1], 'name' => $m[2]] : null;
    }

    /**
     * Página de GitHub para crear un token personal con permiso de escritura en el contenido de los repositorios.
     *
     * @param string $owner Usuario u organización dueña del repositorio ('' = la cuenta de quien lo crea).
     * @param string $name Nombre del token.
     * @return string
     */
    public static function tokenUrl(string $owner, string $name): string
    {
        return 'https://github.com/settings/personal-access-tokens/new?' . http_build_query(array_filter([
            'name' => mb_substr($name, 0, 40),
            'description' => 'Admin → Actualizar (git fetch, pull y push)',
            'target_name' => $owner,
            'expires_in' => self::TOKEN_DAYS,
            'contents' => 'write',
        ]));
    }

    /**
     * @param mixed $id
     * @return bool
     */
    public static function validClientId($id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9._-]{10,60}$/', $id) === 1;
    }

    /**
     * Pide el código que el usuario escribe en GitHub.
     *
     * @param string $clientId
     * @param callable(string, array<string, string>, list<string>): array<string, mixed>|null $http Para pruebas.
     * @return array{device_code: string, user_code: string, verification_uri: string, expires_in: int, interval: int}
     * @throws RuntimeException Con un mensaje para el usuario.
     */
    public static function deviceStart(string $clientId, ?callable $http = null): array
    {
        $r = ($http ?? [self::class, 'request'])('https://github.com/login/device/code', ['client_id' => $clientId, 'scope' => self::SCOPE], []);
        if (!is_string($r['device_code'] ?? null) || !is_string($r['user_code'] ?? null)) {
            throw new RuntimeException(self::errorText((string) ($r['error'] ?? '')));
        }
        return [
            'device_code' => $r['device_code'],
            'user_code' => $r['user_code'],
            // Fija: el navegador abre esta dirección.
            'verification_uri' => 'https://github.com/login/device',
            'expires_in' => max(60, (int) ($r['expires_in'] ?? 900)),
            'interval' => max(5, (int) ($r['interval'] ?? 5)),
        ];
    }

    /**
     * Pregunta si el usuario ya autorizó el código.
     *
     * @param string $clientId
     * @param string $deviceCode
     * @param callable(string, array<string, string>, list<string>): array<string, mixed>|null $http Para pruebas.
     * @return array{status: string, token?: string, interval?: int} status: ok | pending | slow_down (espere interval).
     * @throws RuntimeException Si caducó, se canceló o la app no es válida.
     */
    public static function devicePoll(string $clientId, string $deviceCode, ?callable $http = null): array
    {
        $r = ($http ?? [self::class, 'request'])('https://github.com/login/oauth/access_token', [
            'client_id' => $clientId, 'device_code' => $deviceCode, 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        ], []);
        if (is_string($r['access_token'] ?? null) && $r['access_token'] !== '') {
            return ['status' => 'ok', 'token' => $r['access_token']];
        }
        $error = (string) ($r['error'] ?? '');
        if ($error === 'authorization_pending') {
            return ['status' => 'pending'];
        }
        if ($error === 'slow_down') {
            return ['status' => 'slow_down', 'interval' => max(10, (int) ($r['interval'] ?? 10))];
        }
        throw new RuntimeException(self::errorText($error));
    }

    /**
     * Usuario al que pertenece un token.
     *
     * @param string $token
     * @param callable(string, array<string, string>, list<string>): array<string, mixed>|null $http Para pruebas.
     * @return string
     * @throws RuntimeException Si GitHub no lo acepta.
     */
    public static function user(string $token, ?callable $http = null): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{20,255}$/', $token)) {
            throw new RuntimeException('El token no tiene el formato de GitHub.');
        }
        $r = ($http ?? [self::class, 'request'])('https://api.github.com/user', [], ['Authorization: Bearer ' . $token]);
        if (!is_string($r['login'] ?? null) || $r['login'] === '') {
            throw new RuntimeException('GitHub no aceptó el token: caducó, se revocó o está incompleto.');
        }
        return $r['login'];
    }

    /**
     * @param string $error Código de error de GitHub.
     * @return string
     */
    private static function errorText(string $error): string
    {
        return [
            'expired_token' => 'El código caducó; pida otro.',
            'access_denied' => 'Se canceló la autorización en GitHub.',
            'incorrect_client_credentials' => 'GitHub no reconoce el Client ID.',
            'Not Found' => 'GitHub no reconoce el Client ID.',
            'incorrect_device_code' => 'El código ya no es válido; pida otro.',
            'device_flow_disabled' => 'La OAuth App no tiene activado «Enable Device Flow».',
        ][$error] ?? 'GitHub no aceptó la solicitud' . ($error !== '' ? ' (' . mb_substr($error, 0, 80) . ')' : '') . '.';
    }

    /**
     * POST de formulario (GET sin datos) que espera JSON. Solo se llama con las direcciones fijas de esta clase.
     *
     * @param string $url
     * @param array<string, string> $data
     * @param list<string> $headers
     * @return array<string, mixed>
     * @throws RuntimeException Si no hay conexión.
     */
    private static function request(string $url, array $data, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'nframework',
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        ] + ($data !== [] ? [CURLOPT_POSTFIELDS => http_build_query($data)] : []));
        $body = curl_exec($ch);
        if (!is_string($body)) {
            error_log('nfGitHub: ' . curl_error($ch));
            throw new RuntimeException('No se pudo conectar con GitHub.');
        }
        $json = json_decode($body, true);
        return is_array($json) ? $json : [];
    }
}
