# Actualización de sitios basados en nframework

Cambios del framework que pueden notar los sitios que lo usan. Cada entrada dice qué cambió, a quién afecta
y qué revisar. Las más recientes van primero; cada versión (archivo `VERSION`, etiqueta de git) agrupa sus
entradas.

## Cómo actualizar un sitio

1. Actualice el código del framework: Admin → Actualizar framework → **Pull**. Si Pull no puede (rama sin upstream o
   historial distinto), use **Forzar actualización**.
2. Las **migraciones de base de datos** (`upgrades/*.php`) se aplican solas al terminar el paso 1. También se
   pueden aplicar en Admin → Actualizar → Migraciones, o con
   `php nframework/upgrade.php --host=<dominio> [--docroot=<dir>]`. Mientras falte alguna, todo Admin lo avisa.
   En multisitio cada sitio tiene su base: aplíquelas en cada uno (o con la terminal, un `--host` por sitio).
3. **Código del sitio:** use Migraciones → «Revisar código del sitio» (o `--code`) para ver qué páginas usan
   algo que cambió. Las correcciones marcadas como automáticas se aplican con un botón (o `--apply-code`) y
   respaldo en `.nfupgrade/<fecha>/`; las demás se revisan con las notas de abajo.
4. Si cambiaron dependencias: Composer → Install.

Ver `docs/upgrades.php`.

# Sin publicar

## 2027-01-01 — Limpiar un campo lo elimina del documento

- `dataset->save()` guarda solo los campos del formulario y **elimina** (`$unset`) los que quedan vacíos. Antes, si ningún
  campo usaba notación de punto, quedaban como `''`, `null` o `[]` y se reescribía el documento completo. Los cambios que
  la página haga en `$dataset->info` antes de `save()` se siguen guardando en los formularios sin notación de punto.
- Excepciones: una casilla sin marcar siempre guarda su valor falso (con notación de punto antes se eliminaba) y un
  control con `default` guarda `''` o `[]`.
- **Revise en el sitio**: consultas `'campo' => ''` o `'campo' => []` (use `['$in' => [null, '']]`), y lecturas
  `$doc['campo']` sin `?? ''` de campos opcionales. Los valores vacíos ya guardados no se migran: se eliminan al volver a
  guardar cada registro.
- `inputaddress`: guarda solo los subcampos con valor; lea `$doc['domicilio']['internal_number'] ?? ''`. `defaults` ya no
  rellena los campos vacíos de una dirección guardada. **Seguridad**: los campos `frozen` se podían cambiar
  manipulando la petición; ahora se conserva lo guardado o el predeterminado.
- `inputaddress` y `mapmarker` sin ubicación ya no envían `startpoint`: quedan sin coordenadas hasta que el usuario mueva el
  marcador. `mapmarker` vacío elimina el campo (GeoJSON guardaba `[0, 0]`), valida `required` y rechaza coordenadas no
  numéricas. Las ubicaciones iguales a `startpoint` o `[0, 0]` guardadas antes pueden no ser reales. Si quiere un punto
  inicial que sí se guarde, use `default` en `mapmarker` o `defaults` (`lat`, `lng`) en `inputaddress`.
- `label`, `inputFile` e `inputFiles` ligados a un `dataset` o `datasetpdo` ya no borran el valor guardado al hacer `save()`.
  Un control propio que no envíe valor debe redefinir `submitsValue()`.
- `embededArray`: los subcampos vacíos se quitan del elemento, y ya se puede quitar toda la selección de `inputRadios`,
  `inputCheckBoxs` y `Select` múltiple (sin `ajax`). Un elemento nuevo con todo vacío se rechaza. En la plantilla Twig los
  subcampos vacíos no existen (se imprimen en blanco).

## 2026-12-31 — Importación de CFDI: error si no se puede guardar el XML

- `processExtractedFile()` (`sat/importlib.php`) registraba el CFDI en `sat_comprobantes` aunque no se pudiera escribir
  `comprobantes/xmls/<RFC>/<UUID>.xml` (permisos, disco lleno). Ahora lanza `RuntimeException` antes de registrarlo.
- Afecta a los sitios que importan CFDI con `sat/importfile.php` o `satImportFile()`: en un ZIP el archivo aparece en
  `errors` y sigue con los demás; con un XML suelto `satImportFile()` lanza la excepción. Busque `satImportFile(` y
  `processExtractedFile(` en el código del sitio y revise que la atrape.
- Si aparece el error, dé permiso de escritura en `comprobantes/xmls/` al usuario que importa (PHP-FPM o el worker) y
  vuelva a importar. Los CFDI registrados antes sin su XML no se corrigen solos: importarlos otra vez guarda el archivo
  sin duplicar el registro.

# 2026.15

## 2026-12-30 — Actualizar: botón Push junto a Pull

- Admin → Actualizar framework / proyecto muestra «Push» también arriba, junto a «Pull»; usa la rama escrita en la
  sección «Push». No hay que cambiar código.

# 2026.14

## 2026-12-30 — Inicio de sesión obligatorio por sitio y por usuario

- Admin → Sitio y Admin → Usuarios pueden exigir con qué se entra: contraseña, llave de acceso, Google, Facebook o
  Microsoft (`docs/user.php`). Sin configurarlo todo sigue igual.
- **Al configurarlo**, las sesiones abiertas antes de actualizar no tienen anotado con qué entraron y deben iniciar otra vez.
- **Sitios con inicio de sesión propio**: si asigna `$_SESSION['user']` sin usar `User::authenticate()`, llame también
  `User::loginMethodAdd((string) $id, 'password')`; de lo contrario esos usuarios no pasarán cuando haya una regla. Busque
  `$_SESSION['user'] =` en el código del sitio (`sat/validate.php`, la entrada con e.firma, tampoco cuenta como método).
- Con una regla en uso, Google/Facebook/Microsoft ya no crean cuentas si el registro está cerrado o el sitio no los admite.
- Plantillas `login.html` propias: `oauths`, `password` y `signup` indican qué mostrar.

# 2026.13

## 2026-12-30 — Actualizar: push a otra rama e inicio de sesión en GitHub

- Admin → Actualizar framework / proyecto: rama opcional para Push y «Commit y Push», enlace para crear el token de
  GitHub con sus permisos y «Iniciar sesión con GitHub» (`docs/upgrades.php`). No hay que cambiar código.
- Corregido: «Commit» y «Commit y Push» no hacían nada (la lista de archivos se perdía en la página).
- Con usuario y token capturados, un `origin` SSH de github.com se usa por HTTPS en esa operación; el remoto no cambia.

## 2026-12-30 — nfPrompt y TablefIA: consultas de modelos pequeños

