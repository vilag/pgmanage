<?php
//Chat de soporte. Cualquier usuario con sesión: su propia conversación (botón flotante, scripts/soporte_chat.js).
//Solo developers: la bandeja con las conversaciones de todos (soporte.php, scripts/soporte.js).
//La revisión periódica de mensajes nuevos NO pasa por aquí sino por ajax/soporte_estado.php (sin base de datos).
session_start();
require_once "../modelos/Accesos.php";
require_once "../modelos/Soporte.php";
require_once "../config/seguridad.php";

$op=isset($_GET['op']) ? (string)$_GET['op'] : '';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function soporte_responder($datos, $codigo=200)
{
	http_response_code($codigo);
	//JSON_INVALID_UTF8_SUBSTITUTE: un dato mal codificado (por ejemplo, un nombre en la tabla usuario) no deja la respuesta vacía
	echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit();
}

if (!isset($_SESSION['idusuario']))
{
	soporte_responder(array('ok'=>false, 'message'=>'Sesión no iniciada'), 401);
}

//Las operaciones que modifican algo solo se aceptan por POST y desde las páginas del propio sistema: el encabezado
//X-Requested-With no se puede mandar desde otro sitio sin permiso del servidor, así que una página ajena no puede
//enviar mensajes a nombre del usuario.
$modifican=array('enviar', 'responder', 'estado_conversacion');
if (in_array($op, $modifican))
{
	if ($_SERVER['REQUEST_METHOD']!='POST') {
		soporte_responder(array('ok'=>false, 'message'=>'Use POST.'), 405);
	}
	if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])!='xmlhttprequest') {
		soporte_responder(array('ok'=>false, 'message'=>'Petición no válida.'), 403);
	}
}

$idusuario_sesion=(int)$_SESSION['idusuario'];

//Límite de mensajes por minuto (por sesión), para que un error del navegador o un abuso no llene la tabla
function soporte_permitir_envio()
{
	$ahora=time();
	$envios=isset($_SESSION['soporte_envios']) && is_array($_SESSION['soporte_envios']) ? $_SESSION['soporte_envios'] : array();
	$envios=array_values(array_filter($envios, function ($t) use ($ahora) { return $t>$ahora-60; }));
	if (count($envios)>=15) {
		return false;
	}
	$envios[]=$ahora;
	$_SESSION['soporte_envios']=$envios;
	return true;
}

//Por qué un mensaje quedó vacío al limpiarlo: los emojis se quitan (ver Soporte::limpiar_texto)
function soporte_motivo_vacio()
{
	$original=isset($_POST['texto']) && is_string($_POST['texto']) ? trim($_POST['texto']) : '';
	if ($original=='') {
		return 'Escriba un mensaje.';
	}
	if (!mb_check_encoding($original, 'UTF-8')) {
		return 'No se pudo enviar: el mensaje tiene caracteres no válidos.';
	}
	return 'No se pudo enviar: los emojis no son compatibles con el sistema. Escriba el mensaje con texto.';
}

$accesos=new Accesos();
$soporte=new Soporte();
$solo_soporte=array('conversaciones', 'mensajes', 'responder', 'estado_conversacion', 'usuarios');
//La categoría se consulta solo para las opciones de soporte: las del usuario no la necesitan
if (in_array($op, $solo_soporte) && !$accesos->es_developer($idusuario_sesion))
{
	soporte_responder(array('ok'=>false, 'message'=>'Solo soporte (developers) puede usar esta opción.'), 403);
}
if ($op!='enviar' && $op!='responder')
{
	//Solo enviar y responder cambian la sesión (límite de mensajes por minuto)
	session_write_close();
}

