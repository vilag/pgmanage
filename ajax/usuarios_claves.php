<?php
//Peticiones de usuarios_claves.php (nivel administrador): ver una contraseña (Accesos::ver_clave_usuario), exportar la
//lista con contraseñas (Accesos::exportar_usuarios) y consultar el historial de exportaciones.
//Reglas: solo POST, desde este mismo sitio, con X-Requested-With y el token CSRF de la página; el nivel administrador
//se revisa en la base en cada petición y cada consulta exige otra vez la contraseña de quien la pide.
session_start();
require_once "../modelos/Accesos.php";
require_once "../config/seguridad.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function claves_responder($datos, $codigo=200)
{
	http_response_code($codigo);
	echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit();
}

//La petición viene de una página de este mismo sitio (Origin o, si falta, Referer). Igual que ajax/panel_admin.php
function claves_mismo_origen()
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
	claves_responder(array('ok'=>false, 'message'=>'Sesión no iniciada.'), 401);
}
$idusuario_sesion=(int)$_SESSION['idusuario'];
//La sesión solo se lee: se libera para no bloquear otras peticiones del mismo usuario
$csrf_sesion=isset($_SESSION['claves_csrf']) ? (string)$_SESSION['claves_csrf'] : '';
session_write_close();

if ($_SERVER['REQUEST_METHOD']!='POST')
{
	claves_responder(array('ok'=>false, 'message'=>'Use POST.'), 405);
}
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])!='xmlhttprequest' || !claves_mismo_origen())
{
	claves_responder(array('ok'=>false, 'message'=>'Petición no válida.'), 403);
}
$token=isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
if ($csrf_sesion=='' || !hash_equals($csrf_sesion, $token))
{
	claves_responder(array('ok'=>false, 'message'=>'La página caducó. Recárguela.'), 403);
}

$accesos=new Accesos();
switch (isset($_GET['op']) ? (string)$_GET['op'] : '')
	{
		case 'ver':
			$clave=isset($_POST['clave']) && is_string($_POST['clave']) ? $_POST['clave'] : '';
			$idusuario=isset($_POST['idusuario']) ? (int)$_POST['idusuario'] : 0;
			$r=$accesos->ver_clave_usuario($idusuario_sesion, $clave, $idusuario);
			claves_responder($r, $r['ok'] ? 200 : 403);
		break;

		//Lista completa con contraseñas para el Excel (lo arma el navegador). Pide la contraseña y queda en el historial.
		case 'exportar':
			$clave=isset($_POST['clave']) && is_string($_POST['clave']) ? $_POST['clave'] : '';
			$r=$accesos->exportar_usuarios($idusuario_sesion, $clave);
			claves_responder($r, $r['ok'] ? 200 : 403);
		break;

		//Historial de exportaciones: solo lectura, nivel administrador
		case 'historial':
			if (!$accesos->es_admin_sistema($idusuario_sesion)) {
				claves_responder(array('ok'=>false, 'message'=>'No tiene acceso a esta consulta.'), 403);
			}
			$rspta=$accesos->listar_exportaciones();
			if (!$rspta) {
				claves_responder(array('ok'=>false, 'message'=>'No se pudo consultar el historial (¿falta ejecutar sql/2026_12_08_exportacion_usuarios.sql?).'), 500);
			}
			$filas=array();
			while ($reg = $rspta->fetch_object()) {
				$filas[]=array('fecha'=>(string)$reg->fecha, 'nombre'=>trim((string)$reg->nombre), 'usuario'=>(string)$reg->login,
					'num_usuarios'=>(int)$reg->num_usuarios, 'ip'=>(string)$reg->ip);
			}
			claves_responder(array('ok'=>true, 'filas'=>$filas));
		break;

		default:
			claves_responder(array('ok'=>false, 'message'=>'Operación no válida.'), 400);
	}
?>
