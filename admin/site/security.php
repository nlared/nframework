<?php
require '../common2.php';

$db = $m->{$config['sitedb']};
$dataset = new dataset([
	'collection' => $db->configs,
	'_id' => 'site',
	'simpleid' => true,
	'nameprefix' => 'data',
]);

$nfFileTrustedProxies = nfConfigList($config->fileValue('trusted_proxies'));
$trustedProxies = new textarea([
	'dataset' => &$dataset,
	'field' => 'trusted_proxies',
	'caption' => 'Proxies de confianza',
	'placeholder' => "203.0.113.10\n173.245.48.0/20",
]);
$allowedRedirectHosts = new textarea([
	'dataset' => &$dataset,
	'field' => 'allowed_redirect_hosts',
	'caption' => 'Dominios externos para redirigir tras el login',
	'placeholder' => "sso.ejemplo.com\nportal.ejemplo.com",
]);

/**
 * Valida las listas antes de guardar; devuelve el mensaje de error o ''.
 *
 * @param array<string, mixed> $data
 * @return string
 */
function securityListsError(array $data): string
{
	foreach (nfConfigList($data['trusted_proxies'] ?? '') as $proxy) {
		[$address, $bits] = array_pad(explode('/', $proxy, 2), 2, null);
		$isV6 = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		if (!filter_var($address, FILTER_VALIDATE_IP) || ($bits !== null && (!ctype_digit($bits) || (int) $bits > ($isV6 ? 128 : 32)))) {
			return 'Proxy de confianza inválido: ' . htmlspecialchars($proxy);
		}
		if ($bits !== null && (int) $bits < 8) {
			return 'El rango ' . htmlspecialchars($proxy) . ' es demasiado amplio: cualquiera podría falsificar su IP.';
		}
	}
	foreach (nfConfigList($data['allowed_redirect_hosts'] ?? '') as $host) {
		if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $host)) {
			return 'Dominio inválido: ' . htmlspecialchars($host) . ' (escriba solo el dominio, sin https:// ni rutas).';
		}
	}
	return '';
}

// Duraciones de un bloqueo manual, en segundos (0 = sin vencimiento).
$duraciones = ['3600' => '1 hora', '86400' => '24 horas', '604800' => '7 días', '2592000' => '30 días', '0' => 'Sin vencimiento'];

