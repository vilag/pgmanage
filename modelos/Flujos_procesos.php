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
//  pg_detped (partidas)         partidas terminadas: la misma regla que pg_pedidos.fecha_valid_term (calculos_base1.php)
//  salidas.fecha_salida         salida de almacén (ligada por salidas_entregas.idpedido)
//  estatus_pedido_fab           estado final que marca el sistema: entregado a tiempo / con retraso (con motivo),
//                               listo para entrega, cancelado, apartado (por color, ver Diseno::guardar_coment_ped)
//  historial_mov                correcciones del pedido (fechas de entrega, productos, descuentos, IVA...)
//  pg_pedidos.fecha_entrega     última fecha de entrega asignada (la anterior se pierde al reasignarla)
//
//Los pedidos de reposición de existencias (cliente "EXISTENCIAS PG" o tipo 4) no entran, igual que en welcome.php.
//Esta pestaña sustituye a welcome.php, que ya no se usa: la sección "Indicadores de producción y entrega" calcula sus
//dos indicadores (producción a tiempo y entrega después de terminar) con la misma regla, pero directo de las partidas,
//sin depender de calculos_base1.php; también sus listas de pedidos fuera de tiempo, el resumen por año, los pedidos
//por lugar y los productos más pedidos.
require_once __DIR__."/../config/Conexion.php";

