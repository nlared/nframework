<?php

/**
 * Estructura de un sitio construido sobre nframework (modo multisitio): qué comparte con el framework, qué es
 * suyo, y los archivos de contexto para agentes de IA (AGENTS.md / CLAUDE.md) que les dicen que no toquen las
 * carpetas del framework.
 *
 * El document root de un sitio solo liga lo que el navegador pide por URL (LINKS); el resto del framework se usa
 * desde el disco: includes/ por el include_path de PHP, sat/ y docs/ por ruta absoluta. Por eso los agentes leen
 * la documentación en la carpeta del framework y no hace falta publicar /docs, /src, /sat... en el sitio.
 *
 * Lo usan nframework/test.php (revisa y crea lo que falte), install.sh (vía test.php) y Admin → Actualizar
 * proyecto (al iniciar el repositorio del sitio). Todo es estático y sin MongoDB.
 *
 * Ejemplo:
 *   $fw = nfSiteLayout::frameworkDir();
 *   foreach (nfSiteLayout::checkAgents('/var/www/sitio', $fw) as $r) { echo $r['file'], ': ', $r['message'], "\n"; }
 *   $creados = nfSiteLayout::installAgents('/var/www/sitio', $fw);   // solo los que no existen
 */
class nfSiteLayout
{
    /**
     * Ligas que necesita el document root de un sitio: ruta en el sitio => ruta en el framework.
     * admin/ (panel), nframework/ (endpoints internos: AJAX, subidas, DataTables, OAuth...), router.php (front
     * controller) y los fondos de las pantallas de cuenta (el sitio puede reemplazarlos por archivos propios).
     */
    public const LINKS = [
        'admin' => 'admin',
        'nframework' => 'nframework',
        'router.php' => 'router.php',
        'img/bg-1.jpg' => 'img/bg-1.jpg',
        'img/bg-2.jpg' => 'img/bg-2.jpg',
    ];

    /** Ligas opcionales, solo en desarrollo (install.sh --docs): documentación ejecutable. */
    public const DEV_LINKS = [
        'docs' => 'docs',
        'css/index.css' => 'css/index.css',
    ];

    /**
     * Archivos y carpetas de la copia del framework: ruta relativa => [necesario, generado, para qué sirve].
     * Necesario: sin él el framework no funciona (o deja de funcionar el panel, el tema o las migraciones).
     * Opcional: solo lo usa una función concreta, el desarrollo o los agentes de IA; puede faltar en producción.
     * Generado: no está en git (lo crean install.sh / composer); el resto viene en el repositorio.
     */
    public const FRAMEWORK_FILES = [
        'router.php' => [true, false, 'front controller (rutas, páginas del CMS, crouter.php del sitio)'],
        'includes/include.php' => [true, false, 'bootstrap de cada página'],
        'includes/functions.php' => [true, false, 'funciones de apoyo'],
        'includes/class.Base.php' => [true, false, 'componentes de formulario y dataset'],
        'includes/class.UIManager.php' => [true, false, 'plantilla HTML'],
        'includes/Browser.php' => [true, false, 'detección del navegador'],
        'includes/i18n/es-MX.php' => [true, false, 'textos en español'],
        'includes/i18n/en-US.php' => [true, false, 'textos en inglés'],
        'includes/config.php' => [true, true, 'configuración por dominio (copia de config.example.php)'],
        'includes/vendor/autoload.php' => [true, true, 'dependencias de composer (cd includes && php composer.phar install)'],
        'nframework/router.php' => [true, false, 'rutas integradas (/account, OAuth, imágenes, nftables...)'],
        'nframework/templates' => [true, false, 'plantillas Twig de las rutas integradas'],
        'nframework/css/nframework.css' => [true, false, 'tema (tokens --nf-*)'],
        'nframework/js/webauthn.js' => [true, false, 'llaves de acceso (nfWebAuthn)'],
        'nframework/js/speech.js' => [true, false, 'texto a voz y dictado (speak(), nfSpeech)'],
        'nframework/upgrade.php' => [true, false, 'migraciones por CLI (las usa Admin → Actualizar)'],
        'admin/common2.php' => [true, false, 'panel de administración'],
        'upgrades' => [true, false, 'migraciones de datos del framework'],
        'VERSION' => [true, false, 'versión del framework (migraciones)'],
        'img/bg-1.jpg' => [true, false, 'fondo de las pantallas de cuenta'],
        'img/bg-2.jpg' => [true, false, 'fondo de las pantallas de cuenta'],
        'img/nlarednf.png' => [true, false, 'logo por omisión'],
        'includes/composer.phar' => [false, true, 'Composer: instalar dependencias y Admin → Actualizar → Composer'],
        'sat' => [false, false, 'CFDI, e.firma, XSD y catálogos del SAT (solo sitios que facturan)'],
        'docs' => [false, false, 'documentación ejecutable (desarrollo; la leen los agentes de IA)'],
        'docs/components.json' => [false, false, 'catálogo de componentes para agentes de IA'],
        'AGENTS.md' => [false, false, 'contexto para agentes de IA (lo importan los AGENTS.md/CLAUDE.md de los sitios)'],
        'llms.txt' => [false, false, 'índice para agentes de IA'],
        'install.sh' => [false, false, 'instalador'],
        'tests' => [false, false, 'pruebas PHPUnit (desarrollo)'],
        'src' => [false, false, 'paquete Laravel (make:databindingajax, make:datatableajax)'],
    ];

