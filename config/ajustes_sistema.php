<?php
//Ajustes del sistema que se cambian en el panel de administración (panel_admin.php, solo developers).
//
//Fuente de verdad: tabla configuracion_sistema. Como estos ajustes se consultan en CADA petición (modo mantenimiento,
//cierre por inactividad, chat de soporte), se leen de una copia en archivo (ajustes.json) para no abrir conexiones a
//la base (el hosting las limita). La copia se reescribe al guardar en el panel y se renueva desde la base cada
//AJUSTES_CACHE_SEGUNDOS, por si alguien cambia la tabla directamente.
//
//Para agregar un ajuste: agregarlo en ajustes_definiciones(), en sql/ (INSERT IGNORE) y en la sección del panel.

if (!defined('AJUSTES_CACHE_SEGUNDOS')) {
	define('AJUSTES_CACHE_SEGUNDOS', 300);
}

if (!function_exists('ajustes_definiciones'))
{
	//tipo: bool, entero o texto. El panel valida contra esto (modelos/PanelAdmin.php); nunca se acepta otra clave.
	function ajustes_definiciones()
	{
		return array(
			'soporte_activo'=>array('tipo'=>'bool', 'defecto'=>1, 'seccion'=>'soporte',
				'etiqueta'=>'Chat de soporte activo',
				'ayuda'=>'Si se desactiva, los usuarios dejan de ver el botón de soporte. Los developers siguen viendo la bandeja.'),
			'soporte_bienvenida'=>array('tipo'=>'texto', 'defecto'=>'¿Necesita ayuda con el sistema? Escriba su mensaje y soporte le responderá aquí mismo.',
				'max'=>250, 'seccion'=>'soporte', 'etiqueta'=>'Mensaje de bienvenida del chat',
				'ayuda'=>'Se muestra al usuario cuando abre el chat por primera vez.'),
			'mantenimiento_activo'=>array('tipo'=>'bool', 'defecto'=>0, 'seccion'=>'mantenimiento', 'critico'=>true,
				'etiqueta'=>'Modo mantenimiento',
				'ayuda'=>'Bloquea vistas y peticiones a todos menos a los developers. Quien no sea developer tampoco puede iniciar sesión.'),
			'mantenimiento_mensaje'=>array('tipo'=>'texto', 'defecto'=>'El sistema está en mantenimiento. Intente de nuevo en unos minutos.',
				'max'=>250, 'seccion'=>'mantenimiento', 'etiqueta'=>'Mensaje para los usuarios', 'ayuda'=>''),
			'login_max_intentos'=>array('tipo'=>'entero', 'defecto'=>5, 'min'=>3, 'max'=>20, 'seccion'=>'login',
				'etiqueta'=>'Intentos fallidos antes de bloquear',
				'ayuda'=>'Por usuario y dirección IP. Una misma IP se bloquea también con 10 veces este número de fallos, aunque cambie de usuario.'),
			'login_bloqueo_minutos'=>array('tipo'=>'entero', 'defecto'=>15, 'min'=>1, 'max'=>1440, 'seccion'=>'login',
				'etiqueta'=>'Minutos de bloqueo', 'ayuda'=>'Ventana en la que se cuentan los fallos y duración del bloqueo.'),
			'sesion_inactividad_minutos'=>array('tipo'=>'entero', 'defecto'=>0, 'min'=>0, 'max'=>1440, 'min_activo'=>5, 'seccion'=>'login',
				'etiqueta'=>'Cerrar la sesión tras minutos sin actividad',
				'ayuda'=>'0 = desactivado. Recomendado: 30. Las revisiones automáticas (mensajes del chat, notificaciones de pedidos, columna Sesión de Usuarios) no cuentan como actividad. También es el tiempo tras el que un usuario deja de aparecer con sesión activa en Usuarios.'),
			'pedido_nuevo_activo'=>array('tipo'=>'bool', 'defecto'=>0, 'seccion'=>'pedidos', 'critico'=>true,
				'etiqueta'=>'Usar la captura nueva de pedidos para todos',
				'ayuda'=>'Al dar clic en Pedidos > Nuevo o al abrir sale_product.php para capturar, cada usuario ve un aviso de la nueva versión y elige entre la captura nueva (pedido_captura.php) y la anterior (sale_product.php). Inactivo: el enlace abre la anterior y solo los developers ven la nueva.'),
			//Monitor BD (config/monitor_bd.php). Se leen con ajustes_copia(): antes de abrir la conexión, sin la base.
			'monitor_activo'=>array('tipo'=>'bool', 'defecto'=>1, 'seccion'=>'monitor',
				'etiqueta'=>'Medir conexiones y consultas',
				'ayuda'=>'Cada petición que usa la base agrega una línea a un archivo temporal al terminar, sin usar la base. Apagado no mide nada.'),
			'monitor_lenta_ms'=>array('tipo'=>'entero', 'defecto'=>500, 'min'=>50, 'max'=>60000, 'seccion'=>'monitor',
				'etiqueta'=>'Consulta lenta a partir de (milisegundos)',
				'ayuda'=>'Las consultas que tardan esto o más se cuentan como lentas y siempre se guarda su huella (el SQL sin valores).'),
			'monitor_dias'=>array('tipo'=>'entero', 'defecto'=>7, 'min'=>1, 'max'=>30, 'seccion'=>'monitor',
				'etiqueta'=>'Días que se conservan los datos',
				'ayuda'=>'Los archivos más viejos se borran solos, una vez por hora.'),
			//Registro de errores (config/errores_registro.php). También se leen con ajustes_copia(), sin la base.
			'errores_activo'=>array('tipo'=>'bool', 'defecto'=>1, 'seccion'=>'errores',
				'etiqueta'=>'Registrar los errores del sistema',
				'ayuda'=>'Errores y advertencias de PHP, errores fatales, respuestas 5xx y excepciones anotadas. Se guardan en archivos, sin usar la base. Apagado no registra nada.'),
			'errores_navegador'=>array('tipo'=>'bool', 'defecto'=>1, 'seccion'=>'errores',
				'etiqueta'=>'Registrar también los errores del navegador',
				'ayuda'=>'Errores de JavaScript, scripts que no cargaron y peticiones que fallaron o trajeron un error de PHP (lo que el usuario vio fallar).'),
			'errores_rastro'=>array('tipo'=>'bool', 'defecto'=>1, 'seccion'=>'errores',
				'etiqueta'=>'Guardar la ruta del usuario',
				'ayuda'=>'Con cada error se guardan las últimas peticiones de su sesión y, del navegador, vistas, clics, ventanas y listas que usó. No guarda lo que escribe ni contraseñas.'),
			'errores_avisos'=>array('tipo'=>'bool', 'defecto'=>0, 'seccion'=>'errores',
				'etiqueta'=>'Incluir avisos de PHP (Notice y Deprecated)',
				'ayuda'=>'El código anterior genera muchos (variables sin definir, funciones obsoletas). Actívelo solo un rato para revisarlos.'),
			'errores_dias'=>array('tipo'=>'entero', 'defecto'=>30, 'min'=>1, 'max'=>90, 'seccion'=>'errores',
				'etiqueta'=>'Días que se conservan los errores',
				'ayuda'=>'Los archivos más viejos se borran solos, una vez por hora. La ruta de cada sesión se borra a los 2 días sin uso.'),
		);
	}

	function ajustes_defecto()
	{
		$valores=array();
		foreach (ajustes_definiciones() as $clave => $d) {
			$valores[$clave]=$d['defecto'];
		}
		return $valores;
	}

	//Convierte un valor guardado al tipo del ajuste. Lo que no es válido vuelve al valor por defecto.
	function ajustes_normalizar($clave, $valor)
	{
		$defs=ajustes_definiciones();
		$d=$defs[$clave];
		if ($valor===null) {
			return $d['defecto'];
		}
		switch ($d['tipo']) {
			case 'bool':
				return ((string)$valor==='1' || $valor===1 || $valor===true) ? 1 : 0;
			case 'entero':
				if (!is_numeric($valor)) {
					return $d['defecto'];
				}
				$n=(int)$valor;
				if ($n<$d['min'] || $n>$d['max'] || ($n>0 && isset($d['min_activo']) && $n<$d['min_activo'])) {
					return $d['defecto'];
				}
				return $n;
			default:
				$texto=(string)$valor;
				return $texto!=='' ? $texto : $d['defecto'];
		}
	}

	//Carpeta de la copia: SISTEMA_CARPETA_DATOS (si se define en config/global.php) o una carpeta dentro de la temporal
	//del sistema, distinta para cada copia del proyecto (QA y producción no se mezclan).
	function ajustes_carpeta()
	{
		static $carpeta=null;
		if ($carpeta===null) {
			if (defined('SISTEMA_CARPETA_DATOS') && SISTEMA_CARPETA_DATOS!='') {
				$carpeta=rtrim(str_replace('\\', '/', (string)SISTEMA_CARPETA_DATOS), '/');
			} else {
				$carpeta=rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/').'/pgmanage_sistema_'
					.substr(md5(str_replace('\\', '/', dirname(__DIR__))), 0, 10);
			}
			if (!is_dir($carpeta)) {
				@mkdir($carpeta, 0700, true);
			}
		}
		return $carpeta;
	}

	//Lee los ajustes de la base. null si la base o la tabla no responden.
	function ajustes_leer_base()
	{
		//config/Conexion.php crea $conexion al incluirse; dentro de una función quedaría local
		global $conexion;
		try {
			if (!isset($conexion) || !($conexion instanceof mysqli)) {
				require_once __DIR__.'/Conexion.php';
			}
			$claves="'".implode("','", array_keys(ajustes_definiciones()))."'";
			$r=$conexion->query("SELECT clave, valor FROM configuracion_sistema WHERE clave IN ($claves)");
			if (!$r) {
				return null;
			}
			$valores=array();
			while ($f=$r->fetch_assoc()) {
				$valores[$f['clave']]=$f['valor'];
			}
			return $valores;
		} catch (Throwable $e) {
			return null;
		}
	}

	function ajustes_guardar_cache($valores)
	{
		$archivo=ajustes_carpeta().'/ajustes.json';
		$temporal=$archivo.'.'.bin2hex(random_bytes(4)).'.tmp';
		//Escritura atómica: ninguna petición lee un archivo a medias
		if (@file_put_contents($temporal, json_encode($valores))===false || !@rename($temporal, $archivo)) {
			@unlink($temporal);
			return false;
		}
		return true;
	}

	//Ajustes de la copia en archivo, ya con su tipo, sin abrir la base y sin tocar lo que ajustes_sistema() guarda en
	//memoria (así no le impide renovar la copia). Lo usa config/monitor_bd.php, que corre antes de abrir la conexión.
	//Sin copia: valores por defecto.
	function ajustes_copia()
	{
		static $resultado=null;
		if ($resultado===null) {
			$archivo=ajustes_carpeta().'/ajustes.json';
			$copia=is_file($archivo) ? json_decode((string)@file_get_contents($archivo), true) : null;
			if (!is_array($copia)) {
				$copia=array();
			}
			$resultado=array();
			foreach (ajustes_definiciones() as $clave => $d) {
				$resultado[$clave]=ajustes_normalizar($clave, isset($copia[$clave]) ? $copia[$clave] : null);
			}
		}
		return $resultado;
	}

	//Ajustes vigentes, ya con su tipo. $con_base=false: nunca abre conexión (si no hay copia, valores por defecto).
	//$recargar=true: los vuelve a leer de la base y renueva la copia (después de guardar en el panel).
	function ajustes_sistema($con_base=true, $recargar=false)
	{
		static $ajustes=null;
		if ($ajustes!==null && !$recargar) {
			return $ajustes;
		}

		$valores=null;
		$archivo=ajustes_carpeta().'/ajustes.json';
		$copia=is_file($archivo) ? json_decode((string)@file_get_contents($archivo), true) : null;
		if (is_array($copia) && !$recargar && (!$con_base || @filemtime($archivo)>time()-AJUSTES_CACHE_SEGUNDOS)) {
			$valores=$copia;
		}
		if (!is_array($valores) && $con_base) {
			$valores=ajustes_leer_base();
			if (is_array($valores)) {
				ajustes_guardar_cache($valores);
			} else {
				//La base no respondió (p. ej. límite de conexiones del hosting): se usa la última copia conocida, no los
				//valores por defecto, que quitarían el modo mantenimiento y los límites configurados
				$valores=$copia;
			}
		}
		if (!is_array($valores)) {
			$valores=array();
		}

		$resultado=array();
		foreach (ajustes_definiciones() as $clave => $d) {
			$resultado[$clave]=ajustes_normalizar($clave, isset($valores[$clave]) ? $valores[$clave] : null);
		}
		//Sin base no se guarda en memoria: la siguiente llamada con base puede leer valores reales
		if ($con_base || is_file($archivo)) {
			$ajustes=$resultado;
		}
		return $resultado;
	}
}
?>
