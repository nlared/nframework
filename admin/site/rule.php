<?php
/*
$rule_field=new select(['nfembeded'=>&$arrayIps,'field'=>'field','caption'=>'Field:','options'=>[
	'Hostname',
	'IP',
	'Referer',
	'Method',
	'HTTPS',
	'User Agent',
	'X-Forwarded-For',
	'Header',
	'URI Full',
	'URI',
	'URI Path',
	'URI String'
]]);
$rule_operator=new inputtext(['nfembeded'=>&$arrayIps,'field'=>'ip','caption'=>'Operator:']);
$rule_value=new inputtext(['nfembeded'=>&$arrayIps,'field'=>'ip','caption'=>'Value:']);
*/

if (empty($_GET['_id'])) {
    $newid=new MongoDB\BSON\ObjectID();
    header('Location: ?_id='.$newid);
    exit();
}
require '../common2.php';
$dataset=new dataset(
    [
    'collection'=>$m->{$config['sitedb']}->nfsecurityrules,
    '_id'=>$_GET['_id'],
    'simpleid'=>false,
    'nameprefix'=>'data']
);
$noobfuscate=true;

$name=new inputText(['dataset'=>&$dataset,'field'=>'name','caption'=>'Nombre','required'=>true]);
$rule=new textarea(['dataset'=>&$dataset,'field'=>'rule','caption'=>'Condición (se genera con el constructor de arriba)','readonly'=>true]);
$enabled=new inputCheckBox(['dataset'=>&$dataset,'field'=>'enabled','caption'=>'Activa','checkedvalue'=>true,'novalue'=>false]);


$base=[];
$datatable=new Table();
$datatable->Ajax([
    'id'=>'resultado',
    'db'=>$config['sitedb'],
    'collection'=>'nfuristats',
    'header'=>'<th>Fecha</th><th>IP</th><th>Host</th><th>Ruta</th><th>Agente</th>',
    'pipeline'=>$base,
    'columns'=>[
        'created_at','ip','host','path','agent'
	],
	// Las celdas son HTML: host, ruta y agente vienen del visitante.
	'columnDefs'=>[
		'0'=>['render'=>"type === 'display' && data ? new Date(data).toLocaleString('es-MX', {dateStyle: 'short', timeStyle: 'medium'}) : data"],
		'1'=>['render'=>"type === 'display' ? \$('<i>').text(data == null ? '' : data).html() : data"],
		'2'=>['render'=>"type === 'display' ? \$('<i>').text(data == null ? '' : data).html() : data"],
		'3'=>['render'=>"type === 'display' ? \$('<i>').text(data == null ? '' : data).html() : data"],
		'4'=>['render'=>"type === 'display' ? \$('<i>').text(data == null ? '' : data).html() : data"],
	]
]);


$tablef=new Tablef([
	//'excelFile'=>__DIR__.'/alumnos.xlsx',
	//'excelCell'=>'A2',
	'query'=>$dataset->rule,
	'codeid'=>'data_rule',
	'table'=>&$datatable,
	'filters'=>[
			['id'=>'host','field'=>'host','label'=>'Hostname','type'=>'string'],
			['id'=>'ip','field'=>'ip','label'=>'IP','type'=>'string'],
			['id'=>'referer','field'=>'referer','label'=>'Referer','type'=>'string'],
			['id'=>'method','field'=>'method','label'=>'Method','type'=>'string','input'=>'select','values'=>['HTTP','HTTPS']],
			['id'=>'agent','field'=>'agent','label'=>'User Agent','type'=>'string'],
			['id'=>'path','field'=>'path','label'=>'URI Path','type'=>'string'],
		]	
	]);
if ($nframework->isAjax()) {
	$nframework->usecommon=false;
	if (!csrfValidate()) {
		$result = ['error' => 'El formulario caducó, recargue la página.'];
	} elseif (($_POST['op'] ?? '') == 'save') {        
        try {
            $result=[
                'error'=>$dataset->save(),                
            ];        
        } catch (Exception $e) {            
            $result=[
            	'error'=>$e->getMessage()
        	];
        }
    }
} else {
	
?>
<div class="container p-5">
	<div class="box">
		<div class="box-title">Regla de detección</div>
		<p class="nf-muted">Arme la condición y revise abajo qué peticiones coinciden antes de guardarla.</p>
		<form action="excel.php">	
			<?=$tablef?>
			<?=$datatable;?>
		</form>		
		<?=secureform()?>
			<div class="grid">
				<div class="row">
					<div class="cell-md-8"><?=$name?></div>
					<div class="cell-md-4"><?=$enabled?></div>
				</div>
				<div class="row">
					<div class="cell"><?=$rule?></div>
				</div>
				<div class="row">
					<div class="cell-md-2 offset-md-8"><a href="security.php" class="button primary btn btn-primary w-100"><span class="mif-exit"></span>&nbsp;Cerrar</a></div>
					<div class="cell-md-2"><button class="button success btn btn-success secureop  w-100" value="save"><span class="mif-floppy-disk"></span>&nbsp;Guardar</button></div>
				</div>
			</div>
		</form>
	</div>
</div>
<?php }?>