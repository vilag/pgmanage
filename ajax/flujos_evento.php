<?php
//Recibe el paquete de eventos que envía scripts/flujos_captura.js al salir de una vista (módulo "Flujos del sistema").
//No abre la base de datos ni bloquea la sesión: valida, recorta y agrega una línea al archivo de eventos del día.
require_once "../config/flujos_captura.php";

http_response_code(204);

if (!flujo_activa() || $_SERVER['REQUEST_METHOD']!='POST')
{
	exit();
}

//Solo lectura de la sesión: no bloquea las demás peticiones del usuario
session_start(array('read_and_close'=>true));
if (!isset($_SESSION['idusuario']))
{
	exit();
}

$datos=json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
if (!is_array($datos) || !isset($datos['e']) || !is_array($datos['e']))
{
	exit();
}

$texto=function($valor, $largo) {
	return is_scalar($valor) ? substr(preg_replace('/[\x00-\x1F\x7F]/', '', (string)$valor), 0, $largo) : '';
};

//Cada evento: [milisegundos desde que abrió la vista, tipo, texto, texto opcional]
//k = clic (texto libre, se escapa al mostrarlo), m = ventana (#id), x = petición (ajax/archivo.php?op=operacion)
$formatos=array('m'=>'/^#[\w\-]{1,100}$/', 'x'=>'/^(ajax\/)?[\w.\-]{1,80}\.php(\?op=[\w\-]{1,60})?$/');
$eventos=array();
foreach (array_slice($datos['e'], 0, 300) as $e)
{
	if (!is_array($e) || count($e)<3 || !in_array($e[1], array('k', 'm', 'x'), true)) {
		continue;
	}
	$evento=array(max(0, (int)$e[0]), $e[1], $texto($e[2], 120));
	if (isset($formatos[$e[1]]) && (!preg_match($formatos[$e[1]], $evento[2]) || strpos($evento[2], '..')!==false)) {
		continue;
	}
	if ($e[1]=='m') {
		$evento[]=isset($e[3]) ? $texto($e[3], 80) : '';
	}
	$eventos[]=$evento;
}
if (!$eventos)
{
	exit();
}

$usuario=flujo_usuario();
$ajustes=flujo_ajustes();
if (in_array($usuario[0], array_map('intval', (array)$ajustes['excluir_usuarios'])))
{
	exit();
}

flujo_escribir(array(
	't'=>time(),
	'k'=>'c',
	'pg'=>isset($datos['p']) && is_string($datos['p']) && preg_match('/^[\w.\-]{1,80}$/', $datos['p']) ? $datos['p'] : '',
	'vi'=>isset($datos['v']) && is_string($datos['v']) ? substr(preg_replace('/[^a-f0-9]/', '', $datos['v']), 0, 16) : '',
	'u'=>$usuario[0],
	'cat'=>$usuario[1],
	'ev'=>$eventos
));
?>
