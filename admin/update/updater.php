<?php
/*
 * Implementación común de Admin → Actualizar framework (index.php) y Admin → Actualizar proyecto (project.php):
 * Git (estado, fetch, pull, forzar, commit, push con credenciales), Composer y migraciones.
 *  - framework: el repositorio de nframework (carpeta de este archivo); composer en includes/.
 *  - project: el repositorio del sitio (el que contiene DOCUMENT_ROOT); composer si tiene composer.json.
 * La página que lo incluye define $updScope antes del require.
 */
if (!isset($updScope) || !in_array($updScope, ['framework', 'project'], true)) {
    http_response_code(404);
    exit;
}
require '../common2.php';
requireGroup('admins');

$updFrameworkDir = dirname(__DIR__, 2);
$updDocroot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: $updFrameworkDir;
// Sitio único: el document root es el framework y el "proyecto" comparte su repositorio.
$updSingle = nfSiteLayout::isFrameworkRoot($updDocroot, $updFrameworkDir);
if ($updScope === 'framework') {
    $repoDir = $updFrameworkDir;
    $composerDir = $updFrameworkDir . '/includes';
} else {
    $repoDir = $updSingle ? null : nfSiteLayout::gitRoot($updDocroot);
    // Un repositorio que contiene al framework (p. ej. /var/www con .git) no es el del sitio.
    if ($repoDir !== null && str_starts_with($updFrameworkDir . '/', rtrim($repoDir, '/') . '/')) {
        $repoDir = null;
    }
    $composerDir = $repoDir !== null && is_file($repoDir . '/composer.json') ? $repoDir : null;
}
$updGitRepo = $repoDir !== null ? new nfGit($repoDir) : null;

/**
 * Ejecuta un comando sin shell (argv) y devuelve código de salida y salida combinada.
 * HOME y COMPOSER_HOME se fijan porque www-data normalmente no tiene un HOME escribible.
 */
function updRun(array $cmd, string $cwd, bool $stderr = true): array
{
    global $repoDir;
    $home = nfGit::defaultHome();
    $env = [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        'HOME' => $home,
        'COMPOSER_HOME' => $home . '/composer',
        'COMPOSER_NO_INTERACTION' => '1',
        'GIT_TERMINAL_PROMPT' => '0',
        // safe.directory: el repo pertenece a otro usuario distinto al del servidor web
        // (también lo necesita composer, que invoca git internamente).
        'GIT_CONFIG_COUNT' => '1',
        'GIT_CONFIG_KEY_0' => 'safe.directory',
        'GIT_CONFIG_VALUE_0' => (string) ($repoDir ?? $cwd),
        'LANG' => 'C.UTF-8',
    ];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => $stderr ? ['redirect', 1] : ['file', '/dev/null', 'w']], $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return ['code' => -1, 'output' => 'No se pudo ejecutar el comando.'];
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return ['code' => proc_close($proc), 'output' => rtrim((string) $output)];
}

/** Credenciales HTTPS de la petición (no se guardan en el servidor). */
function updCred(): ?array
{
    $cred = ['user' => $_POST['git_user'] ?? '', 'pass' => $_POST['git_pass'] ?? ''];
    return nfGit::hasCredentials($cred) ? $cred : null;
}

/** Rama elegida para el push ('' = la actual). nfGit::push() la valida. */
function updPushBranch(): string
{
    return is_string($_POST['branch'] ?? null) ? trim($_POST['branch']) : '';
}

/** git en el repositorio del módulo; $net = operación contra el remoto (usa las credenciales si llegaron). */
function updGit(array $args, bool $net = false): array
{
    global $updGitRepo;
    return $updGitRepo->run($args, $net ? updCred() : null);
}

/** Marca el resultado si git pidió credenciales (el navegador abre el panel y reintenta). */
function updAuth(array $result, array $r): array
{
    global $updGitRepo;
    if ($r['code'] !== 0 && nfGit::isAuthError($r['output'])) {
        $remote = $updGitRepo->run(['remote', 'get-url', 'origin'])['output'];
        $result['auth'] = nfGit::isHttpRemote($remote) || nfGitHub::repo($remote) !== null ? 'https' : 'ssh';
        $result['output'] .= $result['auth'] === 'https'
            ? "\n\n>>> El remoto pide credenciales: inicie sesión en GitHub o escriba usuario y token en «Credenciales de git» y repita."
            : "\n\n>>> El remoto usa SSH: el usuario del servidor web necesita una llave SSH autorizada (deploy key),"
                . ' o cambie origin a la URL HTTPS para usar usuario y token.';
    }
    return $result;
}

/** PHP de la misma versión que el sitio: /usr/bin/php puede ser otra versión con otras extensiones. */
function updPhp(): string
{
    foreach ([PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, PHP_BINDIR . '/php'] as $candidate) {
        if (is_executable($candidate)) {
            return $candidate;
        }
    }
    return 'php';
}

/**
 * Migraciones de este sitio en un proceso nuevo (nframework/upgrade.php): después de Pull / Forzar el proceso
 * web todavía tiene cargado el código anterior.
 */
function updMigrateCli(array $extra = []): array
{
    global $updFrameworkDir, $updDocroot;
    return updRun(array_merge([updPhp(), $updFrameworkDir . '/nframework/upgrade.php', '--host=' . updHost(),
        '--docroot=' . $updDocroot], $extra), $updFrameworkDir);
}

/** Host del sitio para la CLI (el del bloque de config.php que atiende esta petición). */
function updHost(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    return preg_match('/^[A-Za-z0-9._\-]+(:\d+)?$/', $host) ? $host : 'localhost';
}

function updUpgrader(): nfUpgrader
{
    global $m, $config;
    $docroot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    $up = new nfUpgrader($m->{$config['sitedb']}, nfUpgrader::defaultDirs($docroot), $docroot);
    $up->context = ['host' => updHost(), 'docroot' => $docroot, 'config' => $config, 'client' => $m];
    return $up;
}

function updComposer(array $args, bool $stderr = true): array
{
    global $composerDir, $updFrameworkDir;
    $php = updPhp();
    $r = updRun(array_merge([$php, $updFrameworkDir . '/includes/composer.phar'], $args, ['--no-interaction', '--no-ansi', '--working-dir=' . $composerDir]), $composerDir, $stderr);
    if ($r['code'] !== 0 && preg_match('/Could not delete|could not be (created|written)|is not writable|Permission denied/i', $r['output'])) {
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : get_current_user();
        $r['output'] .= "\n\n>>> El usuario del servidor web ({$owner}) no puede modificar algunos archivos de composer.\n"
            . ">>> Ejecuta en el servidor: sudo chown -R {$owner}: " . $composerDir . '/vendor ' . $composerDir . '/composer.json ' . $composerDir . '/composer.lock';
    }
    return $r;
}

/**
 * Rama de origin a la que se alinea la copia al forzar: la del upstream actual si existe en origin; si no, la
 * rama por omisión del remoto (origin/HEAD) o master.
 */
