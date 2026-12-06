<?php
require '../common2.php';

$db = $m->{$config['sitedb']};
// Grupos con significado para el framework: no se pueden borrar desde aquí.
$gruposEspeciales = [
	'admins' => 'Acceso al panel de administración y a nftables.',
	'developers' => 'Modo desarrollador: errores en pantalla.',
];

if ($nframework->isAjax()) {
	$id = is_string($_POST['_id'] ?? null) ? $_POST['_id'] : '';
	if (!csrfValidate()) {
		$result = ['error' => 'El formulario caducó, recargue la página.'];
	} elseif (($_POST['op'] ?? '') !== 'delete' || !isValidObjectId($id)) {
		$result = ['error' => 'Petición inválida.'];
	} else {
		$grupo = $db->usersgroups->findOne(['_id' => toMongoId($id)], ['projection' => ['name' => 1]]);
		if (!$grupo) {
			$result = ['error' => 'El grupo ya no existe.'];
		} elseif (isset($gruposEspeciales[(string) ($grupo->name ?? '')])) {
			$result = ['error' => 'El grupo ' . htmlspecialchars((string) $grupo->name) . ' es del sistema y no se puede borrar.'];
		} else {
			$db->usersgroups->deleteOne(['_id' => $grupo->_id]);
			$result = ['error' => false];
		}
	}
	return;
}

$nframework->usecommon = true;
$nframework->metas['title'] = 'Grupos';

