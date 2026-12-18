<?php
require '../common2.php';

/*
 * Admin → Notificaciones: envía notificaciones push (nfPush) a usuarios, grupos, dispositivos, a todos los
 * suscritos o a los usuarios que devuelva una consulta en lenguaje natural (TablefIA sobre users). Cada envío
 * queda en la colección nfpushlog. Ver docs/push.php.
 */

/** Usuarios como máximo por envío (también el límite de la consulta con IA). */
const PUSH_ADMIN_MAX_USERS = 20000;
/** Hasta estos dispositivos se envía durante la petición; con más, se encola (nfPushJob) en lotes. */
const PUSH_ADMIN_SYNC_DEVICES = 300;
/** Usuarios por trabajo en cola. */
const PUSH_ADMIN_BATCH = 500;
const PUSH_ADMIN_TTLS = [300 => '5 minutos', 3600 => '1 hora', 86400 => '1 día', 604800 => '7 días'];
const PUSH_ADMIN_URGENCIES = ['normal' => 'Normal', 'high' => 'Alta (entrega inmediata)', 'low' => 'Baja (ahorra batería)'];
const PUSH_ADMIN_TYPEMAP = ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']];

$db = $m->{$config['sitedb']};
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

/**
 * Consulta con IA para elegir destinatarios: TablefIA sobre users, con sus grupos y dispositivos. Las consultas
 * se guardan en nftablesfia con uso 'admin.push' y se reutilizan sin volver a llamar a la IA.
 */
function pushAdminTablefIA(): TablefIA
{
	return new TablefIA([
		'id' => 'pushia',
		'uso' => 'admin.push',
		'collections' => [
			'users' => [
				'description' => 'Usuarios del sitio (username suele ser el correo)',
				'hidden' => ['password', 'sessions', 'sessions_info', 'twofa_secret', 'twofa_recovery', 'resettoken', 'resettokenexp',
					'activatetoken', 'activatetokenexp', 'activationcode', 'token'],
			],
			'usersgroups' => ['description' => 'Grupos de usuarios: name y users (lista de _id de los usuarios del grupo)'],
			'endpoints' => [
				'description' => 'Dispositivos con notificaciones activas: user (_id del usuario), agent (User-Agent del navegador), created_at, updated_at',
				'hidden' => ['endpoint', 'keys', 'session'],
			],
		],
		'relations' => [
			['from' => 'users', 'localField' => '_id', 'to' => 'usersgroups', 'foreignField' => 'users', 'as' => 'grupos', 'description' => 'Grupos a los que pertenece el usuario'],
			['from' => 'users', 'localField' => '_id', 'to' => 'endpoints', 'foreignField' => 'user', 'as' => 'dispositivos', 'description' => 'Dispositivos del usuario con notificaciones activas'],
		],
		'instructions' => 'La consulta elige a quién se enviará una notificación push. Use siempre users como colección base y devuelva '
			. 'un registro por usuario. Las columnas deben empezar con _id (el _id del usuario, sin convertir a texto) y username; '
			. 'agregue después las que expliquen por qué entra cada usuario. No agrupe ni cuente: liste usuarios.',
		'caption' => '¿A quién? Describa los destinatarios',
		'placeholder' => 'Ej. usuarios del grupo ventas que tienen notificaciones activas en Android',
		'limit' => 1000,
		'ratelimit' => [60, 3600],
	]);
}

/**
 * Destinatarios según el formulario. users = ids de usuario (null en modo dispositivos); devices = ids de
 * dispositivo (null en los demás modos).
 *
 * @return array{mode: string, users: list<MongoDB\BSON\ObjectId>|null, devices: list<string>|null, desc: string}
 * @throws InvalidArgumentException Con el mensaje para el administrador.
 */