- Se aceptan consultas de la IA con comillas simples o claves sin comillas; se validan con las mismas reglas.
- La IA recibe un ejemplo de totales por registro relacionado con las tablas del sitio, y el rechazo de un `$lookup`
  dice qué relaciones existen y en qué orden va.

# 2026.12

## 2026-12-29 — nfPrompt: la propuesta dice qué registro cambia

- Para modificar o borrar, la IA debe consultar el registro en ese mismo mensaje. Antes podía usar un `_id` de la
  conversación previa y proponer el cambio sobre otro registro, sin que la confirmación dijera cuál era.
- La confirmación muestra el registro («Cliente «Beto Ruiz · Guadalajara»»). No hay que cambiar código.

# 2026.11

## 2026-12-29 — nftables: las opciones de los campos no se aplicaban

- Al leer la tabla de MongoDB se perdían las `options` de cada campo (mínimo, máximo, `validate`, `pattern`, `readonly`,
  valor por omisión...). Afecta a `/nftables/`, al editor de Admin → nftables, a `nfPrompt` y a `nfTableApi`: aceptaban
  valores fuera de rango o con formato inválido, y escribían en campos de solo lectura. Ahora se aplican.
- Un registro ya guardado que no cumpla las opciones pedirá corregirse al editarlo. Si guardó una tabla desde el editor
  con la versión anterior, revise sus opciones: pudieron quedar vacías.

# 2026.10

## 2026-12-29 — Prompt con IA, dictado y API de nftables

- Nuevos `nfPrompt` (`docs/prompt.php`), `nfTableApi` y `nfTableStore` (`docs/api.php`), y botones `data-nf-dictate`
  (`docs/speech.php`). Nada se activa solo: el sitio elige qué tablas publica y con qué acciones. No hay que cambiar código.

## 2026-12-28 — Texto a voz: opciones, cola y botones

- `speak()` se movió del JS de `$javas` a `/nframework/js/speech.js` (clave `'100speech'` de `$nframework->jss`) y acepta
  idioma, voz, velocidad, tono, volumen e `interrupt`. `speak(texto)` y `speak(texto, callback)` funcionan igual, en
  `es-MX` por omisión. Ver `docs/speech.php`.
- Afecta a sitios que reemplazan todo `$nframework->jss`: conserven esa clave si usan `speak()`. Búsquelo con
  `grep -rnE "jss *= *\[|speak\(" --include=*.php .`
- Cambia el callback: si el navegador no admite voz ahora se llama con un error (`not-supported`); antes no se llamaba.
  Si el navegador bloquea el audio hasta que el usuario interactúe, el texto se lee en el primer clic o tecla en vez de
  perderse, y el callback espera hasta entonces.

# 2026.9

## 2026-12-23 — «Formulario caducado» con el navegador en es-MX, y errores en el login

- **Corrige:** si el navegador enviaba solo `es-MX` (o `es-ES`, `en-US`) en `Accept-Language`, la llave CSRF de la
  sesión cambiaba en cada petición y todos los formularios respondían «Formulario caducado»; además el sitio salía en
  inglés. No hay que cambiar código. La elección de idioma está ahora en `nfBrowserLanguage()`.
- `/account/login` muestra el motivo cuando no se puede entrar (datos incorrectos, cuenta sin activar, demasiados
  intentos). Si el sitio tiene su propia copia de `login.html`, agregue el bloque `{% if msgError %}`.

## 2026-12-23 — Llaves de acceso (passkeys, WebAuthn)

- **Dependencia nueva** `web-auth/webauthn-lib`: después de actualizar ejecute Composer → **Update**, o
  `cd includes && php composer.phar update web-auth/webauthn-lib --with-dependencies --ignore-platform-reqs`
  (Install no basta si ya existe un `composer.lock` anterior).
- Apagadas por omisión. Se activan en Admin → Sitio («Permitir llaves de acceso», `$config['webauthn']`) y requieren
  HTTPS y la URL pública del sitio, a cuyo dominio quedan ligadas. Con la opción apagada nada cambia al entrar.
- Al activarlas, `/account/login` ofrece entrar con llave y `/account/security` permite administrarlas. Un usuario con
  alguna llave tiene 2FA: con contraseña u OAuth se le pide la llave (o su código) en `/account/twofa`. También cumple
  el 2FA obligatorio.
- La llave de recuperación y Admin → Usuarios → «Restablecer 2FA» ahora borran también las llaves de acceso (y
  «Restablecer 2FA», la llave de recuperación).
- Afecta a sitios que consultan `twofa_secret` para saber si hay 2FA: agregue `nfWebAuthn::hasPasskeys($user->info)`.
  Búsquelo con `grep -rn "twofa_secret" --include=*.php .` Los que copiaron `login.html`, `twofa.html`, `twofasetup.html` o
  `security.html` deben incorporar los bloques nuevos.
- Índice nuevo en la colección `webauthn`: lo crea `nframework/test.php` (Admin → Sistema avisa si falta).

## 2026-12-23 — e.firma: diálogo de contraseña con los datos del certificado

- Al firmar en el navegador (`nfEfirma[id].sign()`), el diálogo dice «Firmar con su CSD/e.firma», muestra el RFC,
  el número de certificado y la vigencia, y tiene los botones «Firmar» y «Cancelar». Si la contraseña es incorrecta
  el diálogo sigue abierto con «Contraseña incorrecta» en lugar de rechazar la firma con ese error. Afecta a sitios
  que atrapaban el rechazo `'Contraseña incorrecta.'` para volver a pedirla: ya no llega (busque
  `Contraseña incorrecta` en su JS). No hay que cambiar código.

# 2026.8

## 2026-12-20 — IA: el esfuerzo vuelve a enviarse tal cual a los servidores compatibles

- **Corrige 2026.7:** con un proveedor compatible con OpenAI (Ollama, LM Studio, vLLM, OpenRouter...) el `effort` de
  la llamada se ignoraba, y `'none'` (apaga el razonamiento de qwen3 en Ollama) lanzaba «Esfuerzo de razonamiento
  desconocido», así que esas llamadas fallaban. Ahora en compatibles se envía tal cual en `reasoning_effort`, como
  antes de 2026.7. `none` y `minimal` son niveles conocidos: en Anthropic y OpenAI se convierten en el menor que
  admiten (`low`). Afecta a sitios con `'effort' => 'none'` u otro valor propio; no hay que cambiar su código.

# 2026.7

## 2026-12-20 — IA: modelo por llamada, esfuerzo de razonamiento, imágenes/PDF y texto libre

