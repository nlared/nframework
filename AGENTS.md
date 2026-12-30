# AGENTS.md — nframework

Contexto para agentes de IA que trabajan en **nframework** y en **sitios construidos sobre él**
([AGENTS.md](https://agents.md): lo leen Codex, Cursor, Copilot, Gemini y otros; `CLAUDE.md` solo lo importa
para Claude Code). Un proyecto basado en nframework lo incorpora desde sus propios archivos:

```markdown
<!-- CLAUDE.md del sitio (Claude Code resuelve la importación) -->
@/var/www/dev.nlared.local/AGENTS.md

<!-- AGENTS.md del sitio (el estándar no tiene importaciones: indíquelo en texto) -->
Este sitio usa nframework: antes de trabajar lea /var/www/dev.nlared.local/AGENTS.md.
```

Para consultas automáticas hay dos índices legibles por máquina: `docs/components.json` (todas las páginas de
`docs/` y cada componente con su clase, archivo, categoría y página de ejemplo) y `llms.txt` en la raíz. Para más
información sobre la arquitectura y el código está [DeepWiki](https://deepwiki.com/nlared/nframework) (generada a
partir del repositorio; ante una diferencia, mandan el código y `docs/`).

nframework es un framework PHP (sin namespaces, basado en variables globales) para aplicaciones web con
MongoDB, componentes de formulario Metro UI 5, formularios AJAX, DataTables, usuarios con 2FA y llaves de acceso,
panel de administración, API REST, notificaciones push, proveedores de IA, exportaciones Excel/Word/PDF, colas de
trabajo e integración con el SAT (CFDI / e.firma).

**La referencia viva es `docs/`** (abrir `/docs/` en el sitio de desarrollo): cada página muestra el
resultado junto al código. Antes de usar un componente que no aparece aquí, lea su página en `docs/` y la
clase en `includes/`.

## Dos tipos de proyecto

1. **El framework** (este repositorio, `github.com/nlared/nframework`): `includes/`, `nframework/`,
   `admin/`, `docs/`, `sat/`, `router.php`.
2. **Un sitio basado en nframework**: otro repositorio/document root con sus propias páginas `.php`. Usa el
   núcleo a través del `include_path` de PHP (que apunta a `includes/` del framework), así que sus páginas
   hacen `require 'include.php';` sin ruta, y su document root liga `/admin`, `/nframework` y `/router.php`
   al framework (multisitio, ver `docs/install.php`). Suele tener su propio `common2.php` (sesión obligatoria, menú,
   `usecommon`, estilos) que todas sus páginas incluyen, y `crouter.php` para rutas propias.
   **En un sitio no modifique archivos del framework**: el código del sitio va en el sitio; los cambios
   genéricos se hacen en este repositorio.

## Si trabaja en un sitio: no toque las carpetas del framework

En un sitio verá carpetas que **no son del sitio** aunque aparezcan en su document root: son ligas simbólicas
al framework y las comparten todos los sitios del servidor.

| En el sitio | Qué es | ¿Modificar desde el sitio? |
|---|---|---|
| `admin/`, `nframework/`, `router.php`, `img/bg-1.jpg`, `img/bg-2.jpg` | Ligas que necesita todo sitio (`nfSiteLayout::LINKS`) | **No** |
| `docs/`, `css/index.css` | Ligas opcionales de desarrollo (`install.sh --docs`) | **No** |
| `include.php`, `functions.php`, `class.*.php` que cargan sin ruta | `includes/` del framework por el `include_path` | **No** |
| `.nfupgrade/` | Respaldos de las correcciones automáticas de código | No (generado) |
| Páginas, `common2.php`, `crouter.php`, `upgrades/`, CSS/JS/imágenes/clases propias, `AGENTS.md`, `CLAUDE.md` | El sitio | Sí |

El sitio solo liga lo que el navegador pide por URL. `src/`, `stubs/`, `tests/`, `sat/`, `upgrades/` e `includes/`
del framework se usan desde el disco (o no se usan), así que no se ligan; `docs/` tampoco hace falta en producción:
lea la documentación en la carpeta del framework (la ruta está en el `AGENTS.md` del sitio). No agregue ligas nuevas
al sitio para "tener a mano" carpetas del framework.

Antes de cambiar algo que vive en el framework, decida dónde va:

- **En el sitio** (lo normal): comportamiento propio del negocio, textos, menús, estilos (tokens `--nf-*`), rutas
  (`crouter.php`), una clase propia que extienda la del framework, opciones del componente, JS propio con
  `$javas->addjs()`. Si un componente "casi" sirve, busque primero la opción en su página de `docs/` y en su clase.
- **En el framework** (excepción): un error del framework, una falla de seguridad, o algo genérico que otros sitios
  también usarían. Hágalo en el repositorio del framework (la carpeta real de las ligas, no a través de la liga del
  sitio), con las reglas de "Convenciones al modificar el framework" (tests, `docs/`, `UPGRADING.md`, migración si
  toca datos) y avise al usuario qué archivo del framework cambió: en multisitio el cambio llega en ese momento a
  todos los sitios del servidor.
- **Nunca** parche el framework para resolver algo propio de un sitio, ni copie archivos del framework al sitio para
  editarlos.

Publicar: el código del framework se sube desde **Admin → Actualizar framework** (`/admin/update/`: commit de los
archivos elegidos y push, a la rama actual o a otra; con remoto HTTPS pide usuario y token o iniciar sesión en GitHub, `nfGitHub`) o con git en la carpeta del framework. El
código del sitio, desde **Admin → Actualizar proyecto** (`/admin/update/project.php`, mismas capacidades sobre el
repositorio del sitio; si no tiene, lo inicia con su `.gitignore`) o con git en el sitio. Una actualización forzada
del framework descarta los cambios locales sin commit (quedan en `git stash`): un cambio al framework que no se
publicó se pierde en la siguiente actualización.

Cada sitio tiene su `AGENTS.md` y su `CLAUDE.md` que apuntan a este archivo con la ruta real del framework.
`nframework/test.php --host=... --docroot=...` los crea si faltan (plantillas `nfSiteLayout::agentsMd()` /
`claudeMd()`; nunca sobrescribe), revisa que apunten a una carpeta que existe, que los agentes puedan leer
`AGENTS.md`, `docs/components.json` y `llms.txt` del framework, que estén las ligas y que el `.gitignore` del sitio
las excluya.

`nfSiteLayout::FRAMEWORK_FILES` es el catálogo de la copia del framework: qué es **necesario** (sin él no funciona:
`router.php`, `includes/include.php`, `config.php`, `vendor/`, `nframework/router.php`, `admin/`, `upgrades/`...) y qué
es **opcional** (`sat/`, `docs/`, `AGENTS.md`, `llms.txt`, `composer.phar`, `tests/`, `src/`), y para qué sirve cada
uno. `test.php` marca como error un necesario que falte e informa los opcionales ausentes. Si agrega al framework un
archivo del que dependa el arranque, regístrelo ahí (`NfSiteLayoutTest` revisa que el catálogo coincida con el repositorio).

## Comandos

```bash
./install.sh --mode=single --host=www.ejemplo.com   # instalación: el repositorio es el document root
./install.sh --mode=multi --host=www.ejemplo.com --docroot=/var/www/sitio   # framework compartido + ligas en el vhost
cd includes && php composer.phar install --ignore-platform-reqs   # dependencias (viven en includes/, no en la raíz)
./run-tests.sh [unit|feature|coverage]
./includes/vendor/bin/phpunit tests/Unit/FunctionsTest.php
./includes/vendor/bin/pint            # estilo de código
./includes/vendor/bin/phpstan analyse --memory-limit=2G   # análisis estático de includes/ (phpstan.neon.dist)
php nframework/test.php --host=www.ejemplo.com [--docroot=/var/www/sitio]   # instala/repara BD y diagnostica
php nframework/upgrade.php --host=www.ejemplo.com [--docroot=...] [--dry-run] [--code]   # migraciones del sitio
HTTP_HOST=www.ejemplo.com php includes/job_worker.php <cola> 5   # worker de la cola de trabajos
```

- PHP 8.3+ en ejecución; los tests (PHPUnit 13) requieren PHP 8.4+. No necesitan MongoDB.
- El `composer.json` de la raíz es solo el paquete Laravel (`src/`, `stubs/`: comandos
  `make:databindingajax` y `make:datatableajax`); no tiene nada que ver con las dependencias del framework.
- En CLI la variable de entorno `HTTP_HOST` elige el bloque de `includes/config.php`; sin ella se usa `localhost`.

## Anatomía de una página

```php
<?php
// Opcionales, ANTES del require (después no tienen efecto):
// $requiresession = true;          invitado → redirige a / y termina
// $nfshutdowndisable = true;       sin plantilla, sin JSON automático, sin estadísticas (descargas/streams)
// $nfjavaobfuscatedisable = true;  no captura la salida (va junto con la anterior)
require 'include.php';

$nframework->usecommon = true;            // envolver en la plantilla HTML completa (head, Metro UI, JS)
$nframework->metas['title'] = 'Título';
?>
<div class="container">...</div>
```

Variables globales tras `include.php`:

| Variable | Qué es |
|---|---|
| `$m` | `MongoDB\Client`. La base del sitio es **siempre** `$m->{$config['sitedb']}` (nunca un nombre fijo). |
| `$config` | `class_config` (ArrayAccess): `includes/config.php` + documento `{_id:'site'}` de `configs` (gana MongoDB). |
| `$user` | `User` actual; el invitado tiene `username = 'guest'`. |
| `$nframework` | `class_nframework`: CSS/JS (`csss`, `jss` ordenados por clave `'001'`…`'200'`), `metas`, idioma, exportaciones, caché HTTP. |
| `$javas` | Acumula JS para el final de la página. |
| `$ip` | IP real del cliente (respeta `trusted_proxies`). |
| `$result` | Respuesta de una petición AJAX. |

Dentro de funciones/closures (rutas, jobs) declare `global $m, $config, $user, $nframework, $javas, $result;`.

La salida se captura en un buffer; `nfshutdown()` (registrada al final de `include.php`) arma la respuesta:
plantilla si `usecommon`, `json_encode($result)` si es AJAX, empaqueta/ofusca el JS de `$javas` (desactivar
con `$noobfuscate = true`), envía cabeceras de seguridad y guarda estadísticas. Los `<script>` inline se
extraen y se mueven al final.

## Contrato AJAX

`$nframework->isAjax()` es `true` cuando llega `X-Requested-With: XMLHttpRequest`. La misma página sirve
el HTML (GET normal) y responde al AJAX:

```php
if ($nframework->isAjax()) {
    if (!csrfValidate()) {
        $result = ['error' => 'Formulario caducado, recargue la página.'];
    } elseif (($_POST['op'] ?? '') === 'guardar') {
        $result = ['error' => $dataset->save(), 'ids' => ['estado' => 'Guardado']];
    }
    return;   // NO hacer echo/exit: el framework envía json_encode($result)
}
?>
<?= secureform() ?>                      <!-- AJAX a la misma página + token CSRF; secureform($url) = POST normal -->
    <?= $campo ?>
    <button class="button primary secureop" value="guardar">Guardar</button>   <!-- value → $_POST['op'] -->
</form>
```

Claves de `$result` que entiende el navegador (`nAjaxFormDone`): `error` (`false` = aviso de éxito,
string = diálogo de error), `ids` (`['idElemento' => 'html']`), `js` (código a ejecutar).

## Componentes y databinding

Constructor con arreglo de opciones; se imprimen con `echo`/`<?= ?>` (`__toString`). Opciones comunes:
`name`, `caption`, `value`, `required`, `pattern`, `validate`, `prepend`, `dataset` + `field`.

- Texto/números: `inputText`, `inputNumber`, `inputSpinner`, `inputRating`, `inputColor`, `textArea`,
  `inputMCE` (TinyMCE), `inputHidden`, `label`.
- Fechas: `inputDate`, `inputTime`, `inputDateTime` (se guardan como `UTCDateTime`).
- Opciones: `Select` (`'options' => ['valor' => 'Texto']`, o `'ajax' => [db, collection, columns, label, value, pipeline, limit]`
  —arreglo o `SelectAjaxOptions`— para búsqueda en servidor con Tom Select), `SelectIcon`, `inputCheckBox`,
  `inputCheckBoxs`, `inputRadios`.
- Autocompletar texto libre: `inputText` con `'suggest'` = lista fija, `['url' => '?op=x']` (la página responde
  `$result = ['items' => [...]]` en su bloque `isAjax()`) o `['collection', 'columns', 'value', 'label', 'pipeline',
  'distinct', 'fields', 'depends' => ['campo' => '#selector'], 'onselect' => 'js']`. En el navegador
  `input.nfSuggest.setItems()` / evento `nf:suggest-select`. No use `data-autocomplete` de Metro. Ver `docs/autocomplete.php`.
- `inputMCE` solo sube imágenes con `'upload' => true` y un `mediadir` absoluto fuera de `includes/`, `nframework/`,
  `admin/` y `sat/` (`inputMCE::uploadDir()`); sin eso no acepta imágenes pegadas ni arrastradas.
- Archivos: `inputFile`, `inputFiles` (`dir`, `path`, `accept`, `countlimit`, `sizelimit`, `preview`,
  `delete`, `download`, `extension` + `onupload`/`ondelete`, `allowext` para aceptar extensiones
  protegidas como `py`/`sh`; las de PHP solo fuera del document root). La carpeta destino la decide el servidor.
- e.firma/CSD del SAT: `Efirma` (`tipo` `fiel`|`csd`|`any`, `storage` `client`|`server`). En el navegador
  `nfEfirma[id].sign(cadena)`; con llave en servidor solo firma PHP: `Efirma::sign()` / `Efirma::credential()`
  (requiere `efirma_key` en `config.php`). Ver `docs/efirma.php`.
- Firma: `Signature_pad` (`path`; `dataset` + `field` registra la firma; `extension` + `onsave` = evento en el
  servidor; `submit => 'op'` envía el formulario contenedor al guardar). En el navegador lanza
  `signature:beforesave|saved|error|clear`. Ver `docs/signature.php`.
- Domicilio: `inputaddress` (campos + mapa Leaflet; con `inegi-denue-token` en Admin → Sitio → INEGI sugiere
  estado/municipio/colonia/calle/CP desde el DENUE vía `/nframework/denue.php` y `Denue::suggest()`; `'denue' => false` lo apaga).
- Geocercas/rutas: `mapshape` (`shape` `polygon`|`polyline`; guarda GeoJSON `Polygon`/`LineString`; `limit` = otra
  geocerca —Polygon/MultiPolygon/Feature— que la figura no puede rebasar, validado también en `is_valid()`;
  `mapshape::contains($geocerca, $lat, $lng)`; en el navegador `mapshapes[id]`). Ver `docs/mapshape.php`.
- Otros: `mapmarker`, `Dialog`, `BreadCrumbs`, `Sidebar`, `TreeView`, `Icon`,
  `ThemeSwitcher`, `QRReader`, `xspreadsheet`.

**Databinding** — `dataset` representa un documento:

```php
$dataset = new dataset([
    'collection' => $m->{$config['sitedb']}->productos,
    '_id' => $_GET['_id'],   // ObjectId en texto; 'simpleid' => true para _id de texto libre (RFC, folio)
    'nameprefix' => 'data',  // los campos viajan como data[campo]
    // 'historic' => true    // guarda versiones previas en nfversions
]);
$nombre = new inputText(['dataset' => &$dataset, 'field' => 'nombre', 'required' => true]);
$sub    = new inputText(['dataset' => &$dataset, 'field' => 'direccion.calle']);  // notación con punto
$errores = $dataset->save();   // valida y convierte tipos; false = sin errores, string = errores
$dataset->estado = 'ok';       // asignar una propiedad hace updateOne con upsert inmediato
```

Patrón habitual para "nuevo registro": si no hay `_id` válido en la URL, redirigir a `?_id=<new ObjectId>`
antes del `require`. Arreglos dentro del documento: `embededArray` (ver `docs/arraylist.php`).
Transacciones (requieren replica set; Admin → Sistema lo verifica y propone la conversión): `nfTransaction(fn ($sesion) => $dataset->save(), [$dataset])` —texto devuelto o excepción = abort, se reintenta ante conflictos— o `dataset->mongo_session` a mano; `nfMongoTopology()['transactions']`.

**Tablas** — `Table` (DataTables):

```php
$t = new Table(['header' => '<th>A</th><th>B</th>', 'order' => [[1, 'desc']]]);
$t->data[] = [htmlspecialchars($a), htmlspecialchars($b)];   // celdas son HTML: escapar
echo $t;

$t = new Table();
$t->Ajax([   // paginado/búsqueda/orden en MongoDB vía /nframework/datatable.php; la consulta vive en sesión
    'id' => 'tabla1', 'db' => $config['sitedb'], 'collection' => 'productos',
    'header' => '<th>Nombre</th><th></th>', 'columns' => ['nombre', '_id'],
    'pipeline' => [['$match' => ['owner' => $user->_id]]],
    'columnDefs' => ['1' => ['render' => "'<a href=\"editar.php?_id='+data+'\">Editar</a>'"]],
]);
// JS: datatables['tabla1'].clearPipeline(); datatables['tabla1'].draw();
```

`TablefIA` (`docs/tablefia.php`): el usuario pregunta en lenguaje natural y la IA genera el pipeline (proveedor de
Admin → IA o `'provider' => 'id'` / `'id:modelo'`, `'effort'`; sin proveedores, `anthropic_api_key`). Declare `collections` (con `match` obligatorio y `hidden`) y `relations` (únicos `$lookup`
permitidos); el servidor valida el pipeline y guarda cada consulta en `nftablesfia` por `uso` para reutilizarla.
La IA recibe los campos inferidos de una muestra con valores categóricos y rangos (`stats`, activo; apáguelo si
esos valores son sensibles), el significado de `notes`, ejemplos de texto libre solo con `values => true`, y
hasta `fewshot` consultas guardadas como ejemplo. Una consulta se reutiliza mientras no cambien sus colecciones
(`TablefIA::queryHash()`), aunque cambien otras del componente.

`nfPrompt` (`docs/prompt.php`): prompt escrito o dictado para la IA. Con `'tables' => ['clientes' => ['read', 'create']]`
consulta las nftables y propone cambios; nada se escribe hasta que el usuario confirma (`nfPrompt::apply()`). Por omisión
`groups` = `admins`, `nftables`. Para leer o escribir registros de una nftable desde código use `nfTableStore::open()`
(valida con `nfTableSchema::record()`; no revisa permisos).

**JavaScript desde PHP**: `$javas->addjs($codigo, 'general'|'ready'|'resize'|'scroll')`. Pase datos con
`json_encode()`, nunca interpolando strings. `notify($titulo, $texto)` y `speak($texto, $opciones)` son atajos.
Texto a voz del navegador: `speak()` acepta `lang`, `voice`, `rate`, `pitch`, `volume` e `interrupt` (en AJAX,
`'js' => nfSpeakJs($texto, $opciones)`); en el navegador `speak(texto, opciones, callback)`, `nfSpeech.cancel()`/`voices()`
y botones `data-nf-speak="texto"` o `data-nf-speak-target="#id"`. Dictado: botón `data-nf-dictate="#campo"` o
`nfSpeech.listen({onresult, onend})`. Ver `docs/speech.php`.
En el navegador están jQuery, Metro UI 5 (`Metro.*`), SweetAlert2 (`Swal.fire`) y `toast()`.
El filtro de los `Select` de Metro y cualquier input con `data-nf-noautofill` se marcan sin autocompletado del
navegador ni de gestores de contraseñas (`nfNoAutofill()` en `class.Javas.php`).

## Usuarios y permisos

```php
$user->requireAuth();                   // sin sesión → guarda URL y va a /account/login
requireGroup('admins', 'capturistas');  // basta uno; AJAX → 403, si no redirige a /
$user->isLoggedIn(); $user->in('developers'); $user->can('reportes');   // permissions.reportes
$user->telefono = '...';                // se guarda de inmediato; unset($user->campo) hace $unset
User::create([...]); User::authenticate($usuario, $clave);
new User(['_id' => $id]); new User(['username' => $correo]);
```

Colecciones: `users`, `usersgroups` (`{name, users: [ObjectId]}`), `sessions` (handler de sesión en MongoDB).
Grupos con significado especial: `admins` (panel `/admin/`, nftables), `developers` (activa `$developermode`:
tabla de errores en pantalla en lugar de solo `errorlog`).

## Rutas

Orden: archivo `.php` existente → rutas integradas (`nframework/router.php`: `/account/*`, OAuth,
`/images/*`, `/sitemap.xml`, `/robots.txt`, `/sw.js`, `/nftables/*`…) → páginas de Admin → Páginas (paths que
empiezan con `_` son fragmentos: `_header`, `_footer`, `_home`, `_404`) → `crouter.php` del sitio → `_404`.

```php
// crouter.php (raíz del sitio). Parámetros Mezon: [i:] entero, [s:] texto sin '/', [a:], [date:], [fp:], [il:]
$router->addRoute('/api/notas/[s:id]', function (string $route, array $p) {
    global $m, $config, $user;
    $user->requireAuth();
    if (!isValidObjectId($p['id'])) { http_response_code(400); return; }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($m->{$config['sitedb']}->notas->findOne(['_id' => toMongoId($p['id']), 'owner' => $user->_id]));
}, 'GET');   // o ['GET', 'POST']
```

**API REST** (`docs/api.php`): para JSON use `nfApi` en el `crouter.php`, no `addRoute` a mano. Rutas versionadas
`/api/v1/...`, solo token `Authorization: Bearer` (`nfApiToken`, el usuario lo crea en `/account/apitokens`; no usa la
cookie, así que no hay CSRF y la sesión se descarta), `scope` por ruta, `ratelimit`, respuestas `{data, meta}` /
`{error: {code, message, details}}`, y ObjectId/fechas convertidos (`nfApi::normalize()`):

```php
$api = new nfApi('v1');
$api->get('/notas/[s:id]', function (array $p) {
    global $m, $config, $user;                                   // $user = dueño del token
    if (!isValidObjectId($p['id'])) { throw new nfApiException(400, 'invalid_id', 'Id inválido.'); }
    return $m->{$config['sitedb']}->notas->findOne(['_id' => toMongoId($p['id']), 'owner' => toMongoId($user->_id)])
        ?? throw new nfApiException(404, 'not_found', 'No existe.');
}, ['scope' => 'notas:read']);   // también 'auth' => false (pública) y 'ratelimit' => [n, s]
// nfApi::input() (JSON → arreglo; fuerce tipos), nfApi::pagination() + nfApi::paginated(), new nfApiResult($d, 201), null = 204
```

API de las nftables: `nfTableApi::register($api, ['clientes' => ['read', 'create'], 'pedidos' => ['actions' => [...],
'match' => [...]]])` crea las rutas `/api/v1/nftables/...` (scopes `nftables:read`/`nftables:write`; opción `groups`).

Dentro de un handler de `nfApi` no use `requireAuth()`/`requireGroup()` (redirigen): `nfApi::requireGroup()` o
`nfApiException`.

Dentro de rutas está además `$twig` (plantillas de `nframework/templates`). **Se define en
`nframework/router.php`**: no existe en páginas `.php` servidas directamente ni en `job_worker.php`.

## Seguridad — reglas obligatorias

- Todo POST/PUT/PATCH/DELETE con `Origin`/`Referer` de otro dominio recibe 403 automáticamente
  (excepciones: `csrf_trusted_origins`, `csrf_exempt_paths`). Aun así, los formularios usan `secureform()`
  y el handler llama `csrfValidate()`.
- **Inyección NoSQL**: PHP convierte `?x[$ne]=1` en arreglo. Fuerce tipos de todo `$_GET`/`$_POST`
  (`is_string(...) ? ... : ''`, `(int)`), valide ids con `isValidObjectId()` y convierta con
  `toMongoId()`/`toMongoIds()`. Para filtros complejos del cliente: `nfSanitizeMongoQuery()`. Escape regex
  con `preg_quote()`.
- Escape la salida: `htmlspecialchars()` en HTML, `urlencode()` en URLs, `json_encode()` en JS. Las celdas
  de `Table` y el contenido de `Dialog` son HTML crudo.
- Redirecciones con datos del usuario: `header('Location: ' . nfSafeRedirect($url));`.
- Rate limit: `nflogAttempt('clave:' . $ip, 5, 900)` / `nflogReset(...)`.
- Contraseñas: `nfPasswordHash()` / `nfPasswordVerify()` (acepta hashes sha512 antiguos). Mínimo `NF_PASSWORD_MIN_LENGTH`.
- Rutas de archivo desde la petición: `basename()` y un directorio fijo. Use `$nframework->downloadfrom()`
  o `serveFile()` para entregar archivos.
- URLs absolutas del sitio (correos, sitemap): `nfSiteHost()` / `$config['url']`, nunca `$_SERVER['HTTP_HOST']`.
- No forzar `$developermode = true` en producción.
- Código, configuración, logs y ocultos no se sirven: `nfIsBlockedPath()` da 404 a lo que llega a PHP, pero nginx
  entrega los archivos existentes directamente, así que el `server` necesita el bloque de `docs/security.php`
  ("Servidor web"); `nframework/test.php` lo comprueba pidiendo esas rutas al propio sitio.

## Otros servicios del framework

- **Correo**: `nfMailer()` devuelve un PHPMailer configurado con `$config['smtp']` (host, port, auth, username,
  password, secure `ssl`|`tls`, fromemail, fromname); disponible en páginas, rutas y jobs.
- **Caché local**: `nfCacheRemember($clave, $ttl, fn() => ...)`, `nfCacheForget($clave|null)`, `nfCacheTtl()`.
  Config, reglas, páginas y menús ya se cachean; un POST de un admin a `/admin/` vacía todo.
- **Caché HTTP**: `$nframework->serveFile($ruta, $mime, $maxAge)`, `serveContent($str, $mime)`, o
  `etag` + `lastmodified` + `testcache()`.
- **Imágenes generadas**: `/images/resize/`, `/images/pngto{avif|webp}/`, `/images/frompdf/` (carpetas registradas en
  `$_SESSION['imagesresize']` / `['frompdf']`). `nfImageFormat()` devuelve `avif` o `webp` según lo que aceptó el navegador
  (`$_SESSION['nf']['browser']['avif']`, detectado por `Accept`); `$user->gravatar($ancho, $alto)` ya lo usa, con fotos
  `{_id}.png` en `$config['users_pictures']` y silueta por omisión. Ver `docs/images.php`.
- **Exportaciones**: `$nframework->excelOut($spreadsheet, 'nombre')`, `excelOutPdf()`, `wordOut()`,
  `wordOutPdf()`, `wordTemplateOutPdf($templateProcessor, 'nombre')`.
- **Colas**: clase `class.<Nombre>.php` en el `include_path` que extiende `Job` (`$queue`, `$maxAttempts`,
  `$delay`, `$priority` —mayor se toma antes—, `handle()`); `MiJob::dispatch($payload)`. Una excepción en
  `handle()` reintenta. Colección `jobs`; Admin → Workers muestra colas, workers y fallidos.
- **Procesos largos**: `bgprocess(['id', 'cmd', 'logfile'])` → `start()`, `isRunning()`, `status()`, `stop()`, `renderDashboard()`
  (estado y log en vivo por SSE; iniciar/detener por POST con CSRF en `/nframework/kernel.php`).
- **Tiempo real**: `nfSSE::stream(fn (nfSSE $sse) => $datos, ['interval' => 1, 'maxtime' => 30]); exit;` atiende un
  `EventSource` (evento `update` solo si cambian los datos; `false` termina con `end`). Cierra la sesión antes de
  transmitir y ocupa un proceso de PHP-FPM mientras dura. `JobDashboard::render('?stream=jobs')`. Ver `docs/sse.php`.
- **Notificaciones push (PWA)**: `nfPush::send($usuarios, ['title', 'body', 'url', 'tag', 'count'])` o `nfPush::queue()`
  (cola `default`, `nfPushJob`) a todos los dispositivos suscritos del usuario (colección `endpoints`). El usuario las
  activa con `nfPush::button()` (menú del usuario, `/account/notifications`); llaves VAPID automáticas. En iOS solo con
  el sitio agregado a la pantalla de inicio. Admin → Notificaciones (`/admin/push/`) envía por usuario, grupo,
  dispositivo o con un filtro de IA (`TablefIA` sobre `users`). Ver `docs/push.php`.
- **Llaves de acceso (passkeys/WebAuthn)**: `nfWebAuthn` (Admin → Sitio, `$config['webauthn']`; `/account/security`, POST
  `/account/webauthn`, colección `webauthn`). Una llave cuenta como 2FA: para saber si un usuario tiene segundo factor use
  `nfWebAuthn::hasPasskeys($user->info)` además de `twofa_secret`, y en un login propio llame `nfTwofaChallenge()`.
  Quedan ligadas al dominio de `$config['url']`. Ver `docs/passkeys.php`.
- **Inicio de sesión obligatorio**: `$config['login_methods']` (Admin → Sitio) o `users.login_methods` (Admin → Usuarios, sustituye
  al del sitio) exigen `password`, `passkey`, `google`, `facebook` o `microsoft`; `include.php` lo revisa en cada petición. Un login
  propio llama `User::loginMethodAdd((string) $id, 'password')` junto con `$_SESSION['user']` (`User::authenticate()` ya lo
  hace); si no, esas sesiones se cierran cuando haya una regla. Ver `docs/user.php`.
- **IA**: `nfAI::json($selector, $sistema, $mensaje, $jsonSchema, $opciones)` → `['data', 'usage', 'model']` y
  `nfAI::text($selector, $sistema, $mensaje, $opciones)` → `['text', 'usage', 'model']` con los proveedores de Admin → IA
  (Anthropic por SDK; OpenAI, Gemini y compatibles —Ollama, LM Studio, vLLM, OpenRouter...— por HTTP). Selector: `''`
  (predeterminado), `'id'`, `'id:modelo'` o `'modelo'` —solo modelos configurados en el proveedor— o el arreglo de
  `nfAI::provider()`. Opciones: `effort` (`none`, `minimal`, `low`…`max`; en Anthropic/OpenAI se ajusta a lo que admiten, en compatibles se envía tal cual), `files` (imágenes
  JPEG/PNG/GIF/WebP o PDF: ruta fija, data URI o `['data' => bytes, 'name']`), `max_tokens`, `timeout`.
  Las llaves se guardan cifradas con `ai_key` de `config.php` o como `env:VAR`. Ver `docs/ai.php` (ejemplos: ticket
  por foto vía AJAX, factura PDF, modelo barato y escalado, resumen en un `Job`, modelo local con visión).

  ```php
  $r = nfAI::json('anthropic:claude-haiku-5-5', 'Extrae los datos del ticket.', 'Lee la imagen.', $schema,
      ['files' => [$dir . basename($archivo)], 'effort' => 'low']);          // $r['data'], $r['usage'], $r['model']
  $t = nfAI::text('', 'Responde en dos líneas.', 'Resume: ' . $nota);       // $t['text']
  ```

  Reglas: valide `data` (el modelo puede equivocarse aunque cumpla el esquema) y escape `text` al mostrarlo; atrape
  `RuntimeException` (su mensaje es apto para el usuario); rutas de adjuntos solo de una carpeta fija (`basename()`);
  limite llamadas por usuario con `nflogAttempt()`; llamadas largas o en lote, en una cola (`Job`); no escriba
  nombres de modelo que el administrador no configuró (use `'id:modelo'` o un proveedor dedicado a la tarea).
- **Menús y páginas del CMS**: `nfMetroMenu('_nav')`, `nfPage('_header')`, `renderEmbeddedFunctions($html)`.
- **Tema**: `include.php` carga `/nframework/css/nframework.css` (`csss['090']`, antes del CSS del sitio) que redefine
  las variables de Metro 5 con tokens `--nf-*` (`--nf-accent`, `--nf-surface`, `--nf-line`, `--nf-radius*`, `--nf-shadow*`;
  oscuro en `.dark-side`). Use esos tokens en CSS nuevo; el sitio los personaliza en su CSS. `'modern_css' => false` lo desactiva.
- **i18n**: `$nframework->lang` (`es-MX`/`en-US`), `$nframework->language[...]` (textos en `includes/i18n/<lang>.php`).
- **Tablas administrables**: Admin → nftables define colecciones editables en `/nftables/<colección>/` (lista con
  filtros, alta, edición, importación). Cada campo de `nffields` usa una clase del framework con sus propiedades,
  `Select` con lista fija o con colección (Select AJAX), `inputText` con autocompletar y `embededArray` con subcampos.
  `nfTableSchema` es lo único que interpreta `nffields` (validar, construir controles, columnas, filtros, `toPhp()`):
  cambie ahí, no en `nframework/nftable.php`/`nfdialog.php`. Archivos y firmas requieren `nftables_files` en
  `config.php`. Ver `docs/nftables.php`.
- **Utilidades**: `mongoToArray()`, `mongoDateToReadable()`, `readableToMongoDate()`, `getNestedValue()`,
  `assignArrayByPath()`, `clean_filename()`, `formatSize()`, `delTree()` (ver `includes/functions.php` y `docs/functions.php`).
- **Autoload**: `new Foo` carga `class.Foo.php` de `includes/` o de cualquier directorio del `include_path`.

## Configuración

`includes/config.php` (no versionado; copia de `config.example.php`, documentado línea por línea) elige un
bloque por `HTTP_HOST`; hosts desconocidos → 400. Obligatorias: `mongo_connection_string`, `sitedb`,
`cookie_domain`, `url`. Lo editable por el administrador vive en `configs/{_id:'site'}` (Admin → Sitio /
Seguridad / SAT). `trusted_proxies` y `allowed_redirect_hosts` se **suman** entre archivo y BD.

## Estructura del framework

```
router.php              front controller (incluye nframework/router.php y crouter.php)
includes/include.php    bootstrap: proxies/IP, config, MongoDB, listas negras, CSRF por origen, estadísticas,
                        errores, autoload, sesión, idioma, $user, $javas, nfshutdown(), secureform/csrf*
includes/functions.php  helpers (caché, seguridad, Mongo, redirecciones, archivos)
includes/class.Base.php componentes de formulario, dataset, datasetpdo, Icon, TreeView
includes/class.*.php    User, Table, Dialog, Javas, Job, bgprocess, embededArray, XMLS, Sidebar, UIManager…
                        nfSiteLayout (ligas, AGENTS.md/CLAUDE.md y .gitignore de un sitio), nfGit (git de Admin),
                        nfGitHub (inicio de sesión)
nframework/             endpoints internos: router, uploadfile, datatable, select_ajax, nfdialog/nftable,
                        OAuth (google/, facebook/, microsoft/), templates/ (Twig: basic, panda), test.php
admin/                  panel (cada sección en su carpeta; usa admin/common2.php); admin/update/: Actualizar
                        framework (index.php) y proyecto (project.php), con includes/class.nfGit.php
docs/                   documentación ejecutable; catálogo en docs/components.json (de ahí sale $docsMenu)
sat/                    CFDI, e.firma, XSD (XMLS), catálogos
tests/                  PHPUnit: bootstrap.php simula $config y $m = null
```

## Convenciones al modificar el framework

- Comentarios, textos de UI y documentación en **español**; mensajes de commit en inglés con formato
  Conventional Commits y scope: `feat(admin): ...`, `fix(base): ...`, `refactor(router): ...`.
- `includes/` usa 4 espacios; `docs/` y varias páginas usan tabuladores. Respete el del archivo.
- Mantenga el estilo global (sin namespaces, `global` en funciones); no introduzca contenedores DI ni
  frameworks nuevos.
- Documente con docblocks lo que el código no dice (patrón de `class.TablefIA.php`): descripción y ejemplo de
  uso en cada clase, `@global Tipo $var` por cada `global`, `@param` tipado (formas como
  `array{campo: string}`) y `@return`. No agregue tipos nativos a firmas existentes: rompería subclases y
  llamadas de los sitios. `tests/Unit/DocblocksTest.php` lo verifica en `includes/`.
- Al cambiar o añadir un componente, actualice/añada su ejemplo en `docs/`, regístrelo en
  `docs/components.json` (la página en `sections`, la clase en `components`; `DocsCatalogTest` lo verifica) y
  agregue tests en `tests/Unit` cuando no dependan de MongoDB.
- PHPStan (nivel 3, solo `includes/`) debe terminar sin errores. Los ya existentes están en `phpstan-baseline.neon`:
  corrija el error en lugar de agregarlo al baseline; al corregir uno, regenérelo con `--generate-baseline`.
- Los tests son la señal para verificar un cambio: ejecute `./run-tests.sh unit` antes de darlo por terminado y
  corrija lo que falle. Para lógica que toca MongoDB, separe la parte pura en un método estático y pruébela
  (`TablefIA::summarizeSample()`, `fewShotExamples()`), o use las colecciones falsas de
  `tests/Unit/CoreFixesTest.php` (`FakeMongo`, `FakeCollection`) para revisar qué se envía a la base. Una sola clase
  de prueba por archivo, con su mismo nombre: PHPUnit ignora las demás (`TestSuiteTest` lo verifica).
- GitHub Actions (`.github/workflows/tests.yml`) corre los tests y PHPStan en PHP 8.4 y 8.5 con cada push o PR a `master`.
- Índices van en `nframework/test.php` (instalador idempotente). Cambios a datos que ya existen en los sitios
  (convertir campos, renombrar, rellenar) van en una migración `upgrades/AAAAMMDD_nombre.php` (`nfUpgrader`,
  `docs/upgrades.php`): se aplica una vez por sitio, al actualizar desde Admin o con `php nframework/upgrade.php
  --host=...`. Si el cambio obliga a tocar el código de los sitios, agregue a la migración una regla `code`
  (con `replace` solo si la corrección es mecánica y segura). Al publicar, suba `VERSION` y etiquete igual.
- Un cambio que altere el comportamiento visible para los sitios (aunque corrija un error) se anota en
  `UPGRADING.md`: qué cambió, a quién afecta y cómo buscarlo en el código del sitio.
- Ignorados por git: `includes/vendor/`, `includes/config.php`, `composer.lock`, `*.log`, `.github/`, `.vscode/`, `.idea/`.
- No suba ni muestre `includes/config.php` (credenciales).