function pushAdminTargets(MongoDB\Database $db, array $post): array
{
	$mode = is_string($post['modo'] ?? null) ? $post['modo'] : '';
	$list = fn(string $k) => array_values(array_filter(is_array($post[$k] ?? null) ? $post[$k] : [], 'is_string'));
	switch ($mode) {
		case 'users':
			$ids = nfPush::userIds($list('usuarios'));
			if ($ids === []) {
				throw new InvalidArgumentException('Elija al menos un usuario.');
			}
			$names = array_map(fn($u) => (string) $u['username'], $db->users->find(['_id' => ['$in' => $ids]], ['projection' => ['username' => 1], 'limit' => 5] + PUSH_ADMIN_TYPEMAP)->toArray());
			return ['mode' => $mode, 'users' => $ids, 'devices' => null, 'desc' => 'Usuarios: ' . implode(', ', $names) . (count($ids) > 5 ? ' y ' . (count($ids) - 5) . ' más' : '')];

		case 'groups':
			$names = array_slice($list('grupos'), 0, 100);
			if ($names === []) {
				throw new InvalidArgumentException('Elija al menos un grupo.');
			}
			$ids = [];
			foreach ($db->usersgroups->find(['name' => ['$in' => $names]], PUSH_ADMIN_TYPEMAP) as $g) {
				foreach ((array) ($g['users'] ?? []) as $u) {
					$ids[] = $u;
				}
			}
			return ['mode' => $mode, 'users' => nfPush::userIds($ids), 'devices' => null, 'desc' => 'Grupos: ' . implode(', ', $names)];

		case 'devices':
			$ids = nfPush::deviceIds($list('dispositivos'));
			if ($ids === []) {
				throw new InvalidArgumentException('Elija al menos un dispositivo.');
			}
			return ['mode' => $mode, 'users' => null, 'devices' => $ids, 'desc' => count($ids) . ' dispositivo(s) elegidos'];

		case 'all':
			$ids = nfPush::userIds(iterator_to_array($db->endpoints->distinct('user', ['user' => ['$exists' => true]]), false));
			return ['mode' => $mode, 'users' => $ids, 'devices' => null, 'desc' => 'Todos los usuarios con notificaciones activas'];

		case 'ia':
			$queryId = is_string($post['iaquery'] ?? null) ? $post['iaquery'] : '';
			$doc = isValidObjectId($queryId)
				? $db->nftablesfia->findOne(['_id' => toMongoId($queryId), 'uso' => 'admin.push'], PUSH_ADMIN_TYPEMAP)
				: null;
			if (!$doc) {
				throw new InvalidArgumentException('Haga primero una consulta con IA (o elija una guardada).');
			}
			if (($doc['coleccion'] ?? '') !== 'users') {
				throw new InvalidArgumentException('La consulta debe listar usuarios (colección users). Pida un ajuste, p. ej. «lista los usuarios».');
			}
			// Se valida y ejecuta de nuevo con la configuración actual, sin el límite de la tabla.
			$cfg = pushAdminTablefIA()->sessionConfig();
			$pipeline = TablefIA::buildPipeline($cfg, 'users', TablefIA::parsePipeline((string) $doc['pipeline']), PUSH_ADMIN_MAX_USERS + 1);
			$rows = TablefIA::run($db->users, $pipeline, (array) $doc['columnas'], (int) $cfg['maxtime']);
			if (count($rows) > PUSH_ADMIN_MAX_USERS) {
				throw new InvalidArgumentException('La consulta devuelve más de ' . PUSH_ADMIN_MAX_USERS . ' usuarios; acótela.');
			}
			$ids = nfPush::idsFromRows((array) $doc['columnas'], $rows);
			if ($rows !== [] && $ids === []) {
				throw new InvalidArgumentException('La columna _id de la consulta no trae ids de usuario. Pida un ajuste: «la columna _id debe ser el _id del usuario».');
			}
			return ['mode' => $mode, 'users' => $ids, 'devices' => null, 'desc' => 'IA: ' . (string) (($doc['titulo'] ?? '') ?: $doc['prompt'])];
	}
	throw new InvalidArgumentException('Elija a quién enviar.');
}

