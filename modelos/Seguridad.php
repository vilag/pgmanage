<?php
//Límite de intentos fallidos (inicio de sesión y entrada al panel de administración). Tabla seguridad_intento
//(sql/2026_12_04_panel_admin.sql). El usuario escrito se guarda como hash: a veces se escribe la contraseña en el
//campo de usuario y no debe quedar guardada.
//
//Si la tabla no existe (script sin ejecutar) no se limita nada: el inicio de sesión nunca se rompe por esto.
require_once __DIR__."/../config/Conexion.php";

Class Seguridad
{
	//Una misma IP se bloquea con este múltiplo de fallos aunque cambie de usuario (prueba de muchos usuarios).
	//Holgado a propósito: toda una oficina suele salir por una sola IP, y un tope bajo bloquearía a todos por los
	//errores de escritura de unos cuantos.
	const MULTIPLO_IP=10;

	public function __construct()
	{

	}

	//IP del cliente. No se usa X-Forwarded-For: lo puede inventar cualquiera.
	public static function ip()
	{
		return isset($_SERVER['REMOTE_ADDR']) ? substr((string)$_SERVER['REMOTE_ADDR'], 0, 45) : '';
	}

	public static function agente()
	{
		return isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : '';
	}

	public static function hash_login($login)
	{
		return hash('sha256', mb_strtolower(trim((string)$login), 'UTF-8'));
	}

	//Segundos que faltan para poder intentar de nuevo (0 = no está bloqueado).
	//Bloquea con $max fallos de ese usuario desde esa IP en los últimos $minutos (contando desde su último acierto),
	//o con $max*MULTIPLO_IP fallos desde esa IP con cualquier usuario.
	public function segundos_bloqueo($tipo, $login, $max, $minutos)
	{
		global $conexion;
		$hash=self::hash_login($login);
		$ip=self::ip();
		$max=max(1, (int)$max);
		$minutos=max(1, (int)$minutos);
		try {
			//El fallo número $max más reciente: el bloqueo dura hasta que salga de la ventana
			$stmt=$conexion->prepare("SELECT TIMESTAMPDIFF(SECOND, NOW(), fecha + INTERVAL $minutos MINUTE) AS faltan
				FROM seguridad_intento
				WHERE tipo=? AND login_hash=? AND ip=? AND exito=0 AND fecha>NOW()-INTERVAL $minutos MINUTE
					AND fecha>IFNULL((SELECT MAX(s.fecha) FROM seguridad_intento s WHERE s.tipo=? AND s.login_hash=? AND s.ip=? AND s.exito=1), '2000-01-01')
				ORDER BY fecha DESC LIMIT 1 OFFSET ".($max-1));
			if (!$stmt) {
				return 0;
			}
			$stmt->bind_param('ssssss', $tipo, $hash, $ip, $tipo, $hash, $ip);
			$faltan=$this->primer_valor($stmt);
			if ($faltan>0) {
				return $faltan;
			}

			$stmt=$conexion->prepare("SELECT TIMESTAMPDIFF(SECOND, NOW(), fecha + INTERVAL $minutos MINUTE) AS faltan
				FROM seguridad_intento
				WHERE tipo=? AND ip=? AND exito=0 AND fecha>NOW()-INTERVAL $minutos MINUTE
				ORDER BY fecha DESC LIMIT 1 OFFSET ".($max*self::MULTIPLO_IP-1));
			if (!$stmt) {
				return 0;
			}
			$stmt->bind_param('ss', $tipo, $ip);
			return max(0, $this->primer_valor($stmt));
		} catch (Throwable $e) {
			return 0;
		}
	}

	private function primer_valor($stmt)
	{
		$valor=0;
		if ($stmt->execute()) {
			$stmt->bind_result($faltan);
			if ($stmt->fetch()) {
				$valor=(int)$faltan;
			}
		}
		$stmt->close();
		return $valor;
	}

	public function registrar($tipo, $login, $idusuario, $exito)
	{
		global $conexion;
		$hash=self::hash_login($login);
		$ip=self::ip();
		$idusuario=$idusuario ? (int)$idusuario : null;
		$exito=$exito ? 1 : 0;
		try {
			$stmt=$conexion->prepare("INSERT INTO seguridad_intento (tipo, login_hash, idusuario, ip, exito, fecha) VALUES (?, ?, ?, ?, ?, NOW())");
			if (!$stmt) {
				return;
			}
			$stmt->bind_param('ssisi', $tipo, $hash, $idusuario, $ip, $exito);
			$stmt->execute();
			$stmt->close();
			//De vez en cuando se borran los intentos viejos (solo sirven para la ventana de bloqueo)
			if (random_int(1, 50)==1) {
				$conexion->query("DELETE FROM seguridad_intento WHERE fecha<NOW()-INTERVAL 90 DAY");
			}
		} catch (Throwable $e) {
		}
	}

	public static function texto_espera($segundos)
	{
		$minutos=max(1, (int)ceil($segundos/60));
		return $minutos==1 ? '1 minuto' : $minutos.' minutos';
	}
}
?>
