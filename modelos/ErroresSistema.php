<?php
//Lectura del registro de errores para la pestaña "Errores" del panel de administración (ajax/panel_admin.php,
//operaciones errores_*). Los errores los escriben config/errores_registro.php y ajax/errores.php en archivos del día;
//aquí se agrupan por firma (el mismo error en el mismo lugar). Ver docs/errores_sistema.md.
//La base solo se usa para los nombres de los usuarios. El estado de cada error (resuelto, ignorado) se guarda en
//errores/estados.json.
require_once dirname(__DIR__).'/config/errores_registro.php';

class ErroresSistema
{
	//Tope de lo que se lee en una consulta del panel (MB de archivos)
	const MAX_LEER_MB = 150;
	//Errores distintos que se devuelven al panel
	const MAX_FILAS = 300;
	//Veces con detalle que se muestran de un error
	const MAX_VECES = 40;
	//Segundos antes y después de un error en los que se buscan otros errores de la misma sesión
	const VENTANA_RELACIONADOS = 180;

	private $truncado = false;

	public static function origen($tipo)
	{
		return in_array($tipo, array('php', 'excepcion', 'respuesta'), true) ? 'servidor' : 'navegador';
	}

	//Días del periodo, limitados a los que se conservan
	public static function dias($periodo)
	{
		$periodos=array('24h'=>1, '7d'=>7, '30d'=>30, '90d'=>90);
		$dias=isset($periodos[$periodo]) ? $periodos[$periodo] : 7;
		$ajustes=ajustes_copia();
		return min($dias, max(1, (int)$ajustes['errores_dias']));
	}

	//Recorre los registros desde $desde (timestamp), del más viejo al más nuevo. Si los archivos del periodo pasan del
	//tope se dejan fuera los días más viejos (lo reciente es lo que importa) y se marca truncado.
	private function recorrer($desde, $fn)
	{
		$carpeta=errores_carpeta();
		$dias=array();
		for ($t=$desde; $t<=time()+86400; $t+=86400) {
			$dias[date('Ymd', $t)]=true;
		}
		$archivos=array();
		$total=0;
		foreach (array_reverse(array_keys($dias)) as $dia) {
			$ruta=$carpeta.'/'.$dia.'.jsonl';
			$tamano=@filesize($ruta);
			if ($tamano===false) {
				continue;
			}
			if ($archivos && $total+$tamano>self::MAX_LEER_MB*1048576) {
				$this->truncado=true;
				break;
			}
			$total+=$tamano;
			array_unshift($archivos, $ruta);
		}
		foreach ($archivos as $ruta) {
			$h=@fopen($ruta, 'r');
			if (!$h) {
				continue;
			}
			while (($linea=fgets($h))!==false) {
				$r=json_decode($linea, true);
				if (!is_array($r) || !isset($r['t'], $r['firma']) || $r['t']<$desde) {
					continue;
				}
				$fn($r);
			}
			fclose($h);
		}
	}

	// ===================== Estados (resuelto, ignorado) =====================

	private static function archivo_estados()
	{
		return errores_carpeta().'/estados.json';
	}

	public static function estados()
	{
		$e=json_decode((string)@file_get_contents(self::archivo_estados()), true);
		return is_array($e) ? $e : array();
	}

	//Estado que se muestra: un error resuelto que vuelve a pasar después de marcarlo "reapareció"
	private static function estado_visible($estados, $firma, $ultima)
	{
		if (!isset($estados[$firma]['e'], $estados[$firma]['t']) || !in_array($estados[$firma]['e'], array('resuelto', 'ignorado'), true)) {
			return 'nuevo';
		}
		$e=$estados[$firma];
		if ($e['e']=='resuelto' && $ultima>(int)$e['t']) {
			return 'reaparecio';
		}
		return $e['e'];
	}