- `nfAI::json()` acepta, en lugar del arreglo de `nfAI::provider()`, un selector: `''`, `'id'`, `'id:modelo'` o
  `'modelo'`. Admin → IA tiene el campo **Otros modelos permitidos** por proveedor; `'id:modelo'` solo acepta el
  modelo principal o uno de esa lista. TablefIA lo acepta en `'provider'`. Nueva `nfAI::text()` para respuestas en
  texto libre y opciones `files`/`images` (JPEG, PNG, GIF, WebP o PDF) y `timeout` en las dos.
- **Cambio de comportamiento:** el `effort` de la llamada (o de TablefIA) se ajusta a lo que admite el proveedor
  (`max` en OpenAI → `high`; en Gemini se ignora; en compatibles, ver 2026.8) en lugar de enviarse tal cual, y un nivel
  desconocido lanza `RuntimeException` antes de llamar a la IA. Busque en el sitio: `grep -rn "'effort'" --include=*.php .`
- `nfAI::buildRequest()` y `nfAI::parseResponse()` tienen parámetros opcionales nuevos (adjuntos, modo texto); las
  llamadas existentes no cambian.

# 2026.5

## 2026-12-18 — Actualizar framework / Actualizar proyecto, y contexto para agentes de IA en los sitios

- Admin → Actualizar se dividió en **Actualizar framework** (`/admin/update/`, el repositorio de nframework) y
  **Actualizar proyecto** (`/admin/update/project.php`, el repositorio del sitio; si no tiene, lo inicia con un
  `.gitignore` que excluye las ligas al framework). Los dos tienen Git, Composer (el proyecto, solo si tiene
  `composer.json`) y Migraciones, y ahora también **Commit** (de los archivos elegidos, con autor) y **Push**.
  Para remotos HTTPS se capturan usuario y token en «Credenciales de git»: no se guardan en el servidor (git las
  recibe por `GIT_ASKPASS`) y, si el remoto las pide, el panel se abre solo. Clases nuevas `nfGit` y `nfSiteLayout`.
- Las peticiones AJAX de Admin → Actualizar exigen el token CSRF: recargue la página si quedó abierta de antes.
- `nframework/test.php` revisa en multisitio las ligas del document root (`nfSiteLayout::LINKS`), **crea
  `AGENTS.md` y `CLAUDE.md` en el sitio si no existen** (apuntan al `AGENTS.md` del framework con su ruta real y
  dicen qué carpetas no deben modificarse), avisa si los que existen no apuntan al framework, revisa que
  `AGENTS.md`, `docs/components.json` y `llms.txt` del framework se puedan leer y, si el sitio tiene repositorio o
  `.gitignore`, le agrega las entradas de las ligas que falten.
- `test.php` revisa también la copia del framework contra `nfSiteLayout::FRAMEWORK_FILES`: un archivo necesario
  que falte (`router.php`, `includes/include.php`, `config.php`, `vendor/`, `admin/`, `upgrades/`...) es error; los
  opcionales (`sat/`, `docs/`, `AGENTS.md`, `llms.txt`, `composer.phar`, `tests/`, `src/`) solo se informan. Las ligas
  de desarrollo (`/docs`, `/css/index.css`) se informan como opcionales.
- **Revise:** si el sitio ya tenía `AGENTS.md`/`CLAUDE.md`, que mencionen `<framework>/AGENTS.md` (test.php lo
  indica). Si el repositorio del sitio ya incluía las ligas: `git rm --cached admin nframework router.php`.
  Si el repositorio es de otro usuario y el servidor web no puede hacer commit, la salida sugiere el
  `chgrp`/`core.sharedRepository` necesario.

## 2026-12-18 — Admin → Notificaciones

- Sección nueva `/admin/push/` (barra lateral y panel): envía notificaciones push a usuarios, grupos, dispositivos,
  a todos los suscritos o a los usuarios que liste una consulta con IA (`TablefIA` sobre `users`, uso `admin.push`).
  Muestra cuántos usuarios y dispositivos alcanzará antes de enviar; con más de 300 dispositivos encola `nfPushJob`.
  Historial en la colección nueva `nfpushlog` (índice en `nframework/test.php`).
- `TablefIA` lanza en el navegador el evento `tablefia:result` con la consulta mostrada. `nfPush::sendToDevices()`,
  `nfPush::deviceIds()` y `nfPush::idsFromRows()` son nuevos.
- **Revise:** nada en el código de los sitios. Para enviar en cola hace falta un worker de la cola `default`.

## 2026-12-18 — Notificaciones push en la aplicación instalada (PWA)

- La plantilla enlaza el manifest (`<link rel="manifest" href="/nf.webmanifest">`) y un ícono de 180 px para iOS.
  Sin el enlace el navegador no ofrecía instalar el sitio e iOS nunca daba notificaciones. Si el sitio enlaza su
  propio manifest, ponga `$nframework->manifest = '';` para no duplicarlo.
- Clase nueva `nfPush`: `nfPush::send($usuarios, ['title', 'body', 'url', ...])`, `nfPush::queue()` (trabajo
  `nfPushJob` en la cola `default`) y `nfPush::button()`. Las llaves VAPID se generan solas y se guardan en
  `configs/site.notifications`; el contacto se edita en Admin → Sitio → Notificaciones push (también hay prueba y
  regeneración de llaves). Página `/account/notifications` con los dispositivos del usuario. Ver `docs/push.php`.
- La colección `endpoints` cambió: antes un documento por sesión (`_id` = id de sesión, sin usuario); ahora uno por
  dispositivo (`_id` = sha256 del endpoint) con `user`, `session`, `keys`. La migración `20261218_push_endpoints`
  convierte las suscripciones de sesiones con usuario y borra las de invitados.
- `/getPayload` ya no existe: la suscripción se registra con `POST /account/push` (sesión + token CSRF). Solo los
  usuarios con sesión pueden suscribirse; el botón salió del formulario de inicio de sesión y está en el menú del
  usuario. Al cerrar sesión (o cerrar otra sesión en `/account/sessions`) ese dispositivo deja de recibir.
- `/sw.js`: al tocar una notificación enfoca la ventana del sitio que ya esté abierta en lugar de abrir otra, solo
  abre URLs del propio sitio y acepta `count` (número en el ícono de la app), `tag`, `image`, `badge`.
- Solo se envía a los servicios push de los navegadores (Google, Mozilla, Apple, Microsoft); agregue otros en
  `notifications.hosts` de `config.php`. Instale GMP o BCMath en PHP para cifrar más rápido (Admin → Sistema avisa).