/**
 * Usuarios y dispositivos que alcanzaría un envío, y una muestra de nombres para confirmarlo.
 *
 * @return array{users: int, devices: int, sample: list<string>}
 */
function pushAdminCount(MongoDB\Database $db, array $t): array
{
	if ($t['devices'] !== null) {
		$docs = $db->endpoints->find(['_id' => ['$in' => $t['devices']]], ['projection' => ['user' => 1]] + PUSH_ADMIN_TYPEMAP)->toArray();
		$userIds = nfPush::userIds(array_column($docs, 'user'));
		$devices = count($docs);
	} else {
		if (count($t['users']) > PUSH_ADMIN_MAX_USERS) {
			throw new InvalidArgumentException('Son más de ' . PUSH_ADMIN_MAX_USERS . ' usuarios; acote los destinatarios.');
		}
		$userIds = $t['users'];
		$devices = $userIds === [] ? 0 : $db->endpoints->countDocuments(['user' => ['$in' => $userIds]]);
	}
	$sample = $userIds === [] ? [] : array_map(
		fn($u) => (string) $u['username'],
		$db->users->find(['_id' => ['$in' => array_slice($userIds, 0, 500)]], ['projection' => ['username' => 1], 'limit' => 15, 'sort' => ['username' => 1]] + PUSH_ADMIN_TYPEMAP)->toArray()
	);
	return ['users' => count($userIds), 'devices' => $devices, 'sample' => $sample];
}

/**
 * Mensaje y opciones de envío del formulario.
 *
 * @return array{0: array<string, mixed>, 1: array{ttl: int, urgency: string}}
 * @throws InvalidArgumentException
 */
function pushAdminMessage(array $post): array
{
	$s = fn(string $k) => is_string($post[$k] ?? null) ? trim($post[$k]) : '';
	$raw = ['title' => $s('titulo'), 'body' => $s('cuerpo'), 'url' => $s('url') ?: '/', 'tag' => $s('tag')];
	if ($s('url') !== '' && !preg_match('#^(/(?!/)|https://)#', $s('url'))) {
		throw new InvalidArgumentException('El enlace debe ser una ruta del sitio (/pagina) o una URL https://.');
	}
	if ($s('imagen') !== '') {
		$raw['image'] = $s('imagen');
	}
	if ($s('contador') !== '') {
		$raw['count'] = (int) $s('contador');
	}
	if ($s('fija') !== '') {
		$raw['requireInteraction'] = true;
	}
	$msg = nfPush::message(array_filter($raw, fn($v) => $v !== ''), (string) ($GLOBALS['config']['title'] ?? ''));
	$ttl = (int) $s('ttl');
	$urgency = $s('urgencia');
	return [$msg, [
		'ttl' => isset(PUSH_ADMIN_TTLS[$ttl]) ? $ttl : 86400,
		'urgency' => isset(PUSH_ADMIN_URGENCIES[$urgency]) ? $urgency : 'normal',
	]];
}

