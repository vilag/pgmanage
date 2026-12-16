<?php
//Sesiones activas de los usuarios, para la columna "Sesión" de usuarios_claves.php (ajax/sesiones_estado.php).
//
//SIN base de datos (el hosting limita las conexiones): un archivo vacío por sesión en <carpeta de datos>/sesiones,
//cuya fecha de modificación es la última actividad. Se toca como máximo una vez por minuto (config/politicas.php, al
//mismo tiempo que $_SESSION['ultima_actividad']) y al iniciar sesión (ajax/usuario.php).
//
//Nombre del archivo: <u|d><idusuario>_<ficha>. d = developer (no se muestra a los administradores). La ficha se
//guarda en la sesión al iniciarla y sobrevive a session_regenerate_id: así cada navegador tiene su propio archivo.
//Al cerrar sesión (o al cerrarse por inactividad) el archivo se renombra a .cerrada: conserva la fecha de la última
//actividad para mostrar "última actividad", pero ya no cuenta como sesión activa.
//Ninguna falla de aquí interrumpe al sistema.
require_once __DIR__.'/ajustes_sistema.php';

if (!defined('PRESENCIA_BORRAR_SEGUNDOS')) {
	//Archivos sin actividad en este tiempo se borran al listar (solo sirven para "última actividad")
	define('PRESENCIA_BORRAR_SEGUNDOS', 7*86400);
}

if (!function_exists('presencia_marcar'))
{
	function presencia_carpeta()
	{
		$carpeta=ajustes_carpeta().'/sesiones';
		if (!is_dir($carpeta)) {
			@mkdir($carpeta, 0700, true);
		}
		return $carpeta;
	}

	//Carpeta y nombre del archivo de la sesión abierta, sin el prefijo u/d (nombre = idusuario_ficha). null si no hay sesión.
	//$crear: si la sesión no tiene ficha (iniciada antes de existir esto), se le crea una.
	function presencia_partes($crear)
	{
		if (session_status()!=PHP_SESSION_ACTIVE || empty($_SESSION['idusuario'])) {
			return null;
		}
		if (empty($_SESSION['presencia']) || !preg_match('/^[a-f0-9]{16}$/', (string)$_SESSION['presencia'])) {
			if (!$crear) {
				return null;
			}
			$_SESSION['presencia']=bin2hex(random_bytes(8));
		}
		return array('carpeta'=>presencia_carpeta(), 'nombre'=>(int)$_SESSION['idusuario'].'_'.$_SESSION['presencia']);
	}

	//Registra actividad de la sesión abierta. $es_developer=null: se toma del menú guardado en la sesión.
	function presencia_marcar($es_developer=null)
	{
		try {
			$p=presencia_partes(true);
			if (!$p) {
				return;
			}
			if ($es_developer===null) {
				$es_developer=isset($_SESSION['ctx_menu']['idusuario'], $_SESSION['ctx_menu']['ctx'])
					&& $_SESSION['ctx_menu']['idusuario']==$_SESSION['idusuario'] && !empty($_SESSION['ctx_menu']['ctx']['es_developer']);
			}
			$prefijo=$es_developer ? 'd' : 'u';
			@touch($p['carpeta'].'/'.$prefijo.$p['nombre']);
			//Si cambió la categoría, se quita el archivo con el otro prefijo
			$otro=$p['carpeta'].'/'.($es_developer ? 'u' : 'd').$p['nombre'];
			if (is_file($otro)) {
				@unlink($otro);
			}
		} catch (Throwable $e) {
		}
	}

	//La sesión abierta se cierra (salir o inactividad): deja de contar como activa y conserva la última actividad
	function presencia_cerrar()
	{
		try {
			$p=presencia_partes(false);
			if (!$p) {
				return;
			}
			foreach (array('u', 'd') as $prefijo) {
				$archivo=$p['carpeta'].'/'.$prefijo.$p['nombre'];
				if (is_file($archivo)) {
					//rename conserva la fecha de modificación (última actividad)
					@rename($archivo, $archivo.'.cerrada');
				}
			}
		} catch (Throwable $e) {
		}
	}

	//Segundos sin actividad tras los que una sesión ya no cuenta como activa: el cierre por inactividad del panel o,
	//si está desactivado, la vida de la sesión de PHP
	function presencia_ventana()
	{
		$ajustes=ajustes_sistema(false);
		$limite=(int)$ajustes['sesion_inactividad_minutos']*60;
		return $limite>0 ? $limite : max(60, (int)ini_get('session.gc_maxlifetime'));
	}

	//array(idusuario => array('activa'=>bool, 'ultima'=>timestamp)). Los developers solo si $incluir_developers.
	function presencia_listar($incluir_developers)
	{
		$resultado=array();
		try {
			$carpeta=presencia_carpeta();
			$archivos=@scandir($carpeta);
			if (!$archivos) {
				return $resultado;
			}
			$ahora=time();
			$ventana=presencia_ventana();
			foreach ($archivos as $nombre) {
				if (!preg_match('/^([ud])(\d+)_[a-f0-9]{16}(\.cerrada)?$/', $nombre, $m)) {
					continue;
				}
				$fecha=@filemtime($carpeta.'/'.$nombre);
				if (!$fecha) {
					continue;
				}
				if ($ahora-$fecha>PRESENCIA_BORRAR_SEGUNDOS) {
					@unlink($carpeta.'/'.$nombre);
					continue;
				}
				if ($m[1]=='d' && !$incluir_developers) {
					continue;
				}
				$id=(int)$m[2];
				$activa=empty($m[3]) && $ahora-$fecha<=$ventana;
				if (!isset($resultado[$id])) {
					$resultado[$id]=array('activa'=>false, 'ultima'=>0);
				}
				$resultado[$id]['activa']=$resultado[$id]['activa'] || $activa;
				$resultado[$id]['ultima']=max($resultado[$id]['ultima'], $fecha);
			}
		} catch (Throwable $e) {
		}
		return $resultado;
	}
}
?>
