<?php
//Panel de administración del sistema (panel_admin.php, solo developers). Ver docs/panel_admin.md.
//
//Para entrar se pide la contraseña y un código de 6 dígitos de una app autenticadora (TOTP, RFC 6238). El secreto
//del código se guarda cifrado (AES-256-GCM) con la llave de config/entorno_admin.php, que no está en la base.
//Inscribir el código por primera vez pide además el código de instalación de ese mismo archivo.
require_once __DIR__."/../config/Conexion.php";
require_once __DIR__."/Seguridad.php";

//Error con un mensaje que sí se puede mostrar al usuario (los demás errores se muestran genéricos)
class ErrorPanel extends Exception
{
}

Class PanelAdmin
{
	//Sesión del panel: se cierra tras 15 min sin usarlo y, aunque se use, a las 2 h
	const MINUTOS_INACTIVO=15;
	const MINUTOS_MAXIMO=120;
	//Intentos fallidos (contraseña, código o código de instalación) antes de bloquear el panel
	const INTENTOS=5;
	const VENTANA_MINUTOS=15;
	//Tiempo para confirmar un código recién generado
	const MINUTOS_INSCRIPCION=10;
	const EMISOR='PG Management';

	public function __construct()
	{

	}

	//Hora de Guadalajara (config/zona_horaria.php, la misma que NOW() de la sesión de MySQL)
	public static function ahora()
	{
		$fecha=new DateTime('now', new DateTimeZone(zona_horaria_local()));
		return $fecha->format('Y-m-d H:i:s');
	}

	// ===================== Entorno: config/entorno_admin.php =====================

	//array('ok'=>bool, 'motivo'=>'' | falta | invalido | llave | codigo | openssl, 'llave'=>binario, 'codigo'=>texto)
	public static function entorno()
	{
		static $e=null;
		if ($e!==null) {
			return $e;
		}
		$e=array('ok'=>false, 'motivo'=>'', 'llave'=>'', 'codigo'=>'');
		$ruta=__DIR__.'/../config/entorno_admin.php';
		if (!is_file($ruta)) {
			$e['motivo']='falta';
			return $e;
		}
		try {
			$c=include $ruta;
		} catch (Throwable $t) {
			$c=null;
		}
		if (!is_array($c)) {
			$e['motivo']='invalido';
			return $e;
		}
		$llave=isset($c['llave_cifrado']) ? base64_decode((string)$c['llave_cifrado'], true) : false;
		$codigo=isset($c['codigo_inscripcion']) ? (string)$c['codigo_inscripcion'] : '';
		if ($llave===false || strlen($llave)!=32) {
			$e['motivo']='llave';
		} elseif (strlen($codigo)<16 || $codigo=='CAMBIE_ESTE_VALOR') {
			$e['motivo']='codigo';
		} elseif (!function_exists('openssl_encrypt') || !in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()))) {
			$e['motivo']='openssl';
		} else {
			$e=array('ok'=>true, 'motivo'=>'', 'llave'=>$llave, 'codigo'=>$codigo);
		}
		return $e;
	}

	//Valores nuevos al azar para config/entorno_admin.php (el panel los muestra si falta el archivo)
	public static function valores_sugeridos()
	{
		return array('llave_cifrado'=>base64_encode(random_bytes(32)), 'codigo_inscripcion'=>bin2hex(random_bytes(12)));
	}

	// ===================== Cifrado del secreto =====================

	//$contexto va como dato autenticado: un secreto cifrado para un developer no sirve si se copia a otro
	private static function cifrar($texto, $contexto)
	{
		$e=self::entorno();
		$iv=random_bytes(12);
		$etiqueta='';
		$cifrado=openssl_encrypt($texto, 'aes-256-gcm', $e['llave'], OPENSSL_RAW_DATA, $iv, $etiqueta, $contexto, 16);
		if ($cifrado===false) {
			throw new Exception('No se pudo cifrar.');
		}
		return 'v1:'.base64_encode($iv.$etiqueta.$cifrado);
	}

	//null si no se puede descifrar (otra llave, dato alterado o de otro developer)
	private static function descifrar($dato, $contexto)
	{
		$e=self::entorno();
		if (strncmp((string)$dato, 'v1:', 3)!=0) {
			return null;
		}
		$binario=base64_decode(substr($dato, 3), true);
		if ($binario===false || strlen($binario)<29) {
			return null;
		}
		$texto=openssl_decrypt(substr($binario, 28), 'aes-256-gcm', $e['llave'], OPENSSL_RAW_DATA, substr($binario, 0, 12), substr($binario, 12, 16), $contexto);
		return $texto===false ? null : $texto;
	}

	// ===================== TOTP (RFC 6238: SHA-1, 30 s, 6 dígitos) =====================

	public static function base32_codificar($binario)
	{
		$alfabeto='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
		$bits='';
		foreach (str_split($binario) as $c) {
			$bits.=str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
		}
		$texto='';
		foreach (str_split($bits, 5) as $grupo) {
			$texto.=$alfabeto[bindec(str_pad($grupo, 5, '0', STR_PAD_RIGHT))];
		}
		return $texto;
	}

	public static function codigo_totp($secreto, $paso)
	{
		$contador=pack('N2', ($paso>>32) & 0xFFFFFFFF, $paso & 0xFFFFFFFF);
		$h=hash_hmac('sha1', $contador, $secreto, true);
		$o=ord($h[19]) & 0x0F;
		$n=((ord($h[$o]) & 0x7F)<<24 | ord($h[$o+1])<<16 | ord($h[$o+2])<<8 | ord($h[$o+3])) % 1000000;
		return str_pad((string)$n, 6, '0', STR_PAD_LEFT);
	}

	//Paso de 30 s al que corresponde el código (se acepta el anterior y el siguiente por diferencias de reloj), o -1.
	//Solo pasos mayores a $ultimo_paso: un código ya usado no vuelve a servir.
	public static function paso_del_codigo($secreto, $codigo, $ultimo_paso, $tiempo=null)
	{
		$codigo=preg_replace('/\s+/', '', (string)$codigo);
		if (!preg_match('/^\d{6}$/', $codigo)) {
			return -1;
		}
		$actual=(int)floor(($tiempo===null ? time() : $tiempo)/30);
		$encontrado=-1;
		//Se revisan los tres sin salir antes, para que el tiempo de respuesta no diga cuál coincidió
		for ($d=-1; $d<=1; $d++) {
			$paso=$actual+$d;
			if (hash_equals(self::codigo_totp($secreto, $paso), $codigo) && $paso>$ultimo_paso) {
				$encontrado=$paso;
			}
		}
		return $encontrado;
	}

	//Nombre de la cuenta en la app autenticadora, con el servidor: así no se confunde la de producción con la de QA.
	//Sin el puerto: en el enlace otpauth un ":" (aun codificado) separa emisor y cuenta, y partiría el nombre.
	public static function emisor()
	{
		$host=isset($_SERVER['HTTP_HOST']) ? preg_replace('/:\d*$/', '', strtolower((string)$_SERVER['HTTP_HOST'])) : '';
		$host=preg_replace('/[^a-z0-9.\-]/', '', $host);
		return $host=='' ? self::EMISOR : self::EMISOR.' ('.substr($host, 0, 60).')';
	}

	//Texto para la app autenticadora (algunas aceptan pegar este enlace)
	public static function uri_otpauth($secreto_base32, $login)
	{
		$emisor=self::emisor();
		$etiqueta=rawurlencode($emisor).':'.rawurlencode($login);
		return 'otpauth://totp/'.$etiqueta.'?secret='.$secreto_base32.'&issuer='.rawurlencode($emisor).'&algorithm=SHA1&digits=6&period=30';
	}

	// ===================== Base de datos =====================

	private function registro_totp($idusuario)
	{
		global $conexion;
		$stmt=$conexion->prepare("SELECT secreto, ultimo_paso FROM admin_totp WHERE idusuario=?");
		if (!$stmt) {
			throw new Exception($conexion->error);
		}
		$stmt->bind_param('i', $idusuario);
		$stmt->execute();
		$stmt->bind_result($secreto, $ultimo_paso);
		$fila=$stmt->fetch() ? array('secreto'=>$secreto, 'ultimo_paso'=>(int)$ultimo_paso) : null;
		$stmt->close();
		return $fila;
	}

	public function totp_inscrito($idusuario)
	{
		return $this->registro_totp((int)$idusuario)!==null;
	}

	//'no' (sin inscribir), 'ok' o 'ilegible': hay registro pero la llave de este servidor no lo descifra. Pasa al
	//copiar la base de producción a QA (cada servidor tiene su llave) o al cambiar llave_cifrado.
	public function estado_totp($idusuario)
	{
		$idusuario=(int)$idusuario;
		$registro=$this->registro_totp($idusuario);
		if (!$registro) {
			return 'no';
		}
		return self::descifrar($registro['secreto'], 'totp:'.$idusuario)===null ? 'ilegible' : 'ok';
	}

	//Marca el paso como usado. Solo una petición puede ganar con el mismo código (condición en el UPDATE).
	private function usar_paso($idusuario, $paso)
	{
		global $conexion;
		$stmt=$conexion->prepare("UPDATE admin_totp SET ultimo_paso=? WHERE idusuario=? AND ultimo_paso<?");
		$stmt->bind_param('iii', $paso, $idusuario, $paso);
		$stmt->execute();
		$ok=$stmt->affected_rows==1;
		$stmt->close();
		return $ok;
	}

	//Compara la contraseña en tiempo constante y distinguiendo mayúsculas. Ya acepta contraseñas con hash
	//(password_hash), para cuando el sistema deje de guardarlas en texto plano.
	private function verificar_clave($idusuario, $clave)
	{
		global $conexion;
		if (!is_string($clave) || $clave==='') {
			return false;
		}
		$stmt=$conexion->prepare("SELECT clave FROM usuario WHERE idusuario=? AND estatus='1'");
		$stmt->bind_param('i', $idusuario);
		$stmt->execute();
		$stmt->bind_result($guardada);
		$existe=$stmt->fetch();
		$stmt->close();
		if (!$existe) {
			return false;
		}
		$guardada=(string)$guardada;
		if (preg_match('/^\$(2y|argon2id|argon2i)\$/', $guardada)) {
			return password_verify($clave, $guardada);
		}
		return hash_equals($guardada, $clave);
	}

	// ===================== Entrada al panel =====================

	private function revisar_bloqueo($idusuario)
	{
		$seguridad=new Seguridad();
		$espera=$seguridad->segundos_bloqueo('panel', 'u'.$idusuario, self::INTENTOS, self::VENTANA_MINUTOS);
		if ($espera>0) {
			throw new ErrorPanel('Demasiados intentos fallidos. El panel se desbloquea en '.Seguridad::texto_espera($espera).'.');
		}
		return $seguridad;
	}

	private function registrar_resultado($seguridad, $idusuario, $ok, $accion_fallo)
	{
		$seguridad->registrar('panel', 'u'.$idusuario, $idusuario, $ok);
		if (!$ok) {
			$this->bitacora($idusuario, $accion_fallo);
			if ($seguridad->segundos_bloqueo('panel', 'u'.$idusuario, self::INTENTOS, self::VENTANA_MINUTOS)>0) {
				$this->bitacora($idusuario, 'bloqueo', null, null, 'Panel bloqueado '.self::VENTANA_MINUTOS.' min por intentos fallidos');
			}
		}
	}

	public function autenticar($idusuario, $clave, $codigo)
	{
		$idusuario=(int)$idusuario;
		$seguridad=$this->revisar_bloqueo($idusuario);
		$registro=$this->registro_totp($idusuario);
		if (!$registro) {
			throw new ErrorPanel('Primero configure su código de verificación.');
		}
		$secreto=self::descifrar($registro['secreto'], 'totp:'.$idusuario);
		if ($secreto===null) {
			throw new ErrorPanel('Su código de verificación se configuró en otro servidor (por ejemplo, la base se copió de producción) y aquí no se puede leer. Vuelva a configurarlo con el código de instalación de este servidor.');
		}
		//Se revisan los dos siempre, para no revelar cuál falló
		$clave_ok=$this->verificar_clave($idusuario, $clave);
		$paso=self::paso_del_codigo($secreto, $codigo, $registro['ultimo_paso']);
		$ok=$clave_ok && $paso>0 && $this->usar_paso($idusuario, $paso);
		$this->registrar_resultado($seguridad, $idusuario, $ok, 'acceso_fallido');
		if (!$ok) {
			throw new ErrorPanel('Contraseña o código incorrectos.');
		}
		$this->bitacora($idusuario, 'acceso');
	}

	//Paso 1 de la inscripción: devuelve un secreto nuevo (binario) que todavía no se guarda.
	//También sirve para reemplazar un registro ilegible (ver estado_totp): pide lo mismo que la primera vez
	//(contraseña + código de instalación de ESTE servidor), así que no abre una entrada nueva.
	public function iniciar_inscripcion($idusuario, $clave, $codigo_instalacion)
	{
		$idusuario=(int)$idusuario;
		$seguridad=$this->revisar_bloqueo($idusuario);
		if ($this->estado_totp($idusuario)=='ok') {
			throw new ErrorPanel('Ya tiene un código de verificación configurado.');
		}
		$e=self::entorno();
		$clave_ok=$this->verificar_clave($idusuario, $clave);
		$codigo_ok=hash_equals($e['codigo'], (string)$codigo_instalacion);
		$ok=$clave_ok && $codigo_ok;
		$this->registrar_resultado($seguridad, $idusuario, $ok, 'inscripcion_fallida');
		if (!$ok) {
			throw new ErrorPanel('Contraseña o código de instalación incorrectos.');
		}
		return random_bytes(20);
	}

	//Paso 2: el primer código de la app confirma que quedó bien configurada; entonces se guarda
	public function confirmar_inscripcion($idusuario, $secreto, $codigo)
	{
		global $conexion;
		$idusuario=(int)$idusuario;
		$seguridad=$this->revisar_bloqueo($idusuario);
		$paso=self::paso_del_codigo($secreto, $codigo, 0);
		$this->registrar_resultado($seguridad, $idusuario, $paso>0, 'inscripcion_fallida');
		if ($paso<=0) {
			throw new ErrorPanel('El código no coincide. Revise que la hora del teléfono sea automática y escriba el código actual.');
		}
		$cifrado=self::cifrar($secreto, 'totp:'.$idusuario);
		$ahora=self::ahora();
		//Registro ilegible (copiado de otro servidor): se reemplaza solo si sigue siendo el mismo que no se pudo leer
		$registro=$this->registro_totp($idusuario);
		if ($registro && self::descifrar($registro['secreto'], 'totp:'.$idusuario)===null) {
			$stmt=$conexion->prepare("UPDATE admin_totp SET secreto=?, ultimo_paso=?, fecha_alta=? WHERE idusuario=? AND secreto=?");
			$stmt->bind_param('sisis', $cifrado, $paso, $ahora, $idusuario, $registro['secreto']);
			$stmt->execute();
			$ok=$stmt->affected_rows==1;
			$stmt->close();
			if (!$ok) {
				throw new ErrorPanel('Su código de verificación cambió mientras lo configuraba. Recargue la página.');
			}
			$this->bitacora($idusuario, 'reinscripcion_totp', null, null, 'El código anterior no se podía leer con la llave de este servidor (base copiada de otro servidor o llave cambiada)');
			return;
		}
		//INSERT, no REPLACE: un código ya inscrito solo se quita desde la base (ver docs/panel_admin.md)
		//PHP 8.1+ lanza excepción con la clave duplicada; PHP 7.4 devuelve false
		try {
			$stmt=$conexion->prepare("INSERT INTO admin_totp (idusuario, secreto, ultimo_paso, fecha_alta) VALUES (?, ?, ?, ?)");
			$stmt->bind_param('isis', $idusuario, $cifrado, $paso, $ahora);
			$ok=$stmt->execute();
			$stmt->close();
		} catch (mysqli_sql_exception $e) {
			$ok=false;
		}
		if (!$ok) {
			throw new ErrorPanel('Ya tiene un código de verificación configurado.');
		}
		$this->bitacora($idusuario, 'inscripcion_totp');
	}

	// ===================== Ajustes =====================

	//Valor validado listo para guardar (texto), o ErrorPanel con el motivo
	public static function validar($clave, $valor)
	{
		$defs=ajustes_definiciones();
		if (!isset($defs[$clave])) {
			throw new ErrorPanel('Ajuste desconocido.');
		}
		$d=$defs[$clave];
		if (!is_scalar($valor)) {
			throw new ErrorPanel($d['etiqueta'].': valor no válido.');
		}
		$valor=(string)$valor;
		switch ($d['tipo']) {
			case 'bool':
				if (!in_array($valor, array('0', '1'), true)) {
					throw new ErrorPanel($d['etiqueta'].': valor no válido.');
				}
				return $valor;
			case 'entero':
				if (!preg_match('/^\d{1,6}$/', trim($valor))) {
					throw new ErrorPanel($d['etiqueta'].': escriba un número entero.');
				}
				$n=(int)trim($valor);
				if ($n<$d['min'] || $n>$d['max']) {
					throw new ErrorPanel($d['etiqueta'].': debe estar entre '.$d['min'].' y '.$d['max'].'.');
				}
				if ($n>0 && isset($d['min_activo']) && $n<$d['min_activo']) {
					throw new ErrorPanel($d['etiqueta'].': use 0 para desactivarlo, o al menos '.$d['min_activo'].'.');
				}
				return (string)$n;
			default:
				if (!mb_check_encoding($valor, 'UTF-8')) {
					throw new ErrorPanel($d['etiqueta'].': tiene caracteres no válidos.');
				}
				$valor=trim(str_replace(array("\r\n", "\r"), "\n", $valor));
				if ($valor==='') {
					throw new ErrorPanel($d['etiqueta'].': no puede quedar vacío.');
				}
				if (preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $valor)) {
					throw new ErrorPanel($d['etiqueta'].': tiene caracteres no permitidos.');
				}
				if (mb_strlen($valor, 'UTF-8')>$d['max']) {
					throw new ErrorPanel($d['etiqueta'].': máximo '.$d['max'].' caracteres.');
				}
				//La tabla configuracion_sistema es latin1: lo que no cabe ahí se guardaría como "?"
				$latin1=@mb_convert_encoding($valor, 'ISO-8859-1', 'UTF-8');
				if (mb_convert_encoding($latin1, 'UTF-8', 'ISO-8859-1')!==$valor) {
					throw new ErrorPanel($d['etiqueta'].': quite los emojis o símbolos especiales (se permiten letras con acento, ñ y signos comunes).');
				}
				return $valor;
		}
	}

	//Valores actuales leídos de la base (no de la copia en archivo)
	public function valores()
	{
		return ajustes_sistema(true, true);
	}

	//Guarda varios ajustes juntos: o se guardan todos o ninguno. Cada cambio queda en la bitácora.
	//Devuelve el número de ajustes que cambiaron.
	public function guardar_ajustes($idusuario, $cambios)
	{
		global $conexion;
		if (!is_array($cambios) || count($cambios)>20) {
			throw new ErrorPanel('Los datos enviados no son válidos. Recargue la página e intente de nuevo.');
		}
		if (!$cambios) {
			throw new ErrorPanel('No hay cambios que guardar.');
		}
		$validos=array();
		foreach ($cambios as $clave => $valor) {
			$validos[(string)$clave]=self::validar((string)$clave, $valor);
		}

		$actuales=$this->valores();
		$conexion->begin_transaction();
		try {
			$n=0;
			foreach ($validos as $clave => $valor) {
				$antes=(string)$actuales[$clave];
				if ($antes===$valor) {
					continue;
				}
				$stmt=$conexion->prepare("INSERT INTO configuracion_sistema (clave, valor, fecha_modificacion, idusuario_modifico)
					VALUES (?, ?, NOW(), ?) ON DUPLICATE KEY UPDATE valor=VALUES(valor), fecha_modificacion=NOW(), idusuario_modifico=VALUES(idusuario_modifico)");
				if (!$stmt) {
					throw new Exception($conexion->error);
				}
				$stmt->bind_param('ssi', $clave, $valor, $idusuario);
				if (!$stmt->execute()) {
					throw new Exception($stmt->error);
				}
				$stmt->close();
				$this->bitacora($idusuario, 'cambio', $clave, $antes, $valor, true);
				$n++;
			}
			$conexion->commit();
		} catch (Throwable $e) {
			$conexion->rollback();
			throw $e;
		}
		//Renueva la copia en archivo: el cambio aplica en la siguiente petición de cualquier usuario
		ajustes_sistema(true, true);
		return $n;
	}

	//Menú del sistema para todos (misma regla y bitácora que el botón del menú, más la bitácora del panel)
	public function cambiar_menu_global($idusuario, $menu_nuevo)
	{
		require_once __DIR__."/Accesos.php";
		$accesos=new Accesos();
		$antes=$accesos->menu_global();
		$menu_nuevo=$menu_nuevo ? 1 : 0;
		if ($antes==$menu_nuevo) {
			return false;
		}
		if (!$accesos->cambiar_menu_global($idusuario, $menu_nuevo)) {
			throw new Exception('No se pudo cambiar el menú.');
		}
		$this->bitacora($idusuario, 'cambio', 'menu_nuevo_global', (string)$antes, (string)$menu_nuevo);
		return true;
	}

	//Ajustes de captura de Flujos (archivo ajustes.json de la carpeta de datos de Flujos, ver config/flujos_captura.php)
	public function guardar_flujos($idusuario, $entrada)
	{
		if (flujo_carpeta()=='') {
			throw new ErrorPanel('El módulo Flujos no está activo en este servidor (falta config/entorno_dev.php).');
		}
		require_once __DIR__."/Flujos.php";
		$antes=flujo_ajustes(true);
		$flujos=new Flujos();
		$despues=$flujos->guardar_ajustes(is_array($entrada) ? $entrada : array());
		$a=json_encode($antes);
		$b=json_encode($despues);
		if ($a!==$b) {
			$this->bitacora($idusuario, 'cambio', 'flujos_ajustes', $a, $b);
		}
		return $despues;
	}

	// ===================== Bitácora =====================

	//Solo inserta. $lanzar=true dentro de una transacción: si no se puede registrar, el cambio se deshace.
	public function bitacora($idusuario, $accion, $clave=null, $antes=null, $despues=null, $lanzar=false)
	{
		global $conexion;
		try {
			$ahora=self::ahora();
			$ip=Seguridad::ip();
			$agente=Seguridad::agente();
			$stmt=$conexion->prepare("INSERT INTO bitacora_configuracion (fecha, idusuario, accion, clave, valor_antes, valor_despues, ip, agente)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
			if (!$stmt) {
				throw new Exception($conexion->error);
			}
			$stmt->bind_param('sissssss', $ahora, $idusuario, $accion, $clave, $antes, $despues, $ip, $agente);
			if (!$stmt->execute()) {
				throw new Exception($stmt->error);
			}
			$stmt->close();
		} catch (Throwable $e) {
			if ($lanzar) {
				throw $e;
			}
			error_log('panel_admin: no se pudo registrar en la bitácora: '.$e->getMessage());
		}
	}

	public function listar_bitacora($limite=200)
	{
		$limite=max(1, min(500, (int)$limite));
		$rspta=ejecutarConsulta("SELECT b.idbitacora_configuracion, b.fecha, b.idusuario, b.accion, b.clave, b.valor_antes, b.valor_despues, b.ip,
				CONCAT_WS(' ', u.nombre, u.apellido_p) AS usuario, u.login
			FROM bitacora_configuracion b LEFT JOIN usuario u ON u.idusuario=b.idusuario
			ORDER BY b.idbitacora_configuracion DESC LIMIT $limite");
		$lista=array();
		if ($rspta) {
			while ($f=$rspta->fetch_assoc()) {
				$lista[]=array('id'=>(int)$f['idbitacora_configuracion'], 'fecha'=>$f['fecha'], 'usuario'=>trim((string)$f['usuario']),
					'login'=>(string)$f['login'], 'accion'=>$f['accion'], 'clave'=>(string)$f['clave'],
					'antes'=>$f['valor_antes'], 'despues'=>$f['valor_despues'], 'ip'=>(string)$f['ip']);
			}
		}
		return $lista;
	}
}
?>