Class Flujos_procesos
{
	const CLAVE_PEDIDOS='pedido_op_salida';
	//Pedidos registrados en los últimos N meses
	const MESES=24;
	const MESES_TABLA=18;
	//Indicadores de welcome.php: últimos N meses. Deja MESES-N meses de margen para los pedidos largos (registrados
	//mucho antes de terminar o de su fecha de entrega), que si no quedarían fuera de la ventana
	const MESES_INDICADORES=12;
	//Pedidos fuera de tiempo de los indicadores que se listan con su justificación: los de los últimos N meses
	const MESES_LISTA_FUERA=3;
	const MAX_FUERA=80;
	const MAX_PRODUCTOS=15;
	const MAX_ABIERTOS=40;
	//Un pedido abierto con más días que esto en su etapa se cuenta aparte (probablemente quedó sin cerrar en el sistema)
	const DIAS_ANTIGUO=180;
	const MAX_VARIANTES=12;
	const MAX_MOTIVOS=15;
	const MAX_MOVIMIENTOS=15;
	//El botón no recalcula si el último cálculo tiene menos de esto
	const SEGUNDOS_ENTRE_CALCULOS=60;
	const CANDADO='pgmanage_dev_proceso';
	//Pedidos de reposición interna de existencias: el cliente "EXISTENCIAS PG" (2509, 2511, 2512) y el tipo 4. No son
	//pedidos de clientes y no entran en ningún cálculo, igual que en los indicadores de welcome.php (modelos/Welcome.php).
	const CLIENTES_INTERNOS=array(2509, 2511, 2512);
	const TIPO_INTERNO=4;
	//Estados de partida (pg_detped.estatus) con los que la partida ya está terminada
	const ESTATUS_TERMINADOS="'Surtido','Fabricado','Existencia','Cancelado'";

	//Color con que el sistema marca el estado de un pedido en estatus_pedido_fab
	private static $grupos=array('0BF6BF'=>'a_tiempo', '7E0CA8'=>'retraso', '09A004'=>'listo', 'BF0E13'=>'cancelado', 'EE3676'=>'apartado');
	private static $tipos=array(0=>'Sin tipo', 1=>'Comercial', 2=>'Licitación', 3=>'Muestras', 4=>'Existencias');
	//Hitos de la línea de tiempo, en el orden en que deberían ocurrir
	private static $hitos=array('activacion'=>'Pedido abierto', 'registro'=>'Pedido guardado', 'op'=>'OP', 'terminado'=>'Partidas terminadas',
		'listo'=>'Listo para entrega', 'salida'=>'Salida', 'entregado'=>'Entregado', 'cancelado'=>'Cancelado');
	//"terminado" es la misma fecha que usan los indicadores de welcome.php (pg_pedidos.fecha_valid_term, que calcula
	//calculos_base1.php): cuando todas las cantidades del pedido quedan fabricadas, surtidas, de existencia o canceladas,
	//la última fecha de sus partidas. Aquí se calcula directo de las partidas para no depender de que corra ese script.
	//grupo principal: etapas del pedido. grupo detalle: otras formas de medir lo mismo. La espera de salida va en el
	//detalle porque en muchos pedidos la terminación queda después de la primera salida: el surtido de la partida
	//(fecha_hora2) se registra al salir. Igual el último avance de producción (entregas parciales o captura tardía).
	private static $etapas=array(
		array('clave'=>'captura', 'grupo'=>'principal', 'nombre'=>'Captura del pedido', 'desde'=>'activacion', 'hasta'=>'registro', 'con_op'=>null,
			'detalle'=>'Desde que se abre el pedido hasta que se guarda'),
		array('clave'=>'espera_op', 'grupo'=>'principal', 'nombre'=>'Espera de OP', 'desde'=>'registro', 'hasta'=>'op', 'con_op'=>true,
			'detalle'=>'Del pedido guardado a su primera orden de producción'),
		array('clave'=>'produccion', 'grupo'=>'principal', 'nombre'=>'Producción', 'desde'=>'op', 'hasta'=>'terminado', 'con_op'=>true,
			'detalle'=>'De la primera OP a que todas las partidas quedan terminadas (la fecha de terminación de welcome.php)'),
		array('clave'=>'sin_op', 'grupo'=>'principal', 'nombre'=>'Surtido sin OP', 'desde'=>'registro', 'hasta'=>'terminado', 'con_op'=>false,
			'detalle'=>'Pedidos sin OP: del pedido guardado a que todas las partidas quedan surtidas o de existencia'),
		array('clave'=>'cierre', 'grupo'=>'principal', 'nombre'=>'Cierre', 'desde'=>'salida', 'hasta'=>'entregado', 'con_op'=>null,
			'detalle'=>'De la primera salida a que el pedido se marca como entregado'),
		array('clave'=>'espera_salida', 'grupo'=>'detalle', 'nombre'=>'Espera de salida', 'desde'=>'terminado', 'hasta'=>'salida', 'con_op'=>null,
			'detalle'=>'De las partidas terminadas a la primera salida de almacén'),
		array('clave'=>'op_salida', 'grupo'=>'detalle', 'nombre'=>'OP a primera salida', 'desde'=>'op', 'hasta'=>'salida', 'con_op'=>true,
			'detalle'=>'De la primera OP a la primera salida de almacén'),
		array('clave'=>'ultimo_avance', 'grupo'=>'detalle', 'nombre'=>'OP a último avance', 'desde'=>'op', 'hasta'=>'fin_produccion', 'con_op'=>true,
			'detalle'=>'De la primera OP al último avance o empaque capturado'),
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
		$internos=0;
		//lugar: el del usuario que capturó el pedido (welcome.php agrupaba así sus pedidos por mes, tabla ped_lugar_anio).
		//coment_vencim y coment_entrega_ind: justificaciones de producción y de entrega que se capturaban en welcome.php.
		$r=$this->filas("SELECT p.idpg_pedidos, p.fecha_activacion, p.fecha_pedido, p.fecha_entrega, p.estatus, p.tipo, p.no_control, p.idcliente,
				LEFT(TRIM(IFNULL(p.coment_entrega_ind, '')), 200), LEFT(TRIM(IFNULL(p.coment_vencim, '')), 200), TRIM(IFNULL(u.lugar, ''))
			FROM pg_pedidos p LEFT JOIN usuario u ON u.idusuario=p.idusuario
			WHERE p.estatus2=1 AND p.fecha_pedido>='$desde'");
		while ($f=$r->fetch_row()) {
			if (in_array((int)$f[7], self::CLIENTES_INTERNOS) || (int)$f[5]==self::TIPO_INTERNO) {
				$internos++;
				continue;
			}
			$p[(int)$f[0]]=array(
				'activacion'=>self::t($f[1]), 'registro'=>self::t($f[2]),
				'prometida'=>preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$f[3]) ? self::t(substr($f[3], 0, 10).' 00:00:00') : null,
				'estatus'=>strtoupper(trim((string)$f[4])), 'tipo'=>(int)$f[5], 'control'=>(string)$f[6],
				'coment_entrega'=>(string)$f[8], 'justificado'=>$f[8]!=='', 'coment_vencim'=>(string)$f[9],
				'lugar'=>$f[10]!=='' ? $f[10] : '(sin lugar)',
				'op'=>null, 'ops'=>0, 'inicio_produccion'=>null, 'fin_produccion'=>null, 'terminado'=>null, 'con_produccion'=>false,
				'listo'=>null, 'salida'=>null, 'salidas'=>0, 'entregado'=>null, 'entregado_ultimo'=>null, 'cancelado'=>null, 'final'=>null,
				'motivo'=>'', 'partidas'=>0, 'partidas_canceladas'=>0, 'movs'=>array()
			);
		}
		//Última vez que calculos_base1.php llenó los campos de los indicadores de welcome.php
		$r=$this->filas("SELECT MAX(calculos_base) FROM pg_pedidos WHERE calculos_base>'2000-01-01'");
		$f=$r->fetch_row();
		$base=array('generado'=>$ahora->format('Y-m-d H:i:s'), 'desde'=>substr($desde, 0, 10), 'meses_ventana'=>self::MESES, 'pedidos'=>count($p),
			'internos_excluidos'=>$internos, 'calculos_base'=>$f ? $f[0] : null, 'anios'=>$this->anios());
		if (!$p) {
			return $base;
		}
		//Las tablas de seguimiento no tienen índice por idpedido: se recorren una vez desde el primer pedido de la ventana
		$min=(int)min(array_keys($p));
		$base['productos']=$this->productos($min, $desde);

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

		//Partidas terminadas, con la misma regla que calculos_base1.php (fecha_valid_term): lo terminado cubre lo pedido
		//(pg_detalle_pedidos) y la fecha es la última de fecha_hora (cambio de estatus) y fecha_hora2 (surtido)
		$pedido_total=array();
		$r=$this->filas("SELECT idpg_pedidos, SUM(cantidad) FROM pg_detalle_pedidos WHERE idpg_pedidos>=$min GROUP BY idpg_pedidos");
		while ($f=$r->fetch_row()) {
			$pedido_total[(int)$f[0]]=(float)$f[1];
		}
		$r=$this->filas("SELECT idpedido, COUNT(*), SUM(estatus='Cancelado'), SUM(IF(estatus IN (".self::ESTATUS_TERMINADOS."), cantidad, 0)),
				MAX(IF(fecha_hora>'2000-01-01', fecha_hora, NULL)), MAX(IF(fecha_hora2>'2000-01-01', fecha_hora2, NULL)),
				SUM(estatus IN ('Fabricado', 'Produccion'))
			FROM pg_detped WHERE idpedido>=$min GROUP BY idpedido");
		while ($f=$r->fetch_row()) {
			$id=(int)$f[0];
			if (!isset($p[$id])) {
				continue;
			}
			$p[$id]['partidas']=(int)$f[1];
			$p[$id]['partidas_canceladas']=(int)$f[2];
			//Lleva producción si alguna partida está en producción o fabricada (el universo del indicador de producción)
			$p[$id]['con_produccion']=(int)$f[6]>0;
			$total=isset($pedido_total[$id]) ? $pedido_total[$id] : 0;
			if ($total>0 && (float)$f[3]>=$total) {
				$ultima=max((int)self::t($f[4]), (int)self::t($f[5]));
				$p[$id]['terminado']=$ultima ? $ultima : null;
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
			if ($grupo=='a_tiempo' || $grupo=='retraso') {
				if (!$p[$id]['entregado']) {
					$p[$id]['entregado']=$t;
				}
				//El indicador de entregas de welcome.php usa la fecha de entrega más reciente
				if ($t && $t>$p[$id]['entregado_ultimo']) {
					$p[$id]['entregado_ultimo']=$t;
				}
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

	//Resumen por año de toda la historia, como el de welcome.php (tabla indicadores, que llenaba calculos_ind.php):
	//pedidos, con partidas terminadas, entregados y cancelados. Sin pedidos internos. Una sola consulta agrupada.
	//Terminado: la regla de hoy (partidas) o que calculos_base1.php ya lo haya registrado (pg_pedidos.cant_est, que nunca
	//baja). Sin lo segundo no coinciden los años viejos: muchas partidas de pedidos ya entregados quedaron después como
	//"Apartado" y hoy no cuentan como terminadas.
	private function anios()
	{
		$internos=implode(',', self::CLIENTES_INTERNOS);
		$r=$this->filas("SELECT YEAR(p.fecha_pedido), COUNT(*), SUM(IFNULL(t.terminado, 0)=1 OR (x.total>0 AND p.cant_est>=x.total)),
				SUM(p.estatus='ENTREGADO'), SUM(p.estatus='CANCELADO')
			FROM pg_pedidos p
			LEFT JOIN (SELECT idpg_pedidos, SUM(cantidad) AS total FROM pg_detalle_pedidos GROUP BY idpg_pedidos) x ON x.idpg_pedidos=p.idpg_pedidos
			LEFT JOIN (
				SELECT d.idpedido, SUM(IF(d.estatus IN (".self::ESTATUS_TERMINADOS."), d.cantidad, 0))>=MAX(x2.total) AS terminado
				FROM pg_detped d JOIN (SELECT idpg_pedidos, SUM(cantidad) AS total FROM pg_detalle_pedidos GROUP BY idpg_pedidos) x2
					ON x2.idpg_pedidos=d.idpedido
				WHERE x2.total>0 GROUP BY d.idpedido) t ON t.idpedido=p.idpg_pedidos
			WHERE p.estatus2=1 AND p.fecha_pedido>'2000-01-01' AND p.idcliente NOT IN ($internos) AND p.tipo<>".self::TIPO_INTERNO."
			GROUP BY YEAR(p.fecha_pedido) ORDER BY 1");
		$anios=array();
		while ($f=$r->fetch_row()) {
			$anios[]=array('anio'=>(int)$f[0], 'pedidos'=>(int)$f[1], 'terminados'=>(int)$f[2], 'entregados'=>(int)$f[3], 'cancelados'=>(int)$f[4]);
		}
		return $anios;
	}

	//Productos más pedidos en pedidos comerciales y de licitación de la ventana (welcome.php los mostraba de toda la
	//historia): cantidad y número de pedidos, sin pedidos cancelados ni internos
	private function productos($min, $desde)
	{
		$internos=implode(',', self::CLIENTES_INTERNOS);
		$r=$this->filas("SELECT d.idproducto, p.tipo, SUM(d.cantidad), COUNT(DISTINCT d.idpg_pedidos)
			FROM pg_detalle_pedidos d JOIN pg_pedidos p ON p.idpg_pedidos=d.idpg_pedidos
			WHERE d.idpg_pedidos>=$min AND p.estatus2=1 AND p.fecha_pedido>='$desde' AND p.estatus<>'CANCELADO' AND p.tipo IN (1, 2)
				AND p.idcliente NOT IN ($internos) AND d.idproducto>0
			GROUP BY d.idproducto, p.tipo");
		$por_tipo=array(1=>array(), 2=>array());
		while ($f=$r->fetch_row()) {
			$por_tipo[(int)$f[1]][]=array('id'=>(int)$f[0], 'cantidad'=>(float)$f[2], 'pedidos'=>(int)$f[3]);
		}
		$resultado=array();
		$ids=array();
		foreach ($por_tipo as $tipo => $lista) {
			usort($lista, function ($a, $b) { return $b['cantidad']==$a['cantidad'] ? 0 : ($b['cantidad']>$a['cantidad'] ? 1 : -1); });
			$lista=array_slice($lista, 0, self::MAX_PRODUCTOS);
			foreach ($lista as $x) {
				$ids[$x['id']]=true;
			}
			$resultado[self::$tipos[$tipo]]=$lista;
		}
		$nombres=array();
		if ($ids) {
			$r=$this->filas("SELECT idproducto, codigo, nombre FROM productos WHERE idproducto IN (".implode(',', array_map('intval', array_keys($ids))).")");
			while ($f=$r->fetch_row()) {
				$nombres[(int)$f[0]]=array((string)$f[1], mb_substr((string)$f[2], 0, 100));
			}
		}
		foreach ($resultado as $tipo => $lista) {
			foreach ($lista as $k => $x) {
				$resultado[$tipo][$k]['codigo']=isset($nombres[$x['id']]) ? $nombres[$x['id']][0] : '';
				$resultado[$tipo][$k]['nombre']=isset($nombres[$x['id']]) ? $nombres[$x['id']][1] : '(producto '.$x['id'].')';
			}
		}
		return $resultado;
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
		$cobertura=array('op'=>0, 'avance'=>0, 'terminado'=>0, 'salida'=>0, 'resultado'=>0, 'historial'=>0, 'prometida'=>0);
		$mas_reciente=0;
		$primer_mes=date('Y-m', strtotime('-'.(self::MESES_TABLA-1).' months', strtotime(date('Y-m-01', $t_ahora))));
		$ultimo_mes=date('Y-m', $t_ahora);
		$primer_mes_ind=date('Y-m', strtotime('-'.(self::MESES_INDICADORES-1).' months', strtotime(date('Y-m-01', $t_ahora))));
		$indicadores=array();
		$sin_fecha_entrega=0;
		$prod_fuera=array();
		$ent_fuera=array();
		$lugares=array();

		foreach ($p as $id => $x) {
			$res=self::resultado($x);
			self::contar($resultados, $res);
			if ($res=='cancelado' && !$x['cancelado'] && $x['estatus']=='CANCELADO') {
				//Cancelado por estatus, sin fecha: queda como hito sin hora
				$x['cancelado']=0;
			}
			foreach (array('registro', 'op', 'fin_produccion', 'terminado', 'salida', 'entregado', 'listo') as $h) {
				if ($x[$h] && $x[$h]>$mas_reciente && $x[$h]<=$t_ahora+86400) {
					$mas_reciente=$x[$h];
				}
			}
			$cobertura['op']+=$x['op'] || $x['ops'] ? 1 : 0;
			$cobertura['avance']+=$x['inicio_produccion'] ? 1 : 0;
			$cobertura['terminado']+=$x['terminado'] ? 1 : 0;

			//Indicadores de welcome.php con su misma regla (modelos/Welcome.php y calculos_base1.php), sin pedidos cancelados:
			//- producción: pedidos con partidas en producción o fabricadas, por mes de su fecha de entrega; a tiempo si
			//  las partidas quedaron terminadas a más tardar ese día (estatus_vencim)
			//- entregas: pedidos con partidas terminadas, por mes de la terminación; a tiempo si se marcó entregado a más
			//  tardar un día después del día hábil siguiente a la terminación (fecha_entr_mas1 y ent_tiempo)
			if ($x['estatus']!='CANCELADO') {
				if ($x['con_produccion'] && !$x['prometida']) {
					$sin_fecha_entrega++;
				}
				if ($x['con_produccion'] && $x['prometida']) {
					$mes=date('Y-m', $x['prometida']);
					if ($mes>=$primer_mes_ind && $mes<=$ultimo_mes) {
						$i=&self::indicador_mes($indicadores, $mes);
						$i['prod_pedidos']++;
						$a_tiempo=false;
						if (!$x['terminado']) {
							$i['prod_sin_terminar']++;
						} elseif (strtotime(date('Y-m-d', $x['terminado']))<=$x['prometida']) {
							$i['prod_a_tiempo']++;
							$a_tiempo=true;
						} else {
							$i['prod_tarde']++;
						}
						unset($i);
						//Fuera de tiempo, con su justificación (la "Tabla de resultados" de welcome.php). Los que no han
						//terminado entran solo si su fecha de entrega ya pasó, con los días de retraso hasta hoy.
						if (!$a_tiempo && ($x['terminado'] || $x['prometida']<$hoy)) {
							$fin=$x['terminado'] ? strtotime(date('Y-m-d', $x['terminado'])) : $hoy;
							$prod_fuera[]=array('id'=>$id, 'control'=>$x['control'], 'mes'=>$mes, 'prometida'=>date('Y-m-d', $x['prometida']),
								'terminado'=>$x['terminado'] ? date('Y-m-d', $x['terminado']) : '', 'dias'=>(int)round(($fin-$x['prometida'])/86400),
								'comentario'=>$x['coment_vencim']);
						}
					}
				}
				if ($x['terminado']) {
					$mes=date('Y-m', $x['terminado']);
					if ($mes>=$primer_mes_ind) {
						$dia_term=strtotime(date('Y-m-d', $x['terminado']));
						//date('N')==5: viernes, el día hábil siguiente es el lunes
						$mas1=strtotime(date('N', $dia_term)==5 ? '+3 days' : '+1 day', $dia_term);
						$i=&self::indicador_mes($indicadores, $mes);
						$i['ent_pedidos']++;
						$a_tiempo=false;
						$dia_ent=$x['entregado_ultimo'] ? strtotime(date('Y-m-d', $x['entregado_ultimo'])) : null;
						if (!$dia_ent) {
							$i['ent_sin_entregar']++;
						} elseif (round(($dia_ent-$mas1)/86400)<=1) {
							$i['ent_a_tiempo']++;
							$a_tiempo=true;
						} else {
							$i['ent_tarde']++;
						}
						//Los que no se han entregado entran solo cuando ya se les pasó el plazo
						if (!$a_tiempo && ($dia_ent || round(($hoy-$mas1)/86400)>1)) {
							$ent_fuera[]=array('id'=>$id, 'control'=>$x['control'], 'mes'=>$mes, 'terminado'=>date('Y-m-d', $x['terminado']),
								'entregado'=>$dia_ent ? date('Y-m-d', $dia_ent) : '', 'dias'=>(int)round((($dia_ent ? $dia_ent : $hoy)-$dia_term)/86400),
								'comentario'=>$x['coment_entrega']);
						}
						//welcome.php suma a "a tiempo" los que tienen comentario de justificación (coment_entrega_ind)
						if ($x['justificado']) {
							$i['ent_justificados']++;
						}
						unset($i);
					}
				}
			}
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
			if (!isset($lugares[$x['lugar']])) {
				$lugares[$x['lugar']]=array('lugar'=>$x['lugar'], 'pedidos'=>0, 'a_tiempo'=>0, 'retraso'=>0, 'cancelados'=>0, 'abiertos'=>0, 'reprogramados'=>0, 'ciclos'=>array());
			}
			self::sumar_grupo($lugares[$x['lugar']], $res, $reprogramado, $horas_ciclo);

			//Pedidos abiertos: en qué etapa están y desde cuándo
			if (!$cerrado) {
				if ($x['salida']) {
					$etapa='Salió, falta marcarlo entregado';
					$desde=$x['salida'];
				} elseif ($x['listo'] || $x['terminado']) {
					$etapa='Esperando salida';
					$desde=max((int)$x['listo'], (int)$x['terminado']);
				} elseif ($tiene_op) {
					$etapa='En producción';
					$desde=$x['op'] ? $x['op'] : $x['registro'];
				} elseif ($x['con_produccion']) {
					$etapa='Esperando OP';
					$desde=$x['registro'];
				} else {
					$etapa='Esperando surtido (sin OP)';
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

		ksort($indicadores);
		foreach ($lugares as $k => $m) {
			$lugares[$k]['mediana_dias']=self::mediana_dias($m['ciclos']);
			unset($lugares[$k]['ciclos']);
		}
		$lugares=array_values($lugares);
		usort($lugares, function ($a, $b) { return $b['pedidos']-$a['pedidos']; });
		//Listas de fuera de tiempo: los últimos MESES_LISTA_FUERA meses con datos de cada indicador (no los últimos del
		//calendario, para que una base de QA copiada hace meses también muestre algo); los más recientes primero y,
		//dentro del mes, los de más días de retraso
		$recortar=function ($lista, $campo) use ($indicadores) {
			$ultimo='';
			foreach ($indicadores as $mes => $i) {
				if ($i[$campo]>0 && $mes>$ultimo) {
					$ultimo=$mes;
				}
			}
			if ($ultimo==='') {
				return array();
			}
			$desde=date('Y-m', strtotime('-'.(self::MESES_LISTA_FUERA-1).' months', strtotime($ultimo.'-01')));
			$lista=array_values(array_filter($lista, function ($p) use ($desde) { return $p['mes']>=$desde; }));
			usort($lista, function ($a, $b) {
				return $a['mes']==$b['mes'] ? $b['dias']-$a['dias'] : strcmp($b['mes'], $a['mes']);
			});
			return $lista;
		};
		$prod_fuera=$recortar($prod_fuera, 'prod_pedidos');
		$ent_fuera=$recortar($ent_fuera, 'ent_pedidos');

		return array(
			'indicadores_welcome'=>array('meses'=>array_values($indicadores), 'sin_fecha_entrega'=>$sin_fecha_entrega,
				'meses_lista'=>self::MESES_LISTA_FUERA, 'prod_fuera_total'=>count($prod_fuera), 'ent_fuera_total'=>count($ent_fuera),
				'prod_fuera'=>array_slice($prod_fuera, 0, self::MAX_FUERA), 'ent_fuera'=>array_slice($ent_fuera, 0, self::MAX_FUERA)),
			'lugares'=>$lugares,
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

	//Fila de un mes de los indicadores de welcome.php (se crea vacía la primera vez)
	private static function &indicador_mes(&$indicadores, $mes)
	{
		if (!isset($indicadores[$mes])) {
			$indicadores[$mes]=array('mes'=>$mes, 'prod_pedidos'=>0, 'prod_a_tiempo'=>0, 'prod_tarde'=>0, 'prod_sin_terminar'=>0,
				'ent_pedidos'=>0, 'ent_a_tiempo'=>0, 'ent_tarde'=>0, 'ent_sin_entregar'=>0, 'ent_justificados'=>0);
		}
		return $indicadores[$mes];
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
