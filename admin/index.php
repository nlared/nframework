<?php
require 'common2.php';

/*
 * Panel de bienvenida de Admin: resumen del sitio (tráfico, usuarios, seguridad, trabajos), avisos que piden
 * atención y accesos a cada sección. Solo consultas baratas y en caché; el diagnóstico completo del servidor
 * (programas, permisos, extensiones) está en /admin/system/.
 */
$nframework->metas['title'] = 'Panel de administración';
$db = $m->{$config['sitedb']};
$tz = date_default_timezone_get();

$resumen = nfCacheRemember('admin:dashboard:' . $config['sitedb'], 60, function () use ($db, $tz) {
	$hoy = new MongoDB\BSON\UTCDateTime(strtotime('today') * 1000);
	$hace24 = new MongoDB\BSON\UTCDateTime((time() - 86400) * 1000);
	$desde = strtotime('-13 days', strtotime('today'));

	// Peticiones por día de las últimas dos semanas (días en la zona horaria del servidor).
	$dias = [];
	for ($i = 0; $i < 14; $i++) {
		$dias[date('Y-m-d', strtotime("+$i days", $desde))] = 0;
	}
	foreach ($db->nfuristats->aggregate([
		['$match' => ['created_at' => ['$gte' => new MongoDB\BSON\UTCDateTime($desde * 1000)]]],
		['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m-%d', 'date' => '$created_at', 'timezone' => $tz]], 'n' => ['$sum' => 1]]],
	]) as $r) {
		if (isset($dias[$r->_id])) {
			$dias[$r->_id] = (int) $r->n;
		}
	}

	$bloqueos = [
		'$or' => [['status_code' => 403], ['block_reason' => ['$nin' => ['', null]]], ['csrf_rejected' => true]],
		'created_at' => ['$gte' => $hace24],
	];
	$siteDoc = $db->configs->findOne(['_id' => 'site'], ['projection' => ['security_ip_blacklist' => 1]]);

	return [
		'dias' => $dias,
		'hoy' => $db->nfuristats->countDocuments(['created_at' => ['$gte' => $hoy]]),
		'ipsHoy' => count($db->nfuristats->distinct('ip', ['created_at' => ['$gte' => $hoy]])),
		'bloqueos24' => $db->nfuristats->countDocuments($bloqueos),
		'ipsBloqueadas' => count((array) ($siteDoc->security_ip_blacklist ?? [])),
		'usuarios' => $db->users->countDocuments(['username' => ['$ne' => 'guest']]),
		'deshabilitados' => $db->users->countDocuments(['username' => ['$ne' => 'guest'], 'disabled' => ['$in' => [true, 1, '1', 'true']]]),
		'grupos' => $db->usersgroups->countDocuments(),
		'sesiones' => $db->sessions->countDocuments(['last_accessed' => ['$gte' => new MongoDB\BSON\UTCDateTime((time() - 900) * 1000)]]),
		'jobsPendientes' => $db->jobs->countDocuments(['failed_at' => null]),
		'jobsFallidos' => $db->jobs->countDocuments(['failed_at' => ['$ne' => null]]),
		'paginas' => $db->pages->countDocuments(),
	];
});

// Avisos: lo que el administrador debería atender.
$avisos = [];
if (!empty($nfPendientes)) {
	$avisos[] = ['warning', 'mif-cloud-download', $nfPendientes . ' migración(es) de base de datos sin aplicar.', '/admin/update/', 'Aplicar'];
}
if ($resumen['jobsFallidos'] > 0) {
	$avisos[] = ['danger', 'mif-cogs', $resumen['jobsFallidos'] . ' trabajo(s) de la cola fallaron.', '/admin/workers/', 'Revisar'];
}
try {
	$topologia = nfCacheRemember('admin:topology', 300, fn() => nfMongoTopology($m));
	if (empty($topologia['transactions'])) {
		$avisos[] = ['info', 'mif-database', 'MongoDB no admite transacciones (servidor standalone).', '/admin/system/#diag-mongodb', 'Ver cómo'];
	}
} catch (Throwable $e) {
	$avisos[] = ['danger', 'mif-database', 'No se pudo consultar MongoDB: ' . $e->getMessage(), '/admin/system/', 'Diagnóstico'];
}
if (!empty($developermode)) {
	$avisos[] = ['info', 'mif-bug', 'Su usuario está en el grupo developers: los errores se muestran en pantalla.', '/admin/usersgroups/', 'Grupos'];
}