- **Revise:** código del sitio que lea o escriba `endpoints`, llame a `/getPayload` o imprima su propio botón
  `js-push-btn` (cámbielo por `nfPush::button()`). La revisión de código de la migración los señala.
  Buscar: `grep -rn "getPayload\|->endpoints\|js-push-btn\|rel=\"manifest\"" --include=*.php .`

## 2026-12-07 — inputFile / inputFiles muestran siempre los errores

- Antes, casi cualquier falla al subir, listar o borrar quedaba en silencio: `data.error` llegaba pero nadie lo
  mostraba, y una respuesta que no era JSON (413 de nginx por `client_max_body_size`, `post_max_size`, error 500,
  sesión caducada, sin conexión) no tenía manejador. Ahora el usuario ve un diálogo y el mensaje bajo el control
  (`#{id}_error`); el grupo `developers` ve además el detalle técnico (campo `detail` de la respuesta). Los errores
  del servidor se registran con `error_log()`.
- Mensajes nuevos y más claros en `/nframework/uploadfile.php` (nombre rechazado y por qué, tamaño con el máximo,
  límite de archivos, tiempo agotado, carpeta inexistente sin `create_dir`, sin permiso de escritura, `extension` o
  funciones que no existen). Las excepciones de `onupload`/`ondelete`/`onlist` ya no rompen la respuesta.
- `onupload`/`ondelete` pueden devolver `['error' => 'texto']` para rechazar: se muestra al usuario y, en
  `onupload`, el archivo se borra.
- `inputFile`: borrar respondía siempre «Nombre de archivo inválido» y no borraba; ya funciona. `onDone` ya no se
  ejecuta cuando la subida falló.
- `inputFiles`: «Descargar» y «Ver» abrían `/nframework/download.php`, que no existía (404). Ya existe: entrega
  solo archivos del control registrado en la sesión; «Ver» muestra en el navegador imágenes, PDF, texto, audio y
  video, y descarga lo demás.
- **Revise:** funciones `ondelete` del sitio que devuelven `false` al fallar (antes no se avisaba; devuelva
  `['error' => '...']` o lance una excepción), y `onDone` de `inputFile` que muestre su propio aviso de error.
  Buscar: `grep -rn "'ondelete'\|'onDone'" --include=*.php .`

## 2026-12-05 — Admin: Seguridad, Grupos y Estadísticas

- Admin → Seguridad, Grupos y Estadísticas se rediseñaron. En Seguridad: la tabla de eventos y la vista previa de
  una regla escapan ruta, host y User-Agent (antes un visitante podía inyectar HTML en el panel); las IPs se
  bloquean con una duración y se guardan con `end` como fecha (editarlas a mano guardaba texto y rompía
  `include.php` para esa IP); borrar o activar reglas y cargar las recomendadas pide CSRF
  (`admin/site/loadrecomended.php` ya no existe); se quitó la casilla `blockips`, que nada leía. En Grupos ya no
  se pueden borrar `admins` ni `developers`. Estadísticas agrupa los días en la zona horaria del servidor.
- `/admin/` es ahora un panel de bienvenida: resumen (peticiones, sesiones activas, usuarios, bloqueos, cola), avisos
  (migraciones pendientes, trabajos fallidos, MongoDB sin transacciones), tráfico de 14 días y accesos a cada
  sección. El diagnóstico del servidor que estaba ahí pasó a **Admin → Sistema** (`/admin/system/`); la barra
  lateral tiene los dos accesos. Los enlaces guardados a `/admin/` siguen funcionando.
- **Revise:** nada en el código de los sitios.

## 2026-12-05 — Correcciones encontradas con PHPStan

- `$nframework->wordOutPdf()` con `word_pdf_converter` distinto de `Dompdf` (`unoconv` o LibreOffice en
  127.0.0.1:2002) terminaba en error fatal: llamaba a `PhpWord::saveAs()`, que no existe. Ahora guarda el `.docx`
  con `save()` y lo convierte. Los sitios que evitaban ese convertidor por la falla ya pueden usarlo.
- `$javas` crea desde el inicio las secciones `initializecomponent` y `ready2` (antes había un aviso de clave
  indefinida si ninguna página las usaba), y `addjs()` acepta una sección nueva sin aviso.
- En `includes/i18n/*.php` se quitaron las claves repetidas (`page`, `filemanager`, `confirmpassword`,
  `backtologin`); los textos no cambian.
- **Revise:** nada obligatorio. Buscar: `grep -rnE "wordOutPdf|word_pdf_converter" --include=*.php .`
- El framework trae PHPStan (`phpstan.neon.dist`, `includes/vendor/bin/phpstan analyse --memory-limit=2G`); no
  afecta a los sitios.

## 2026-12-02 — Importación de CFDI: impuestos, relacionados e información global

- `hydrateCfdiFromDom()` (`sat/importlib.php`) descartaba los hijos de cada `Concepto` y los nodos `Impuestos`,
  `CfdiRelacionados` e `InformacionGlobal` del comprobante; ahora se guardan en `sat_comprobantes`. Un nodo que
  aparece una vez queda como objeto y repetido como lista (`Traslado`, `Retencion`, `CfdiRelacionados`...).
- `cfdiTiposDocumento()` convierte a double `Base`, `Importe`, `TotalImpuestosTrasladados` y
  `TotalImpuestosRetenidos`, en el comprobante y en cada concepto. `CFDI_TIPOS_VERSION` pasa a 2:
  `cfdiNormalizarPendientes()` vuelve a revisar todos los documentos.
- Los CFDI importados antes de esta versión no tenían `Impuestos` (ni los de cada concepto), `CfdiRelacionados` ni
  `InformacionGlobal`. Normalizarlos o volver a importarlos no los agrega (se omiten los UUID existentes): si algún
  sitio los necesita, se reconstruyen desde `comprobantes/xmls/<RFC>/<UUID>.xml`.
- **Revise:** código que suponga que `Impuestos` está vacío o que `Conceptos.Concepto` no tiene nodos hijos.
  Buscar: `grep -rnE "tipos_version|cfdiNormalizarPendientes|sat_comprobantes" --include=*.php .`

# 2026.4

## 2026-11-27 — Proveedores de IA (Admin → IA) para TablefIA

- Nuevo `nfAI` y página Admin → IA: el administrador da de alta proveedores desde una lista de configuraciones
  (Anthropic, OpenAI, Google Gemini, Ollama, LM Studio, vLLM, OpenRouter, Groq, Mistral, DeepSeek u otro
  compatible con OpenAI), los prueba sin guardar y elige el predeterminado. Se guardan en `configs/site →
  ai_providers`; las llaves van cifradas con `ai_key` de `config.php` (nueva, opcional) o como `env:VARIABLE`.
