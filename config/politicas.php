<?php
//Políticas que se aplican a TODAS las vistas y peticiones, según los ajustes del panel de administración:
// - Modo mantenimiento: solo los developers pueden usar el sistema.
// - Cierre de sesión por inactividad.
//
//Se llama desde config/Conexion.php (todas las peticiones AJAX y lo que use la base) y desde header_selector.php
//(todas las vistas). Corre una sola vez por petición. Ninguna falla de aquí interrumpe al sistema: si algo no se
//puede revisar, se deja pasar (el sistema funciona como antes de existir el panel).
//
//Muchas peticiones de ajax/ no inician sesión. Para revisarlas igual, si el navegador mandó la cookie de sesión, la
//sesión se abre un momento aquí y se cierra enseguida (el script puede volver a abrirla después sin problema).
require_once __DIR__.'/ajustes_sistema.php';
//Sesiones activas (columna "Sesión" de usuarios_claves.php): un archivo por sesión, sin base
require_once __DIR__.'/sesiones_presencia.php';

if (!function_exists('politicas_aplicar'))
{
	//Ruta del script relativa a la raíz del proyecto, con / ('' si no se puede saber)
	function politicas_script()
	{
		$ruta=isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;
		if (!$ruta) {
			return '';
		}
		$ruta=str_replace('\\', '/', $ruta);
		$raiz=str_replace('\\', '/', dirname(__DIR__)).'/';
		if (strncasecmp($ruta, $raiz, strlen($raiz))!=0) {
			return '';
		}
		return substr($ruta, strlen($raiz));
	}

	//Inicio y cierre de sesión: nunca se bloquean (el developer debe poder entrar durante el mantenimiento;
	//ajax/usuario.php revisa el mantenimiento al iniciar sesión). soporte_estado.php y sesiones_estado.php hacen su
	//propia revisión: se repiten cada pocos segundos y no deben contar como actividad.
	function politicas_exentos()
	{
		return array('ajax/usuario.php', 'login.php', 'index.php', 'ajax/soporte_estado.php', 'ajax/sesiones_estado.php');
	}

	//Petición automática de una pantalla (p. ej. las notificaciones de list_pedidos.php cada 50 s): se revisa la
	//inactividad, pero no cuenta como actividad. Si contara, quien deja esa pantalla abierta nunca se desconectaría.
	//El encabezado solo puede hacer que una petición propia NO cuente: no da ningún permiso.
	function politicas_es_sondeo()
	{
		return !empty($_SERVER['HTTP_X_SONDEO']);
	}

	//Solo para developers (lo revisan con la base): deben seguir abiertos para poder quitar el mantenimiento
	function politicas_exentos_mantenimiento()
	{
		return array('panel_admin.php', 'ajax/panel_admin.php');
	}

	function politicas_es_developer($idusuario)
	{
		if ($idusuario<=0) {
			return false;
		}
		//Menú guardado en la sesión por header_selector.php (incluye la categoría), mientras no haya caducado: así,
		//quien deja de ser developer pierde el paso libre en un minuto aunque solo haga peticiones AJAX
		if (isset($_SESSION['ctx_menu']['ctx'], $_SESSION['ctx_menu']['idusuario'], $_SESSION['ctx_menu']['hasta'])
			&& $_SESSION['ctx_menu']['idusuario']==$idusuario && (int)$_SESSION['ctx_menu']['hasta']>=time()) {
			return !empty($_SESSION['ctx_menu']['ctx']['es_developer']);
		}
		//Sin menú guardado o caducado: se pregunta a la base (solo pasa durante el mantenimiento)
		global $conexion;
		try {
			if (!isset($conexion) || !($conexion instanceof mysqli)) {
				require_once __DIR__.'/Conexion.php';
			}
			$stmt=$conexion->prepare("SELECT 1 FROM usuario_categoria uc
				INNER JOIN categoria_usuario c ON c.idcategoria_usuario=uc.idcategoria_usuario
				WHERE uc.idusuario=? AND c.clave='developer'");
			if (!$stmt) {
				return false;
			}
			$stmt->bind_param('i', $idusuario);
			$stmt->execute();
			$stmt->store_result();
			$es=$stmt->num_rows>0;
			$stmt->close();
			return $es;
		} catch (Throwable $e) {
			return false;
		}
	}

	function politicas_cerrar_sesion()
	{
		$_SESSION=array();
		if (ini_get('session.use_cookies') && !headers_sent()) {
			$p=session_get_cookie_params();
			setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
		}
		@session_destroy();
	}

	//Termina la petición: JSON para AJAX, página o redirección para las vistas
	function politicas_salir($es_ajax, $motivo, $mensaje)
	{
		if (!headers_sent()) {
			header('Cache-Control: no-store');
		}
		if ($es_ajax) {
			if (!headers_sent()) {
				http_response_code($motivo=='mantenimiento' ? 503 : 401);
				header('Content-Type: application/json; charset=utf-8');
				if ($motivo=='mantenimiento') {
					header('Retry-After: 300');
				}
			}
			echo json_encode(array('ok'=>false, 'error'=>true, 'motivo'=>$motivo, 'message'=>$mensaje), JSON_UNESCAPED_UNICODE);
			exit();
		}

		if ($motivo=='inactividad') {
			$destino='login.php?motivo=inactividad';
			if (!headers_sent()) {
				header('Location: '.$destino);
			} else {
				echo '<script>location.href='.json_encode($destino).';</script>';
			}
			exit();
		}

		//Página de mantenimiento: sin el menú ni nada del sistema
		if (!headers_sent()) {
			http_response_code(503);
			header('Retry-After: 300');
			header('Content-Type: text/html; charset=utf-8');
		}
		while (ob_get_level()>0) {
			ob_end_clean();
		}
		echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			.'<title>Sistema en mantenimiento</title></head>'
			.'<body style="font-family: Arial, sans-serif; background-color: #F2F5F7; color: #2A3F54; text-align: center; padding: 60px 20px;">'
			.'<div style="max-width: 520px; margin: 0 auto; background-color: #fff; border-radius: 8px; padding: 30px; box-shadow: 0 2px 14px rgba(0,0,0,0.12);">'
			.'<h2 style="margin-top: 0;">Sistema en mantenimiento</h2>'
			.'<p style="font-size: 15px; line-height: 1.5;">'.nl2br(htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8')).'</p>'
			.'<p><a href="ajax/usuario.php?op=salir" style="color: #2A3F54;">Cerrar sesión</a></p>'
			.'</div></body></html>';
		exit();
	}

	function politicas_aplicar()
	{
		static $hecho=false;
		if ($hecho || PHP_SAPI=='cli') {
			return;
		}
		$hecho=true;

		try {
			$script=politicas_script();
			if ($script=='' || in_array($script, politicas_exentos())) {
				return;
			}
			$es_ajax=strncmp($script, 'ajax/', 5)==0;
			$ajustes=ajustes_sistema();

			//La sesión del script, o abierta aquí un momento si el navegador mandó la cookie
			$abierta_aqui=false;
			if (session_status()==PHP_SESSION_NONE && !empty($_COOKIE[session_name()]) && !headers_sent()) {
				$limitador=session_cache_limiter();
				//Sin encabezados de caché: el script decide los suyos
				session_cache_limiter('');
				$abierta_aqui=@session_start();
				//Con la sesión abierta PHP no deja cambiarlo (avisa y el aviso rompe el JSON): se restaura al cerrarla
				if (!$abierta_aqui) {
					session_cache_limiter($limitador);
				}
			}
			$idusuario=(session_status()==PHP_SESSION_ACTIVE && isset($_SESSION['idusuario'])) ? (int)$_SESSION['idusuario'] : 0;
			//Monitor BD: muchas peticiones no tienen la sesión abierta al terminar; el usuario se anota aquí
			if ($idusuario>0 && isset($GLOBALS['monitor_bd'])) {
				$GLOBALS['monitor_bd']['usuario']=$idusuario;
			}

			//Inactividad. Una sesión sin marca (iniciada antes de existir esta regla) empieza a contar ahora.
			if ($idusuario>0) {
				$limite=(int)$ajustes['sesion_inactividad_minutos']*60;
				$ultima=isset($_SESSION['ultima_actividad']) ? (int)$_SESSION['ultima_actividad'] : 0;
				if ($limite>0 && $ultima>0 && time()-$ultima>$limite) {
					presencia_cerrar();
					politicas_cerrar_sesion();
					politicas_salir($es_ajax, 'inactividad', 'Su sesión se cerró por inactividad. Vuelva a iniciar sesión.');
				}
				//Se actualiza como máximo una vez por minuto, para no reescribir la sesión en cada petición. Las peticiones
				//automáticas (politicas_es_sondeo) no cuentan.
				if (time()-$ultima>=60 && !politicas_es_sondeo()) {
					$_SESSION['ultima_actividad']=time();
					presencia_marcar();
				}
			}

			if (!empty($ajustes['mantenimiento_activo']) && !in_array($script, politicas_exentos_mantenimiento())
				&& !politicas_es_developer($idusuario)) {
				if ($abierta_aqui) {
					session_write_close();
				}
				politicas_salir($es_ajax, 'mantenimiento', $ajustes['mantenimiento_mensaje']);
			}

			if ($abierta_aqui) {
				session_write_close();
				//Si el script abre su sesión después, manda sus encabezados de caché de siempre
				session_cache_limiter($limitador);
			}
		} catch (Throwable $e) {
			//Nunca interrumpe al sistema
		}
	}
}
?>