if ($nframework->isAjax()) {
	$op = is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
	set_time_limit(180);
	try {
		if (!csrfValidate()) {
			throw new InvalidArgumentException('Formulario caducado, recargue la página.');
		}
		if ($op === 'preview') {
			$t = pushAdminTargets($db, $_POST);
			$result = ['error' => false, 'desc' => $t['desc']] + pushAdminCount($db, $t);
		} elseif ($op === 'send') {
			[$msg, $options] = pushAdminMessage($_POST);
			$t = pushAdminTargets($db, $_POST);
			$count = pushAdminCount($db, $t);
			if ($count['devices'] === 0) {
				throw new InvalidArgumentException('Ninguno de los destinatarios tiene notificaciones activas.');
			}
			if (!nflogAttempt('pushadmin:' . $user->_id, 30, 3600)) {
				throw new InvalidArgumentException('Demasiados envíos en una hora; espere un poco.');
			}
			$queued = 0;
			if ($t['devices'] !== null) {
				$r = nfPush::sendToDevices($t['devices'], $msg, $options);
			} elseif ($count['devices'] <= PUSH_ADMIN_SYNC_DEVICES) {
				$r = nfPush::send($t['users'], $msg, $options);
			} else {
				foreach (array_chunk($t['users'], PUSH_ADMIN_BATCH) as $chunk) {
					nfPush::queue($chunk, $msg, $options);
					$queued++;
				}
				$r = null;
			}
			$db->nfpushlog->insertOne([
				'fecha' => new MongoDB\BSON\UTCDateTime(),
				'admin' => toMongoId($user->_id),
				'username' => (string) $user->username,
				'modo' => $t['mode'],
				'destinatarios' => mb_substr($t['desc'], 0, 500),
				'mensaje' => $msg,
				'opciones' => $options,
				'usuarios' => $count['users'],
				'dispositivos' => $count['devices'],
				'resultado' => $r === null ? ['encolado' => $queued] : array_diff_key($r, ['errors' => 1]) + ['errores' => array_slice($r['errors'], 0, 5)],
			]);
			$result = ['error' => false, 'queued' => $queued, 'result' => $r];
		} else {
			throw new InvalidArgumentException('Operación no válida.');
		}
	} catch (InvalidArgumentException | RuntimeException $ex) {
		$result = ['error' => $ex->getMessage()];
	} catch (Throwable $ex) {
		error_log('Admin → Notificaciones: ' . $ex->getMessage());
		$result = ['error' => 'No se pudo completar: ' . $ex->getMessage()];
	}
	return;
}

$nframework->metas['title'] = 'Notificaciones';
$publicKey = nfPush::publicKey();
$totalDevices = $db->endpoints->countDocuments(['user' => ['$exists' => true]]);
$totalUsers = count($db->endpoints->distinct('user', ['user' => ['$exists' => true]]));
$groupOptions = [];
foreach ($db->usersgroups->find([], ['projection' => ['name' => 1], 'sort' => ['name' => 1]] + PUSH_ADMIN_TYPEMAP) as $g) {
	if (is_string($g['name'] ?? null) && $g['name'] !== '') {
		$groupOptions[$g['name']] = $g['name'];
	}
}
$selUsers = new Select([
	'name' => 'usuarios', 'id' => 'push_usuarios', 'multiple' => true, 'caption' => 'Usuarios',
	'ajax' => [
		'db' => $config['sitedb'], 'collection' => 'users', 'columns' => ['username', 'name'],
		'label' => '$username',
		'value' => ['$toString' => '$_id'],
		'pipeline' => [['$project' => ['username' => 1, 'name' => 1]], ['$sort' => ['username' => 1]]],
		'limit' => 30,
	],
]);
$selGroups = new Select(['name' => 'grupos', 'id' => 'push_grupos', 'multiple' => true, 'caption' => 'Grupos', 'options' => $groupOptions]);
$selDevices = new Select([
	'name' => 'dispositivos', 'id' => 'push_dispositivos', 'multiple' => true, 'caption' => 'Dispositivos',
	'ajax' => [
		'db' => $config['sitedb'], 'collection' => 'endpoints', 'columns' => ['uname', 'agent'],
		'label' => ['$concat' => [['$ifNull' => ['$uname', '(sin usuario)']], ' · ', ['$substrCP' => [['$ifNull' => ['$agent', '']], 0, 90]]]],
		'value' => '$_id',
		'pipeline' => [
			['$match' => ['user' => ['$exists' => true]]],
			['$sort' => ['updated_at' => -1]],
			['$lookup' => ['from' => 'users', 'localField' => 'user', 'foreignField' => '_id', 'as' => 'u']],
			['$project' => ['agent' => 1, 'uname' => ['$first' => '$u.username']]],
		],
		'limit' => 30,
	],
]);
$ia = pushAdminTablefIA();
$hasAI = (function () {
	try {
		return nfAI::providers() !== [];
	} catch (Throwable $ex) {
		return false;
	}
})();
$history = $db->nfpushlog->find([], ['sort' => ['fecha' => -1], 'limit' => 30] + PUSH_ADMIN_TYPEMAP)->toArray();
$fmt = fn($d) => $d instanceof MongoDB\BSON\UTCDateTime ? $d->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i') : '';