function updForceTarget(): ?string
{
    $candidates = [];
    $upstream = updGit(['rev-parse', '--abbrev-ref', '--symbolic-full-name', '@{u}']);
    if ($upstream['code'] === 0 && str_starts_with($upstream['output'], 'origin/')) {
        $candidates[] = substr($upstream['output'], 7);
    }
    $current = updGit(['rev-parse', '--abbrev-ref', 'HEAD']);
    if ($current['code'] === 0) {
        $candidates[] = $current['output'];
    }
    $head = updGit(['symbolic-ref', '--short', 'refs/remotes/origin/HEAD']);
    if ($head['code'] === 0 && str_starts_with($head['output'], 'origin/')) {
        $candidates[] = substr($head['output'], 7);
    }
    $candidates[] = 'master';
    $candidates[] = 'main';
    foreach ($candidates as $branch) {
        if (nfGit::validBranch($branch)
            && updGit(['rev-parse', '--verify', '--quiet', 'refs/remotes/origin/' . $branch])['code'] === 0) {
            return $branch;
        }
    }
    return null;
}

function updValidPackage($name): bool
{
    return is_string($name) && preg_match('~^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$~', $name) === 1;
}

if ($nframework->isAjax()) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit;
    }
    if (!csrfValidate()) {
        $result = ['success' => false, 'output' => 'La página caducó: recárguela.'];
        exit;
    }
    set_time_limit(0);
    ignore_user_abort(true);
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if ($updGitRepo === null && (str_starts_with($action, 'git_') && $action !== 'git_init')) {
        $result = ['success' => false, 'output' => 'Este proyecto no tiene repositorio git.'];
        exit;
    }
    if ($composerDir === null && str_starts_with($action, 'composer_')) {
        $result = ['success' => false, 'output' => 'Este proyecto no tiene composer.json.'];
        exit;
    }
    $package = $_POST['package'] ?? '';
    $version = is_string($_POST['version'] ?? null) ? trim($_POST['version']) : '';
    // Opcional: ignora versión de PHP y extensiones requeridas (ext-*) del servidor.
    $platform = ($_POST['ignore_platform'] ?? '') === '1' ? ['--ignore-platform-reqs'] : [];

    if (in_array($action, ['composer_update_pkg', 'composer_require', 'composer_remove'], true) && !updValidPackage($package)) {
        $result = ['success' => false, 'output' => 'Nombre de paquete inválido (formato vendor/paquete).'];
        exit;
    }
    if ($version !== '' && !preg_match('/^[A-Za-z0-9.*^~<>=|,@ -]{1,64}$/', $version)) {
        $result = ['success' => false, 'output' => 'Restricción de versión inválida.'];
        exit;
    }

    switch ($action) {
        case 'git_status':
            $st = $updGitRepo->status();
            $result = [
                'success' => $st['branch'] !== '',
                'branch' => $st['branch'],
                'upstream' => $st['upstream'],
                'ahead' => $st['ahead'],
                'behind' => $st['behind'],
                'remote' => updGit(['remote', '-v'])['output'],
                'remoteurl' => $st['remote'],
                'https' => nfGit::isHttpRemote($st['remote']) || nfGitHub::repo($st['remote']) !== null,
                'files' => $st['files'],
                'branches' => $updGitRepo->remoteBranches(),
                'log' => updGit(['log', '-15', '--pretty=format:%h  %ad  %an  %s', '--date=short'])['output'],
                'incoming' => $st['upstream'] !== '' ? updGit(['log', '--pretty=format:%h  %ad  %an  %s', '--date=short', 'HEAD..@{u}'])['output'] : '',
                // Pull (--ff-only) no puede: sin upstream, o con commits locales que el remoto no tiene.
                'needsforce' => $st['upstream'] === '' || ($st['ahead'] > 0 && $st['behind'] > 0),
            ];
            break;
        case 'git_commit':
        case 'git_commit_push':
            $paths = array_values(array_filter((array) ($_POST['paths'] ?? []), 'is_string'));
            $r = $updGitRepo->commit($paths, is_string($_POST['message'] ?? null) ? $_POST['message'] : '',
                is_string($_POST['author_name'] ?? null) ? $_POST['author_name'] : '',
                is_string($_POST['author_email'] ?? null) ? $_POST['author_email'] : '');
            $result = ['success' => $r['code'] === 0, 'output' => "\$ git commit\n" . $r['output']];
            if ($r['code'] === 0 && $action === 'git_commit_push') {
                $p = $updGitRepo->push(updCred(), updPushBranch());
                $result = updAuth(['success' => $p['code'] === 0, 'output' => $result['output'] . "\n\n\$ git push\n" . $p['output']
                    . ($p['code'] !== 0 ? "\n\n>>> El commit quedó hecho localmente: corrija el problema y use Push." : '')], $p);
            }
            break;
        case 'git_push':
            $p = $updGitRepo->push(updCred(), updPushBranch());
            $result = updAuth(['success' => $p['code'] === 0, 'output' => "\$ git push\n" . $p['output']], $p);
            break;
        case 'gh_client':
            // Client ID (público) de la OAuth App con la que se inicia sesión por código; '' lo quita.
            $id = is_string($_POST['client_id'] ?? null) ? trim($_POST['client_id']) : '';
            if ($id !== '' && !nfGitHub::validClientId($id)) {
                $result = ['success' => false, 'output' => 'Client ID inválido.'];
                break;
            }
            $m->{$config['sitedb']}->configs->updateOne(['_id' => 'site'], $id === '' ? ['$unset' => ['github_client_id' => '']] : ['$set' => ['github_client_id' => $id]], ['upsert' => true]);
            nfCacheForget(null);
            $result = ['success' => true, 'output' => $id === '' ? 'Client ID eliminado.' : 'Client ID guardado: ya puede iniciar sesión con GitHub.'];
            break;
        case 'gh_user':
        case 'gh_start':
        case 'gh_poll':
            // Inicio de sesión en GitHub. El token se devuelve al navegador: no se guarda en el servidor.
            try {
                $clientId = (string) ($config['github_client_id'] ?? '');
                if ($action === 'gh_user') {
                    $result = ['success' => true, 'user' => nfGitHub::user(is_string($_POST['token'] ?? null) ? trim($_POST['token']) : '')];
                } elseif ($action === 'gh_start') {
                    $d = nfGitHub::deviceStart($clientId);
                    $_SESSION['nfgithub'] = ['code' => $d['device_code'], 'expires' => time() + $d['expires_in']];
                    unset($d['device_code']);
                    $result = ['success' => true] + $d;
                } else {
                    $flow = $_SESSION['nfgithub'] ?? null;
                    if (!is_array($flow) || $flow['expires'] < time()) {
                        throw new RuntimeException('El código caducó; pida otro.');
                    }
                    $r = nfGitHub::devicePoll($clientId, $flow['code']);
                    $result = ['success' => true] + $r;
                    if ($r['status'] === 'ok') {
                        unset($_SESSION['nfgithub']);
                        $result['user'] = nfGitHub::user($r['token']);
                    }
                }
            } catch (RuntimeException $e) {
                if ($action !== 'gh_user') {
                    unset($_SESSION['nfgithub']);
                }
                $result = ['success' => false, 'output' => $e->getMessage()];
            }
            break;
        case 'git_init':
            // Solo el proyecto, y solo si aún no tiene repositorio: crea el repositorio, el .gitignore con las
            // ligas al framework y los archivos de contexto para agentes de IA.
            if ($updScope !== 'project' || $updSingle || $updGitRepo !== null) {
                $result = ['success' => false, 'output' => 'No aplica: el proyecto ya tiene repositorio o es el del framework.'];
                break;
            }
            $url = is_string($_POST['remote'] ?? null) ? trim($_POST['remote']) : '';
            if ($url !== '' && !nfGit::validRemoteUrl($url)) {
                $result = ['success' => false, 'output' => 'URL del remoto inválida (https://..., ssh://... o usuario@host:ruta).'];
                break;
            }
            $updGitRepo = new nfGit($updDocroot);
            $log = [];
            $r = $updGitRepo->run(['init']);
            $log[] = "\$ git init\n" . $r['output'] . nfGit::permissionHint($r['output'], $updDocroot);
            if ($r['code'] === 0) {
                $ign = nfSiteLayout::writeGitignore($updDocroot);
                $log[] = $ign ? '.gitignore: ' . implode(' ', $ign) : '.gitignore sin cambios';
                $ag = nfSiteLayout::installAgents($updDocroot, $updFrameworkDir);
                foreach ($ag['created'] as $f) {
                    $log[] = 'Creado ' . $f;
                }
                foreach ($ag['failed'] as $f) {
                    $log[] = 'No se pudo crear ' . $f;
                }
                if ($url !== '') {
                    $rr = $updGitRepo->run(['remote', 'add', 'origin', $url]);
                    $log[] = "\$ git remote add origin " . $url . ($rr['output'] !== '' ? "\n" . $rr['output'] : '');
                }
                $log[] = 'Listo: revise los archivos en Git → Cambios locales y haga el primer commit.';
            }
            $result = ['success' => $r['code'] === 0, 'output' => implode("\n", $log)];
            break;
        case 'git_force':
            // Deja la copia igual que origin/<rama>. Nada se pierde: los commits locales quedan en una rama
            // respaldo/... y los cambios sin commit en git stash. Los archivos sin seguimiento (config.php,
            // vendor/, datos del sitio) no se tocan: no se ejecuta git clean.
            $log = [];
            $fetch = updGit(['fetch', '--prune', 'origin'], true);
            $log[] = '$ git fetch --prune origin' . ($fetch['output'] !== '' ? "\n" . $fetch['output'] : '');
            $target = $fetch['code'] === 0 ? updForceTarget() : null;
            if ($target === null) {
                $result = updAuth(['success' => false, 'output' => implode("\n", $log) . "\n\nNo se encontró la rama de origin a la que actualizar."], $fetch);
                break;
            }
            $remote = 'origin/' . $target;
            $head = updGit(['rev-parse', '--verify', '--quiet', 'HEAD']);
            if ($head['code'] === 0 && updGit(['merge-base', '--is-ancestor', 'HEAD', $remote])['code'] !== 0) {
                $backup = 'respaldo/' . date('Ymd-His');
                $r = updGit(['branch', $backup, 'HEAD']);
                $log[] = $r['code'] === 0
                    ? "Commits locales respaldados en la rama {$backup} (" . substr($head['output'], 0, 7) . ')'
                    : 'No se pudo crear el respaldo: ' . $r['output'];
                if ($r['code'] !== 0) {
                    $result = ['success' => false, 'output' => implode("\n", $log)];
                    break;
                }
            }
            if (updGit(['status', '--porcelain', '--untracked-files=no'])['output'] !== '') {
                $r = updGit(['stash', 'push', '-m', 'Admin → Actualizar ' . date('Y-m-d H:i:s')]);
                $log[] = $r['code'] === 0 ? 'Cambios locales guardados con git stash (recupérelos con: git stash pop)' : 'No se pudo guardar con git stash: ' . $r['output'];
                if ($r['code'] !== 0) {
                    $result = ['success' => false, 'output' => implode("\n", $log)];
                    break;
                }
            }
            $r = updGit(['checkout', '-f', '-B', $target, $remote]);
            $log[] = '$ git checkout -f -B ' . $target . ' ' . $remote . "\n" . $r['output'];
            if ($r['code'] === 0) {
                updGit(['branch', '--set-upstream-to=' . $remote, $target]);   // por si checkout no lo ligó
                $log[] = 'Listo: ' . updGit(['log', '-1', '--pretty=format:%h  %ad  %s', '--date=short'])['output'];
                $log[] = 'Si cambiaron dependencias, ejecute Composer → Install.';
            }
            $result = ['success' => $r['code'] === 0, 'output' => implode("\n", array_filter($log, fn($l) => $l !== ''))];
            if ($r['code'] === 0 && ($_POST['migrate'] ?? '1') === '1') {
                $mg = updMigrateCli();
                $result['output'] .= "\n\n--- Migraciones ---\n" . $mg['output'];
                $result['success'] = $mg['code'] === 0;
            }
            break;
        case 'mig_status':
            $result = ['success' => true] + updUpgrader()->status();
            break;
        case 'mig_run':
            $run = updUpgrader()->run(($_POST['dry'] ?? '') === '1');
            $result = ['success' => $run['ok'], 'output' => implode("\n", $run['log'])];
            break;
        case 'mig_code':
            $docroot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
            $hits = nfUpgrader::scanCode(nfUpgrader::discover(nfUpgrader::defaultDirs($docroot)), $docroot);
            $result = ['success' => true, 'matches' => $hits, 'output' => count($hits) . ' coincidencia(s) en ' . $docroot];
            break;
        case 'mig_apply_code':
            $docroot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
            $only = array_values(array_filter((array) ($_POST['rules'] ?? []), 'is_string'));
            $applied = nfUpgrader::applyCode(nfUpgrader::discover(nfUpgrader::defaultDirs($docroot)), $docroot, $only ?: null);
            $result = ['success' => true, 'output' => implode("\n", $applied['log'] ?: ['No hubo cambios.'])];
            break;
        case 'git_fetch':
            $r = updGit(['fetch', '--prune'], true);
            $result = updAuth(['success' => $r['code'] === 0, 'output' => $r['output'] ?: 'Fetch completado.'], $r);
            break;
        case 'git_pull':
            // Solo fast-forward: nunca crea merges ni pisa cambios locales.
            $r = updGit(['pull', '--ff-only'], true);
            $result = updAuth(['success' => $r['code'] === 0, 'output' => $r['output']], $r);
            if ($r['code'] === 0 && ($_POST['migrate'] ?? '1') === '1') {
                $mg = updMigrateCli();
                $result['output'] .= "\n\n--- Migraciones ---\n" . $mg['output'];
                $result['success'] = $mg['code'] === 0;
            }
            break;
        case 'composer_info':
            $ver = updComposer(['--version']);
            $show = updComposer(['show', '--direct', '--format=json'], false);
            $installed = json_decode($show['output'], true);
            $result = [
                'success' => $ver['code'] === 0,
                'version' => $ver['output'],
                'packages' => $installed['installed'] ?? [],
                'output' => is_array($installed) ? '' : $show['output'],
            ];
            break;
        case 'composer_outdated':
            $r = updComposer(array_merge(['outdated', '--direct', '--format=json'], $platform), false);
            $data = json_decode($r['output'], true);
            $result = [
                'success' => is_array($data),
                'packages' => $data['installed'] ?? [],
                'output' => is_array($data) ? '' : $r['output'],
            ];
            break;
        case 'composer_install':
            $r = updComposer(array_merge(['install', '--no-dev', '--optimize-autoloader'], $platform));
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_update':
            $r = updComposer(array_merge(['update', '--no-dev', '--optimize-autoloader'], $platform));
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_update_pkg':
            $r = updComposer(array_merge(['update', $package, '--with-dependencies', '--no-dev', '--optimize-autoloader'], $platform));
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_require':
            $r = updComposer(array_merge(['require', $version === '' ? $package : $package . ':' . $version, '--update-no-dev', '--optimize-autoloader'], $platform));
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_remove':
            $r = updComposer(array_merge(['remove', $package, '--update-no-dev', '--optimize-autoloader'], $platform));
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_dump':
            $r = updComposer(['dump-autoload', '--optimize', '--no-dev']);
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_validate':
            $r = updComposer(['validate', '--no-check-publish']);
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        case 'composer_selfupdate':
            $r = updComposer(['self-update']);
            $result = ['success' => $r['code'] === 0, 'output' => $r['output']];
            break;
        default:
            http_response_code(400);
            $result = ['success' => false, 'output' => 'Acción desconocida.'];
    }
    exit;
}

