<?php
//Captura nueva de pedidos (pedido_captura.php). Sustituye, cuando un developer lo active en el Panel de
//administración, a la captura de sale_product.php, que se conserva sin cambios. Ver docs/pedido_captura.md.
//
//Diferencias de fondo con la captura anterior (scripts/diseno.js + ajax/diseno.php):
// - Mientras el usuario captura NO se escribe nada en la base: todo vive en el navegador (con copia en el propio
//   navegador para no perderlo). La anterior creaba el pedido al elegir el tipo y escribía en cada paso; los
//   borradores abandonados nunca se borraban.
// - Al guardar, TODO se escribe en una sola transacción: o queda el pedido completo o no queda nada. Los documentos
//   se suben en la misma petición y, si algo falla, se borran.
// - El servidor valida todo y toma de la sesión el usuario y su lugar; los precios e importes salen del catálogo.
// - No. de control y No. de pedido se calculan en el servidor con un candado (antes, en el navegador: dos guardados
//   al mismo tiempo podían sacar el mismo número). La regla es la misma (cuenta + 1; + 3 en AJM).
//
//El pedido que queda es el mismo que dejaba la captura anterior (mismas tablas, columnas y valores; ver
//docs/pedido_captura.md), con estas correcciones:
// - cant_prod_pedido: la suma de las cantidades (la anterior guardaba 0 por un error y las listas lo recalculaban).
// - Observaciones del pedido: se guardan (la anterior borraba las "observaciones adicionales" de licitación).
// - "¿Se adjunta factura o recibo?" se pregunta con dirección nueva o existente (antes solo con existente).
// - Editar la facturación cambia solo la dirección elegida (antes, todas las del cliente).
require_once __DIR__."/../config/Conexion.php";
require_once __DIR__."/../config/subida_documentos.php";

//Error que se muestra tal cual al usuario
class ErrorCaptura extends Exception
{
}