- `TablefIA` usa el proveedor predeterminado o el de su opción nueva `'provider' => 'id'`. Sin proveedores
  configurados sigue usando `anthropic_api_key` con `claude-opus-5-5` y `medium`, como antes.
- **Cambio:** los valores por omisión de `TablefIA::$model` y `$effort` pasan a `''` (= los del proveedor). Si un
  sitio fija `'model' => 'claude-…'` en el componente, ese modelo se pide a **cualquier** proveedor; quítelo si el
  predeterminado deja de ser Anthropic. Buscar: `grep -rn "new TablefIA" --include=*.php` y revisar `'model'`/`'effort'`.
- `TablefIA::askClaude()` queda como alias de `askAI()`. Las consultas guardadas registran también `proveedor`.

## 2026-11-27 — Tiempo real con Server-Sent Events (nfSSE)

- Nuevo `nfSSE::stream()` para tableros en vivo sin polling. `bgprocess::renderDashboard()` lo usa: muestra el
  estado y el final del log de cada proceso, en español; si el navegador no admite `EventSource` consulta cada 3 s.
  `JobDashboard::render('?stream=jobs')` y Admin → Workers actualizan las colas en vivo y avisan si cambian los workers.
- **Cambio:** `/nframework/kernel.php` solo inicia o detiene procesos por **POST con token CSRF**
  (`CSRFToken = csrfToken('/nframework/kernel.php')`); antes bastaba un GET, que otro sitio podía provocar. También
  rechaza iniciar un proceso que ya corre. `op=status` sigue igual y agrega `log` a cada proceso. A quién afecta: solo a
  código propio que llame a `kernel.php?op=start|stop` sin pasar por el tablero (`grep -rn "kernel.php" --include=*.php --include=*.js`).
- Cada flujo SSE abierto ocupa un proceso de PHP-FPM hasta 30 s: con muchos tableros abiertos revise `pm.max_children`.

## 2026-11-27 — API REST (nfApi) y tokens de API

- Nuevo `nfApi` para declarar en `crouter.php` rutas `/api/v1/...` con token Bearer, scopes, límite de peticiones y
  respuestas `{data, meta}` / `{error}`. `/account/apitokens` (antes una ruta sin plantilla) ahora permite crear,
  ver y revocar tokens, y aparece en Mi cuenta cuando el sitio declara rutas. Colección `nfapitokens` (solo guarda
  el sha256); índices nuevos en `nframework/test.php`. Opciones nuevas: `api_tokens_group`, `api_ratelimit`.
- **Cambio:** una ruta `/api/*` que no existe responde `404` en JSON en lugar de la página `_404`. Las rutas propias
  bajo `/api/` declaradas con `addRoute` siguen funcionando igual.

## 2026-11-27 — Prioridad en las colas de trabajo

- Nuevo `Job::$priority` (entero, 0 por omisión): entre los trabajos ya vencidos de una cola, `job_worker.php`
  toma primero el de mayor prioridad y, a igual prioridad, el que venció antes. Antes no había orden definido
  (MongoDB devolvía cualquiera de los vencidos), así que ahora la cola se procesa en orden de llegada.
- `dispatch()` guarda `priority` en el documento; la migración `20261127_jobs_priority` asigna `0` a los
  trabajos ya encolados. Índice nuevo `jobs {queue, failed_at, priority: -1, delay_until}` (lo crea
  `nframework/test.php`; Admin → Inicio avisa si falta). Admin → Workers muestra la prioridad de los fallidos.
- A quién afecta: nadie necesita cambiar código. Reinicie los workers después de actualizar (cargan
  `class.Job.php` al iniciar). Si un sitio inserta en `jobs` directamente en lugar de usar `dispatch()`
  (busque `->jobs->insertOne(`), agregue `'priority' => 0`: sin el campo, el trabajo queda al final de la cola.

## 2026-11-26 — Admin → Workers

- La página `/admin/workers/` salía en blanco. Ahora muestra los procesos `job_worker.php` del sitio, las colas
  (pendientes, atrasados, fallidos), los trabajos fallidos con su error (reintentar / eliminar) y la
  configuración de systemd, supervisor o cron para el sitio, con su `HTTP_HOST`, rutas, PHP y usuario reales.
  También permite iniciar un worker temporal. Aparece en el menú de Admin.
- Las instrucciones anteriores no pasaban `HTTP_HOST`: un worker configurado así usa el bloque `localhost` de
  `config.php` (otra base o ninguna) y no procesa los trabajos del sitio. Revise los servicios existentes
  (`systemctl cat 'nframework-worker*'`, `/etc/supervisor/conf.d/`) y agregue `HTTP_HOST`.
- `job_worker.php` acepta `--once` (procesa lo pendiente y termina, para cron), guarda en `error` el mensaje de
  la excepción de cada intento (antes los fallidos quedaban con `error: null`) y `attempts` cuenta también el
  último intento.
- El diagnóstico de Admin → Inicio cuenta solo los workers de este sitio.

## 2026-11-26 — Transacciones: nfTransaction() y diagnóstico de replica set

- Nuevo `nfTransaction(fn ($sesion) => ..., [$dataset, ...])`: commit si el callback devuelve `false` (u otro
  valor que no sea texto); abort si devuelve texto (errores de `save()`) o lanza una excepción; reintenta ante
  conflictos. `nfMongoTopology()` dice si el servidor admite transacciones. Ver `docs/databinding.php`.
- `dataset` con `mongo_session` ahora también lee con la sesión (constructor y `refresh()`): dentro de una
  transacción ve lo escrito en ella. Antes leía fuera de la transacción.
- Admin → Inicio → MongoDB avisa si el servidor es standalone y da los pasos para convertirlo en replica set de
  un nodo (conserva los datos); en replica set hace una prueba real de transacción.
- Se quitaron las «transacciones» de `admin/pages/page.php`, `admin/site/auths.php` y `admin/theme/tconfig.php`:
  abrían una sesión que nunca se pasaba al `dataset`, así que no protegían nada (guardan un solo documento,
  que ya es atómico). Siguen funcionando en standalone.
- A quién afecta: revise en el sitio `startTransaction(` y confirme que la sesión llega a cada operación
  (`'session' => $sesion` o `$dataset->mongo_session = $sesion`); si no, la operación queda fuera de la
  transacción. Puede reemplazar ese patrón por `nfTransaction()`.

## 2026-11-26 — Diagnóstico de índices completo en Admin → Inicio

- El diagnóstico solo revisaba 5 índices y podía decir «Índices: Presentes» aunque faltaran los de
  `nfsecurityrules`, `efirmas` o `nftablesfia`. Ahora revisa la misma lista que crea `nframework/test.php`
  (`nfIndexes::required()`, en `includes/class.nfIndexes.php`), incluidos los TTL opcionales
  (`tablefia_ttl_days`, `nfuristats_ttl_days`), y compara el orden de los campos.