	public function cambiar_estado($firma, $estado, $idusuario)
	{
		if (!preg_match('/^[a-f0-9]{16}$/', (string)$firma) || !in_array($estado, array('nuevo', 'resuelto', 'ignorado'), true)) {
			throw new ErrorPanel('Datos no válidos.');
		}
		$candado=@fopen(errores_carpeta().'/estados.lock', 'c');
		if ($candado) {
			flock($candado, LOCK_EX);
		}
		try {
			$estados=self::estados();
			if ($estado=='nuevo') {
				unset($estados[$firma]);
			} else {
				$estados[$firma]=array('e'=>$estado, 'u'=>(int)$idusuario, 't'=>time());
			}
			$archivo=self::archivo_estados();
			$temporal=$archivo.'.'.bin2hex(random_bytes(4)).'.tmp';
			if (@file_put_contents($temporal, json_encode($estados))===false || !@rename($temporal, $archivo)) {
				@unlink($temporal);
				throw new ErrorPanel('No se pudo guardar el estado (carpeta de datos sin permiso de escritura).');
			}
		} finally {
			if ($candado) {
				flock($candado, LOCK_UN);
				fclose($candado);
			}
		}
		return $estado=='nuevo' ? null : $estados[$firma];
	}

	// ===================== Resumen =====================

	//Errores del periodo agrupados por firma, con los filtros del panel
	public function resumen($periodo, $filtros)
	{
		errores_limpieza_horaria();
		$dias=self::dias($periodo);
		$desde=time()-$dias*86400;
		$hoy=strtotime('today');
		$estados=self::estados();
		$grupos=array();
		$usuarios=array();
		$total=0;
		$ultima_hora=0;

		$this->recorrer($desde, function ($r) use (&$grupos, &$usuarios, &$total, &$ultima_hora, $hoy) {
			$f=$r['firma'];
			$veces=isset($r['veces']) ? max(1, (int)$r['veces']) : 1;
			if (!isset($grupos[$f])) {
				$grupos[$f]=array('firma'=>$f, 'tipo'=>(string)$r['tipo'], 'nivel'=>isset($r['nivel']) ? (string)$r['nivel'] : '',
					'mensaje'=>isset($r['mensaje']) ? (string)$r['mensaje'] : '', 'archivo'=>isset($r['archivo']) ? (string)$r['archivo'] : '',
					'linea'=>isset($r['linea']) ? (int)$r['linea'] : 0, 'total'=>0, 'hoy'=>0, 'primera'=>(int)$r['t'], 'ultima'=>0,
					'usuarios'=>array(), 'modulos'=>array());
			}
			$g=&$grupos[$f];
			$g['total']+=$veces;
			if ($r['t']>=$hoy) {
				$g['hoy']+=$veces;
			}
			if ($r['t']>=$g['ultima']) {
				$g['ultima']=(int)$r['t'];
				//El mensaje completo del registro más reciente (los resumidos lo traen recortado)
				if (empty($r['resumido']) && isset($r['mensaje'])) {
					$g['mensaje']=(string)$r['mensaje'];
				}
			}
			if ($r['t']>=time()-3600) {
				$ultima_hora+=$veces;
			}
			if (!empty($r['u'])) {
				$g['usuarios'][(int)$r['u']]=true;
				$usuarios[(int)$r['u']]=true;
			}
			//Sin los parámetros de la página (los del navegador traen ?id=...)
			$modulo=(isset($r['f']) ? preg_replace('/\?.*$/s', '', (string)$r['f']) : '').(!empty($r['o']) ? '|'.$r['o'] : '');
			if ($modulo!='' && count($g['modulos'])<5) {
				$g['modulos'][$modulo]=true;
			}
			$total+=$veces;
			unset($g);
		});

		$texto=isset($filtros['texto']) ? mb_strtolower(trim((string)$filtros['texto']), 'UTF-8') : '';
		$filas=array();
		$cuenta_estados=array('nuevo'=>0, 'reaparecio'=>0, 'resuelto'=>0, 'ignorado'=>0);
		foreach ($grupos as $g) {
			$g['estado']=self::estado_visible($estados, $g['firma'], $g['ultima']);
			$g['origen']=self::origen($g['tipo']);
			$cuenta_estados[$g['estado']]++;
			$estado=isset($filtros['estado']) ? $filtros['estado'] : 'pendientes';
			if ($estado=='pendientes' && !in_array($g['estado'], array('nuevo', 'reaparecio'), true)) {
				continue;
			}
			if (in_array($estado, array('resuelto', 'ignorado'), true) && $g['estado']!=$estado) {
				continue;
			}
			if (!empty($filtros['origen']) && $filtros['origen']!='todos' && $g['origen']!=$filtros['origen']) {
				continue;
			}
			if (!empty($filtros['sin_avisos']) && $g['nivel']=='aviso') {
				continue;
			}
			if ($texto!='' && mb_strpos(mb_strtolower($g['mensaje'].' '.$g['archivo'].' '.implode(' ', array_keys($g['modulos'])), 'UTF-8'), $texto)===false) {
				continue;
			}
			$g['usuarios']=count($g['usuarios']);
			$g['modulos']=array_keys($g['modulos']);
			$g['mensaje']=errores_texto($g['mensaje'], 400);
			$g['primera_txt']=date('d/m/Y H:i', $g['primera']);
			$g['ultima_txt']=date('d/m/Y H:i', $g['ultima']);
			if (isset($estados[$g['firma']])) {
				$g['marcado']=date('d/m/Y H:i', (int)$estados[$g['firma']]['t']);
			}
			$filas[]=$g;
		}
		usort($filas, function ($a, $b) { return $b['ultima']<=>$a['ultima']; });
		$total_filas=count($filas);

		$ajustes=ajustes_copia();
		return array(
			'periodo'=>$periodo, 'dias'=>$dias,
			'kpis'=>array('ocurrencias'=>$total, 'distintos'=>count($grupos), 'usuarios'=>count($usuarios),
				'ultima_hora'=>$ultima_hora, 'pendientes'=>$cuenta_estados['nuevo']+$cuenta_estados['reaparecio'],
				'reaparecidos'=>$cuenta_estados['reaparecio']),
			'errores'=>array_slice($filas, 0, self::MAX_FILAS),
			'total_filas'=>$total_filas,
			'truncado'=>$this->truncado,
			'activo'=>!empty($ajustes['errores_activo']),
			'carpeta'=>errores_carpeta(),
			'hora'=>date('d/m/Y H:i:s')
		);
	}

