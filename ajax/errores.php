<?php
//Recibe los errores del navegador que manda scripts/errores_cliente.js (pestaña "Errores" del panel de
//administración). Ver docs/errores_sistema.md.
//No abre la base de datos ni bloquea la sesión: valida, recorta y agrega cada error al archivo del día, junto con la
//ruta que el navegador guardó (vistas, clics, ventanas y peticiones) y las últimas peticiones de la sesión.
require_once "../config/errores_registro.php";

http_response_code(204);
header('Cache-Control: no-store');

$ajustes=ajustes_copia();
if (empty($ajustes['errores_activo']) || empty($ajustes['errores_navegador']) || $_SERVER['REQUEST_METHOD']!='POST')
{
	exit();
}

//Solo desde páginas de este mismo sitio (Origin o, si falta, Referer)
$host=isset($_SERVER['HTTP_HOST']) ? strtolower((string)$_SERVER['HTTP_HOST']) : '';
$origen=!empty($_SERVER['HTTP_ORIGIN']) ? (string)$_SERVER['HTTP_ORIGIN'] : (!empty($_SERVER['HTTP_REFERER']) ? (string)$_SERVER['HTTP_REFERER'] : '');
$partes=$origen!='' ? parse_url($origen) : false;
if ($host=='' || !$partes || empty($partes['host'])
	|| !hash_equals($host, strtolower($partes['host']).(isset($partes['port']) ? ':'.$partes['port'] : '')))
{
	exit();
}

//Solo lectura de la sesión: no bloquea las demás peticiones del usuario
session_start(array('read_and_close'=>true));
if (!isset($_SESSION['idusuario'], $_SESSION['errores_token']))
{
	exit();
}

$datos=json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
if (!is_array($datos) || !isset($datos['k'], $datos['e']) || !is_string($datos['k']) || !is_array($datos['e'])
	|| !hash_equals((string)$_SESSION['errores_token'], $datos['k']))
{
	exit();
}

//Tope por sesión: 30 envíos cada 10 minutos (una página que falla en un ciclo no llena el registro)
$clave=errores_clave_sesion();
$cupo=errores_carpeta('marcas').'/'.date('YmdH').'_c'.floor((int)date('i')/10).'_'.$clave;
$usados=@filesize($cupo);
if ($usados!==false && $usados>=30)
{
	exit();
}
@file_put_contents($cupo, '.', FILE_APPEND);

//"modulo": lo que un módulo anota con window.pgErrores.registrar(). Ningún tipo del navegador se llama igual que los del
//servidor (php, excepcion, respuesta): el panel separa el origen por el tipo.
$tipos=array('js', 'promesa', 'recurso', 'ajax', 'red', 'modulo');
$niveles=array('js'=>'error', 'promesa'=>'error', 'recurso'=>'advertencia', 'ajax'=>'error', 'red'=>'aviso', 'modulo'=>'error');

//Ruta del navegador: [milisegundos (hora del navegador), tipo, texto]. v = vista, c = clic, s = elección en una lista,
//m = ventana, x = petición, e = error
$rc=array();
if (isset($datos['r']) && is_array($datos['r']))
{
	foreach (array_slice($datos['r'], -40) as $paso) {
		if (is_array($paso) && count($paso)>=3 && in_array($paso[1], array('v', 'c', 's', 'm', 'x', 'e'), true)) {
			$rc[]=array((int)round((float)$paso[0]/1000), $paso[1], errores_texto($paso[2], 200));
		}
	}
}
//Diferencia entre el reloj del navegador y el del servidor, para poner la ruta del navegador en hora del servidor
$desfase=isset($datos['h']) && is_numeric($datos['h']) ? time()-(int)round((float)$datos['h']/1000) : 0;
if (abs($desfase)<5)
{
	$desfase=0;
}
foreach ($rc as $i => $paso)
{
	$rc[$i][0]+=$desfase;
}

$pagina=isset($datos['p']) ? errores_texto($datos['p'], 200) : '';
$usuario=(int)$_SESSION['idusuario'];
$navegador=isset($_SERVER['HTTP_USER_AGENT']) ? errores_texto($_SERVER['HTTP_USER_AGENT'], 200) : '';
$ruta=!empty($ajustes['errores_rastro']) && $clave!='' ? errores_leer_ruta($clave, ERRORES_PASOS_RUTA) : array();

foreach (array_slice($datos['e'], 0, 10) as $e)
{
	if (!is_array($e) || !isset($e['tipo']) || !in_array($e['tipo'], $tipos, true)) {
		continue;
	}
	$mensaje=isset($e['mensaje']) ? errores_limpiar_mensaje($e['mensaje']) : '';
	if ($mensaje=='') {
		continue;
	}
	//Fuente: archivo del script con error, o la petición que falló (sin el dominio)
	$fuente=isset($e['fuente']) ? errores_texto(preg_replace('~^https?://[^/]+~i', '', (string)$e['fuente']), 200) : '';
	$fuente=preg_replace('~\?v=\d+$~', '', $fuente);
	$linea=isset($e['linea']) ? (int)$e['linea'] : 0;
	//Sin parámetros de la página: el mismo error es uno solo aunque cambie el ?id=
	$archivo=$fuente!='' ? $fuente : preg_replace('/\?.*$/s', '', $pagina);
	$traza=array();
	if (isset($e['pila']) && is_string($e['pila'])) {
		foreach (array_slice(explode("\n", $e['pila']), 0, 12) as $l) {
			$l=trim(preg_replace('~https?://[^/\s)]+~i', '', $l));
			if ($l!='') {
				$traza[]=errores_texto($l, 200);
			}
		}
	}
	$registro=array(
		'tipo'=>$e['tipo'],
		'nivel'=>$niveles[$e['tipo']],
		'mensaje'=>$mensaje,
		'archivo'=>$archivo,
		'linea'=>$linea,
		'traza'=>$traza,
		'f'=>$pagina,
		'u'=>$usuario,
		'ses'=>$clave,
		'navegador'=>$navegador,
		'ruta'=>$ruta,
		'rc'=>$rc
	);
	if (isset($e['detalle']) && is_string($e['detalle']) && $e['detalle']!='') {
		$registro['detalle']=errores_limpiar_mensaje($e['detalle']);
	}
	if (isset($e['estado'])) {
		$registro['s']=(int)$e['estado'];
	}
	$registro['firma']=errores_firma($registro['tipo'], $archivo, $linea, $mensaje);
	$registro['veces']=1;
	errores_guardar($registro);
}
?>