    /** Archivos del framework que deben poder leer los agentes de IA (rutas relativas a la carpeta del framework). */
    public const AGENT_SOURCES = ['AGENTS.md', 'docs/components.json', 'llms.txt'];

    /** Marca de los archivos generados (permite reconocerlos y actualizarlos en versiones futuras). */
    public const MARKER = 'nframework:site-agents v1';

    /**
     * Carpeta del framework (la que contiene includes/).
     *
     * @return string
     */
    public static function frameworkDir(): string
    {
        return dirname(__DIR__);
    }

    /**
     * true si el document root es el propio framework (sitio único): no hay ligas ni archivos de sitio que revisar.
     *
     * @param string $docroot
     * @param string $frameworkDir
     * @return bool
     */
    public static function isFrameworkRoot(string $docroot, string $frameworkDir): bool
    {
        $a = realpath($docroot);
        $b = realpath($frameworkDir);
        return $a !== false && $a === $b;
    }

    /**
     * Revisa la copia del framework contra FRAMEWORK_FILES.
     *
     * @param string $frameworkDir
     * @return list<array{path: string, required: bool, generated: bool, purpose: string, status: string}> status:
     *     ok | missing | unreadable.
     */
    public static function checkFramework(string $frameworkDir): array
    {
        $out = [];
        foreach (self::FRAMEWORK_FILES as $path => [$required, $generated, $purpose]) {
            $file = rtrim($frameworkDir, '/') . '/' . $path;
            $status = !file_exists($file) ? 'missing' : (is_readable($file) ? 'ok' : 'unreadable');
            $out[] = ['path' => $path, 'required' => $required, 'generated' => $generated, 'purpose' => $purpose, 'status' => $status];
        }
        return $out;
    }