if ($nframework->isAjax()) {
	$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
	if (!csrfValidate()) {
		$result = ['error' => 'El formulario caducó, recargue la página.'];
	} elseif ($op === 'save') {
		$listsError = securityListsError(is_array($_POST['data'] ?? null) ? $_POST['data'] : []);
		$result = ['error' => $listsError !== '' ? $listsError : $dataset->save()];
	} elseif ($op === 'blockip') {
		$ipBloquear = trim(is_string($_POST['ip'] ?? null) ? $_POST['ip'] : '');
		$duracion = is_string($_POST['duration'] ?? null) && isset($duraciones[$_POST['duration']]) ? (int) $_POST['duration'] : 86400;
		if (!filter_var($ipBloquear, FILTER_VALIDATE_IP)) {
			$result = ['error' => 'Escriba una IP válida (IPv4 o IPv6).'];
		} elseif ($ipBloquear === $ip) {
			$result = ['error' => 'Es su propia IP: perdería el acceso al sitio.'];
		} else {
			// Una sola entrada por IP: include.php la compara con ip y lee end como UTCDateTime.
			$db->configs->updateOne(['_id' => 'site'], ['$pull' => ['security_ip_blacklist' => ['ip' => $ipBloquear]]]);
			$entrada = ['ip' => $ipBloquear];
			if ($duracion > 0) {
				$entrada['end'] = new MongoDB\BSON\UTCDateTime((time() + $duracion) * 1000);
			}
			$db->configs->updateOne(['_id' => 'site'], ['$push' => ['security_ip_blacklist' => $entrada]], ['upsert' => true]);
			nfCacheForget('configs');
			$result = ['error' => false, 'js' => 'location.reload();'];
		}
	} elseif ($op === 'unblockip') {
		$ipDesbloquear = is_string($_POST['ip'] ?? null) ? $_POST['ip'] : '';
		$db->configs->updateOne(['_id' => 'site'], ['$pull' => ['security_ip_blacklist' => ['ip' => $ipDesbloquear]]]);
		nfCacheForget('configs');
		$result = ['error' => false];
	} elseif ($op === 'togglerule' || $op === 'deleterule') {
		$ruleId = is_string($_POST['_id'] ?? null) ? $_POST['_id'] : '';
		if (!isValidObjectId($ruleId)) {
			$result = ['error' => 'Regla inválida.'];
		} elseif ($op === 'togglerule') {
			$db->nfsecurityrules->updateOne(['_id' => toMongoId($ruleId)], ['$set' => ['enabled' => ($_POST['enabled'] ?? '') === 'true']]);
			nfCacheForget('securityrules');
			$result = ['error' => false];
		} else {
			$db->nfsecurityrules->deleteOne(['_id' => toMongoId($ruleId)]);
			nfCacheForget('securityrules');
			$result = ['error' => false];
		}
	} elseif ($op === 'loaddefaults') {
		// Reglas de bots comunes (security_rules.json); las que ya existen con el mismo nombre se reemplazan.
		$recomendadas = json_decode((string) file_get_contents(__DIR__ . '/security_rules.json'), true);
		foreach ($recomendadas['rules'] ?? [] as $r) {
			$db->nfsecurityrules->updateOne(
				['name' => $r['name']],
				['$set' => ['name' => $r['name'], 'enabled' => (bool) $r['enabled'], 'rule' => json_encode($r['query'])]],
				['upsert' => true]
			);
		}
		nfCacheForget('securityrules');
		$result = ['error' => false, 'js' => 'location.reload();'];
	} else {
		$result = ['error' => 'Operación desconocida.'];
	}
	return;
}

$nframework->usecommon = true;
$nframework->metas['title'] = 'Seguridad';

// IPs bloqueadas (leídas de la base, no de la caché de $config). Las vencidas se quitan solas en include.php.
$siteDoc = $db->configs->findOne(['_id' => 'site'], ['projection' => ['security_ip_blacklist' => 1]]);
$bloqueadas = [];
foreach ($siteDoc->security_ip_blacklist ?? [] as $b) {
	$end = $b['end'] ?? null;
	$bloqueadas[] = [
		'ip' => (string) ($b['ip'] ?? ''),
		'end' => $end instanceof MongoDB\BSON\UTCDateTime ? $end->toDateTime()->getTimestamp() : null,
		'invalid' => $end !== null && $end !== '' && !$end instanceof MongoDB\BSON\UTCDateTime,
	];
}
usort($bloqueadas, fn($a, $b) => ($a['end'] ?? PHP_INT_MAX) <=> ($b['end'] ?? PHP_INT_MAX));

$reglas = [];
foreach ($db->nfsecurityrules->find([], ['sort' => ['name' => 1]]) as $r) {
	$reglas[] = [
		'id' => (string) $r->_id,
		'name' => (string) ($r->name ?? ''),
		'rule' => (string) ($r->rule ?? ''),
		'enabled' => !empty($r->enabled),
	];
}
$reglasActivas = count(array_filter($reglas, fn($r) => $r['enabled']));

// Eventos de seguridad: peticiones bloqueadas (lista negra, CSRF, reglas) y las que coinciden con una regla activa.
$events = [
	['status_code' => 403],
	['block_reason' => ['$nin' => ['', null]]],
	['csrf_rejected' => true],
];
foreach ($reglas as $r) {
	$query = $r['enabled'] ? json_decode($r['rule'], true) : null;
	if (is_array($query) && $query !== []) {
		$events[] = fixSingleQuery($query);
	}
}
$rangos = ['900' => '15 min', '3600' => '1 hora', '86400' => '24 horas', '604800' => '7 días', '2592000' => '30 días'];
$range = is_string($_GET['range'] ?? null) && isset($rangos[$_GET['range']]) ? (int) $_GET['range'] : 86400;

