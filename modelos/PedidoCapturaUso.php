<?php
//Uso de las dos capturas de pedidos mientras conviven. Ver docs/pedido_captura.md («Aviso de la nueva versión»).
// - pedido_captura_eleccion: lo que eligió cada usuario en el aviso de Pedidos > Nuevo (scripts/pedido_eleccion.js).
// - pedido_captura_pedido: los pedidos guardados con la captura nueva; los demás guardados son de la anterior.
//El resumen es para el Panel de administración (pestaña Pedidos). Los developers no se cuentan.
//Si faltan las tablas (sql/2026_12_15_pedido_captura_uso.sql), registrar no hace nada y el resumen lo avisa: el uso
//nunca debe impedir capturar un pedido.
require_once __DIR__."/../config/Conexion.php";

Class PedidoCapturaUso
{
	const ELECCIONES=array('nueva', 'anterior');
	const CATEGORIA_DEVELOPER='developer';

	public function __construct()
	{

	}

	//Guarda la elección del usuario. Devuelve true si se registró.
	public function registrar_eleccion($idusuario, $eleccion)
	{
		if (!in_array($eleccion, self::ELECCIONES, true)) {
			return false;
		}
		$nueva=$eleccion==='nueva' ? 1 : 0;
		$anterior=1-$nueva;
		return $this->ejecutar("INSERT INTO pedido_captura_eleccion (idusuario, eleccion, veces_nueva, veces_anterior, fecha_primera, fecha_ultima)
			VALUES (?, ?, ?, ?, NOW(), NOW())
			ON DUPLICATE KEY UPDATE eleccion=VALUES(eleccion), veces_nueva=veces_nueva+VALUES(veces_nueva),
				veces_anterior=veces_anterior+VALUES(veces_anterior), fecha_ultima=NOW()",
			'isii', array((int)$idusuario, $eleccion, $nueva, $anterior));
	}

	//Marca un pedido como guardado con la captura nueva (después de confirmar el guardado)
	public function registrar_pedido($idpedido, $idusuario)
	{
		return $this->ejecutar("INSERT IGNORE INTO pedido_captura_pedido (idpg_pedidos, idusuario, fecha) VALUES (?, ?, NOW())",
			'ii', array((int)$idpedido, (int)$idusuario));
	}

	//Comentario o sugerencia escrito en la confirmación del pedido. El texto llega ya limpio y recortado (ajax). Devuelve
	//true si se registró; sin la tabla (sql/2026_12_17_pedido_captura_comentario.sql) devuelve false.
	public function registrar_comentario($idusuario, $idpedido, $comentario)
	{
		return $this->ejecutar("INSERT INTO pedido_captura_comentario (idusuario, idpg_pedidos, comentario, fecha) VALUES (?, ?, ?, NOW())",
			'iis', array((int)$idusuario, (int)$idpedido, (string)$comentario));
	}

	//Los comentarios más recientes, para el panel. null si falta la tabla.
	public function comentarios($limite=200)
	{
		try {
			$filas=$this->filas("SELECT c.idcomentario, c.idpg_pedidos, c.comentario, c.fecha,
					TRIM(CONCAT_WS(' ', u.nombre, u.apellido_p)) AS nombre, u.login, u.lugar, p.no_control, p.no_pedido
				FROM pedido_captura_comentario c
				LEFT JOIN usuario u ON u.idusuario=c.idusuario
				LEFT JOIN pg_pedidos p ON p.idpg_pedidos=c.idpg_pedidos AND c.idpg_pedidos>0
				ORDER BY c.idcomentario DESC LIMIT ".max(1, (int)$limite));
		} catch (Throwable $e) {
			if (stripos($e->getMessage(), "doesn't exist")!==false) {
				return null;
			}
			throw $e;
		}
		$lista=array();
		foreach ($filas as $f) {
			$lista[]=array('nombre'=>(string)$f['nombre'], 'login'=>(string)$f['login'], 'lugar'=>(string)$f['lugar'],
				'comentario'=>(string)$f['comentario'], 'fecha'=>$f['fecha'], 'idpedido'=>(int)$f['idpg_pedidos'],
				'no_control'=>$f['no_control']!==null ? (string)$f['no_control'] : '', 'no_pedido'=>$f['no_pedido']!==null ? (string)$f['no_pedido'] : '');
		}
		return $lista;
	}

	private function ejecutar($sql, $tipos, $valores)
	{
		global $conexion;
		try {
			$stmt=$conexion->prepare($sql);
			if (!$stmt) {
				throw new Exception($conexion->error);
			}
			$stmt->bind_param($tipos, ...$valores);
			if (!$stmt->execute()) {
				throw new Exception($stmt->error);
			}
			$stmt->close();
			return true;
		} catch (Throwable $e) {
			error_log('pedido_captura_uso: '.$e->getMessage());
			if (function_exists('errores_excepcion')) {
				errores_excepcion($e, 'uso de la captura de pedidos');
			}
			return false;
		}
	}

	private function filas($sql)
	{
		global $conexion;
		$r=$conexion->query($sql);
		if (!$r) {
			throw new Exception($conexion->error);
		}
		$filas=array();
		while ($f=$r->fetch_assoc()) {
			$filas[]=$f;
		}
		return $filas;
	}

	//Resumen para el panel. Elección: la última de cada usuario en el aviso. Pedidos: los guardados (estatus2=1) desde
	//que se activó la captura nueva para todos, separados por la captura con que se guardaron.
	public function resumen()
	{
		global $conexion;
		$vacio=array('falta_sql'=>false, 'desde'=>null,
			'totales'=>array('eligen_nueva'=>0, 'eligen_anterior'=>0, 'usuarios_nueva'=>0, 'usuarios_anterior'=>0, 'pedidos_nueva'=>0, 'pedidos_anterior'=>0),
			'usuarios'=>array());
		try {
			//Fecha de activación: la última vez que se cambió el ajuste (el panel solo lo muestra estando activo)
			$a=$this->filas("SELECT valor, fecha_modificacion FROM configuracion_sistema WHERE clave='pedido_nuevo_activo'");
			$desde=($a && (string)$a[0]['valor']==='1' && !empty($a[0]['fecha_modificacion'])) ? $a[0]['fecha_modificacion'] : null;
			if (!$desde) {
				//Activado directo en la base, sin fecha: desde el primer uso registrado
				$p=$this->filas("SELECT LEAST(IFNULL((SELECT MIN(fecha_primera) FROM pedido_captura_eleccion), '9999-12-31'),
					IFNULL((SELECT MIN(fecha) FROM pedido_captura_pedido), '9999-12-31')) AS desde");
				$desde=$p && $p[0]['desde']!='9999-12-31' ? $p[0]['desde'] : null;
			}
			$vacio['desde']=$desde;
			$fecha=$conexion->real_escape_string($desde ? $desde : '9999-12-31');
			$developer=self::CATEGORIA_DEVELOPER;

			$usuarios=$this->filas("SELECT u.idusuario, TRIM(CONCAT_WS(' ', u.nombre, u.apellido_p)) AS nombre, u.login, u.lugar,
					e.eleccion, IFNULL(e.veces_nueva, 0) AS veces_nueva, IFNULL(e.veces_anterior, 0) AS veces_anterior, e.fecha_ultima,
					IFNULL(p.nueva, 0) AS pedidos_nueva, IFNULL(p.anterior, 0) AS pedidos_anterior, p.ultimo_pedido
				FROM usuario u
				LEFT JOIN pedido_captura_eleccion e ON e.idusuario=u.idusuario
				LEFT JOIN (SELECT pp.idusuario, SUM(pc.idpg_pedidos IS NOT NULL) AS nueva, SUM(pc.idpg_pedidos IS NULL) AS anterior,
						MAX(pp.fecha_pedido) AS ultimo_pedido
					FROM pg_pedidos pp LEFT JOIN pedido_captura_pedido pc ON pc.idpg_pedidos=pp.idpg_pedidos
					WHERE pp.estatus2='1' AND pp.fecha_pedido>='$fecha'
					GROUP BY pp.idusuario) p ON p.idusuario=u.idusuario
				WHERE (e.idusuario IS NOT NULL OR p.idusuario IS NOT NULL)
					AND NOT EXISTS (SELECT 1 FROM usuario_categoria uc INNER JOIN categoria_usuario c ON c.idcategoria_usuario=uc.idcategoria_usuario
						WHERE uc.idusuario=u.idusuario AND c.clave='$developer')
				ORDER BY GREATEST(IFNULL(e.fecha_ultima, '1000-01-01'), IFNULL(p.ultimo_pedido, '1000-01-01')) DESC");
		} catch (Throwable $e) {
			if (stripos($e->getMessage(), "doesn't exist")!==false) {
				$vacio['falta_sql']=true;
				return $vacio;
			}
			throw $e;
		}

		$t=$vacio['totales'];
		$lista=array();
		foreach ($usuarios as $u) {
			$fila=array('nombre'=>(string)$u['nombre'], 'login'=>(string)$u['login'], 'lugar'=>(string)$u['lugar'],
				'eleccion'=>$u['eleccion'] ? (string)$u['eleccion'] : '', 'veces_nueva'=>(int)$u['veces_nueva'],
				'veces_anterior'=>(int)$u['veces_anterior'], 'fecha_eleccion'=>$u['fecha_ultima'],
				'pedidos_nueva'=>(int)$u['pedidos_nueva'], 'pedidos_anterior'=>(int)$u['pedidos_anterior'], 'ultimo_pedido'=>$u['ultimo_pedido']);
			if ($fila['eleccion']==='nueva') {
				$t['eligen_nueva']++;
			} elseif ($fila['eleccion']==='anterior') {
				$t['eligen_anterior']++;
			}
			if ($fila['pedidos_nueva']>0) {
				$t['usuarios_nueva']++;
			}
			if ($fila['pedidos_anterior']>0) {
				$t['usuarios_anterior']++;
			}
			$t['pedidos_nueva']+=$fila['pedidos_nueva'];
			$t['pedidos_anterior']+=$fila['pedidos_anterior'];
			$lista[]=$fila;
		}
		$vacio['totales']=$t;
		$vacio['usuarios']=$lista;
		return $vacio;
	}
}
?>
