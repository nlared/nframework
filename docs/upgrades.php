<?php
require 'common.php';

$migraciones = nfUpgrader::discover(nfUpgrader::defaultDirs(''));
?>
<div class="container">
	<?= docHeader('Actualizaciones y migraciones', 'Cuando el framework cambia, cada sitio necesita poner al día su base de datos y, a veces, su código. <code>nfUpgrader</code> lo hace con migraciones versionadas: archivos en <code>upgrades/</code> que se aplican una sola vez por sitio, en orden, y quedan registrados en la colección <code>nfmigrations</code>.') ?>

	<h3>Versión</h3>
	<p>La versión del framework está en el archivo <code>VERSION</code> de su raíz (año.número, igual que las etiquetas de git): esta copia es la <b><?= htmlspecialchars(nfUpgrader::frameworkVersion()) ?></b>. Cada sitio registra en <code>nfmigrations</code> la versión con la que se puso al día; Admin → Actualizar framework → Migraciones muestra las dos y lo pendiente.</p>

	<h3>Cómo se aplican</h3>
	<ul>
		<li><b>Automático:</b> Admin → Actualizar → Pull o Forzar actualización ejecutan al terminar las migraciones pendientes del sitio (casilla activada por omisión), en un proceso nuevo para usar el código recién descargado.</li>
		<li><b>Aviso:</b> mientras haya migraciones pendientes, todas las páginas de Admin lo avisan. En multisitio (un framework compartido) cada sitio tiene su base: al actualizar el framework desde un sitio, los demás muestran el aviso hasta que se apliquen.</li>
		<li><b>Terminal o cron</b>, por ejemplo para todos los sitios después de un despliegue:</li>
	</ul>
	<?= docCode(<<<'SH'
php /var/www/nframework/nframework/upgrade.php --host=www.ejemplo.com                       # aplica las pendientes
php /var/www/nframework/nframework/upgrade.php --host=www.otro.com --docroot=/var/www/otro   # multisitio
php /var/www/nframework/nframework/upgrade.php --host=www.ejemplo.com --dry-run            # solo lista
php /var/www/nframework/nframework/upgrade.php --host=www.ejemplo.com --code               # revisa el código del sitio
php /var/www/nframework/nframework/upgrade.php --host=www.ejemplo.com --apply-code         # aplica las correcciones automáticas
SH, 'bash') ?>
	<p>Código de salida: 0 = al día, 1 = error de uso o conexión, 2 = una migración falló. <code>nframework/test.php</code> (instalador) también las aplica.</p>

	<h3 id="admin">Admin → Actualizar framework y Actualizar proyecto</h3>
	<p>Hay dos módulos con las mismas capacidades sobre repositorios distintos:</p>
	<table class="table striped">
		<thead><tr><th></th><th>Actualizar framework (<code>/admin/update/</code>)</th><th>Actualizar proyecto (<code>/admin/update/project.php</code>)</th></tr></thead>
		<tbody>
			<tr><td>Repositorio</td><td>La carpeta de nframework (compartida por todos los sitios que la ligan)</td><td>El que contiene el document root del sitio; si no hay, lo inicia (con <code>origin</code> opcional)</td></tr>
			<tr><td>Git</td><td colspan="2">Estado, Fetch, Pull (<code>--ff-only</code>), Forzar actualización, Commit de los archivos elegidos y Push a la rama actual o a otra</td></tr>
			<tr><td>Composer</td><td><code>includes/</code></td><td>Solo si el proyecto tiene <code>composer.json</code></td></tr>
			<tr><td>Migraciones</td><td colspan="2">Las del framework y las del sitio (<code>upgrades/</code>), con la revisión de código</td></tr>
		</tbody>
	</table>
	<ul>
		<li><b>Credenciales:</b> con un remoto HTTPS privado, y siempre para Push, capture usuario y token (en GitHub, un token de acceso personal con <i>Contents: write</i>) en «Credenciales de git». No se guardan en el servidor: viajan solo en Fetch, Pull, Forzar y Push, y git las recibe por <code>GIT_ASKPASS</code> (<code>nfGit</code>), sin pasar por la línea de comandos ni por los <i>credential helpers</i>. «Recordar en esta pestaña» las deja en <code>sessionStorage</code>. Si el remoto las pide, el panel se abre solo. Con un remoto SSH de github.com, la operación se hace por HTTPS con esas credenciales, sin cambiar <code>origin</code>; con otros remotos SSH el usuario del servidor web necesita una llave autorizada (deploy key).</li>
		<li><b>Iniciar sesión en GitHub:</b> si <code>origin</code> es de github.com, «Crear token en GitHub» abre el formulario con los permisos ya elegidos; al pegar el token se detecta el usuario. Con el <i>Client ID</i> de una OAuth App propia con <i>Enable Device Flow</i> (se guarda una vez en el mismo panel, <code>$config['github_client_id']</code>) aparece «Iniciar sesión con GitHub»: se escribe un código en github.com y no hay que copiar tokens. Ver <code>nfGitHub</code>.</li>
		<li><b>Push a otra rama:</b> con «Rama (opcional)» los commits se suben a esa rama de <code>origin</code> (se crea si no existe) sin cambiar la rama local, por ejemplo para abrir un pull request. Nunca fuerza el push.</li>
		<li><b>Autor del commit:</b> por omisión, el nombre y correo del administrador con sesión. En el framework use Conventional Commits con scope (<code>fix(base): ...</code>).</li>
		<li><b>Permisos:</b> git corre como el usuario del servidor web. Si el repositorio es de otro usuario y el commit falla por permisos, la salida sugiere <code>chgrp -R www-data .git</code>, <code>chmod -R g+rwX .git</code> y <code>core.sharedRepository group</code>.</li>
		<li><b>Forzar actualización</b> respalda los commits locales en <code>respaldo/&lt;fecha&gt;</code> y los cambios sin commit en <code>git stash</code>: un cambio al framework que no se publicó con Commit y Push deja de estar activo.</li>
	</ul>
	<p>Los agentes de IA que trabajan en un sitio no deben modificar las ligas al framework (<code>admin/</code>, <code>nframework/</code>, <code>router.php</code>...). Cuando un cambio sí es del framework, lo hacen en su repositorio y se publica desde Actualizar framework; ver <a href="install.php#agentes">Instalación → Agentes de IA</a>.</p>

	<h3>Escribir una migración</h3>
	<p>Un archivo <code>upgrades/AAAAMMDD_nombre.php</code> que devuelve un arreglo. Las del framework van en su carpeta <code>upgrades/</code>; un sitio puede tener las suyas en <code>&lt;document root&gt;/upgrades/</code> (o en <code>$config['upgrades_dir']</code>), que corren después de las del framework.</p>
	<?= docCode(<<<'PHP'
<?php
// upgrades/20261201_clientes_rfc.php
return [
    'version' => '2026.2',                       // versión del framework (o del sitio) que la trae
    'description' => 'Clientes: RFC en mayúsculas e índice único',
    // Base del sitio, función para anotar en el registro y contexto (host, docroot, config, client).
    // Debe poder ejecutarse otra vez sin daño: si falla, la próxima ejecución empieza de nuevo por ella.
    'up' => function (MongoDB\Database $db, callable $log, array $ctx): void {
        $n = $db->clientes->updateMany(['rfc' => ['$type' => 'string']], [['$set' => ['rfc' => ['$toUpper' => '$rfc']]]])->getModifiedCount();
        $db->clientes->createIndex(['rfc' => 1], ['unique' => true, 'sparse' => true]);
        $log("$n cliente(s) actualizados");
    },
    // Opcional: reglas para el código de los sitios. Sin 'replace' solo se informan; con 'replace' se
    // corrigen desde Admin (o --apply-code) con respaldo en .nfupgrade/<fecha>/.
    'code' => [
        ['description' => 'clienteViejo() se llama ahora cliente()', 'pattern' => '/\bclienteViejo\(/', 'replace' => 'cliente('],
        ['description' => 'Revise los usos de $cliente["rfc"] en minúsculas', 'pattern' => '/strtolower\(\$cliente\[.rfc.\]\)/'],
    ],
];
PHP) ?>
	<ul>
		<li>Se ejecutan en orden de nombre; la primera que falla detiene las siguientes y se reintenta en la próxima ejecución.</li>
		<li>Un candado en <code>nfmigrations</code> impide que dos procesos migren el mismo sitio a la vez.</li>
		<li>La revisión de código recorre las páginas del sitio sin entrar a <code>vendor/</code>, a las ligas del multisitio (<code>admin/</code>, <code>nframework/</code>) ni, en instalación simple, a las carpetas del framework.</li>
	</ul>

	<h3>Al publicar una versión del framework</h3>
	<ol>
		<li>Agregue las migraciones de datos e índices en <code>upgrades/</code> y anote en <code>UPGRADING.md</code> lo que cambia para los sitios, con su regla de código si se puede detectar.</li>
		<li>Suba el número de <code>VERSION</code> y etiquete el commit con el mismo número (<code>git tag 2026.2</code>).</li>
	</ol>

	<h3>Migraciones de esta versión</h3>
	<table class="table compact striped">
		<thead><tr><th>Id</th><th>Versión</th><th>Descripción</th><th>Base de datos</th><th>Reglas de código</th></tr></thead>
		<tbody>
			<?php foreach ($migraciones as $mg) { ?>
				<tr>
					<td><code><?= htmlspecialchars($mg['id']) ?></code></td>
					<td><?= htmlspecialchars($mg['version']) ?></td>
					<td><?= htmlspecialchars($mg['description']) ?></td>
					<td><?= $mg['up'] ? 'sí' : '' ?></td>
					<td><?= count($mg['code']) ?: '' ?></td>
				</tr>
			<?php } ?>
		</tbody>
	</table>
</div>