$nombre = '';
foreach (['nombre', 'name'] as $campo) {
	if (is_string($user->$campo ?? null) && trim($user->$campo) !== '') {
		$nombre = trim($user->$campo);
		break;
	}
}
$nombre = $nombre !== '' ? explode(' ', $nombre)[0] : (string) $user->username;
$hora = (int) date('G');
$saludo = $hora < 12 ? 'Buenos días' : ($hora < 19 ? 'Buenas tardes' : 'Buenas noches');
$version = trim((string) @file_get_contents(dirname(__DIR__) . '/VERSION'));
$fecha = (new IntlDateFormatter('es_MX', IntlDateFormatter::FULL, IntlDateFormatter::NONE, $tz))->format(time());

$dias = $resumen['dias'];
$maxDia = max(1, ...array_values($dias));
$total14 = array_sum($dias);

$secciones = [
	'Contenido' => [
		['/admin/pages', 'mif-files-empty', 'Páginas', 'Páginas del CMS, encabezado y pie'],
		['/admin/menus', 'mif-dropdown-menu', 'Menús', 'Navegación del sitio'],
		['/admin/nftables', 'mif-table', 'nftables', 'Tablas editables sin programar'],
		['/admin/filemanager/', 'mif-folder-tree', 'Archivos', 'Explorador de archivos del sitio'],
		['/admin/theme/tconfig.php', 'mif-insert-template', 'Tema', 'Plantilla, colores y logotipo'],
	],
	'Usuarios y acceso' => [
		['/admin/users', 'mif-account', 'Usuarios', 'Cuentas, contraseñas y 2FA'],
		['/admin/usersgroups', 'mif-group', 'Grupos', 'Permisos por grupo'],
		['/admin/push/', 'mif-bell', 'Notificaciones', 'Enviar avisos push a usuarios, grupos o dispositivos'],
		['/admin/site/auths.php', 'mif-user-secret', 'Autenticación', 'Google, Microsoft, Facebook'],
		['/admin/site/security.php', 'mif-security', 'Seguridad', 'Proxies, IPs bloqueadas y reglas'],
	],
	'Sitio' => [
		['/admin/site', 'mif-cog', 'Configuración', 'Datos del sitio, correo e integraciones'],
		['/admin/sat/', 'mif-key', 'SAT', 'CFDI, e.firma y descargas'],
		['/admin/ai/', 'mif-lab', 'IA', 'Proveedores y modelos'],
		['/admin/clamav/', 'mif-bug-control', 'Antivirus', 'Análisis de archivos con ClamAV'],
	],
	'Operación' => [
		['/admin/statistics/', 'mif-charts', 'Estadísticas', 'Tráfico, errores y latencia'],
		['/admin/workers/', 'mif-cogs', 'Workers', 'Colas de trabajos y fallidos'],
		['/admin/system/', 'mif-heartbeat', 'Sistema', 'Diagnóstico del servidor y del framework'],
		['/admin/update/', 'mif-cloud-download', 'Actualizar framework', 'Código, migraciones y Composer de nframework'],
		['/admin/update/project.php', 'mif-github', 'Actualizar proyecto', 'Git y Composer del código de este sitio'],
		['/admin/errorlog', 'mif-bug', 'Registros', 'Errores de PHP del sitio'],
	],
];

