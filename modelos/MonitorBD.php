<?php
//Resúmenes del Monitor BD (pestaña "Monitor BD" del panel de administración). config/monitor_bd.php escribe una línea
//por petición en <carpeta de datos>/monitor/AAAAMMDDHH.jsonl (hora de Guadalajara).
//
//Para que consultar no cueste:
// - Cada hora cerrada (MINUTOS_GRACIA después de terminar) se resume UNA vez en r_AAAAMMDDHH.json y su archivo de
//   líneas se borra. Consultar 7 días solo junta 168 resúmenes chicos. Lo hace la primera petición de cada hora, o el
//   panel si llega antes.
// - La hora en curso se resume al consultarla y se guarda 20 s (r_actual.json).
// - Lo único que toca la base es la vista "En vivo" y los nombres de los usuarios, y solo cuando el panel lo pide.
require_once dirname(__DIR__).'/config/monitor_bd.php';

class MonitorBD
{
	//Una hora se da por cerrada estos minutos después de terminar: una petición que empezó a las 16:59 escribe en el
	//archivo de las 16 h al terminar, y no debe llegar cuando ese archivo ya se resumió y se borró
	const MINUTOS_GRACIA=10;
	const SEGUNDOS_ACTUAL=20;
	const MAX_HUELLAS=300;
	const MAX_MODULOS=400;
	const MAX_USUARIOS=200;

	//Periodos del panel: horas hacia atrás (desde el inicio de esa hora) y tamaño de cada barra en segundos
	public static function periodos()
	{
		return array(
			'1h'=>array('horas'=>1, 'cubeta'=>60),
			'6h'=>array('horas'=>6, 'cubeta'=>300),
			'24h'=>array('horas'=>24, 'cubeta'=>900),
			'7d'=>array('horas'=>168, 'cubeta'=>3600)
		);
	}

	// ===================== Resumen de una hora =====================

	private static function vacio($inicio)
	{
		$minutos=array();
		for ($m=0; $m<60; $m++) {
			//peticiones, conexiones fallidas, pico de conexiones simultáneas, consultas, ms en la base, ms conectando
			$minutos[]=array(0, 0, 0, 0, 0, 0);
		}
		return array('v'=>1, 'inicio'=>$inicio, 'min'=>$minutos, 'mod'=>array(), 'hue'=>array(), 'err'=>array(), 'usr'=>array());
	}

	//$inicio: timestamp del inicio de la hora
	public static function resumir_archivo($ruta, $inicio)
	{
		$r=self::vacio($inicio);
		$intervalos=array();
		$f=@fopen($ruta, 'rb');
		if (!$f) {
			return $r;
		}
		while (($linea=fgets($f))!==false) {
			$e=json_decode($linea, true);
			if (is_array($e) && isset($e['t'], $e['f'])) {
				self::agregar($r, $e, $intervalos);
			}
		}
		fclose($f);
		self::picos($r, $intervalos);
		self::recortar($r);
		return $r;
	}

