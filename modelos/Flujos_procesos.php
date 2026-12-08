<?php
//Pestaña "Procesos" del módulo "Flujos del sistema" (flujos.php, solo developers).
//
//Minería de procesos de SOLO LECTURA sobre las tablas del negocio. Reconstruye la línea de tiempo de cada pedido con
//las fechas que el sistema ya guarda (pedido registrado -> OP -> producción -> salida -> entregado). Resume:
//cuánto tarda cada etapa, cómo terminan los pedidos y por qué, qué caminos siguen, qué se corrige después y qué
//pedidos siguen abiertos. Es la línea base para optimizar el proceso sin tocarlo. El resumen se guarda como JSON en
//dev_proceso, y la pestaña solo lee ese JSON.
//
//Se calcula en la consolidación nocturna (cli/flujos_nocturno.php) o con el botón "Recalcular" de la pestaña. Hace
//unas pocas consultas de lectura, cada una recorre su tabla UNA vez agrupando por pedido. Nunca se hace una
//consulta por pedido: las tablas de seguimiento no tienen índice por idpedido.
//
//De dónde sale cada fecha:
//  pg_pedidos.fecha_activacion  se abre el pedido (modelos/Diseno.php guardar_pedido_temp)
//  pg_pedidos.fecha_pedido      se guarda el pedido
//  op.fecha_registro            se genera la OP (ligada por op_detalle_prod -> pg_detped.idpedido)
//  op_avance_prod.fecha_hora    avances de producción capturados por área
//  op_detalle_prod.fecha_empaque  empaque
//  salidas.fecha_salida         salida de almacén (ligada por salidas_entregas.idpedido)
//  estatus_pedido_fab           estado final que marca el sistema: entregado a tiempo / con retraso (con motivo),
//                               listo para entrega, cancelado, apartado (por color, ver Diseno::guardar_coment_ped)
//  historial_mov                correcciones del pedido (fechas de entrega, productos, descuentos, IVA...)
//  pg_pedidos.fecha_entrega     última fecha de entrega asignada (la anterior se pierde al reasignarla)
require_once __DIR__."/../config/Conexion.php";