	// ===================== Detalle de un error =====================

	//Las últimas veces de un error, con su contexto, la ruta del usuario y otros errores de la misma sesión
	public function detalle($firma, $periodo)
	{
		if (!preg_match('/^[a-f0-9]{16}$/', (string)$firma)) {
			throw new ErrorPanel('Error no válido.');
		}
		$desde=time()-self::dias($periodo)*86400;
		$veces=array();
		$resumidas=0;
		$base=null;
		$this->recorrer($desde, function ($r) use ($firma, &$veces, &$resumidas, &$base) {
			if ($r['firma']!==$firma) {
				return;
			}
			if (!empty($r['resumido'])) {
				$resumidas+=isset($r['veces']) ? max(1, (int)$r['veces']) : 1;
				if (!$base) {
					$base=$r;
				}
				return;
			}
			$base=$r;
			$veces[]=$r;
			if (count($veces)>self::MAX_VECES) {
				array_shift($veces);
			}
		});
		if (!$base) {
			throw new ErrorPanel('Ese error ya no está en el periodo elegido.');
		}
		$veces=array_reverse($veces);

		//Otros errores de las mismas sesiones cerca de cada vez (p. ej. el error de PHP y lo que vio el navegador)
		$sesiones=array();
		foreach ($veces as $v) {
			if (!empty($v['ses'])) {
				$sesiones[$v['ses']][]=(int)$v['t'];
			}
		}
		$relacionados=array();
		if ($sesiones) {
			$ventana=self::VENTANA_RELACIONADOS;
			$primera=min(array_map('min', $sesiones))-$ventana;
			$this->truncado=false;
			$this->recorrer($primera, function ($r) use ($firma, $sesiones, $ventana, &$relacionados) {
				if ($r['firma']===$firma || empty($r['ses']) || !isset($sesiones[$r['ses']])) {
					return;
				}
				foreach ($sesiones[$r['ses']] as $t) {
					if (abs($r['t']-$t)<=$ventana) {
						$relacionados[$r['ses']][]=array('t'=>(int)$r['t'], 'hora'=>date('H:i:s', $r['t']), 'firma'=>$r['firma'],
							'tipo'=>(string)$r['tipo'], 'nivel'=>isset($r['nivel']) ? (string)$r['nivel'] : '',
							'mensaje'=>errores_texto(isset($r['mensaje']) ? $r['mensaje'] : '', 300),
							'modulo'=>(isset($r['f']) ? $r['f'] : '').(!empty($r['o']) ? '?op='.$r['o'] : ''));
						break;
					}
				}
			});
		}

		$ids=array();
		foreach ($veces as $v) {
			if (!empty($v['u'])) {
				$ids[(int)$v['u']]=true;
			}
			foreach (isset($v['ruta']) && is_array($v['ruta']) ? $v['ruta'] : array() as $p) {
				if (!empty($p['u'])) {
					$ids[(int)$p['u']]=true;
				}
			}
		}
		$nombres=$this->nombres(array_keys($ids));

		$lista=array();
		foreach ($veces as $v) {
			$u=!empty($v['u']) ? (int)$v['u'] : 0;
			//Sin usuario en la petición (sesión ya cerrada): el de su ruta
			if (!$u && !empty($v['ruta'])) {
				foreach (array_reverse($v['ruta']) as $p) {
					if (!empty($p['u'])) {
						$u=(int)$p['u'];
						break;
					}
				}
			}
			$item=array(
				'id'=>isset($v['id']) ? (string)$v['id'] : '',
				't'=>(int)$v['t'],
				'fecha'=>date('d/m/Y H:i:s', $v['t']),
				'usuario'=>$u ? (isset($nombres[$u]) ? $nombres[$u] : 'Usuario '.$u) : '',
				'veces'=>isset($v['veces']) ? (int)$v['veces'] : 1,
				'peticion'=>array_intersect_key($v, array_flip(array('f', 'o', 'm', 's', 'd', 'q', 'p'))),
				'navegador'=>isset($v['navegador']) ? (string)$v['navegador'] : '',
				'traza'=>isset($v['traza']) && is_array($v['traza']) ? $v['traza'] : array(),
				'detalle'=>isset($v['detalle']) ? (string)$v['detalle'] : '',
				'contexto'=>isset($v['contexto']) ? (string)$v['contexto'] : '',
				'ruta'=>$this->ruta($v),
				'relacionados'=>array()
			);
			if (!empty($v['ses']) && isset($relacionados[$v['ses']])) {
				foreach ($relacionados[$v['ses']] as $x) {
					if (abs($x['t']-$v['t'])<=self::VENTANA_RELACIONADOS) {
						$item['relacionados'][]=$x;
					}
				}
				$item['relacionados']=array_slice($item['relacionados'], 0, 15);
			}
			$lista[]=$item;
		}

		$estados=self::estados();
		$ultima=$veces ? (int)$veces[0]['t'] : (int)$base['t'];
		return array(
			'error'=>array('firma'=>$firma, 'tipo'=>(string)$base['tipo'], 'nivel'=>isset($base['nivel']) ? (string)$base['nivel'] : '',
				'origen'=>self::origen($base['tipo']), 'mensaje'=>isset($base['mensaje']) ? (string)$base['mensaje'] : '',
				'archivo'=>isset($base['archivo']) ? (string)$base['archivo'] : '', 'linea'=>isset($base['linea']) ? (int)$base['linea'] : 0,
				'estado'=>self::estado_visible($estados, $firma, $ultima)),
			'veces'=>$lista,
			'resumidas'=>$resumidas,
			'truncado'=>$this->truncado
		);
	}