	private static function agregar(&$r, $e, &$intervalos)
	{
		$t=(float)$e['t'];
		$d=isset($e['d']) ? (int)$e['d'] : 0;
		$q=isset($e['q']) ? (int)$e['q'] : 0;
		$b=isset($e['b']) ? (int)$e['b'] : 0;
		$x=isset($e['x']) ? (int)$e['x'] : 0;
		$m=max(0, min(59, (int)floor(($t-$r['inicio'])/60)));

		$r['min'][$m][0]++;
		$r['min'][$m][3]+=$q;
		$r['min'][$m][4]+=$b;
		$r['min'][$m][5]+=isset($e['c']) ? (int)$e['c'] : 0;
		if ($x) {
			$r['min'][$m][1]++;
			$r['err'][$x]=isset($r['err'][$x]) ? $r['err'][$x]+1 : 1;
		} else {
			//Una conexión abierta ocupa su lugar desde que empieza la petición hasta que termina
			$intervalos[]=array($t, $t+max($d, 1)/1000);
		}

		$clave=(string)$e['f'].(isset($e['o']) && $e['o']!=='' ? '|'.$e['o'] : '');
		if (!isset($r['mod'][$clave])) {
			//peticiones, consultas, ms base, ms petición, errores SQL, lentas, conexiones fallidas, automáticas, máx consultas, máx ms
			$r['mod'][$clave]=array(0, 0, 0, 0, 0, 0, 0, 0, 0, 0);
		}
		$mo=&$r['mod'][$clave];
		$mo[0]++;
		$mo[1]+=$q;
		$mo[2]+=$b;
		$mo[3]+=$d;
		$mo[4]+=isset($e['e']) ? (int)$e['e'] : 0;
		$mo[5]+=isset($e['l']) ? (int)$e['l'] : 0;
		$mo[6]+=$x ? 1 : 0;
		$mo[7]+=!empty($e['s']) ? 1 : 0;
		$mo[8]=max($mo[8], $q);
		$mo[9]=max($mo[9], $d);
		unset($mo);

		if (!empty($e['u'])) {
			$u=(int)$e['u'];
			if (!isset($r['usr'][$u])) {
				$r['usr'][$u]=array(0, 0, 0);
			}
			$r['usr'][$u][0]++;
			$r['usr'][$u][1]+=$q;
			$r['usr'][$u][2]+=$b;
		}

		if (!empty($e['h']) && is_array($e['h'])) {
			foreach ($e['h'] as $h) {
				if (!is_array($h) || count($h)<4) {
					continue;
				}
				$huella=(string)$h[0];
				if (!isset($r['hue'][$huella])) {
					//veces, ms total, ms máximo, peticiones, ms por módulo
					$r['hue'][$huella]=array(0, 0, 0, 0, array());
				}
				$hu=&$r['hue'][$huella];
				$hu[0]+=(int)$h[1];
				$hu[1]+=(float)$h[2];
				$hu[2]=max($hu[2], (float)$h[3]);
				$hu[3]++;
				$hu[4][$clave]=(isset($hu[4][$clave]) ? $hu[4][$clave] : 0)+(float)$h[2];
				unset($hu);
			}
		}
	}

	//Pico de conexiones abiertas al mismo tiempo en cada minuto (barrido de inicios y fines)
	private static function picos(&$r, $intervalos)
	{
		$eventos=array();
		foreach ($intervalos as $i) {
			$eventos[]=array($i[0], 1);
			$eventos[]=array($i[1], -1);
		}
		//A la misma hora primero cierran y luego abren
		usort($eventos, function ($a, $b) { return $a[0]==$b[0] ? $a[1]<=>$b[1] : $a[0]<=>$b[0]; });
		$nivel=0;
		$i=0;
		$n=count($eventos);
		for ($m=0; $m<60; $m++) {
			$fin=$r['inicio']+60*($m+1);
			$pico=$nivel;
			while ($i<$n && $eventos[$i][0]<$fin) {
				$nivel+=$eventos[$i][1];
				if ($nivel>$pico) {
					$pico=$nivel;
				}
				$i++;
			}
			$r['min'][$m][2]=max(0, $pico);
		}
	}

	private static function recortar(&$r)
	{
		if (count($r['hue'])>self::MAX_HUELLAS) {
			uasort($r['hue'], function ($a, $b) { return $b[1]<=>$a[1]; });
			$r['hue']=array_slice($r['hue'], 0, self::MAX_HUELLAS, true);
		}
		foreach ($r['hue'] as &$h) {
			if (count($h[4])>5) {
				arsort($h[4]);
				$h[4]=array_slice($h[4], 0, 5, true);
			}
			$h[1]=round($h[1], 1);
		}
		unset($h);
		if (count($r['mod'])>self::MAX_MODULOS) {
			uasort($r['mod'], function ($a, $b) { return $b[2]<=>$a[2]; });
			$r['mod']=array_slice($r['mod'], 0, self::MAX_MODULOS, true);
		}
		if (count($r['usr'])>self::MAX_USUARIOS) {
			uasort($r['usr'], function ($a, $b) { return $b[2]<=>$a[2]; });
			$r['usr']=array_slice($r['usr'], 0, self::MAX_USUARIOS, true);
		}
	}

	// ===================== Archivos =====================

	private static function inicio_hora($t)
	{
		return strtotime(date('Y-m-d H:00:00', $t));
	}

	private static function guardar_json($archivo, $datos)
	{
		$temporal=$archivo.'.'.bin2hex(random_bytes(4)).'.tmp';
		if (@file_put_contents($temporal, json_encode($datos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))===false
			|| !@rename($temporal, $archivo)) {
			@unlink($temporal);
			return false;
		}
		return true;
	}