// Las celdas de DataTables son HTML: todo lo que viene del visitante (ruta, agente, motivo) se escapa.
$esc = "\$('<i>').text(data == null ? '' : data).html().replace(/\"/g, '&quot;')";
$eventsTable = new Table();
$eventsTable->Ajax([
	'id' => 'table_suspicious',
	'db' => $config['sitedb'],
	'collection' => 'nfuristats',
	'header' => '<th>Fecha</th><th>IP</th><th>Ruta</th><th>Motivo</th><th>Código</th><th>Agente</th>',
	'order' => [[0, 'desc']],
	'columns' => ['created_at', 'ip', 'path', 'block_reason', 'status_code', 'agent'],
	'columnDefs' => [
		'0' => ['render' => "type === 'display' && data ? new Date(data).toLocaleString('es-MX', {dateStyle: 'short', timeStyle: 'medium'}) : data"],
		'1' => ['render' => "type === 'display' ? '<code>' + $esc + '</code>' : data"],
		'2' => ['render' => "type === 'display' ? '<span class=\"nf-sec-clip\" title=\"' + $esc + '\">' + $esc + '</span>' : data"],
		'3' => ['render' => "type === 'display' ? (data ? $esc : '<span class=\"nf-muted\">coincide con una regla</span>') : data"],
		'4' => ['render' => "type === 'display' ? $esc : data"],
		'5' => ['render' => "type === 'display' ? '<span class=\"nf-sec-clip\" title=\"' + $esc + '\">' + $esc + '</span>' : data"],
	],
	'pipeline' => [
		['$match' => [
			'$or' => $events,
			'created_at' => ['$gt' => new MongoDB\BSON\UTCDateTime((time() - $range) * 1000)],
		]],
		['$sort' => ['created_at' => -1]],
	],
]);

