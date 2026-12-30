<?php

/**
 * Git para Admin → Actualizar (framework y proyecto): ejecuta git sin shell como el usuario del servidor web,
 * con credenciales HTTPS opcionales que nunca se guardan ni aparecen en la línea de comandos.
 *
 * Las credenciales (usuario + token o contraseña) llegan en cada petición y se entregan a git por
 * GIT_ASKPASS: un script fijo, sin secretos, que lee NF_GIT_USER / NF_GIT_PASS del entorno del proceso. Los
 * credential helpers configurados se desactivan para que git no las almacene.
 *
 * Ejemplo:
 *   $git = new nfGit('/opt/nframework');
 *   $st = $git->status();                                  // rama, upstream, archivos cambiados
 *   $r = $git->commit(['includes/x.php'], 'fix(x): ...', 'Ana', 'ana@ejemplo.com');
 *   $r = $git->push(['user' => 'ana', 'pass' => 'ghp_...']);
 *   if (nfGit::isAuthError($r['output'])) { ... pedir credenciales ... }
 */
class nfGit
{
    /** @var string Raíz del repositorio. */
    public $dir;

    /** @var string HOME del proceso (www-data normalmente no tiene uno escribible). */
    public $home;

    /**
     * @param string $dir Raíz del repositorio.
     * @param string|null $home HOME para git; null = carpeta temporal por usuario del sistema.
     */
    public function __construct(string $dir, ?string $home = null)
    {
        $this->dir = rtrim($dir, '/');
        $this->home = $home ?? self::defaultHome();
    }

    /**
     * HOME temporal por usuario del sistema (si otro usuario creó el de www-data, no podría escribir en él).
     *
     * @return string
     */
    public static function defaultHome(): string
    {
        $home = sys_get_temp_dir() . '/nf-update-home-' . (function_exists('posix_geteuid') ? posix_geteuid() : get_current_user());
        if (!is_dir($home)) {
            @mkdir($home, 0700, true);
        }
        return $home;
    }

