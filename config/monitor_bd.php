<?php
//Monitor de la base de datos (pestaña "Monitor BD" del panel de administración, solo developers).
//Mide cada petición que abre la base: la conexión (tiempo y fallas), cuántas consultas hace, cuánto tiempo pasa
//esperando a MySQL y qué consultas pesan más. Ver docs/monitor_bd.md.
//
//Para no sumar carga al sistema que se está midiendo:
// - Nunca usa la base. Al terminar la petición agrega UNA línea JSON al archivo de la hora, en la carpeta de datos del
//   sistema (la misma de config/ajustes_sistema.php). Los resúmenes los arma modelos/MonitorBD.php.
// - Por consulta solo suma contadores en memoria y saca su "huella": el SQL sin valores (textos y números cambian a
//   ?), para agrupar consultas iguales. No guarda valores, ni lo que escribe el usuario, ni resultados.
// - Con el monitor apagado en el panel (monitor_activo=0) la conexión es un mysqli normal y aquí no corre nada.
// - Cualquier fallo se ignora: el monitor nunca interrumpe una vista ni una petición.
require_once __DIR__.'/ajustes_sistema.php';

if (!defined('MONITOR_MB_HORA')) {
	//Tope del archivo de una hora. Al pasarlo se guardan las líneas sin huellas; al doble se deja de escribir esa hora.
	define('MONITOR_MB_HORA', 10);
}
if (!defined('MONITOR_MAX_HUELLAS')) {
	//Consultas de una petición a las que se les saca huella; de ahí en adelante solo se cuentan
	define('MONITOR_MAX_HUELLAS', 1000);
}