$kpis = [
	['Peticiones hoy', number_format($resumen['hoy']), number_format($resumen['ipsHoy']) . ' IPs distintas', '/admin/statistics/'],
	['Sesiones activas', number_format($resumen['sesiones']), 'en los últimos 15 min', null],
	['Usuarios', number_format($resumen['usuarios']), $resumen['deshabilitados'] ? number_format($resumen['deshabilitados']) . ' deshabilitados' : $resumen['grupos'] . ' grupos', '/admin/users'],
	['Bloqueos 24 h', number_format($resumen['bloqueos24']), $resumen['ipsBloqueadas'] . ' IPs en lista negra', '/admin/site/security.php#eventos'],
	['Trabajos en cola', number_format($resumen['jobsPendientes']), $resumen['jobsFallidos'] ? $resumen['jobsFallidos'] . ' fallidos' : 'sin fallidos', '/admin/workers/'],
];
?>
<div class="container nf-dash py-6">
	<header class="nf-dash-head">
		<div>
			<div class="nf-eyebrow">Panel de administración</div>
			<h1 class="nf-dash-title"><?= htmlspecialchars($saludo . ', ' . $nombre) ?></h1>
			<p class="nf-muted m-0">
				<?= htmlspecialchars(ucfirst((string) $fecha)) ?> ·
				<a href="<?= htmlspecialchars((string) ($config['url'] ?? '/')) ?>" target="_blank" rel="noopener"><?= htmlspecialchars(nfSiteHost()) ?> <span class="mif-external"></span></a>
				<?php if ($version !== '') { ?> · nframework <?= htmlspecialchars($version) ?><?php } ?>
			</p>
		</div>
	</header>

	<?php if ($avisos) { ?>
		<section class="nf-dash-alerts" aria-label="Avisos">
			<?php foreach ($avisos as [$tono, $icono, $texto, $url, $accion]) { ?>
				<div class="nf-dash-alert is-<?= $tono ?>">
					<span class="<?= $icono ?>"></span>
					<span class="nf-dash-alert-text"><?= htmlspecialchars($texto) ?></span>
					<a href="<?= htmlspecialchars($url) ?>" class="button small"><?= htmlspecialchars($accion) ?></a>
				</div>
			<?php } ?>
		</section>
	<?php } ?>

	<section class="nf-dash-kpis" aria-label="Resumen">
		<?php foreach ($kpis as [$titulo, $valor, $nota, $url]) { ?>
			<?php $tag = $url ? 'a' : 'div'; ?>
			<<?= $tag ?> class="nf-dash-kpi" <?= $url ? 'href="' . htmlspecialchars($url) . '"' : '' ?>>
				<span><?= htmlspecialchars($titulo) ?></span>
				<b><?= $valor ?></b>
				<small><?= htmlspecialchars($nota) ?></small>
			</<?= $tag ?>>
		<?php } ?>
	</section>

	<section class="nf-card nf-dash-traffic">
		<div class="nf-dash-traffic-head">
			<div>
				<h2>Peticiones de los últimos 14 días</h2>
				<p class="nf-muted m-0"><?= number_format($total14) ?> en total · promedio <?= number_format($total14 / 14) ?> por día</p>
			</div>
			<a href="/admin/statistics/" class="button small">Ver estadísticas</a>
		</div>
		<div class="nf-dash-bars" role="img" aria-label="Peticiones por día de los últimos 14 días">
			<?php foreach ($dias as $dia => $n) {
				$ts = strtotime($dia);
				$etiqueta = date('j', $ts) . ' ' . ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][(int) date('n', $ts) - 1];
				?>
				<div class="nf-dash-bar <?= $dia === date('Y-m-d') ? 'is-today' : '' ?>" title="<?= $etiqueta ?>: <?= number_format($n) ?> peticiones">
					<span class="nf-dash-bar-fill" style="height: <?= $n > 0 ? max(2, round($n / $maxDia * 100, 1)) : 0 ?>%"></span>
					<span class="nf-dash-bar-label"><?= $etiqueta ?></span>
				</div>
			<?php } ?>
		</div>
	</section>

	<?php foreach ($secciones as $grupo => $items) { ?>
		<section class="nf-dash-section">
			<h2><?= htmlspecialchars($grupo) ?></h2>
			<div class="nf-dash-links">
				<?php foreach ($items as [$url, $icono, $titulo, $desc]) { ?>
					<a href="<?= $url ?>" class="nf-dash-link">
						<span class="nf-dash-link-icon"><span class="<?= $icono ?>"></span></span>
						<span class="nf-dash-link-text">
							<b><?= htmlspecialchars($titulo) ?></b>
							<small><?= htmlspecialchars($desc) ?></small>
						</span>
					</a>
				<?php } ?>
			</div>
		</section>
	<?php } ?>
</div>