$grupos = [];
foreach ($db->usersgroups->aggregate([
	['$project' => [
		'name' => 1,
		'description' => 1,
		'members' => ['$size' => ['$ifNull' => [['$cond' => [['$isArray' => '$users'], '$users', []]], []]]],
	]],
	['$sort' => ['name' => 1]],
]) as $g) {
	$nombre = (string) ($g->name ?? '');
	$grupos[] = [
		'id' => (string) $g->_id,
		'name' => $nombre,
		'description' => is_string($g->description ?? null) ? $g->description : '',
		'members' => (int) ($g->members ?? 0),
		'system' => $gruposEspeciales[$nombre] ?? '',
	];
}
// Los grupos del sistema primero.
usort($grupos, fn($a, $b) => [$a['system'] === '', $a['name']] <=> [$b['system'] === '', $b['name']]);
$token = csrfToken((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
?>
<div class="container nf-groups py-6">
	<header class="nf-groups-head">
		<div>
			<div class="nf-eyebrow">Administración</div>
			<h1 class="nf-groups-title">Grupos</h1>
			<p class="nf-muted m-0">Los grupos dan permisos: <code>requireGroup()</code> y <code>$user->in()</code> los consultan por nombre.</p>
		</div>
		<a href="group.php" class="button primary"><span class="mif-plus"></span>&nbsp;Nuevo grupo</a>
	</header>

	<section class="nf-card">
		<div class="nf-groups-tools">
			<input type="search" id="nfGroupsSearch" class="nf-groups-search" placeholder="Buscar grupo…" aria-label="Buscar grupo" data-nf-noautofill>
			<span class="nf-muted" id="nfGroupsCount"></span>
		</div>

		<?php if (!$grupos) { ?>
			<div class="nf-groups-empty">
				<span class="mif-group mif-3x"></span>
				<p>Todavía no hay grupos.</p>
				<a href="group.php" class="button primary">Crear el primero</a>
			</div>
		<?php } else { ?>
			<ul class="nf-groups-list" id="nfGroupsList">
				<?php foreach ($grupos as $g) { ?>
					<li data-id="<?= htmlspecialchars($g['id']) ?>" data-search="<?= htmlspecialchars(mb_strtolower($g['name'] . ' ' . $g['description'])) ?>">
						<a class="nf-groups-item" href="group.php?_id=<?= urlencode($g['id']) ?>">
							<span class="nf-groups-icon <?= $g['system'] ? 'is-system' : '' ?>">
								<span class="<?= $g['system'] ? 'mif-lock' : 'mif-group' ?>"></span>
							</span>
							<span class="nf-groups-who">
								<b><?= $g['name'] !== '' ? htmlspecialchars($g['name']) : '<i class="nf-muted">Sin nombre</i>' ?></b>
								<?php if ($g['system']) { ?>
									<small><span class="nf-groups-tag">sistema</span> <?= htmlspecialchars($g['system']) ?></small>
								<?php } elseif ($g['description'] !== '') { ?>
									<small><?= htmlspecialchars($g['description']) ?></small>
								<?php } ?>
							</span>
							<span class="nf-groups-members" title="Miembros">
								<b><?= $g['members'] ?></b> <?= $g['members'] === 1 ? 'miembro' : 'miembros' ?>
							</span>
						</a>
						<?php if (!$g['system']) { ?>
							<button type="button" class="nf-groups-del" data-delete="<?= htmlspecialchars($g['id']) ?>" data-name="<?= htmlspecialchars($g['name']) ?>"
								title="Borrar grupo" aria-label="Borrar el grupo <?= htmlspecialchars($g['name']) ?>"><span class="mif-bin"></span></button>
						<?php } else { ?>
							<span class="nf-groups-del is-placeholder" aria-hidden="true"></span>
						<?php } ?>
					</li>
				<?php } ?>
			</ul>
			<p class="nf-groups-empty-search nf-muted" id="nfGroupsNone" hidden>Ningún grupo coincide con la búsqueda.</p>
		<?php } ?>
	</section>
</div>

<style>
	.nf-groups { max-width: 960px; }
	.nf-groups section, .nf-groups header { margin-left: 0; margin-right: 0; }
	.nf-groups-head { display: flex; justify-content: space-between; align-items: flex-end; gap: 1rem; flex-wrap: wrap; margin-bottom: 1.25rem; }
	.nf-groups-title { font-size: 1.75rem; font-weight: 650; margin: .15rem 0 .25rem; line-height: 1.2; }
	.nf-groups-tools { display: flex; align-items: center; gap: 1rem; margin-bottom: .75rem; flex-wrap: wrap; }
	.nf-groups-search { flex: 1; min-width: 200px; max-width: 360px; padding: .45rem .7rem; border: 1px solid var(--nf-line-strong); border-radius: var(--nf-radius-sm);
		background: var(--nf-surface); color: var(--nf-ink); }
	.nf-groups-search:focus { outline: none; box-shadow: var(--nf-ring); border-color: var(--nf-accent); }
	.nf-groups-list { list-style: none; margin: 0; padding: 0; }
	.nf-groups-list li { display: flex; align-items: center; gap: .5rem; border-top: 1px solid var(--nf-line); }
	.nf-groups-list li:first-child { border-top: 0; }
	.nf-groups-item { flex: 1; min-width: 0; display: flex; align-items: center; gap: .85rem; padding: .7rem .5rem; color: var(--nf-ink); text-decoration: none;
		border-radius: var(--nf-radius-sm); }
	.nf-groups-item:hover { background: var(--nf-surface-2); color: var(--nf-ink); }
	.nf-groups-item:focus-visible { outline: none; box-shadow: var(--nf-ring); }
	.nf-groups-icon { flex: none; width: 2.25rem; height: 2.25rem; border-radius: 50%; display: grid; place-items: center; background: var(--nf-accent-soft); color: var(--nf-accent); }
	.nf-groups-icon.is-system { background: var(--nf-surface-2); color: var(--nf-muted); border: 1px solid var(--nf-line); }
	.nf-groups-who { flex: 1; min-width: 0; display: flex; flex-direction: column; }
	.nf-groups-who b { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	.nf-groups-who small { color: var(--nf-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	.nf-groups-tag { font-size: .7rem; padding: 0 .4rem; border-radius: 999px; border: 1px solid var(--nf-line); }
	.nf-groups-members { flex: none; color: var(--nf-muted); font-size: .875rem; white-space: nowrap; }
	.nf-groups-members b { color: var(--nf-ink); font-variant-numeric: tabular-nums; }
	.nf-groups-del { flex: none; width: 2.25rem; height: 2.25rem; display: grid; place-items: center; border: 1px solid transparent; border-radius: var(--nf-radius-sm);
		background: transparent; color: var(--nf-muted); cursor: pointer; }
	.nf-groups-del:hover { color: var(--nf-danger); border-color: color-mix(in srgb, var(--nf-danger) 35%, var(--nf-line)); }
	.nf-groups-del:focus-visible { outline: none; box-shadow: var(--nf-ring); }
	.nf-groups-del.is-placeholder { cursor: default; }
	.nf-groups-empty { text-align: center; padding: 2.5rem 1rem; color: var(--nf-muted); }
	.nf-groups-empty-search { text-align: center; padding: 1.5rem 0; margin: 0; }
	@media (max-width: 520px) {
		.nf-groups-members { display: none; }
		.nf-groups-title { font-size: 1.4rem; }
	}
</style>

<script>
	(function() {
		const list = document.getElementById('nfGroupsList');
		const count = document.getElementById('nfGroupsCount');
		const token = <?= json_encode($token) ?>;
		const norm = (s) => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

		function refresh() {
			if (!list) {
				count.textContent = '';
				return;
			}
			const q = norm(document.getElementById('nfGroupsSearch').value);
			const items = [...list.children];
			let visibles = 0;
			items.forEach((li) => {
				const ok = !q || norm(li.dataset.search).includes(q);
				li.hidden = !ok;
				visibles += ok;
			});
			document.getElementById('nfGroupsNone').hidden = visibles > 0;
			count.textContent = q ? `${visibles} de ${items.length}` : `${items.length} ${items.length === 1 ? 'grupo' : 'grupos'}`;
		}

		document.getElementById('nfGroupsSearch').addEventListener('input', refresh);

		list && list.addEventListener('click', (e) => {
			const btn = e.target.closest('[data-delete]');
			if (!btn) return;
			Swal.fire({
				title: '¿Borrar el grupo?',
				text: `Se borrará «${btn.dataset.name || 'sin nombre'}». Sus miembros pierden los permisos que les daba. No se puede deshacer.`,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: 'Borrar',
				cancelButtonText: 'Cancelar',
				confirmButtonColor: getComputedStyle(document.body).getPropertyValue('--nf-danger').trim() || '#d33a3a',
				focusCancel: true,
			}).then((r) => {
				if (!r.isConfirmed) return;
				$.ajax({
					url: location.pathname,
					method: 'POST',
					dataType: 'json',
					data: {op: 'delete', _id: btn.dataset.delete, CSRFToken: token},
				}).done((res) => {
					if (res && res.error) {
						Swal.fire({icon: 'error', title: 'No se borró', html: res.error});
						return;
					}
					btn.closest('li').remove();
					refresh();
					toast('Grupo borrado');
				}).fail(() => Swal.fire({icon: 'error', title: 'No se borró', text: 'Error de comunicación con el servidor.'}));
			});
		});

		refresh();
	})();
</script>