	private static function leer_json($archivo)
	{
		if (!is_file($archivo)) {
			return null;
		}
		$d=json_decode((string)@file_get_contents($archivo), true);
		return is_array($d) ? $d : null;
	}

	private static function cerrada($inicio)
	{
		return time()>=$inicio+3600+self::MINUTOS_GRACIA*60;
	}

	//Resumen de una hora pasada: el guardado o, si no existe, el de su archivo de líneas. Si la hora ya está cerrada,
	//el resumen se guarda y el archivo de líneas se borra; si no, se calcula sin guardar. null si no hay datos.
	private static function resumen_hora($inicio)
	{
		$carpeta=monitor_carpeta();
		$clave=date('YmdH', $inicio);
		$crudo=$carpeta.'/'.$clave.'.jsonl';
		$guardado=self::leer_json($carpeta.'/r_'.$clave.'.json');
		if ($guardado) {
			//Líneas que llegaron después de resumir (petición de más de MINUTOS_GRACIA): se descartan
			if (is_file($crudo)) {
				@unlink($crudo);
			}
			return $guardado;
		}
		if (!is_file($crudo)) {
			return null;
		}
		$r=self::resumir_archivo($crudo, $inicio);
		if (self::cerrada($inicio) && self::guardar_json($carpeta.'/r_'.$clave.'.json', $r)) {
			@unlink($crudo);
		}
		return $r;
	}

	//Resumen de la hora en curso, guardado SEGUNDOS_ACTUAL segundos
	private static function resumen_actual()
	{
		$carpeta=monitor_carpeta();
		$inicio=self::inicio_hora(time());
		$clave=date('YmdH', $inicio);
		$cache=$carpeta.'/r_actual.json';
		$c=self::leer_json($cache);
		if ($c && isset($c['clave']) && $c['clave']==$clave && @filemtime($cache)>time()-self::SEGUNDOS_ACTUAL) {
			return $c['r'];
		}
		$crudo=$carpeta.'/'.$clave.'.jsonl';
		$r=is_file($crudo) ? self::resumir_archivo($crudo, $inicio) : self::vacio($inicio);
		self::guardar_json($cache, array('clave'=>$clave, 'r'=>$r));
		return $r;
	}

	//Borra lo que pasó de los días a conservar
	private static function limpiar()
	{
		$ajustes=ajustes_copia();
		$limite=date('YmdH', self::inicio_hora(time()-(int)$ajustes['monitor_dias']*86400));
		$carpeta=monitor_carpeta();
		foreach ((array)@scandir($carpeta) as $nombre) {
			if (preg_match('/^(?:r_)?(\d{10})\.jsonl?$/', $nombre, $m) && $m[1]<$limite) {
				@unlink($carpeta.'/'.$nombre);
			} elseif (preg_match('/\.tmp$/', $nombre) && @filemtime($carpeta.'/'.$nombre)<time()-3600) {
				@unlink($carpeta.'/'.$nombre);
			}
		}
	}

	//Lo llama la primera petición de cada hora (config/monitor_bd.php). Solo una petición lo hace; las demás siguen.
	public static function mantenimiento_horario()
	{
		$carpeta=monitor_carpeta();
		$candado=@fopen($carpeta.'/mantenimiento.lock', 'c');
		if (!$candado) {
			return;
		}
		try {
			if (!flock($candado, LOCK_EX | LOCK_NB)) {
				return;
			}
			$actual=date('YmdH');
			$marca=$carpeta.'/mantenimiento.txt';
			if (is_file($marca) && trim((string)@file_get_contents($marca))===$actual) {
				return;
			}
			@file_put_contents($marca, $actual);
			self::limpiar();
			//Horas cerradas sin resumir, de cualquier tamaño (así en disco solo quedan líneas de las últimas 2 horas):
			//máximo 2 por vez. Un archivo de 10 MB tarda unas décimas de segundo, una vez por hora.
			$hechas=0;
			foreach ((array)@scandir($carpeta) as $nombre) {
				if ($hechas>=2) {
					break;
				}
				if (!preg_match('/^(\d{10})\.jsonl$/', $nombre, $m) || $m[1]>=$actual) {
					continue;
				}
				$inicio=strtotime(substr($m[1], 0, 4).'-'.substr($m[1], 4, 2).'-'.substr($m[1], 6, 2).' '.substr($m[1], 8, 2).':00:00');
				if ($inicio && self::cerrada($inicio)) {
					self::resumen_hora($inicio);
					$hechas++;
				}
			}
		} catch (Throwable $e) {
		} finally {
			@flock($candado, LOCK_UN);
			@fclose($candado);
		}
	}