try {
	switch ($op)
		{
			//===== Usuario: su propia conversación =====

			case 'mis_mensajes':
				$desde=isset($_GET['desde']) ? (int)$_GET['desde'] : 0;
				$lista=$soporte->mensajes($idusuario_sesion, $desde);
				//Al usuario no se le dice qué developer respondió: para él todo es "Soporte"
				foreach ($lista as $i => $m) {
					$lista[$i]['autor']=$m['de_soporte'] ? 'Soporte' : '';
					$lista[$i]['pagina']='';
				}
				if (!empty($_GET['leer'])) {
					$soporte->marcar_leido_usuario($idusuario_sesion);
				}
				soporte_responder(array('ok'=>true, 'mensajes'=>$lista));
			break;

			case 'enviar':
				//Se desactiva en el panel de administración (config/ajustes_sistema.php)
				$ajustes=ajustes_sistema();
				if (empty($ajustes['soporte_activo'])) {
					soporte_responder(array('ok'=>false, 'message'=>'El chat de soporte está desactivado por el momento.'));
				}
				$texto=Soporte::limpiar_texto(isset($_POST['texto']) ? $_POST['texto'] : '');
				if ($texto=='') {
					soporte_responder(array('ok'=>false, 'message'=>soporte_motivo_vacio()));
				}
				if (!soporte_permitir_envio()) {
					soporte_responder(array('ok'=>false, 'message'=>'Está enviando muchos mensajes seguidos. Espere un minuto.'));
				}
				session_write_close();
				$id=$soporte->enviar_usuario($idusuario_sesion, $texto, isset($_POST['pagina']) ? $_POST['pagina'] : '');
				soporte_responder(array('ok'=>true, 'id'=>$id));
			break;

			//===== Soporte (developers) =====

			case 'conversaciones':
				if (!empty($_GET['sincronizar'])) {
					//Al abrir la bandeja se repone la señal por si el archivo se perdió
					$soporte->actualizar_senal_soporte();
				}
				soporte_responder(array('ok'=>true, 'conversaciones'=>$soporte->conversaciones()));
			break;

			case 'mensajes':
				$idusuario=isset($_GET['idusuario']) ? (int)$_GET['idusuario'] : 0;
				$desde=isset($_GET['desde']) ? (int)$_GET['desde'] : 0;
				$lista=$soporte->mensajes($idusuario, $desde);
				if (!empty($_GET['leer'])) {
					$soporte->marcar_leido_soporte($idusuario);
				}
				soporte_responder(array('ok'=>true, 'mensajes'=>$lista));
			break;

			case 'responder':
				$idusuario=isset($_POST['idusuario']) ? (int)$_POST['idusuario'] : 0;
				$texto=Soporte::limpiar_texto(isset($_POST['texto']) ? $_POST['texto'] : '');
				if ($texto=='') {
					soporte_responder(array('ok'=>false, 'message'=>soporte_motivo_vacio()));
				}
				if ($idusuario<=0 || $idusuario==$idusuario_sesion) {
					soporte_responder(array('ok'=>false, 'message'=>'Elija la conversación de otro usuario.'));
				}
				if (!$soporte->usuario_activo($idusuario)) {
					soporte_responder(array('ok'=>false, 'message'=>'El usuario no existe o está inactivo.'));
				}
				if (!soporte_permitir_envio()) {
					soporte_responder(array('ok'=>false, 'message'=>'Está enviando muchos mensajes seguidos. Espere un minuto.'));
				}
				session_write_close();
				$id=$soporte->enviar_soporte($idusuario, $idusuario_sesion, $texto);
				soporte_responder(array('ok'=>true, 'id'=>$id));
			break;

			case 'estado_conversacion':
				$idusuario=isset($_POST['idusuario']) ? (int)$_POST['idusuario'] : 0;
				$estado=isset($_POST['estado']) && $_POST['estado']=='resuelta' ? 'resuelta' : 'abierta';
				soporte_responder(array('ok'=>$soporte->cambiar_estado($idusuario, $estado), 'estado'=>$estado));
			break;

			case 'usuarios':
				//Sin el propio developer: no puede abrirse una conversación consigo mismo
				$usuarios=array_values(array_filter($soporte->usuarios_activos(), function ($u) use ($idusuario_sesion) {
					return $u['idusuario']!=$idusuario_sesion;
				}));
				soporte_responder(array('ok'=>true, 'usuarios'=>$usuarios));
			break;

			default:
				soporte_responder(array('ok'=>false, 'message'=>'Operación no válida.'), 400);
		}
} catch (Throwable $e) {
	$falta_tabla=stripos($e->getMessage(), 'soporte_')!==false && stripos($e->getMessage(), "doesn't exist")!==false;
	soporte_responder(array('ok'=>false, 'message'=>$falta_tabla
		? 'El chat de soporte no está instalado: ejecute sql/2026_12_03_soporte_chat.sql.'
		: 'No se pudo completar la operación. Intente de nuevo.'), 500);
}
?>
