<?php
//Registro de errores de todo el sistema (pestaña "Errores" del panel de administración, solo developers).
//Ver docs/errores_sistema.md.
//
//Qué registra:
// - Servidor: advertencias y errores de PHP (y avisos/obsoletos si se activan en el panel), errores fatales y
//   excepciones no atrapadas, respuestas 5xx sin error de PHP y las excepciones que el código atrapa y anota con
//   errores_excepcion().
// - Navegador: lo manda scripts/errores_cliente.js a ajax/errores.php.
// - Ruta del usuario: cada petición de una sesión agrega una línea a su archivo de ruta; al registrar un error se
//   copian las últimas. El navegador agrega su propia ruta (vistas, clics, ventanas, peticiones).
//
//Para no sumar carga ni fallar junto con lo que registra:
// - Nunca usa la base (muchas fallas son justo de la base). Escribe líneas JSON en la carpeta de datos del sistema
//   (la de config/ajustes_sistema.php): errores/AAAAMMDD.jsonl y errores/rastros/<sesión>.jsonl.
// - No cambia lo que el usuario ve: el manejador anota y deja que PHP siga como siempre (mismos avisos, mismos logs).
// - De un mismo error se guarda el detalle completo (traza y ruta) de las primeras ERRORES_DETALLE_HORA veces por hora;
//   las demás solo se cuentan. Tope de ERRORES_MB_DIA por día.
// - No guarda contraseñas ni valores de formularios: de POST solo los nombres de los campos (y los id numéricos); de
//   GET, los valores recortados y sin los que parezcan claves o tokens.
// - Cualquier falla del registro se ignora: nunca interrumpe una vista ni una petición.
require_once __DIR__.'/ajustes_sistema.php';
require_once __DIR__.'/zona_horaria.php';

if (!defined('ERRORES_MB_DIA')) {
	define('ERRORES_MB_DIA', 20);
}
if (!defined('ERRORES_DETALLE_HORA')) {
	//Veces por hora que se guarda el detalle completo de un mismo error; de ahí en adelante solo se cuenta
	define('ERRORES_DETALLE_HORA', 5);
}
if (!defined('ERRORES_MAX_PETICION')) {
	//Errores distintos que se anotan en una sola petición (un aviso dentro de un ciclo se cuenta una vez)
	define('ERRORES_MAX_PETICION', 20);
}
if (!defined('ERRORES_PASOS_RUTA')) {
	//Peticiones anteriores de la sesión que se copian con cada error
	define('ERRORES_PASOS_RUTA', 30);
}