	// ===================== Consulta del panel =====================

	public function resumen($periodo)
	{
		$periodos=self::periodos();
		if (!isset($periodos[$periodo])) {
			$periodo='1h';
		}
		$cubeta=$periodos[$periodo]['cubeta'];
		$ahora=time();
		$actual=self::inicio_hora($ahora);
		$desde=self::inicio_hora($ahora-$periodos[$periodo]['horas']*3600);
		self::limpiar();

		$n=(int)ceil(($ahora-$desde+1)/$cubeta);
		$serie=array();
		for ($i=0; $i<$n; $i++) {
			$serie[]=array($desde+$i*$cubeta, 0, 0, 0, 0, 0, 0);
		}
		$mod=array();
		$hue=array();
		$err=array();
		$usr=array();
		$horas_con_datos=0;

		for ($h=$desde; $h<=$actual; $h+=3600) {
			$r=$h==$actual ? self::resumen_actual() : self::resumen_hora($h);
			if (!$r) {
				continue;
			}
			$con_datos=false;
			foreach ($r['min'] as $m => $v) {
				if (!$v[0]) {
					continue;
				}
				$con_datos=true;
				$i=(int)floor(($h+60*$m-$desde)/$cubeta);
				if (!isset($serie[$i])) {
					continue;
				}
				$serie[$i][1]+=$v[0];
				$serie[$i][2]+=$v[1];
				$serie[$i][3]=max($serie[$i][3], $v[2]);
				$serie[$i][4]+=$v[3];
				$serie[$i][5]+=$v[4];
				$serie[$i][6]+=$v[5];
			}
			$horas_con_datos+=$con_datos ? 1 : 0;
			foreach ($r['mod'] as $k => $v) {
				if (!isset($mod[$k])) {
					$mod[$k]=$v;
					continue;
				}
				for ($j=0; $j<8; $j++) {
					$mod[$k][$j]+=$v[$j];
				}
				$mod[$k][8]=max($mod[$k][8], $v[8]);
				$mod[$k][9]=max($mod[$k][9], $v[9]);
			}
			foreach ($r['hue'] as $k => $v) {
				if (!isset($hue[$k])) {
					$hue[$k]=$v;
					continue;
				}
				$hue[$k][0]+=$v[0];
				$hue[$k][1]+=$v[1];
				$hue[$k][2]=max($hue[$k][2], $v[2]);
				$hue[$k][3]+=$v[3];
				foreach ($v[4] as $mk => $ms) {
					$hue[$k][4][$mk]=(isset($hue[$k][4][$mk]) ? $hue[$k][4][$mk] : 0)+$ms;
				}
			}
			foreach ($r['err'] as $k => $v) {
				$err[$k]=(isset($err[$k]) ? $err[$k] : 0)+$v;
			}
			foreach ($r['usr'] as $k => $v) {
				if (!isset($usr[$k])) {
					$usr[$k]=$v;
					continue;
				}
				for ($j=0; $j<3; $j++) {
					$usr[$k][$j]+=$v[$j];
				}
			}
		}

		//Totales
		$t=array('peticiones'=>0, 'fallidas'=>0, 'consultas'=>0, 'ms_bd'=>0, 'ms_conexion'=>0, 'pico'=>0, 'pico_hora'=>0,
			'errores'=>0, 'lentas'=>0, 'automaticas'=>0);
		foreach ($serie as $s) {
			$t['peticiones']+=$s[1];
			$t['fallidas']+=$s[2];
			$t['consultas']+=$s[4];
			$t['ms_bd']+=$s[5];
			$t['ms_conexion']+=$s[6];
			if ($s[3]>$t['pico']) {
				$t['pico']=$s[3];
				$t['pico_hora']=$s[0];
			}
		}
		foreach ($mod as $v) {
			$t['errores']+=$v[4];
			$t['lentas']+=$v[5];
			$t['automaticas']+=$v[7];
		}

		//Módulos: los que más tiempo hacen esperar a la base primero
		uasort($mod, function ($a, $b) { return $b[2]<=>$a[2] ?: $b[1]<=>$a[1]; });
		$modulos=array();
		foreach (array_slice($mod, 0, 150, true) as $k => $v) {
			$partes=explode('|', $k, 2);
			$modulos[]=array('archivo'=>$partes[0], 'op'=>isset($partes[1]) ? $partes[1] : '', 'peticiones'=>$v[0],
				'consultas'=>$v[1], 'ms_bd'=>$v[2], 'ms_peticion'=>$v[3], 'errores'=>$v[4], 'lentas'=>$v[5], 'fallidas'=>$v[6],
				'automaticas'=>$v[7], 'max_consultas'=>$v[8], 'max_ms'=>$v[9]);
		}

		uasort($hue, function ($a, $b) { return $b[1]<=>$a[1]; });
		$consultas=array();
		foreach (array_slice($hue, 0, 60, true) as $k => $v) {
			arsort($v[4]);
			$consultas[]=array('huella'=>(string)$k, 'veces'=>$v[0], 'ms_total'=>(int)round($v[1]), 'ms_max'=>(int)round($v[2]),
				'peticiones'=>$v[3], 'modulos'=>array_slice(array_keys($v[4]), 0, 3));
		}

		uasort($usr, function ($a, $b) { return $b[2]<=>$a[2]; });
		$usuarios=array();
		foreach (array_slice($usr, 0, 15, true) as $k => $v) {
			$usuarios[]=array('idusuario'=>(int)$k, 'peticiones'=>$v[0], 'consultas'=>$v[1], 'ms_bd'=>$v[2]);
		}
		$this->nombres($usuarios);

		$errores=array();
		foreach ($err as $codigo => $veces) {
			$errores[]=array('codigo'=>(int)$codigo, 'veces'=>$veces, 'texto'=>self::texto_error((int)$codigo));
		}

		$ajustes=ajustes_copia();
		return array('periodo'=>$periodo, 'desde'=>$desde, 'hasta'=>$ahora, 'cubeta'=>$cubeta, 'serie'=>$serie,
			'totales'=>$t, 'modulos'=>$modulos, 'total_modulos'=>count($mod), 'consultas'=>$consultas, 'usuarios'=>$usuarios,
			'errores_conexion'=>$errores, 'horas_con_datos'=>$horas_con_datos, 'limites'=>$this->limites(),
			'activo'=>(int)$ajustes['monitor_activo'], 'lenta_ms'=>(int)$ajustes['monitor_lenta_ms'],
			//Segundos de diferencia con UTC: el panel muestra las horas de Guadalajara sin depender del navegador
			'desfase'=>(int)date('Z'), 'carpeta_kb'=>self::tamano_carpeta());
	}

