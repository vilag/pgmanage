<?php
//Aviso de la nueva captura de pedidos (scripts/pedido_eleccion.js): registra lo que eligió el usuario en Pedidos >
//Nuevo, o en "Usar la captura anterior" de la captura nueva. Solo mientras la captura nueva esté activa para todos.
//Ver docs/pedido_captura.md («Aviso de la nueva versión»).
//
//Reglas: solo POST, desde este mismo sitio (Origin/Referer), con X-Requested-With y el token CSRF que pone
//header_selector.php. El usuario se toma de la sesión. Si no se puede registrar, responde igual: la página abre la
//captura elegida de todos modos.
session_start();
//Como las demás peticiones: el modelo abre la conexión y con ella se aplican el modo mantenimiento y el cierre por
//inactividad (config/politicas.php) antes de todo lo demás
require_once "../modelos/PedidoCapturaUso.php";
require_once "../config/seguridad.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Referrer-Policy: same-origin');

function eleccion_responder($datos, $codigo=200)
{
	http_response_code($codigo);
	echo json_encode($datos, JSON_UNESCAPED_UNICODE);
	exit();
}

//La petición viene de una página de este mismo sitio (Origin o, si falta, Referer)
function eleccion_mismo_origen()
{
	$host=isset($_SERVER['HTTP_HOST']) ? strtolower((string)$_SERVER['HTTP_HOST']) : '';
	$url=!empty($_SERVER['HTTP_ORIGIN']) ? (string)$_SERVER['HTTP_ORIGIN'] : (!empty($_SERVER['HTTP_REFERER']) ? (string)$_SERVER['HTTP_REFERER'] : '');
	if ($host=='' || $url=='') {
		return false;
	}
	$partes=parse_url($url);
	if (!$partes || empty($partes['host'])) {
		return false;
	}
	$origen=strtolower($partes['host']).(isset($partes['port']) ? ':'.$partes['port'] : '');
	return hash_equals($host, $origen);
}

if (!isset($_SESSION['idusuario']))
{
	eleccion_responder(array('ok'=>false, 'message'=>'Sesión no iniciada.'), 401);
}
if ($_SERVER['REQUEST_METHOD']!='POST')
{
	eleccion_responder(array('ok'=>false, 'message'=>'Use POST.'), 405);
}
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])!='xmlhttprequest' || !eleccion_mismo_origen())
{
	eleccion_responder(array('ok'=>false, 'message'=>'Petición no válida.'), 403);
}
$token=isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
if (empty($_SESSION['pedido_eleccion_csrf']) || !hash_equals((string)$_SESSION['pedido_eleccion_csrf'], $token))
{
	eleccion_responder(array('ok'=>false, 'message'=>'La página caducó.'), 403);
}
$idusuario=(int)$_SESSION['idusuario'];
//No se vuelve a usar la sesión: se libera para no detener otras pestañas del usuario
session_write_close();

$eleccion=isset($_POST['eleccion']) && is_string($_POST['eleccion']) ? $_POST['eleccion'] : '';
if ($eleccion!=='nueva' && $eleccion!=='anterior')
{
	eleccion_responder(array('ok'=>false, 'message'=>'Elección no válida.'), 400);
}

//Con la captura nueva inactiva no hay aviso: no se registra nada
$ajustes=ajustes_sistema();
if (empty($ajustes['pedido_nuevo_activo']))
{
	eleccion_responder(array('ok'=>true, 'registrado'=>false));
}

$uso=new PedidoCapturaUso();
eleccion_responder(array('ok'=>true, 'registrado'=>$uso->registrar_eleccion($idusuario, $eleccion)));
?>
