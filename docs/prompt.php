<?php
require 'common.php';

// Demostración: las primeras tablas de Admin → nftables, solo lectura. Sin tablas (o sin permiso), conversación simple.
$tablas = [];
if (nfPrompt::allowed(['admins', 'nftables'])) {
	foreach ($m->{$config['sitedb']}->nftables->find([], ['projection' => ['nfcollection' => 1, 'nffields' => 1], 'limit' => 5]) as $t) {
		if (nfTableSchema::validCollection($t['nfcollection'] ?? null) && nfTableSchema::normalizeFields($t['nffields'] ?? []) !== []) {
			$tablas[$t['nfcollection']] = ['read'];
		}
	}
}
$asistente = new nfPrompt(['id' => 'demoprompt', 'tables' => $tablas]);
?>
<div class="container">
	<?= docHeader('Prompt con IA y dictado', '<code>nfPrompt</code> es una caja para hablar con la IA de <a href="ai.php">Admin → IA</a>, escribiendo o dictando. Con <code>tables</code> también consulta las <a href="nftables.php">nftables</a> y propone altas, cambios y bajas que el usuario confirma.') ?>

	<h3>Ejemplo</h3>
	<p><?= $tablas === []
		? 'Aquí solo conversa: para que consulte datos entre como administrador y defina una tabla en <a href="/admin/nftables/">Admin → nftables</a>.'
		: 'Puede consultar (solo lectura): <b>' . htmlspecialchars(implode(', ', array_keys($tablas))) . '</b>.' ?> Cada mensaje consume tokens del proveedor.</p>
	<?= $asistente ?>

	<h3>Uso</h3>
	<?= docCode(<<<'PHP'
echo new nfPrompt(['id' => 'asistente']);            // solo conversación

echo new nfPrompt([
    'id' => 'ventas',
    'tables' => [                                    // tablas de Admin → nftables
        'clientes' => ['read', 'create', 'update'],
        'productos' => ['read'],
        'pedidos' => [
            'actions' => ['read', 'create'],
            'match' => ['empresa' => toMongoId($empresaId)],   // siempre se aplica; al crear se guarda
        ],
    ],
    'instructions' => 'Los importes son en pesos. "Venta" significa estado pagado.',
    'groups' => ['ventas'],                          // quién puede usarlo
]);
PHP) ?>
	<p>Con eso el usuario puede dictar «da de alta a Luis Peña, de Saltillo» o «¿cuánto compró cada cliente este mes?».</p>

	<h3>Opciones</h3>
	<table class="table striped compact">
		<thead><tr><th>Opción</th><th>Por defecto</th><th></th></tr></thead>
		<tbody>
			<tr><td><code>tables</code></td><td><code>[]</code></td><td>Tablas y acciones: <code>read</code>, <code>create</code>, <code>update</code>, <code>delete</code>. Solo el nombre = <code>read</code>. Para que la IA relacione un <code>Select</code> con otra tabla, incluya también esa tabla con <code>read</code>.</td></tr>
			<tr><td><code>groups</code></td><td><code>admins</code>, <code>nftables</code></td><td>Grupos que pueden usarlo (basta uno). <code>[]</code> = cualquier usuario con sesión; es lo predeterminado sin <code>tables</code>.</td></tr>
			<tr><td><code>instructions</code></td><td></td><td>Contexto del negocio.</td></tr>
			<tr><td><code>provider</code>, <code>effort</code></td><td>los de Admin → IA</td><td>Selector <code>'id'</code> o <code>'id:modelo'</code> y esfuerzo de razonamiento.</td></tr>
			<tr><td><code>ratelimit</code></td><td><code>[30, 3600]</code></td><td>Mensajes por usuario y segundos.</td></tr>
			<tr><td><code>maxsteps</code></td><td>5</td><td>Llamadas a la IA por mensaje: consultar, corregir y responder.</td></tr>
			<tr><td><code>dictation</code>, <code>speak</code></td><td><code>true</code></td><td>Botones para dictar y para escuchar la respuesta (ver <a href="speech.php">Voz</a>).</td></tr>
			<tr><td><code>lang</code></td><td><code>es-MX</code></td><td>Idioma del dictado y la lectura.</td></tr>
			<tr><td><code>caption</code>, <code>placeholder</code></td><td></td><td>Textos.</td></tr>
		</tbody>
	</table>

	<h3>Eventos</h3>
	<?= docCode(<<<'JS'
$('#ventas_nfprompt').on('nfprompt:applied', function (e, cambios) {   // [{op, tabla, id}, ...]
    datatables['pedidos'].clearPipeline();
    datatables['pedidos'].draw();
});
// 'nfprompt:answer' entrega {answer, table: {columns, rows, truncated}, operations, model, usage}
JS, 'javascript') ?>

	<h3>Seguridad</h3>
	<ul>
		<li>La IA nunca escribe por su cuenta: propone, el usuario ve campo por campo qué cambia y confirma. La propuesta vive en el servidor 30 minutos y se usa una vez; si el registro cambió mientras tanto, se rechaza.</li>
		<li>Las consultas son de solo lectura, con las mismas validaciones que <a href="tablefia.php">TablefIA</a>, el <code>match</code> obligatorio y solo los campos declarados en la tabla. Los campos cuyo nombre contiene <code>password</code>, <code>token</code>, <code>hash</code>, etc. no se envían.</li>
		<li>Los datos se validan con las reglas de la nftable (requerido, patrón, rango, opciones, que exista el registro relacionado). Archivos, mapas, HTML y campos de solo lectura no se pueden escribir así.</li>
		<li>Los registros consultados se envían al proveedor de IA. Con datos sensibles use un modelo local o no publique esa tabla.</li>
		<li>Para modificar o borrar, la IA debe consultar el registro en ese mismo mensaje, y la confirmación dice cuál es. Revíselo antes de confirmar: el modelo puede equivocarse.</li>
		<li>Con modelos locales pequeños (probado con <code>qwen3:8b</code> en Ollama) use el modo JSON «objeto» en Admin → IA y <code>'effort' => 'none'</code>: con «esquema» escribía consultas inválidas y, sin tarjeta gráfica, razonar agotaba el tiempo de espera. Cada mensaje requiere varias llamadas.</li>
		<li>La conversación se guarda solo en la sesión y se reinicia al recargar la página.</li>
	</ul>
	<p>Para que otros sistemas usen las mismas tablas, vea <a href="api.php#nftables">API de nftables</a>.</p>
</div>