if (!function_exists('errores_iniciar'))
{
	function errores_carpeta($sub='')
	{
		$carpeta=ajustes_carpeta().'/errores'.($sub!='' ? '/'.$sub : '');
		if (!is_dir($carpeta)) {
			@mkdir($carpeta, 0700, true);
		}
		return $carpeta;
	}

	function errores_raiz()
	{
		static $raiz=null;
		if ($raiz===null) {
			$raiz=str_replace('\\', '/', dirname(__DIR__)).'/';
		}
		return $raiz;
	}

	//Ruta relativa a la raíz del proyecto (la absoluta, si está fuera)
	function errores_relativo($ruta)
	{
		$ruta=str_replace('\\', '/', (string)$ruta);
		$raiz=errores_raiz();
		return strncasecmp($ruta, $raiz, strlen($raiz))==0 ? substr($ruta, strlen($raiz)) : $ruta;
	}

	function errores_script()
	{
		$ruta=isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;
		return $ruta ? errores_relativo($ruta) : '';
	}

	//Texto de una sola línea, sin caracteres de control y recortado
	function errores_texto($valor, $largo)
	{
		if (!is_scalar($valor)) {
			return '';
		}
		$t=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string)$valor);
		if (function_exists('mb_substr')) {
			$t=mb_substr($t, 0, $largo, 'UTF-8');
		} else {
			$t=substr($t, 0, $largo);
		}
		return $t;
	}

	//Mensaje sin rutas absolutas ni el usuario de la base (los mensajes de mysqli lo incluyen)
	function errores_limpiar_mensaje($mensaje)
	{
		$m=str_replace(array(errores_raiz(), str_replace('/', '\\', errores_raiz())), '', (string)$mensaje);
		$m=preg_replace("/(user\\s+)'[^']*'(@'[^']*')?/i", "$1'***'", $m);
		return errores_texto($m, 1000);
	}

	function errores_sensible($nombre)
	{
		//"codigo" no: en el sistema es el código de producto (las claves del panel van por POST y de POST no se guardan valores)
		return (bool)preg_match('/clave|pass|contra|token|csrf|secret|key|llave|otp/i', (string)$nombre);
	}

	//GET: nombre => valor recortado (sin valores sensibles)
	function errores_get()
	{
		$q=array();
		foreach (array_slice($_GET, 0, 20, true) as $k => $v) {
			$k=errores_texto($k, 40);
			$q[$k]=errores_sensible($k) ? '***' : (is_array($v) ? '[lista]' : errores_texto($v, 60));
		}
		return $q;
	}

	//POST: solo los nombres de los campos; de los que parecen id, también su número
	function errores_post()
	{
		$p=array();
		foreach (array_slice($_POST, 0, 40, true) as $k => $v) {
			$k=errores_texto($k, 40);
			if (!errores_sensible($k) && is_scalar($v) && preg_match('/^id|^id_|_id$|^folio|^num/i', $k) && preg_match('/^\d{1,12}$/', (string)$v)) {
				$p[]=$k.'='.$v;
			} else {
				$p[]=$k;
			}
		}
		if (!empty($_FILES)) {
			$p[]='(archivos: '.count($_FILES).')';
		}
		return $p;
	}

	//Clave de la ruta de la sesión (hash de la cookie: el id de sesión no queda en ningún archivo). '' sin cookie.
	function errores_clave_sesion()
	{
		$nombre=session_name();
		if (empty($_COOKIE[$nombre]) || !is_string($_COOKIE[$nombre])) {
			return '';
		}
		return substr(hash('sha256', 'pgmanage-errores|'.$_COOKIE[$nombre]), 0, 24);
	}

	function errores_usuario()
	{
		//Con la sesión ya cerrada (session_write_close) $_SESSION conserva sus valores
		return isset($_SESSION['idusuario']) ? (int)$_SESSION['idusuario'] : 0;
	}

	function errores_nivel($numero)
	{
		if ($numero & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR)) {
			return 'error';
		}
		if ($numero & (E_WARNING | E_CORE_WARNING | E_COMPILE_WARNING | E_USER_WARNING)) {
			return 'advertencia';
		}
		return 'aviso';
	}

	//Pila sin argumentos (los argumentos pueden traer datos del usuario): "archivo:línea función"
	function errores_traza($frames)
	{
		$t=array();
		foreach ($frames as $f) {
			if (count($t)>=10) {
				break;
			}
			$funcion=(isset($f['class']) ? $f['class'].(isset($f['type']) ? $f['type'] : '::') : '').(isset($f['function']) ? $f['function'] : '');
			if (in_array($funcion, array('errores_manejador', 'errores_excepcion'), true)) {
				continue;
			}
			$t[]=(isset($f['file']) ? errores_relativo($f['file']).':'.(isset($f['line']) ? (int)$f['line'] : 0) : '[interno]').($funcion!='' ? ' '.$funcion.'()' : '');
		}
		return $t;
	}

	//Firma: agrupa las veces del mismo error (números y textos entre comillas no cuentan)
	function errores_firma($tipo, $archivo, $linea, $mensaje)
	{
		$m=preg_replace(array("/'[^']*'/", '/"[^"]*"/', '/\d+/'), array("'?'", '"?"', '#'), (string)$mensaje);
		return substr(sha1($tipo.'|'.$archivo.'|'.(int)$linea.'|'.substr($m, 0, 300)), 0, 16);
	}

	//Decide si se registra esta petición y prepara los manejadores. Lo llaman config/Conexion.php (todas las peticiones
	//que usan la base) y header_selector.php (todas las vistas). Corre una sola vez por petición.
	function errores_iniciar()
	{
		static $hecho=false;
		if ($hecho || PHP_SAPI=='cli') {
			return;
		}
		$hecho=true;
		try {
			$ajustes=ajustes_copia();
			if (empty($ajustes['errores_activo'])) {
				return;
			}
			$GLOBALS['errores_reg']=array(
				'inicio'=>isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float)$_SERVER['REQUEST_TIME_FLOAT'] : microtime(true),
				'avisos'=>!empty($ajustes['errores_avisos']),
				'rastro'=>!empty($ajustes['errores_rastro']),
				'lista'=>array(),
				'vistas'=>array(),
				'rapido'=>array(),
				//Nivel de error_reporting de la configuración: si al ocurrir un error es otro, lo bajó un @
				'nivel_php'=>error_reporting(),
				'previo'=>null,
				//Memoria apartada para poder registrar un error de "memoria agotada" al terminar
				'reserva'=>str_repeat(' ', 65536)
			);
			$GLOBALS['errores_reg']['previo']=set_error_handler('errores_manejador');
			register_shutdown_function('errores_terminar');
		} catch (Throwable $e) {
			unset($GLOBALS['errores_reg']);
		}
	}

	//Anota un error de la petición en curso (se escribe al terminar). Devuelve su lugar en la lista, o -1.
	function errores_anotar($e)
	{
		if (!isset($GLOBALS['errores_reg'])) {
			return -1;
		}
		$r=&$GLOBALS['errores_reg'];
		$firma=errores_firma($e['tipo'], $e['archivo'], $e['linea'], $e['mensaje']);
		if (isset($r['vistas'][$firma])) {
			$r['lista'][$r['vistas'][$firma]]['veces']++;
			return $r['vistas'][$firma];
		}
		if (count($r['lista'])>=ERRORES_MAX_PETICION && $e['nivel']!='fatal') {
			return -1;
		}
		$e['firma']=$firma;
		$e['veces']=1;
		$r['vistas'][$firma]=count($r['lista']);
		$r['lista'][]=$e;
		return $r['vistas'][$firma];
	}

	//set_error_handler: anota y deja que PHP (o el manejador anterior) siga igual que siempre
	function errores_manejador($numero, $mensaje, $archivo='', $linea=0)
	{
		static $dentro=false;
		if (!$dentro && isset($GLOBALS['errores_reg'])) {
			$dentro=true;
			try {
				$r=&$GLOBALS['errores_reg'];
				$nivel=errores_nivel($numero);
				//Se registra aunque la configuración de PHP lo oculte (en QA y producción error_reporting no incluye los
				//avisos). No se registra lo suprimido con @: PHP baja error_reporting solo durante esa instrucción.
				$actual=error_reporting();
				$suprimido=!($actual & $numero) && $actual!==$r['nivel_php'];
				if (!$suprimido && ($nivel!='aviso' || $r['avisos'])) {
					//Un mismo aviso dentro de un ciclo: solo se cuenta, sin volver a sacar la traza
					$rapido=$numero.'|'.$archivo.'|'.$linea;
					if (isset($r['rapido'][$rapido])) {
						$r['lista'][$r['rapido'][$rapido]]['veces']++;
					} else {
						$lugar=errores_anotar(array('tipo'=>'php', 'nivel'=>$nivel, 'mensaje'=>errores_limpiar_mensaje($mensaje),
							'archivo'=>errores_relativo($archivo), 'linea'=>(int)$linea,
							'traza'=>errores_traza(array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12), 1))));
						if ($lugar>=0) {
							$r['rapido'][$rapido]=$lugar;
						}
					}
				}
				unset($r);
			} catch (Throwable $x) {
			}
			$dentro=false;
		}
		$previo=isset($GLOBALS['errores_reg']['previo']) ? $GLOBALS['errores_reg']['previo'] : null;
		if ($previo) {
			return call_user_func($previo, $numero, $mensaje, $archivo, $linea);
		}
		return false;
	}

	//Para los catch que atrapan una excepción y responden un mensaje genérico (sin esto no queda rastro en el panel)
	function errores_excepcion($e, $contexto='')
	{
		try {
			if (!($e instanceof Throwable)) {
				return;
			}
			errores_iniciar();
			errores_anotar(array('tipo'=>'excepcion', 'nivel'=>'error',
				'mensaje'=>errores_limpiar_mensaje(get_class($e).': '.$e->getMessage()),
				'archivo'=>errores_relativo($e->getFile()), 'linea'=>(int)$e->getLine(),
				'traza'=>errores_traza($e->getTrace()), 'contexto'=>errores_texto($contexto, 120)));
		} catch (Throwable $x) {
		}
	}

	//Datos de la petición en curso que acompañan a cada error y a cada paso de la ruta
	function errores_peticion($estado, $duracion)
	{
		$p=array(
			'f'=>errores_script(),
			'm'=>isset($_SERVER['REQUEST_METHOD']) ? substr((string)$_SERVER['REQUEST_METHOD'], 0, 8) : '',
			's'=>(int)$estado,
			'd'=>(int)$duracion
		);
		if (isset($_GET['op']) && is_string($_GET['op'])) {
			$p['o']=substr(preg_replace('/[^\w\-]/', '', $_GET['op']), 0, 60);
		}
		$q=errores_get();
		unset($q['op']);
		if ($q) {
			$p['q']=$q;
		}
		if (!empty($_POST) || !empty($_FILES)) {
			$p['p']=errores_post();
		}
		if (!empty($_SERVER['HTTP_X_SONDEO'])) {
			$p['auto']=1;
		}
		return $p;
	}

	//Al terminar la petición: errores fatales, respuesta 5xx, paso de la ruta y escritura de lo anotado
	function errores_terminar()
	{
		try {
			if (!isset($GLOBALS['errores_reg'])) {
				return;
			}
			$r=&$GLOBALS['errores_reg'];
			$r['reserva']=null;

			//Fatales y excepciones no atrapadas (PHP las deja como "Uncaught ...")
			$ultimo=error_get_last();
			if ($ultimo && ($ultimo['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) {
				$mensaje=(string)$ultimo['message'];
				$traza=array();
				$corte=strpos($mensaje, "\nStack trace:");
				if ($corte!==false) {
					foreach (array_slice(explode("\n", substr($mensaje, $corte+14)), 0, 10) as $l) {
						$l=trim(preg_replace('/^#\d+\s*/', '', $l));
						if ($l!='' && $l!='{main}' && strncmp($l, 'thrown', 6)!=0) {
							//Sin los argumentos de cada llamada
							$traza[]=errores_relativo(preg_replace('/\((?:[^()]|\([^()]*\))*\)\s*$/', '()', $l));
						}
					}
					$mensaje=substr($mensaje, 0, $corte);
				}
				errores_anotar(array('tipo'=>'php', 'nivel'=>'fatal', 'mensaje'=>errores_limpiar_mensaje($mensaje),
					'archivo'=>errores_relativo($ultimo['file']), 'linea'=>(int)$ultimo['line'], 'traza'=>$traza));
			}

			$estado=http_response_code();
			$estado=$estado===false ? 0 : (int)$estado;
			//5xx sin error anotado (503 es el modo mantenimiento o la base sin conexión, que ya deja su advertencia)
			if (!$r['lista'] && $estado>=500 && $estado!=503) {
				errores_anotar(array('tipo'=>'respuesta', 'nivel'=>'error', 'mensaje'=>'La petición respondió con código '.$estado.' sin un error de PHP',
					'archivo'=>errores_script(), 'linea'=>0, 'traza'=>array()));
			}

			$duracion=round((microtime(true)-$r['inicio'])*1000);
			$peticion=errores_peticion($estado, $duracion);
			$usuario=errores_usuario();
			$clave=errores_clave_sesion();
			$ruta=array();
			//Las revisiones automáticas de una pantalla (X-Sondeo, cada pocos segundos) llenarían la ruta: solo con error
			if ($r['rastro'] && $clave!='' && (empty($peticion['auto']) || $r['lista'])) {
				$ruta=errores_paso_ruta($clave, $peticion, $usuario, count($r['lista']));
			}

			foreach ($r['lista'] as $e) {
				$registro=array_merge($e, $peticion, array('u'=>$usuario, 'ses'=>$clave));
				$registro['ruta']=$ruta;
				errores_guardar($registro);
			}
			errores_limpieza_horaria();
		} catch (Throwable $x) {
		}
	}

	//Agrega la petición a la ruta de la sesión y devuelve los últimos pasos (incluido este)
	function errores_paso_ruta($clave, $peticion, $usuario, $errores)
	{
		$archivo=errores_carpeta('rastros').'/'.$clave.'.jsonl';
		$paso=array('t'=>time())+$peticion;
		if ($usuario) {
			$paso['u']=$usuario;
		}
		if ($errores) {
			$paso['e']=$errores;
		}
		$linea=json_encode($paso, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
		if ($linea===false) {
			return array();
		}
		@file_put_contents($archivo, $linea."\n", FILE_APPEND | LOCK_EX);
		//La ruta de una sesión se queda con lo más reciente
		$tamano=@filesize($archivo);
		if ($tamano!==false && $tamano>65536) {
			$contenido=(string)@file_get_contents($archivo, false, null, $tamano-32768);
			$contenido=substr($contenido, strpos($contenido, "\n")+1);
			$temporal=$archivo.'.'.bin2hex(random_bytes(4)).'.tmp';
			if (@file_put_contents($temporal, $contenido)===false || !@rename($temporal, $archivo)) {
				@unlink($temporal);
			}
		}
		return $errores ? errores_leer_ruta($clave, ERRORES_PASOS_RUTA) : array();
	}

	//Últimos $n pasos de la ruta de una sesión
	function errores_leer_ruta($clave, $n)
	{
		if (!preg_match('/^[a-f0-9]{24}$/', (string)$clave)) {
			return array();
		}
		$archivo=errores_carpeta('rastros').'/'.$clave.'.jsonl';
		$tamano=@filesize($archivo);
		if (!$tamano) {
			return array();
		}
		$contenido=(string)@file_get_contents($archivo, false, null, max(0, $tamano-16384));
		$lineas=array_slice(array_filter(explode("\n", $contenido)), -$n);
		$pasos=array();
		foreach ($lineas as $l) {
			$p=json_decode($l, true);
			if (is_array($p)) {
				$pasos[]=$p;
			}
		}
		return $pasos;
	}

	//Escribe un error en el archivo del día. Las primeras ERRORES_DETALLE_HORA veces por hora de cada error van completas.
	function errores_guardar($e)
	{
		try {
			$t=isset($e['t']) ? (int)$e['t'] : time();
			$archivo=errores_carpeta().'/'.date('Ymd', $t).'.jsonl';
			$tamano=@filesize($archivo);
			$limite=ERRORES_MB_DIA*1048576;
			if ($tamano!==false && $tamano>2*$limite) {
				return;
			}
			//Veces de este error en la hora: un archivo por error y hora que crece un byte por vez
			$marca=errores_carpeta('marcas').'/'.date('YmdH', $t).'_'.$e['firma'];
			$veces=@filesize($marca);
			@file_put_contents($marca, '.', FILE_APPEND);
			$detalle=($veces===false || $veces<ERRORES_DETALLE_HORA) && ($tamano===false || $tamano<=$limite);

			$base=array('id'=>bin2hex(random_bytes(6)), 't'=>$t);
			if ($detalle) {
				$registro=$base+$e;
				foreach (array('ruta', 'rc', 'traza') as $k) {
					if (empty($registro[$k])) {
						unset($registro[$k]);
					}
				}
			} else {
				//Solo para contar: lo mínimo para el resumen
				$registro=$base;
				foreach (array('firma', 'tipo', 'nivel', 'mensaje', 'archivo', 'linea', 'f', 'o', 'u', 'veces') as $k) {
					if (isset($e[$k])) {
						$registro[$k]=$k=='mensaje' ? errores_texto($e[$k], 300) : $e[$k];
					}
				}
				$registro['resumido']=1;
			}
			$linea=json_encode($registro, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
			if ($linea!==false) {
				@file_put_contents($archivo, $linea."\n", FILE_APPEND | LOCK_EX);
			}
		} catch (Throwable $x) {
		}
	}

	//Una vez por hora (la primera petición que lo note): borra errores de más de errores_dias, rutas de sesiones sin
	//uso en 2 días y las marcas de conteo de horas pasadas
	function errores_limpieza_horaria($forzar=false)
	{
		try {
			$aviso=errores_carpeta().'/limpieza.txt';
			$ultima=@filemtime($aviso);
			if (!$forzar && $ultima!==false && $ultima>time()-3600) {
				return;
			}
			@touch($aviso);
			$ajustes=ajustes_copia();
			$dias=max(1, (int)$ajustes['errores_dias']);
			$limite_dia=date('Ymd', time()-$dias*86400);
			$carpeta=errores_carpeta();
			foreach ((array)@scandir($carpeta) as $nombre) {
				if (preg_match('/^(\d{8})\.jsonl$/', $nombre, $m) && $m[1]<$limite_dia) {
					@unlink($carpeta.'/'.$nombre);
				}
			}
			$rastros=errores_carpeta('rastros');
			foreach ((array)@scandir($rastros) as $nombre) {
				if ($nombre[0]!='.' && @filemtime($rastros.'/'.$nombre)<time()-2*86400) {
					@unlink($rastros.'/'.$nombre);
				}
			}
			$marcas=errores_carpeta('marcas');
			$hora=date('YmdH', time()-3600);
			foreach ((array)@scandir($marcas) as $nombre) {
				if (preg_match('/^(\d{10})_/', $nombre, $m) && $m[1]<$hora) {
					@unlink($marcas.'/'.$nombre);
				}
			}
		} catch (Throwable $x) {
		}
	}

	//Etiqueta <script> de la captura en el navegador para las vistas (la imprime header_selector.php). '' si está apagada.
	function errores_vista()
	{
		try {
			$ajustes=ajustes_copia();
			if (empty($ajustes['errores_activo']) || empty($ajustes['errores_navegador']) || session_status()!=PHP_SESSION_ACTIVE) {
				return '';
			}
			if (empty($_SESSION['errores_token'])) {
				$_SESSION['errores_token']=bin2hex(random_bytes(16));
			}
			return '<script src="scripts/errores_cliente.js?v='.(int)@filemtime(dirname(__DIR__).'/scripts/errores_cliente.js').'" data-k="'
				.htmlspecialchars($_SESSION['errores_token'], ENT_QUOTES, 'UTF-8').'" data-ruta="'.(!empty($ajustes['errores_rastro']) ? 1 : 0).'"></script>';
		} catch (Throwable $e) {
			return '';
		}
	}
}
?>