    /**
     * Estado de cada liga del document root.
     *
     * @param string $docroot
     * @param string $frameworkDir
     * @param bool $dev Incluir también DEV_LINKS (solo informa: faltar no es un error).
     * @return list<array{path: string, target: string, required: bool, status: string, message: string}> status: ok | missing |
     *     other (liga a otra carpeta) | file (archivo real del sitio con ese nombre) | broken (liga rota).
     */
    public static function checkLinks(string $docroot, string $frameworkDir, bool $dev = false): array
    {
        $out = [];
        $links = $dev ? self::LINKS + self::DEV_LINKS : self::LINKS;
        foreach ($links as $path => $target) {
            $link = rtrim($docroot, '/') . '/' . $path;
            $dest = rtrim($frameworkDir, '/') . '/' . $target;
            if (is_link($link)) {
                $real = realpath($link);
                if ($real === false) {
                    $status = 'broken';
                    $message = "/$path es una liga rota (" . readlink($link) . ')';
                } elseif ($real === realpath($dest)) {
                    $status = 'ok';
                    $message = "/$path → $dest";
                } else {
                    $status = 'other';
                    $message = "/$path apunta a $real, no a $dest";
                }
            } elseif (file_exists($link)) {
                // Un archivo propio con ese nombre es válido (p. ej. fondos de login personalizados).
                $status = 'file';
                $message = "/$path es un archivo del sitio (no viene del framework)";
            } else {
                $status = 'missing';
                $message = "Falta /$path: ln -s " . escapeshellarg($dest) . ' ' . escapeshellarg($link);
            }
            $out[] = ['path' => $path, 'target' => $dest, 'required' => isset(self::LINKS[$path]), 'status' => $status, 'message' => $message];
        }
        return $out;
    }

    /**
     * Contenido de AGENTS.md para un sitio: apunta al AGENTS.md del framework y explica qué no debe modificarse.
     *
     * @param string $frameworkDir Ruta absoluta del framework (se escribe tal cual en el archivo).
     * @return string
     */
    public static function agentsMd(string $frameworkDir): string
    {
        $fw = rtrim($frameworkDir, '/');
        $links = implode(', ', array_map(fn($p) => "`$p`", array_keys(self::LINKS + self::DEV_LINKS)));
        $marker = self::MARKER;
        return <<<MD
# AGENTS.md — sitio construido sobre nframework

<!-- {$marker}: generado por nframework/test.php. Edítelo libremente, pero conserve la referencia a
{$fw}/AGENTS.md: nframework/test.php la revisa. -->

Este sitio usa **nframework**. Antes de trabajar lea `{$fw}/AGENTS.md` (anatomía de una página, contrato
AJAX, componentes, seguridad). La referencia de cada componente está en `{$fw}/docs/` (índices legibles por
máquina: `{$fw}/docs/components.json` y `{$fw}/llms.txt`). Léalos desde esa carpeta: no hace falta que
`/docs` exista en este sitio.

## Qué es del sitio y qué es del framework

| En este proyecto | De quién es | ¿Se modifica aquí? |
|---|---|---|
| {$links} | Ligas simbólicas a `{$fw}` | **No** |
| `include.php`, `functions.php`, `class.*.php` que se cargan sin ruta | `{$fw}/includes/` (include_path de PHP) | **No** |
| Todo lo demás: páginas `.php`, `common2.php`, `crouter.php`, `upgrades/`, CSS/JS/imágenes y clases propias | El sitio | Sí |

**No edite, mueva, borre ni renombre nada dentro de esas ligas ni de `{$fw}`**: lo comparten todos los sitios
del servidor y una actualización del framework (Admin → Actualizar framework → Forzar) descarta los cambios
locales. Tampoco agregue las ligas al repositorio del sitio (están en `.gitignore`).

## Si parece que hay que cambiar el framework

1. Primero resuélvalo en el sitio: opciones del componente, una clase propia que extienda la del framework,
   CSS con los tokens `--nf-*`, una ruta en `crouter.php`, una página propia, `\$javas->addjs()`...
2. Solo si es un error del framework o algo genérico que sirve a otros sitios, el cambio va en el repositorio
   del framework (`{$fw}`), siguiendo su AGENTS.md: tests (`./run-tests.sh unit`), ejemplo en `docs/`,
   `UPGRADING.md` si cambia el comportamiento, mensaje Conventional Commits. Dígale al usuario qué archivo del
   framework cambió y por qué: afecta a todos los sitios que usan esa copia.
3. El commit y el push del framework se hacen desde **Admin → Actualizar framework** (Commit / Push, pide las
   credenciales de git si el remoto es HTTPS) o con git en `{$fw}`. El código de este sitio se publica desde
   **Admin → Actualizar proyecto** o con git en esta carpeta.

Nunca corrija un problema propio del sitio parchando el framework.

## Notas del sitio

<!-- Describa aquí lo propio del sitio: qué hace common2.php (sesión, menú, estilos), colecciones y grupos que
usa, rutas de crouter.php, integraciones y comandos. -->

MD;
    }