$token = csrfToken((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
$ventana = (int) ($config['windowSeconds'] ?? 900);
?>
<div class="container nf-sec py-6">
	<header class="nf-sec-head">
		<div>
			<div class="nf-eyebrow">Administración</div>
			<h1 class="nf-sec-title">Seguridad</h1>
			<p class="nf-muted m-0">Proxies, redirecciones, IPs bloqueadas y reglas que detectan peticiones sospechosas.</p>
		</div>
	</header>

	<nav class="nf-sec-nav" aria-label="Secciones">
		<a href="#red">Proxies y redirecciones</a>
		<a href="#ips">IPs bloqueadas <span class="nf-sec-badge"><?= count($bloqueadas) ?></span></a>
		<a href="#reglas">Reglas <span class="nf-sec-badge"><?= $reglasActivas ?>/<?= count($reglas) ?></span></a>
		<a href="#eventos">Eventos</a>
	</nav>

	<section class="nf-card nf-sec-card" id="red">
		<h2>Proxies y redirecciones</h2>
		<?= secureform() ?>
		<div class="nf-sec-fields">
			<div>
				<?= $trustedProxies ?>
				<p class="nf-sec-help">
					Una IP o rango CIDR por línea. Solo si el proxy (Nginx, Cloudflare, balanceador) llega desde una IP pública;
					las redes privadas y <code>127.0.0.1</code> ya son de confianza. Sin esto todos los visitantes aparecen con la IP del proxy.
				</p>
				<div class="nf-sec-diag">
					<div><span class="nf-muted">Esta petición llegó desde</span> <code><?= htmlspecialchars($_SERVER['REMOTE_ADDR'] ?? '') ?></code></div>
					<?php if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) { ?>
						<div><span class="nf-muted">X-Forwarded-For</span> <code><?= htmlspecialchars($_SERVER['HTTP_X_FORWARDED_FOR']) ?></code></div>
						<div><span class="nf-muted">IP detectada del cliente</span> <code><?= htmlspecialchars($ip) ?></code>
							<?= $nfTrustedProxy
								? '<span class="nf-sec-pill is-ok"><span class="mif-checkmark"></span> proxy de confianza</span>'
								: '<span class="nf-sec-pill is-bad"><span class="mif-warning"></span> proxy no confiable: se ignora X-Forwarded-For</span>' ?>
						</div>
					<?php } else { ?>
						<div class="nf-muted">Sin cabecera X-Forwarded-For: no hay proxy delante.</div>
					<?php } ?>
					<?php if ($nfFileTrustedProxies) { ?>
						<div><span class="nf-muted">Definidos en config.php (no editables aquí)</span> <code><?= htmlspecialchars(implode(', ', $nfFileTrustedProxies)) ?></code></div>
					<?php } ?>
				</div>
			</div>
			<div>
				<?= $allowedRedirectHosts ?>
				<p class="nf-sec-help">
					Uno por línea. Solo para inicio de sesión entre sitios (<code>?login_redirect=</code> … <code>?uid=</code>).
					Las rutas del propio sitio y el dominio de la URL pública siempre están permitidos; cualquier otro destino se redirige a <code>/</code>.
				</p>
			</div>
		</div>
		<div class="nf-sec-actions">
			<button class="button primary secureop" value="save"><span class="mif-floppy-disk"></span>&nbsp;Guardar</button>
		</div>
		</form>
	</section>

	<section class="nf-card nf-sec-card" id="ips">
		<div class="nf-sec-card-head">
			<h2>IPs bloqueadas</h2>
			<span class="nf-muted">Reciben 403 en todo el sitio.</span>
		</div>
		<p class="nf-sec-help mt-0">
			Además de las que agregue aquí, una IP que hace más de 10 peticiones que coinciden con una regla activa en
			<?= round($ventana / 60) ?> minutos se bloquea sola durante ese mismo tiempo.
		</p>
		<form class="nf-sec-block" id="nfBlockForm">
			<label>IP
				<input type="text" name="ip" required placeholder="203.0.113.7" inputmode="decimal" autocomplete="off" data-nf-noautofill>
			</label>
			<label>Duración
				<select name="duration">
					<?php foreach ($duraciones as $s => $txt) { ?>
						<option value="<?= $s ?>" <?= $s === '86400' ? 'selected' : '' ?>><?= $txt ?></option>
					<?php } ?>
				</select>
			</label>
			<button class="button alert" type="submit"><span class="mif-block"></span>&nbsp;Bloquear</button>
		</form>
		<?php if (!$bloqueadas) { ?>
			<p class="nf-sec-empty">No hay IPs bloqueadas.</p>
		<?php } else { ?>
			<ul class="nf-sec-list">
				<?php foreach ($bloqueadas as $b) { ?>
					<li>
						<code class="nf-sec-ip"><?= htmlspecialchars($b['ip']) ?></code>
						<span class="nf-sec-when" <?= $b['end'] ? 'data-end="' . $b['end'] . '"' : '' ?>>
							<?php if ($b['invalid']) { ?>
								<span class="nf-sec-pill is-bad">fecha inválida: desbloquee y vuelva a bloquear</span>
							<?php } elseif ($b['end']) { ?>
								hasta <?= htmlspecialchars(date('d/m/Y H:i', $b['end'])) ?>
							<?php } else { ?>
								<span class="nf-sec-pill">sin vencimiento</span>
							<?php } ?>
						</span>
						<button type="button" class="button small" data-unblock="<?= htmlspecialchars($b['ip']) ?>">Desbloquear</button>
					</li>
				<?php } ?>
			</ul>
		<?php } ?>
	</section>

	<section class="nf-card nf-sec-card" id="reglas">
		<div class="nf-sec-card-head">
			<h2>Reglas de detección</h2>
			<div class="nf-sec-card-tools">
				<a href="#reglas" class="button small" id="nfLoadDefaults"><span class="mif-download"></span>&nbsp;Cargar recomendadas</a>
				<a href="rule.php" class="button small primary"><span class="mif-plus"></span>&nbsp;Nueva regla</a>
			</div>
		</div>
		<p class="nf-sec-help mt-0">Una petición que coincide con una regla activa cuenta como sospechosa y aparece en Eventos.</p>
		<?php if (!$reglas) { ?>
			<p class="nf-sec-empty">No hay reglas. «Cargar recomendadas» agrega las de bots comunes, desactivadas.</p>
		<?php } else { ?>
			<ul class="nf-sec-list nf-sec-rules">
				<?php foreach ($reglas as $r) { ?>
					<li>
						<label class="nf-sec-switch" title="<?= $r['enabled'] ? 'Desactivar' : 'Activar' ?>">
							<input type="checkbox" data-toggle-rule="<?= $r['id'] ?>" <?= $r['enabled'] ? 'checked' : '' ?> aria-label="Regla <?= htmlspecialchars($r['name']) ?> activa">
							<span></span>
						</label>
						<a class="nf-sec-rule" href="rule.php?_id=<?= urlencode($r['id']) ?>">
							<b><?= $r['name'] !== '' ? htmlspecialchars($r['name']) : '<i class="nf-muted">Sin nombre</i>' ?></b>
							<code title="<?= htmlspecialchars($r['rule']) ?>"><?= htmlspecialchars($r['rule'] !== '' ? $r['rule'] : 'sin condición') ?></code>
						</a>
						<button type="button" class="nf-sec-icon" data-delete-rule="<?= $r['id'] ?>" data-name="<?= htmlspecialchars($r['name']) ?>"
							title="Borrar regla" aria-label="Borrar la regla <?= htmlspecialchars($r['name']) ?>"><span class="mif-bin"></span></button>
					</li>
				<?php } ?>
			</ul>
		<?php } ?>
	</section>

	<section class="nf-card nf-sec-card" id="eventos">
		<div class="nf-sec-card-head">
			<h2>Eventos de seguridad</h2>
			<div class="nf-sec-seg" role="group" aria-label="Periodo">
				<?php foreach ($rangos as $s => $txt) { ?>
					<a href="?range=<?= $s ?>#eventos" class="<?= (int) $s === $range ? 'is-on' : '' ?>" <?= (int) $s === $range ? 'aria-current="true"' : '' ?>><?= $txt ?></a>
				<?php } ?>
			</div>
		</div>
		<p class="nf-sec-help mt-0">Peticiones rechazadas (403, lista negra, CSRF) y las que coinciden con una regla activa.</p>
		<div class="nf-sec-table"><?= $eventsTable ?></div>
	</section>
</div>

<style>
	.nf-sec { max-width: 1100px; }
	.nf-sec section, .nf-sec header, .nf-sec nav { margin-left: 0; margin-right: 0; }
	.nf-sec form > * { min-width: 0; }
	.nf-sec-head { margin-bottom: 1rem; }
	.nf-sec-title { font-size: 1.75rem; font-weight: 650; margin: .15rem 0 .25rem; line-height: 1.2; }
	.nf-sec h2 { font-size: 1.05rem; font-weight: 600; margin: 0 0 .75rem; }
	.nf-sec-nav { display: flex; flex-wrap: wrap; gap: .25rem; margin-bottom: 1rem; position: sticky; top: 0; z-index: 3; padding: .4rem 0;
		background: color-mix(in srgb, var(--nf-surface-2) 92%, transparent); backdrop-filter: blur(4px); }
	.nf-sec-nav a { padding: .35rem .75rem; border-radius: 999px; color: var(--nf-muted); text-decoration: none; font-size: .9rem; border: 1px solid transparent; }
	.nf-sec-nav a:hover { color: var(--nf-ink); border-color: var(--nf-line); background: var(--nf-surface); }
	.nf-sec-badge { display: inline-block; min-width: 1.4rem; padding: 0 .35rem; margin-left: .2rem; border-radius: 999px; font-size: .75rem; text-align: center;
		background: var(--nf-surface); border: 1px solid var(--nf-line); color: var(--nf-ink); font-variant-numeric: tabular-nums; }
	.nf-sec-card { margin-bottom: 1rem; scroll-margin-top: 3.5rem; }
	.nf-sec-card-head { display: flex; justify-content: space-between; align-items: center; gap: .75rem; flex-wrap: wrap; margin-bottom: .5rem; }
	.nf-sec-card-head h2 { margin: 0; }
	.nf-sec-card-tools { display: flex; gap: .5rem; flex-wrap: wrap; }
	.nf-sec-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr)); gap: 1rem 1.5rem; }
	.nf-sec-help { font-size: .85rem; color: var(--nf-muted); margin: .35rem 0 0; }
	.nf-sec-diag { margin-top: .75rem; padding: .6rem .75rem; border-radius: var(--nf-radius-sm); background: var(--nf-surface-2); font-size: .85rem;
		display: flex; flex-direction: column; gap: .3rem; overflow-wrap: anywhere; }
	.nf-sec-pill { display: inline-flex; align-items: center; gap: .25rem; padding: .05rem .5rem; border-radius: 999px; font-size: .75rem;
		border: 1px solid var(--nf-line); color: var(--nf-muted); }
	.nf-sec-pill.is-ok { color: var(--nf-success); border-color: color-mix(in srgb, var(--nf-success) 40%, var(--nf-line)); }
	.nf-sec-pill.is-bad { color: var(--nf-danger); border-color: color-mix(in srgb, var(--nf-danger) 40%, var(--nf-line)); }
	.nf-sec-actions { display: flex; justify-content: flex-end; margin-top: 1rem; }
	.nf-sec-block { display: flex; flex-wrap: wrap; align-items: flex-end; gap: .75rem; margin: .75rem 0; flex-direction: row !important; }
	.nf-sec-block label { display: flex; flex-direction: column; gap: .2rem; font-size: .8rem; color: var(--nf-muted); }
	.nf-sec-block input, .nf-sec-block select { padding: .4rem .6rem; border: 1px solid var(--nf-line-strong); border-radius: var(--nf-radius-sm);
		background: var(--nf-surface); color: var(--nf-ink); min-width: 12rem; font-size: .95rem; }
	.nf-sec-block input:focus, .nf-sec-block select:focus { outline: none; box-shadow: var(--nf-ring); border-color: var(--nf-accent); }
	.nf-sec-list { list-style: none; margin: 0; padding: 0; }
	.nf-sec-list li { display: flex; align-items: center; gap: .75rem; padding: .55rem 0; border-top: 1px solid var(--nf-line); flex-wrap: wrap; }
	.nf-sec-ip { font-size: .95rem; min-width: 10rem; }
	.nf-sec-when { flex: 1; color: var(--nf-muted); font-size: .9rem; }
	.nf-sec-empty { color: var(--nf-muted); padding: 1rem 0 .25rem; margin: 0; }
	.nf-sec-rules li { flex-wrap: nowrap; }
	.nf-sec-rule { flex: 1; min-width: 0; display: flex; flex-direction: column; color: var(--nf-ink); text-decoration: none; padding: .15rem .35rem; border-radius: var(--nf-radius-sm); }
	.nf-sec-rule:hover { background: var(--nf-surface-2); color: var(--nf-ink); }
	.nf-sec-rule code { font-size: .78rem; color: var(--nf-muted); background: none; padding: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	.nf-sec-icon { flex: none; width: 2.25rem; height: 2.25rem; display: grid; place-items: center; border: 1px solid transparent; border-radius: var(--nf-radius-sm);
		background: transparent; color: var(--nf-muted); cursor: pointer; }
	.nf-sec-icon:hover { color: var(--nf-danger); border-color: color-mix(in srgb, var(--nf-danger) 35%, var(--nf-line)); }
	.nf-sec-switch { flex: none; position: relative; width: 2.4rem; height: 1.35rem; cursor: pointer; }
	.nf-sec-switch input { position: absolute; opacity: 0; inset: 0; margin: 0; cursor: pointer; }
	.nf-sec-switch span { position: absolute; inset: 0; border-radius: 999px; background: var(--nf-line-strong); transition: background .15s var(--nf-ease); }
	.nf-sec-switch span::after { content: ''; position: absolute; top: 2px; left: 2px; width: calc(1.35rem - 4px); height: calc(1.35rem - 4px); border-radius: 50%;
		background: #fff; box-shadow: 0 1px 2px rgba(0, 0, 0, .25); transition: transform .15s var(--nf-ease); }
	.nf-sec-switch input:checked + span { background: var(--nf-accent); }
	.nf-sec-switch input:checked + span::after { transform: translateX(1.05rem); }
	.nf-sec-switch input:focus-visible + span { box-shadow: var(--nf-ring); }
	.nf-sec-seg { display: inline-flex; flex-wrap: wrap; padding: 3px; gap: 2px; border: 1px solid var(--nf-line); border-radius: var(--nf-radius); background: var(--nf-surface-2); }
	.nf-sec-seg a { padding: .25rem .65rem; border-radius: var(--nf-radius-sm); color: var(--nf-muted); text-decoration: none; font-size: .85rem; }
	.nf-sec-seg a:hover { color: var(--nf-ink); }
	.nf-sec-seg a.is-on { background: var(--nf-surface); color: var(--nf-ink); font-weight: 600; box-shadow: var(--nf-shadow); }
	.nf-sec-table { overflow-x: auto; }
	.nf-sec-clip { display: inline-block; max-width: 22rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }
	@media (max-width: 520px) {
		.nf-sec-title { font-size: 1.4rem; }
		.nf-sec-block label, .nf-sec-block input, .nf-sec-block select, .nf-sec-block .button { width: 100%; }
		.nf-sec-clip { max-width: 12rem; }
	}
</style>

<script>
	(function() {
		const token = <?= json_encode($token) ?>;

		function post(data) {
			return $.ajax({url: location.pathname, method: 'POST', dataType: 'json', data: Object.assign({CSRFToken: token}, data)})
				.then((res) => {
					if (res && res.error) {
						Swal.fire({icon: 'error', title: 'No se pudo completar', html: res.error});
						return $.Deferred().reject();
					}
					return res;
				}, () => {
					Swal.fire({icon: 'error', title: 'No se pudo completar', text: 'Error de comunicación con el servidor.'});
					return $.Deferred().reject();
				});
		}

		function confirmar(title, text, ok) {
			return Swal.fire({
				title, text, icon: 'warning', showCancelButton: true, focusCancel: true,
				confirmButtonText: ok, cancelButtonText: 'Cancelar',
				confirmButtonColor: getComputedStyle(document.body).getPropertyValue('--nf-danger').trim() || '#d33a3a',
			}).then((r) => r.isConfirmed);
		}

		document.getElementById('nfBlockForm').addEventListener('submit', (e) => {
			e.preventDefault();
			const f = e.currentTarget;
			post({op: 'blockip', ip: f.ip.value.trim(), duration: f.duration.value}).then(() => location.reload());
		});

		document.querySelectorAll('[data-unblock]').forEach((btn) => btn.addEventListener('click', () => {
			post({op: 'unblockip', ip: btn.dataset.unblock}).then(() => {
				btn.closest('li').remove();
				toast('IP desbloqueada');
			});
		}));

		document.querySelectorAll('[data-toggle-rule]').forEach((chk) => chk.addEventListener('change', () => {
			post({op: 'togglerule', _id: chk.dataset.toggleRule, enabled: chk.checked ? 'true' : 'false'})
				.then(() => toast(chk.checked ? 'Regla activada' : 'Regla desactivada'), () => {
					chk.checked = !chk.checked;
				});
		}));

		document.querySelectorAll('[data-delete-rule]').forEach((btn) => btn.addEventListener('click', () => {
			confirmar('¿Borrar la regla?', `Se borrará «${btn.dataset.name || 'sin nombre'}». No se puede deshacer.`, 'Borrar')
				.then((ok) => ok && post({op: 'deleterule', _id: btn.dataset.deleteRule}).then(() => {
					btn.closest('li').remove();
					toast('Regla borrada');
				}));
		}));

		document.getElementById('nfLoadDefaults').addEventListener('click', (e) => {
			e.preventDefault();
			confirmar('¿Cargar las reglas recomendadas?', 'Se agregan las reglas de bots comunes; las que ya existen con el mismo nombre se reemplazan.', 'Cargar')
				.then((ok) => ok && post({op: 'loaddefaults'}).then(() => location.reload()));
		});
	})();
</script>