$javas->addjs(<<<'JS'
window.pushAdmin = (function () {
	function data(op) {
		var d = $('#pushform').serializeArray().filter(function (f) { return f.name !== 'op'; });
		d.push({name: 'op', value: op});
		return $.param(d);
	}
	function mode() { return $('#pushform input[name=modo]:checked').val(); }
	function showMode() {
		var m = mode();
		$('.push-panel').addClass('d-none');
		$('.push-panel[data-mode="' + m + '"]').removeClass('d-none');
	}
	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
	function preview() {
		return $.post(location.pathname, data('preview')).then(function (r) {
			if (r.error) { return $.Deferred().reject(r.error); }
			var html = '<b>' + r.users + '</b> usuario(s), <b>' + r.devices + '</b> dispositivo(s) con notificaciones activas.';
			if (r.sample && r.sample.length) {
				html += '<br><small>' + r.sample.map(esc).join(', ') + (r.users > r.sample.length ? '…' : '') + '</small>';
			}
			$('#pushPreview').html(html).removeClass('d-none');
			return r;
		}, function (x) { return 'El servidor respondió ' + x.status + '.'; });
	}
	function fail(msg) { Swal.fire({icon: 'error', title: 'No se pudo', text: msg}); }
	$(document).on('change', '#pushform input[name=modo]', function () { showMode(); $('#pushPreview').addClass('d-none'); });
	$('#pushia_tablefia').on('tablefia:result', function (e, r) {
		$('#push_iaquery').val(r.query._id);
		$('#pushIaChosen').text(r.query.coleccion === 'users' && r.query.columnas.indexOf('_id') !== -1
			? 'Destinatarios: «' + (r.query.titulo || r.query.prompt) + '» (' + r.rows.length + (r.truncated ? '+' : '') + ' usuario(s)).'
			: 'Esta consulta no lista usuarios con su _id: pida un ajuste antes de enviar.');
	});
	$('#pushPreviewBtn').on('click', function () { preview().fail(fail); });
	$('#pushSendBtn').on('click', function () {
		var btn = $(this);
		if (!$('#push_titulo').val().trim() && !$('#push_cuerpo').val().trim()) { fail('Escriba el título o el texto.'); return; }
		btn.prop('disabled', true);
		preview().then(function (r) {
			if (!r.devices) { return $.Deferred().reject('Ninguno de los destinatarios tiene notificaciones activas.'); }
			return Swal.fire({icon: 'question', title: '¿Enviar la notificación?',
				html: esc(r.desc) + '<br><b>' + r.users + '</b> usuario(s) · <b>' + r.devices + '</b> dispositivo(s)',
				showCancelButton: true, confirmButtonText: 'Enviar', cancelButtonText: 'Cancelar'}).then(function (a) {
				if (!a.isConfirmed) { return $.Deferred().reject(null); }
				return $.post(location.pathname, data('send'));
			});
		}).then(function (r) {
			if (r.error) { return $.Deferred().reject(r.error); }
			var t = r.result
				? 'Entregada a ' + r.result.sent + ' dispositivo(s).' + (r.result.failed ? ' Fallaron ' + r.result.failed + '.' : '') + (r.result.removed ? ' Se borraron ' + r.result.removed + ' suscripción(es) vencidas.' : '')
				: 'Se encoló en ' + r.queued + ' trabajo(s); los envía el worker de la cola default (Admin → Workers).';
			return Swal.fire({icon: 'success', title: 'Enviada', text: t}).then(function () { location.reload(); });
		}).fail(function (msg) { if (msg) { fail(typeof msg === 'string' ? msg : 'Error de conexión.'); } })
			.always(function () { btn.prop('disabled', false); });
	});
	showMode();
})();
JS, 'ready');
?>
<div class="container p-5">
	<div class="box shadow-large p-4 mb-4">
		<h3 class="mt-0"><span class="mif-bell"></span> Notificaciones push</h3>
		<p class="fg-gray">Avisos en el navegador y en la aplicación instalada, aunque el sitio esté cerrado. Llegan solo a los dispositivos donde el usuario las activó (menú del usuario o <code>/account/notifications</code>).
			Ahora: <b><?= (int) $totalUsers ?></b> usuario(s) con <b><?= (int) $totalDevices ?></b> dispositivo(s). Configuración en <a href="/admin/site/">Sitio → Notificaciones push</a>; uso desde código en <a href="/docs/push.php">docs/push.php</a>.</p>
		<?php if ($publicKey === ''): ?>
			<div class="remark alert">No hay llaves VAPID: revise <a href="/admin/system/">Admin → Sistema</a>.</div>
		<?php endif; ?>

		<?= secureform('', false, 'pushform') ?>
			<input type="hidden" name="iaquery" id="push_iaquery" value="">
			<h4>Mensaje</h4>
			<div class="row">
				<div class="cell-md-6"><label>Título</label><input type="text" name="titulo" id="push_titulo" data-role="input" maxlength="120" placeholder="<?= $e($config['title'] ?? '') ?>"></div>
				<div class="cell-md-6"><label>Enlace al tocarla</label><input type="text" name="url" data-role="input" maxlength="1000" placeholder="/ (ruta del sitio, p. ej. /avisos)"></div>
			</div>
			<div class="row mt-2">
				<div class="cell"><label>Texto</label><textarea name="cuerpo" id="push_cuerpo" data-role="textarea" maxlength="1000"></textarea></div>
			</div>
			<details class="mt-2"><summary class="c-pointer">Opciones</summary>
				<div class="row mt-2">
					<div class="cell-md-4"><label>Imagen grande (opcional)</label><input type="text" name="imagen" data-role="input" maxlength="1000" placeholder="/img/promo.jpg o https://…"></div>
					<div class="cell-md-2"><label>Agrupar (tag)</label><input type="text" name="tag" data-role="input" maxlength="100" placeholder="avisos"></div>
					<div class="cell-md-2"><label>Número en el ícono</label><input type="number" name="contador" data-role="input" min="0" max="9999"></div>
					<div class="cell-md-2"><label>Urgencia</label><select name="urgencia" data-role="select" data-filter="false"><?php foreach (PUSH_ADMIN_URGENCIES as $k => $v): ?><option value="<?= $k ?>"><?= $e($v) ?></option><?php endforeach; ?></select></div>
					<div class="cell-md-2"><label>Vigencia si el equipo está apagado</label><select name="ttl" data-role="select" data-filter="false"><?php foreach (PUSH_ADMIN_TTLS as $k => $v): ?><option value="<?= $k ?>"<?= $k === 86400 ? ' selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></div>
				</div>
				<div class="row"><div class="cell"><input type="checkbox" name="fija" value="1" data-role="checkbox" data-caption="Que no se oculte sola (hasta que el usuario la toque o la cierre)"></div></div>
			</details>

			<h4 class="mt-4">Destinatarios</h4>
			<div class="d-flex flex-wrap" style="gap:1rem">
				<input type="radio" name="modo" value="users" data-role="radio" data-caption="Usuarios" checked>
				<input type="radio" name="modo" value="groups" data-role="radio" data-caption="Grupos">
				<input type="radio" name="modo" value="devices" data-role="radio" data-caption="Dispositivos">
				<input type="radio" name="modo" value="all" data-role="radio" data-caption="Todos los suscritos">
				<input type="radio" name="modo" value="ia" data-role="radio" data-caption="Filtro con IA">
			</div>
			<div class="push-panel mt-2" data-mode="users"><?= $selUsers ?><small class="fg-gray">Escriba para buscar por usuario o nombre.</small></div>
			<div class="push-panel mt-2 d-none" data-mode="groups"><?= $selGroups ?></div>
			<div class="push-panel mt-2 d-none" data-mode="devices"><?= $selDevices ?><small class="fg-gray">Busque por usuario o navegador; se envía solo a esos dispositivos.</small></div>
			<div class="push-panel mt-2 d-none" data-mode="all"><p class="m-0">Todos los usuarios que tienen al menos un dispositivo con notificaciones activas.</p></div>
		</form>

		<div class="push-panel mt-2 d-none" data-mode="ia">
			<?php if (!$hasAI): ?>
				<div class="remark warning">No hay proveedores de IA: agréguelos en <a href="/admin/ai/">Admin → IA</a>.</div>
			<?php else: ?>
				<p class="fg-gray text-small mb-1">La IA convierte la descripción en una consulta sobre <code>users</code> (con sus grupos y dispositivos); el servidor la valida y la ejecuta. Se envía a los usuarios que liste. Las consultas se guardan para reutilizarlas.</p>
				<?= $ia ?>
				<p id="pushIaChosen" class="remark info">Haga una consulta o elija una guardada.</p>
			<?php endif; ?>
		</div>

		<div id="pushPreview" class="remark d-none"></div>
		<div class="d-flex flex-wrap mt-4" style="gap:.5rem">
			<button type="button" id="pushPreviewBtn" class="button"><span class="mif-users"></span>&nbsp;Calcular destinatarios</button>
			<button type="button" id="pushSendBtn" class="button primary"<?= $publicKey === '' ? ' disabled' : '' ?>><span class="mif-paper-plane"></span>&nbsp;Enviar</button>
		</div>
	</div>

	<div class="box shadow-large p-4">
		<h4 class="mt-0">Últimos envíos</h4>
		<?php if ($history): ?>
			<div class="nf-scroll-x">
			<table class="table compact striped">
				<thead><tr><th>Fecha</th><th>Por</th><th>Mensaje</th><th>Destinatarios</th><th class="text-right">Usuarios</th><th class="text-right">Dispositivos</th><th>Resultado</th></tr></thead>
				<tbody>
				<?php foreach ($history as $h):
					$res = (array) ($h['resultado'] ?? []);
					$msg = (array) ($h['mensaje'] ?? []); ?>
					<tr>
						<td class="no-wrap"><?= $e($fmt($h['fecha'] ?? null)) ?></td>
						<td><?= $e($h['username'] ?? '') ?></td>
						<td><b><?= $e($msg['title'] ?? '') ?></b><br><small><?= $e(mb_strimwidth((string) ($msg['body'] ?? ''), 0, 120, '…')) ?></small></td>
						<td><small><?= $e($h['destinatarios'] ?? '') ?></small></td>
						<td class="text-right"><?= (int) ($h['usuarios'] ?? 0) ?></td>
						<td class="text-right"><?= (int) ($h['dispositivos'] ?? 0) ?></td>
						<td><small><?php if (isset($res['encolado'])): ?>En cola (<?= (int) $res['encolado'] ?> trabajo(s))<?php else: ?>
							<?= (int) ($res['sent'] ?? 0) ?> entregada(s)<?= !empty($res['failed']) ? ', ' . (int) $res['failed'] . ' fallida(s)' : '' ?><?= !empty($res['removed']) ? ', ' . (int) $res['removed'] . ' vencida(s)' : '' ?>
							<?php if (!empty($res['errores'])): ?><br><span class="fg-red"><?= $e(implode(' | ', (array) $res['errores'])) ?></span><?php endif; ?>
						<?php endif; ?></small></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php else: ?>
			<p class="fg-gray">Todavía no se ha enviado ninguna.</p>
		<?php endif; ?>
	</div>
</div>
