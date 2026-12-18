<?php
//Panel de administración del sistema (panel_admin.php, scripts/panel_admin.js). Solo developers.
//
//Reglas de todas las operaciones:
// - Solo POST, desde este mismo sitio (Origin/Referer), con el token CSRF de la página y X-Requested-With.
// - La categoría developer se revisa en la base en cada petición (no se confía en el menú guardado en la sesión).
// - Leer o cambiar ajustes exige haber pasado la verificación (contraseña + código) hace menos de 15 min de
//   inactividad y menos de 2 h en total.
// - Los errores internos nunca se muestran: se registran en el log del servidor.
session_start();
require_once "../modelos/Accesos.php";
require_once "../modelos/PanelAdmin.php";
require_once "../config/seguridad.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Referrer-Policy: same-origin');

function panel_responder($datos, $codigo=200)
{
	http_response_code($codigo);
	//Minutos que le quedan a la verificación tras esta petición (solo en las operaciones verificadas)
	if (isset($GLOBALS['panel_minutos']) && !isset($datos['restante'])) {
		$datos['restante']=$GLOBALS['panel_minutos'];
	}
	echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit();
}

//La petición viene de una página de este mismo sitio (Origin o, si falta, Referer)
function panel_mismo_origen()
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

function panel_huella()
{
	return hash('sha256', isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '');
}

//Minutos que le quedan a la verificación del panel (0 = no está verificado o ya caducó)
function panel_restante($idusuario, $renovar)
{
	$a=isset($_SESSION['panel_auth']) && is_array($_SESSION['panel_auth']) ? $_SESSION['panel_auth'] : null;
	$ahora=time();
	if (!$a || (int)$a['idusuario']!=$idusuario || !hash_equals((string)$a['huella'], panel_huella())
		|| $ahora-(int)$a['ultimo']>PanelAdmin::MINUTOS_INACTIVO*60 || $ahora-(int)$a['desde']>PanelAdmin::MINUTOS_MAXIMO*60) {
		unset($_SESSION['panel_auth']);
		return 0;
	}
	if ($renovar) {
		$_SESSION['panel_auth']['ultimo']=$ahora;
		$a['ultimo']=$ahora;
	}
	$por_inactividad=PanelAdmin::MINUTOS_INACTIVO*60-($ahora-(int)$a['ultimo']);
	$por_maximo=PanelAdmin::MINUTOS_MAXIMO*60-($ahora-(int)$a['desde']);
	return max(1, (int)ceil(min($por_inactividad, $por_maximo)/60));
}

//Verificación correcta: id de sesión nuevo (el anterior deja de servir) y token CSRF nuevo
function panel_iniciar($idusuario)
{
	session_regenerate_id(true);
	$_SESSION['panel_auth']=array('idusuario'=>$idusuario, 'desde'=>time(), 'ultimo'=>time(), 'huella'=>panel_huella());
	$_SESSION['panel_csrf']=bin2hex(random_bytes(32));
	return array('ok'=>true, 'csrf'=>$_SESSION['panel_csrf'], 'restante'=>panel_restante($idusuario, false));
}

function panel_post($nombre)
{
	return isset($_POST[$nombre]) && is_string($_POST[$nombre]) ? $_POST[$nombre] : '';
}

if (!isset($_SESSION['idusuario']))
{
	panel_responder(array('ok'=>false, 'message'=>'Sesión no iniciada.'), 401);
}
$idusuario=(int)$_SESSION['idusuario'];

if ($_SERVER['REQUEST_METHOD']!='POST')
{
	panel_responder(array('ok'=>false, 'message'=>'Use POST.'), 405);
}
if (!isset($_SERVER['HTTP_X_REQUESTED_WITH']) || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])!='xmlhttprequest' || !panel_mismo_origen())
{
	panel_responder(array('ok'=>false, 'message'=>'Petición no válida.'), 403);
}
$token=isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
if (empty($_SESSION['panel_csrf']) || !hash_equals((string)$_SESSION['panel_csrf'], $token))
{
	panel_responder(array('ok'=>false, 'recargar'=>true, 'message'=>'La página caducó. Recárguela.'), 403);
}

$accesos=new Accesos();
if (!$accesos->es_developer($idusuario))
{
	unset($_SESSION['panel_auth'], $_SESSION['panel_inscripcion']);
	panel_responder(array('ok'=>false, 'message'=>'Solo un developer puede usar el panel.'), 403);
}

$op=isset($_GET['op']) ? (string)$_GET['op'] : '';
$entorno=PanelAdmin::entorno();
if (!$entorno['ok'] && $op!='estado')
{
	panel_responder(array('ok'=>false, 'message'=>'El panel no está configurado en este servidor (config/entorno_admin.php).'), 503);
}