Class Flujos_procesos
{
	const CLAVE_PEDIDOS='pedido_op_salida';
	//Pedidos registrados en los últimos N meses
	const MESES=24;
	const MESES_TABLA=18;
	const MAX_ABIERTOS=40;
	//Un pedido abierto con más días que esto en su etapa se cuenta aparte (probablemente quedó sin cerrar en el sistema)
	const DIAS_ANTIGUO=180;
	const MAX_VARIANTES=12;
	const MAX_MOTIVOS=15;
	const MAX_MOVIMIENTOS=15;
	//El botón no recalcula si el último cálculo tiene menos de esto
	const SEGUNDOS_ENTRE_CALCULOS=60;
	const CANDADO='pgmanage_dev_proceso';

	//Color con que el sistema marca el estado de un pedido en estatus_pedido_fab
	private static $grupos=array('0BF6BF'=>'a_tiempo', '7E0CA8'=>'retraso', '09A004'=>'listo', 'BF0E13'=>'cancelado', 'EE3676'=>'apartado');
	private static $tipos=array(0=>'Sin tipo', 1=>'Comercial', 2=>'Licitación', 3=>'Muestras', 4=>'Existencias');
	//Hitos de la línea de tiempo, en el orden en que deberían ocurrir
	private static $hitos=array('activacion'=>'Pedido abierto', 'registro'=>'Pedido guardado', 'op'=>'OP', 'fin_produccion'=>'Último avance de producción',
		'listo'=>'Listo para entrega', 'salida'=>'Salida', 'entregado'=>'Entregado', 'cancelado'=>'Cancelado');
	//grupo principal: etapas sucesivas del pedido. grupo detalle: dentro de "OP a primera salida"; el último avance de
	//producción muchas veces se captura después de la primera salida (entregas parciales o captura tardía)
	private static $etapas=array(
		array('clave'=>'captura', 'grupo'=>'principal', 'nombre'=>'Captura del pedido', 'desde'=>'activacion', 'hasta'=>'registro', 'con_op'=>null,
			'detalle'=>'Desde que se abre el pedido hasta que se guarda'),
		array('clave'=>'espera_op', 'grupo'=>'principal', 'nombre'=>'Espera de OP', 'desde'=>'registro', 'hasta'=>'op', 'con_op'=>true,
			'detalle'=>'Del pedido guardado a su primera orden de producción'),
		array('clave'=>'op_salida', 'grupo'=>'principal', 'nombre'=>'OP a primera salida', 'desde'=>'op', 'hasta'=>'salida', 'con_op'=>true,
			'detalle'=>'Producción y surtido: de la primera OP a la primera salida de almacén'),
		array('clave'=>'sin_op', 'grupo'=>'principal', 'nombre'=>'Surtido sin OP', 'desde'=>'registro', 'hasta'=>'salida', 'con_op'=>false,
			'detalle'=>'Pedidos sin OP (de existencia): del pedido guardado a la primera salida'),
		array('clave'=>'cierre', 'grupo'=>'principal', 'nombre'=>'Cierre', 'desde'=>'salida', 'hasta'=>'entregado', 'con_op'=>null,
			'detalle'=>'De la primera salida a que el pedido se marca como entregado'),
		array('clave'=>'produccion', 'grupo'=>'detalle', 'nombre'=>'Producción', 'desde'=>'op', 'hasta'=>'fin_produccion', 'con_op'=>true,
			'detalle'=>'De la primera OP al último avance o empaque capturado'),
		array('clave'=>'espera_salida', 'grupo'=>'detalle', 'nombre'=>'Espera de salida', 'desde'=>'fin_produccion', 'hasta'=>'salida', 'con_op'=>true,
			'detalle'=>'Del último avance de producción a la primera salida de almacén'),
	);

	private $tabla=null;

	public function tabla_existe()
	{
		global $conexion;
		if ($this->tabla===null) {
			$r=$conexion->query("SHOW TABLES LIKE 'dev\\_proceso'");
			$this->tabla=$r && $r->num_rows>0;
		}
		return $this->tabla;
	}

	//Lo que muestra la pestaña
	public function obtener()
	{
		global $conexion;
		if (!$this->tabla_existe()) {
			return array('tabla'=>false, 'procesos'=>array());
		}
		$procesos=array();
		$r=$conexion->query("SELECT p.clave, p.datos, p.calculado, p.intento, p.segundos, p.origen, u.login, p.resultado, p.mensaje
			FROM dev_proceso p LEFT JOIN usuario u ON u.idusuario=p.idusuario");
		while ($r && $f=$r->fetch_assoc()) {
			$f['datos']=json_decode($f['datos'], true);
			$procesos[$f['clave']]=$f;
		}
		return array('tabla'=>true, 'procesos'=>$procesos);
	}

	//Recalcula y guarda. $origen: nocturna o boton. Devuelve ok, ocupado (otro cálculo en curso), segundos y pedidos.
	public function calcular($origen, $idusuario=0)
	{
		global $conexion;
		if (!$this->tabla_existe()) {
			throw new Exception('Falta crear la tabla dev_proceso (sql/2026_12_07_flujos_procesos.sql).');
		}
		if ($origen!='nocturna') {
			$r=$conexion->query("SELECT TIMESTAMPDIFF(SECOND, intento, '".flujo_ahora()->format('Y-m-d H:i:s')."') FROM dev_proceso WHERE clave='".self::CLAVE_PEDIDOS."'");
			$f=$r ? $r->fetch_row() : null;
			if ($f && $f[0]!==null && (int)$f[0]>=0 && (int)$f[0]<self::SEGUNDOS_ENTRE_CALCULOS) {
				return array('ok'=>false, 'ocupado'=>false, 'message'=>'Se calculó hace menos de un minuto.');
			}
		}
		//Un solo cálculo a la vez (dos developers, o el botón mientras corre la nocturna). El candado es de todo el
		//servidor MySQL: lleva el nombre de la base para que QA y producción no se bloqueen entre sí si comparten servidor.
		$r=$conexion->query("SELECT GET_LOCK(CONCAT('".self::CANDADO."_', DATABASE()), 0)");
		$f=$r ? $r->fetch_row() : null;
		if (!$f || (int)$f[0]!==1) {
			return array('ok'=>false, 'ocupado'=>true, 'message'=>'Ya se está calculando.');
		}
		$inicio=microtime(true);
		try {
			$datos=$this->pedidos();
			$segundos=microtime(true)-$inicio;
			$datos['segundos']=round($segundos, 2);
			$this->guardar(self::CLAVE_PEDIDOS, $datos, $origen, $idusuario, $segundos, 'ok', '');
			return array('ok'=>true, 'ocupado'=>false, 'segundos'=>round($segundos, 2), 'pedidos'=>$datos['pedidos']);
		} catch (Throwable $e) {
			$mensaje=preg_replace('/ in \S+:\d+$/', '', strtok($e->getMessage(), "\n"));
			try {
				$this->guardar(self::CLAVE_PEDIDOS, null, $origen, $idusuario, microtime(true)-$inicio, 'error', $mensaje);
			} catch (Throwable $e2) {
			}
			throw new Exception($mensaje);
		} finally {
			$conexion->query("SELECT RELEASE_LOCK(CONCAT('".self::CANDADO."_', DATABASE()))");
		}
	}

	//Si falla, el resumen anterior se conserva y solo se anota el error
	private function guardar($clave, $datos, $origen, $idusuario, $segundos, $resultado, $mensaje)
	{
		global $conexion;
		$json=$datos===null ? '{}' : json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($json===false) {
			throw new Exception('No se pudo convertir el resumen a JSON.');
		}
		$ahora=flujo_ahora()->format('Y-m-d H:i:s');
		$calculado=$resultado=='ok' ? $ahora : null;
		$stmt=$conexion->prepare("INSERT INTO dev_proceso (clave, datos, calculado, intento, segundos, origen, idusuario, resultado, mensaje)
			VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, 0), ?, ?)
			ON DUPLICATE KEY UPDATE datos=IF(VALUES(resultado)='ok', VALUES(datos), datos),
				calculado=IF(VALUES(resultado)='ok', VALUES(calculado), calculado), intento=VALUES(intento), segundos=VALUES(segundos),
				origen=VALUES(origen), idusuario=VALUES(idusuario), resultado=VALUES(resultado), mensaje=VALUES(mensaje)");
		if (!$stmt) {
			throw new Exception('No se pudo guardar el resumen: '.$conexion->error);
		}
		$segundos=round($segundos, 2);
		$idusuario=(int)$idusuario;
		$mensaje=mb_substr((string)$mensaje, 0, 1000);
		$stmt->bind_param('ssssdsiss', $clave, $json, $calculado, $ahora, $segundos, $origen, $idusuario, $resultado, $mensaje);
		$ok=$stmt->execute();
		$error=$stmt->error;
		$stmt->close();
		if (!$ok) {
			throw new Exception('No se pudo guardar el resumen: '.$error);
		}
	}

	// ---------------------------------------------------------------- utilerías

	private function filas($sql)
	{
		global $conexion;
		$r=$conexion->query($sql);
		if (!$r) {
			throw new Exception('Consulta de procesos: '.$conexion->error);
		}
		return $r;
	}

	//Fecha de la base -> timestamp; vacías, en ceros o absurdas -> null
	private static function t($s)
	{
		if ($s===null || $s==='' || strcmp((string)$s, '2000-01-01')<0) {
			return null;
		}
		$t=strtotime((string)$s);
		return $t===false ? null : $t;
	}

	//Percentil con interpolación lineal de una lista ya ordenada
	private static function percentil($ordenados, $p)
	{
		$n=count($ordenados);
		if (!$n) {
			return null;
		}
		$pos=($n-1)*$p;
		$i=(int)floor($pos);
		$frac=$pos-$i;
		$valor=$ordenados[$i]+($i+1<$n ? ($ordenados[$i+1]-$ordenados[$i])*$frac : 0);
		return round($valor, 1);
	}

	//Resumen de una lista de duraciones en horas
	private static function estadistica($horas)
	{
		sort($horas);
		return array('n'=>count($horas), 'mediana'=>self::percentil($horas, 0.5), 'p75'=>self::percentil($horas, 0.75), 'p90'=>self::percentil($horas, 0.9));
	}

	private static function mediana_dias($horas)
	{
		sort($horas);
		$m=self::percentil($horas, 0.5);
		return $m===null ? null : round($m/24, 1);
	}

	//Textos que vienen de la base: sin números (pueden ser folios o importes), recortados
	private static function limpio($s, $largo)
	{
		$s=trim(preg_replace('/\s+/', ' ', preg_replace('/\d+/', '#', (string)$s)));
		return mb_substr($s, 0, $largo);
	}

	//"Cambio de producto: BSG4R2" -> "Cambio de producto"; "Campo de observaciones generales editado. Texto: ..." ->
	//"Campo de observaciones generales editado". Lo que sigue suele ser texto libre o códigos de cada pedido.
	private static function tipo_movimiento($s)
	{
		$s=(string)$s;
		$corte=strpos($s, ':');
		if ($corte!==false) {
			$s=substr($s, 0, $corte);
		}
		$s=preg_replace('/[.\s]*Texto\s*$/i', '', $s);
		$s=self::limpio($s, 80);
		return $s!='' ? $s : '(sin descripción)';
	}

	//"ENTREGADO CON RETRASO - RETRASO DE PRODUCCION" -> "RETRASO DE PRODUCCION"; "ENTREGADO EN TIEMPO -" -> ""
	private static function motivo($comentario)
	{
		$m=trim((string)$comentario);
		$corte=strpos($m, '-');
		if ($corte!==false && preg_match('/^(ENTREGADO|CANCELADO|LISTO|APARTADO)/i', $m)) {
			$m=trim(substr($m, $corte+1), " -\t");
		} elseif (preg_match('/^(ENTREGADO EN TIEMPO|ENTREGADO CON RETRASO|ENTREGADO|CANCELADO)$/i', $m)) {
			$m='';
		}
		$m=self::limpio($m, 100);
		return $m!='' ? $m : '(sin motivo)';
	}

	private static function contar(&$mapa, $llave, $n=1)
	{
		$mapa[$llave]=(isset($mapa[$llave]) ? $mapa[$llave] : 0)+$n;
	}

	// ---------------------------------------------------------------- pedido -> OP -> salida

	private function pedidos()
	{
		$ahora=flujo_ahora();
		$t_ahora=strtotime($ahora->format('Y-m-d H:i:s'));
		$hoy=strtotime($ahora->format('Y-m-d').' 00:00:00');
		$inicio_ventana=clone $ahora;
		$desde=$inicio_ventana->modify('first day of this month')->modify('-'.self::MESES.' months')->format('Y-m-d 00:00:00');

		$p=array();
		$r=$this->filas("SELECT idpg_pedidos, fecha_activacion, fecha_pedido, fecha_entrega, estatus, tipo, no_control
			FROM pg_pedidos WHERE estatus2=1 AND fecha_pedido>='$desde'");
		while ($f=$r->fetch_row()) {
			$p[(int)$f[0]]=array(
				'activacion'=>self::t($f[1]), 'registro'=>self::t($f[2]),
				'prometida'=>preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$f[3]) ? self::t(substr($f[3], 0, 10).' 00:00:00') : null,
				'estatus'=>strtoupper(trim((string)$f[4])), 'tipo'=>(int)$f[5], 'control'=>(string)$f[6],
				'op'=>null, 'ops'=>0, 'inicio_produccion'=>null, 'fin_produccion'=>null, 'listo'=>null, 'salida'=>null, 'salidas'=>0,
				'entregado'=>null, 'cancelado'=>null, 'final'=>null, 'motivo'=>'', 'partidas'=>0, 'partidas_canceladas'=>0, 'movs'=>array()
			);
		}
		$base=array('generado'=>$ahora->format('Y-m-d H:i:s'), 'desde'=>substr($desde, 0, 10), 'meses_ventana'=>self::MESES, 'pedidos'=>count($p));
		if (!$p) {
			return $base;
		}
		//Las tablas de seguimiento no tienen índice por idpedido: se recorren una vez desde el primer pedido de la ventana
		$min=(int)min(array_keys($p));

		//OP: op_detalle_prod liga cada OP con la partida (pg_detped) y la partida con el pedido
		$r=$this->filas("SELECT d.idpedido, MIN(IF(o.fecha_registro>'2000-01-01', o.fecha_registro, NULL)), COUNT(DISTINCT x.idop),
				MAX(IF(x.fecha_empaque>'2000-01-01', x.fecha_empaque, NULL))
			FROM op_detalle_prod x JOIN pg_detped d ON d.idpg_detped=x.idpg_detped LEFT JOIN op o ON o.idop=x.idop
			WHERE d.idpedido>=$min GROUP BY d.idpedido");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (isset($p[$id])) {
				$p[$id]['op']=self::t($f[1]);
				$p[$id]['ops']=(int)$f[2];
				$p[$id]['fin_produccion']=self::t($f[3]);
			}
		}

		$r=$this->filas("SELECT idpedido, MIN(fecha_hora), MAX(fecha_hora) FROM op_avance_prod
			WHERE idpedido>=$min AND fecha_hora>'2000-01-01' GROUP BY idpedido");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (isset($p[$id])) {
				$p[$id]['inicio_produccion']=self::t($f[1]);
				$fin=self::t($f[2]);
				if ($fin && (!$p[$id]['fin_produccion'] || $fin>$p[$id]['fin_produccion'])) {
					$p[$id]['fin_produccion']=$fin;
				}
			}
		}

		$r=$this->filas("SELECT idpedido, COUNT(*), SUM(estatus='Cancelado') FROM pg_detped WHERE idpedido>=$min GROUP BY idpedido");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (isset($p[$id])) {
				$p[$id]['partidas']=(int)$f[1];
				$p[$id]['partidas_canceladas']=(int)$f[2];
			}
		}

		$r=$this->filas("SELECT se.idpedido, MIN(s.fecha_salida), COUNT(DISTINCT se.idsalida)
			FROM salidas_entregas se JOIN salidas s ON s.idsalida=se.idsalida
			WHERE se.idpedido>=$min AND s.fecha_salida>'2000-01-01' GROUP BY se.idpedido");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (isset($p[$id])) {
				$p[$id]['salida']=self::t($f[1]);
				$p[$id]['salidas']=(int)$f[2];
			}
		}

		//Estado que marca el sistema: el primero de cada tipo da la fecha del hito y el último es el estado final
		$r=$this->filas("SELECT idpedido, color, comentario, fecha FROM estatus_pedido_fab WHERE idpedido>=$min ORDER BY idestatus_pedido_fab");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (!isset($p[$id])) {
				continue;
			}
			$color=strtoupper(ltrim(trim((string)$f[1]), '#'));
			$grupo=isset(self::$grupos[$color]) ? self::$grupos[$color] : 'otro';
			$t=self::t($f[3]);
			if (($grupo=='a_tiempo' || $grupo=='retraso') && !$p[$id]['entregado']) {
				$p[$id]['entregado']=$t;
			} elseif ($grupo=='listo' && !$p[$id]['listo']) {
				$p[$id]['listo']=$t;
			} elseif ($grupo=='cancelado' && !$p[$id]['cancelado']) {
				$p[$id]['cancelado']=$t;
			}
			$p[$id]['final']=$grupo;
			$p[$id]['motivo']=(string)$f[2];
		}

		$r=$this->filas("SELECT idpedido, movimiento, fecha_hora FROM historial_mov WHERE idpedido>=$min");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (isset($p[$id])) {
				$p[$id]['movs'][]=array(self::tipo_movimiento($f[1]), self::t($f[2]));
			}
		}

		return array_merge($base, $this->resumir($p, $t_ahora, $hoy));
	}

	//Resultado de cada pedido: el último estado que marcó el sistema o, si no hay, su estatus
	private static function resultado($x)
	{
		if ($x['final'] && $x['final']!='otro') {
			return $x['final'];
		}
		if ($x['estatus']=='ENTREGADO') {
			return 'entregado';
		}
		if ($x['estatus']=='CANCELADO') {
			return 'cancelado';
		}
		return 'abierto';
	}

	private function resumir($p, $t_ahora, $hoy)
	{
		$duraciones=array();
		$fuera=array();
		foreach (self::$etapas as $e) {
			$duraciones[$e['clave']]=array();
			$fuera[$e['clave']]=0;
		}
		$ciclo=array();
		$resultados=array();
		$motivos=array();
		$promesa=array('antes'=>0, 'mismo_dia'=>0, 'd1_3'=>0, 'd4_7'=>0, 'd8_15'=>0, 'd16'=>0);
		$variantes=array();
		$movimientos=array();
		$reprogramados=0;
		$cambio_despues_op=0;
		$con_historial=0;
		$meses=array();
		$tipos=array();
		$abiertos=array();
		$por_etapa=array();
		$antiguos=0;
		$cobertura=array('op'=>0, 'avance'=>0, 'salida'=>0, 'resultado'=>0, 'historial'=>0, 'prometida'=>0);
		$mas_reciente=0;
		$primer_mes=date('Y-m', strtotime('-'.(self::MESES_TABLA-1).' months', strtotime(date('Y-m-01', $t_ahora))));

		foreach ($p as $id => $x) {
			$res=self::resultado($x);
			self::contar($resultados, $res);
			if ($res=='cancelado' && !$x['cancelado'] && $x['estatus']=='CANCELADO') {
				//Cancelado por estatus, sin fecha: queda como hito sin hora
				$x['cancelado']=0;
			}
			foreach (array('registro', 'op', 'fin_produccion', 'salida', 'entregado', 'listo') as $h) {
				if ($x[$h] && $x[$h]>$mas_reciente && $x[$h]<=$t_ahora+86400) {
					$mas_reciente=$x[$h];
				}
			}
			$cobertura['op']+=$x['op'] || $x['ops'] ? 1 : 0;
			$cobertura['avance']+=$x['inicio_produccion'] ? 1 : 0;
			$cobertura['salida']+=$x['salida'] ? 1 : 0;
			$cobertura['resultado']+=$x['final'] ? 1 : 0;
			$cobertura['historial']+=$x['movs'] ? 1 : 0;
			$cobertura['prometida']+=$x['prometida'] ? 1 : 0;

			//Etapas: solo si existen las dos fechas; si la segunda es anterior (p. ej. una salida parcial antes de
			//terminar producción) no se promedia y se cuenta como "fuera de orden"
			$tiene_op=$x['op'] || $x['ops'];
			foreach (self::$etapas as $e) {
				if ($e['con_op']!==null && $e['con_op']!=$tiene_op) {
					continue;
				}
				$a=$x[$e['desde']];
				$b=$x[$e['hasta']];
				if (!$a || !$b) {
					continue;
				}
				if ($b<$a) {
					$fuera[$e['clave']]++;
				} else {
					$duraciones[$e['clave']][]=($b-$a)/3600;
				}
			}
			$horas_ciclo=null;
			if ($x['registro'] && $x['entregado'] && $x['entregado']>=$x['registro']) {
				$horas_ciclo=($x['entregado']-$x['registro'])/3600;
				$ciclo[]=$horas_ciclo;
			}

			if ($res=='retraso' || $res=='cancelado' || $res=='a_tiempo') {
				$motivo=self::motivo($x['motivo']);
				$llave=$res.'|'.$motivo;
				//Los entregados a tiempo sin motivo son lo normal; solo interesan los que traen motivo (incongruencias)
				if ($res!='a_tiempo' || $motivo!='(sin motivo)') {
					if (!isset($motivos[$llave])) {
						$motivos[$llave]=array('resultado'=>$res, 'motivo'=>$motivo, 'pedidos'=>0);
					}
					$motivos[$llave]['pedidos']++;
				}
			}

			if ($x['entregado'] && $x['prometida']) {
				$dias=(int)floor((strtotime(date('Y-m-d', $x['entregado']).' 00:00:00')-$x['prometida'])/86400);
				if ($dias<0) {
					$promesa['antes']++;
				} elseif ($dias==0) {
					$promesa['mismo_dia']++;
				} elseif ($dias<=3) {
					$promesa['d1_3']++;
				} elseif ($dias<=7) {
					$promesa['d4_7']++;
				} elseif ($dias<=15) {
					$promesa['d8_15']++;
				} else {
					$promesa['d16']++;
				}
			}

			//Correcciones registradas en historial_mov
			$asignaciones=0;
			$cambio_op=false;
			$vistos=array();
			if ($x['movs']) {
				$con_historial++;
			}
			foreach ($x['movs'] as $mv) {
				list($texto, $t)=$mv;
				if (!isset($movimientos[$texto])) {
					$movimientos[$texto]=array('movimiento'=>$texto, 'veces'=>0, 'pedidos'=>0, 'despues_op'=>0);
				}
				$movimientos[$texto]['veces']++;
				if (!isset($vistos[$texto])) {
					$vistos[$texto]=true;
					$movimientos[$texto]['pedidos']++;
				}
				$despues=$x['op'] && $t && $t>$x['op'];
				if ($despues) {
					$movimientos[$texto]['despues_op']++;
				}
				if (stripos($texto, 'fecha de entrega')!==false) {
					$asignaciones++;
				} elseif ($despues && stripos($texto, 'producto')!==false) {
					$cambio_op=true;
				}
			}
			$reprogramado=$asignaciones>=2;
			$reprogramados+=$reprogramado ? 1 : 0;
			$cambio_despues_op+=$cambio_op ? 1 : 0;

			$cerrado=in_array($res, array('a_tiempo', 'retraso', 'entregado', 'cancelado'));

			//Camino de los pedidos cerrados: sus hitos en el orden en que ocurrieron
			if ($cerrado) {
				$pasos=array();
				$orden=0;
				foreach (self::$hitos as $h => $nombre) {
					$orden++;
					if ($h=='activacion') {
						continue;
					}
					if ($h=='cancelado' && $x['cancelado']===0) {
						$pasos[]=array(PHP_INT_MAX, $orden, $nombre);
					} elseif ($x[$h]) {
						$pasos[]=array($x[$h], $orden, $nombre);
					}
				}
				usort($pasos, function ($a, $b) {
					return $a[0]==$b[0] ? $a[1]-$b[1] : ($a[0]<$b[0] ? -1 : 1);
				});
				$camino=implode(' → ', array_map(function ($s) { return $s[2]; }, $pasos));
				if (!isset($variantes[$camino])) {
					$variantes[$camino]=array('camino'=>$camino, 'pedidos'=>0, 'ciclos'=>array());
				}
				$variantes[$camino]['pedidos']++;
				if ($horas_ciclo!==null) {
					$variantes[$camino]['ciclos'][]=$horas_ciclo;
				}
			}

			//Por mes de registro y por tipo de pedido
			if ($x['registro']) {
				$mes=date('Y-m', $x['registro']);
				if ($mes>=$primer_mes) {
					if (!isset($meses[$mes])) {
						$meses[$mes]=array('mes'=>$mes, 'pedidos'=>0, 'a_tiempo'=>0, 'retraso'=>0, 'cancelados'=>0, 'abiertos'=>0, 'reprogramados'=>0, 'ciclos'=>array());
					}
					self::sumar_grupo($meses[$mes], $res, $reprogramado, $horas_ciclo);
				}
			}
			$tipo=isset(self::$tipos[$x['tipo']]) ? self::$tipos[$x['tipo']] : 'Tipo '.$x['tipo'];
			if (!isset($tipos[$tipo])) {
				$tipos[$tipo]=array('tipo'=>$tipo, 'pedidos'=>0, 'a_tiempo'=>0, 'retraso'=>0, 'cancelados'=>0, 'abiertos'=>0, 'reprogramados'=>0, 'ciclos'=>array());
			}
			self::sumar_grupo($tipos[$tipo], $res, $reprogramado, $horas_ciclo);

			//Pedidos abiertos: en qué etapa están y desde cuándo
			if (!$cerrado) {
				if ($x['salida']) {
					$etapa='Salió, falta marcarlo entregado';
					$desde=$x['salida'];
				} elseif ($x['listo'] || $x['fin_produccion']) {
					$etapa='Esperando salida';
					$desde=max((int)$x['listo'], (int)$x['fin_produccion']);
				} elseif ($tiene_op) {
					$etapa='En producción';
					$desde=$x['op'] ? $x['op'] : $x['registro'];
				} else {
					$etapa='Esperando OP';
					$desde=$x['registro'];
				}
				$dias=$desde ? max(0, round(($t_ahora-$desde)/86400, 1)) : null;
				$vencido=$x['prometida'] && $x['prometida']<$hoy;
				if (!isset($por_etapa[$etapa])) {
					$por_etapa[$etapa]=array('etapa'=>$etapa, 'pedidos'=>0, 'vencidos'=>0, 'antiguos'=>0, 'dias'=>array());
				}
				if ($dias!==null && $dias>self::DIAS_ANTIGUO) {
					$antiguos++;
					$por_etapa[$etapa]['antiguos']++;
					continue;
				}
				$por_etapa[$etapa]['pedidos']++;
				$por_etapa[$etapa]['vencidos']+=$vencido ? 1 : 0;
				if ($dias!==null) {
					$por_etapa[$etapa]['dias'][]=$dias*24;
				}
				$abiertos[]=array('id'=>$id, 'control'=>$x['control'], 'tipo'=>$tipo, 'etapa'=>$etapa, 'dias'=>$dias,
					'prometida'=>$x['prometida'] ? date('Y-m-d', $x['prometida']) : '', 'vencido'=>$vencido,
					'reprogramado'=>$reprogramado);
			}
		}

		//Etapas
		$etapas=array();
		foreach (self::$etapas as $e) {
			$etapas[]=array_merge(array('clave'=>$e['clave'], 'grupo'=>$e['grupo'], 'nombre'=>$e['nombre'], 'detalle'=>$e['detalle'],
				'fuera_de_orden'=>$fuera[$e['clave']]), self::estadistica($duraciones[$e['clave']]));
		}

		$motivos=array_values($motivos);
		usort($motivos, function ($a, $b) { return $b['pedidos']-$a['pedidos']; });

		foreach ($variantes as $k => $v) {
			$variantes[$k]['mediana_dias']=self::mediana_dias($v['ciclos']);
			unset($variantes[$k]['ciclos']);
		}
		$variantes=array_values($variantes);
		usort($variantes, function ($a, $b) { return $b['pedidos']-$a['pedidos']; });
		$total_variantes=count($variantes);

		$movimientos=array_values($movimientos);
		usort($movimientos, function ($a, $b) { return $b['pedidos']-$a['pedidos']; });

		ksort($meses);
		foreach ($meses as $k => $m) {
			$meses[$k]['mediana_dias']=self::mediana_dias($m['ciclos']);
			unset($meses[$k]['ciclos']);
		}
		foreach ($tipos as $k => $m) {
			$tipos[$k]['mediana_dias']=self::mediana_dias($m['ciclos']);
			unset($tipos[$k]['ciclos']);
		}
		$tipos=array_values($tipos);
		usort($tipos, function ($a, $b) { return $b['pedidos']-$a['pedidos']; });

		foreach ($por_etapa as $k => $e) {
			$por_etapa[$k]['mediana_dias']=self::mediana_dias($e['dias']);
			unset($por_etapa[$k]['dias']);
		}
		usort($abiertos, function ($a, $b) { return $b['dias']==$a['dias'] ? 0 : ($b['dias']>$a['dias'] ? 1 : -1); });

		return array(
			'dato_mas_reciente'=>$mas_reciente ? date('Y-m-d H:i', $mas_reciente) : null,
			'dias_antiguo'=>self::DIAS_ANTIGUO,
			'cobertura'=>$cobertura,
			'resultados'=>$resultados,
			'etapas'=>$etapas,
			'ciclo'=>self::estadistica($ciclo),
			'motivos'=>array_slice($motivos, 0, self::MAX_MOTIVOS),
			'promesa'=>$promesa,
			'variantes'=>array_slice($variantes, 0, self::MAX_VARIANTES),
			'total_variantes'=>$total_variantes,
			'correcciones'=>array('con_historial'=>$con_historial, 'reprogramados'=>$reprogramados, 'cambio_producto_despues_op'=>$cambio_despues_op,
				'movimientos'=>array_slice($movimientos, 0, self::MAX_MOVIMIENTOS)),
			'meses'=>array_values($meses),
			'tipos'=>$tipos,
			'abiertos'=>array('por_etapa'=>array_values($por_etapa), 'antiguos'=>$antiguos, 'total'=>count($abiertos),
				'lista'=>array_slice($abiertos, 0, self::MAX_ABIERTOS)),
		);
	}

	private static function sumar_grupo(&$g, $res, $reprogramado, $horas_ciclo)
	{
		$g['pedidos']++;
		if ($res=='a_tiempo') {
			$g['a_tiempo']++;
		} elseif ($res=='retraso') {
			$g['retraso']++;
		} elseif ($res=='cancelado') {
			$g['cancelados']++;
		} elseif ($res!='entregado') {
			$g['abiertos']++;
		}
		$g['reprogramados']+=$reprogramado ? 1 : 0;
		if ($horas_ciclo!==null) {
			$g['ciclos'][]=$horas_ciclo;
		}
	}
}
