<?php
require 'common.php';

// Aviso al terminar de cargar la página, generado desde PHP.
notify('', 'Esta página se cargó a las ' . date('H:i:s'));

// Biblioteca extra solo en esta página, con atributos (SRI) mediante UIManager.
$nframework->ui->addJs('120', 'https://cdnjs.cloudflare.com/ajax/libs/dayjs/1.11.13/dayjs.min.js', ['defer' => 'defer']);
$javas->addjs('window.addEventListener("load", function () { $("#hoyJs").text(dayjs().format("YYYY-MM-DD HH:mm")); });', 'ready');
?>
<div class="container">
	<?= docHeader('Notificaciones y utilidades', 'Avisos, voz, tema claro/oscuro y cómo agregar CSS o JavaScript a una página.') ?>

	<h3>Avisos y voz</h3>
	<button class="button" onclick="toast('Hola desde JavaScript')">toast()</button>
	<button class="button" onclick="speak('Hola, esto es nframework')"><span class="mif-volume-high"></span> speak()</button>
	<?= docCode(<<<'PHP'
// Desde PHP: se ejecutan cuando la página termina de cargar.
notify('', 'Datos guardados');
notify('Pedido 25', 'Listo para entrega', ['timeout' => 8000]);   // título en negritas (escapado)
speak('Su turno es el 25');                                       // opciones en docs/speech.php

// En una respuesta AJAX, use la clave js de $result:
$result = ['error' => false, 'js' => 'toast(' . json_encode('Registro ' . $folio . ' creado') . ');'];
PHP) ?>

	<h3>Tema claro / oscuro</h3>
	<p><code>ThemeSwitcher</code> permite elegir entre claro, oscuro o el del sistema; la elección se guarda en el navegador.</p>
	<?= $themeswitcher ?>
	<?= docCode(<<<'PHP'
echo $themeswitcher;            // instancia global creada por include.php
// o: echo new ThemeSwitcher();
PHP) ?>

	<h3>Tema moderno</h3>
	<p><code>include.php</code> carga <code>/nframework/css/nframework.css</code> (clave <code>'090'</code>, después de Metro y antes del CSS del sitio). No reemplaza Metro: redefine sus variables de componente (<code>--button-*</code>, <code>--input-*</code>, <code>--table-*</code>…) con esquinas más redondas, sombras suaves, anillo de foco y color de acento azul, y estiliza DataTables, SweetAlert2, Tom Select y QueryBuilder. El modo oscuro sigue la clase <code>.dark-side</code>.</p>
	<p>
		<button class="button">Normal</button>
		<button class="button primary">Primario</button>
		<button class="button primary outline">Contorno</button>
		<button class="button flat">Plano</button>
	</p>
	<div class="nf-card mb-4"><span class="nf-eyebrow">.nf-card</span><p class="nf-muted mb-0">Tarjeta con los tokens del tema: <code>--nf-surface</code>, <code>--nf-line</code>, <code>--nf-radius-lg</code>, <code>--nf-shadow</code>.</p></div>
	<?= docCode(<<<'PHP'
// Personalizar desde el CSS del sitio (carga después): basta con cambiar los tokens.
// :root { --nf-accent: #0a7c55; --nf-accent-hover: #086646; --nf-radius-lg: 18px; }
// .dark-side { --nf-accent: #34b585; }

// Desactivar en todo el sitio (includes/config.php):  'modern_css' => false,
// Desactivar en una página:
unset($nframework->csss['090']);
PHP) ?>

	<h3>CSS y JavaScript por página</h3>
	<p><code>$nframework->csss</code> y <code>$nframework->jss</code> son arreglos ordenados por clave: las claves bajas cargan primero (jQuery es <code>'001'</code>, Metro UI <code>'050'</code>, nframework <code>'100'</code>). Use una clave nueva para agregar y una existente para reemplazar.</p>
	<p>dayjs cargado solo en esta página: <b id="hoyJs">…</b></p>
	<?= docCode(<<<'PHP'
$nframework->csss['110'] = 'https://cdn.example.com/calendario.css';
$nframework->jss['110'] = 'https://cdn.example.com/calendario.js';

// Con atributos (defer, integrity, crossorigin) use UIManager; tiene prioridad sobre jss con la misma clave.
$nframework->ui->addJs('120', 'https://cdnjs.cloudflare.com/ajax/libs/dayjs/1.11.13/dayjs.min.js', ['defer' => 'defer']);

// Bibliotecas que el framework sabe agregar:
$nframework->addjqueryui();     // jQuery UI
$nframework->addfileupload();   // blueimp file upload
PHP) ?>

	<h3>Usuario en la barra superior</h3>
	<p><code>$user->usermenu()</code> dibuja el menú de usuario (iniciar sesión o perfil y salir; a los miembros de <code>admins</code> además un botón a <code>/admin/</code>) que aparece en la barra de esta documentación. <code>$user->gravatar()</code> devuelve la URL de su foto de perfil (32×32 en <code>/images/pngtoavif/users/</code> o <code>/images/pngtowebp/users/</code> según lo que acepte el navegador; ver <a href="images.php">Imágenes</a>).</p>

	<h3>Iconos</h3>
	<p><?= new Icon('home') ?> <?= new Icon('user') ?> <?= new Icon('cog') ?> <code>new Icon('home')</code> imprime <code>&lt;span class="icon mif-home"&gt;</code>; con una ruta de imagen imprime un <code>&lt;img&gt;</code>. Catálogo completo en <a href="https://metroui.org.ua/icons.html" target="_blank">Metro UI icons</a>.</p>
</div>