	//Ruta de una vez: peticiones de la sesión (servidor) y lo que hizo en el navegador, juntas y en orden
	private function ruta($v)
	{
		$pasos=array();
		foreach (isset($v['ruta']) && is_array($v['ruta']) ? $v['ruta'] : array() as $p) {
			if (!isset($p['t'])) {
				continue;
			}
			$texto=(isset($p['m']) ? $p['m'].' ' : '').(isset($p['f']) ? $p['f'] : '').(!empty($p['o']) ? '?op='.$p['o'] : '');
			if (!empty($p['q']) && is_array($p['q'])) {
				$q=array();
				foreach ($p['q'] as $k => $x) {
					$q[]=$k.'='.$x;
				}
				$texto.=(empty($p['o']) ? '?' : '&').implode('&', $q);
			}
			$extra=array();
			if (!empty($p['p']) && is_array($p['p'])) {
				$extra[]='envió: '.implode(', ', array_slice($p['p'], 0, 15));
			}
			$pasos[]=array('t'=>(int)$p['t'], 'hora'=>date('H:i:s', $p['t']), 'origen'=>'servidor', 'tipo'=>'peticion',
				'texto'=>$texto, 'estado'=>isset($p['s']) ? (int)$p['s'] : 0, 'ms'=>isset($p['d']) ? (int)$p['d'] : 0,
				'errores'=>isset($p['e']) ? (int)$p['e'] : 0, 'extra'=>implode(' · ', $extra));
		}
		$tipos=array('v'=>'vista', 'c'=>'clic', 's'=>'eligio', 'm'=>'ventana', 'x'=>'peticion', 'e'=>'error');
		foreach (isset($v['rc']) && is_array($v['rc']) ? $v['rc'] : array() as $p) {
			if (!is_array($p) || count($p)<3 || !isset($tipos[$p[1]])) {
				continue;
			}
			//Las peticiones del navegador ya están del lado del servidor (con más datos): solo se dejan las que fallaron
			if ($p[1]=='x' && !preg_match('/→ (0|5\d\d|cancelada)\b/u', (string)$p[2])) {
				continue;
			}
			$pasos[]=array('t'=>(int)$p[0], 'hora'=>date('H:i:s', (int)$p[0]), 'origen'=>'navegador', 'tipo'=>$tipos[$p[1]], 'texto'=>(string)$p[2]);
		}
		usort($pasos, function ($a, $b) {
			return $a['t']==$b['t'] ? strcmp($b['origen'], $a['origen']) : $a['t']<=>$b['t'];
		});
		//La misma petición seguida y sin errores (una pantalla que se refresca sola, o el mismo botón dos veces) va en un
		//solo renglón con las veces y la hora de la última
		$juntos=array();
		foreach ($pasos as $p) {
			$u=count($juntos)-1;
			if ($u>=0 && $p['origen']=='servidor' && $juntos[$u]['origen']=='servidor' && empty($p['errores']) && empty($juntos[$u]['errores'])
				&& $p['texto']===$juntos[$u]['texto'] && $p['estado']===$juntos[$u]['estado'] && $p['extra']===$juntos[$u]['extra']) {
				$juntos[$u]['repite']=(isset($juntos[$u]['repite']) ? $juntos[$u]['repite'] : 1)+1;
				$juntos[$u]['hasta']=$p['hora'];
				continue;
			}
			$juntos[]=$p;
		}
		return array_slice($juntos, -60);
	}

	private function nombres($ids)
	{
		global $conexion;
		$nombres=array();
		$ids=array_values(array_filter(array_map('intval', $ids)));
		if (!$ids) {
			return $nombres;
		}
		try {
			if (!isset($conexion) || !($conexion instanceof mysqli)) {
				require_once dirname(__DIR__).'/config/Conexion.php';
			}
			$r=$conexion->query("SELECT idusuario, CONCAT_WS(' ', nombre, apellido_p) AS nombre, login FROM usuario WHERE idusuario IN (".implode(',', $ids).")");
			if ($r) {
				while ($f=$r->fetch_assoc()) {
					$nombres[(int)$f['idusuario']]=trim($f['nombre']).($f['login']!='' ? ' ('.$f['login'].')' : '');
				}
			}
		} catch (Throwable $e) {
		}
		return $nombres;
	}
}
?>