Class PedidoCaptura
{
	//Pedido de existencias: el cliente "EXISTENCIAS PG" y sus direcciones (igual que la captura anterior)
	const CLIENTE_EXISTENCIAS=2509;
	const DIRECCION_EXISTENCIAS=10;
	const LUGAR_EXISTENCIAS='Fabrica';
	const MAX_LINEAS=200;
	const MAX_CANTIDAD=1000000;
	const MAX_CLIENTES=40;
	const MAX_HISTORIAL=10;
	const SEGUNDOS_CANDADO=10;

	public static $tipos=array(1=>'Comercial', 2=>'Licitación', 3=>'Muestras', 4=>'Existencias');
	public static $empaques=array('Local', 'Paqueteria', 'Camión');
	public static $formas_entrega=array('nosotros'=>'Nosotros entregamos', 'cliente'=>'Cliente recoge', 'transporte'=>'Transporte', 'servicio'=>'Servicio de paquetería');
	public static $metodos_pago=array('PUE'=>'PUE - Pago en una sola exhibición', 'PPD'=>'PPD - Pago en parcialidades o diferido');
	//Los valores se guardan con el mismo texto que la captura anterior. Sus opciones no tienen value, así que el navegador
	//envía el texto con los espacios juntos: en la base está "G03 - Gastos en General" aunque el HTML diga "G03 -  Gastos…"
	public static $formas_pago=array('01 - Efectivo', '02 - Cheque normativo', '03 - Transferencia electrónica', '04 - Tarjeta de credito',
		'28 - Tarjeta de debito', '99 - Por definir');
	public static $usos_cfdi=array('G01 - Adquisición de Mercancías', 'G02 - Devoluciones, Descuentos o Bonificaciones', 'G03 - Gastos en General',
		'I02 - Mobiliario y Equipo de Oficina por Inversiones', 'I04 - Equipo de Cómputo y Accesorios', 'I08 - Otra Maquinaria y Equipo',
		'D01 - Honorarios Médicos, Dentales y Gastos Hospitalarios', 'D02 - Gastos Médicos por Incapacidad o Discapacidad',
		'D07 - Primas por Seguros de Gastos Médicos', 'D08 - Gastos de Transportación Escolar Obligatoria', 'P01 - Por Definir');
	//Campos de texto libre del paso Detalle que se sugieren y se precargan: columna de pg_pedidos => campo de la captura.
	//Los de la persona (asesor, levantó, autorización) solo se sugieren con lo que capturó el mismo usuario.
	public static $campos_sugeridos=array('condiciones'=>'condiciones', 'asesor'=>'asesor', 'levanto_pedido'=>'levanto', 'medio'=>'medio',
		'lab'=>'lab', 'autorizacion'=>'autorizacion');
	public static $campos_personales=array('asesor', 'levanto', 'autorizacion');
	const SUGERENCIAS_MESES=12;
	const SUGERENCIAS_MAX=8;
	//Un valor se pone de entrada si el usuario lo usó en al menos esta parte de sus pedidos (y tiene al menos 5)
	const SUGERENCIA_DEFECTO=0.6;
	//Largo máximo de un comentario o sugerencia de la confirmación (ajax op=comentario y el campo de la página)
	const COMENTARIO_MAX=2000;
	//Documentos de licitación y muestras: campo del formulario => tipo en la tabla documentos, prefijo del archivo
	public static $documentos=array(
		'doc_oc'=>array('tipo'=>'2', 'prefijo'=>'1_', 'nombre'=>'Orden de compra'),
		'doc_contrato'=>array('tipo'=>'3', 'prefijo'=>'2_', 'nombre'=>'Contrato'),
		'doc_especif'=>array('tipo'=>'4', 'prefijo'=>'3_', 'nombre'=>'Especificaciones'),
		'doc_anexo'=>array('tipo'=>'5', 'prefijo'=>'4_', 'nombre'=>'Anexo'),
	);
	public static $documentos_tipo=array(
		2=>array('requeridos'=>array('doc_oc', 'doc_contrato', 'doc_especif'), 'opcionales'=>array('doc_anexo')),
		3=>array('requeridos'=>array('doc_especif'), 'opcionales'=>array('doc_anexo')),
	);
	const DOCUMENTO_SIN_FACTURA='Autorización de entrega sin factura o recibo';

	//Mismos permisos que sale_product.php. pedido_captura.php repite esta lista (para no abrir la base): cambiarlas juntas.
	public static function puede_capturar()
	{
		foreach (array('administrador', 'agente_ventas1', 'Administrativo', 'consulta1') as $permiso) {
			if (isset($_SESSION[$permiso]) && $_SESSION[$permiso]==1) {
				return true;
			}
		}
		return false;
	}

	public static function puede_existencias($lugar)
	{
		return $lugar===self::LUGAR_EXISTENCIAS;
	}

	//Listas fijas de la pantalla (las mismas opciones que la captura anterior)
	public static function opciones($lugar)
	{
		$tipos=array();
		foreach (self::$tipos as $id => $nombre) {
			if ($id!=4 || self::puede_existencias($lugar)) {
				$tipos[]=array('id'=>$id, 'nombre'=>$nombre);
			}
		}
		$documentos=array();
		foreach (self::$documentos as $campo => $d) {
			$documentos[]=array('campo'=>$campo, 'nombre'=>$d['nombre']);
		}
		$limite=min(self::bytes_ini(ini_get('upload_max_filesize')), SUBIDA_MAX_BYTES);
		return array('tipos'=>$tipos, 'empaques'=>self::$empaques, 'formas_entrega'=>self::$formas_entrega, 'metodos_pago'=>self::$metodos_pago,
			'formas_pago'=>self::$formas_pago, 'usos_cfdi'=>self::$usos_cfdi, 'documentos'=>$documentos, 'documentos_tipo'=>self::$documentos_tipo,
			'extensiones'=>explode(',', SUBIDA_EXTENSIONES), 'max_bytes_archivo'=>$limite,
			'max_bytes_envio'=>self::bytes_ini(ini_get('post_max_size')), 'max_lineas'=>self::MAX_LINEAS);
	}

	private static function bytes_ini($valor)
	{
		$valor=trim((string)$valor);
		$n=(float)$valor;
		switch (strtolower(substr($valor, -1))) {
			case 'g': $n*=1024;
			case 'm': $n*=1024;
			case 'k': $n*=1024;
		}
		return $n>0 ? (int)$n : SUBIDA_MAX_BYTES;
	}

	private function consulta($sql, $tipos='', $valores=array())
	{
		global $conexion;
		$stmt=$conexion->prepare($sql);
		if (!$stmt) {
			throw new Exception('Error al preparar: '.$conexion->error);
		}
		if ($tipos!=='') {
			$stmt->bind_param($tipos, ...$valores);
		}
		if (!$stmt->execute()) {
			$error=$stmt->error;
			$stmt->close();
			throw new Exception('Error al ejecutar: '.$error);
		}
		$filas=array();
		if (method_exists($stmt, 'get_result')) {
			$r=$stmt->get_result();
			if ($r) {
				while ($f=$r->fetch_assoc()) {
					$filas[]=$f;
				}
			}
		} else {
			//Sin mysqlnd no existe get_result: se leen las columnas con bind_result
			$meta=$stmt->result_metadata();
			if ($meta) {
				$fila=array();
				$refs=array();
				foreach ($meta->fetch_fields() as $campo) {
					$fila[$campo->name]=null;
					$refs[]=&$fila[$campo->name];
				}
				call_user_func_array(array($stmt, 'bind_result'), $refs);
				while ($stmt->fetch()) {
					$copia=array();
					foreach ($fila as $k => $v) {
						$copia[$k]=$v;
					}
					$filas[]=$copia;
				}
			}
		}
		$id=$stmt->insert_id;
		$stmt->close();
		return array('filas'=>$filas, 'id'=>$id);
	}

	private function filas($sql, $tipos='', $valores=array())
	{
		$r=$this->consulta($sql, $tipos, $valores);
		return $r['filas'];
	}

	private function ejecutar($sql, $tipos='', $valores=array())
	{
		$r=$this->consulta($sql, $tipos, $valores);
		return $r['id'];
	}

	//Usuario que captura, leído de la base (el lugar decide la numeración del pedido): idusuario, nombre, lugar.
	//null si no existe o está inactivo.
	public function usuario($idusuario)
	{
		$f=$this->filas("SELECT idusuario, nombre, lugar FROM usuario WHERE idusuario=? AND estatus='1'", 'i', array((int)$idusuario));
		if (!$f) {
			return null;
		}
		return array('idusuario'=>(int)$f[0]['idusuario'], 'nombre'=>trim((string)$f[0]['nombre']), 'lugar'=>trim((string)$f[0]['lugar']));
	}

	//Catálogo de productos activos (productos_clasif) con su clasificación y su precio (productos.precio_total), en
	//una sola consulta: la pantalla filtra y busca sin volver al servidor. Formato compacto (listas, no objetos).
	public function catalogo()
	{
		$filas=$this->filas("SELECT pc.idproductos_clasif, IFNULL(pc.idproductos, 0) AS idproducto, pc.codigo_match, pc.descripcion,
				IFNULL(t.nombre, '') AS tipo, IFNULL(t2.nombre, '') AS subtipo, IFNULL(m.nombre, '') AS modelo, IFNULL(m2.nombre, '') AS submodelo,
				IFNULL(tm.nombre, '') AS tamano, IFNULL(c.nombre, '') AS color, p.precio_total, p.idproducto AS existe
			FROM productos_clasif pc
			LEFT JOIN prod_tipo t ON t.idprod_tipo=pc.idtipo
			LEFT JOIN prod_tipo2 t2 ON t2.idprod_tipo2=pc.idtipo2
			LEFT JOIN prod_modelo m ON m.idprod_modelo=pc.idmodelo
			LEFT JOIN prod_modelo2 m2 ON m2.idprod_modelo2=pc.idmodelo2
			LEFT JOIN prod_tamano tm ON tm.idprod_tamano=pc.idtamano
			LEFT JOIN prod_color c ON c.idprod_color=pc.idcolor
			LEFT JOIN productos p ON p.idproducto=pc.idproductos AND pc.idproductos>0
			WHERE pc.estatus=1
			ORDER BY pc.descripcion");
		$lista=array();
		foreach ($filas as $f) {
			//Sin producto ligado, la captura anterior lo creaba con precio 0: se avisa en la pantalla
			$precio=$f['existe'] ? (float)$f['precio_total'] : null;
			$lista[]=array((int)$f['idproductos_clasif'], (string)$f['codigo_match'], trim((string)$f['descripcion']), $f['tipo'], $f['subtipo'],
				$f['modelo'], $f['submodelo'], $f['tamano'], $f['color'], $precio);
		}
		return array('columnas'=>array('id', 'codigo', 'descripcion', 'tipo', 'subtipo', 'modelo', 'submodelo', 'tamano', 'color', 'precio'),
			'productos'=>$lista);
	}

	//Clientes: sin texto, los de los últimos pedidos del usuario; con texto, búsqueda por nombre, número o RFC en todos
	//los lugares (como la captura anterior)
	public function buscar_clientes($texto, $idusuario)
	{
		$texto=trim((string)$texto);
		if ($texto==='') {
			$filas=$this->filas("SELECT c.idcliente, c.no_cliente, c.nombre, c.rfc, c.municipio, c.estado, c.lugar, MAX(p.idpg_pedidos) AS ultimo
				FROM pg_pedidos p INNER JOIN clientes c ON c.idcliente=p.idcliente
				WHERE p.idusuario=? AND p.estatus2=1 AND c.idcliente<>?
				GROUP BY c.idcliente ORDER BY ultimo DESC LIMIT 8", 'si', array((string)$idusuario, self::CLIENTE_EXISTENCIAS));
			return array('recientes'=>true, 'clientes'=>self::clientes_lista($filas));
		}
		$like='%'.str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), mb_substr($texto, 0, 60)).'%';
		$filas=$this->filas("SELECT idcliente, no_cliente, nombre, rfc, municipio, estado, lugar FROM clientes
			WHERE nombre<>'' AND idcliente<>? AND (nombre LIKE ? OR no_cliente LIKE ? OR rfc LIKE ?)
			ORDER BY nombre LIMIT ".(self::MAX_CLIENTES+1), 'isss', array(self::CLIENTE_EXISTENCIAS, $like, $like, $like));
		$mas=count($filas)>self::MAX_CLIENTES;
		return array('recientes'=>false, 'mas'=>$mas, 'clientes'=>self::clientes_lista(array_slice($filas, 0, self::MAX_CLIENTES)));
	}

	private static function clientes_lista($filas)
	{
		$lista=array();
		foreach ($filas as $f) {
			$lista[]=array('id'=>(int)$f['idcliente'], 'numero'=>(string)$f['no_cliente'], 'nombre'=>trim((string)$f['nombre']), 'rfc'=>(string)$f['rfc'],
				'ciudad'=>trim(implode(', ', array_filter(array(trim((string)$f['municipio']), trim((string)$f['estado']))))), 'lugar'=>(string)$f['lugar']);
		}
		return $lista;
	}

	//Sugerencias para los campos de texto libre del paso Detalle, de los pedidos de los últimos 12 meses (sin existencias).
	//Por campo: 'valores' (los más usados por el usuario; condiciones, medio y LAB se completan con los de todos) y
	//'defecto' (el que el usuario pone casi siempre, o ''). Cada valor se escribe como más se usa: "Contado", no "contado".
	public function sugerencias($idusuario)
	{
		$campos=self::$campos_sugeridos;
		$filas=$this->filas("SELECT idusuario, ".implode(', ', array_keys($campos))." FROM pg_pedidos
			WHERE estatus2=1 AND tipo<>4 AND fecha_pedido>=DATE_SUB(NOW(), INTERVAL ".self::SUGERENCIAS_MESES." MONTH)");
		$propios=0;
		$cuenta=array();
		foreach ($campos as $campo) {
			$cuenta[$campo]=array('usuario'=>array(), 'todos'=>array(), 'escritura'=>array());
		}
		foreach ($filas as $f) {
			$mio=(string)$f['idusuario']===(string)$idusuario;
			if ($mio) {
				$propios++;
			}
			foreach ($campos as $columna => $campo) {
				$valor=trim(preg_replace('/\s+/u', ' ', (string)$f[$columna]));
				if ($valor==='' || !mb_check_encoding($valor, 'UTF-8')) {
					continue;
				}
				//Mayúsculas y acentos no cuentan: "Recomendación" y "recomendacion" son el mismo valor
				$llave=strtr(mb_strtolower($valor, 'UTF-8'), array('á'=>'a', 'é'=>'e', 'í'=>'i', 'ó'=>'o', 'ú'=>'u', 'ü'=>'u'));
				$c=&$cuenta[$campo];
				if ($mio) {
					$c['usuario'][$llave]=(isset($c['usuario'][$llave]) ? $c['usuario'][$llave] : 0)+1;
				}
				$c['todos'][$llave]=(isset($c['todos'][$llave]) ? $c['todos'][$llave] : 0)+1;
				$c['escritura'][$llave][$valor]=(isset($c['escritura'][$llave][$valor]) ? $c['escritura'][$llave][$valor] : 0)+1;
				unset($c);
			}
		}
		$r=array();
		foreach ($campos as $campo) {
			$c=$cuenta[$campo];
			arsort($c['usuario']);
			arsort($c['todos']);
			//Lo que se escribió una sola vez (o dos, entre todos) suele ser una prueba o un error de dedo
			$llaves=array_keys(array_filter($c['usuario'], function ($n) { return $n>=2; }));
			if (!in_array($campo, self::$campos_personales, true)) {
				$llaves=array_unique(array_merge($llaves, array_keys(array_filter($c['todos'], function ($n) { return $n>=3; }))));
			}
			$valores=array();
			foreach (array_slice($llaves, 0, self::SUGERENCIAS_MAX) as $llave) {
				arsort($c['escritura'][$llave]);
				$valores[]=(string)key($c['escritura'][$llave]);
			}
			$defecto='';
			$primera=key($c['usuario']);
			if ($propios>=5 && $primera!==null && $c['usuario'][$primera]>=$propios*self::SUGERENCIA_DEFECTO) {
				arsort($c['escritura'][$primera]);
				$defecto=(string)key($c['escritura'][$primera]);
			}
			$r[$campo]=array('valores'=>$valores, 'defecto'=>$defecto);
		}
		return $r;
	}

	//Lo que se repite de un pedido a otro del mismo cliente, tomado de su último pedido capturado por el mismo usuario
	//(así no se copia el asesor o las condiciones de otro vendedor). null si no hay. Los valores de lista se ajustan a
	//las opciones actuales por su clave ("G03", "03"): si ya no existe, se deja vacío.
	private function ultimo_pedido($idcliente, $idusuario)
	{
		$f=$this->filas("SELECT no_pedido, fecha_pedido, condiciones, asesor, levanto_pedido, medio, lab, autorizacion, metodo_pago, forma_pago,
				uso_cfdi, empaque
			FROM pg_pedidos WHERE idcliente=? AND idusuario=? AND estatus2=1 AND tipo<>4 ORDER BY idpg_pedidos DESC LIMIT 1",
			'is', array((int)$idcliente, (string)$idusuario));
		if (!$f) {
			return null;
		}
		$f=$f[0];
		$limpio=function ($v, $max) {
			$v=trim(preg_replace('/\s+/u', ' ', (string)$v));
			return mb_check_encoding($v, 'UTF-8') ? mb_substr($v, 0, $max) : '';
		};
		$por_clave=function ($v, $lista) {
			$clave=strtoupper(trim(strtok(trim((string)$v), '-')));
			foreach ($lista as $opcion) {
				if ($clave!=='' && strtoupper(trim(strtok($opcion, '-')))===$clave) {
					return $opcion;
				}
			}
			return '';
		};
		$detalle=array();
		foreach (self::$campos_sugeridos as $columna => $campo) {
			$detalle[$campo]=$limpio($f[$columna], $campo==='asesor' || $campo==='levanto' || $campo==='autorizacion' ? 100 : 50);
		}
		$metodo=strtoupper(trim((string)$f['metodo_pago']));
		$detalle['metodo_pago']=isset(self::$metodos_pago[$metodo]) ? $metodo : '';
		$detalle['forma_pago']=$por_clave($f['forma_pago'], self::$formas_pago);
		$detalle['uso_cfdi']=$por_clave($f['uso_cfdi'], self::$usos_cfdi);
		$empaque='';
		foreach (self::$empaques as $e) {
			if (mb_strtolower($e, 'UTF-8')===mb_strtolower(trim((string)$f['empaque']), 'UTF-8')) {
				$empaque=$e;
			}
		}
		return array('no_pedido'=>(string)$f['no_pedido'], 'fecha'=>substr((string)$f['fecha_pedido'], 0, 10), 'detalle'=>$detalle,
			'empaque'=>$empaque);
	}

	//Un cliente con sus datos de facturación, sus direcciones de entrega y lo que se repite de su último pedido
	public function cliente($idcliente, $idusuario)
	{
		$idcliente=(int)$idcliente;
		$c=$this->filas("SELECT idcliente, no_cliente, nombre, rfc, telefono, calle, numero, interior, colonia, municipio, estado, cp, email, lugar
			FROM clientes WHERE idcliente=?", 'i', array($idcliente));
		if (!$c || $idcliente==self::CLIENTE_EXISTENCIAS) {
			throw new ErrorCaptura('No se encontró el cliente.');
		}
		$facturacion=$this->filas("SELECT iddir_facturacion AS id, razon_fac AS razon, rfc_fac AS rfc, calle_fac AS calle, numero_fac AS numero,
				interior_fac AS interior, colonia_fac AS colonia, ciudad_fac AS ciudad, estado_fac AS estado, cp_fac AS cp, telefono_fac AS telefono, email_fac AS email
			FROM dir_facturacion WHERE idcliente_fac=? ORDER BY iddir_facturacion", 'i', array($idcliente));
		$entregas=$this->filas("SELECT identregas AS id, contacto_ent AS contacto, calle_ent AS calle, numero_ent AS numero, interior_ent AS interior,
				colonia_ent AS colonia, ciudad_ent AS ciudad, estado_ent AS estado, cp_ent AS cp, telefono_ent AS telefono, email_ent AS email,
				hora_entrega_r1 AS hora1, hora_entrega_r2 AS hora2, forma_entrega_ent AS forma, det_forma_entrega AS detalle, referencia_ent AS referencia,
				estatus
			FROM dir_entregas WHERE idcliente_ent=? ORDER BY estatus DESC, identregas DESC", 'i', array($idcliente));
		foreach ($entregas as $k => $e) {
			$entregas[$k]['activa']=(int)$e['estatus']==1;
			unset($entregas[$k]['estatus']);
			foreach (array('hora1', 'hora2') as $h) {
				$entregas[$k][$h]=$e[$h] && $e[$h]!='00:00:00' ? substr($e[$h], 0, 5) : '';
			}
		}
		$f=$c[0];
		return array('id'=>(int)$f['idcliente'], 'numero'=>(string)$f['no_cliente'], 'nombre'=>trim((string)$f['nombre']), 'rfc'=>(string)$f['rfc'],
			'telefono'=>(string)$f['telefono'], 'email'=>(string)$f['email'], 'calle'=>(string)$f['calle'], 'numero_ext'=>(string)$f['numero'],
			'interior'=>(string)$f['interior'], 'colonia'=>(string)$f['colonia'], 'ciudad'=>(string)$f['municipio'], 'estado'=>(string)$f['estado'],
			'cp'=>(string)$f['cp'], 'lugar'=>(string)$f['lugar'], 'facturacion'=>$facturacion, 'entregas'=>$entregas,
			'ultimo'=>$this->ultimo_pedido($idcliente, $idusuario));
	}

	//Pedidos anteriores de un cliente (los más recientes primero) con sus productos, para repetirlos en la captura.
	//Cada línea trae el producto del catálogo (productos_clasif) que le corresponde hoy; 0 si ya no hay uno activo.
	//La descripción y la nota se devuelven solo si la línea las tenía personalizadas.
	public function historial($idcliente)
	{
		$idcliente=(int)$idcliente;
		if ($idcliente<=0) {
			return array();
		}
		$pedidos=$this->filas("SELECT idpg_pedidos, no_pedido, no_control, fecha_pedido, tipo, estatus FROM pg_pedidos
			WHERE idcliente=? AND estatus2=1 ORDER BY idpg_pedidos DESC LIMIT ".self::MAX_HISTORIAL, 'i', array($idcliente));
		if (!$pedidos) {
			return array();
		}
		$ids=array();
		foreach ($pedidos as $p) {
			$ids[]=(int)$p['idpg_pedidos'];
		}
		$marcas=implode(',', array_fill(0, count($ids), '?'));
		$filas=$this->filas("SELECT d.idpg_pedidos, d.cantidad, d.codigo, d.descripcion, d.observacion, IFNULL(pc.idproductos_clasif, 0) AS idclasif,
				IFNULL(pc.descripcion, '') AS desc_catalogo, IFNULL(pr.nombre, '') AS nombre_producto
			FROM pg_detalle_pedidos d
			LEFT JOIN productos_clasif pc ON pc.idproductos=d.idproducto AND d.idproducto>0 AND pc.estatus=1
			LEFT JOIN productos pr ON pr.idproducto=d.idproducto
			WHERE d.idpg_pedidos IN (".$marcas.") ORDER BY d.idpg_pedidos, d.idpg_detalle_pedidos", str_repeat('i', count($ids)), $ids);
		$lineas=array();
		foreach ($filas as $f) {
			$descripcion=trim((string)$f['descripcion']);
			//Personalizada: distinta del nombre del catálogo y del producto (sin contar mayúsculas ni espacios)
			$propia=$descripcion!=='' && self::comparable($descripcion)!==self::comparable($f['desc_catalogo'])
				&& self::comparable($descripcion)!==self::comparable($f['nombre_producto']);
			$lineas[(int)$f['idpg_pedidos']][]=array('id'=>(int)$f['idclasif'], 'codigo'=>trim((string)$f['codigo']), 'cantidad'=>max(0, (int)$f['cantidad']),
				'nombre'=>$descripcion!=='' ? $descripcion : trim((string)$f['desc_catalogo']), 'descripcion'=>$propia ? mb_substr($descripcion, 0, 2000) : '',
				'observacion'=>mb_substr(trim((string)$f['observacion']), 0, 2000));
		}
		$r=array();
		foreach ($pedidos as $p) {
			$id=(int)$p['idpg_pedidos'];
			$r[]=array('id'=>$id, 'no_pedido'=>(string)$p['no_pedido'], 'no_control'=>(string)$p['no_control'], 'fecha'=>substr((string)$p['fecha_pedido'], 0, 10),
				'tipo'=>(int)$p['tipo'], 'estatus'=>trim((string)$p['estatus']), 'lineas'=>isset($lineas[$id]) ? $lineas[$id] : array());
		}
		return $r;
	}

	private static function comparable($texto)
	{
		return mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string)$texto)), 'UTF-8');
	}

	// ------------------------------------------------------------------ guardar

	//Texto limpio y recortado al largo de su columna
	private static function texto($datos, $clave, $max, $requerido=false, $etiqueta='')
	{
		$valor=isset($datos[$clave]) && is_scalar($datos[$clave]) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)$datos[$clave])) : '';
		if (!mb_check_encoding($valor, 'UTF-8')) {
			$valor='';
		}
		if ($requerido && $valor==='') {
			throw new ErrorCaptura('Falta '.$etiqueta.'.');
		}
		return mb_substr($valor, 0, $max);
	}

	private static function de_lista($valor, $lista, $etiqueta, $vacio=true)
	{
		//Espacios de más no cuentan (un borrador de antes puede traer el uso de CFDI con doble espacio)
		$valor=trim(preg_replace('/\s+/u', ' ', (string)$valor));
		if ($valor==='' && $vacio) {
			return '';
		}
		if (!in_array($valor, $lista, true)) {
			throw new ErrorCaptura($etiqueta.' no es válido.');
		}
		return $valor;
	}

	private static function hora($valor)
	{
		$valor=is_scalar($valor) ? trim((string)$valor) : '';
		if ($valor==='') {
			return '';
		}
		if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $valor)) {
			throw new ErrorCaptura('La hora de entrega no es válida.');
		}
		return $valor;
	}

	//Datos de facturación o entrega que vienen de la pantalla
	private static function direccion($d, $campos)
	{
		$r=array();
		foreach ($campos as $clave => $max) {
			$r[$clave]=self::texto($d, $clave, $max);
		}
		return $r;
	}

	//Valida todo lo capturado y lo deja listo para guardar. No toca la base salvo para leer.
	private function validar($datos, $usuario)
	{
		if (!is_array($datos)) {
			throw new ErrorCaptura('No se recibió el pedido. Recargue la página e intente de nuevo.');
		}
		$tipo=isset($datos['tipo']) ? (int)$datos['tipo'] : 0;
		if (!isset(self::$tipos[$tipo])) {
			throw new ErrorCaptura('Elija el tipo de pedido.');
		}
		if ($tipo==4 && !self::puede_existencias($usuario['lugar'])) {
			throw new ErrorCaptura('Solo los usuarios de Fábrica pueden capturar pedidos de existencias.');
		}
		$p=array('tipo'=>$tipo);

		//Productos: un producto solo una vez por pedido (como la captura anterior)
		$lineas=isset($datos['productos']) && is_array($datos['productos']) ? array_values($datos['productos']) : array();
		if (!$lineas) {
			throw new ErrorCaptura('El pedido aún no tiene productos.');
		}
		if (count($lineas)>self::MAX_LINEAS) {
			throw new ErrorCaptura('El pedido tiene más de '.self::MAX_LINEAS.' productos.');
		}
		$p['productos']=array();
		$vistos=array();
		foreach ($lineas as $n => $l) {
			$id=isset($l['id']) ? (int)$l['id'] : 0;
			$cantidad=isset($l['cantidad']) && is_scalar($l['cantidad']) && preg_match('/^\d+$/', trim((string)$l['cantidad'])) ? (int)$l['cantidad'] : 0;
			if ($id<=0) {
				throw new ErrorCaptura('Hay un producto no válido en la lista. Quítelo y agréguelo de nuevo.');
			}
			if ($cantidad<1 || $cantidad>self::MAX_CANTIDAD) {
				throw new ErrorCaptura('La cantidad del producto '.($n+1).' debe ser un número entero mayor que cero.');
			}
			if (isset($vistos[$id])) {
				throw new ErrorCaptura('Un producto está dos veces en el pedido. Junte las cantidades en una sola línea.');
			}
			$vistos[$id]=true;
			$p['productos'][]=array('id'=>$id, 'cantidad'=>$cantidad, 'descripcion'=>self::texto($l, 'descripcion', 2000),
				'observacion'=>self::texto($l, 'observacion', 2000));
		}

		$p['observaciones']=self::texto($datos, 'observaciones', 4000);

		if ($tipo==4) {
			//Existencias: cliente y direcciones fijos, sin documentos, empaque ni datos de pago (como la anterior)
			return $p;
		}

		//Cliente: existente o nuevo
		$c=isset($datos['cliente']) && is_array($datos['cliente']) ? $datos['cliente'] : array();
		$p['cliente_id']=isset($c['id']) ? (int)$c['id'] : 0;
		$p['cliente_nuevo']=null;
		if ($p['cliente_id']>0) {
			if ($p['cliente_id']==self::CLIENTE_EXISTENCIAS || !$this->filas("SELECT idcliente FROM clientes WHERE idcliente=?", 'i', array($p['cliente_id']))) {
				throw new ErrorCaptura('El cliente elegido ya no existe. Elíjalo de nuevo.');
			}
		} else {
			$nuevo=isset($c['nuevo']) && is_array($c['nuevo']) ? $c['nuevo'] : array();
			$p['cliente_nuevo']=array('nombre'=>self::texto($nuevo, 'nombre', 256, true, 'el nombre del cliente'))
				+self::direccion($nuevo, array('numero'=>20, 'rfc'=>20, 'telefono'=>256, 'calle'=>100, 'numero_ext'=>11, 'interior'=>10, 'colonia'=>100,
					'ciudad'=>100, 'estado'=>100, 'cp'=>10, 'email'=>256));
		}

		//Facturación: una existente del cliente (con o sin cambios) o una nueva
		$f=isset($datos['facturacion']) && is_array($datos['facturacion']) ? $datos['facturacion'] : array();
		$p['facturacion_id']=isset($f['id']) ? (int)$f['id'] : 0;
		$p['facturacion']=self::direccion($f, array('razon'=>256, 'rfc'=>20, 'calle'=>100, 'numero'=>10, 'interior'=>10, 'colonia'=>100, 'ciudad'=>100,
			'estado'=>100, 'cp'=>10, 'telefono'=>20, 'email'=>100));
		if ($p['facturacion']['razon']==='') {
			throw new ErrorCaptura('Falta la razón social de facturación.');
		}
		$p['facturacion_cambio']=!empty($f['cambio']);
		if ($p['facturacion_id']>0) {
			if ($p['cliente_id']<=0 || !$this->filas("SELECT iddir_facturacion FROM dir_facturacion WHERE iddir_facturacion=? AND idcliente_fac=?",
				'ii', array($p['facturacion_id'], $p['cliente_id']))) {
				throw new ErrorCaptura('Los datos de facturación elegidos no son de este cliente. Elíjalos de nuevo.');
			}
		}

		//Entrega: una dirección existente del cliente (con o sin cambios) o una nueva
		$e=isset($datos['entrega']) && is_array($datos['entrega']) ? $datos['entrega'] : array();
		$p['entrega_id']=isset($e['id']) ? (int)$e['id'] : 0;
		$p['entrega']=self::direccion($e, array('contacto'=>100, 'calle'=>100, 'numero'=>100, 'interior'=>10, 'colonia'=>100, 'ciudad'=>100, 'estado'=>100,
			'cp'=>10, 'telefono'=>20, 'email'=>100, 'detalle'=>100, 'referencia'=>256));
		if ($p['entrega']['calle']==='' && $p['entrega']['ciudad']==='') {
			throw new ErrorCaptura('Falta la dirección de entrega.');
		}
		$p['entrega']['hora1']=self::hora(isset($e['hora1']) ? $e['hora1'] : '');
		$p['entrega']['hora2']=self::hora(isset($e['hora2']) ? $e['hora2'] : '');
		$forma=self::texto($e, 'forma', 100);
		if ($forma!=='' && !isset(self::$formas_entrega[$forma])) {
			throw new ErrorCaptura('La forma de entrega no es válida.');
		}
		$p['entrega']['forma']=$forma;
		$empaque=self::texto($e, 'empaque', 50);
		if ($empaque==='') {
			throw new ErrorCaptura('Elija el empaque.');
		}
		$p['empaque']=self::de_lista($empaque, self::$empaques, 'El empaque', false);
		$factura=isset($e['adjunta_factura']) ? (string)$e['adjunta_factura'] : '';
		if ($factura!=='1' && $factura!=='2') {
			throw new ErrorCaptura('Indique si la entrega lleva factura o recibo.');
		}
		$p['sin_factura']=$factura==='2';
		if ($p['entrega_id']>0) {
			if ($p['cliente_id']<=0 || !$this->filas("SELECT identregas FROM dir_entregas WHERE identregas=? AND idcliente_ent=?",
				'ii', array($p['entrega_id'], $p['cliente_id']))) {
				throw new ErrorCaptura('La dirección de entrega elegida no es de este cliente. Elíjala de nuevo.');
			}
		}

		//Detalle y pago
		$d=isset($datos['detalle']) && is_array($datos['detalle']) ? $datos['detalle'] : array();
		$p['detalle']=self::direccion($d, array('asesor'=>100, 'levanto'=>100, 'medio'=>50, 'lab'=>50, 'autorizacion'=>100, 'reglamentos'=>256,
			'condiciones'=>50, 'factura'=>50, 'otros'=>50));
		$p['detalle']['metodo_pago']=self::de_lista(self::texto($d, 'metodo_pago', 50), array_keys(self::$metodos_pago), 'El método de pago');
		$p['detalle']['forma_pago']=self::de_lista(isset($d['forma_pago']) ? (string)$d['forma_pago'] : '', self::$formas_pago, 'La forma de pago');
		$p['detalle']['uso_cfdi']=self::de_lista(isset($d['uso_cfdi']) ? (string)$d['uso_cfdi'] : '', self::$usos_cfdi, 'El uso de CFDI');
		$enlace=self::texto($d, 'fecha_envio_enlace', 10);
		if ($enlace!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $enlace) || !checkdate((int)substr($enlace, 5, 2), (int)substr($enlace, 8, 2), (int)substr($enlace, 0, 4)))) {
			throw new ErrorCaptura('La fecha de envío del enlace no es válida.');
		}
		$p['detalle']['fecha_envio_enlace']=$enlace;

		//Documentos: los requeridos del tipo, y ningún otro
		$p['documentos']=array();
		if (isset(self::$documentos_tipo[$tipo])) {
			$reglas=self::$documentos_tipo[$tipo];
			foreach (array_merge($reglas['requeridos'], $reglas['opcionales']) as $campo) {
				$hay=isset($_FILES[$campo]) && is_array($_FILES[$campo]) && !is_array($_FILES[$campo]['name']) && $_FILES[$campo]['error']!=UPLOAD_ERR_NO_FILE;
				if ($hay) {
					$p['documentos'][]=$campo;
				} elseif (in_array($campo, $reglas['requeridos'])) {
					throw new ErrorCaptura('Falta el documento: '.self::$documentos[$campo]['nombre'].'.');
				}
			}
		}
		return $p;
	}

	//Guarda el pedido completo. $usuario: idusuario, nombre y lugar de la SESIÓN. $segundos: tiempo que llevó la
	//captura (para fecha_activacion, que la línea de tiempo de Procesos usa como inicio).
	//Devuelve array('idpedido', 'no_control', 'no_pedido').
	public function guardar($datos, $usuario, $segundos)
	{
		global $conexion;
		$p=$this->validar($datos, $usuario);
		$tipo=$p['tipo'];

		$ahora=date('Y-m-d H:i:s');
		$segundos=max(0, min((int)$segundos, 7*86400));
		$activacion=date('Y-m-d H:i:s', time()-$segundos);

		//Un candado por base para numerar: dos pedidos guardados al mismo tiempo no pueden sacar el mismo número
		$r=$conexion->query("SELECT GET_LOCK(CONCAT('pgmanage_pedido_numero_', DATABASE()), ".self::SEGUNDOS_CANDADO.")");
		$candado=$r ? (int)$r->fetch_row()[0]===1 : false;
		if (!$candado) {
			throw new ErrorCaptura('Se están guardando otros pedidos en este momento. Intente de nuevo en unos segundos.');
		}
		$archivos=array();
		$carpeta_creada=false;
		$conexion->begin_transaction();
		try {
			//Cliente
			if ($tipo==4) {
				$idcliente=self::CLIENTE_EXISTENCIAS;
			} elseif ($p['cliente_nuevo']) {
				$n=$p['cliente_nuevo'];
				$idcliente=$this->ejecutar("INSERT INTO clientes (no_cliente, nombre, rfc, telefono, calle, numero, interior, colonia, municipio, estado, cp, email,
						estatus, lugar, fecha_reg) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)",
					'sssssissssssss', array($n['numero'], $n['nombre'], $n['rfc'], $n['telefono'], $n['calle'], (int)$n['numero_ext'], $n['interior'], $n['colonia'],
						$n['ciudad'], $n['estado'], $n['cp'], $n['email'], mb_substr($usuario['lugar'], 0, 20), $ahora));
			} else {
				$idcliente=$p['cliente_id'];
			}

			//Facturación del cliente (dir_facturacion): nueva, o la elegida con los cambios
			if ($tipo==4) {
				$idfacturacion=self::DIRECCION_EXISTENCIAS;
			} else {
				$f=$p['facturacion'];
				$valores=array($f['razon'], $f['rfc'], $f['calle'], $f['numero'], $f['interior'], $f['colonia'], $f['ciudad'], $f['estado'], $f['cp'],
					$f['telefono'], $f['email']);
				if ($p['facturacion_id']>0) {
					$idfacturacion=$p['facturacion_id'];
					if ($p['facturacion_cambio']) {
						$this->ejecutar("UPDATE dir_facturacion SET razon_fac=?, rfc_fac=?, calle_fac=?, numero_fac=?, interior_fac=?, colonia_fac=?, ciudad_fac=?,
							estado_fac=?, cp_fac=?, telefono_fac=?, email_fac=? WHERE iddir_facturacion=?", 'sssssssssssi', array_merge($valores, array($idfacturacion)));
					}
				} else {
					$idfacturacion=$this->ejecutar("INSERT INTO dir_facturacion (idcliente_fac, razon_fac, rfc_fac, calle_fac, numero_fac, interior_fac, colonia_fac,
						ciudad_fac, estado_fac, cp_fac, telefono_fac, email_fac) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", 'isssssssssss',
						array_merge(array($idcliente), $valores));
				}
			}

			//Dirección de entrega del cliente (dir_entregas): como la anterior, la del pedido queda como la única activa y
			//guarda el horario y la forma de entrega de este pedido. La fecha de entrega se asigna después (en la consulta).
			if ($tipo==4) {
				$identrega=self::DIRECCION_EXISTENCIAS;
				$e=array('hora1'=>'', 'hora2'=>'', 'forma'=>'', 'detalle'=>'');
			} else {
				$e=$p['entrega'];
				$valores=array($e['contacto'], $e['calle'], $e['numero'], $e['interior'], $e['colonia'], $e['ciudad'], $e['estado'], $e['cp'], $e['telefono'],
					$e['email'], $e['hora1']!=='' ? $e['hora1'].':00' : '00:00:00', $e['hora2']!=='' ? $e['hora2'].':00' : '00:00:00', $e['forma'],
					$e['detalle'], $e['referencia']);
				$this->ejecutar("UPDATE dir_entregas SET estatus=0 WHERE idcliente_ent=?", 'i', array($idcliente));
				if ($p['entrega_id']>0) {
					$identrega=$p['entrega_id'];
					$this->ejecutar("UPDATE dir_entregas SET contacto_ent=?, calle_ent=?, numero_ent=?, interior_ent=?, colonia_ent=?, ciudad_ent=?, estado_ent=?,
						cp_ent=?, telefono_ent=?, email_ent=?, fecha_entrega_ent='', hora_entrega_r1=?, hora_entrega_r2=?, forma_entrega_ent=?, det_forma_entrega=?,
						referencia_ent=?, estatus=1 WHERE identregas=?", 'sssssssssssssssi', array_merge($valores, array($identrega)));
				} else {
					$identrega=$this->ejecutar("INSERT INTO dir_entregas (idcliente_ent, contacto_ent, calle_ent, numero_ent, interior_ent, colonia_ent, ciudad_ent,
						estado_ent, cp_ent, telefono_ent, email_ent, fecha_entrega_ent, hora_entrega_r1, hora_entrega_r2, forma_entrega_ent, det_forma_entrega,
						referencia_ent, estatus) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, 1)", 'isssssssssssssss', array_merge(array($idcliente), $valores));
				}
			}

			//Números: la misma regla que la captura anterior (cuenta + 1; en AJM + 3), saltando uno ya usado
			$fila=$this->filas("SELECT COUNT(idpg_pedidos) AS n FROM pg_pedidos WHERE estatus2=1");
			$no_control=(int)$fila[0]['n']+1;
			while ($this->filas("SELECT idpg_pedidos FROM pg_pedidos WHERE no_control=? LIMIT 1", 's', array((string)$no_control))) {
				$no_control++;
			}
			$lugar=(string)$usuario['lugar'];
			$fila=$this->filas("SELECT COUNT(p.no_pedido) AS n FROM pg_pedidos p INNER JOIN usuario u ON p.idusuario=u.idusuario WHERE p.no_pedido>0 AND u.lugar=?",
				's', array($lugar));
			$no_pedido=(int)$fila[0]['n']+($lugar=='AJM' ? 3 : 1);
			while ($this->filas("SELECT p.idpg_pedidos FROM pg_pedidos p INNER JOIN usuario u ON p.idusuario=u.idusuario WHERE p.no_pedido=? AND u.lugar=? LIMIT 1",
				'ss', array((string)$no_pedido, $lugar))) {
				$no_pedido++;
			}

			//Productos: precio del catálogo; el catálogo se actualiza como en la captura anterior
			$lineas=array();
			$cantidad_total=0;
			foreach ($p['productos'] as $l) {
				$lineas[]=$this->producto_linea($l);
				$cantidad_total+=$l['cantidad'];
			}

			//Pedido
			$d=$tipo==4 ? array('asesor'=>'', 'levanto'=>'', 'medio'=>'', 'lab'=>'', 'autorizacion'=>'', 'reglamentos'=>'No aplicables', 'condiciones'=>'',
				'factura'=>'', 'otros'=>'', 'metodo_pago'=>'', 'forma_pago'=>'', 'uso_cfdi'=>'', 'fecha_envio_enlace'=>'') : $p['detalle'];
			$enlace=($d['fecha_envio_enlace']!=='' ? $d['fecha_envio_enlace'] : substr($ahora, 0, 10)).substr($ahora, 10);
			$empaque=$tipo==4 ? '' : $p['empaque'];
			$idpedido=$this->ejecutar("INSERT INTO pg_pedidos (fecha_activacion, fecha_pedido, estatus, estatus2, tipo, idcliente, no_pedido, condiciones,
					no_control, asesor, levanto_pedido, cliente_nuevo, medio, lab, autorizacion, id_entrega, fecha_entrega, hora_entrega, hora_entrega2, forma_entrega,
					det_forma_ent, idfacturacion, reglamentos, empaque, metodo_pago, forma_pago, uso_cfdi, fecha_envio_enlace, salida, factura, otros, firma_cliente,
					firma_prod, reviso, observaciones, idusuario, aplicar_iva, cant_prod_pedido)
				VALUES (?, ?, 'Control PG', 1, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 0, '', ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, '', ?, ?, '', '', '', ?, ?, 'Si', ?)",
				'ssii'.str_repeat('s', 22).'i',
				array($activacion, $ahora, $tipo, $idcliente, (string)$no_pedido, $d['condiciones'], (string)$no_control, $d['asesor'], $d['levanto'],
					$d['medio'], $d['lab'], $d['autorizacion'], $e['hora1'], $e['hora2'], $e['forma'], $e['detalle'], $d['reglamentos'], $empaque,
					$d['metodo_pago'], $d['forma_pago'], $d['uso_cfdi'], $enlace, $d['factura'], $d['otros'], $p['observaciones'], (string)$usuario['idusuario'],
					$cantidad_total));
			if ($idpedido<=0) {
				throw new Exception('No se obtuvo el id del pedido.');
			}

			//Número de pedido del cliente (en existencias la anterior dejaba el cliente vacío y el número en 1)
			if ($tipo==4) {
				$this->ejecutar("INSERT INTO clientes_detalle (idcliente, idpedido, num_ped_cli) VALUES (NULL, ?, 1)", 'i', array($idpedido));
			} else {
				$fila=$this->filas("SELECT IFNULL(MAX(num_ped_cli), 0) AS n FROM clientes_detalle WHERE idcliente=?", 'i', array($idcliente));
				$this->ejecutar("INSERT INTO clientes_detalle (idcliente, idpedido, num_ped_cli) VALUES (?, ?, ?)", 'iii',
					array($idcliente, $idpedido, (int)$fila[0]['n']+1));
			}

			foreach ($lineas as $l) {
				$this->ejecutar("INSERT INTO pg_detalle_pedidos (idpg_pedidos, idproducto, cantidad, unidad, codigo, medida, descripcion, precio, descuento, importe,
						entregados, entregados2, estatus, observacion) VALUES (?, ?, ?, 'Pza.', ?, ?, ?, ?, 0, ?, 0, 0, '', ?)",
					'iiisssdds', array($idpedido, $l['idproducto'], $l['cantidad'], $l['codigo'], $l['medida'], $l['descripcion'], $l['precio'], $l['importe'],
						$l['observacion']));
			}

			//Copias de las direcciones tal como quedaron (lo que el pedido conserva aunque el cliente las cambie después)
			$id_ent_esp=$this->ejecutar("INSERT INTO dir_entregas_esp (idpedido, identrega_referencia, contacto_ent, calle_ent, numero_ent, interior_ent, colonia_ent,
					ciudad_ent, estado_ent, cp_ent, telefono_ent, email_ent, fecha_entrega_ent, hora_entrega_r1, hora_entrega_r2, forma_entrega_ent, det_forma_entrega,
					referencia_ent)
				SELECT ?, identregas, contacto_ent, calle_ent, numero_ent, interior_ent, colonia_ent, ciudad_ent, estado_ent, cp_ent, telefono_ent, email_ent,
					fecha_entrega_ent, hora_entrega_r1, hora_entrega_r2, forma_entrega_ent, det_forma_entrega, referencia_ent FROM dir_entregas WHERE identregas=?",
				'ii', array($idpedido, $identrega));
			$id_fac_esp=$this->ejecutar("INSERT INTO dir_facturacion_esp (idpedido, idfacturacion_referencia, razon_fac, rfc_fac, calle_fac, numero_fac, interior_fac,
					colonia_fac, ciudad_fac, estado_fac, cp_fac, telefono_fac, email_fac)
				SELECT ?, iddir_facturacion, razon_fac, rfc_fac, calle_fac, numero_fac, interior_fac, colonia_fac, ciudad_fac, estado_fac, cp_fac, telefono_fac, email_fac
				FROM dir_facturacion WHERE iddir_facturacion=?", 'ii', array($idpedido, $idfacturacion));
			if ($id_ent_esp<=0 || $id_fac_esp<=0) {
				throw new ErrorCaptura('No se encontraron las direcciones de entrega o facturación. Revíselas e intente de nuevo.');
			}
			$this->ejecutar("UPDATE pg_pedidos SET id_entrega=?, idfacturacion=? WHERE idpg_pedidos=?", 'iii', array($id_ent_esp, $id_fac_esp, $idpedido));

			if ($tipo!=4 && $p['sin_factura']) {
				$this->ejecutar("INSERT INTO documentos (idpedido, nombre, tipo) VALUES (?, ?, '1')", 'is', array($idpedido, self::DOCUMENTO_SIN_FACTURA));
			}

			//Documentos: a files/<pedido>/ con las mismas reglas de siempre (config/subida_documentos.php)
			if (!empty($p['documentos'])) {
				$carpeta_creada=!is_dir(__DIR__.'/../files/'.$idpedido);
				foreach ($p['documentos'] as $campo) {
					$doc=self::$documentos[$campo];
					$subida=subida_guardar($campo, (string)$idpedido, $doc['prefijo']);
					if (!$subida['ok']) {
						throw new ErrorCaptura($doc['nombre'].': '.$subida['message']);
					}
					$archivos[]=$subida['ruta'];
					$this->ejecutar("INSERT INTO documentos (idpedido, nombre, tipo) VALUES (?, ?, ?)", 'iss', array($idpedido, $subida['nombre'], $doc['tipo']));
				}
			}

			//Sin el modo de excepciones de mysqli (PHP 7.4), commit solo devuelve false: no se puede dar el pedido por guardado
			if (!$conexion->commit()) {
				throw new Exception('No se pudo confirmar la transacción: '.$conexion->error);
			}
		} catch (Throwable $ex) {
			$conexion->rollback();
			foreach ($archivos as $ruta) {
				@unlink($ruta);
			}
			if ($carpeta_creada && isset($idpedido) && $idpedido>0) {
				@rmdir(__DIR__.'/../files/'.$idpedido);
			}
			$conexion->query("SELECT RELEASE_LOCK(CONCAT('pgmanage_pedido_numero_', DATABASE()))");
			throw $ex;
		}
		$conexion->query("SELECT RELEASE_LOCK(CONCAT('pgmanage_pedido_numero_', DATABASE()))");
		return array('idpedido'=>$idpedido, 'no_control'=>$no_control, 'no_pedido'=>$no_pedido);
	}

	//Línea de pedido: liga el producto del catálogo como la captura anterior (crea el producto si no existía, con precio
	//0, y copia código, nombre, color y medida de la clasificación) y toma el precio del producto
	private function producto_linea($l)
	{
		$c=$this->filas("SELECT pc.idproductos_clasif, IFNULL(pc.idproductos, 0) AS idproductos, pc.idtipo, pc.idcolor, pc.idtamano, pc.codigo_match, pc.descripcion,
				IFNULL((SELECT nombre FROM prod_color WHERE idprod_color=pc.idcolor), '') AS color,
				IFNULL((SELECT nombre FROM prod_tamano WHERE idprod_tamano=pc.idtamano), '') AS tamano
			FROM productos_clasif pc WHERE pc.idproductos_clasif=? AND pc.estatus=1", 'i', array($l['id']));
		if (!$c) {
			$x=$this->filas("SELECT codigo_match FROM productos_clasif WHERE idproductos_clasif=?", 'i', array($l['id']));
			throw new ErrorCaptura('El producto '.($x ? '«'.trim((string)$x[0]['codigo_match']).'» ' : '').'ya no está activo en el catálogo. Quítelo del pedido para continuar.');
		}
		$c=$c[0];
		$idproducto=(int)$c['idproductos'];
		if ($idproducto>0 && !$this->filas("SELECT idproducto FROM productos WHERE idproducto=?", 'i', array($idproducto))) {
			$idproducto=0;
		}
		if ($idproducto<=0) {
			$idproducto=$this->ejecutar("INSERT INTO productos (idmuebles_fam, codigo, nombre, color, medida, precio_total) VALUES (?, ?, ?, ?, ?, 0)",
				'issss', array((int)$c['idtipo'], mb_substr(trim((string)$c['codigo_match']), 0, 20), mb_substr(trim((string)$c['descripcion']), 0, 100),
					(string)$c['idcolor'], (string)$c['idtamano']));
			$this->ejecutar("UPDATE productos_clasif SET idproductos=? WHERE idproductos_clasif=?", 'ii', array($idproducto, (int)$c['idproductos_clasif']));
		}
		$codigo=mb_substr(trim((string)$c['codigo_match']), 0, 20);
		$nombre=mb_substr(trim((string)$c['descripcion']), 0, 100);
		$this->ejecutar("UPDATE productos SET idmuebles_fam=?, codigo=?, nombre=?, color=?, medida=? WHERE idproducto=?", 'issssi',
			array((int)$c['idtipo'], $codigo, $nombre, mb_substr((string)$c['color'], 0, 50), (string)$c['tamano'], $idproducto));
		$prod=$this->filas("SELECT codigo, medida, nombre, IFNULL(precio_total, 0) AS precio FROM productos WHERE idproducto=?", 'i', array($idproducto));
		$prod=$prod[0];
		$precio=round((float)$prod['precio'], 2);
		return array('idproducto'=>$idproducto, 'cantidad'=>$l['cantidad'], 'codigo'=>(string)$prod['codigo'], 'medida'=>(string)$prod['medida'],
			'descripcion'=>$l['descripcion']!=='' ? $l['descripcion'] : (string)$prod['nombre'], 'precio'=>$precio, 'importe'=>round($precio*$l['cantidad'], 2),
			'observacion'=>$l['observacion']!=='' ? $l['observacion'] : null);
	}
}
?>