- A quién afecta: sitios instalados con una versión anterior del instalador verán ahora el aviso «Faltan
  índices»; se corrige ejecutando `php nframework/test.php --host=<dominio>`. No requiere cambios de código.
- El diagnóstico muestra la limpieza de `nfuristats` y `nftablesfia` y avisa si una pasa de 100 000
  documentos sin `nfuristats_ttl_days` / `tablefia_ttl_days`. No hay caducidad por defecto: nada se borra
  sin configurarlo.
- `nframework/test.php` ahora actualiza los días de un índice TTL ya existente (antes fallaba con
  «IndexOptionsConflict» y conservaba los días anteriores).
- TablefIA: nueva opción `'allowdiskuse' => true` para que un `$sort`/`$group` grande escriba a disco en lugar
  de fallar. Por defecto sigue apagada; sin cambios para los sitios que no la usen.

## 2026-11-24 — Eliminar usuarios en Admin → Usuarios

- La lista no se actualizaba al eliminar (el JS recargaba otra tabla); ahora se refresca. Eliminar pide
  confirmación, va por POST con token CSRF, no permite eliminar el propio usuario, cierra las sesiones del
  eliminado y lo quita de sus grupos (`usersgroups`).
- A quién afecta: solo a código del sitio que llamara `/admin/users/index.php?eliminar=<id>` por GET (deja de
  funcionar); busque `eliminar=` en el sitio.

## 2026-11-24 — Sesiones en Admin → Usuarios → usuario

- `admin/users/user.php` se rediseñó: muestra las sesiones del usuario como activas, inactivas (pasaron
  `session.gc_maxlifetime` pero siguen valiendo hasta la purga) y terminadas, con dispositivo, IP, inicio, último
  uso y caducidad; permite cerrar una, todas, solo las inactivas o limpiar el historial. Nuevos métodos
  `User::sessionsReport()`, `User::sessionRows()` y `User::closeSessions()` (`nfAccountCloseSessions()` ahora lo usa).
- Las operaciones `save` y `password` de `user.php` ahora exigen el token CSRF (`CSRFToken`). Afecta a código del
  sitio que haga POST a `/admin/users/user.php` sin él; busque `users/user.php` en el sitio.
- `admin/users/session_data.php` ya no recibe el id de sesión en la URL (`?_id=`) sino `?user=<id>&token=<token>`
  (`User::sessionToken()`); oculta el secreto Anti-CSRF. Busque `session_data.php` en el sitio.
- Si el sitio tiene `admins/users/user.ui.php`, ahora sí se incluye (antes la condición estaba rota) dentro del
  formulario del usuario.

# 2026.3

## 2026-11-24 — Mi cuenta (/account/)

- Nueva página `/account/` con Perfil (`/account/profile`: nombre y foto), Contraseña (`/account/password`),
  Seguridad (`/account/security`) y Sesiones (`/account/sessions`: ver y cerrar dispositivos). Antes
  `/account/profile` y `/account/sessions` fallaban (no existían sus plantillas) y el menú de usuario enlazaba a
  `/account/myprofile.php` y `/account/cpassword.php`, que no existen; ahora enlaza a `/account/` y
  `/account/password`.
- A quién afecta: sitios con páginas propias en esas rutas o en `/account/` (un archivo existente gana a la
  ruta); revise si sobra alguna. Cambiar la contraseña desde `/account/password` cierra las demás sesiones del
  usuario y aplica `passwordmask` (Admin → Sitio).
- Cada sesión nueva guarda IP y navegador en `users.sessions_info`; las sesiones abiertas antes de actualizar
  aparecen como «Desconocido».

## 2026-11-24 — Verificación en dos pasos obligatoria

- Nueva página `/account/twofa-setup` para activar el 2FA (QR + código). Antes no había forma de activarlo
  y el formulario de `/account/twofa` no enviaba el código (apuntaba a `/account/signup`); ya funciona.
- Nueva página `/account/security` (enlace «Seguridad» en el menú de usuario): estado del 2FA, activarlo,
  desactivarlo si no es obligatorio y generar una llave de recuperación de un solo uso (se guarda su hash en
  `users.twofa_recovery`). Al activar el 2FA se genera y se muestra la llave. En `/account/twofa`, «¿Perdió su
  teléfono?» acepta la llave: entra, la gasta y desactiva el 2FA para volver a configurarlo.
- Admin → Sitio: «Requerir la verificación en dos pasos a todos los usuarios» (`twofa_required` en
  `configs/site`). Admin → Usuarios: lo mismo para un usuario (`users.twofa_required`) y «Restablecer 2FA».
- Quien la tenga obligatoria y sin activar es enviado a `/account/twofa-setup` desde cualquier página
  (también sesiones ya abiertas e inicios por OAuth); las peticiones AJAX reciben 403. Nada cambia si no se
  marca ninguna casilla.
- **Corrección de seguridad:** el inicio con Google, Microsoft o Facebook ya pide el código a quien tiene 2FA
  activo (antes entraba sin él). Si el sitio tiene su propio OAuth que asigna `$_SESSION['user']`, agregue
  `nfTwofaChallenge($_SESSION['user']);` justo después: busque `$_SESSION['user'] =` en el código del sitio.
- A quién afecta: sitios que la habiliten. Si el sitio usa otra plantilla que `panda`, agregue
  `twofasetup.html`, `security.html` y `recoverykey.html`. Las rutas propias que deban seguir abiertas (webhooks con sesión) no deberían depender
  de un usuario con sesión; revise `crouter.php`. `/account/totp-setup` (guarda `totp_secret`, que el login
  no usa) queda igual; no lo use para el 2FA.

## 2026-11-23 — Botón de Administración en el menú de usuario

- `$user->usermenu()` agrega un botón «Administración» (a `/admin/`) cuando el usuario está en el grupo
  `admins`. Los demás usuarios no ven cambios.
- A quién afecta: sitios cuya plantilla usa `usermenu()` (lo hace `Sidebar`). Si el sitio ya tenía su propio
  enlace al panel, quedará repetido: busque `/admin` en `common2.php` y en las plantillas del sitio.

# 2026.2

## 2026-11-23 — Antivirus ClamAV en las subidas

- Admin → Antivirus configura `clamd` por TCP (servidor, puerto, tiempo de espera, tamaño máximo y qué hacer si
  clamd falla) y tiene un botón para probar la conexión. Se guarda en `configs/site` como `$config['clamav']`.
