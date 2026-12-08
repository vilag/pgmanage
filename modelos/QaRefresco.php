<?php
//Refresco de la base de QA con una copia de producción (módulo qa_refresco.php, solo para developers).
//
//Protecciones:
// - Solo funciona con config/entorno_qa.php (no se sube a git ni a producción).
// - El destino debe ser exactamente la base de QA configurada y la misma a la que está conectado el sistema.
// - Al origen (producción) solo se le permiten consultas SELECT y SHOW, y la sesión se abre en solo lectura.
// - Antes de copiar se respalda QA completa en un archivo fuera de la carpeta pública.
// - Las cuentas developer de QA se conservan y las contraseñas copiadas de producción se reemplazan.
//
//El trabajo avanza por pasos cortos (un paso por petición AJAX) para no chocar con el tiempo máximo de
//PHP ni con el límite de conexiones por hora. El estado se guarda en la tabla qa_refresco.
require_once __DIR__."/../config/Conexion.php";

Class QaRefresco
{
	const SEGUNDOS_POR_PASO=12;
	const FILAS_POR_TRAMO=2000;
	const BYTES_POR_INSERT=524288;
	//Tabla de control del módulo: nunca se respalda ni se sobrescribe
	const TABLA_PROPIA='qa_refresco';
	//Tablas con datos de usuario que se guardan de las cuentas developer y se reponen después de copiar
	//admin_totp: el código de verificación del panel de administración de QA está cifrado con la llave de QA; el de
	//producción no serviría aquí, así que se conserva el de QA
	const TABLAS_CUENTA=array('usuario', 'usuario_permiso', 'usuario_categoria', 'usuario_acceso_vista', 'usuario_menu_pref', 'admin_totp');

	private $config=null;
	private $origen=null;
	private $destino=null;

	public function __construct()
	{

	}

	public static function ruta_config()
	{
		return __DIR__.'/../config/entorno_qa.php';
	}

	//Configuración de config/entorno_qa.php, o false si no existe (módulo desactivado)
	public function config()
	{
		if ($this->config===null) {
			$this->config=false;
			if (file_exists(self::ruta_config())) {
				$c=include self::ruta_config();
				if (is_array($c)) {
					$this->config=$c;
				}
			}
		}
		return $this->config;
	}

	// ---------------------------------------------------------------- conexiones

	//Nombre de tabla o columna entre comillas invertidas
	public static function id($nombre)
	{
		return '`'.str_replace('`', '``', $nombre).'`';
	}

	//Conexión propia a QA (la de config/global.php) en utf8mb4 para copiar sin perder caracteres
	private function destino()
	{
		if ($this->destino===null) {
			try {
				$m=new mysqli(DB_HOST, DB_USERNAME, DB_PASSWORD, DB_NAME);
			} catch (Throwable $e) {
				throw new Exception('No se pudo conectar a QA: '.$e->getMessage());
			}
			if ($m->connect_errno) {
				throw new Exception('No se pudo conectar a QA: '.$m->connect_error);
			}
			$m->set_charset('utf8mb4');
			$this->destino=$m;
		}
		return $this->destino;
	}

	private function consulta_destino($sql)
	{
		$r=$this->destino()->query($sql);
		if ($r===false) {
			throw new Exception('Error en QA: '.$this->destino()->error);
		}
		return $r;
	}

	private function conectar_origen()
	{
		if ($this->origen!==null) {
			return $this->origen;
		}
		$c=$this->config();
		$o=$c['origen'];
		try {
			$m=new mysqli($o['host'], $o['usuario'], $o['clave'], $o['base'], isset($o['puerto']) ? (int)$o['puerto'] : 3306);
		} catch (Throwable $e) {
			throw new Exception('No se pudo conectar a producción: '.$e->getMessage());
		}
		if ($m->connect_errno) {
			throw new Exception('No se pudo conectar a producción: '.$m->connect_error);
		}
		$m->set_charset('utf8mb4');
		//Segunda protección (la primera es consulta_origen): el servidor rechaza escrituras en esta sesión.
		//Si no se puede activar, no se continúa (en PHP 7.4 el error no lanzaría excepción por sí solo).
		$solo_lectura=false;
		try {
			$solo_lectura=$m->query("SET SESSION TRANSACTION READ ONLY")!==false;
		} catch (Throwable $e) {
		}
		if (!$solo_lectura) {
			$m->close();
			throw new Exception('No se pudo abrir la sesión de producción en modo solo lectura; por seguridad no se continúa.');
		}
		$this->origen=$m;
		return $m;
	}

	//ÚNICA forma de consultar producción: solo SELECT y SHOW (y nunca SELECT ... INTO, que escribe archivos)
	private function consulta_origen($sql)
	{
		if (!preg_match('/^\s*(SELECT|SHOW)\s/i', $sql) || preg_match('/\bINTO\s+(OUTFILE|DUMPFILE|@)/i', $sql)) {
			throw new Exception('Consulta no permitida en producción (solo lectura).');
		}
		$r=$this->conectar_origen()->query($sql);
		if ($r===false) {
			throw new Exception('Error leyendo producción: '.$this->conectar_origen()->error);
		}
		return $r;
	}

	// ---------------------------------------------------------------- verificaciones

	private function carpeta_publica()
	{
		$raiz=isset($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT']!='' ? $_SERVER['DOCUMENT_ROOT'] : dirname(__DIR__);
		$real=realpath($raiz);
		return $real ? $real : $raiz;
	}

	//Carpeta de respaldos: existe (o se crea), se puede escribir y está fuera de la carpeta pública
	private function revisar_carpeta_respaldos()
	{
		$c=$this->config();
		$carpeta=isset($c['carpeta_respaldos']) ? rtrim($c['carpeta_respaldos'], '/\\') : '';
		if ($carpeta=='') {
			return 'No se configuró carpeta_respaldos.';
		}
		if (!is_dir($carpeta) && !@mkdir($carpeta, 0700, true)) {
			return 'No se pudo crear la carpeta de respaldos '.$carpeta.'.';
		}
		if (!is_writable($carpeta)) {
			return 'No se puede escribir en la carpeta de respaldos '.$carpeta.'.';
		}
		$real=realpath($carpeta);
		$publica=$this->carpeta_publica();
		if ($real && strpos($real.DIRECTORY_SEPARATOR, $publica.DIRECTORY_SEPARATOR)===0) {
			return 'La carpeta de respaldos está dentro de la carpeta pública del sitio ('.$publica.'): los respaldos se podrían descargar desde internet.';
		}
		return '';
	}

	//Lista de verificaciones: array(array('texto'=>..., 'ok'=>true|false, 'bloquea'=>bool, 'detalle'=>...))
	//Con $probar_origen se conecta a producción (solo lectura) y revisa permisos, objetos y tamaño.
	//Con $para_restaurar no se exige producción: restaurar un respaldo solo usa QA.
	public function verificaciones($probar_origen=false, $para_restaurar=false)
	{
		$v=array();
		$agregar=function($texto, $ok, $bloquea, $detalle='') use (&$v) {
			$v[]=array('texto'=>$texto, 'ok'=>$ok, 'bloquea'=>$bloquea && !$ok, 'detalle'=>$detalle);
		};

		$c=$this->config();
		$agregar('Archivo config/entorno_qa.php presente', $c!==false, true,
			$c===false ? 'El módulo está desactivado. Copie config/entorno_qa.ejemplo.php como config/entorno_qa.php (solo en QA).' : '');
		if ($c===false) {
			return $v;
		}

		$destino_base=isset($c['destino_base']) ? $c['destino_base'] : '';
		$agregar('La base del sistema es la base de QA configurada', $destino_base!='' && $destino_base===DB_NAME, true,
			'Sistema conectado a "'.DB_NAME.'"; configurada como QA: "'.$destino_base.'".');
		$agregar('El nombre de la base destino indica que es de QA', stripos($destino_base, 'qa')!==false, true,
			'Por seguridad, el destino debe llevar "qa" en el nombre.');

		$base_real='';
		try {
			$r=$this->consulta_destino("SELECT DATABASE()");
			$base_real=(string)$r->fetch_row()[0];
		} catch (Throwable $e) {
		}
		$agregar('La conexión activa apunta a la base de QA', $base_real===$destino_base && $base_real!='', true,
			'Conexión actual: "'.$base_real.'".');

		$o=isset($c['origen']) && is_array($c['origen']) ? $c['origen'] : array();
		$origen_ok=!empty($o['host']) && !empty($o['usuario']) && !empty($o['base']);
		if (!$para_restaurar) {
			$agregar('Datos de producción (origen) configurados', $origen_ok, true,
				$origen_ok ? 'Servidor '.$o['host'].', base "'.$o['base'].'", usuario "'.$o['usuario'].'".' : 'Falta llenar host, usuario, clave y base en config/entorno_qa.php.');
			$agregar('Origen y destino son bases distintas', !$origen_ok || $o['base']!==$destino_base, true,
				'El origen no puede ser la misma base que QA.');
		}

		$carpeta=$this->revisar_carpeta_respaldos();
		$agregar('Carpeta de respaldos válida y fuera de la carpeta pública', $carpeta=='', true, $carpeta);
		$agregar('Compresión disponible para el respaldo (zlib)', function_exists('gzopen'), false,
			function_exists('gzopen') ? '' : 'El respaldo se guardará sin comprimir.');

		$activo=null;
		try {
			$activo=$this->trabajo_activo();
		} catch (Throwable $e) {
			$agregar('Tabla de control qa_refresco', false, true, 'Falta ejecutar sql/solo_qa/2026_10_29_qa_refresco.sql en QA.');
		}
		$agregar('No hay otro refresco o restauración en curso', $activo===null, true,
			$activo ? 'Trabajo #'.$activo['idqa_refresco'].' iniciado el '.$activo['fecha_inicio'].'.' : '');

		if ($probar_origen && $origen_ok) {
			try {
				$this->conectar_origen();
				$version=(string)$this->consulta_origen("SELECT VERSION()")->fetch_row()[0];
				$agregar('Conexión a producción', true, true, 'Versión del servidor: '.$version.'.');

				$r=$this->consulta_origen("SHOW GRANTS FOR CURRENT_USER()");
				$permisos=array();
				while ($fila=$r->fetch_row()) {
					$permisos[]=$fila[0];
				}
				$escritura=preg_match('/\b(ALL PRIVILEGES|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|INDEX|REFERENCES|TRIGGER|EVENT|EXECUTE)\b/i', implode(' ', $permisos));
				$agregar('El usuario de producción solo puede leer', !$escritura, false,
					$escritura ? 'El usuario también puede escribir. El módulo nunca escribe en producción (solo SELECT/SHOW y sesión de solo lectura), pero es más seguro un usuario solo de lectura. Se pedirá confirmación adicional.' : 'Solo lectura.');

				$base=$this->conectar_origen()->real_escape_string($o['base']);
				$objetos=(int)$this->consulta_origen("SELECT (SELECT COUNT(*) FROM information_schema.views WHERE table_schema='$base')
					+ (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$base')
					+ (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema='$base')")->fetch_row()[0];
				$agregar('Producción no tiene vistas, triggers ni procedimientos (no se copian)', $objetos==0, true,
					$objetos ? $objetos.' objetos que este módulo no sabe copiar.' : '');

				$t=$this->consulta_origen("SELECT COUNT(*), SUM(table_rows), ROUND(SUM(data_length+index_length)/1024/1024,1),
					SUM(engine<>'InnoDB') FROM information_schema.tables WHERE table_schema='$base' AND table_type='BASE TABLE'")->fetch_row();
				$agregar('Tablas de producción', true, false, (int)$t[0].' tablas, ~'.(int)$t[1].' filas, '.$t[2].' MB.');
				$agregar('Todas las tablas de producción son InnoDB (copia consistente por tabla)', (int)$t[3]==0, false,
					(int)$t[3] ? (int)$t[3].' tablas no son InnoDB.' : '');
			} catch (Throwable $e) {
				$agregar('Conexión a producción', false, true, $e->getMessage());
			}
		}
		return $v;
	}

	public static function hay_bloqueos($verificaciones)
	{
		foreach ($verificaciones as $x) {
			if ($x['bloquea']) {
				return true;
			}
		}
		return false;
	}

	public static function origen_puede_escribir($verificaciones)
	{
		foreach ($verificaciones as $x) {
			if ($x['texto']=='El usuario de producción solo puede leer' && !$x['ok']) {
				return true;
			}
		}
		return false;
	}

	// ---------------------------------------------------------------- trabajos (tabla qa_refresco)

	public function trabajo_activo()
	{
		$r=$this->consulta_destino("SELECT * FROM qa_refresco WHERE estado='en_curso' ORDER BY idqa_refresco DESC LIMIT 1");
		$fila=$r->fetch_assoc();
		return $fila ? $fila : null;
	}

	public function trabajo($id)
	{
		$id=(int)$id;
		$r=$this->consulta_destino("SELECT * FROM qa_refresco WHERE idqa_refresco='$id'");
		$fila=$r->fetch_assoc();
		return $fila ? $fila : null;
	}

	public function historial()
	{
		$r=$this->consulta_destino("SELECT q.idqa_refresco, q.tipo, q.estado, q.fase, q.progreso, q.fecha_inicio, q.fecha_fin, q.origen,
				q.archivo_respaldo, q.idusuario
			FROM qa_refresco q ORDER BY q.idqa_refresco DESC LIMIT 15");
		$filas=array();
		while ($f=$r->fetch_assoc()) {
			$filas[]=$f;
		}
		return $filas;
	}

	private function guardar_trabajo($id, $estado, $fase, $progreso, $datos, $lineas, $fin=false)
	{
		$m=$this->destino();
		$datos_json=$m->real_escape_string(json_encode($datos));
		$texto=$lineas ? $m->real_escape_string(implode("\n", $lineas)."\n") : '';
		$this->consulta_destino("UPDATE qa_refresco SET estado='".$m->real_escape_string($estado)."', fase='".$m->real_escape_string($fase)."',
			progreso='".(int)$progreso."', datos='$datos_json', bitacora=CONCAT(IFNULL(bitacora,''), '$texto'),
			fecha_actualizacion=".self::ahora().($fin ? ", fecha_fin=".self::ahora() : "")." WHERE idqa_refresco='".(int)$id."'");
	}

	//Hora local de PHP (config/zona_horaria.php) en lugar de NOW(): las conexiones de este modelo se quedan con la zona
	//horaria del servidor para que las columnas TIMESTAMP se copien de producción a QA sin moverse
	private static function ahora()
	{
		return "'".date('Y-m-d H:i:s')."'";
	}

	private static function linea($texto)
	{
		return '['.date('Y-m-d H:i:s').'] '.$texto;
	}

	//IDs de las cuentas developer de QA
	private function ids_developers()
	{
		$ids=array();
		$r=$this->consulta_destino("SELECT uc.idusuario FROM usuario_categoria uc
			INNER JOIN categoria_usuario c ON c.idcategoria_usuario=uc.idcategoria_usuario WHERE c.clave='developer'");
		while ($f=$r->fetch_row()) {
			$ids[]=(int)$f[0];
		}
		return $ids;
	}

	private function tablas($en_origen)
	{
		$r=$en_origen ? $this->consulta_origen("SHOW FULL TABLES WHERE Table_type='BASE TABLE'") : $this->consulta_destino("SHOW FULL TABLES WHERE Table_type='BASE TABLE'");
		$t=array();
		while ($f=$r->fetch_row()) {
			if ($f[0]!==self::TABLA_PROPIA) {
				$t[]=$f[0];
			}
		}
		return $t;
	}

	//Inicia un refresco: valida todo, guarda las cuentas developer y prepara el plan. Devuelve el id.
	public function iniciar($idusuario, $confirmacion, $acepta_origen_escribe, $ip)
	{
		$v=$this->verificaciones(true);
		if (self::hay_bloqueos($v)) {
			throw new Exception('Hay verificaciones que bloquean el refresco. Revise la lista.');
		}
		$c=$this->config();
		if ($confirmacion!==$c['destino_base']) {
			throw new Exception('Para confirmar debe escribir exactamente el nombre de la base de QA.');
		}
		if (self::origen_puede_escribir($v) && !$acepta_origen_escribe) {
			throw new Exception('El usuario de producción puede escribir: confirme que lo entiende o use un usuario de solo lectura.');
		}

		$developers=$this->ids_developers();
		if (!in_array((int)$idusuario, $developers)) {
			throw new Exception('Solo un developer puede refrescar QA.');
		}

		//Copia de las cuentas developer para reponerlas después (producción no las tiene)
		$cuentas=array();
		$tablas_qa=$this->tablas(false);
		foreach (self::TABLAS_CUENTA as $tabla) {
			if (!in_array($tabla, $tablas_qa)) {
				continue;
			}
			$r=$this->consulta_destino("SELECT * FROM ".self::id($tabla)." WHERE idusuario IN (".implode(',', $developers).")");
			$cuentas[$tabla]=array();
			while ($f=$r->fetch_assoc()) {
				$cuentas[$tabla][]=$f;
			}
		}

		$extension=function_exists('gzopen') ? '.sql.gz' : '.sql';
		$archivo=rtrim($c['carpeta_respaldos'], '/\\').DIRECTORY_SEPARATOR.'respaldo_'.preg_replace('/[^A-Za-z0-9_]/', '_', $c['destino_base']).'_'.date('Ymd_His').$extension;

		$datos=array(
			'fase'=>'respaldo', 'i'=>0, 'offset'=>0,
			'tablas_respaldo'=>$tablas_qa,
			'tablas_copia'=>$this->tablas(true),
			'copiadas'=>array(),
			'developers'=>$developers,
			'cuentas'=>$cuentas,
			'archivo'=>$archivo,
			'advertencias'=>0
		);

		$m=$this->destino();
		$o=$c['origen'];
		$this->consulta_destino("INSERT INTO qa_refresco (tipo, estado, fase, progreso, idusuario, ip, fecha_inicio, fecha_actualizacion, origen, destino, archivo_respaldo, datos, bitacora)
			VALUES ('refresco', 'en_curso', 'respaldo', 0, '".(int)$idusuario."', '".$m->real_escape_string(substr($ip, 0, 45))."', ".self::ahora().", ".self::ahora().",
			'".$m->real_escape_string($o['host'].' / '.$o['base'])."', '".$m->real_escape_string($c['destino_base'])."',
			'".$m->real_escape_string($archivo)."', '".$m->real_escape_string(json_encode($datos))."',
			'".$m->real_escape_string(self::linea('Refresco iniciado. Respaldo de QA en '.$archivo.'. Cuentas developer conservadas: '.implode(', ', $developers).'.')."\n")."')");
		return (int)$m->insert_id;
	}

	//Inicia la restauración de un respaldo (archivo de la carpeta de respaldos)
	public function iniciar_restauracion($idusuario, $archivo, $confirmacion, $ip)
	{
		$v=$this->verificaciones(false, true);
		if (self::hay_bloqueos($v)) {
			throw new Exception('Hay verificaciones que bloquean la restauración. Revise la lista.');
		}
		$c=$this->config();
		if ($confirmacion!==$c['destino_base']) {
			throw new Exception('Para confirmar debe escribir exactamente el nombre de la base de QA.');
		}
		$ruta=$this->ruta_respaldo($archivo);
		if (!$ruta) {
			throw new Exception('El respaldo no existe.');
		}
		//Tamaño descomprimido, para mostrar el avance (la posición de lectura es sobre el contenido descomprimido)
		$tamano=filesize($ruta);
		if (substr($ruta, -3)=='.gz') {
			$tamano=0;
			$h=gzopen($ruta, 'rb');
			while (!gzeof($h)) {
				$tamano+=strlen(gzread($h, 1048576));
			}
			gzclose($h);
		}
		//Tablas que tenía QA al respaldar (encabezado "-- TABLAS:"); null en respaldos sin esa línea
		$tablas=null;
		$archivo=$this->abrir_archivo($ruta, 'rb');
		for ($n=0; $n<5; $n++) {
			$linea=$archivo['gz'] ? gzgets($archivo['h']) : fgets($archivo['h']);
			if ($linea===false) {
				break;
			}
			if (strpos($linea, '-- TABLAS: ')===0) {
				$tablas=array_values(array_filter(explode(',', trim(substr($linea, 11)))));
				break;
			}
		}
		$this->cerrar_archivo($archivo);

		$datos=array('fase'=>'restaurar', 'archivo'=>$ruta, 'posicion'=>0, 'sentencias'=>0, 'tamano'=>$tamano, 'advertencias'=>0, 'tablas_respaldo'=>$tablas);
		$m=$this->destino();
		$this->consulta_destino("INSERT INTO qa_refresco (tipo, estado, fase, progreso, idusuario, ip, fecha_inicio, fecha_actualizacion, origen, destino, archivo_respaldo, datos, bitacora)
			VALUES ('restauracion', 'en_curso', 'restaurar', 0, '".(int)$idusuario."', '".$m->real_escape_string(substr($ip, 0, 45))."', ".self::ahora().", ".self::ahora().",
			'".$m->real_escape_string(basename($ruta))."', '".$m->real_escape_string($c['destino_base'])."', '".$m->real_escape_string($ruta)."',
			'".$m->real_escape_string(json_encode($datos))."', '".$m->real_escape_string(self::linea('Restauración iniciada desde '.basename($ruta).'.')."\n")."')");
		return (int)$m->insert_id;
	}

	public function cancelar($id)
	{
		$t=$this->trabajo($id);
		if (!$t || $t['estado']!='en_curso') {
			return false;
		}
		$datos=json_decode($t['datos'], true);
		$lineas=array(self::linea('Cancelado por el usuario. QA puede quedar incompleta: restaure el respaldo si es necesario.'));
		$this->reponer_cuentas_si_falta($datos, $lineas);
		$this->guardar_trabajo($id, 'cancelado', $t['fase'], $t['progreso'], $datos, $lineas, true);
		return true;
	}

	//Si un refresco se interrumpe después de empezar a copiar y antes de reponer las cuentas developer,
	//las repone (para que el developer pueda volver a entrar y restaurar el respaldo) y borra su copia.
	private function reponer_cuentas_si_falta(&$datos, &$lineas)
	{
		if (empty($datos['cuentas'])) {
			return;
		}
		if (in_array($datos['fase'], array('copia', 'scripts'))) {
			try {
				$this->preparar_sesion_destino();
				$fase=$datos['fase'];
				$this->paso_cuentas($datos, $lineas);
				$datos['fase']=$fase;
			} catch (Throwable $e) {
				$lineas[]=self::linea('No se pudieron reponer las cuentas developer: '.$e->getMessage());
			}
		}
		$datos['cuentas']=array();
	}

	// ---------------------------------------------------------------- paso

	//Avanza el trabajo unos segundos. Devuelve array('estado','fase','progreso','lineas'[, 'ocupado'])
	//Un candado por trabajo evita que dos pestañas avancen el mismo trabajo a la vez: la segunda recibe
	//'ocupado' y vuelve a intentar.
	public function paso($id)
	{
		$candado="'qa_refresco_".(int)$id."'";
		$libre=(int)$this->consulta_destino("SELECT GET_LOCK($candado, 0)")->fetch_row()[0];
		if ($libre!==1) {
			$t=$this->trabajo($id);
			return array('estado'=>$t ? $t['estado'] : 'error', 'fase'=>$t ? $t['fase'] : '', 'progreso'=>$t ? (int)$t['progreso'] : 0,
				'lineas'=>array(), 'ocupado'=>true);
		}
		try {
			return $this->paso_con_candado($id);
		} finally {
			try {
				$this->consulta_destino("SELECT RELEASE_LOCK($candado)");
			} catch (Throwable $e) {
			}
		}
	}

	private function paso_con_candado($id)
	{
		@set_time_limit(300);
		$t=$this->trabajo($id);
		if (!$t) {
			throw new Exception('El trabajo no existe.');
		}
		if ($t['estado']!='en_curso') {
			return array('estado'=>$t['estado'], 'fase'=>$t['fase'], 'progreso'=>(int)$t['progreso'], 'lineas'=>array());
		}

		$datos=json_decode($t['datos'], true);
		$lineas=array();
		$limite=microtime(true)+self::SEGUNDOS_POR_PASO;
		$estado='en_curso';

		try {
			$this->preparar_sesion_destino();
			while (microtime(true)<$limite && $estado=='en_curso') {
				switch ($datos['fase']) {
					case 'respaldo':
						$this->paso_respaldo($datos, $lineas, $limite);
						break;
					case 'copia':
						$this->paso_copia($datos, $lineas, $limite);
						break;
					case 'scripts':
						$this->paso_scripts($datos, $lineas);
						break;
					case 'cuentas':
						$this->paso_cuentas($datos, $lineas);
						break;
					case 'claves':
						$this->paso_claves($datos, $lineas);
						break;
					case 'verificar':
						$this->paso_verificar($datos, $lineas, $limite);
						break;
					case 'restaurar':
						$this->paso_restaurar($datos, $lineas, $limite);
						break;
					case 'fin':
						$estado=$datos['advertencias'] ? 'con_advertencias' : 'terminado';
						$lineas[]=self::linea($t['tipo']=='refresco'
							? 'Refresco terminado'.($datos['advertencias'] ? ' con '.$datos['advertencias'].' advertencia(s).' : ' sin advertencias.')
							: 'Restauración terminada'.($datos['advertencias'] ? ' con '.$datos['advertencias'].' advertencia(s).' : '.'));
						if ($t['tipo']=='refresco') {
							$this->limpiar_respaldos_viejos($lineas);
						}
						break;
				}
			}
		} catch (Throwable $e) {
			$estado='error';
			$lineas[]=self::linea('ERROR en la fase "'.$datos['fase'].'": '.$e->getMessage());
			if ($t['tipo']=='refresco' && $datos['fase']!='respaldo') {
				$lineas[]=self::linea('QA puede haber quedado incompleta. Restaure el respaldo '.basename($datos['archivo']).' desde esta misma pantalla.');
			}
			if ($t['tipo']=='refresco') {
				$this->reponer_cuentas_si_falta($datos, $lineas);
			}
		}

		$progreso=$this->calcular_progreso($t['tipo'], $datos, $estado);
		$this->guardar_trabajo($id, $estado, $datos['fase'], $progreso, $datos, $lineas, $estado!='en_curso');
		return array('estado'=>$estado, 'fase'=>$datos['fase'], 'progreso'=>$progreso, 'lineas'=>$lineas);
	}

	private function preparar_sesion_destino()
	{
		$this->consulta_destino("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'");
		$this->consulta_destino("SET SESSION FOREIGN_KEY_CHECKS=0");
		$this->consulta_destino("SET SESSION UNIQUE_CHECKS=0");
	}

	private function calcular_progreso($tipo, $datos, $estado)
	{
		if ($estado=='terminado' || $estado=='con_advertencias') {
			return 100;
		}
		if ($tipo=='restauracion') {
			return $datos['tamano'] ? min(99, (int)floor($datos['posicion']*100/$datos['tamano'])) : 0;
		}
		//Respaldo 0-30 %, copia 30-90 %, ajustes 90-99 %
		$f=$datos['fase'];
		if ($f=='respaldo') {
			$n=max(1, count($datos['tablas_respaldo']));
			return (int)floor(30*$datos['i']/$n);
		}
		if ($f=='copia') {
			$n=max(1, count($datos['tablas_copia']));
			return 30+(int)floor(60*$datos['i']/$n);
		}
		$orden=array('scripts'=>90, 'cuentas'=>93, 'claves'=>95, 'verificar'=>96, 'fin'=>99);
		return isset($orden[$f]) ? $orden[$f] : 0;
	}

	//Estructura y llave primaria de una tabla (columnas generadas excluidas: no se insertan)
	private function estructura($tabla, $en_origen)
	{
		$consulta=$en_origen ? array($this, 'consulta_origen') : array($this, 'consulta_destino');
		$crear=call_user_func($consulta, "SHOW CREATE TABLE ".self::id($tabla))->fetch_row()[1];
		$columnas=array();
		$r=call_user_func($consulta, "SHOW COLUMNS FROM ".self::id($tabla));
		while ($f=$r->fetch_assoc()) {
			if (!preg_match('/GENERATED|VIRTUAL|STORED|PERSISTENT/i', $f['Extra'])) {
				$columnas[]=$f['Field'];
			}
		}
		$llave=array();
		$r=call_user_func($consulta, "SHOW KEYS FROM ".self::id($tabla)." WHERE Key_name='PRIMARY'");
		while ($f=$r->fetch_assoc()) {
			$llave[(int)$f['Seq_in_index']]=$f['Column_name'];
		}
		ksort($llave);
		return array('crear'=>$crear, 'columnas'=>$columnas, 'llave'=>array_values($llave));
	}

	private function leer_tramo($tabla, $estructura, $offset, $en_origen)
	{
		$cols=implode(',', array_map(array('QaRefresco', 'id'), $estructura['columnas']));
		$orden=$estructura['llave'] ? ' ORDER BY '.implode(',', array_map(array('QaRefresco', 'id'), $estructura['llave'])) : '';
		$sql="SELECT $cols FROM ".self::id($tabla).$orden." LIMIT ".(int)$offset.",".self::FILAS_POR_TRAMO;
		$r=$en_origen ? $this->consulta_origen($sql) : $this->consulta_destino($sql);
		$filas=array();
		while ($f=$r->fetch_row()) {
			$filas[]=$f;
		}
		return $filas;
	}

	//Sentencias INSERT de hasta BYTES_POR_INSERT con las filas dadas
	private function inserts($tabla, $columnas, $filas)
	{
		$m=$this->destino();
		$inicio="INSERT INTO ".self::id($tabla)." (".implode(',', array_map(array('QaRefresco', 'id'), $columnas)).") VALUES ";
		$sentencias=array();
		$valores=array();
		$tamano=0;
		foreach ($filas as $f) {
			$partes=array();
			foreach ($f as $valor) {
				$partes[]=$valor===null ? 'NULL' : "'".$m->real_escape_string($valor)."'";
			}
			$tupla='('.implode(',', $partes).')';
			$valores[]=$tupla;
			$tamano+=strlen($tupla);
			if ($tamano>=self::BYTES_POR_INSERT) {
				$sentencias[]=$inicio.implode(',', $valores);
				$valores=array();
				$tamano=0;
			}
		}
		if ($valores) {
			$sentencias[]=$inicio.implode(',', $valores);
		}
		return $sentencias;
	}

	// ---- fase 1: respaldo de QA en archivo (cada sentencia en una sola línea, terminada en ;)

	private function abrir_archivo($ruta, $modo)
	{
		$gz=substr($ruta, -3)=='.gz';
		$h=$gz ? gzopen($ruta, $modo) : fopen($ruta, $modo);
		if (!$h) {
			throw new Exception('No se pudo abrir el archivo de respaldo '.$ruta.'.');
		}
		return array('h'=>$h, 'gz'=>$gz);
	}

	private function escribir($archivo, $texto)
	{
		$ok=$archivo['gz'] ? gzwrite($archivo['h'], $texto) : fwrite($archivo['h'], $texto);
		if ($ok===false) {
			throw new Exception('No se pudo escribir el respaldo (¿disco lleno?).');
		}
	}

	private function cerrar_archivo($archivo)
	{
		$archivo['gz'] ? gzclose($archivo['h']) : fclose($archivo['h']);
	}

	private function paso_respaldo(&$datos, &$lineas, $limite)
	{
		$archivo=$this->abrir_archivo($datos['archivo'], $datos['i']==0 && $datos['offset']==0 ? 'wb' : 'ab');
		try {
			if ($datos['i']==0 && $datos['offset']==0) {
				//El respaldo trae todos los datos de QA: solo el dueño (el servidor web) puede leerlo
				@chmod($datos['archivo'], 0600);
				//La lista de tablas permite que una restauración quite las que se agregaron después del respaldo
				$this->escribir($archivo, "-- Respaldo de QA (".DB_NAME.") generado por qa_refresco.php el ".date('Y-m-d H:i:s')."\n"
					."-- TABLAS: ".implode(',', $datos['tablas_respaldo'])."\n"
					."SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO';\n");
			}
			while (microtime(true)<$limite && $datos['i']<count($datos['tablas_respaldo'])) {
				$tabla=$datos['tablas_respaldo'][$datos['i']];
				$e=$this->estructura($tabla, false);
				if ($datos['offset']==0) {
					$this->escribir($archivo, "DROP TABLE IF EXISTS ".self::id($tabla).";\n".str_replace("\n", " ", $e['crear']).";\n");
				}
				$filas=$this->leer_tramo($tabla, $e, $datos['offset'], false);
				foreach ($this->inserts($tabla, $e['columnas'], $filas) as $s) {
					$this->escribir($archivo, $s.";\n");
				}
				if (count($filas)<self::FILAS_POR_TRAMO) {
					$datos['i']++;
					$datos['offset']=0;
				} else {
					$datos['offset']+=self::FILAS_POR_TRAMO;
				}
			}
			if ($datos['i']>=count($datos['tablas_respaldo'])) {
				$this->escribir($archivo, "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- Fin del respaldo\n");
				$this->cerrar_archivo($archivo);
				$lineas[]=self::linea('Respaldo de QA terminado: '.count($datos['tablas_respaldo']).' tablas, '.round(filesize($datos['archivo'])/1024/1024, 1).' MB.');
				$datos['fase']='copia';
				$datos['i']=0;
				$datos['offset']=0;
				return;
			}
		} catch (Throwable $e) {
			$this->cerrar_archivo($archivo);
			throw $e;
		}
		$this->cerrar_archivo($archivo);
	}

	// ---- fase 2: copia de producción a QA

	private function paso_copia(&$datos, &$lineas, $limite)
	{
		while (microtime(true)<$limite && $datos['i']<count($datos['tablas_copia'])) {
			$tabla=$datos['tablas_copia'][$datos['i']];
			$e=$this->estructura($tabla, true);
			if ($datos['offset']==0) {
				$this->consulta_destino("DROP TABLE IF EXISTS ".self::id($tabla));
				$this->consulta_destino($e['crear']);
				$datos['copiadas'][$tabla]=0;
			}
			$filas=$this->leer_tramo($tabla, $e, $datos['offset'], true);
			if ($filas) {
				$this->consulta_destino("START TRANSACTION");
				foreach ($this->inserts($tabla, $e['columnas'], $filas) as $s) {
					$this->consulta_destino($s);
				}
				$this->consulta_destino("COMMIT");
				$datos['copiadas'][$tabla]+=count($filas);
			}
			if (count($filas)<self::FILAS_POR_TRAMO) {
				$datos['i']++;
				$datos['offset']=0;
			} else {
				$datos['offset']+=self::FILAS_POR_TRAMO;
			}
		}
		if ($datos['i']>=count($datos['tablas_copia'])) {
			$solo_qa=array_values(array_diff($datos['tablas_respaldo'], $datos['tablas_copia']));
			$lineas[]=self::linea('Copia terminada: '.count($datos['tablas_copia']).' tablas, '.array_sum($datos['copiadas']).' filas.'
				.($solo_qa ? ' Tablas que solo existen en QA (se conservan sin cambios): '.implode(', ', $solo_qa).'.' : ''));
			$datos['fase']='scripts';
			$datos['i']=0;
		}
	}

	// ---- fase 3: ajustes de QA

	//Divide un archivo SQL en sentencias (los scripts de sql/ no usan ; dentro de textos)
	public static function sentencias_sql($texto)
	{
		$texto=preg_replace('~^\s*--.*$~m', '', $texto);
		return array_values(array_filter(array_map('trim', explode(';', $texto))));
	}

	private function paso_scripts(&$datos, &$lineas)
	{
		$c=$this->config();
		$scripts=isset($c['scripts_despues']) && is_array($c['scripts_despues']) ? $c['scripts_despues'] : array();
		foreach ($scripts as $script) {
			$ruta=__DIR__.'/../'.ltrim($script, '/\\');
			if (!file_exists($ruta)) {
				$lineas[]=self::linea('ADVERTENCIA: no existe el script '.$script.'.');
				$datos['advertencias']++;
				continue;
			}
			$errores=0;
			foreach (self::sentencias_sql(file_get_contents($ruta)) as $s) {
				try {
					$this->consulta_destino($s);
				} catch (Throwable $e) {
					$errores++;
					$lineas[]=self::linea('ADVERTENCIA en '.$script.': '.$e->getMessage());
				}
			}
			$datos['advertencias']+=$errores;
			$lineas[]=self::linea('Script aplicado: '.$script.($errores ? ' ('.$errores.' errores)' : '').'.');
		}
		$datos['fase']='cuentas';
	}

	//Repone las cuentas developer guardadas al iniciar (producción no las tiene)
	private function paso_cuentas(&$datos, &$lineas)
	{
		$ids=implode(',', array_map('intval', $datos['developers']));
		foreach ($datos['cuentas'] as $tabla => $filas) {
			$existe=$this->consulta_destino("SHOW TABLES LIKE '".$this->destino()->real_escape_string($tabla)."'")->fetch_row();
			if (!$existe) {
				$lineas[]=self::linea('ADVERTENCIA: la tabla '.$tabla.' ya no existe; no se repusieron sus datos de developer.');
				$datos['advertencias']++;
				continue;
			}
			//Solo las columnas que existen hoy; el autoincremento se deja al servidor salvo idusuario
			$columnas=array();
			$auto='';
			$r=$this->consulta_destino("SHOW COLUMNS FROM ".self::id($tabla));
			while ($f=$r->fetch_assoc()) {
				$columnas[]=$f['Field'];
				if (stripos($f['Extra'], 'auto_increment')!==false) {
					$auto=$f['Field'];
				}
			}
			$this->consulta_destino("DELETE FROM ".self::id($tabla)." WHERE idusuario IN ($ids)");
			foreach ($filas as $fila) {
				$usar=array();
				foreach ($fila as $col => $valor) {
					if (in_array($col, $columnas) && !($col==$auto && $col!='idusuario')) {
						$usar[$col]=$valor;
					}
				}
				foreach ($this->inserts($tabla, array_keys($usar), array(array_values($usar))) as $s) {
					$this->consulta_destino($s);
				}
			}
		}
		$lineas[]=self::linea('Cuentas developer repuestas: '.$ids.'.');
		//La copia de las cuentas incluye contraseñas: no se deja guardada en el historial del trabajo
		$datos['cuentas']=array();
		$datos['fase']='claves';
	}

	//Las contraseñas de producción (en texto plano) no deben quedar en QA
	private function paso_claves(&$datos, &$lineas)
	{
		$c=$this->config();
		$ids=implode(',', array_map('intval', $datos['developers']));
		$clave=isset($c['clave_pruebas']) ? (string)$c['clave_pruebas'] : '';
		if ($clave!='') {
			$this->consulta_destino("UPDATE usuario SET clave='".$this->destino()->real_escape_string($clave)."' WHERE idusuario NOT IN ($ids)");
			$lineas[]=self::linea('Contraseñas de los usuarios copiados reemplazadas por la contraseña de pruebas ('.$this->destino()->affected_rows.' usuarios).');
		} else {
			$this->consulta_destino("UPDATE usuario SET clave=SHA2(CONCAT(UUID(), RAND(), idusuario), 256) WHERE idusuario NOT IN ($ids)");
			$lineas[]=self::linea('Contraseñas de los usuarios copiados reemplazadas por valores aleatorios ('.$this->destino()->affected_rows.' usuarios).');
		}
		$datos['fase']='verificar';
		$datos['i']=0;
	}

	//Compara las filas de cada tabla en QA con las copiadas
	private function paso_verificar(&$datos, &$lineas, $limite)
	{
		$tablas=array_keys($datos['copiadas']);
		while (microtime(true)<$limite && $datos['i']<count($tablas)) {
			$tabla=$tablas[$datos['i']];
			$n=(int)$this->consulta_destino("SELECT COUNT(*) FROM ".self::id($tabla))->fetch_row()[0];
			$esperado=(int)$datos['copiadas'][$tabla];
			//Las tablas de cuentas pueden tener de más las filas de developer repuestas
			if ($n!=$esperado && !(in_array($tabla, self::TABLAS_CUENTA) && $n>$esperado)) {
				$lineas[]=self::linea('ADVERTENCIA: '.$tabla.' tiene '.$n.' filas en QA y se copiaron '.$esperado.'.');
				$datos['advertencias']++;
			}
			$datos['i']++;
		}
		if ($datos['i']>=count($tablas)) {
			$lineas[]=self::linea('Verificación de conteos terminada en '.count($tablas).' tablas.');
			$datos['fase']='fin';
		}
	}

	// ---- restauración de un respaldo

	private function paso_restaurar(&$datos, &$lineas, $limite)
	{
		//Al empezar: quitar las tablas que no existían cuando se tomó el respaldo (p. ej. las que trajo un refresco)
		if ($datos['posicion']==0 && empty($datos['sobrantes_revisadas'])) {
			$datos['sobrantes_revisadas']=true;
			if ($datos['tablas_respaldo']===null) {
				$lineas[]=self::linea('ADVERTENCIA: este respaldo no indica sus tablas; las tablas agregadas después de respaldar no se eliminarán.');
				$datos['advertencias']++;
			} else {
				foreach ($this->tablas(false) as $tabla) {
					if (!in_array($tabla, $datos['tablas_respaldo'])) {
						$this->consulta_destino("DROP TABLE IF EXISTS ".self::id($tabla));
						$lineas[]=self::linea('Tabla eliminada porque no existía al respaldar: '.$tabla.'.');
					}
				}
			}
		}

		$archivo=$this->abrir_archivo($datos['archivo'], 'rb');
		try {
			if ($archivo['gz']) {
				gzseek($archivo['h'], $datos['posicion']);
			} else {
				fseek($archivo['h'], $datos['posicion']);
			}
			while (microtime(true)<$limite) {
				$linea=$archivo['gz'] ? gzgets($archivo['h']) : fgets($archivo['h']);
				if ($linea===false) {
					$datos['fase']='fin';
					$lineas[]=self::linea('Respaldo aplicado: '.$datos['sentencias'].' sentencias.');
					break;
				}
				$datos['posicion']=$archivo['gz'] ? gztell($archivo['h']) : ftell($archivo['h']);
				$s=trim($linea);
				if ($s=='' || substr($s, 0, 2)=='--') {
					continue;
				}
				if (substr($s, -1)==';') {
					$s=substr($s, 0, -1);
				}
				$this->consulta_destino($s);
				$datos['sentencias']++;
			}
		} catch (Throwable $e) {
			$this->cerrar_archivo($archivo);
			throw $e;
		}
		$this->cerrar_archivo($archivo);
	}

	// ---------------------------------------------------------------- respaldos

	public function respaldos()
	{
		$c=$this->config();
		$lista=array();
		if (!$c || empty($c['carpeta_respaldos']) || !is_dir($c['carpeta_respaldos'])) {
			return $lista;
		}
		foreach (glob(rtrim($c['carpeta_respaldos'], '/\\').DIRECTORY_SEPARATOR.'respaldo_*.sql*') as $ruta) {
			$lista[]=array('archivo'=>basename($ruta), 'tamano_mb'=>round(filesize($ruta)/1024/1024, 1), 'fecha'=>date('Y-m-d H:i:s', filemtime($ruta)));
		}
		usort($lista, function($a, $b) { return strcmp($b['fecha'], $a['fecha']); });
		return $lista;
	}

	//Ruta de un respaldo por su nombre, solo dentro de la carpeta configurada
	private function ruta_respaldo($archivo)
	{
		$c=$this->config();
		$nombre=basename((string)$archivo);
		if (!preg_match('/^respaldo_[A-Za-z0-9_]+\.sql(\.gz)?$/', $nombre)) {
			return false;
		}
		$ruta=rtrim($c['carpeta_respaldos'], '/\\').DIRECTORY_SEPARATOR.$nombre;
		return is_file($ruta) ? $ruta : false;
	}

	private function limpiar_respaldos_viejos(&$lineas)
	{
		$c=$this->config();
		$conservar=isset($c['respaldos_a_conservar']) ? max(1, (int)$c['respaldos_a_conservar']) : 3;
		$lista=$this->respaldos();
		foreach (array_slice($lista, $conservar) as $r) {
			$ruta=$this->ruta_respaldo($r['archivo']);
			if ($ruta && @unlink($ruta)) {
				$lineas[]=self::linea('Respaldo antiguo eliminado: '.$r['archivo'].'.');
			}
		}
	}
}

?>