$nframework->usecommon = true;
$updTitle = $updScope === 'framework' ? 'Actualizar framework' : 'Actualizar proyecto';
$nframework->metas['title'] = $updTitle;
// Autor por omisión de los commits: el administrador con sesión.
$updAuthorEmail = filter_var((string) ($user->email ?? ''), FILTER_VALIDATE_EMAIL) ?: (filter_var((string) $user->username, FILTER_VALIDATE_EMAIL) ?: '');
$updAuthorName = trim((string) ($user->name ?? '')) ?: (string) $user->username;
// Inicio de sesión en GitHub: si origin es de github.com, HTTPS o SSH.
$updGitHub = $updGitRepo !== null ? nfGitHub::repo($updGitRepo->run(['remote', 'get-url', 'origin'])['output']) : null;
$updGitHubClient = nfGitHub::validClientId($config['github_client_id'] ?? null) ? (string) $config['github_client_id'] : '';
$updCsrf = csrfToken((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
?>
<style>
    /* Tabla de estado: ancho fijo para que los remotos largos se desplacen dentro de su <pre>. */
    .upd-info { width: 100%; table-layout: fixed; }
    .upd-info th { width: 160px; }
    .upd-packages { min-width: 640px; }
    .upd-files td:first-child { width: 32px; }
    .upd-files code { word-break: break-all; }
    @media (max-width: 640px) { .upd-info th { width: 96px; } }
</style>
<div class="container p-5">
    <div class="box shadow-large">
        <div class="box-title"><?= htmlspecialchars($updTitle) ?>
            <a class="button small flat-button" style="float:right" href="<?= $updScope === 'framework' ? 'project.php' : 'index.php' ?>">
                <span class="mif-swap"></span> <?= $updScope === 'framework' ? 'Actualizar proyecto' : 'Actualizar framework' ?></a>
        </div>
        <?php if ($updScope === 'framework') { ?>
            <div class="remark <?= $updSingle ? 'info' : 'warning' ?>">
                Repositorio del framework: <code><?= htmlspecialchars($updFrameworkDir) ?></code>.
                <?php if (!$updSingle) { ?>
                    Lo comparten todos los sitios que ligan esta carpeta: un commit o una actualización aquí los afecta a todos.
                    El código de este sitio (<code><?= htmlspecialchars($updDocroot) ?></code>) se publica en <a href="project.php">Actualizar proyecto</a>.
                <?php } else { ?>
                    Sitio único: las páginas del sitio viven en el mismo repositorio.
                <?php } ?>
                Mensajes de commit con Conventional Commits y scope: <code>fix(base): ...</code>, <code>feat(admin): ...</code>.
            </div>
        <?php } elseif ($updSingle) { ?>
            <div class="remark info">Sitio único: el document root es el repositorio del framework, así que no hay un repositorio de proyecto aparte. Use <a href="index.php">Actualizar framework</a>.</div>
        <?php } elseif ($repoDir === null) { ?>
            <div class="remark warning">
                El proyecto (<code><?= htmlspecialchars($updDocroot) ?></code>) aún no tiene repositorio git.
                Al iniciarlo se crea un <code>.gitignore</code> que excluye las ligas al framework (<?= htmlspecialchars(implode(' ', nfSiteLayout::gitignore())) ?>)
                y, si no existen, <code>AGENTS.md</code> y <code>CLAUDE.md</code> para que los agentes de IA lean el contexto del framework sin modificarlo.
            </div>
            <div class="row mb-2">
                <div class="cell-md-8"><input type="text" id="upd-init-remote" data-role="input" data-prepend="origin" placeholder="https://github.com/usuario/sitio.git (opcional)" data-nf-noautofill></div>
                <div class="cell-md-4"><button class="button primary" onclick="updInit()"><span class="mif-plus"></span> Iniciar repositorio</button></div>
            </div>
        <?php } else { ?>
            <div class="remark info">
                Repositorio del proyecto: <code><?= htmlspecialchars($repoDir) ?></code>. Las ligas al framework no forman parte de él;
                los cambios del framework se publican en <a href="index.php">Actualizar framework</a>.
                <?php $updMissingIgnore = $repoDir === $updDocroot ? nfSiteLayout::missingGitignore($repoDir) : []; if ($updMissingIgnore === null || $updMissingIgnore) { ?>
                    <br><span class="fg-orange">El <code>.gitignore</code> no excluye <?= htmlspecialchars(implode(' ', $updMissingIgnore ?? nfSiteLayout::gitignore())) ?>: ejecute <code>nframework/test.php</code> para agregarlo.</span>
                <?php } ?>
            </div>
        <?php } ?>
        <ul data-role="tabs" data-expand="true">
            <?php if ($updGitRepo !== null) { ?><li><a href="#upd-git"><span class="mif-github"></span> Git</a></li><?php } ?>
            <?php if ($composerDir !== null) { ?><li><a href="#upd-composer"><span class="mif-cube"></span> Composer</a></li><?php } ?>
            <li><a href="#upd-mig"><span class="mif-database"></span> Migraciones <span id="upd-mig-badge" class="badge inline bg-orange fg-white" style="display:none"></span></a></li>
        </ul>
        <div class="border bd-default no-border-top p-3">
            <?php if ($updGitRepo !== null) { ?>
            <div id="upd-git">
                <div class="mb-2">
                    <button class="button" onclick="updGitStatus()"><span class="mif-loop2"></span> Actualizar estado</button>
                    <button class="button" onclick="updRun('git_fetch', {}, updGitStatus)"><span class="mif-download"></span> Fetch</button>
                    <button class="button primary" onclick="updConfirm('¿Actualizar el código con git pull (--ff-only)?', 'git_pull', {migrate: updMigrateFlag()}, updAfterUpdate)"><span class="mif-cloud-download"></span> Pull</button>
                    <button class="button success" onclick="updPush()" title="Sube los commits locales a origin; la rama de destino se puede cambiar abajo, en «Push»"><span class="mif-cloud-upload"></span> Push</button>
                    <button class="button alert" onclick="updForce()" title="Deja el código igual que el remoto aunque Pull no pueda"><span class="mif-warning"></span> Forzar actualización</button>
                </div>
                <label class="d-block mb-2" title="Ejecuta upgrades/*.php pendientes con el código recién descargado">
                    <input type="checkbox" id="upd-migrate" checked> Aplicar las migraciones de base de datos al terminar Pull / Forzar
                </label>
                <div id="upd-force-hint" class="remark warning" style="display:none">
                    Pull no puede actualizar esta copia (rama sin upstream o con historial distinto al del remoto).
                    Use <b>Forzar actualización</b>: deja el código igual que el remoto y respalda lo local.
                </div>
                <table class="table compact subcompact upd-info">
                    <tr><th>Rama</th><td id="upd-branch"></td></tr>
                    <tr><th>Upstream</th><td id="upd-upstream"></td></tr>
                    <tr><th>Adelante / Atrás</th><td id="upd-aheadbehind"></td></tr>
                    <tr><th>Remotos</th><td><pre id="upd-remote" class="stay-on m-0"></pre></td></tr>
                </table>

                <details id="upd-cred" class="border bd-default p-2 mb-3">
                    <summary><span class="mif-key"></span> Credenciales de git <span id="upd-cred-state" class="text-muted"></span></summary>
                    <p class="text-muted mt-2 mb-2">Para remotos HTTPS privados y para Push: usuario y un token de acceso personal (en GitHub, con permiso <i>Contents: write</i>).
                        No se guardan en el servidor: viajan solo en las operaciones contra el remoto (Fetch, Pull, Forzar, Push) y git las recibe por <code>GIT_ASKPASS</code>.
                        Si <code>origin</code> es SSH de github.com, al capturarlas la operación se hace por HTTPS sin cambiar el remoto. Con otros remotos SSH no aplican: el usuario del servidor web necesita una llave autorizada.</p>
                    <?php if ($updGitHub !== null) { ?>
                    <div class="mb-3">
                        <?php if ($updGitHubClient !== '') { ?>
                            <button class="button dark" onclick="updGhLogin()"><span class="mif-github"></span> Iniciar sesión con GitHub</button>
                        <?php } ?>
                        <a class="button" target="_blank" rel="noopener noreferrer" href="<?= htmlspecialchars(nfGitHub::tokenUrl($updGitHub['owner'], 'nframework ' . $updGitHub['name'])) ?>"><span class="mif-key"></span> Crear token en GitHub</a>
                        <span class="text-muted">En GitHub elija el repositorio <code><?= htmlspecialchars($updGitHub['owner'] . '/' . $updGitHub['name']) ?></code>, genere el token y péguelo abajo: el usuario se llena solo.</span>
                        <div id="upd-gh-code" class="remark info" style="display:none">
                            Escriba este código en <a href="https://github.com/login/device" target="_blank" rel="noopener noreferrer">github.com/login/device</a>:
                            <code id="upd-gh-user-code" class="text-bold" style="font-size:1.5rem"></code>
                            <button class="button small" onclick="updGhCancel()">Cancelar</button>
                            <div class="text-muted">Esperando la autorización… Hágalo solo si usted pidió este código.</div>
                        </div>
                        <details class="mt-2">
                            <summary><?= $updGitHubClient !== '' ? 'Configuración de «Iniciar sesión con GitHub»' : 'Activar el botón «Iniciar sesión con GitHub» (opcional, una sola vez)' ?></summary>
                            <p class="text-muted mt-2 mb-2">Cree una <a href="https://github.com/settings/applications/new" target="_blank" rel="noopener noreferrer">OAuth App en GitHub</a> (nombre y URL de su sitio; como <i>callback URL</i>, la misma URL),
                                marque <b>Enable Device Flow</b> y copie aquí su <b>Client ID</b>. Es público: no se necesita el <i>client secret</i>. El inicio de sesión da acceso a todos los repositorios de la cuenta (permiso <code>repo</code>); un token se puede limitar a uno.</p>
                            <div class="row">
                                <div class="cell-md-6"><input type="text" id="upd-gh-client" data-role="input" data-prepend="Client ID" value="<?= htmlspecialchars($updGitHubClient) ?>" data-nf-noautofill></div>
                                <div class="cell-md-3"><button class="button" onclick="updGhClient()">Guardar</button></div>
                            </div>
                        </details>
                    </div>
                    <?php } ?>
                    <div class="row">
                        <div class="cell-md-4"><input type="text" id="upd-cred-user" data-role="input" data-prepend="Usuario" autocomplete="off" data-nf-noautofill></div>
                        <div class="cell-md-5"><input type="password" id="upd-cred-pass" data-role="input" data-prepend="Token" autocomplete="new-password" data-nf-noautofill></div>
                        <div class="cell-md-3">
                            <label title="Se borran al cerrar la pestaña"><input type="checkbox" id="upd-cred-remember"> Recordar en esta pestaña</label>
                            <button class="button small" onclick="updCredClear()">Olvidar</button>
                        </div>
                    </div>
                </details>

                <h6>Cambios locales</h6>
                <div class="nf-scroll-x">
                    <table class="table compact subcompact striped upd-files">
                        <thead><tr><th><input type="checkbox" id="upd-files-all" title="Todos" onclick="$('.upd-file').prop('checked', this.checked)"></th><th>Estado</th><th>Archivo</th></tr></thead>
                        <tbody id="upd-files"></tbody>
                    </table>
                </div>
                <div id="upd-commit" class="mt-2">
                    <textarea id="upd-commit-msg" data-role="textarea" rows="3" placeholder="<?= $updScope === 'framework' ? 'fix(base): describa el cambio en inglés (Conventional Commits)' : 'Mensaje del commit' ?>"></textarea>
                    <div class="row mt-2">
                        <div class="cell-md-4"><input type="text" id="upd-author-name" data-role="input" data-prepend="Autor" value="<?= htmlspecialchars($updAuthorName) ?>"></div>
                        <div class="cell-md-4"><input type="email" id="upd-author-email" data-role="input" data-prepend="Correo" value="<?= htmlspecialchars($updAuthorEmail) ?>"></div>
                        <div class="cell-md-4">
                            <button class="button success" onclick="updCommit(false)"><span class="mif-checkmark"></span> Commit</button>
                            <button class="button primary" onclick="updCommit(true)"><span class="mif-upload"></span> Commit y Push</button>
                        </div>
                    </div>
                </div>
                <h6 class="mt-4">Push</h6>
                <div class="row">
                    <div class="cell-md-8">
                        <input type="text" id="upd-push-branch" data-role="input" data-prepend="Rama (opcional)" list="upd-branches" maxlength="200" autocomplete="off" data-nf-noautofill>
                        <datalist id="upd-branches"></datalist>
                        <small class="text-muted">Vacía: la rama actual. Con otro nombre, los commits se suben a esa rama de origin (se crea si no existe) y la copia local sigue en la suya. También la usa «Commit y Push».</small>
                    </div>
                    <div class="cell-md-4"><button class="button success" onclick="updPush()"><span class="mif-cloud-upload"></span> Push <span id="upd-push-count"></span></button></div>
                </div>
                <h6 class="mt-4">Commits pendientes por descargar</h6>
                <pre id="upd-incoming" class="stay-on bg-light p-2"></pre>
                <h6>Últimos commits</h6>
                <pre id="upd-log" class="stay-on bg-light p-2"></pre>
            </div>
            <?php } ?>
            <div id="upd-mig">
                <table class="table compact subcompact upd-info">
                    <tr><th>Framework</th><td id="upd-mig-fw"></td></tr>
                    <tr><th>Este sitio</th><td id="upd-mig-site"></td></tr>
                </table>
                <div class="mb-2">
                    <button class="button" onclick="updMigStatus()"><span class="mif-loop2"></span> Actualizar estado</button>
                    <button class="button" onclick="updRun('mig_run', {dry: '1'})"><span class="mif-eye"></span> Simular</button>
                    <button class="button primary" onclick="updConfirm('¿Aplicar las migraciones pendientes a la base de datos de este sitio?', 'mig_run', {}, updMigStatus)"><span class="mif-database"></span> Aplicar pendientes</button>
                    <button class="button" onclick="updMigCode()"><span class="mif-search"></span> Revisar código del sitio</button>
                </div>
                <h6>Pendientes</h6>
                <pre id="upd-mig-pending" class="stay-on bg-light p-2"></pre>
                <h6>Código del sitio</h6>
                <p class="text-muted">Cambios del framework que pueden afectar páginas del sitio. Solo los marcados como automáticos se corrigen solos (con respaldo en <code>.nfupgrade/</code>); el resto hay que revisarlo a mano.</p>
                <div class="nf-scroll-x"><table class="table compact striped"><thead><tr><th>Archivo</th><th>Cambio</th><th>Línea</th></tr></thead><tbody id="upd-mig-code"><tr><td colspan="3" class="text-muted">Use «Revisar código del sitio».</td></tr></tbody></table></div>
                <button class="button success mt-2" id="upd-mig-fix" style="display:none" onclick="updMigFix()"><span class="mif-magic-wand"></span> Aplicar correcciones automáticas</button>
                <h6 class="mt-4">Aplicadas</h6>
                <pre id="upd-mig-applied" class="stay-on bg-light p-2"></pre>
            </div>
            <?php if ($composerDir !== null) { ?>
            <div id="upd-composer">
                <div class="mb-2" id="upd-composer-version"></div>
                <div class="mb-2">
                    <label title="Ignora la versión de PHP y las extensiones (ext-*) que exigen los paquetes">
                        <input type="checkbox" id="upd-ignore-platform"> Ignorar requisitos de plataforma (--ignore-platform-reqs)
                    </label>
                </div>
                <div class="mb-2">
                    <button class="button" onclick="updComposerInfo()"><span class="mif-loop2"></span> Recargar</button>
                    <button class="button" onclick="updComposerOutdated()"><span class="mif-search"></span> Buscar actualizaciones</button>
                    <button class="button" onclick="updConfirm('¿Ejecutar composer install?', 'composer_install', {}, updComposerInfo)"><span class="mif-download"></span> Install</button>
                    <button class="button primary" onclick="updConfirm('¿Ejecutar composer update de TODOS los paquetes?', 'composer_update', {}, updComposerInfo)"><span class="mif-cloud-download"></span> Update todo</button>
                    <button class="button" onclick="updRun('composer_dump')"><span class="mif-files-empty"></span> Dump autoload</button>
                    <button class="button" onclick="updRun('composer_validate')"><span class="mif-checkmark"></span> Validate</button>
                    <button class="button" onclick="updConfirm('¿Actualizar composer.phar?', 'composer_selfupdate', {}, updComposerInfo)"><span class="mif-upload"></span> Self-update</button>
                </div>
                <div class="row mb-2">
                    <div class="cell-md-5"><input type="text" id="upd-pkg" data-role="input" placeholder="vendor/paquete"></div>
                    <div class="cell-md-3"><input type="text" id="upd-ver" data-role="input" placeholder="versión (opcional) ej. ^2.0"></div>
                    <div class="cell-md-4">
                        <button class="button success" onclick="updRequire()"><span class="mif-plus"></span> Require</button>
                    </div>
                </div>
                <div class="nf-scroll-x">
                    <table class="table compact striped upd-packages">
                        <thead><tr><th>Paquete</th><th>Instalada</th><th>Disponible</th><th>Descripción</th><th style="width:110px">Opciones</th></tr></thead>
                        <tbody id="upd-packages"></tbody>
                    </table>
                </div>
            </div>
            <?php } ?>
        </div>
        <h6 class="mt-4">Salida</h6>
        <pre id="upd-output" class="stay-on bg-dark fg-white p-2" style="max-height:400px;overflow:auto;white-space:pre-wrap"></pre>
    </div>
</div>
<script>
    var updOutdated = {};
    var updUrl = location.pathname;   // el token CSRF está ligado a esta ruta
    var updCsrf = <?= json_encode($updCsrf) ?>;
    var updCredKey = 'nfgit:' + <?= json_encode($updScope . ':' . ($repoDir ?? '')) ?>;
    // Operaciones contra el remoto: son las únicas que reciben las credenciales.
    var updNetActions = ['git_fetch', 'git_pull', 'git_force', 'git_push', 'git_commit_push'];

    function updEsc(s) {
        // html() no escapa las comillas, y esto también se usa dentro de atributos (data-paths, value).
        return $('<div>').text(s == null ? '' : String(s)).html().replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function updPost(action, data) {
        var base = {
            action: action,
            CSRFToken: updCsrf,
            ignore_platform: $('#upd-ignore-platform').is(':checked') ? '1' : '0'
        };
        if (updNetActions.indexOf(action) >= 0 && $('#upd-cred-user').val() && $('#upd-cred-pass').val()) {
            base.git_user = $('#upd-cred-user').val();
            base.git_pass = $('#upd-cred-pass').val();
            updCredSave();
        }
        return $.ajax({
            url: updUrl,
            type: 'post',
            dataType: 'json',
            data: $.extend(base, data || {})
        });
    }

    function updCredSave() {
        try {
            if ($('#upd-cred-remember').is(':checked')) {
                sessionStorage.setItem(updCredKey, JSON.stringify({user: $('#upd-cred-user').val(), pass: $('#upd-cred-pass').val()}));
            } else {
                sessionStorage.removeItem(updCredKey);
            }
        } catch (e) {}
        updCredState();
    }

    function updCredLoad() {
        try {
            var c = JSON.parse(sessionStorage.getItem(updCredKey) || 'null');
            if (c) {
                $('#upd-cred-user').val(c.user);
                $('#upd-cred-pass').val(c.pass);
                $('#upd-cred-remember').prop('checked', true);
            }
        } catch (e) {}
        updCredState();
    }

    /** Al pegar un token de GitHub, averigua el usuario. */
    function updGhDetect() {
        var token = $.trim($('#upd-cred-pass').val());
        if (!$('#upd-gh-code').length || $('#upd-cred-user').val() || !/^(github_pat_|gh[a-z]_)\w{20,}$/.test(token)) return;
        updPost('gh_user', {token: token}).done(function (r) {
            if (r.success) updGhSignedIn(r.user, token); else toast(r.output);
        });
    }

    function updGhSignedIn(user, token) {
        $('#upd-cred-user').val(user);
        $('#upd-cred-pass').val(token);
        updCredSave();
        toast('Sesión de GitHub: ' + user);
    }

    var updGhTimer = null;

    function updGhCancel() {
        clearTimeout(updGhTimer);
        updGhTimer = null;
        $('#upd-gh-code').hide();
    }

    function updGhLogin() {
        updGhCancel();
        updPost('gh_start').done(function (r) {
            if (!r.success) { $('#upd-output').text(r.output); toast(r.output); return; }
            $('#upd-gh-user-code').text(r.user_code);
            $('#upd-gh-code').show();
            updGhWait(r.interval);
        });
    }

    function updGhWait(seconds) {
        var timer = updGhTimer = setTimeout(function () {
            updPost('gh_poll').done(function (r) {
                if (updGhTimer !== timer) return;   // se canceló o se pidió otro código
                if (r.success && r.status !== 'ok') { updGhWait(r.interval || seconds); return; }
                updGhCancel();
                if (r.success) updGhSignedIn(r.user, r.token); else { $('#upd-output').text(r.output); toast(r.output); }
            }).fail(function () {
                if (updGhTimer === timer) updGhWait(seconds);
            });
        }, seconds * 1000);
    }

    function updGhClient() {
        updRun('gh_client', {client_id: $.trim($('#upd-gh-client').val())}).done(function (r) {
            if (r.success) location.reload();
        });
    }

    function updPushBranch() {
        return $.trim($('#upd-push-branch').val());
    }

    function updPush() {
        updConfirm('¿Hacer push de los commits locales a ' + (updPushBranch() ? 'la rama «' + updPushBranch() + '» de origin' : 'la rama actual en origin') + '?', 'git_push', {branch: updPushBranch()}, updGitStatus);
    }

    function updCredClear() {
        $('#upd-cred-user, #upd-cred-pass').val('');
        $('#upd-cred-remember').prop('checked', false);
        updCredSave();
    }

    function updCredState() {
        $('#upd-cred-state').text($('#upd-cred-user').val() && $('#upd-cred-pass').val() ? '— ' + $('#upd-cred-user').val() : '— sin capturar');
    }

    function updRun(action, data, after) {
        var $buttons = $('#upd-git button, #upd-composer button, #upd-mig button').prop('disabled', true);
        $('#upd-output').text('Ejecutando ' + action + '...');
        return updPost(action, data).done(function (r) {
            $('#upd-output').text(r.output || (r.success ? 'OK' : 'Error'));
            toast(r.success ? 'Completado' : 'Error, revisa la salida');
            if (r.auth === 'https') {
                // El remoto pidió credenciales: se abre el panel para capturarlas y repetir.
                $('#upd-cred').prop('open', true)[0].scrollIntoView({behavior: 'smooth', block: 'center'});
                $('#upd-cred-user').trigger('focus');
            }
            if (after) after();
        }).fail(function (xhr) {
            $('#upd-output').text('Error ' + xhr.status + ': ' + xhr.responseText);
        }).always(function () {
            $buttons.prop('disabled', false);
        });
    }

    function updConfirm(question, action, data, after) {
        if (confirm(question)) updRun(action, data, after);
    }

    function updMigrateFlag() {
        return $('#upd-migrate').is(':checked') ? '1' : '0';
    }

    function updAfterUpdate() {
        updGitStatus();
        updMigStatus();
    }

    function updMigStatus() {
        updPost('mig_status').done(function (r) {
            $('#upd-mig-fw').text(r.framework);
            $('#upd-mig-site').html(updEsc(r.site || '(sin registrar)') + (r.outdated ? ' <span class="fg-orange text-bold">— hay que actualizar</span>' : ' <span class="fg-green">— al día</span>'));
            var p = (r.pending || []).map(function (x) { return x.id + '  (' + x.version + ')  ' + x.description; });
            $('#upd-mig-pending').text((r.errors || []).map(function (e) { return 'Aviso: ' + e; }).concat(p).join('\n') || 'Nada pendiente.');
            $('#upd-mig-applied').text((r.applied || []).map(function (a) { return (a.ok ? '✓ ' : '✗ ') + a.fecha + '  ' + a.id + (a.salida ? '\n    ' + a.salida.replace(/\n/g, '\n    ') : ''); }).join('\n') || 'Ninguna.');
            var n = (r.pending || []).length;
            $('#upd-mig-badge').text(n).toggle(n > 0);
        });
    }

    function updMigCode() {
        updRun('mig_code', {}).done(function (r) {
            var rows = (r.matches || []).map(function (h) {
                return '<tr><td><code>' + updEsc(h.file) + ':' + h.line + '</code></td><td>' + (h.fixable ? '<span class="badge inline bg-green fg-white">automática</span> ' : '') +
                    updEsc(h.description) + '</td><td><code>' + updEsc(h.text) + '</code></td></tr>';
            });
            $('#upd-mig-code').html(rows.join('') || '<tr><td colspan="3">Sin coincidencias: el código del sitio no usa lo que cambió.</td></tr>');
            $('#upd-mig-fix').toggle((r.matches || []).some(function (h) { return h.fixable; }));
        });
    }

    function updMigFix() {
        if (confirm('¿Aplicar las correcciones automáticas al código del sitio? Los archivos originales se copian a .nfupgrade/<fecha>/.')) {
            updRun('mig_apply_code', {}, updMigCode);
        }
    }

    function updForce() {
        var msg = 'Forzar actualización\n\n' +
            'El código quedará igual que la rama de GitHub (origin), aunque la rama local sea otra o el historial haya cambiado.\n\n' +
            '- Los commits locales se respaldan en una rama respaldo/<fecha>.\n' +
            '- Los cambios sin commit se guardan con git stash.\n' +
            '- No se tocan los archivos sin seguimiento (config.php, vendor/, datos del sitio).\n\n' +
            '¿Continuar?';
        if (confirm(msg)) updRun('git_force', {migrate: updMigrateFlag()}, updAfterUpdate);
    }

    function updGitStatus() {
        updPost('git_status').done(function (r) {
            $('#upd-branch').text(r.branch);
            $('#upd-upstream').text(r.upstream || '(sin upstream)');
            $('#upd-aheadbehind').html(r.ahead + ' / ' + (r.behind > 0 ? '<span class="fg-red text-bold">' + r.behind + '</span>' : r.behind));
            $('#upd-remote').text(r.remote);
            updRenderFiles(r.files || []);
            $('#upd-push-branch').attr('placeholder', r.branch);
            $('#upd-push-count').text(r.ahead > 0 ? '(' + r.ahead + ')' : '');
            $('#upd-branches').html((r.branches || []).map(function (b) { return '<option value="' + updEsc(b) + '"></option>'; }).join(''));
            if (!r.https) $('#upd-cred-state').text('— el remoto no es HTTPS');
            $('#upd-incoming').text(r.incoming || 'Nada pendiente (usa Fetch para consultar el remoto).');
            $('#upd-log').text(r.log);
            $('#upd-force-hint').toggle(!!r.needsforce);
        });
    }

    var updStatusNames = {M: 'modificado', A: 'agregado', D: 'borrado', R: 'renombrado', C: 'copiado', U: 'en conflicto', '?': 'nuevo'};

    function updRenderFiles(files) {
        var html = files.map(function (f) {
            var c = f.code.trim().charAt(0) || ' ';
            var paths = [f.path].concat(f.orig ? [f.orig] : []);
            return '<tr><td><input type="checkbox" class="upd-file" checked data-paths="' + updEsc(JSON.stringify(paths)) + '"></td>' +
                '<td><code>' + updEsc(f.code) + '</code> ' + updEsc(updStatusNames[c] || '') + '</td>' +
                '<td><code>' + updEsc(f.path) + '</code>' + (f.orig ? ' <span class="text-muted">← ' + updEsc(f.orig) + '</span>' : '') + '</td></tr>';
        });
        $('#upd-files').html(html.join('') || '<tr><td colspan="3" class="text-muted">Sin cambios locales.</td></tr>');
        $('#upd-files-all').prop('checked', files.length > 0);
        $('#upd-commit textarea, #upd-commit .button.success, #upd-commit .button.primary').prop('disabled', files.length === 0);
    }

    function updCommit(push) {
        var paths = [];
        $('.upd-file:checked').each(function () {
            paths = paths.concat(JSON.parse($(this).attr('data-paths')));
        });
        var msg = $.trim($('#upd-commit-msg').val());
        if (!paths.length) { toast('Seleccione al menos un archivo'); return; }
        if (!msg) { toast('Escriba el mensaje del commit'); $('#upd-commit-msg').trigger('focus'); return; }
        var question = '¿Commit de ' + paths.length + ' archivo(s)' + (push ? ' y push a origin' + (updPushBranch() ? ', rama «' + updPushBranch() + '»' : '') : '') + '?' +
            <?= json_encode($updScope === 'framework' && !$updSingle ? "\n\nEs el framework compartido: el cambio llega a todos los sitios que lo usan." : '') ?>;
        if (!confirm(question)) return;
        updRun(push ? 'git_commit_push' : 'git_commit', {
            paths: paths,
            message: msg,
            branch: push ? updPushBranch() : '',
            author_name: $('#upd-author-name').val(),
            author_email: $('#upd-author-email').val()
        }, updGitStatus).done(function (r) {
            if (r.success || /\$ git push/.test(r.output || '')) $('#upd-commit-msg').val('');
        });
    }

    function updInit() {
        var remote = $.trim($('#upd-init-remote').val());
        if (confirm('¿Iniciar el repositorio git del proyecto en ' + <?= json_encode($updDocroot) ?> + '?')) {
            updRun('git_init', {remote: remote}, function () { location.reload(); });
        }
    }

    function updRenderPackages(packages) {
        var html = '';
        $.each(packages, function (i, p) {
            var latest = updOutdated[p.name];
            html += '<tr><td>' + updEsc(p.name) + '</td><td>' + updEsc(p.version) + '</td><td>' +
                (latest ? '<span class="fg-orange text-bold">' + updEsc(latest) + '</span>' : '') +
                '</td><td>' + updEsc(p.description) + '</td><td>' +
                '<button class="button small" title="Actualizar" onclick="updPkg(\'composer_update_pkg\', \'' + updEsc(p.name) + '\')"><span class="mif-cloud-download"></span></button> ' +
                '<button class="button small alert" title="Eliminar" onclick="updPkg(\'composer_remove\', \'' + updEsc(p.name) + '\')"><span class="mif-cross"></span></button>' +
                '</td></tr>';
        });
        $('#upd-packages').html(html);
    }

    var updPackages = [];

    function updComposerInfo() {
        updPost('composer_info').done(function (r) {
            $('#upd-composer-version').text(r.version);
            updPackages = r.packages || [];
            updRenderPackages(updPackages);
            if (r.output) $('#upd-output').text(r.output);
        });
    }

    function updComposerOutdated() {
        $('#upd-output').text('Consultando paquetes desactualizados...');
        updPost('composer_outdated').done(function (r) {
            updOutdated = {};
            $.each(r.packages || [], function (i, p) {
                updOutdated[p.name] = p.latest;
            });
            updRenderPackages(updPackages);
            $('#upd-output').text(r.output || (Object.keys(updOutdated).length + ' paquete(s) con actualización disponible.'));
        });
    }

    function updPkg(action, name) {
        var verb = action === 'composer_remove' ? 'Eliminar' : 'Actualizar';
        updConfirm('¿' + verb + ' ' + name + '?', action, {package: name}, updComposerInfo);
    }

    function updRequire() {
        var pkg = $.trim($('#upd-pkg').val());
        if (!pkg) return;
        updConfirm('¿Instalar ' + pkg + '?', 'composer_require', {package: pkg, version: $.trim($('#upd-ver').val())}, updComposerInfo);
    }

    $(function () {
        if ($('#upd-git').length) {
            updCredLoad();
            $('#upd-cred-user, #upd-cred-pass').on('input', updCredState);
            $('#upd-cred-remember').on('change', updCredSave);
            $('#upd-cred-pass').on('change', updGhDetect);
            updGitStatus();
        }
        if ($('#upd-composer').length) updComposerInfo();
        updMigStatus();
    });
</script>