	//Límites de conexiones de MySQL. max_user_connections=0: el usuario solo tiene el límite general (max_connections).
	private function limites()
	{
		global $conexion;
		$limites=array('max_user_connections'=>null, 'max_connections'=>null);
		try {
			$l=$conexion->query('SELECT @@max_user_connections AS mu, @@max_connections AS mc');
			if ($l && $f=$l->fetch_assoc()) {
				$limites['max_user_connections']=(int)$f['mu'];
				$limites['max_connections']=(int)$f['mc'];
			}
		} catch (Throwable $e) {
		}
		return $limites;
	}

	//Nombre de los usuarios de la lista (una consulta, solo al consultar el panel)
	private function nombres(&$usuarios)
	{
		global $conexion;
		if (!$usuarios) {
			return;
		}
		try {
			$ids=implode(',', array_map(function ($u) { return (int)$u['idusuario']; }, $usuarios));
			$r=$conexion->query("SELECT idusuario, CONCAT_WS(' ', nombre, apellido_p) AS nombre, login FROM usuario WHERE idusuario IN ($ids)");
			$nombres=array();
			while ($r && $f=$r->fetch_assoc()) {
				$nombres[(int)$f['idusuario']]=array($f['nombre'], $f['login']);
			}
			foreach ($usuarios as &$u) {
				$u['nombre']=isset($nombres[$u['idusuario']]) ? $nombres[$u['idusuario']][0] : '';
				$u['login']=isset($nombres[$u['idusuario']]) ? $nombres[$u['idusuario']][1] : '';
			}
			unset($u);
		} catch (Throwable $e) {
		}
	}