    /**
     * Entorno de git: sin prompts, safe.directory del repositorio (pertenece a otro usuario que el del servidor
     * web) y, con credenciales, GIT_ASKPASS y helpers desactivados. Con credenciales, un remoto SSH de github.com se
     * usa por HTTPS solo en esa ejecución: el servidor web no suele tener llave SSH y así el token basta.
     *
     * @param array{user?: string, pass?: string}|null $cred
     * @return array<string, string>
     */
    public function env(?array $cred = null): array
    {
        $config = [['safe.directory', $this->dir]];
        $env = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => $this->home,
            'GIT_TERMINAL_PROMPT' => '0',
            'LANG' => 'C.UTF-8',
        ];
        if (self::hasCredentials($cred)) {
            $env['GIT_ASKPASS'] = $this->askpass();
            $env['NF_GIT_USER'] = (string) $cred['user'];
            $env['NF_GIT_PASS'] = (string) $cred['pass'];
            $config[] = ['url.https://github.com/.insteadOf', 'git@github.com:'];
            $config[] = ['url.https://github.com/.insteadOf', 'ssh://git@github.com/'];
        }
        $env['GIT_CONFIG_COUNT'] = (string) count($config);
        foreach ($config as $i => [$key, $value]) {
            $env['GIT_CONFIG_KEY_' . $i] = $key;
            $env['GIT_CONFIG_VALUE_' . $i] = $value;
        }
        return $env;
    }

    /**
     * true si $cred trae usuario y contraseña/token utilizables.
     *
     * @param mixed $cred
     * @return bool
     */
    public static function hasCredentials($cred): bool
    {
        return is_array($cred) && is_string($cred['user'] ?? null) && is_string($cred['pass'] ?? null)
            && $cred['user'] !== '' && $cred['pass'] !== ''
            && !preg_match('/[\x00-\x1f\x7f]/', $cred['user'] . $cred['pass']);
    }

    /**
     * Script GIT_ASKPASS (sin secretos: responde con las variables de entorno del proceso).
     *
     * @return string Ruta del script.
     */
    private function askpass(): string
    {
        $file = $this->home . '/nf-askpass.sh';
        $script = "#!/bin/sh\ncase \"\$1\" in\n  Username*) printf '%s\\n' \"\$NF_GIT_USER\" ;;\n  *) printf '%s\\n' \"\$NF_GIT_PASS\" ;;\nesac\n";
        if (!is_file($file) || file_get_contents($file) !== $script) {
            file_put_contents($file, $script);
        }
        @chmod($file, 0700);
        return $file;
    }

    /**
     * Argumentos de git que desactivan los credential helpers del sistema (ni leen ni guardan las credenciales).
     * Va en la línea de comandos y no en GIT_CONFIG_*: proc_open descarta las variables de entorno con valor vacío y
     * git falla con "missing config value".
     *
     * @param array{user?: string, pass?: string}|null $cred
     * @return list<string>
     */
    public static function credentialArgs(?array $cred): array
    {
        return self::hasCredentials($cred) ? ['-c', 'credential.helper='] : [];
    }

    /**
     * Ejecuta git en el repositorio (argv, sin shell).
     *
     * @param list<string> $args
     * @param array{user?: string, pass?: string}|null $cred
     * @return array{code: int, output: string}
     */
    public function run(array $args, ?array $cred = null): array
    {
        $proc = proc_open(array_merge(['git', '-C', $this->dir], self::credentialArgs($cred), $args), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->dir, $this->env($cred));
        if (!is_resource($proc)) {
            return ['code' => -1, 'output' => 'No se pudo ejecutar git.'];
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($proc);
        $output = rtrim((string) $output);
        if (self::hasCredentials($cred)) {
            $output = str_replace((string) $cred['pass'], '***', $output);
        }
        return ['code' => $code, 'output' => $output];
    }

    /**
     * Interpreta `git status --porcelain=v1 -z`.
     *
     * @param string $z
     * @return list<array{code: string, path: string, orig: string|null}> code: XY de git (p. ej. ' M', '??', 'R ').
     */
    public static function parseStatus(string $z): array
    {
        $parts = explode("\0", $z);
        $files = [];
        for ($i = 0; $i < count($parts); $i++) {
            $entry = $parts[$i];
            if (strlen($entry) < 4) {
                continue;
            }
            $code = substr($entry, 0, 2);
            $orig = null;
            if ($code[0] === 'R' || $code[0] === 'C') {
                $orig = $parts[++$i] ?? null;   // en -z el origen del renombrado va en el campo siguiente
            }
            $files[] = ['code' => $code, 'path' => substr($entry, 3), 'orig' => $orig];
        }
        return $files;
    }

    /**
     * Estado del repositorio.
     *
     * @return array{branch: string, upstream: string, ahead: int, behind: int, files: list<array{code: string, path: string, orig: string|null}>, remote: string}
     */
    public function status(): array
    {
        $branch = $this->run(['rev-parse', '--abbrev-ref', 'HEAD']);
        $upstream = $this->run(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
        $counts = $this->run(['rev-list', '--left-right', '--count', 'HEAD...@{u}']);
        [$ahead, $behind] = $counts['code'] === 0 ? array_map('intval', preg_split('/\s+/', $counts['output'])) + [0, 0] : [0, 0];
        $remote = $this->run(['remote', 'get-url', 'origin']);
        return [
            'branch' => $branch['code'] === 0 ? $branch['output'] : '',
            'upstream' => $upstream['code'] === 0 ? $upstream['output'] : '',
            'ahead' => $ahead,
            'behind' => $behind,
            'files' => self::parseStatus($this->run(['status', '--porcelain=v1', '-z', '--untracked-files=normal'])['output']),
            'remote' => $remote['code'] === 0 ? $remote['output'] : '',
        ];
    }

    /**
     * Valida el autor de un commit (sin saltos de línea ni caracteres de control; correo válido).
     *
     * @param mixed $name
     * @param mixed $email
     * @return string|null Mensaje de error o null si es válido.
     */
    public static function authorError($name, $email): ?string
    {
        if (!is_string($name) || trim($name) === '' || strlen($name) > 100 || preg_match('/[\x00-\x1f\x7f<>]/', $name)) {
            return 'Nombre del autor inválido.';
        }
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Correo del autor inválido.';
        }
        return null;
    }

    /**
     * Commit de solo los archivos indicados (deben aparecer en el estado actual: no se aceptan rutas arbitrarias).
     *
     * @param list<string> $paths
     * @param string $message
     * @param string $name Autor.
     * @param string $email Correo del autor.
     * @return array{code: int, output: string}
     */
    public function commit(array $paths, string $message, string $name, string $email): array
    {
        $message = trim(str_replace("\r", '', $message));
        if ($message === '' || strlen($message) > 10000) {
            return ['code' => 1, 'output' => 'Escriba el mensaje del commit.'];
        }
        if (($error = self::authorError($name, $email)) !== null) {
            return ['code' => 1, 'output' => $error];
        }
        $allowed = [];
        foreach ($this->status()['files'] as $f) {
            $allowed[$f['path']] = true;
            if ($f['orig'] !== null) {
                $allowed[$f['orig']] = true;
            }
        }
        $paths = array_values(array_unique(array_filter($paths, fn($p) => is_string($p) && isset($allowed[$p]))));
        if (!$paths) {
            return ['code' => 1, 'output' => 'Seleccione al menos un archivo con cambios.'];
        }
        $add = $this->run(array_merge(['add', '-A', '--'], $paths));
        if ($add['code'] !== 0) {
            return ['code' => $add['code'], 'output' => "\$ git add\n" . $add['output'] . self::permissionHint($add['output'], $this->dir)];
        }
        // --only (por las rutas): no incluye lo que ya estuviera en el índice de antes.
        $r = $this->run(array_merge(['-c', 'user.name=' . trim($name), '-c', 'user.email=' . $email, 'commit', '-m', $message, '--'], $paths));
        $r['output'] .= self::permissionHint($r['output'], $this->dir);
        return $r;
    }

    /**
     * Push de los commits actuales a origin. Nunca fuerza: si la rama remota tiene commits que esta copia no, git lo
     * rechaza.
     *
     * @param array{user?: string, pass?: string}|null $cred
     * @param string $branch Rama de origin a la que se suben ('' = la actual, con -u si aún no tiene upstream). Si es
     *        otra, se crea si no existe y la rama local y su upstream no cambian.
     * @return array{code: int, output: string}
     */
    public function push(?array $cred = null, string $branch = ''): array
    {
        $st = $this->status();
        $target = $branch !== '' ? $branch : $st['branch'];
        if ($branch === '' && ($target === '' || $target === 'HEAD')) {
            return ['code' => 1, 'output' => 'No hay una rama actual a la que hacer push (HEAD separado): indique la rama.'];
        }
        if (!self::validBranch($target) || $target === 'HEAD' || $this->run(['check-ref-format', '--branch', $target])['code'] !== 0) {
            return ['code' => 1, 'output' => 'Nombre de rama inválido.'];
        }
        $args = $st['upstream'] === '' && $target === $st['branch'] ? ['push', '-u', 'origin', $target] : ['push', 'origin', 'HEAD:refs/heads/' . $target];
        $r = $this->run($args, $cred);
        if ($r['code'] !== 0 && preg_match('/non-fast-forward|fetch first/', $r['output'])) {
            $r['output'] .= $target === $st['branch']
                ? "\n\n>>> El remoto tiene commits que esta copia no: use Pull antes de Push."
                : "\n\n>>> La rama {$target} del remoto tiene commits que esta copia no: use otro nombre de rama.";
        }
        return $r;
    }

    /**
     * Ramas conocidas de origin (las del último fetch).
     *
     * @return list<string>
     */
    public function remoteBranches(): array
    {
        $r = $this->run(['for-each-ref', '--format=%(refname:lstrip=3)', 'refs/remotes/origin']);
        return $r['code'] !== 0 ? [] : array_values(array_filter(explode("\n", $r['output']), fn($b) => $b !== 'HEAD' && self::validBranch($b)));
    }

    /**
     * Nombre de rama aceptable para pasarlo a git.
     *
     * @param mixed $branch
     * @return bool
     */
    public static function validBranch($branch): bool
    {
        return is_string($branch) && preg_match('~^[A-Za-z0-9][A-Za-z0-9._/-]*$~', $branch) === 1 && !str_contains($branch, '..');
    }

    /**
     * URL de remoto aceptable: https://, ssh:// o usuario@host:ruta.
     *
     * @param mixed $url
     * @return bool
     */
    public static function validRemoteUrl($url): bool
    {
        return is_string($url) && strlen($url) <= 300 && !preg_match('/\s/', $url)
            && (preg_match('~^(https|ssh)://[A-Za-z0-9.\-@:]+/\S+$~', $url) || preg_match('~^[A-Za-z0-9._\-]+@[A-Za-z0-9.\-]+:[A-Za-z0-9._/\-]+$~', $url));
    }

    /**
     * true si el remoto es HTTP(S) (usa usuario + token; con SSH las credenciales no aplican).
     *
     * @param string $url
     * @return bool
     */
    public static function isHttpRemote(string $url): bool
    {
        return (bool) preg_match('~^https?://~i', $url);
    }

    /**
     * true si la salida de git indica que faltan credenciales o fueron rechazadas.
     *
     * @param string $output
     * @return bool
     */
    public static function isAuthError(string $output): bool
    {
        return (bool) preg_match('/Authentication failed|could not read (Username|Password)|terminal prompts disabled|Invalid username or (password|token)'
            . '|Permission to .+ denied|The requested URL returned error: 40[13]|Permission denied \(publickey\)|Host key verification failed/i', $output);
    }

    /**
     * Sugerencia cuando el usuario del servidor web no puede escribir en .git (repositorio de otro usuario).
     *
     * @param string $output
     * @param string $dir
     * @return string
     */
    public static function permissionHint(string $output, string $dir): string
    {
        if (!preg_match('/insufficient permission|Permission denied|unable to (create|write)|cannot lock ref|index\.lock/i', $output)
            || preg_match('/\(publickey\)/', $output)) {
            return '';
        }
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : get_current_user();
        return "\n\n>>> El usuario del servidor web ({$owner}) no puede escribir en el repositorio.\n"
            . ">>> En el servidor: sudo chgrp -R {$owner} {$dir}/.git && sudo chmod -R g+rwX {$dir}/.git && git -C {$dir} config core.sharedRepository group";
    }
}
