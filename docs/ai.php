<?php
require 'common.php';
$aiCatalog = nfAI::catalog();
try {
	$aiDefault = nfAI::provider();
} catch (RuntimeException $e) {
	$aiDefault = null;
}
?>
<div class="container">
	<?= docHeader('Proveedores de IA', '<code>nfAI</code> llama al proveedor de IA que el administrador configuró en <a href="/admin/ai/">Admin → IA</a> y le pide una respuesta JSON con un esquema o texto libre, con imágenes o PDF adjuntos si hace falta. Lo usa <a href="tablefia.php">TablefIA</a> y sirve para cualquier extracción estructurada: Anthropic, OpenAI, Gemini o modelos locales con la misma llamada.') ?>

	<?php if ($aiDefault) { ?>
		<div class="remark success">Proveedor predeterminado de este sitio: <b><?= htmlspecialchars($aiDefault['name']) ?></b> (<code><?= htmlspecialchars($aiDefault['id']) ?></code>, modelo <code><?= htmlspecialchars($aiDefault['model']) ?></code>).</div>
	<?php } else { ?>
		<div class="remark warning">Este sitio no tiene proveedores de IA: agréguelos en <a href="/admin/ai/">Admin → IA</a>.</div>
	<?php } ?>

	<h3>Configuraciones disponibles</h3>
	<table class="table compact striped">
		<thead><tr><th>Configuración</th><th>Tipo de API</th><th>URL base</th><th>Llave</th></tr></thead>
		<tbody>
		<?php foreach ($aiCatalog as $key => $c) { ?>
			<tr><td><b><?= htmlspecialchars($c['label']) ?></b><br><small class="fg-gray"><?= htmlspecialchars($c['help']) ?></small></td>
				<td><code><?= htmlspecialchars($c['type']) ?></code></td>
				<td><code><?= htmlspecialchars($c['base_url'] ?: '(la de su servidor)') ?></code></td>
				<td><?= ['required' => 'obligatoria', 'optional' => 'opcional', 'none' => 'no'][$c['key']] ?></td></tr>
		<?php } ?>
		</tbody>
	</table>
	<p>Anthropic se llama con el SDK oficial (salida estructurada, <code>effort</code>, caché del prompt de sistema y respaldo del servidor cuando el modelo declina). OpenAI y los compatibles usan <code>/chat/completions</code>; Gemini, <code>generateContent</code>. Cada proveedor tiene su modo de respuesta JSON:</p>
	<ul>
		<li><b>Esquema estricto</b> (<code>schema</code>): el servidor garantiza el formato (<code>response_format: json_schema</code>; en Gemini <code>responseJsonSchema</code>, sin confirmar: pruébelo en Admin → IA).</li>
		<li><b>Objeto JSON libre</b> (<code>object</code>): el servidor garantiza JSON y el esquema va en las instrucciones (por omisión en Gemini y DeepSeek, y en servidores sin esquemas).</li>
		<li><b>Solo instrucciones</b> (<code>prompt</code>): para modelos locales sin modo JSON; la respuesta se extrae del texto (también de un bloque <code>```json</code>).</li>
	</ul>
	<p>En los tres casos el código que recibe la respuesta debe validarla: TablefIA lo hace con la colección y el pipeline.</p>

	<h3>Uso</h3>
	<?= docCode(<<<'PHP'
$p = nfAI::provider();            // predeterminado; 'ollama' = por id; 'anthropic:claude-haiku-5-5' = id y modelo
$r = nfAI::json($p,
    'Extrae los datos de la factura. Los importes en pesos.',      // instrucciones
    $textoFactura,                                                  // mensaje
    [                                                               // JSON Schema de la respuesta
        'type' => 'object',
        'properties' => [
            'rfc' => ['type' => 'string'],
            'total' => ['type' => 'number'],
            'conceptos' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['rfc', 'total', 'conceptos'],                // todos: lo exige el modo estricto de OpenAI
        'additionalProperties' => false,
    ],
    ['max_tokens' => 4000]        // también effort, files, timeout, model y name (ver abajo)
);
$r['data']['rfc'];                // respuesta decodificada
$r['usage'];                      // ['input' => …, 'output' => …, 'cache' => …]
$r['model'];                      // modelo que respondió
PHP) ?>
	<p>Lanza <code>RuntimeException</code> con un mensaje para el usuario si no hay proveedor, la llave no es válida, el servicio está saturado, el modelo declina o la respuesta no es JSON. TablefIA elige el proveedor con <code>'provider' =&gt; 'id'</code> (por defecto el predeterminado; acepta también <code>'id:modelo'</code>).</p>

	<h3>Elegir proveedor y modelo desde el código</h3>
	<p>Cada proveedor tiene un <b>modelo principal</b> y, opcionalmente, <b>otros modelos permitidos</b> (Admin → IA). En lugar del arreglo de <code>nfAI::provider()</code>, <code>json()</code> y <code>text()</code> aceptan un selector:</p>
	<table class="table compact striped">
		<thead><tr><th>Selector</th><th>Usa</th></tr></thead>
		<tbody>
			<tr><td><code>''</code></td><td>El proveedor predeterminado con su modelo principal.</td></tr>
			<tr><td><code>'anthropic'</code></td><td>El proveedor con ese id y su modelo principal.</td></tr>
			<tr><td><code>'anthropic:claude-haiku-5-5'</code></td><td>Ese proveedor con uno de sus modelos configurados (el modelo puede llevar <code>:</code>, como <code>'ollama:llama3:8b'</code>).</td></tr>
			<tr><td><code>'claude-haiku-5-5'</code></td><td>El primer proveedor que tenga ese modelo configurado, empezando por el predeterminado.</td></tr>
		</tbody>
	</table>
	<p>Un modelo que no está en la lista del proveedor se rechaza: así el administrador controla qué modelos (y qué costos) usa el sitio. La opción <code>'model'</code> sigue sustituyendo el modelo sin revisarlo, para casos especiales.</p>
	<?= docCode(<<<'PHP'
$rapido = nfAI::json('anthropic:claude-haiku-5-5', $sistema, $texto, $schema);   // clasificación sencilla
$fino   = nfAI::json('anthropic', $sistema, $texto, $schema, ['effort' => 'high']); // el modelo principal
$p = nfAI::provider('openai:gpt-5-mini');   // también sirve para revisar antes $p['model'], $p['name']
PHP) ?>

	<h3>Esfuerzo de razonamiento</h3>
	<p><code>'effort' =&gt; 'none'|'minimal'|'low'|'medium'|'high'|'xhigh'|'max'</code> sustituye en esa llamada el esfuerzo configurado en el proveedor. En Anthropic y OpenAI, si el proveedor no admite el nivel, se usa el mayor de los suyos que no lo pase (OpenAI: <code>max</code> → <code>high</code>; <code>none</code> → <code>low</code>). En los compatibles con OpenAI (Ollama, vLLM, OpenRouter...) se envía tal cual en <code>reasoning_effort</code>, porque cada servidor admite el suyo: en Ollama <code>'none'</code> apaga el razonamiento de modelos como qwen3, mucho más rápido en CPU. En Gemini se ignora. Un nivel desconocido lanza excepción (salvo en compatibles). Menos esfuerzo responde más rápido y gasta menos tokens; más esfuerzo conviene en extracción difícil o razonamiento de varios pasos.</p>
	<table class="table compact striped">
		<thead><tr><th>Configuración</th><th>Niveles</th></tr></thead>
		<tbody>
		<?php foreach ($aiCatalog as $key => $c) { if ($c['effort']) { ?>
			<tr><td><?= htmlspecialchars($c['label']) ?></td><td><code><?= htmlspecialchars(implode(', ', $c['effort'])) ?></code></td></tr>
		<?php } } ?>
		</tbody>
	</table>

	<h3>Imágenes y PDF</h3>
	<p><code>'files'</code> (o <code>'images'</code>) adjunta archivos al mensaje: JPEG, PNG, GIF, WebP o PDF, hasta <?= nfAI::FILE_MAX_BYTES >> 20 ?> MB cada uno (el proveedor puede tener un límite menor). Cada elemento puede ser una ruta, un data URI o <code>['data' =&gt; $bytes, 'name' =&gt; 'factura.pdf']</code>. El tipo se detecta por el contenido, no por la extensión. La ruta la decide su código: si viene de la petición use <code>basename()</code> y una carpeta fija (por ejemplo la de un <code>inputFile</code>).</p>
	<?= docCode(<<<'PHP'
$r = nfAI::json('', 'Extrae los datos de la credencial de elector.', 'Lee la imagen.', [
    'type' => 'object',
    'properties' => ['nombre' => ['type' => 'string'], 'curp' => ['type' => 'string']],
    'required' => ['nombre', 'curp'],
    'additionalProperties' => false,
], ['files' => [$dir . '/' . basename($archivo)], 'effort' => 'low']);
PHP) ?>
	<p>Anthropic recibe imágenes y PDF; OpenAI, imágenes y PDF (parte <code>file</code>); Gemini, ambos como <code>inlineData</code>. En servidores compatibles (Ollama, LM Studio, vLLM) elija un modelo con visión: la imagen va como <code>image_url</code> con data URI y la mayoría no acepta PDF.</p>

	<h3>Texto libre</h3>
	<p><code>nfAI::text()</code> tiene el mismo selector y opciones que <code>json()</code> (sin esquema) y devuelve <code>['text', 'usage', 'model']</code>: resúmenes, redacción de correos, descripción de una imagen.</p>
	<?= docCode(<<<'PHP'
$r = nfAI::text('anthropic:claude-haiku-5-5', 'Responde en español, en dos líneas.', 'Resume: ' . $nota, ['max_tokens' => 500]);
echo htmlspecialchars($r['text']);   // la respuesta es texto del modelo: escápela al mostrarla
PHP) ?>

	<h3 id="ejemplos">Ejemplos</h3>

	<h4>Foto de un ticket → formulario lleno (AJAX)</h4>
	<p>El usuario sube la foto con <code>inputFile</code> a una carpeta fija por usuario; un botón le pide a la IA los datos y llena los campos. La respuesta es una sugerencia: el usuario la revisa antes de guardar.</p>
	<?= docCode(<<<'PHP'
<?php
require 'include.php';
$user->requireAuth();
$dir = '/var/data/tickets/' . $user->_id . '/';      // fuera del document root
$foto = new inputFile(['name' => 'foto', 'caption' => 'Foto del ticket', 'dir' => $dir,
    'path' => $dir . 'ticket.jpg', 'accept' => 'image/*', 'create_dir' => true]);
$total = new inputNumber(['name' => 'total', 'caption' => 'Total', 'step' => '0.01']);
$fecha = new inputDate(['name' => 'fecha', 'caption' => 'Fecha']);

if ($nframework->isAjax()) {
    if (!csrfValidate()) {
        $result = ['error' => 'Formulario caducado, recargue la página.'];
    } elseif (($_POST['op'] ?? '') === 'leer') {
        if (!nflogAttempt('ia-ticket:' . $user->_id, 30, 3600)) {
            $result = ['error' => 'Demasiadas lecturas; intente en una hora.'];
            return;
        }
        try {
            $r = nfAI::json('', 'Extrae los datos del ticket de compra. Fecha en formato AAAA-MM-DD.', 'Lee el ticket de la imagen.', [
                'type' => 'object',
                'properties' => ['total' => ['type' => 'number'], 'fecha' => ['type' => 'string'], 'comercio' => ['type' => 'string']],
                'required' => ['total', 'fecha', 'comercio'],
                'additionalProperties' => false,
            ], ['files' => [$dir . 'ticket.jpg'], 'effort' => 'low', 'max_tokens' => 2000]);
            $d = $r['data'];
            $result = ['error' => false, 'js' => '$("[name=total]").val(' . json_encode((float) ($d['total'] ?? 0)) . ');'
                . '$("[name=fecha]").val(' . json_encode(preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['fecha'] ?? '')) ? $d['fecha'] : '') . ');'];
        } catch (RuntimeException $e) {
            $result = ['error' => $e->getMessage()];   // mensaje pensado para el usuario
        }
    }
    return;
}
$nframework->usecommon = true;
?>
<?= secureform() ?>
    <?= $foto ?><?= $total ?><?= $fecha ?>
    <button class="button secureop" value="leer">Leer con IA</button>
</form>
PHP) ?>

	<h4>Factura en PDF → datos validados</h4>
	<p>Los PDF van igual que las imágenes. Valide siempre lo que regresa: el modelo puede equivocarse aunque el formato sea correcto.</p>
	<?= docCode(<<<'PHP'
$r = nfAI::json('anthropic', 'Extrae los datos fiscales de la factura mexicana.', 'Lee la factura adjunta.', [
    'type' => 'object',
    'properties' => [
        'rfc_emisor' => ['type' => 'string'],
        'uuid' => ['type' => 'string'],
        'total' => ['type' => 'number'],
    ],
    'required' => ['rfc_emisor', 'uuid', 'total'],
    'additionalProperties' => false,
], ['files' => [['data' => $bytesPdf, 'name' => 'factura.pdf']], 'effort' => 'medium']);

$d = $r['data'];
$valida = preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/u', (string) $d['rfc_emisor'])
    && preg_match('/^[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$/i', (string) $d['uuid'])
    && is_numeric($d['total']);
PHP) ?>

	<h4>Modelo barato primero, uno mejor si hace falta</h4>
	<p>Con dos modelos configurados en el mismo proveedor (principal y adicional), resuelva lo fácil con el rápido y escale solo los casos dudosos.</p>
	<?= docCode(<<<'PHP'
$schema = [
    'type' => 'object',
    'properties' => [
        'categoria' => ['type' => 'string', 'enum' => ['facturacion', 'soporte', 'ventas', 'otro']],
        'confianza' => ['type' => 'number'],
    ],
    'required' => ['categoria', 'confianza'],
    'additionalProperties' => false,
];
$sistema = 'Clasifica el mensaje de un cliente. confianza entre 0 y 1.';
$r = nfAI::json('anthropic:claude-haiku-5-5', $sistema, $mensaje, $schema, ['effort' => 'low']);
if ($r['data']['confianza'] < 0.7) {
    $r = nfAI::json('anthropic', $sistema, $mensaje, $schema, ['effort' => 'high']);   // modelo principal
}
$categoria = in_array($r['data']['categoria'], ['facturacion', 'soporte', 'ventas'], true) ? $r['data']['categoria'] : 'otro';
PHP) ?>

	<h4>Resumen en segundo plano (cola de trabajos)</h4>
	<p>Las llamadas tardan segundos: para textos largos o lotes, use una <a href="jobs.php">cola</a>. Una excepción en <code>handle()</code> reintenta, útil cuando el proveedor está saturado.</p>
	<?= docCode(<<<'PHP'
// includes/class.ResumirNotaJob.php (o cualquier carpeta del include_path)
class ResumirNotaJob extends Job
{
    public $queue = 'ia';
    public $maxAttempts = 3;

    public function __construct(public $payload = []) {}

    public function handle()
    {
        global $m, $config;
        $notas = $m->{$config['sitedb']}->notas;
        $nota = $notas->findOne(['_id' => toMongoId($this->payload['_id'])]);
        if (!$nota) {
            return;
        }
        $r = nfAI::text('resumen', 'Resume en español, en tres viñetas.', (string) $nota['texto'], ['max_tokens' => 800]);
        $notas->updateOne(['_id' => $nota['_id']], ['$set' => ['resumen' => $r['text'], 'resumen_modelo' => $r['model']]]);
    }
}

ResumirNotaJob::dispatch(['_id' => (string) $nota['_id']]);   // en la página
// HTTP_HOST=www.ejemplo.com php includes/job_worker.php ia 5
PHP) ?>
	<p><code>'resumen'</code> aquí es el id de un proveedor de Admin → IA dedicado a esa tarea: el administrador puede cambiar su modelo sin tocar el código.</p>

	<h4>Imagen con datos sensibles en un modelo local</h4>
	<p>Con Ollama (o LM Studio, vLLM) en el mismo servidor la imagen no sale de su red. El modelo debe tener visión y estar entre los configurados del proveedor.</p>
	<?= docCode(<<<'PHP'
// Admin → IA: proveedor «ollama», modelo principal llama3:8b, otros modelos: qwen2.5vl:7b
$r = nfAI::text('ollama:qwen2.5vl:7b', 'Describe el documento en una línea, sin datos personales.', '¿Qué documento es?', [
    'files' => [$dir . basename($archivo)],
    'timeout' => 300,          // los modelos locales pueden tardar más
]);
PHP) ?>

	<h4>Dejar que el usuario elija el modelo</h4>
	<p><code>nfAI::providers()</code> y <code>nfAI::models()</code> dan los modelos configurados; el selector <code>'id:modelo'</code> que regresa el formulario se valida contra esa misma lista.</p>
	<?= docCode(<<<'PHP'
$opciones = [];
foreach (nfAI::providers() as $p) {
    foreach (nfAI::models($p) as $modelo) {
        $opciones[$p['id'] . ':' . $modelo] = $p['name'] . ' — ' . $modelo;
    }
}
$modelo = new Select(['name' => 'modelo', 'caption' => 'Modelo', 'options' => $opciones]);

// Al procesar:
$sel = is_string($_POST['modelo'] ?? null) && isset($opciones[$_POST['modelo']]) ? $_POST['modelo'] : '';
$r = nfAI::text($sel, $sistema, $pregunta);   // '' = predeterminado
PHP) ?>

	<h4>Costos y depuración</h4>
	<p>Cada respuesta trae el modelo que contestó y los tokens usados; guárdelos si necesita medir el consumo por usuario o por función.</p>
	<?= docCode(<<<'PHP'
$m->{$config['sitedb']}->ia_uso->insertOne([
    'usuario' => $user->_id,
    'funcion' => 'leer-ticket',
    'modelo' => $r['model'],
    'entrada' => $r['usage']['input'],
    'salida' => $r['usage']['output'],
    'cache' => $r['usage']['cache'],
    'fecha' => new MongoDB\BSON\UTCDateTime(),
]);
PHP) ?>

	<h3>Referencia</h3>
	<table class="table compact striped">
		<thead><tr><th>Método</th><th>Qué hace</th></tr></thead>
		<tbody>
			<tr><td><code>nfAI::json($selector, $sistema, $mensaje, $schema, $opciones)</code></td><td>Respuesta JSON con esquema → <code>['data', 'usage', 'model']</code>.</td></tr>
			<tr><td><code>nfAI::text($selector, $sistema, $mensaje, $opciones)</code></td><td>Respuesta en texto → <code>['text', 'usage', 'model']</code>.</td></tr>
			<tr><td><code>nfAI::provider($selector)</code></td><td>Proveedor resuelto, con <code>'model'</code> elegido.</td></tr>
			<tr><td><code>nfAI::providers()</code> / <code>nfAI::models($p)</code></td><td>Proveedores configurados / modelos permitidos de uno.</td></tr>
			<tr><td><code>nfAI::effortFor($p, $nivel)</code></td><td>Nivel de esfuerzo que se enviará a ese proveedor.</td></tr>
			<tr><td><code>nfAI::file($adjunto)</code></td><td>Normaliza y valida un adjunto (lo usan <code>json()</code>/<code>text()</code>).</td></tr>
		</tbody>
	</table>
	<table class="table compact striped">
		<thead><tr><th>Opción</th><th>Valor</th></tr></thead>
		<tbody>
			<tr><td><code>effort</code></td><td><code>low</code>, <code>medium</code>, <code>high</code>, <code>xhigh</code>, <code>max</code>; <code>''</code> = el del proveedor.</td></tr>
			<tr><td><code>files</code> / <code>images</code></td><td>Lista de rutas, data URI o <code>['data' =&gt; bytes, 'name' =&gt; …]</code>.</td></tr>
			<tr><td><code>max_tokens</code></td><td>Tokens de salida máximos (incluye el razonamiento en varios proveedores).</td></tr>
			<tr><td><code>timeout</code></td><td>Segundos (5–600).</td></tr>
			<tr><td><code>model</code></td><td>Modelo sin revisar la lista; prefiera el selector <code>'id:modelo'</code>.</td></tr>
			<tr><td><code>name</code></td><td>Nombre del esquema (solo <code>json()</code>, OpenAI).</td></tr>
		</tbody>
	</table>

	<h3>Llaves</h3>
	<p>Las llaves escritas en Admin → IA se guardan en <code>configs</code> cifradas con AES-256-GCM, con <code>ai_key</code> de <code>includes/config.php</code> (32 bytes en base64; sin ella el panel no acepta llaves). Así un respaldo de la base no basta para usarlas. Si se pierde o cambia <code>ai_key</code>, hay que volver a escribirlas. También puede escribir <code>env:NOMBRE_VARIABLE</code> para leerla del entorno de PHP-FPM sin guardarla.</p>
	<?= docCode(<<<'PHP'
// includes/config.php, bloque del dominio
'ai_key' => '…',     // php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
PHP) ?>
	<p>Sin proveedores configurados se usa, como antes, <code>anthropic_api_key</code> de <code>config.php</code> (o <code>ANTHROPIC_API_KEY</code>) con <code>claude-opus-5-5</code>.</p>

	<h3>Datos que salen del servidor</h3>
	<p>Lo que se envía al proveedor (en TablefIA: nombres de campos, valores de muestra y la pregunta) sale del servidor hacia ese servicio. Para datos que no deben salir use un modelo local (Ollama, LM Studio, vLLM) en el mismo servidor o en la red interna.</p>
</div>
