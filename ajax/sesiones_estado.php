<?php
//Revisión periódica de la columna "Sesión" de usuarios_claves.php (solo administrador del sistema y developer).
//Ver config/sesiones_presencia.php.
//
//Para no afectar el rendimiento:
// - Normalmente NO abre conexión a la base: lee los archivos de sesiones y el menú guardado en la sesión.
//   Solo si ese menú ya caducó pregunta a la base la categoría, y lo recuerda 5 minutos.
// - read_and_close: lee la sesión sin escribirla. Esta petición se repite cada pocos segundos: si contara como
//   actividad, la sesión de quien deja la pantalla abierta nunca caducaría (está en politicas_exentos()).
session_start(array('read_and_close'=>true));
require_once "../config/seguridad.php";
require_once "../config/sesiones_presencia.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function sesiones_responder($datos, $codigo=200)
{
	http_response_code($codigo);
	echo json_encode($datos, JSON_UNESCAPED_UNICODE);
	exit();
}

if (!isset($_SESSION['idusuario']))
{
	sesiones_responder(array('ok'=>false, 'motivo'=>'sesion', 'message'=>'Sesión no iniciada'), 401);
}
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])!='xmlhttprequest')
{
	sesiones_responder(array('ok'=>false, 'message'=>'Petición no válida.'), 403);
}

//Cierre por inactividad de quien consulta: esta revisión no cuenta como actividad y, si su sesión ya caducó, avisa
//para que la pantalla vaya al inicio de sesión. Ajustes de la copia en archivo, sin base.
$ajustes=ajustes_sistema(false);
$limite=(int)$ajustes['sesion_inactividad_minutos']*60;
if ($limite>0 && !empty($_SESSION['ultima_actividad']) && time()-(int)$_SESSION['ultima_actividad']>$limite)
{
	sesiones_responder(array('ok'=>false, 'motivo'=>'inactividad', 'message'=>'Su sesión se cerró por inactividad.'), 401);
}

//Nivel administrador: del menú guardado en la sesión (header_selector.php) mientras no caduque; si no, de lo que
//esta misma petición recordó hace menos de 5 minutos; si no, de la base.
$idusuario=(int)$_SESSION['idusuario'];
$ctx=null;
if (isset($_SESSION['ctx_menu']['idusuario'], $_SESSION['ctx_menu']['hasta'], $_SESSION['ctx_menu']['ctx'])
	&& $_SESSION['ctx_menu']['idusuario']==$idusuario && (int)$_SESSION['ctx_menu']['hasta']>=time()) {
	$ctx=$_SESSION['ctx_menu']['ctx'];
} elseif (isset($_SESSION['presencia_admin']['idusuario'], $_SESSION['presencia_admin']['hasta'])
	&& $_SESSION['presencia_admin']['idusuario']==$idusuario && (int)$_SESSION['presencia_admin']['hasta']>=time()) {
	$ctx=$_SESSION['presencia_admin'];
} else {
	require_once "../modelos/Accesos.php";
	$accesos=new Accesos();
	$c=$accesos->contexto_menu($idusuario);
	$ctx=array('idusuario'=>$idusuario, 'hasta'=>time()+300, 'es_admin'=>!empty($c['es_admin']), 'es_developer'=>!empty($c['es_developer']));
	//Solo se guarda este dato: abrir y guardar la sesión no cambia la última actividad (config/politicas.php)
	if (!headers_sent() && @session_start()) {
		$_SESSION['presencia_admin']=$ctx;
		session_write_close();
	}
}
if (empty($ctx['es_admin']))
{
	sesiones_responder(array('ok'=>false, 'message'=>'No tiene acceso a esta consulta.'), 403);
}

//Los administradores no ven a los developers (tampoco aparecen en la tabla)
$usuarios=array();
foreach (presencia_listar(!empty($ctx['es_developer'])) as $id => $p) {
	$usuarios[(string)$id]=array('activa'=>$p['activa'], 'ultima'=>$p['ultima']);
}
sesiones_responder(array('ok'=>true, 'ahora'=>time(), 'ventana_min'=>(int)round(presencia_ventana()/60),
	'inactividad_min'=>(int)$ajustes['sesion_inactividad_minutos'], 'usuarios'=>(object)$usuarios));
?>