if (!function_exists('monitor_iniciar'))
{
	function monitor_carpeta()
	{
		$carpeta=ajustes_carpeta().'/monitor';
		if (!is_dir($carpeta)) {
			@mkdir($carpeta, 0700, true);
		}
		return $carpeta;
	}

	//Ruta del script relativa a la raíz del proyecto ('' si no se puede saber)
	function monitor_script()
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

	//Decide si se mide esta petición. Lo llama config/Conexion.php antes de abrir la conexión: true = usar MonitorMysqli.
	function monitor_iniciar()
	{
		static $resultado=null;
		if ($resultado!==null) {
			return $resultado;
		}
		$resultado=false;
		try {
			if (PHP_SAPI=='cli') {
				return false;
			}
			$ajustes=ajustes_copia();
			if (empty($ajustes['monitor_activo'])) {
				return false;
			}
			$script=monitor_script();
			if ($script=='') {
				return false;
			}
			$GLOBALS['monitor_bd']=array(
				'inicio'=>microtime(true),
				'archivo'=>$script,
				'lenta'=>(int)$ajustes['monitor_lenta_ms'],
				'conexion_ms'=>0,
				'error_conexion'=>0,
				'consultas'=>0,
				'ms_bd'=>0.0,
				'errores'=>0,
				'lentas'=>0,
				'huellas'=>array()
			);
			register_shutdown_function('monitor_terminar');
			$resultado=true;
		} catch (Throwable $e) {
			unset($GLOBALS['monitor_bd']);
		}
		return $resultado;
	}

	//La conexión quedó abierta (o falló con $codigo). Incluye SET NAMES y la zona horaria.
	function monitor_conectado($codigo=0)
	{
		if (empty($GLOBALS['monitor_bd'])) {
			return;
		}
		$GLOBALS['monitor_bd']['conexion_ms']=(int)round((microtime(true)-$GLOBALS['monitor_bd']['inicio'])*1000);
		$GLOBALS['monitor_bd']['error_conexion']=(int)$codigo;
	}

	//SQL sin valores, para agrupar consultas iguales: textos y números cambian a ?, listas IN (...) a (?+)
	function monitor_huella($sql)
	{
		$s=substr((string)$sql, 0, 800);
		$s=preg_replace(array(
			"~'(?:[^'\\\\]|\\\\.|'')*(?:'|$)~s",
			'~"(?:[^"\\\\]|\\\\.|"")*(?:"|$)~s',
			'~/\*.*?(?:\*/|$)~s',
			'~--\s[^\n]*~',
			'~\b0x[0-9a-f]+\b~i',
			'~(?<![\w$])-?\d+(?:\.\d+)?(?:e[+-]?\d+)?\b~i',
			'~\s+~'
		), array('?', '?', ' ', ' ', '?', '?', ' '), $s);
		$s=preg_replace('~\(\s*\?(?:\s*,\s*\?)+\s*\)~', '(?+)', $s);
		//Varias filas de VALUES: (?+),(?+),(?+) -> (?+),...
		$s=preg_replace('~(\(\?\+?\))(?:\s*,\s*\(\?\+?\))+~', '$1,...', $s);
		return substr(trim($s), 0, 220);
	}

	//Una consulta terminó (la llaman MonitorMysqli y MonitorStmt)
	function monitor_consulta($sql, $segundos, $ok, $contar=true)
	{
		try {
			$m=&$GLOBALS['monitor_bd'];
			$ms=$segundos*1000;
			$m['ms_bd']+=$ms;
			if (!$contar) {
				//prepare(): solo su tiempo; la consulta se cuenta al ejecutarla
				if (!$ok) {
					$m['errores']++;
				}
				return;
			}
			$m['consultas']++;
			if (!$ok) {
				$m['errores']++;
			}
			if ($ms>=$m['lenta']) {
				$m['lentas']++;
			}
			if ($m['consultas']>MONITOR_MAX_HUELLAS) {
				return;
			}
			$h=monitor_huella($sql);
			if (!isset($m['huellas'][$h])) {
				if (count($m['huellas'])>=200) {
					return;
				}
				$m['huellas'][$h]=array(0, 0.0, 0.0);
			}
			$m['huellas'][$h][0]++;
			$m['huellas'][$h][1]+=$ms;
			if ($ms>$m['huellas'][$h][2]) {
				$m['huellas'][$h][2]=$ms;
			}
		} catch (Throwable $e) {
		}
	}

	//Al terminar la petición: una línea al archivo de la hora
	function monitor_terminar()
	{
		try {
			if (empty($GLOBALS['monitor_bd'])) {
				return;
			}
			$m=$GLOBALS['monitor_bd'];
			$e=array(
				't'=>round($m['inicio'], 3),
				'd'=>(int)round((microtime(true)-$m['inicio'])*1000),
				'c'=>$m['conexion_ms'],
				'f'=>$m['archivo'],
				'q'=>$m['consultas'],
				'b'=>(int)round($m['ms_bd'])
			);
			if (isset($_GET['op']) && is_string($_GET['op'])) {
				$op=substr(preg_replace('/[^A-Za-z0-9_\-]/', '', $_GET['op']), 0, 60);
				if ($op!='') {
					$e['o']=$op;
				}
			}
			if ($m['errores']) {
				$e['e']=$m['errores'];
			}
			if ($m['lentas']) {
				$e['l']=$m['lentas'];
			}
			if ($m['error_conexion']) {
				$e['x']=$m['error_conexion'];
			}
			//Revisión automática de una pantalla (encabezado X-Sondeo, ver config/politicas.php)
			if (!empty($_SERVER['HTTP_X_SONDEO'])) {
				$e['s']=1;
			}
			if (session_status()==PHP_SESSION_ACTIVE && !empty($_SESSION['idusuario'])) {
				$e['u']=(int)$_SESSION['idusuario'];
			} elseif (!empty($m['usuario'])) {
				//Anotado por config/politicas.php, que abre la sesión un momento en las peticiones que no la abren
				$e['u']=(int)$m['usuario'];
			}
			//Huellas que vale la pena guardar: las 3 que más tiempo tomaron, las lentas y las repetidas (posible
			//consulta dentro de un ciclo). Máximo 6 por petición.
			if ($m['huellas']) {
				$h=$m['huellas'];
				uasort($h, function ($a, $b) { return $b[1]<=>$a[1]; });
				$sel=array();
				$i=0;
				foreach ($h as $huella => $v) {
					if (($i<3 && $v[1]>=1) || $v[2]>=$m['lenta'] || $v[0]>=10) {
						$sel[]=array((string)$huella, $v[0], round($v[1], 1), round($v[2], 1));
						if (count($sel)>=6) {
							break;
						}
					}
					$i++;
				}
				if ($sel) {
					$e['h']=$sel;
				}
			}

			$archivo=monitor_carpeta().'/'.date('YmdH', (int)$m['inicio']).'.jsonl';
			$tamano=@filesize($archivo);
			$limite=MONITOR_MB_HORA*1048576;
			if ($tamano!==false && $tamano>2*$limite) {
				return;
			}
			if ($tamano!==false && $tamano>$limite) {
				unset($e['h']);
			}
			$linea=json_encode($e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
			if ($linea===false) {
				return;
			}
			@file_put_contents($archivo, $linea."\n", FILE_APPEND | LOCK_EX);
			//Primera petición de la hora: resume las horas anteriores y borra lo viejo (una sola petición lo hace)
			if ($tamano===false) {
				require_once dirname(__DIR__).'/modelos/MonitorBD.php';
				MonitorBD::mantenimiento_horario();
			}
		} catch (Throwable $x) {
		}
	}

	//Conexión que mide sus consultas. Se comporta igual que mysqli: solo toma el tiempo de query(), prepare() y
	//execute(). Las funciones de procedimiento (mysqli_query($conexion, ...)) no pasan por aquí: use $conexion->query().
	class MonitorMysqli extends mysqli
	{
		#[\ReturnTypeWillChange]
		public function query($query, $result_mode=MYSQLI_STORE_RESULT)
		{
			$inicio=microtime(true);
			$ok=false;
			try {
				$r=parent::query($query, $result_mode);
				$ok=$r!==false;
				return $r;
			} finally {
				monitor_consulta($query, microtime(true)-$inicio, $ok);
			}
		}

		#[\ReturnTypeWillChange]
		public function prepare($query)
		{
			$inicio=microtime(true);
			$ok=false;
			try {
				//Igual que mysqli::prepare (stmt_init + prepare), pero con la sentencia que mide execute()
				$stmt=new MonitorStmt($this);
				$ok=$stmt->prepare($query);
				if (!$ok) {
					return false;
				}
				$stmt->monitor_sql=(string)$query;
				return $stmt;
			} finally {
				monitor_consulta($query, microtime(true)-$inicio, $ok, false);
			}
		}
	}

	class MonitorStmt extends mysqli_stmt
	{
		public $monitor_sql='';

		#[\ReturnTypeWillChange]
		public function execute($params=null)
		{
			$inicio=microtime(true);
			$ok=false;
			try {
				//En PHP < 8.1 execute() no recibe parámetros
				$ok=$params===null ? parent::execute() : parent::execute($params);
				return $ok;
			} finally {
				monitor_consulta($this->monitor_sql, microtime(true)-$inicio, $ok);
			}
		}
	}
}
?>