$panel=new PanelAdmin();
$sin_verificacion=array('estado', 'autenticar', 'iniciar_inscripcion', 'confirmar_inscripcion');
if (!in_array($op, $sin_verificacion))
{
	//Las actualizaciones automáticas del Monitor BD no cuentan como actividad: el panel se cierra igual si nadie lo usa
	$automatica=in_array($op, array('monitor_resumen', 'monitor_vivo')) && panel_post('auto')==='1';
	$GLOBALS['panel_minutos']=panel_restante($idusuario, !$automatica);
	if ($GLOBALS['panel_minutos']==0) {
		unset($GLOBALS['panel_minutos']);
		panel_responder(array('ok'=>false, 'verificar'=>true, 'message'=>'Vuelva a verificar su identidad para continuar.'), 401);
	}
}

try {
	switch ($op)
		{
			case 'estado':
				$r=array('ok'=>true, 'configurado'=>$entorno['ok'], 'motivo'=>$entorno['motivo'], 'inscrito'=>false, 'restante'=>0,
					'minutos_inactivo'=>PanelAdmin::MINUTOS_INACTIVO);
				if ($entorno['ok']) {
					$totp=$panel->estado_totp($idusuario);
					$r['inscrito']=$totp!='no';
					//Inscrito con otra llave (base copiada de producción): se vuelve a configurar con el código de instalación
					$r['reinscribir']=$totp=='ilegible';
					$r['emisor']=PanelAdmin::emisor();
					$r['restante']=$r['reinscribir'] ? 0 : panel_restante($idusuario, false);
				} else {
					//Valores al azar para copiar a config/entorno_admin.php (no se guardan en ningún lado)
					$r['sugeridos']=PanelAdmin::valores_sugeridos();
				}
				panel_responder($r);
			break;

			case 'autenticar':
				//Un intento nuevo anula la verificación anterior: si falla, el panel queda cerrado en esta sesión
				unset($_SESSION['panel_auth']);
				//Inscrito con otra llave: no cuenta como intento fallido; el panel ofrece volver a configurarlo
				if ($panel->estado_totp($idusuario)=='ilegible') {
					panel_responder(array('ok'=>false, 'reinscribir'=>true, 'message'=>'Su código de verificación se configuró en otro servidor (por ejemplo, la base se copió de producción) y aquí no se puede leer. Vuelva a configurarlo con el código de instalación de este servidor.'));
				}
				$panel->autenticar($idusuario, panel_post('clave'), panel_post('codigo'));
				panel_responder(panel_iniciar($idusuario));
			break;

			case 'iniciar_inscripcion':
				$secreto=$panel->iniciar_inscripcion($idusuario, panel_post('clave'), panel_post('codigo_instalacion'));
				//El secreto queda solo en la sesión hasta que se confirme con el primer código de la app
				$_SESSION['panel_inscripcion']=array('idusuario'=>$idusuario, 'secreto'=>base64_encode($secreto),
					'hasta'=>time()+PanelAdmin::MINUTOS_INSCRIPCION*60);
				$base32=PanelAdmin::base32_codificar($secreto);
				$ctx=$accesos->contexto_menu($idusuario);
				panel_responder(array('ok'=>true, 'secreto'=>trim(chunk_split($base32, 4, ' ')), 'emisor'=>PanelAdmin::emisor(),
					'uri'=>PanelAdmin::uri_otpauth($base32, $ctx['login'] ? $ctx['login'] : 'u'.$idusuario)));
			break;

			case 'confirmar_inscripcion':
				$p=isset($_SESSION['panel_inscripcion']) ? $_SESSION['panel_inscripcion'] : null;
				if (!$p || (int)$p['idusuario']!=$idusuario || time()>(int)$p['hasta']) {
					unset($_SESSION['panel_inscripcion']);
					throw new ErrorPanel('El tiempo para confirmar terminó. Empiece de nuevo.');
				}
				$panel->confirmar_inscripcion($idusuario, base64_decode($p['secreto']), panel_post('codigo'));
				unset($_SESSION['panel_inscripcion']);
				//Contraseña, código de instalación y un código válido: queda verificado
				panel_responder(panel_iniciar($idusuario));
			break;

			case 'leer':
				$definiciones=array();
				foreach (ajustes_definiciones() as $clave => $d) {
					$definiciones[$clave]=array_intersect_key($d, array_flip(array('tipo', 'seccion', 'etiqueta', 'ayuda', 'min', 'max', 'min_activo', 'critico')));
				}
				$flujos=array('activo'=>flujo_carpeta()!='');
				if ($flujos['activo']) {
					$flujos['ajustes']=flujo_ajustes(true);
					$flujos['carpeta']=flujo_carpeta();
				}
				panel_responder(array('ok'=>true, 'ajustes'=>$panel->valores(), 'definiciones'=>$definiciones,
					'menu'=>$accesos->info_menu_global(), 'flujos'=>$flujos, 'restante'=>panel_restante($idusuario, false)));
			break;

			case 'guardar':
				$cambios=json_decode(panel_post('cambios'), true);
				$n=$panel->guardar_ajustes($idusuario, $cambios);
				panel_responder(array('ok'=>true, 'cambiados'=>$n, 'ajustes'=>$panel->valores()));
			break;

			case 'menu_global':
				$cambio=$panel->cambiar_menu_global($idusuario, panel_post('menu_nuevo')==='1');
				//Quien cambia el menú lo ve en su siguiente página, sin esperar a que caduque su menú guardado
				unset($_SESSION['ctx_menu']);
				panel_responder(array('ok'=>true, 'cambiados'=>$cambio ? 1 : 0, 'menu'=>$accesos->info_menu_global()));
			break;

			case 'guardar_flujos':
				$campos=array('captura', 'interfaz', 'capturas_pantalla', 'muestreo', 'max_mb_dia', 'excluir_usuarios', 'nocturna', 'dias_conservar');
				$entrada=array();
				foreach ($campos as $c) {
					$entrada[$c]=panel_post($c);
				}
				panel_responder(array('ok'=>true, 'ajustes'=>$panel->guardar_flujos($idusuario, $entrada)));
			break;

			case 'bitacora':
				panel_responder(array('ok'=>true, 'bitacora'=>$panel->listar_bitacora(200)));
			break;

			case 'uso_pedidos':
				//Cuántos usuarios usan cada captura de pedidos (solo tiene datos con la captura nueva activa para todos)
				require_once "../modelos/PedidoCapturaUso.php";
				$uso=new PedidoCapturaUso();
				//Con los comentarios de la confirmación del pedido (null si falta su tabla)
				panel_responder(array('ok'=>true, 'comentarios'=>$uso->comentarios())+$uso->resumen());
			break;

			case 'monitor_resumen':
				//Conexiones, consultas y módulos del periodo, de los archivos del monitor (no consulta la base, salvo
				//los nombres de los usuarios)
				require_once "../modelos/MonitorBD.php";
				$monitor=new MonitorBD();
				panel_responder(array('ok'=>true)+$monitor->resumen(panel_post('periodo')));
			break;

			case 'monitor_vivo':
				//Conexiones abiertas ahora del usuario de la base (SHOW PROCESSLIST) y sus límites
				require_once "../modelos/MonitorBD.php";
				$monitor=new MonitorBD();
				panel_responder(array('ok'=>true)+$monitor->vivo());
			break;

			case 'errores_resumen':
				//Errores del periodo agrupados (modelos/ErroresSistema.php): lee los archivos del registro, sin la base
				require_once "../modelos/ErroresSistema.php";
				$errores=new ErroresSistema();
				panel_responder(array('ok'=>true)+$errores->resumen(panel_post('periodo'), array(
					'estado'=>panel_post('estado'), 'origen'=>panel_post('origen'), 'sin_avisos'=>panel_post('sin_avisos')==='1',
					'texto'=>substr(panel_post('texto'), 0, 100))));
			break;

			case 'errores_detalle':
				//Las últimas veces de un error con su ruta; la base solo para los nombres de los usuarios
				require_once "../modelos/ErroresSistema.php";
				$errores=new ErroresSistema();
				panel_responder(array('ok'=>true)+$errores->detalle(panel_post('firma'), panel_post('periodo')));
			break;

			case 'errores_estado':
				require_once "../modelos/ErroresSistema.php";
				$errores=new ErroresSistema();
				panel_responder(array('ok'=>true, 'marca'=>$errores->cambiar_estado(panel_post('firma'), panel_post('estado'), $idusuario)));
			break;

			case 'cerrar':
				unset($_SESSION['panel_auth'], $GLOBALS['panel_minutos']);
				$panel->bitacora($idusuario, 'cerrar');
				panel_responder(array('ok'=>true, 'restante'=>0));
			break;

			default:
				panel_responder(array('ok'=>false, 'message'=>'Operación no válida.'), 400);
		}
} catch (ErrorPanel $e) {
	panel_responder(array('ok'=>false, 'message'=>$e->getMessage()));
} catch (Throwable $e) {
	error_log('panel_admin ['.$op.']: '.$e->getMessage());
	if (function_exists('errores_excepcion')) {
		errores_excepcion($e, 'panel_admin '.$op);
	}
	$falta_tabla=stripos($e->getMessage(), "doesn't exist")!==false;
	panel_responder(array('ok'=>false, 'message'=>$falta_tabla
		? 'Faltan tablas del panel: ejecute sql/2026_12_04_panel_admin.sql.'
		: 'No se pudo completar la operación. Intente de nuevo.'), 500);
}
?>
