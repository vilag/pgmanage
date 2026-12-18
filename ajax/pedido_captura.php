<?php
//Captura nueva de pedidos (pedido_captura.php, scripts/pedido_captura.js). Ver docs/pedido_captura.md.
//
//Reglas de todas las operaciones:
// - Sesión iniciada y los mismos permisos que sale_product.php.
// - Solo POST, desde este mismo sitio (Origin/Referer), con X-Requested-With y el token CSRF de la página.
// - El usuario y su lugar se leen de la base, nunca del navegador.
// - Los errores internos no se muestran: se registran en el log del servidor.
//
//Operaciones: iniciar, catalogo, clientes, cliente, historial, practica, guardar, comentario.
session_start();
require_once "../modelos/PedidoCaptura.php";
require_once "../config/seguridad.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Referrer-Policy: same-origin');

function captura_responder($datos, $codigo=200)
{
	http_response_code($codigo);
	echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit();
}

//La petición viene de una página de este mismo sitio (Origin o, si falta, Referer)
function captura_mismo_origen()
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

function captura_post($nombre)
{
	return isset($_POST[$nombre]) && is_string($_POST[$nombre]) ? $_POST[$nombre] : '';
}

if (!isset($_SESSION['idusuario']))
{
	captura_responder(array('ok'=>false, 'sesion'=>true, 'message'=>'Su sesión terminó. Inicie sesión de nuevo; lo capturado sigue guardado en este navegador.'), 401);
}
if ($_SERVER['REQUEST_METHOD']!='POST')
{
	captura_responder(array('ok'=>false, 'message'=>'Use POST.'), 405);
}
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])!='xmlhttprequest' || !captura_mismo_origen())
{
	captura_responder(array('ok'=>false, 'message'=>'Petición no válida.'), 403);
}
$token=isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
if (empty($_SESSION['pedido_captura_csrf']) || !hash_equals((string)$_SESSION['pedido_captura_csrf'], $token))
{
	captura_responder(array('ok'=>false, 'recargar'=>true, 'message'=>'La página caducó. Recárguela; lo capturado sigue guardado en este navegador.'), 403);
}
if (!PedidoCaptura::puede_capturar())
{
	captura_responder(array('ok'=>false, 'message'=>'No tiene permiso para capturar pedidos.'), 403);
}

$op=isset($_GET['op']) ? (string)$_GET['op'] : '';
$modelo=new PedidoCaptura();