    /**
     * Contenido de CLAUDE.md para un sitio: Claude Code importa el AGENTS.md del sitio y el del framework.
     *
     * @param string $frameworkDir
     * @return string
     */
    public static function claudeMd(string $frameworkDir): string
    {
        $fw = rtrim($frameworkDir, '/');
        $marker = self::MARKER;
        return <<<MD
# CLAUDE.md

<!-- {$marker}: el contexto vive en AGENTS.md (estándar común a otras herramientas). Claude Code resuelve
estas importaciones; nframework/test.php revisa que la del framework apunte a una carpeta que existe. -->

@AGENTS.md
@{$fw}/AGENTS.md

MD;
    }

    /**
     * Líneas de .gitignore de un sitio: las ligas al framework y archivos generados nunca van al repositorio.
     *
     * @return list<string>
     */
    public static function gitignore(): array
    {
        $lines = array_map(fn($p) => '/' . $p, array_keys(self::LINKS + self::DEV_LINKS));
        return array_merge($lines, ['/.nfupgrade/', '*.log', '/vendor/']);
    }

    /**
     * Rutas de framework que encuentra en un archivo de contexto (`.../AGENTS.md`, con o sin `@`).
     *
     * @param string $text
     * @return list<string> Carpetas referidas (sin /AGENTS.md).
     */
    public static function referencedFrameworks(string $text): array
    {
        preg_match_all('~@?(/[^\s`\'"()<>|]+?)/AGENTS\.md~', $text, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Revisa que los agentes de IA del sitio lleguen al contexto del framework: AGENTS.md y CLAUDE.md del sitio
     * existen y apuntan a la carpeta real del framework, y los archivos del framework se pueden leer.
     *
     * @param string $docroot
     * @param string $frameworkDir
     * @return list<array{file: string, status: string, message: string}> status: ok | missing | noref | stale |
     *     unreadable.
     */
    public static function checkAgents(string $docroot, string $frameworkDir): array
    {
        $out = [];
        $fwReal = realpath($frameworkDir) ?: rtrim($frameworkDir, '/');
        foreach (self::AGENT_SOURCES as $rel) {
            $file = $fwReal . '/' . $rel;
            $readable = is_file($file) && is_readable($file);
            $out[] = ['file' => $file, 'status' => $readable ? 'ok' : 'unreadable',
                'message' => $readable ? 'legible' : 'no existe o no se puede leer'];
        }
        if (self::isFrameworkRoot($docroot, $frameworkDir)) {
            return $out;   // sitio único: el AGENTS.md del framework es el del proyecto
        }
        foreach (['AGENTS.md', 'CLAUDE.md'] as $name) {
            $file = rtrim($docroot, '/') . '/' . $name;
            if (!is_file($file)) {
                $out[] = ['file' => $file, 'status' => 'missing', 'message' => 'no existe'];
                continue;
            }
            $text = (string) @file_get_contents($file);
            $refs = self::referencedFrameworks($text);
            $match = false;
            foreach ($refs as $ref) {
                if (realpath($ref) === $fwReal) {
                    $match = true;
                }
            }
            // CLAUDE.md puede limitarse a importar el AGENTS.md del sitio.
            $viaSite = $name === 'CLAUDE.md' && preg_match('~^@(\./)?AGENTS\.md\s*$~m', $text);
            if ($match || $viaSite) {
                $out[] = ['file' => $file, 'status' => 'ok', 'message' => 'apunta a ' . $fwReal . '/AGENTS.md'];
            } elseif ($refs) {
                $out[] = ['file' => $file, 'status' => 'stale',
                    'message' => 'apunta a ' . implode(', ', $refs) . ', que no es la carpeta del framework (' . $fwReal . ')'];
            } else {
                $out[] = ['file' => $file, 'status' => 'noref',
                    'message' => 'no menciona ' . $fwReal . '/AGENTS.md: agregue la línea "' . ($name === 'CLAUDE.md' ? '@' : 'Lea ') . $fwReal . '/AGENTS.md"'];
            }
        }
        return $out;
    }

    /**
     * Crea AGENTS.md y CLAUDE.md en el document root si no existen (nunca sobrescribe). En sitio único no hace nada.
     *
     * @param string $docroot
     * @param string $frameworkDir
     * @return array{created: list<string>, failed: list<string>}
     */
    public static function installAgents(string $docroot, string $frameworkDir): array
    {
        $res = ['created' => [], 'failed' => []];
        if (self::isFrameworkRoot($docroot, $frameworkDir) || !is_dir($docroot)) {
            return $res;
        }
        $fw = realpath($frameworkDir) ?: $frameworkDir;
        foreach (['AGENTS.md' => self::agentsMd($fw), 'CLAUDE.md' => self::claudeMd($fw)] as $name => $content) {
            $file = rtrim($docroot, '/') . '/' . $name;
            if (file_exists($file)) {
                continue;
            }
            $res[@file_put_contents($file, $content) !== false ? 'created' : 'failed'][] = $file;
        }
        return $res;
    }

    /**
     * Entradas de gitignore() que faltan en el .gitignore del sitio (null si no tiene .gitignore).
     *
     * @param string $docroot
     * @return list<string>|null
     */
    public static function missingGitignore(string $docroot): ?array
    {
        $file = rtrim($docroot, '/') . '/.gitignore';
        if (!is_file($file)) {
            return null;
        }
        $have = array_map('trim', file($file, FILE_IGNORE_NEW_LINES) ?: []);
        $missing = [];
        foreach (self::gitignore() as $line) {
            // /admin también queda cubierto por admin, pero no por admin/: con la barra final git solo excluye
            // carpetas, y una liga simbólica es un archivo para git.
            $bare = trim($line, '/');
            $variants = str_ends_with($line, '/') ? [$line, $bare . '/', $bare] : [$line, $bare];
            if (!array_intersect($variants, $have)) {
                $missing[] = $line;
            }
        }
        return $missing;
    }

    /**
     * Crea el .gitignore del sitio si no existe, o le agrega las entradas que faltan.
     *
     * @param string $docroot
     * @return list<string> Entradas agregadas (vacío si no hubo cambios o no se pudo escribir).
     */
    public static function writeGitignore(string $docroot): array
    {
        if (!is_dir($docroot)) {
            return [];
        }
        $file = rtrim($docroot, '/') . '/.gitignore';
        $missing = self::missingGitignore($docroot) ?? self::gitignore();
        if (!$missing) {
            return [];
        }
        $prefix = is_file($file) && !str_ends_with((string) file_get_contents($file), "\n") ? "\n" : '';
        $block = $prefix . "# nframework: ligas al framework y archivos generados (nfSiteLayout::gitignore())\n" . implode("\n", $missing) . "\n";
        return @file_put_contents($file, $block, FILE_APPEND) !== false ? $missing : [];
    }

    /**
     * Raíz del repositorio git que contiene $dir (busca .git hacia arriba), o null.
     *
     * @param string $dir
     * @return string|null
     */
    public static function gitRoot(string $dir): ?string
    {
        $dir = realpath($dir);
        while ($dir !== false && $dir !== '') {
            if (file_exists($dir . '/.git')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return null;
    }
}