	private static function tamano_carpeta()
	{
		$total=0;
		$carpeta=monitor_carpeta();
		foreach ((array)@scandir($carpeta) as $nombre) {
			if ($nombre!='.' && $nombre!='..') {
				$total+=(int)@filesize($carpeta.'/'.$nombre);
			}
		}
		return (int)ceil($total/1024);
	}

	public static function texto_error($codigo)
	{
		$textos=array(
			1040=>'Demasiadas conexiones en el servidor MySQL (max_connections).',
			1203=>'El usuario de la base llegó a su límite de conexiones simultáneas (max_user_connections).',
			1226=>'El usuario de la base llegó a un límite por hora del hosting (conexiones o consultas por hora).',
			1045=>'Usuario o contraseña de la base rechazados.',
			2002=>'No se pudo llegar al servidor de la base.',
			2006=>'El servidor de la base cerró la conexión.',
			-1=>'Falla de conexión sin código.'
		);
		return isset($textos[$codigo]) ? $textos[$codigo] : 'Error '.$codigo.' de MySQL.';
	}

	// ===================== En vivo =====================

	//Conexiones abiertas AHORA del usuario de la base (SHOW PROCESSLIST) y sus límites. Dos consultas, solo a pedido.
	public function vivo()
	{
		global $conexion;
		$propia=(int)$conexion->thread_id;
		$conexiones=array();

		//Huella -> módulo que más la usó, para decir de dónde viene cada consulta en curso. Sale de la última copia del
		//resumen de la hora (la deja la consulta del panel), sin volver a leer el archivo de la hora: esta vista se
		//puede pedir cada 15 s y no debe sumar carga cuando el sistema está saturado.
		$origen=array();
		$copia=self::leer_json(monitor_carpeta().'/r_actual.json');
		if ($copia && isset($copia['r']['hue'])) {
			foreach ($copia['r']['hue'] as $huella => $v) {
				if ($v[4]) {
					arsort($v[4]);
					$origen[$huella]=key($v[4]);
				}
			}
		}

		$r=$conexion->query('SHOW FULL PROCESSLIST');
		while ($r && $f=$r->fetch_assoc()) {
			//Sin el permiso PROCESS (hosting compartido) MySQL solo devuelve las del propio usuario; se filtra igual
			if ((int)$f['Id']==$propia || (string)$f['User']!==DB_USERNAME) {
				continue;
			}
			$huella=$f['Info']!==null ? monitor_huella($f['Info']) : '';
			$conexiones[]=array('id'=>(int)$f['Id'], 'comando'=>(string)$f['Command'], 'segundos'=>(int)$f['Time'],
				'estado'=>(string)$f['State'], 'huella'=>$huella, 'modulo'=>isset($origen[$huella]) ? $origen[$huella] : '');
		}
		usort($conexiones, function ($a, $b) { return $b['segundos']<=>$a['segundos']; });

		$limites=$this->limites();

		return array('conexiones'=>$conexiones, 'limites'=>$limites, 'hora'=>time(), 'desfase'=>(int)date('Z'),
			'ultimo_minuto'=>self::ultimo_minuto());
	}

	//Peticiones y conexiones fallidas de los últimos 60 s. Solo lee el final del archivo de la hora (y del de la hora
	//anterior en el primer minuto), no el archivo completo.
	private static function ultimo_minuto()
	{
		$resultado=array('peticiones'=>0, 'fallidas'=>0);
		$desde=time()-60;
		$carpeta=monitor_carpeta();
		foreach (array_unique(array(date('YmdH', $desde), date('YmdH'))) as $clave) {
			$f=@fopen($carpeta.'/'.$clave.'.jsonl', 'rb');
			if (!$f) {
				continue;
			}
			$tamano=(int)@filesize($carpeta.'/'.$clave.'.jsonl');
			if ($tamano>262144) {
				fseek($f, $tamano-262144);
				//La primera línea quedó cortada
				fgets($f);
			}
			while (($linea=fgets($f))!==false) {
				$e=json_decode($linea, true);
				//La línea se escribe al terminar: cuenta por la hora de fin
				if (is_array($e) && isset($e['t']) && (float)$e['t']+(isset($e['d']) ? $e['d'] : 0)/1000>=$desde) {
					$resultado['peticiones']++;
					$resultado['fallidas']+=!empty($e['x']) ? 1 : 0;
				}
			}
			fclose($f);
		}
		return $resultado;
	}
}
?>