- **Solo si se habilita**, `nframework/uploadfile.php` (`inputFile`/`inputFiles`, archivos de nftables),
  `tinymceupload.php` (imágenes de `inputMCE`) y `nfimport.php` analizan cada archivo antes de guardarlo o
  leerlo. Un archivo infectado se borra y se rechaza. Mientras no se habilite, nada cambia.
- A quién afecta: sitios que lo habiliten. Con «Rechazar» (por omisión), si clamd no responde no se puede
  subir ningún archivo; y los archivos mayores al «Tamaño máximo» se rechazan aunque `inputFiles` permita más
  (`sizelimit`). Busque `sizelimit` en el sitio y ajuste el tamaño máximo (y `StreamMaxLength` de clamd).
- Código propio del sitio que reciba archivos: `ClamAV::uploadError($tmp, $nombre)` (ver `docs/clamav.php`).

## 2026-11-23 — Constructor de consultas de Tablef

- Se corrigió el error «QueryBuilder is not defined» que detenía los scripts de las páginas con `Tablef` y
  los operadores «empieza con» / «termina con». No requiere cambios en los sitios.

# 2026.1

## 2026-11-22 — Versionado y migraciones automáticas

- El framework tiene versión (`VERSION`, 2026.1) y migraciones (`upgrades/`). Cada sitio registra lo aplicado
  en la colección nueva `nfmigrations`.
- Pull y Forzar actualización aplican las migraciones al terminar (casilla «Aplicar las migraciones…»).
- La normalización de las consultas de TablefIA pasó de `nframework/test.php` a la migración
  `20261121_tablefia_promptnorm`. La migración `20261122_nftables_campos` convierte a arreglo las listas embebidas
  de nftables guardadas como objeto `{"0": …}` y guarda los tipos de campo con su nombre actual.
- Un sitio puede tener sus propias migraciones en `<document root>/upgrades/` (o `$config['upgrades_dir']`).

## 2026-11-22 — `inputMCE`: las imágenes ya no llegan a la carpeta del framework

Antes, el editor subía las imágenes pegadas o arrastradas aunque el campo no tuviera `upload`. Si `mediadir`
faltaba o era inválido, terminaban en la carpeta del framework (`nframework/mceclip0.jpg`, `mceu_….jpg`). Además,
cada imagen pegada se llama igual (`mceclip0.jpg`) y sobrescribía a la anterior. Ahora:

- **Sin `upload`, o con `mediadir`/`baseurl` faltantes o inválidos:** el editor no sube ni incrusta imágenes. Si
  alguien pega o arrastra una imagen, el editor muestra un aviso en lugar de descartarla en silencio.
- **Con `upload` pero mal configurado:** aparece un aviso bajo el editor y se anota el motivo en el log
  (`inputMCE::uploadProblem()`). Con `developermode`, el aviso de pantalla incluye el motivo y la ruta.
  `baseurl` ahora es obligatorio para subir imágenes.
- **`mediadir` válido:** debe ser una ruta absoluta que no sea la raíz del framework ni esté dentro de
  `includes/`, `nframework/`, `admin/` o `sat/`. Se revisa también siguiendo ligas simbólicas; la validación está en
  `inputMCE::uploadDir()`.
- **Nombres repetidos:** si ya existe un archivo con ese nombre, la imagen se guarda como `nombre-1.jpg`,
  `nombre-2.jpg`…

**Revise:**
- Los editores con `'upload' => true` deben tener un `mediadir` absoluto, por ejemplo
  `$_SERVER['DOCUMENT_ROOT'] . '/media/'`, y su `baseurl`.
- Las imágenes `mceclip*` y `mceu_*` que quedaron sueltas en `nframework/`: muévalas a la carpeta de medios del
  sitio si algún contenido las usa.

```bash
grep -rn "new inputMCE\|new inputmce" --include=*.php .
ls nframework/mceclip* nframework/mceu_* 2>/dev/null
```

`.gitignore` ahora excluye `/sat/certs/` y `/comprobantes/`, que son datos del sitio y no del framework.

## 2026-11-22 — nftables: todos los componentes, Select AJAX, autocompletar y datos embebidos

### Admin → nftables y `/nftables/`

El editor de Admin → nftables se rehízo y los campos (`nffields`) ahora los interpreta `nfTableSchema`:

- **Tipos:** cualquier componente del framework (ver `nfTableSchema::TYPES`), con las propiedades que cada uno
  permite. Los documentos guardados antes (`inputtext`, `inputcheckboxes`, `required: "1"`) se siguen leyendo igual.
  Antes, `inputcheckboxes` daba un error fatal (la clase es `inputCheckBoxs`) y `select` se mostraba sin opciones.
- **Validación al guardar:** el editor ya no guarda campos inválidos (nombres con `$`, repetidos, Select sin opciones)
  ni tablas sobre colecciones del framework (`users`, `usersgroups`, `configs`, `jobs`, `pages`, `menus`, `nftables`…).
- **Celdas:** las celdas de `/nftables/<colección>/` se escapan. Si guardaba HTML a propósito, ahora se verá como texto.
- **Guardar un registro:** valida el token CSRF.
- **Archivos y firmas:** requieren la nueva clave `nftables_files` en `includes/config.php`. Sin ella, esos campos
  se muestran con un aviso.

### `embededArray`: cómo se guardan los elementos (afecta a todos los sitios que lo usan)

- **Elemento nuevo:** se agrega con `$push`. Antes se usaba `$set` en `campo.N.subcampo`, y si el arreglo no
  existía MongoDB creaba un objeto `{"0": {...}}` en lugar de un arreglo.
- **Casilla (`inputCheckBox`):** una casilla desmarcada se guarda como `false`. Antes no se podía desmarcar.
  Al editar, la casilla se marca según el valor guardado.
- **Número (`inputNumber`):** se guarda como número (`int`/`float`). Antes se guardaba el texto; un valor vacío
  ahora se guarda como `null`.

**Revise:** consultas o comparaciones del sitio que esperen como texto los números de un arreglo embebido
(`'partidas.cantidad' => '3'`), y documentos viejos con el objeto `{"0": ...}`, que conviene convertir a arreglo.

```bash
grep -rn "new embededArray" --include=*.php .
```

### Otros

- `inputHidden` con valor `null` ya no genera un aviso de función obsoleta.
- La primera firma de una página (`Signature_pad`) ya no genera el warning `Undefined array key "Signature_pad"`.
- `inputFile` e `inputFiles` ya tienen los textos "Arrastre el archivo aquí…" que les faltaban en `es-MX`/`en-US`.

## 2026-11-21 — TablefIA: más contexto para la IA y reutilización por colección