<style>
	.nf-dash { max-width: 1200px; }
	.nf-dash section, .nf-dash header { margin-left: 0; margin-right: 0; }
	.nf-dash-head { margin-bottom: 1.25rem; }
	.nf-dash-title { font-size: 1.9rem; font-weight: 650; margin: .15rem 0 .3rem; line-height: 1.2; }
	.nf-dash-head a { color: inherit; }
	.nf-dash-head a:hover { color: var(--nf-accent); }
	.nf-dash h2 { font-size: 1rem; font-weight: 600; margin: 0 0 .75rem; }

	.nf-dash-alerts { display: flex; flex-direction: column; gap: .5rem; margin-bottom: 1.25rem; }
	.nf-dash-alert { display: flex; align-items: center; gap: .75rem; padding: .6rem .85rem; border-radius: var(--nf-radius); border: 1px solid var(--nf-line);
		background: var(--nf-surface); }
	.nf-dash-alert > span:first-child { font-size: 1.1rem; }
	.nf-dash-alert-text { flex: 1; min-width: 0; }
	.nf-dash-alert.is-warning { border-color: color-mix(in srgb, var(--nf-warning) 45%, var(--nf-line)); background: color-mix(in srgb, var(--nf-warning) 8%, var(--nf-surface)); }
	.nf-dash-alert.is-warning > span:first-child { color: var(--nf-warning); }
	.nf-dash-alert.is-danger { border-color: color-mix(in srgb, var(--nf-danger) 45%, var(--nf-line)); background: color-mix(in srgb, var(--nf-danger) 7%, var(--nf-surface)); }
	.nf-dash-alert.is-danger > span:first-child { color: var(--nf-danger); }
	.nf-dash-alert.is-info > span:first-child { color: var(--nf-accent); }

	.nf-dash-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
	.nf-dash-kpi { display: flex; flex-direction: column; gap: .15rem; padding: .9rem 1rem; border: 1px solid var(--nf-line); border-radius: var(--nf-radius);
		background: var(--nf-surface); color: var(--nf-ink); text-decoration: none; transition: border-color .15s var(--nf-ease), box-shadow .15s var(--nf-ease); }
	a.nf-dash-kpi:hover { border-color: var(--nf-line-strong); box-shadow: var(--nf-shadow); color: var(--nf-ink); }
	a.nf-dash-kpi:focus-visible { outline: none; box-shadow: var(--nf-ring); }
	.nf-dash-kpi > span { font-size: .8rem; color: var(--nf-muted); }
	.nf-dash-kpi b { font-size: 1.6rem; font-weight: 650; line-height: 1.15; }
	.nf-dash-kpi small { font-size: .8rem; color: var(--nf-muted); }

	.nf-dash-traffic { margin-bottom: 1.5rem; }
	.nf-dash-traffic-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; margin-bottom: 1rem; }
	.nf-dash-traffic-head h2 { margin-bottom: .15rem; }
	.nf-dash-bars { display: grid; grid-template-columns: repeat(14, minmax(0, 1fr)); gap: 4px; height: 140px; align-items: end; }
	.nf-dash-bar { height: 100%; display: flex; flex-direction: column; justify-content: flex-end; align-items: stretch; gap: .35rem; cursor: default; }
	.nf-dash-bar-fill { display: block; border-radius: 4px 4px 0 0; background: color-mix(in srgb, var(--nf-accent) 55%, var(--nf-surface)); min-height: 0;
		transition: background .15s var(--nf-ease); border-bottom: 1px solid var(--nf-line-strong); }
	.nf-dash-bar.is-today .nf-dash-bar-fill, .nf-dash-bar:hover .nf-dash-bar-fill { background: var(--nf-accent); }
	.nf-dash-bar-label { font-size: .7rem; color: var(--nf-muted); text-align: center; white-space: nowrap; overflow: hidden; }
	.nf-dash-bars { padding-bottom: .1rem; }

	.nf-dash-section { margin-bottom: 1.5rem; }
	.nf-dash-links { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr)); gap: .75rem; }
	.nf-dash-link { display: flex; align-items: center; gap: .8rem; padding: .8rem .9rem; border: 1px solid var(--nf-line); border-radius: var(--nf-radius);
		background: var(--nf-surface); color: var(--nf-ink); text-decoration: none; min-width: 0;
		transition: border-color .15s var(--nf-ease), box-shadow .15s var(--nf-ease), transform .15s var(--nf-ease); }
	.nf-dash-link:hover { border-color: color-mix(in srgb, var(--nf-accent) 40%, var(--nf-line)); box-shadow: var(--nf-shadow); color: var(--nf-ink); transform: translateY(-1px); }
	.nf-dash-link:focus-visible { outline: none; box-shadow: var(--nf-ring); }
	.nf-dash-link-icon { flex: none; width: 2.5rem; height: 2.5rem; display: grid; place-items: center; border-radius: var(--nf-radius-sm);
		background: var(--nf-accent-soft); color: var(--nf-accent); font-size: 1.15rem; }
	.nf-dash-link-text { display: flex; flex-direction: column; min-width: 0; }
	.nf-dash-link-text b { font-weight: 600; }
	.nf-dash-link-text small { color: var(--nf-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

	@media (max-width: 640px) {
		.nf-dash-title { font-size: 1.45rem; }
		.nf-dash-bars { height: 110px; gap: 2px; }
		.nf-dash-bar:nth-child(odd) .nf-dash-bar-label { visibility: hidden; }
		.nf-dash-alert { flex-wrap: wrap; }
	}
	@media (prefers-reduced-motion: reduce) {
		.nf-dash-link, .nf-dash-link:hover { transition: none; transform: none; }
	}
</style>
