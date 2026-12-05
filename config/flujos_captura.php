<?php
//Captura ligera de flujos para el módulo "Flujos del sistema" (flujos.php, solo developers).
//Se incluye desde config/Conexion.php (todas las peticiones AJAX) y header_selector.php (todas las vistas).
//
//Para no sobrecargar ni afectar al sistema:
// - Sin config/entorno_dev.php, o con la captura pausada, solo revisa ese archivo y no hace nada más.
// - Nunca usa la base de datos. Al terminar cada petición agrega UNA línea JSON al archivo de eventos del día.
//   La consolidación en la base (tabla dev_flujo) la hace un developer desde el módulo (modelos/Flujos.php).
// - De cada consulta solo cuenta las tablas y el tipo de operación (SELECT, INSERT...). No guarda el SQL, ni lo
//   que escribe el usuario, ni parámetros, ni respuestas.
// - Cualquier fallo se ignora: la captura nunca interrumpe una vista ni una petición AJAX.

if (!function_exists('flujo_iniciar'))
{
	//Vistas y peticiones que nunca se capturan: el propio módulo y el refresco de QA
	function flujo_excluidos()
	{
		return array('flujos.php', 'ajax/flujos.php', 'ajax/flujos_evento.php', 'qa_refresco.php', 'ajax/qa_refresco.php',
			'panel_admin.php', 'ajax/panel_admin.php');
	}

	function flujo_ajustes_defecto()
	{
		return array(
			'captura'=>false,            //la captura empieza pausada hasta que un developer la activa
			'muestreo'=>100,             //% de sesiones que se capturan
			'interfaz'=>true,            //botones y ventanas (modales) usados, además de las peticiones
			'capturas_pantalla'=>false,  //botón de captura de pantalla (solo lo ven los developers)
			'max_mb_dia'=>20,            //tope del archivo de eventos de un día; al llegar se deja de capturar ese día
			'excluir_usuarios'=>array(), //idusuario que no se capturan
			'nocturna'=>true,            //consolidar y limpiar cada día a las 3:00 a.m. de Guadalajara (cli/flujos_nocturno.php)
			'dias_conservar'=>30,        //la limpieza nocturna borra los eventos sin consolidar de hace más de estos días
		);
	}

	//Raíz del proyecto con / como separador
	function flujo_raiz()
	{
		static $raiz=null;
		if ($raiz===null) {
			$raiz=str_replace('\\', '/', dirname(__DIR__));
		}
		return $raiz;
	}

	//Ruta relativa a la raíz del proyecto ('' si está fuera)
	function flujo_relativo($ruta)
	{
		$ruta=str_replace('\\', '/', (string)$ruta);
		$raiz=flujo_raiz().'/';
		if (strncasecmp($ruta, $raiz, strlen($raiz))!=0) {
			return '';
		}
		return substr($ruta, strlen($raiz));
	}

	//Carpeta de datos de config/entorno_dev.php, o '' si el módulo está desactivado
	function flujo_carpeta()
	{
		static $carpeta=null;
		if ($carpeta===null) {
			$carpeta='';
			$ruta=__DIR__.'/entorno_dev.php';
			if (is_file($ruta)) {
				//Un error de sintaxis en el archivo desactiva el módulo en lugar de romper las páginas
				try {
					$c=include $ruta;
				} catch (Throwable $e) {
					$c=null;
				}
				if (is_array($c) && !empty($c['carpeta_datos'])) {
					$carpeta=rtrim(str_replace('\\', '/', (string)$c['carpeta_datos']), '/');
				}
			}
		}
		return $carpeta;
	}

	//Ajustes que el developer cambia en flujos.php (archivo ajustes.json de la carpeta de datos)
	function flujo_ajustes($recargar=false)
	{
		static $ajustes=null;
		if ($ajustes===null || $recargar) {
			$ajustes=flujo_ajustes_defecto();
			$carpeta=flujo_carpeta();
			if ($carpeta!='' && is_file($carpeta.'/ajustes.json')) {
				$a=json_decode((string)@file_get_contents($carpeta.'/ajustes.json'), true);
				if (is_array($a)) {
					$ajustes=array_merge($ajustes, array_intersect_key($a, $ajustes));
				}
			}
		}
		return $ajustes;
	}

	function flujo_activa()
	{
		if (flujo_carpeta()=='') {
			return false;
		}
		$ajustes=flujo_ajustes();
		return !empty($ajustes['captura']);
	}

	//Decide si esta petición se captura. Se llama una sola vez, al incluir este archivo.
	function flujo_iniciar()
	{
		try {
			if (PHP_SAPI=='cli' || !flujo_activa()) {
				return;
			}
			$archivo=flujo_relativo(isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : '');
			if ($archivo=='' || in_array($archivo, flujo_excluidos())) {
				return;
			}
			$ajustes=flujo_ajustes();
			$idusuario=isset($_SESSION['idusuario']) ? (int)$_SESSION['idusuario'] : 0;
			if ($idusuario>0 && in_array($idusuario, array_map('intval', (array)$ajustes['excluir_usuarios']))) {
				return;
			}
			if ((int)$ajustes['muestreo']<100) {
				//Por sesión, para que una vista y sus peticiones AJAX se capturen juntas
				$sid=session_id();
				$n=$sid!='' ? hexdec(substr(md5($sid), 0, 4))%100 : mt_rand(0, 99);
				if ($n>=(int)$ajustes['muestreo']) {
					return;
				}
			}
			$GLOBALS['flujo_captura']=array(
				'inicio'=>isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float)$_SERVER['REQUEST_TIME_FLOAT'] : microtime(true),
				'archivo'=>$archivo,
				//a = petición AJAX, p = otra página o script; header_selector.php la cambia a v (vista)
				'tipo'=>strpos($archivo, 'ajax/')===0 ? 'a' : 'p',
				'visita'=>'',
				//Por si la petición borra el menú guardado en sesión (ajax/accesos.php?op=cambiar_menu)
				'categoria'=>isset($_SESSION['ctx_menu']['ctx']['categoria']) ? (string)$_SESSION['ctx_menu']['ctx']['categoria'] : '',
				'nq'=>0,
				'ne'=>0,
				'sql'=>array()
			);
			register_shutdown_function('flujo_terminar');
		} catch (Throwable $e) {
			unset($GLOBALS['flujo_captura']);
		}
	}

	//Cuenta las tablas que toca una consulta y el tipo de operación. Lo llaman las funciones de config/Conexion.php.
	function flujo_sql($sql, $resultado)
	{
		try {
			$c=&$GLOBALS['flujo_captura'];
			$c['nq']++;
			if ($resultado===false) {
				$c['ne']++;
			}
			if ($c['nq']>500 || !is_string($sql)) {
				return;
			}
			if (!preg_match('/^\s*\(?\s*([A-Za-z]+)/', $sql, $v)) {
				return;
			}
			$verbo=strtoupper($v[1]);
			if (!in_array($verbo, array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE'))) {
				return;
			}
			//Lo que sigue a ON DUPLICATE KEY UPDATE y FOR UPDATE son columnas, no tablas
			$sql=preg_replace('/\b(ON\s+DUPLICATE\s+KEY\s+UPDATE|FOR\s+UPDATE)\b.*$/is', '', substr($sql, 0, 20000));

			$tablas=array();
			$objetivo=true;
			preg_match_all('/\b(FROM|JOIN|INTO|UPDATE)\s+`?([A-Za-z_][A-Za-z0-9_$]*)`?/i', $sql, $m, PREG_SET_ORDER);
			foreach ($m as $x) {
				$palabra=strtoupper($x[1]);
				$op='SELECT';
				//La primera tabla después de INTO/UPDATE/DELETE FROM es la que se modifica; las demás solo se leen
				if ($objetivo && (($palabra=='INTO' && ($verbo=='INSERT' || $verbo=='REPLACE'))
						|| ($palabra=='UPDATE' && $verbo=='UPDATE') || ($palabra=='FROM' && $verbo=='DELETE'))) {
					$op=$verbo;
					$objetivo=false;
				}
				$tablas[]=array($x[2], $op);
			}
			//Tablas separadas por coma: FROM pedido p, cliente c
			if (preg_match_all('/\bFROM\s+(`?\w+`?(?:\s+(?:AS\s+)?\w+)?(?:\s*,\s*`?\w+`?(?:\s+(?:AS\s+)?\w+)?)+)/i', $sql, $listas)) {
				foreach ($listas[1] as $lista) {
					$partes=explode(',', $lista);
					array_shift($partes);
					foreach ($partes as $parte) {
						$tablas[]=array(trim(strtok(trim($parte), " \t\r\n"), '`'), 'SELECT');
					}
				}
			}

			foreach ($tablas as $t) {
				if ($t[0]=='' || in_array(strtolower($t[0]), array('dual', 'select', 'where'))) {
					continue;
				}
				$c['sql'][$t[0]][$t[1]]=isset($c['sql'][$t[0]][$t[1]]) ? $c['sql'][$t[0]][$t[1]]+1 : 1;
			}
		} catch (Throwable $e) {
		}
	}

	//La petición es una vista (la llama header_selector.php). Devuelve las etiquetas <script> de la captura en el
	//navegador, o '' si no se captura. El developer recibe además el botón de capturas de pantalla.
	function flujo_vista($es_developer)
	{
		try {
			$html='';
			if (isset($GLOBALS['flujo_captura'])) {
				$GLOBALS['flujo_captura']['tipo']='v';
				$GLOBALS['flujo_captura']['visita']=bin2hex(random_bytes(6));
				$ajustes=flujo_ajustes();
				$html.='<script src="scripts/flujos_captura.js?v='.(int)@filemtime(flujo_raiz().'/scripts/flujos_captura.js').'" data-visita="'
					.$GLOBALS['flujo_captura']['visita'].'" data-interfaz="'.(!empty($ajustes['interfaz']) ? 1 : 0).'"></script>';
			}
			if ($es_developer && flujo_carpeta()!='') {
				$ajustes=flujo_ajustes();
				if (!empty($ajustes['capturas_pantalla'])) {
					$html.='<script src="scripts/flujos_pantalla.js?v='.(int)@filemtime(flujo_raiz().'/scripts/flujos_pantalla.js').'" defer></script>';
				}
			}
			return $html;
		} catch (Throwable $e) {
			return '';
		}
	}

	//Página desde la que se hizo la petición (encabezado Referer), solo si es de este mismo sitio
	function flujo_pagina_referer()
	{
		if (empty($_SERVER['HTTP_REFERER'])) {
			return '';
		}
		$r=parse_url((string)$_SERVER['HTTP_REFERER']);
		if (!$r || !isset($r['path'])) {
			return '';
		}
		$host=isset($_SERVER['HTTP_HOST']) ? preg_replace('/:\d+$/', '', (string)$_SERVER['HTTP_HOST']) : '';
		if (!empty($r['host']) && strcasecmp($r['host'], $host)!=0) {
			return '(externa)';
		}
		$pagina=substr($r['path'], -1)=='/' ? 'index.php' : basename($r['path']);
		return preg_match('/^[\w.\-]{1,80}$/', $pagina) ? $pagina : '';
	}

	//Usuario y categoría de la sesión (la categoría viene del menú ya guardado en sesión, sin consultar la base)
	function flujo_usuario()
	{
		$idusuario=isset($_SESSION['idusuario']) ? (int)$_SESSION['idusuario'] : 0;
		$categoria=isset($_SESSION['ctx_menu']['ctx']['categoria']) ? (string)$_SESSION['ctx_menu']['ctx']['categoria'] : '';
		return array($idusuario, $categoria);
	}

	//Archivos PHP del proyecto que se ejecutaron (sin los de config/)
	function flujo_incluidos()
	{
		$lista=array();
		foreach (get_included_files() as $ruta) {
			$rel=flujo_relativo($ruta);
			if ($rel!='' && strpos($rel, 'config/')!==0) {
				$lista[]=$rel;
			}
		}
		return $lista;
	}

	function flujo_terminar()
	{
		try {
			if (empty($GLOBALS['flujo_captura'])) {
				return;
			}
			$c=$GLOBALS['flujo_captura'];
			$usuario=flujo_usuario();
			$e=array(
				't'=>time(),
				'k'=>$c['tipo'],
				'f'=>$c['archivo'],
				'u'=>$usuario[0],
				'cat'=>$usuario[1]!='' ? $usuario[1] : $c['categoria'],
				'ms'=>(int)round((microtime(true)-$c['inicio'])*1000),
				'h'=>(int)http_response_code(),
				'nq'=>$c['nq'],
				'ne'=>$c['ne'],
				'sql'=>$c['sql'],
				'inc'=>flujo_incluidos()
			);
			$referer=flujo_pagina_referer();
			if ($c['tipo']=='v') {
				$e['vi']=$c['visita'];
				$e['ref']=$referer;
			} else {
				$e['pg']=$referer;
				$e['op']=isset($_GET['op']) && is_string($_GET['op']) ? substr(preg_replace('/[^A-Za-z0-9_\-]/', '', $_GET['op']), 0, 60) : '';
				$e['vi']=isset($_SERVER['HTTP_X_FLUJO_VISITA']) ? substr(preg_replace('/[^a-f0-9]/', '', (string)$_SERVER['HTTP_X_FLUJO_VISITA']), 0, 16) : '';
			}
			$error=error_get_last();
			if ($error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR))) {
				$e['fe']=substr(flujo_relativo($error['file']).':'.$error['line'].' '.$error['message'], 0, 300);
			}
			flujo_escribir($e);
		} catch (Throwable $x) {
		}
	}

	//Agrega un evento al archivo del día. Sin bloqueos largos: una escritura con candado exclusivo.
	function flujo_escribir($evento)
	{
		$carpeta=flujo_carpeta();
		if ($carpeta=='') {
			return false;
		}
		$linea=json_encode($evento, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
		if ($linea===false) {
			return false;
		}
		$archivo=$carpeta.'/eventos_'.date('Ymd').'.jsonl';
		$ajustes=flujo_ajustes();
		$tamano=@filesize($archivo);
		if ($tamano!==false && $tamano>(float)$ajustes['max_mb_dia']*1048576) {
			return false;
		}
		return @file_put_contents($archivo, $linea."\n", FILE_APPEND | LOCK_EX)!==false;
	}

	// ---------------------------------------------------------------- compartido con la consolidación
	//(modelos/Flujos.php y cli/flujos_nocturno.php); la captura no los usa

	//Fecha y hora de Guadalajara (hora del centro de México: UTC-6 todo el año, sin horario de verano desde 2022), sin
	//importar la zona horaria del servidor. Si la base de zonas horarias de PHP es anterior a ese cambio (el PHP 7.4 de
	//Docker trae la de 2022), todavía aplicaría horario de verano: entonces se usa UTC-6 fijo.
	function flujo_ahora()
	{
		static $zona=null;
		if ($zona===null) {
			$zona=new DateTimeZone('America/Mexico_City');
			$julio=new DateTime(date('Y').'-07-01 12:00:00', $zona);
			if ($julio->getOffset()!=-21600) {
				$zona=new DateTimeZone('-06:00');
			}
		}
		return new DateTime('now', $zona);
	}

	//Consolidación que no se pudo anotar en la base (tabla dev_flujo_consolidacion): queda en un archivo de la carpeta de
	//datos y se pasa a la tabla en cuanto la base responde (Flujos::registrar_corrida)
	function flujo_corrida_sin_base($corrida)
	{
		$carpeta=flujo_carpeta();
		if ($carpeta=='' || !is_dir($carpeta)) {
			return false;
		}
		return @file_put_contents($carpeta.'/consolidaciones_sin_base.jsonl', json_encode($corrida, JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX)!==false;
	}

	flujo_iniciar();
}
?>