try {
	$usuario=$modelo->usuario($_SESSION['idusuario']);
	if (!$usuario) {
		captura_responder(array('ok'=>false, 'message'=>'Su usuario no está activo.'), 403);
	}

	//Solo guardar y practica usan la sesión después (no guardar dos veces el mismo pedido; claves de práctica); las
	//demás la liberan ya para no detener otras pestañas del mismo usuario
	if ($op!='guardar' && $op!='practica') {
		session_write_close();
	}

	switch ($op) {
		case 'iniciar':
			require_once "../modelos/Accesos.php";
			$accesos=new Accesos();
			captura_responder(array('ok'=>true, 'opciones'=>PedidoCaptura::opciones($usuario['lugar']),
				'usuario'=>array('id'=>$usuario['idusuario'], 'nombre'=>$usuario['nombre'], 'lugar'=>$usuario['lugar']),
				'sugerencias'=>$modelo->sugerencias($usuario['idusuario']),
				'es_developer'=>$accesos->es_developer($usuario['idusuario'])));
			break;

		case 'catalogo':
			captura_responder(array('ok'=>true)+$modelo->catalogo());
			break;

		case 'clientes':
			captura_responder(array('ok'=>true)+$modelo->buscar_clientes(captura_post('texto'), $usuario['idusuario']));
			break;

		case 'cliente':
			captura_responder(array('ok'=>true, 'cliente'=>$modelo->cliente((int)captura_post('id'), $usuario['idusuario'])));
			break;

		case 'historial':
			//Pedidos anteriores para repetir sus productos: los del cliente elegido, o los de existencias (solo Fábrica)
			if (captura_post('existencias')==='1') {
				if (!PedidoCaptura::puede_existencias($usuario['lugar'])) {
					captura_responder(array('ok'=>false, 'message'=>'Solo los usuarios de Fábrica pueden capturar pedidos de existencias.'), 403);
				}
				$idcliente=PedidoCaptura::CLIENTE_EXISTENCIAS;
			} else {
				$idcliente=(int)captura_post('id');
				if ($idcliente==PedidoCaptura::CLIENTE_EXISTENCIAS) {
					$idcliente=0;
				}
			}
			captura_responder(array('ok'=>true, 'pedidos'=>$modelo->historial($idcliente)));
			break;

		case 'practica':
			//La guía paso a paso empezó un pedido de práctica: su clave queda marcada para que guardar la rechace
			$clave=captura_post('clave');
			if (!preg_match('/^[a-f0-9]{32}$/', $clave)) {
				captura_responder(array('ok'=>false, 'message'=>'Clave no válida.'), 400);
			}
			$practica=isset($_SESSION['pedido_captura_practica']) && is_array($_SESSION['pedido_captura_practica']) ? $_SESSION['pedido_captura_practica'] : array();
			$practica[$clave]=time();
			$_SESSION['pedido_captura_practica']=array_slice($practica, -50, 50, true);
			session_write_close();
			captura_responder(array('ok'=>true));
			break;

		case 'guardar':
			//Envío más grande que post_max_size: PHP descarta todo el formulario sin avisar
			if (!$_POST && !empty($_SERVER['CONTENT_LENGTH'])) {
				captura_responder(array('ok'=>false, 'message'=>'Los documentos pesan demasiado para enviarse juntos. Reduzca su tamaño e intente de nuevo.'));
			}
			//Clave única de cada captura (la genera la página): si la respuesta se perdió y el usuario vuelve a guardar,
			//se devuelve el pedido ya creado en lugar de crear otro
			$clave=captura_post('clave');
			if (!preg_match('/^[a-f0-9]{32}$/', $clave)) {
				captura_responder(array('ok'=>false, 'message'=>'Recargue la página e intente de nuevo.'));
			}
			//Un pedido de la práctica (guía paso a paso) nunca se guarda, aunque la página lo enviara
			if (isset($_SESSION['pedido_captura_practica']) && is_array($_SESSION['pedido_captura_practica'])
				&& isset($_SESSION['pedido_captura_practica'][$clave])) {
				captura_responder(array('ok'=>false, 'message'=>'Es un pedido de práctica: no se guarda. Salga de la práctica para capturar uno real.'), 409);
			}
			$hechos=isset($_SESSION['pedido_captura_hechos']) && is_array($_SESSION['pedido_captura_hechos']) ? $_SESSION['pedido_captura_hechos'] : array();
			if (isset($hechos[$clave])) {
				captura_responder(array('ok'=>true, 'repetido'=>true)+$hechos[$clave]);
			}
			$datos=json_decode(captura_post('datos'), true);
			$r=$modelo->guardar($datos, $usuario, (int)captura_post('segundos'));
			$hechos[$clave]=$r;
			$_SESSION['pedido_captura_hechos']=array_slice($hechos, -20, 20, true);
			session_write_close();
			//Para el resumen del panel (pedidos guardados con cada captura). Va después de guardar y no puede fallar: si
			//falta su tabla solo queda en el log.
			require_once "../modelos/PedidoCapturaUso.php";
			$uso=new PedidoCapturaUso();
			$uso->registrar_pedido($r['idpedido'], $usuario['idusuario']);
			captura_responder(array('ok'=>true)+$r);
			break;

		case 'comentario':
			//Comentario o sugerencia desde la confirmación del pedido. El pedido solo se asocia si este usuario lo
			//guardó en esta sesión; si no, se guarda el comentario sin pedido.
			$texto=str_replace(array("\r\n", "\r", "\t"), array("\n", "\n", " "), captura_post('comentario'));
			//La tabla es utf8 de 3 bytes: emojis y demás caracteres de 4 bytes se quitan; también los de control
			$texto=preg_replace('/[\x{10000}-\x{10FFFF}]|[\x00-\x09\x0B-\x1F\x7F]/u', '', $texto);
			$texto=trim((string)$texto);
			if ($texto==='') {
				captura_responder(array('ok'=>false, 'message'=>'Escriba su comentario antes de enviarlo.'));
			}
			if (mb_strlen($texto, 'UTF-8')>PedidoCaptura::COMENTARIO_MAX) {
				captura_responder(array('ok'=>false, 'message'=>'El comentario es muy largo: hasta '.PedidoCaptura::COMENTARIO_MAX.' caracteres.'));
			}
			$idpedido=(int)captura_post('idpedido');
			$hechos=isset($_SESSION['pedido_captura_hechos']) && is_array($_SESSION['pedido_captura_hechos']) ? $_SESSION['pedido_captura_hechos'] : array();
			$propio=false;
			foreach ($hechos as $h) {
				if (is_array($h) && isset($h['idpedido']) && (int)$h['idpedido']===$idpedido) {
					$propio=true;
					break;
				}
			}
			require_once "../modelos/PedidoCapturaUso.php";
			$uso=new PedidoCapturaUso();
			if (!$uso->registrar_comentario($usuario['idusuario'], $propio ? $idpedido : 0, $texto)) {
				captura_responder(array('ok'=>false, 'message'=>'No se pudo enviar el comentario. Intente más tarde.'));
			}
			captura_responder(array('ok'=>true));
			break;

		default:
			captura_responder(array('ok'=>false, 'message'=>'Operación no válida.'), 400);
	}
} catch (ErrorCaptura $e) {
	captura_responder(array('ok'=>false, 'message'=>$e->getMessage()));
} catch (Throwable $e) {
	error_log('pedido_captura '.$op.' usuario '.(int)$_SESSION['idusuario'].': '.$e->getMessage().' en '.$e->getFile().':'.$e->getLine());
	if (function_exists('errores_excepcion')) {
		errores_excepcion($e, 'pedido_captura '.$op);
	}
	captura_responder(array('ok'=>false, 'message'=>$op=='guardar'
		? 'No se pudo guardar el pedido y no se guardó nada. Intente de nuevo; si se repite, avise a soporte.'
		: 'Ocurrió un error. Intente de nuevo; si se repite, avise a soporte.'), 500);
}
?>
