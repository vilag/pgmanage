<?php
//Módulo "Flujos del sistema" (flujos.php, solo developers).
//
//Consolida los eventos que guarda config/flujos_captura.php en UN registro JSON por flujo (tabla dev_flujo).
//Un flujo es el proceso que empieza en una vista (p. ej. sale_product.php): qué ventanas abre el usuario, qué
//botones usa, qué peticiones AJAX dispara y en qué orden, qué código ejecuta cada una (JS -> ajax -> modelo) y
//qué tablas lee o modifica. Si aparece algo nuevo se actualiza el mismo registro (nunca se crea otro para el
//mismo flujo) y queda anotado en su historial de cambios.
//
//Todo el trabajo pesado ocurre aquí, en peticiones del developer y por tramos cortos de tiempo: las peticiones
//de los demás usuarios nunca consultan estas tablas.
require_once __DIR__."/../config/Conexion.php";

Class Flujos
{
	const ESQUEMA=1;
	const SEGUNDOS_POR_TRAMO=6;
	//Los eventos de un tramo se tienen en memoria (~4 KB cada uno ya decodificado): 5 000 caben en ~20 MB
	const LINEAS_POR_TRAMO=5000;
	const MAX_CAMBIOS=100;
	const MAX_SECUENCIAS=15;
	const MAX_PASOS=30;
	const MAX_CLICS=150;
	const MAX_BYTES_CAPTURA=2097152;
	//Un clic dispara una petición AJAX si ocurre como máximo este tiempo antes
	const MS_DISPARADOR=3000;
	//Al abrir el módulo solo se consolida solo si lo pendiente cabe en un tramo (una línea de evento ocupa más de
	//200 bytes): lo que sea más grande espera a la nocturna o al botón, para no cargar el servidor en hora pico
	const AUTO_MAX_BYTES=1048576;
	//Consolidaciones que se muestran en la pestaña Consolidaciones
	const MAX_CONSOLIDACIONES=200;

	private $cambios_tramo=array();
	private $nuevos_tramo=array();
	private $archivos=array();
	private $clases=null;
	private $fuentes_cliente=null;
	private $tablas=null;

	public function __construct()
	{

	}

	public function carpeta()
	{
		return flujo_carpeta();
	}

	// ---------------------------------------------------------------- carpeta, ajustes y estado

	//Crea la carpeta de datos si falta. Por si quedara dentro de la carpeta pública, se protege con .htaccess.
	private function preparar_carpeta()
	{
		$carpeta=$this->carpeta();
		if ($carpeta=='') {
			throw new Exception('Falta config/entorno_dev.php (ver config/entorno_dev.ejemplo.php).');
		}
		if (!is_dir($carpeta) && !@mkdir($carpeta, 0770, true)) {
			throw new Exception('No se pudo crear la carpeta de datos '.$carpeta.'.');
		}
		if (!is_file($carpeta.'/.htaccess')) {
			@file_put_contents($carpeta.'/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
			@file_put_contents($carpeta.'/index.html', '');
		}
		if (!is_writable($carpeta)) {
			throw new Exception('PHP no puede escribir en la carpeta de datos '.$carpeta.'.');
		}
		return $carpeta;
	}

	//La carpeta de datos no debería poder descargarse desde internet
	private function carpeta_publica($carpeta)
	{
		$raiz=isset($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
		$real=realpath($carpeta);
		if (!$raiz || !$real) {
			return false;
		}
		$raiz=str_replace('\\', '/', $raiz).'/';
		return strncasecmp(str_replace('\\', '/', $real).'/', $raiz, strlen($raiz))==0;
	}

	//Tablas del módulo que existen en la base
	private function tablas_dev()
	{
		if ($this->tablas===null) {
			$this->tablas=array();
			$rspta=ejecutarConsulta("SHOW TABLES LIKE 'dev\\_flujo%'");
			while ($rspta && $reg = $rspta->fetch_row()) {
				$this->tablas[]=$reg[0];
			}
		}
		return $this->tablas;
	}

	public function tablas_existen()
	{
		return !array_diff(array('dev_flujo', 'dev_flujo_captura'), $this->tablas_dev());
	}

	public function estado()
	{
		$carpeta=$this->carpeta();
		$e=array(
			'configurado'=>$carpeta!='',
			'carpeta'=>$carpeta,
			'carpeta_existe'=>$carpeta!='' && is_dir($carpeta),
			'carpeta_escribible'=>$carpeta!='' && is_dir($carpeta) && is_writable($carpeta),
			'carpeta_publica'=>$carpeta!='' && is_dir($carpeta) && $this->carpeta_publica($carpeta),
			'tablas'=>$this->tablas_existen(),
			'tabla_consolidaciones'=>in_array('dev_flujo_consolidacion', $this->tablas_dev()),
			'auto_max_bytes'=>self::AUTO_MAX_BYTES,
			'ajustes'=>flujo_ajustes(true),
			'pendientes'=>$this->pendientes(),
			'hoy_bytes'=>0,
			'ultima_consolidacion'=>null,
			'nocturna'=>null
		);
		if ($e['carpeta_existe']) {
			$hoy=$carpeta.'/eventos_'.date('Ymd').'.jsonl';
			$e['hoy_bytes']=is_file($hoy) ? (int)filesize($hoy) : 0;
			$estado=$this->leer_estado();
			$e['ultima_consolidacion']=$estado['ultima'];
			//Resultado de la última consolidación nocturna (lo escribe cli/flujos_nocturno.php)
			if (is_file($carpeta.'/nocturna.json')) {
				$n=json_decode((string)@file_get_contents($carpeta.'/nocturna.json'), true);
				$e['nocturna']=is_array($n) ? $n : null;
			}
		}
		return $e;
	}

	public function guardar_ajustes($entrada)
	{
		$carpeta=$this->preparar_carpeta();
		$a=flujo_ajustes(true);
		$a['captura']=!empty($entrada['captura']);
		$a['interfaz']=!empty($entrada['interfaz']);
		$a['capturas_pantalla']=!empty($entrada['capturas_pantalla']);
		$a['muestreo']=max(1, min(100, (int)(isset($entrada['muestreo']) ? $entrada['muestreo'] : 100)));
		$a['max_mb_dia']=max(1, min(500, (int)(isset($entrada['max_mb_dia']) ? $entrada['max_mb_dia'] : 20)));
		$a['nocturna']=!empty($entrada['nocturna']);
		$a['dias_conservar']=max(1, min(365, (int)(isset($entrada['dias_conservar']) ? $entrada['dias_conservar'] : 30)));
		$excluir=array();
		foreach (preg_split('/[^0-9]+/', isset($entrada['excluir_usuarios']) ? (string)$entrada['excluir_usuarios'] : '') as $id) {
			if ((int)$id>0) {
				$excluir[]=(int)$id;
			}
		}
		$a['excluir_usuarios']=array_values(array_unique($excluir));

		//Escritura atómica: las peticiones que leen los ajustes nunca ven un archivo a medias
		$temporal=$carpeta.'/ajustes.json.'.uniqid().'.tmp';
		if (@file_put_contents($temporal, json_encode($a, JSON_PRETTY_PRINT))===false || !@rename($temporal, $carpeta.'/ajustes.json')) {
			@unlink($temporal);
			throw new Exception('No se pudieron guardar los ajustes en '.$carpeta.'.');
		}
		return flujo_ajustes(true);
	}

	private function leer_estado()
	{
		$estado=array('archivo'=>'', 'offset'=>0, 'ultima'=>null, 'eventos'=>0);
		$ruta=$this->carpeta().'/estado.json';
		if (is_file($ruta)) {
			$e=json_decode((string)@file_get_contents($ruta), true);
			if (is_array($e)) {
				$estado=array_merge($estado, array_intersect_key($e, $estado));
			}
		}
		return $estado;
	}

	private function guardar_estado($estado)
	{
		$carpeta=$this->carpeta();
		$temporal=$carpeta.'/estado.json.'.uniqid().'.tmp';
		if (@file_put_contents($temporal, json_encode($estado))===false || !@rename($temporal, $carpeta.'/estado.json')) {
			@unlink($temporal);
			throw new Exception('No se pudo guardar el avance en '.$carpeta.'.');
		}
	}

	//Archivos de eventos que faltan por consolidar
	public function pendientes()
	{
		$carpeta=$this->carpeta();
		$p=array('archivos'=>0, 'bytes'=>0);
		if ($carpeta=='' || !is_dir($carpeta)) {
			return $p;
		}
		$estado=$this->leer_estado();
		foreach (array_merge((array)glob($carpeta.'/eventos_*.jsonl'), (array)glob($carpeta.'/proceso_*.jsonl')) as $ruta) {
			$p['archivos']++;
			$p['bytes']+=(int)@filesize($ruta);
			if (basename($ruta)==$estado['archivo']) {
				$p['bytes']-=min((int)$estado['offset'], (int)@filesize($ruta));
			}
		}
		return $p;
	}

	//Siguiente archivo a consolidar. Se le cambia el nombre para que la captura empiece uno nuevo y no se
	//escriba en el mismo archivo mientras se lee. $leidos: archivos ya leídos en este tramo (se borran al final).
	private function tomar_siguiente($leidos)
	{
		$carpeta=$this->carpeta();
		//Uno que quedó a medias por un error anterior
		$abandonados=(array)glob($carpeta.'/proceso_*.jsonl');
		sort($abandonados);
		foreach ($abandonados as $ruta) {
			if (!in_array(basename($ruta), $leidos)) {
				return basename($ruta);
			}
		}
		$archivos=(array)glob($carpeta.'/eventos_*.jsonl');
		sort($archivos);
		foreach ($archivos as $ruta) {
			$nuevo='proceso_'.substr(basename($ruta), 8, 8).'_'.uniqid().'.jsonl';
			if (@rename($ruta, $carpeta.'/'.$nuevo)) {
				return $nuevo;
			}
		}
		return '';
	}

	//Borra los eventos sin consolidar: todos (botón del módulo) o, con $dias, solo los capturados hace más de $dias
	//días (limpieza nocturna). Nunca toca otros archivos: solo eventos_*.jsonl y proceso_*.jsonl de la carpeta de datos.
	//Devuelve array('borrados'=>n, 'fallidos'=>array(archivos que no se pudieron borrar)).
	public function descartar_pendientes($dias=0)
	{
		//Exige la carpeta configurada: sin ella las rutas quedarían en la raíz del disco
		$carpeta=$this->preparar_carpeta();
		$candado=@fopen($carpeta.'/consolidar.lock', 'c');
		if (!$candado || !flock($candado, LOCK_EX | LOCK_NB)) {
			throw new Exception('Se están consolidando los eventos; intente en unos segundos.');
		}
		try {
			$limite=$dias>0 ? date('Ymd', strtotime('-'.(int)$dias.' days')) : '';
			$estado=$this->leer_estado();
			$r=array('borrados'=>0, 'fallidos'=>array());
			foreach (array_merge((array)glob($carpeta.'/eventos_*.jsonl'), (array)glob($carpeta.'/proceso_*.jsonl')) as $ruta) {
				$nombre=basename($ruta);
				//eventos_AAAAMMDD.jsonl y proceso_AAAAMMDD_xxx.jsonl: la fecha es la del día en que se capturó
				$fecha=substr($nombre, 8, 8);
				if ($limite!='' && (!preg_match('/^\d{8}$/', $fecha) || strcmp($fecha, $limite)>=0)) {
					continue;
				}
				if (!@unlink($ruta) && is_file($ruta)) {
					$r['fallidos'][]=$nombre;
					continue;
				}
				$r['borrados']++;
				if ($nombre==$estado['archivo']) {
					$estado['archivo']='';
					$estado['offset']=0;
				}
			}
			if ($limite=='' && !$r['fallidos']) {
				$estado['archivo']='';
				$estado['offset']=0;
			}
			$this->guardar_estado($estado);
			return $r;
		} finally {
			flock($candado, LOCK_UN);
			fclose($candado);
		}
	}

	// ---------------------------------------------------------------- historial de consolidaciones

	//Anota en dev_flujo_consolidacion lo que hizo una corrida (o uno de sus tramos): los números se suman a la fila de
	//la corrida; el resultado y el fin se actualizan, y un error nunca se borra. Si la base no responde o falta la
	//tabla, se guarda en un archivo y se pasa a la tabla la siguiente vez. Nunca lanza error: el historial no debe
	//impedir la consolidación.
	public function registrar_corrida($datos)
	{
		$c=$this->corrida_completa($datos);
		try {
			if ($this->insertar_corrida($c)) {
				$this->pasar_corridas_sin_base();
				return;
			}
		} catch (Throwable $e) {
		}
		flujo_corrida_sin_base($c);
	}

	//Una corrida con todos sus campos (las que se anotan en archivo pueden traer solo algunos)
	private function corrida_completa($datos)
	{
		$ahora=flujo_ahora()->format('Y-m-d H:i:s');
		return array_merge(array('corrida'=>'', 'origen'=>'', 'idusuario'=>0, 'inicio'=>$ahora, 'fin'=>$ahora, 'tramos'=>0, 'eventos'=>0,
			'flujos'=>0, 'novedades'=>0, 'archivos_consolidados'=>0, 'archivos_descartados'=>0, 'archivos_no_borrados'=>0,
			'completo'=>false, 'resultado'=>'ok', 'mensaje'=>''), $datos);
	}

	private function insertar_corrida($c)
	{
		global $conexion;
		if (!in_array('dev_flujo_consolidacion', $this->tablas_dev())) {
			return false;
		}
		$c=$this->corrida_completa($c);
		$stmt=$conexion->prepare("INSERT INTO dev_flujo_consolidacion (corrida, origen, idusuario, inicio, fin, tramos, eventos, flujos,
				novedades, archivos_consolidados, archivos_descartados, archivos_no_borrados, completo, resultado, mensaje)
			VALUES (?, ?, NULLIF(?, 0), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
			ON DUPLICATE KEY UPDATE fin=VALUES(fin), tramos=tramos+VALUES(tramos), eventos=eventos+VALUES(eventos),
				flujos=flujos+VALUES(flujos), novedades=novedades+VALUES(novedades),
				archivos_consolidados=archivos_consolidados+VALUES(archivos_consolidados),
				archivos_descartados=archivos_descartados+VALUES(archivos_descartados),
				archivos_no_borrados=archivos_no_borrados+VALUES(archivos_no_borrados), completo=VALUES(completo),
				resultado=IF(resultado='error', 'error', VALUES(resultado)),
				mensaje=LEFT(CONCAT_WS(' ', NULLIF(mensaje, ''), NULLIF(VALUES(mensaje), '')), 2000)");
		if (!$stmt) {
			return false;
		}
		$idusuario=(int)$c['idusuario'];
		$tramos=(int)$c['tramos'];
		$eventos=(int)$c['eventos'];
		$flujos=(int)$c['flujos'];
		$novedades=(int)$c['novedades'];
		$consolidados=(int)$c['archivos_consolidados'];
		$descartados=(int)$c['archivos_descartados'];
		$no_borrados=(int)$c['archivos_no_borrados'];
		$completo=$c['completo'] ? 1 : 0;
		$mensaje=mb_substr((string)$c['mensaje'], 0, 2000);
		$stmt->bind_param('ssissiiiiiiiiss', $c['corrida'], $c['origen'], $idusuario, $c['inicio'], $c['fin'], $tramos, $eventos, $flujos,
			$novedades, $consolidados, $descartados, $no_borrados, $completo, $c['resultado'], $mensaje);
		$ok=$stmt->execute();
		$stmt->close();
		return $ok;
	}

	//Pasa a la tabla las corridas que se anotaron en archivo porque la base no respondió
	private function pasar_corridas_sin_base()
	{
		$archivo=$this->carpeta().'/consolidaciones_sin_base.jsonl';
		if (!is_file($archivo)) {
			return;
		}
		//Se le cambia el nombre antes de leerlo: lo que se anote mientras tanto va a un archivo nuevo
		$leyendo=$archivo.'.'.uniqid().'.tmp';
		if (!@rename($archivo, $leyendo)) {
			return;
		}
		foreach ((array)@file($leyendo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linea) {
			$c=json_decode($linea, true);
			if (!is_array($c) || empty($c['corrida'])) {
				continue;
			}
			try {
				$ok=$this->insertar_corrida($c);
			} catch (Throwable $e) {
				$ok=false;
			}
			if (!$ok) {
				flujo_corrida_sin_base($c);
			}
		}
		@unlink($leyendo);
	}

	//Últimas consolidaciones, las más recientes primero, incluidas las que todavía no se pasan a la tabla
	public function consolidaciones()
	{
		$lista=array();
		if (in_array('dev_flujo_consolidacion', $this->tablas_dev())) {
			$rspta=ejecutarConsulta("SELECT c.corrida, c.origen, c.idusuario, u.login, c.inicio, c.fin, c.tramos, c.eventos, c.flujos, c.novedades,
					c.archivos_consolidados, c.archivos_descartados, c.archivos_no_borrados, c.completo, c.resultado, c.mensaje
				FROM dev_flujo_consolidacion c LEFT JOIN usuario u ON u.idusuario=c.idusuario
				ORDER BY c.inicio DESC, c.idconsolidacion DESC LIMIT ".self::MAX_CONSOLIDACIONES);
			while ($rspta && $reg = $rspta->fetch_assoc()) {
				$reg['sin_base']=false;
				$lista[]=$reg;
			}
		}
		$archivo=$this->carpeta().'/consolidaciones_sin_base.jsonl';
		if ($this->carpeta()!='' && is_file($archivo)) {
			foreach ((array)@file($archivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linea) {
				$c=json_decode($linea, true);
				if (is_array($c)) {
					$c['login']=null;
					$c['sin_base']=true;
					$lista[]=$c;
				}
			}
			usort($lista, function ($a, $b) {
				return strcmp((string)$b['inicio'], (string)$a['inicio']);
			});
		}
		return $lista;
	}

	// ---------------------------------------------------------------- consolidación

	//Consolida un tramo de eventos (máximo SEGUNDOS_POR_TRAMO). El navegador lo llama hasta que no queden pendientes.
	//$corrida: id de la consolidación a la que pertenece el tramo (todos sus tramos suman en la misma fila del
	//historial); $origen: boton, al_abrir o nocturna. Si el tramo falla, quien llama anota el error (registrar_corrida).
	public function procesar($corrida='', $origen='', $idusuario=0)
	{
		$carpeta=$this->preparar_carpeta();
		if (!$this->tablas_existen()) {
			throw new Exception('Faltan las tablas del módulo: ejecute sql/2026_10_30_flujos.sql.');
		}

		//Un solo proceso a la vez (dos developers o dos pestañas)
		$candado=@fopen($carpeta.'/consolidar.lock', 'c');
		if (!$candado || !flock($candado, LOCK_EX | LOCK_NB)) {
			return array('ocupado'=>true, 'eventos'=>0, 'flujos'=>0, 'novedades'=>0, 'pendientes'=>$this->pendientes());
		}

		try {
			$inicio=microtime(true);
			$estado=$this->leer_estado();
			$archivo=$estado['archivo'];
			$offset=(int)$estado['offset'];
			if ($archivo!='' && !is_file($carpeta.'/'.$archivo)) {
				$archivo='';
				$offset=0;
			}

			$eventos=array();
			$lineas=0;
			$terminados=array();
			while (true) {
				if ($archivo=='') {
					$archivo=$this->tomar_siguiente($terminados);
					$offset=0;
					if ($archivo=='') {
						break;
					}
				}
				$f=@fopen($carpeta.'/'.$archivo, 'rb');
				if (!$f) {
					$terminados[]=$archivo;
					$archivo='';
					continue;
				}
				fseek($f, $offset);
				$fin=false;
				$corte=false;
				while (true) {
					if ($lineas>=self::LINEAS_POR_TRAMO || microtime(true)-$inicio>=self::SEGUNDOS_POR_TRAMO) {
						$corte=true;
						break;
					}
					$linea=fgets($f);
					if ($linea===false) {
						$fin=true;
						break;
					}
					$offset+=strlen($linea);
					$lineas++;
					$e=json_decode($linea, true);
					if (is_array($e) && isset($e['k'])) {
						$eventos[]=$e;
					}
				}
				fclose($f);
				if ($fin) {
					$terminados[]=$archivo;
					$archivo='';
					$offset=0;
				}
				if ($corte) {
					break;
				}
			}

			$resultado=$this->consolidar($eventos);

			//El avance se guarda después de escribir en la base: si algo falla, el tramo se vuelve a leer
			$estado['archivo']=$archivo;
			$estado['offset']=$offset;
			$estado['eventos']=(int)$estado['eventos']+count($eventos);
			if ($eventos) {
				$estado['ultima']=flujo_ahora()->format('Y-m-d H:i:s');
			}
			$this->guardar_estado($estado);
			$resultado['archivos_consolidados']=0;
			$no_borrados=array();
			foreach ($terminados as $t) {
				if (!@unlink($carpeta.'/'.$t) && is_file($carpeta.'/'.$t)) {
					$no_borrados[]=$t;
				} else {
					$resultado['archivos_consolidados']++;
				}
			}

			$resultado['ocupado']=false;
			//completo: se leyó todo lo que había (lo que llegue después espera a la siguiente consolidación)
			$resultado['completo']=$archivo=='';
			$resultado['eventos']=count($eventos);
			$resultado['archivos_no_borrados']=count($no_borrados);
			$resultado['pendientes']=$this->pendientes();
			if ($corrida!='') {
				$this->registrar_corrida(array(
					'corrida'=>$corrida,
					'origen'=>$origen,
					'idusuario'=>$idusuario,
					'tramos'=>1,
					'eventos'=>$resultado['eventos'],
					'flujos'=>$resultado['flujos'],
					'novedades'=>$resultado['novedades'],
					'archivos_consolidados'=>$resultado['archivos_consolidados'],
					'archivos_no_borrados'=>count($no_borrados),
					'completo'=>$resultado['completo'],
					'resultado'=>$no_borrados ? 'error' : ($resultado['completo'] ? 'ok' : 'parcial'),
					//Un archivo ya consolidado que no se borra se vuelve a leer en la siguiente consolidación: no duplica
					//flujos, pero sus usos se contarían dos veces
					'mensaje'=>$no_borrados ? 'Ya consolidados, pero no se pudieron borrar: '.implode(', ', $no_borrados).'.' : ''
				));
			}
			return $resultado;
		} finally {
			flock($candado, LOCK_UN);
			fclose($candado);
		}
	}

	//Aplica los eventos a los flujos y guarda solo los que cambiaron
	private function consolidar($eventos)
	{
		$resultado=array('flujos'=>0, 'novedades'=>0);
		if (!$eventos) {
			return $resultado;
		}
		$this->cambios_tramo=array();
		$this->nuevos_tramo=array();

		//Qué flujos toca cada evento
		$claves=array();
		foreach ($eventos as $e) {
			foreach ($this->claves_evento($e) as $clave) {
				$claves[$clave]=true;
			}
		}
		$flujos=$this->cargar(array_keys($claves));

		//Los paquetes del navegador de una misma visita se unen (llegan varios si el usuario cambia de pestaña)
		$visitas=array();
		foreach ($eventos as $e) {
			$k=(string)$e['k'];
			if ($k=='c') {
				$pg=isset($e['pg']) ? (string)$e['pg'] : '';
				$id=$pg.'|'.(isset($e['vi']) && $e['vi']!='' ? $e['vi'] : uniqid());
				if (!isset($visitas[$id])) {
					$visitas[$id]=array('pg'=>$pg, 't'=>(int)$e['t'], 'ev'=>array());
				}
				$visitas[$id]['ev']=array_merge($visitas[$id]['ev'], isset($e['ev']) && is_array($e['ev']) ? $e['ev'] : array());
				continue;
			}
			$clave=$this->clave_flujo($k, $e);
			if ($clave=='') {
				continue;
			}
			$this->asegurar($flujos, $clave, (int)$e['t']);
			if ($k=='v') {
				$this->aplicar_vista($flujos, $clave, $e);
			} else {
				$this->aplicar_peticion($flujos[$clave], $clave, $e);
			}
		}
		foreach ($visitas as $v) {
			if ($v['pg']=='') {
				continue;
			}
			$clave='vista:'.$v['pg'];
			$this->asegurar($flujos, $clave, $v['t']);
			$this->aplicar_interfaz($flujos[$clave], $clave, $v['ev'], $v['t']);
		}

		//Análisis del código de lo nuevo, máximo 3 segundos por tramo; lo que falte se analiza en el siguiente
		$limite=microtime(true)+3;
		foreach ($flujos as $clave => $f) {
			if (!isset($this->cambios_tramo[$clave])) {
				continue;
			}
			$this->analizar_flujo($flujos[$clave], false, $limite);
		}

		foreach ($flujos as $clave => $f) {
			if (!isset($this->cambios_tramo[$clave])) {
				continue;
			}
			$novedades=count($this->cambios_tramo[$clave]['textos']);
			$this->guardar($flujos[$clave], $novedades>0 ? 1 : 0);
			$resultado['flujos']++;
			$resultado['novedades']+=$novedades;
		}
		return $resultado;
	}

	private function clave_flujo($k, $e)
	{
		if ($k=='v' || $k=='p') {
			return 'vista:'.(string)$e['f'];
		}
		if ($k=='a') {
			return 'vista:'.(isset($e['pg']) && $e['pg']!='' ? (string)$e['pg'] : '(sin vista)');
		}
		return '';
	}

	private function claves_evento($e)
	{
		$k=isset($e['k']) ? (string)$e['k'] : '';
		if ($k=='c') {
			return isset($e['pg']) && $e['pg']!='' ? array('vista:'.$e['pg']) : array();
		}
		$claves=array();
		$clave=$this->clave_flujo($k, $e);
		if ($clave!='') {
			$claves[]=$clave;
		}
		//La vista de origen también cambia: se anota la salida hacia esta vista
		if ($k=='v' && !empty($e['ref']) && preg_match('/\.php$/', $e['ref']) && $e['ref']!=$e['f']) {
			$claves[]='vista:'.$e['ref'];
		}
		return $claves;
	}

	private function cargar($claves)
	{
		global $conexion;
		$flujos=array();
		if (!$claves) {
			return $flujos;
		}
		$lista=array();
		foreach ($claves as $clave) {
			$lista[]="'".$conexion->real_escape_string($clave)."'";
		}
		$rspta=ejecutarConsulta("SELECT clave, datos FROM dev_flujo WHERE clave IN (".implode(',', $lista).")");
		if (!$rspta) {
			throw new Exception('No se pudieron leer los flujos: '.$conexion->error);
		}
		while ($reg = $rspta->fetch_assoc()) {
			$datos=json_decode($reg['datos'], true);
			if (is_array($datos)) {
				$flujos[$reg['clave']]=array_merge($this->flujo_vacio($reg['clave']), $datos);
			}
		}
		return $flujos;
	}

	private function flujo_vacio($clave)
	{
		return array(
			'esquema'=>self::ESQUEMA,
			'clave'=>$clave,
			'vista'=>substr($clave, 6),
			'tipo'=>'peticion',
			'estadistica'=>array('visitas'=>0, 'peticiones'=>0, 'errores'=>0, 'ms_vista'=>0, 'primera_vez'=>0, 'ultima_vez'=>0),
			'usuarios'=>array(),
			'categorias'=>array(),
			'codigo'=>array('vista'=>array(), 'scripts'=>array(), 'analizado'=>0),
			'acciones'=>array(),
			'modales'=>array(),
			'clics'=>array(),
			'entradas'=>array(),
			'salidas'=>array(),
			'tablas'=>array(),
			'secuencias'=>array(),
			'ultimo_error'=>null,
			'cambios'=>array()
		);
	}

	//Crea el flujo si no existe. En un flujo nuevo se anota un solo cambio ("detectado"), no cada detalle.
	private function asegurar(&$flujos, $clave, $t)
	{
		if (isset($flujos[$clave])) {
			return;
		}
		$flujos[$clave]=$this->flujo_vacio($clave);
		$flujos[$clave]['estadistica']['primera_vez']=$t;
		$this->nuevos_tramo[$clave]=true;
		$this->novedad($flujos[$clave], $clave, 'Flujo detectado', $t, true);
	}

	//Anota algo nuevo en el historial del flujo
	private function novedad(&$f, $clave, $texto, $t, $forzar=false)
	{
		if (!isset($this->cambios_tramo[$clave])) {
			$this->cambios_tramo[$clave]=array('textos'=>array());
		}
		if (!$forzar && isset($this->nuevos_tramo[$clave])) {
			return;
		}
		$this->cambios_tramo[$clave]['textos'][]=$texto;
		array_unshift($f['cambios'], array('t'=>$t, 'texto'=>$texto));
		if (count($f['cambios'])>self::MAX_CAMBIOS) {
			$f['cambios']=array_slice($f['cambios'], 0, self::MAX_CAMBIOS);
		}
	}

	//Marca el flujo como modificado aunque no haya novedades (contadores)
	private function tocar($clave)
	{
		if (!isset($this->cambios_tramo[$clave])) {
			$this->cambios_tramo[$clave]=array('textos'=>array());
		}
	}

	private function contar(&$mapa, $llave, $n=1)
	{
		$mapa[$llave]=isset($mapa[$llave]) ? $mapa[$llave]+$n : $n;
	}

	private function uso(&$f, $clave, $e)
	{
		$t=(int)$e['t'];
		$this->tocar($clave);
		if (!$f['estadistica']['primera_vez'] || $t<$f['estadistica']['primera_vez']) {
			$f['estadistica']['primera_vez']=$t;
		}
		$f['estadistica']['ultima_vez']=max((int)$f['estadistica']['ultima_vez'], $t);

		$u=isset($e['u']) ? (int)$e['u'] : 0;
		if ($u>0) {
			$llave='u'.$u;
			if (!isset($f['usuarios'][$llave])) {
				$f['usuarios'][$llave]=array('usos'=>0, 'ultima_vez'=>0);
			}
			$f['usuarios'][$llave]['usos']++;
			$f['usuarios'][$llave]['ultima_vez']=max($f['usuarios'][$llave]['ultima_vez'], $t);
		}
		$categoria=isset($e['cat']) && $e['cat']!='' ? (string)$e['cat'] : 'sin_categoria';
		if (!isset($f['categorias'][$categoria]) && $u>0) {
			$this->novedad($f, $clave, 'Primer uso por la categoría '.$categoria, $t);
		}
		if ($u>0) {
			$this->contar($f['categorias'], $categoria);
		}
	}

	//Suma tablas y operaciones; devuelve las combinaciones tabla+operación que no existían
	private function sumar_tablas(&$destino, $sql)
	{
		$nuevas=array();
		if (!is_array($sql)) {
			return $nuevas;
		}
		foreach ($sql as $tabla => $ops) {
			if (!is_array($ops)) {
				continue;
			}
			foreach ($ops as $op => $n) {
				if (!isset($destino[$tabla][$op])) {
					$nuevas[]=$tabla.' ('.$op.')';
				}
				$destino[$tabla][$op]=(isset($destino[$tabla][$op]) ? $destino[$tabla][$op] : 0)+(int)$n;
			}
		}
		return $nuevas;
	}

	private function aplicar_vista(&$flujos, $clave, $e)
	{
		$f=&$flujos[$clave];
		$t=(int)$e['t'];
		$f['tipo']='vista';
		$this->uso($f, $clave, $e);
		$f['estadistica']['visitas']++;
		$f['estadistica']['ms_vista']+=(int)$e['ms'];

		foreach (isset($e['inc']) && is_array($e['inc']) ? $e['inc'] : array() as $archivo) {
			if (!in_array($archivo, $f['codigo']['vista'])) {
				$f['codigo']['vista'][]=$archivo;
				$this->novedad($f, $clave, 'La vista ejecuta un archivo nuevo: '.$archivo, $t);
			}
		}
		foreach ($this->sumar_tablas($f['tablas'], isset($e['sql']) ? $e['sql'] : null) as $nueva) {
			$this->novedad($f, $clave, 'Al abrir la vista usa una tabla nueva: '.$nueva, $t);
		}
		if (!empty($e['fe'])) {
			$f['estadistica']['errores']++;
			$f['ultimo_error']=array('t'=>$t, 'donde'=>'vista', 'texto'=>(string)$e['fe']);
		}

		$ref=isset($e['ref']) ? (string)$e['ref'] : '';
		if ($ref!='' && $ref!=$e['f']) {
			if (!isset($f['entradas'][$ref])) {
				$this->novedad($f, $clave, 'Nueva forma de llegar: desde '.$ref, $t);
			}
			$this->contar($f['entradas'], $ref);
			if (preg_match('/\.php$/', $ref)) {
				$origen='vista:'.$ref;
				$this->asegurar($flujos, $origen, $t);
				$o=&$flujos[$origen];
				if (!isset($o['salidas'][$e['f']])) {
					$this->novedad($o, $origen, 'Nueva salida: hacia '.$e['f'], $t);
				}
				$this->contar($o['salidas'], $e['f']);
				$this->tocar($origen);
				unset($o);
			}
		}
		unset($f);
	}

	private function nueva_accion(&$f, $clave, $llave, $archivo, $op, $t)
	{
		if (!isset($f['acciones'][$llave])) {
			$f['acciones'][$llave]=array('archivo'=>$archivo, 'op'=>$op, 'usos'=>0, 'errores'=>0, 'errores_http'=>0,
				'ms_total'=>0, 'ms_max'=>0, 'consultas'=>0, 'primera_vez'=>$t, 'ultima_vez'=>$t, 'tablas'=>array(),
				'incluidos'=>array(), 'disparadores'=>array(), 'ultimo_error'=>null, 'codigo'=>null);
			$this->novedad($f, $clave, 'Acción nueva: '.$llave, $t);
		}
	}

	private function aplicar_peticion(&$f, $clave, $e)
	{
		$t=(int)$e['t'];
		$this->uso($f, $clave, $e);
		$f['estadistica']['peticiones']++;

		$archivo=(string)$e['f'];
		$op=isset($e['op']) ? (string)$e['op'] : '';
		$llave=$archivo.($op!='' ? '?op='.$op : '');
		$this->nueva_accion($f, $clave, $llave, $archivo, $op, $t);
		$a=&$f['acciones'][$llave];
		$a['usos']++;
		$a['ultima_vez']=max($a['ultima_vez'], $t);
		$ms=isset($e['ms']) ? (int)$e['ms'] : 0;
		$a['ms_total']+=$ms;
		$a['ms_max']=max($a['ms_max'], $ms);
		$a['consultas']+=isset($e['nq']) ? (int)$e['nq'] : 0;
		if (!empty($e['ne'])) {
			$a['errores']++;
			$a['ultimo_error']=array('t'=>$t, 'texto'=>(int)$e['ne'].' consulta(s) con error en la base de datos');
		}
		if (isset($e['h']) && (int)$e['h']>=400) {
			$a['errores_http']++;
		}
		if (!empty($e['fe'])) {
			$a['errores']++;
			$a['ultimo_error']=array('t'=>$t, 'texto'=>(string)$e['fe']);
			$f['estadistica']['errores']++;
			$f['ultimo_error']=array('t'=>$t, 'donde'=>$llave, 'texto'=>(string)$e['fe']);
		}
		foreach (isset($e['inc']) && is_array($e['inc']) ? $e['inc'] : array() as $inc) {
			if (!in_array($inc, $a['incluidos'])) {
				$a['incluidos'][]=$inc;
				if ($a['usos']>1) {
					$this->novedad($f, $clave, $llave.' ejecuta un archivo nuevo: '.$inc, $t);
				}
			}
		}
		$nuevas=$this->sumar_tablas($a['tablas'], isset($e['sql']) ? $e['sql'] : null);
		$this->sumar_tablas($f['tablas'], isset($e['sql']) ? $e['sql'] : null);
		if ($a['usos']>1) {
			foreach ($nuevas as $nueva) {
				$this->novedad($f, $clave, $llave.' usa una tabla nueva: '.$nueva, $t);
			}
		}
		unset($a);
	}

	//Botones, ventanas y orden de los pasos de una visita a la vista
	private function aplicar_interfaz(&$f, $clave, $eventos, $t)
	{
		$this->tocar($clave);
		usort($eventos, function ($x, $y) { return (int)$x[0]-(int)$y[0]; });
		$pasos=array();
		$ultimo_clic=null;
		foreach ($eventos as $ev) {
			if (!is_array($ev) || count($ev)<3) {
				continue;
			}
			$ms=(int)$ev[0];
			$tipo=(string)$ev[1];
			$texto=(string)$ev[2];
			if ($tipo=='k') {
				if (isset($f['clics'][$texto]) || count($f['clics'])<self::MAX_CLICS) {
					$this->contar($f['clics'], $texto);
				}
				$ultimo_clic=array($ms, $texto);
				$paso='clic: '.$texto;
			} elseif ($tipo=='m') {
				if (!isset($f['modales'][$texto])) {
					$f['modales'][$texto]=array('titulo'=>isset($ev[3]) ? (string)$ev[3] : '', 'usos'=>0, 'primera_vez'=>$t, 'ultima_vez'=>$t);
					$this->novedad($f, $clave, 'Ventana nueva: '.$texto.(isset($ev[3]) && $ev[3]!='' ? ' ('.$ev[3].')' : ''), $t);
				}
				$f['modales'][$texto]['usos']++;
				$f['modales'][$texto]['ultima_vez']=$t;
				if (isset($ev[3]) && $ev[3]!='') {
					$f['modales'][$texto]['titulo']=(string)$ev[3];
				}
				$paso='ventana: '.$texto;
			} elseif ($tipo=='x') {
				$archivo=strtok($texto, '?');
				$op=preg_match('/[?&]op=([\w\-]+)/', $texto, $m) ? $m[1] : '';
				$this->nueva_accion($f, $clave, $texto, $archivo, $op, $t);
				if ($ultimo_clic && $ms-$ultimo_clic[0]<=self::MS_DISPARADOR) {
					$this->contar($f['acciones'][$texto]['disparadores'], $ultimo_clic[1]);
				} else {
					$this->contar($f['acciones'][$texto]['disparadores'], '(automática al cargar o por temporizador)');
				}
				$paso='ajax: '.$texto;
			} else {
				continue;
			}
			if (!$pasos || end($pasos)!=$paso) {
				$pasos[]=$paso;
			}
		}
		if (count($pasos)>=2) {
			$this->sumar_secuencia($f, array_slice($pasos, 0, self::MAX_PASOS), $t);
		}
	}

	//Recorridos más frecuentes. Si la lista está llena, uno nuevo reemplaza al menos usado que solo se vio una vez.
	private function sumar_secuencia(&$f, $pasos, $t)
	{
		$firma=md5(implode("\n", $pasos));
		foreach ($f['secuencias'] as $i => $s) {
			if ($s['firma']==$firma) {
				$f['secuencias'][$i]['veces']++;
				$f['secuencias'][$i]['ultima_vez']=$t;
				return;
			}
		}
		$nueva=array('firma'=>$firma, 'pasos'=>$pasos, 'veces'=>1, 'primera_vez'=>$t, 'ultima_vez'=>$t);
		if (count($f['secuencias'])<self::MAX_SECUENCIAS) {
			$f['secuencias'][]=$nueva;
			return;
		}
		$menor=null;
		foreach ($f['secuencias'] as $i => $s) {
			if ($s['veces']==1 && ($menor===null || $s['ultima_vez']<$f['secuencias'][$menor]['ultima_vez'])) {
				$menor=$i;
			}
		}
		if ($menor!==null) {
			$f['secuencias'][$menor]=$nueva;
		}
	}

	private function resumen($f)
	{
		$lee=array();
		$escribe=array();
		foreach ($f['tablas'] as $tabla => $ops) {
			foreach ($ops as $op => $n) {
				if ($op=='SELECT') {
					$lee[]=$tabla;
				} else {
					$escribe[]=$tabla;
				}
			}
		}
		return array(
			'tipo'=>$f['tipo'],
			'visitas'=>(int)$f['estadistica']['visitas'],
			'peticiones'=>(int)$f['estadistica']['peticiones'],
			'errores'=>(int)$f['estadistica']['errores'],
			'acciones'=>array_keys($f['acciones']),
			'modales'=>count($f['modales']),
			'tablas'=>$f['tablas'],
			'lee'=>array_values(array_unique($lee)),
			'escribe'=>array_values(array_unique($escribe)),
			'usuarios'=>count($f['usuarios']),
			'categorias'=>array_keys($f['categorias']),
			'salidas'=>array_keys($f['salidas']),
			'ultimos_cambios'=>array_slice($f['cambios'], 0, 20)
		);
	}

	//Guarda el flujo en su único registro (clave única): si ya existe, se actualiza
	private function guardar($f, $sumar_version)
	{
		global $conexion;
		$datos=json_encode($f, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
		$resumen=json_encode($this->resumen($f), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($datos===false || $resumen===false) {
			throw new Exception('No se pudo convertir a JSON el flujo '.$f['clave'].'.');
		}
		$usos=$f['tipo']=='vista' ? (int)$f['estadistica']['visitas'] : (int)$f['estadistica']['peticiones'];
		$ultimo=(int)$f['estadistica']['ultima_vez'];
		$stmt=$conexion->prepare("INSERT INTO dev_flujo (clave, vista, usos, version, resumen, datos, fecha_creacion, fecha_actualizacion, fecha_ultimo_uso)
			VALUES (?, ?, ?, 1, ?, ?, NOW(), NOW(), IF(?>0, FROM_UNIXTIME(?), NULL))
			ON DUPLICATE KEY UPDATE usos=VALUES(usos), version=version+?, resumen=VALUES(resumen), datos=VALUES(datos),
				fecha_actualizacion=NOW(), fecha_ultimo_uso=VALUES(fecha_ultimo_uso)");
		if (!$stmt) {
			throw new Exception('No se pudo guardar el flujo: '.$conexion->error);
		}
		$stmt->bind_param('ssissiii', $f['clave'], $f['vista'], $usos, $resumen, $datos, $ultimo, $ultimo, $sumar_version);
		if (!$stmt->execute()) {
			$error=$stmt->error;
			$stmt->close();
			throw new Exception('No se pudo guardar el flujo '.$f['clave'].': '.$error);
		}
		$stmt->close();
	}

	// ---------------------------------------------------------------- análisis del código

	private function leer($relativo)
	{
		if (!isset($this->archivos[$relativo])) {
			$ruta=flujo_raiz().'/'.$relativo;
			$this->archivos[$relativo]=(preg_match('/^[\w\/.\-]+$/', $relativo) && strpos($relativo, '..')===false && is_file($ruta))
				? (string)@file_get_contents($ruta) : '';
		}
		return $this->archivos[$relativo];
	}

	private static function linea($texto, $posicion)
	{
		return substr_count($texto, "\n", 0, $posicion)+1;
	}

	//Clase => archivo de modelos/
	private function clases()
	{
		if ($this->clases===null) {
			$this->clases=array();
			foreach ((array)glob(flujo_raiz().'/modelos/*.php') as $ruta) {
				$rel='modelos/'.basename($ruta);
				if (preg_match_all('/^\s*class\s+(\w+)/im', $this->leer($rel), $m)) {
					foreach ($m[1] as $clase) {
						$this->clases[strtolower($clase)]=$rel;
					}
				}
			}
		}
		return $this->clases;
	}

	//Archivos donde puede estar el JavaScript que llama a una petición: scripts/*.js y las páginas de la raíz
	private function fuentes_cliente()
	{
		if ($this->fuentes_cliente===null) {
			$this->fuentes_cliente=array();
			foreach ((array)glob(flujo_raiz().'/scripts/*.js') as $ruta) {
				if (strpos(basename($ruta), 'flujos')!==0) {
					$this->fuentes_cliente[]='scripts/'.basename($ruta);
				}
			}
			foreach ((array)glob(flujo_raiz().'/*.php') as $ruta) {
				$this->fuentes_cliente[]=basename($ruta);
			}
		}
		return $this->fuentes_cliente;
	}

	//Qué código toca una acción: funciones JS que la llaman, el case del archivo AJAX y los métodos del modelo
	private function analizar_accion($archivo, $op)
	{
		$php=array();
		$js=array();
		$fuente=$this->leer($archivo);
		if ($fuente!='') {
			$variables=array();
			if (preg_match_all('/\$(\w+)\s*=\s*new\s+(\w+)\s*\(/', $fuente, $m, PREG_SET_ORDER)) {
				foreach ($m as $x) {
					$variables[$x[1]]=$x[2];
				}
			}
			$bloque='';
			if ($op!='' && preg_match('/case\s+[\'"]'.preg_quote($op, '/').'[\'"]\s*:/', $fuente, $c, PREG_OFFSET_CAPTURE)) {
				$inicio=$c[0][1];
				$resto=substr($fuente, $inicio+strlen($c[0][0]));
				$fin=preg_match('/\n\s*(case\s+[\'"]|default\s*:)/', $resto, $s, PREG_OFFSET_CAPTURE) ? $s[0][1] : strlen($resto);
				$bloque=substr($resto, 0, $fin);
				$php[]=array('archivo'=>$archivo, 'linea'=>self::linea($fuente, $inicio), 'funcion'=>"case '".$op."'");
			} elseif ($op=='') {
				$bloque=$fuente;
				$php[]=array('archivo'=>$archivo, 'linea'=>1, 'funcion'=>'');
			}
			$clases=$this->clases();
			$vistos=array();
			if ($bloque!='' && preg_match_all('/\$(\w+)\s*->\s*(\w+)\s*\(/', $bloque, $llamadas, PREG_SET_ORDER)) {
				foreach ($llamadas as $ll) {
					$clase=isset($variables[$ll[1]]) ? $variables[$ll[1]] : '';
					$rel=isset($clases[strtolower($clase)]) ? $clases[strtolower($clase)] : '';
					if ($rel=='' || isset($vistos[$clase.'::'.$ll[2]])) {
						continue;
					}
					$vistos[$clase.'::'.$ll[2]]=true;
					$modelo=$this->leer($rel);
					$linea=preg_match('/function\s+'.preg_quote($ll[2], '/').'\s*\(/i', $modelo, $p, PREG_OFFSET_CAPTURE) ? self::linea($modelo, $p[0][1]) : 0;
					$php[]=array('archivo'=>$rel, 'linea'=>$linea, 'funcion'=>$clase.'::'.$ll[2]);
				}
			}
		}

		$aguja=basename($archivo).($op!='' ? '?op='.$op : '');
		foreach ($this->fuentes_cliente() as $rel) {
			$texto=$this->leer($rel);
			$pos=0;
			while (count($js)<15 && ($pos=strpos($texto, $aguja, $pos))!==false) {
				$despues=substr($texto, $pos+strlen($aguja), 1);
				if ($op=='' || !preg_match('/\w/', $despues)) {
					$desde=max(0, $pos-30000);
					$funcion='';
					if (preg_match_all('/function\s+(\w+)\s*\(|(\w+)\s*[:=]\s*function\s*\(/', substr($texto, $desde, $pos-$desde), $f)) {
						$i=count($f[0])-1;
						$funcion=$f[1][$i]!='' ? $f[1][$i] : $f[2][$i];
					}
					$js[]=array('archivo'=>$rel, 'linea'=>self::linea($texto, $pos), 'funcion'=>$funcion);
				}
				$pos+=strlen($aguja);
			}
		}
		return array('js'=>$js, 'php'=>$php, 'analizado'=>time());
	}

	//Analiza lo que falta (o todo, si $todo) sin pasar de $limite (microtime)
	private function analizar_flujo(&$f, $todo, $limite)
	{
		if ($f['tipo']=='vista' && ($todo || !$f['codigo']['analizado'])) {
			$scripts=array();
			if (preg_match_all('/src=["\']((?:scripts|js)\/[\w.\-\/]+\.js)/i', $this->leer($f['vista']), $m)) {
				$scripts=array_values(array_unique($m[1]));
			}
			$f['codigo']['scripts']=$scripts;
			$f['codigo']['analizado']=time();
		}
		foreach ($f['acciones'] as $llave => $a) {
			if (microtime(true)>$limite) {
				break;
			}
			if ($todo || empty($a['codigo'])) {
				$f['acciones'][$llave]['codigo']=$this->analizar_accion($a['archivo'], $a['op']);
			}
		}
	}

	// ---------------------------------------------------------------- consultas del módulo

	public function listar()
	{
		$rspta=ejecutarConsulta("SELECT idflujo, clave, vista, nombre, usos, version, resumen, fecha_actualizacion, fecha_ultimo_uso
			FROM dev_flujo ORDER BY usos DESC, clave");
		$flujos=array();
		$frecuencia=array();
		$vistas=0;
		while ($rspta && $reg = $rspta->fetch_assoc()) {
			$reg['resumen']=json_decode($reg['resumen'], true);
			if (!is_array($reg['resumen'])) {
				$reg['resumen']=array();
			}
			$flujos[]=$reg;
			if (isset($reg['resumen']['tipo']) && $reg['resumen']['tipo']=='vista') {
				$vistas++;
				foreach (isset($reg['resumen']['acciones']) ? $reg['resumen']['acciones'] : array() as $accion) {
					$this->contar($frecuencia, $accion);
				}
			}
		}
		//Acciones que aparecen en la mayoría de las vistas (menú, notificaciones): se muestran aparte
		$comunes=array();
		foreach ($frecuencia as $accion => $n) {
			if ($vistas>=3 && $n>=max(3, ceil($vistas*0.5))) {
				$comunes[]=$accion;
			}
		}
		return array('flujos'=>$flujos, 'comunes'=>$comunes);
	}

	public function detalle($clave)
	{
		global $conexion;
		$c=$conexion->real_escape_string((string)$clave);
		$reg=ejecutarConsultaSimpleFila("SELECT idflujo, clave, vista, nombre, notas, usos, version, datos, fecha_creacion, fecha_actualizacion, fecha_ultimo_uso
			FROM dev_flujo WHERE clave='$c'");
		$capturas=array();
		$rspta=ejecutarConsulta("SELECT idcaptura, elemento, titulo, ancho, alto, bytes, fecha FROM dev_flujo_captura WHERE clave_flujo='$c' ORDER BY elemento");
		while ($rspta && $x = $rspta->fetch_assoc()) {
			$capturas[]=$x;
		}
		if (!$reg) {
			return $capturas ? array('clave'=>$clave, 'vista'=>substr($clave, 6), 'datos'=>$this->flujo_vacio($clave), 'capturas'=>$capturas, 'usuarios'=>array()) : null;
		}
		//Con los campos que falten en registros guardados por una versión anterior del módulo
		$datos=json_decode($reg['datos'], true);
		$reg['datos']=array_merge($this->flujo_vacio($reg['clave']), is_array($datos) ? $datos : array());
		$reg['capturas']=$capturas;

		//Nombres de los usuarios que lo usan
		$reg['usuarios']=array();
		$ids=array();
		foreach (array_keys(isset($reg['datos']['usuarios']) ? (array)$reg['datos']['usuarios'] : array()) as $llave) {
			$ids[]=(int)substr($llave, 1);
		}
		if ($ids) {
			$rspta=ejecutarConsulta("SELECT idusuario, CONCAT_WS(' ', nombre, apellido_p) AS nombre, login FROM usuario WHERE idusuario IN (".implode(',', $ids).")");
			while ($rspta && $u = $rspta->fetch_assoc()) {
				$reg['usuarios']['u'.$u['idusuario']]=trim($u['nombre']).' ('.$u['login'].')';
			}
		}
		return $reg;
	}

	public function guardar_info($clave, $nombre, $notas)
	{
		global $conexion;
		$nombre=mb_substr(trim((string)$nombre), 0, 150);
		$notas=mb_substr((string)$notas, 0, 20000);
		$clave=(string)$clave;
		$stmt=$conexion->prepare("UPDATE dev_flujo SET nombre=?, notas=? WHERE clave=?");
		if (!$stmt) {
			return false;
		}
		$stmt->bind_param('sss', $nombre, $notas, $clave);
		$ok=$stmt->execute();
		$cambiados=$stmt->affected_rows;
		$stmt->close();
		//Sin filas cambiadas puede ser que no hubo cambios o que el flujo aún no existe (solo tiene capturas)
		if ($ok && $cambiados==0) {
			$c=$conexion->real_escape_string($clave);
			return (bool)ejecutarConsultaSimpleFila("SELECT idflujo FROM dev_flujo WHERE clave='$c'");
		}
		return $ok;
	}

	//Vuelve a analizar el código de todas las acciones del flujo (después de cambiar el código)
	public function reanalizar($clave)
	{
		$flujos=$this->cargar(array((string)$clave));
		if (!isset($flujos[$clave])) {
			return false;
		}
		$this->analizar_flujo($flujos[$clave], true, microtime(true)+20);
		$this->cambios_tramo=array();
		$this->nuevos_tramo=array();
		$this->novedad($flujos[$clave], $clave, 'Código analizado de nuevo', time(), true);
		$this->guardar($flujos[$clave], 0);
		return true;
	}

	public function olvidar($clave)
	{
		global $conexion;
		$c=$conexion->real_escape_string((string)$clave);
		return ejecutarConsulta("DELETE FROM dev_flujo WHERE clave='$c'") && ejecutarConsulta("DELETE FROM dev_flujo_captura WHERE clave_flujo='$c'");
	}

	//Tabla => flujos que la leen y flujos que la modifican. Muestra cómo se conectan los procesos.
	public function mapa()
	{
		$rspta=ejecutarConsulta("SELECT clave, vista, nombre, resumen FROM dev_flujo");
		$tablas=array();
		while ($rspta && $reg = $rspta->fetch_assoc()) {
			$resumen=json_decode($reg['resumen'], true);
			$nombre=$reg['nombre'] ? $reg['nombre'] : $reg['vista'];
			foreach (isset($resumen['tablas']) && is_array($resumen['tablas']) ? $resumen['tablas'] : array() as $tabla => $ops) {
				if (!isset($tablas[$tabla])) {
					$tablas[$tabla]=array('tabla'=>$tabla, 'lee'=>array(), 'escribe'=>array());
				}
				foreach ($ops as $op => $n) {
					$lado=$op=='SELECT' ? 'lee' : 'escribe';
					if (!isset($tablas[$tabla][$lado][$reg['clave']])) {
						$tablas[$tabla][$lado][$reg['clave']]=array('clave'=>$reg['clave'], 'nombre'=>$nombre, 'ops'=>array());
					}
					$tablas[$tabla][$lado][$reg['clave']]['ops'][]=$op;
				}
			}
		}
		ksort($tablas);
		$lista=array();
		foreach ($tablas as $t) {
			$t['lee']=array_values($t['lee']);
			$t['escribe']=array_values($t['escribe']);
			$lista[]=$t;
		}
		return $lista;
	}

	//Últimos cambios detectados en todos los flujos (del resumen: no lee los flujos completos)
	public function novedades()
	{
		$rspta=ejecutarConsulta("SELECT clave, vista, nombre, resumen FROM dev_flujo ORDER BY fecha_actualizacion DESC LIMIT 200");
		$lista=array();
		while ($rspta && $reg = $rspta->fetch_assoc()) {
			$resumen=json_decode($reg['resumen'], true);
			foreach (isset($resumen['ultimos_cambios']) && is_array($resumen['ultimos_cambios']) ? $resumen['ultimos_cambios'] : array() as $c) {
				$lista[]=array('t'=>(int)$c['t'], 'texto'=>$c['texto'], 'clave'=>$reg['clave'], 'nombre'=>$reg['nombre'] ? $reg['nombre'] : $reg['vista']);
			}
		}
		usort($lista, function ($a, $b) { return $b['t']-$a['t']; });
		return array_slice($lista, 0, 300);
	}

	//Todos los flujos completos, con el nombre y las notas del developer
	public function exportar()
	{
		$rspta=ejecutarConsulta("SELECT clave, nombre, notas, version, fecha_creacion, fecha_actualizacion, datos FROM dev_flujo ORDER BY clave");
		$lista=array();
		while ($rspta && $reg = $rspta->fetch_assoc()) {
			$reg['datos']=json_decode($reg['datos'], true);
			$lista[]=$reg;
		}
		return $lista;
	}

	// ---------------------------------------------------------------- capturas de pantalla

	public function guardar_captura($idusuario, $pagina, $elemento, $titulo, $imagen, $ancho, $alto)
	{
		global $conexion;
		if (!preg_match('/^[\w.\-]{1,80}$/', (string)$pagina)) {
			throw new Exception('Vista no válida.');
		}
		if (!preg_match('/^(vista|#[\w\-]{1,100})$/', (string)$elemento)) {
			throw new Exception('Elemento no válido.');
		}
		$imagen=(string)$imagen;
		if (strlen($imagen)>self::MAX_BYTES_CAPTURA) {
			throw new Exception('La captura pesa más de '.round(self::MAX_BYTES_CAPTURA/1048576, 1).' MB.');
		}
		if (!preg_match('/^data:image\/(jpeg|png);base64,/', $imagen, $m)) {
			throw new Exception('La captura no es una imagen JPEG o PNG en base64.');
		}
		//Modo estricto: rechaza cualquier carácter que no sea base64 (sin pasar una expresión regular por 2 MB)
		$binario=base64_decode(substr($imagen, strlen($m[0])), true);
		if ($binario===false || !@getimagesizefromstring($binario)) {
			throw new Exception('La captura no es una imagen válida.');
		}
		if (!$this->tablas_existen()) {
			throw new Exception('Faltan las tablas del módulo: ejecute sql/2026_10_30_flujos.sql.');
		}

		$clave='vista:'.$pagina;
		$huella=sha1($clave.'|'.$elemento);
		$titulo=mb_substr(trim((string)$titulo), 0, 150);
		$ancho=(int)$ancho;
		$alto=(int)$alto;
		$bytes=strlen($binario);
		$idusuario=(int)$idusuario;
		//Una captura por elemento: la nueva reemplaza a la anterior
		$stmt=$conexion->prepare("INSERT INTO dev_flujo_captura (huella, clave_flujo, elemento, titulo, imagen, ancho, alto, bytes, idusuario, fecha)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
			ON DUPLICATE KEY UPDATE titulo=VALUES(titulo), imagen=VALUES(imagen), ancho=VALUES(ancho), alto=VALUES(alto),
				bytes=VALUES(bytes), idusuario=VALUES(idusuario), fecha=NOW()");
		if (!$stmt) {
			throw new Exception('No se pudo guardar la captura: '.$conexion->error);
		}
		$stmt->bind_param('sssssiiii', $huella, $clave, $elemento, $titulo, $imagen, $ancho, $alto, $bytes, $idusuario);
		$ok=$stmt->execute();
		$error=$stmt->error;
		$stmt->close();
		if (!$ok) {
			throw new Exception('No se pudo guardar la captura: '.$error);
		}
		return true;
	}

	public function captura($idcaptura)
	{
		$idcaptura=(int)$idcaptura;
		return ejecutarConsultaSimpleFila("SELECT idcaptura, clave_flujo, elemento, titulo, imagen, ancho, alto, fecha FROM dev_flujo_captura WHERE idcaptura='$idcaptura'");
	}

	public function borrar_captura($idcaptura)
	{
		$idcaptura=(int)$idcaptura;
		return ejecutarConsulta("DELETE FROM dev_flujo_captura WHERE idcaptura='$idcaptura'");
	}
}

?>