### La IA ahora recibe valores reales de muestra (privacidad)

Hasta ahora `TablefIA` enviaba a la API de Anthropic solo nombres y tipos de campos. Ahora, para las colecciones
sin `fields`, también envía lo que encuentra en una muestra de documentos (que ya cumplen su `match` y sin los
campos de `hidden`):

- **por omisión (`'stats' => true`)**: los valores de los campos categóricos (hasta 12 valores distintos que se
  repiten, p. ej. `estado: "pagado", "pendiente"`) y el rango de números y fechas (`importe: de 150 a 8999`);
- **solo con `'values' => true`**: tres ejemplos de los campos de texto libre (nombres, correos…).

**Revise:** colecciones cuyos valores categóricos o rangos no deban salir del servidor (diagnósticos, montos
confidenciales). Desactívelo por colección con `'stats' => false`, declare `fields` a mano (con `fields` no se
muestrea nada) u oculte el campo con `hidden`.

```bash
grep -rn "new TablefIA" --include=*.php .
```

### Ejemplos de consultas guardadas (`fewshot`)

La IA recibe hasta 5 consultas guardadas del mismo `uso` (favoritas y más ejecutadas, revalidadas con la
configuración actual) como ejemplo. Con `'shared' => false` solo las del propio usuario. `'fewshot' => 0` lo
desactiva. Las preguntas de los usuarios llegan así al prompt de otros usuarios del mismo `uso`: el pipeline se
sigue validando en el servidor, pero si las preguntas pueden contener datos sensibles, use `0`.

### Reutilización: cambiar una colección ya no invalida las consultas de las demás

Las consultas nuevas guardan `colecciones` (base + `$lookup`) y su `confighash` cubre solo esas colecciones, sus
relaciones e `instructions`. Las consultas guardadas antes se siguen reutilizando con la regla anterior (toda la
configuración); agregar `notes`, `stats` o `values` no las invalida. No hay migración ni índices nuevos.

### `notes` en lugar de `fields` para dar significado

`notes` (`['importe' => 'total en pesos']`) agrega el significado a los campos inferidos, sin perder la
inferencia de tipos y valores. `fields` sigue funcionando igual (lista completa a mano, sin muestreo).

## 2026-11-21 — correcciones del núcleo

Ninguna firma pública cambió: el código que ya funcionaba sigue funcionando. Lo que cambia es que varias
operaciones que antes fallaban en silencio (o con error) ahora hacen lo que dicen.

### `$user['campo'] = $valor` y `unset($user['campo'])` ahora sí guardan en MongoDB

`User::offsetSet()` / `offsetUnset()` filtraban por el `_id` en texto, así que el `updateOne` no encontraba al
usuario: el cambio solo quedaba en memoria. Ahora se comportan igual que `$user->campo = $valor` (que siempre
funcionó) y, como esa forma, ignoran `username` y `_id`.

**Revise:** código que use la forma de arreglo para cambiar datos del usuario "solo para esta petición". Desde
ahora esos cambios se guardan. Si necesita un valor temporal, use una variable propia.

```bash
grep -rnE '\$user\[[^]]+\]\s*=[^=]|unset\(\$user\[' --include=*.php .
```

### `unset($dataset->campo)` ahora funciona

Enviaba el `$unset` envuelto en una lista (MongoDB lo interpretaba como pipeline de agregación y fallaba). Ahora
quita el campo. Si su sitio atrapaba esa excepción, ya no ocurrirá.

### `dataset` con `allUpper` / `allLower` ahora convierte a mayúsculas / minúsculas

Los controles buscaban `allUppercase` / `allLowercase`, que `dataset` no declara, así que las opciones no
hacían nada. Ahora se aceptan ambos nombres.

**Revise:** datasets creados con `'allUpper' => true` o `'allLower' => true`: sus `inputText` y `textArea`
empezarán a convertir el texto.

```bash
grep -rnE "allUpper|allLower" --include=*.php .
```

### `dataset::refresh()` con un documento borrado

Antes lanzaba `TypeError` (`count(null)`); ahora deja `info` como `['_id' => ...]`, igual que el constructor.
Además `info` queda como arreglo (antes era un `BSONDocument` tras `refresh()`).

### `dataset::tonfTables()` registra los campos en Admin → nftables

Antes armaba un update inválido. Ahora crea la tabla administrable de la colección si no existe y agrega a
`nffields` solo los controles que aún no están (`type`, `field`, `short_description`, `required`); lo que el
administrador ya editó se conserva. El parámetro `$id` sigue sin usarse y ahora es opcional.

### `TreeViewItem` / `TreeView`

`TreeViewItem::__toString()` llamaba a `Icon::data()`, que no existe: cualquier árbol terminaba en error fatal.
Ahora genera el marcado de Metro UI (`data-icon` y `data-caption` escapados, hijos en `<ul>`). `TreeView`
acepta opciones en el constructor (`children`, `id`); sin opciones conserva el id `tree_add_leaf_example`.

### `TableF`: operadores sin distinguir mayúsculas

El JS que registra `begins_withi`, `containsi` y `ends_withi` en QueryBuilder se agregaba a una sección
inexistente (`'reaady'`) y nunca llegaba al navegador. Ahora se emite antes de crear el constructor de filtros.

**Revise:** si su sitio definía esos operadores por su cuenta para suplir la falla, quite la copia.

### `BreadCrumbs`

- Respeta las opciones `root` y `self` (antes se ignoraban).
- Los enlaces llevan la ruta completa (`/a/b`); antes cada uno solo llevaba la carpeta anterior.
- Escapa textos y URLs: `PHP_SELF` puede traer texto del usuario (PATH_INFO).
- Corrige el `<li"` mal formado.

### `notify($titulo, $texto, $opciones)`

Antes ignoraba `$titulo` y `$opciones`. Ahora un título no vacío se muestra en negritas (escapado) sobre el texto,
y `['timeout' => ms]` controla cuánto dura el aviso. El valor por omisión de `$titulo` pasó de `'nlared.com'`
(que nunca se mostraba) a `''`, así que las llamadas sin título se ven igual que antes.

**Revise:** llamadas que pasan un título: ahora aparecerá.

```bash
grep -rnE "notify\(\s*['\"][^'\"]" --include=*.php .
```

### Documentación para agentes

`CLAUDE.md` del framework ahora solo importa `AGENTS.md`. Los sitios que importan
`@/var/www/dev.nlared.local/CLAUDE.md` no necesitan cambios; para herramientas que no son Claude, agregue al
`AGENTS.md` del sitio: "Este sitio usa nframework: antes de trabajar lea /var/www/dev.nlared.local/AGENTS.md".
