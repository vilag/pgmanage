<?php
//Chat de soporte (botón flotante en todas las vistas y bandeja soporte.php para los developers).
//Requiere sql/2026_12_03_soporte_chat.sql. Ver config/soporte_senal.php para cómo se avisa de mensajes nuevos.
require_once __DIR__."/../config/Conexion.php";
require_once __DIR__."/../config/soporte_senal.php";

Class Soporte
{
	const MAX_CARACTERES=2000;
	//Mensajes que se cargan al abrir una conversación (los más recientes)
	const MAX_MENSAJES=200;

	public function __construct()
	{

	}

	//Hora de Guadalajara, sin depender de la zona horaria del servidor de PHP ni de la base
	public static function ahora()
	{
		$fecha=new DateTime('now', new DateTimeZone('America/Mexico_City'));
		return $fecha->format('Y-m-d H:i:s');
	}

	//Texto listo para guardar, o '' si no queda nada. Quita caracteres de 4 bytes (emojis), que la conexión utf8 no
	//acepta, y caracteres de control salvo el salto de línea.
	public static function limpiar_texto($texto)
	{
		if (!is_string($texto) || !mb_check_encoding($texto, 'UTF-8')) {
			return '';
		}
		$texto=str_replace(array("\r\n", "\r"), "\n", $texto);
		$texto=preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $texto);
		$texto=preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $texto);
		//Más de dos líneas vacías seguidas no aportan nada
		$texto=preg_replace("/\n{3,}/", "\n\n", $texto);
		$texto=trim($texto);
		if (mb_strlen($texto, 'UTF-8')>self::MAX_CARACTERES) {
			$texto=mb_substr($texto, 0, self::MAX_CARACTERES, 'UTF-8');
		}
		return $texto;
	}

	public static function limpiar_pagina($pagina)
	{
		$pagina=is_string($pagina) ? basename($pagina) : '';
		return preg_match('/^[\w.\-]{1,80}$/', $pagina) ? $pagina : null;
	}

	//Mensaje del usuario a soporte. Devuelve el ID del mensaje.
	public function enviar_usuario($idusuario, $texto, $pagina)
	{
		return $this->guardar_mensaje((int)$idusuario, (int)$idusuario, false, $texto, self::limpiar_pagina($pagina));
	}

	//Respuesta de un developer en la conversación de un usuario (la crea si no existe). Devuelve el ID del mensaje.
	public function enviar_soporte($idusuario, $idusuario_autor, $texto)
	{
		return $this->guardar_mensaje((int)$idusuario, (int)$idusuario_autor, true, $texto, null);
	}

	private function guardar_mensaje($idusuario, $idusuario_autor, $de_soporte, $texto, $pagina)
	{
		global $conexion;
		$ahora=self::ahora();
		$de_soporte_int=$de_soporte ? 1 : 0;

		$conexion->begin_transaction();
		try {
			$stmt=$conexion->prepare("INSERT INTO soporte_mensaje (idusuario, idusuario_autor, de_soporte, texto, pagina, fecha)
				VALUES (?, ?, ?, ?, ?, ?)");
			if (!$stmt) {
				throw new Exception($conexion->error);
			}
			$stmt->bind_param('iiisss', $idusuario, $idusuario_autor, $de_soporte_int, $texto, $pagina, $ahora);
			if (!$stmt->execute()) {
				throw new Exception($stmt->error);
			}
			$idmensaje=(int)$stmt->insert_id;
			$stmt->close();

			//Mensaje del usuario: soporte tiene uno más sin leer y la conversación se vuelve a abrir.
			//Respuesta de soporte: el usuario tiene uno más sin leer y soporte ya leyó todo lo anterior.
			$cambios=$de_soporte
				? "sin_leer_usuario=sin_leer_usuario+1, sin_leer_soporte=0"
				: "sin_leer_soporte=sin_leer_soporte+1, estado='abierta'";
			$stmt=$conexion->prepare("INSERT INTO soporte_conversacion
				(idusuario, fecha_inicio, fecha_ultimo, ultimo_de_soporte, sin_leer_usuario, sin_leer_soporte, estado)
				VALUES (?, ?, ?, ?, ?, ?, 'abierta')
				ON DUPLICATE KEY UPDATE fecha_ultimo=VALUES(fecha_ultimo), ultimo_de_soporte=VALUES(ultimo_de_soporte), $cambios");
			if (!$stmt) {
				throw new Exception($conexion->error);
			}
			$sin_leer_usuario=$de_soporte ? 1 : 0;
			$sin_leer_soporte=$de_soporte ? 0 : 1;
			$stmt->bind_param('issiii', $idusuario, $ahora, $ahora, $de_soporte_int, $sin_leer_usuario, $sin_leer_soporte);
			if (!$stmt->execute()) {
				throw new Exception($stmt->error);
			}
			$stmt->close();

			$conexion->commit();
		} catch (Throwable $e) {
			$conexion->rollback();
			throw $e;
		}

		$this->actualizar_senal_usuario($idusuario);
		$this->actualizar_senal_soporte();
		return $idmensaje;
	}

	//Mensajes de una conversación con ID mayor a $desde (todos los recientes si $desde es 0)
	public function mensajes($idusuario, $desde=0)
	{
		$idusuario=(int)$idusuario;
		$desde=max(0, (int)$desde);
		$sql="SELECT * FROM (
				SELECT m.idsoporte_mensaje, m.de_soporte, m.texto, m.pagina, m.fecha, m.idusuario_autor,
					CONCAT_WS(' ', a.nombre, a.apellido_p) AS autor
				FROM soporte_mensaje m
				LEFT JOIN usuario a ON a.idusuario=m.idusuario_autor
				WHERE m.idusuario='$idusuario' AND m.idsoporte_mensaje>'$desde'
				ORDER BY m.idsoporte_mensaje DESC
				LIMIT ".self::MAX_MENSAJES."
			) t ORDER BY idsoporte_mensaje";
		$rspta=ejecutarConsulta($sql);
		$lista=array();
		if ($rspta) {
			while ($reg = $rspta->fetch_assoc()) {
				$lista[]=array(
					'id'=>(int)$reg['idsoporte_mensaje'],
					'de_soporte'=>(int)$reg['de_soporte']==1,
					'texto'=>(string)$reg['texto'],
					'pagina'=>(string)$reg['pagina'],
					'fecha'=>(string)$reg['fecha'],
					'autor'=>trim((string)$reg['autor']),
				);
			}
		}
		return $lista;
	}

	//El usuario vio las respuestas de soporte
	public function marcar_leido_usuario($idusuario)
	{
		global $conexion;
		$idusuario=(int)$idusuario;
		ejecutarConsulta("UPDATE soporte_conversacion SET sin_leer_usuario=0 WHERE idusuario='$idusuario' AND sin_leer_usuario>0");
		//También si el archivo no existe: repone la señal si se perdió
		if ($conexion->affected_rows>0 || soporte_senal_leer('u'.$idusuario)===null) {
			$this->actualizar_senal_usuario($idusuario);
		}
	}

	//Un developer abrió la conversación
	public function marcar_leido_soporte($idusuario)
	{
		global $conexion;
		$idusuario=(int)$idusuario;
		ejecutarConsulta("UPDATE soporte_conversacion SET sin_leer_soporte=0 WHERE idusuario='$idusuario' AND sin_leer_soporte>0");
		if ($conexion->affected_rows>0) {
			$this->actualizar_senal_soporte();
		}
	}

	public function cambiar_estado($idusuario, $estado)
	{
		$idusuario=(int)$idusuario;
		$estado=$estado=='resuelta' ? 'resuelta' : 'abierta';
		return (bool)ejecutarConsulta("UPDATE soporte_conversacion SET estado='$estado' WHERE idusuario='$idusuario'");
	}

	//Bandeja de soporte: todas las conversaciones, las más recientes primero
	public function conversaciones()
	{
		$sql="SELECT c.*, u.login, u.puesto, u.lugar, u.estatus,
				CONCAT_WS(' ', u.nombre, u.apellido_p, u.apellido_m) AS nombre,
				(SELECT m.texto FROM soporte_mensaje m WHERE m.idusuario=c.idusuario
					ORDER BY m.idsoporte_mensaje DESC LIMIT 1) AS ultimo_texto
			FROM soporte_conversacion c
			LEFT JOIN usuario u ON u.idusuario=c.idusuario
			ORDER BY c.fecha_ultimo DESC
			LIMIT 500";
		$rspta=ejecutarConsulta($sql);
		$lista=array();
		if ($rspta) {
			while ($reg = $rspta->fetch_assoc()) {
				$texto=(string)$reg['ultimo_texto'];
				$lista[]=array(
					'idusuario'=>(int)$reg['idusuario'],
					'nombre'=>trim((string)$reg['nombre'])!='' ? trim((string)$reg['nombre']) : 'Usuario '.$reg['idusuario'],
					'login'=>(string)$reg['login'],
					'puesto'=>(string)$reg['puesto'],
					'lugar'=>(string)$reg['lugar'],
					'activo'=>(int)$reg['estatus']==1,
					'fecha_inicio'=>(string)$reg['fecha_inicio'],
					'fecha_ultimo'=>(string)$reg['fecha_ultimo'],
					'ultimo_de_soporte'=>(int)$reg['ultimo_de_soporte']==1,
					'sin_leer'=>(int)$reg['sin_leer_soporte'],
					'sin_leer_usuario'=>(int)$reg['sin_leer_usuario'],
					'estado'=>(string)$reg['estado'],
					'ultimo_texto'=>mb_strlen($texto, 'UTF-8')>90 ? mb_substr($texto, 0, 90, 'UTF-8').'…' : $texto,
				);
			}
		}
		return $lista;
	}

	//Usuarios activos, para que soporte inicie una conversación
	public function usuarios_activos()
	{
		$rspta=ejecutarConsulta("SELECT idusuario, login, puesto, CONCAT_WS(' ', nombre, apellido_p, apellido_m) AS nombre
			FROM usuario WHERE estatus=1 ORDER BY nombre, apellido_p");
		$lista=array();
		if ($rspta) {
			while ($reg = $rspta->fetch_assoc()) {
				$lista[]=array('idusuario'=>(int)$reg['idusuario'], 'nombre'=>trim((string)$reg['nombre']),
					'login'=>(string)$reg['login'], 'puesto'=>(string)$reg['puesto']);
			}
		}
		return $lista;
	}

	public function usuario_activo($idusuario)
	{
		$idusuario=(int)$idusuario;
		return (bool)ejecutarConsultaSimpleFila("SELECT 1 AS si FROM usuario WHERE idusuario='$idusuario' AND estatus=1");
	}

	public function actualizar_senal_usuario($idusuario)
	{
		$idusuario=(int)$idusuario;
		try {
			$reg=ejecutarConsultaSimpleFila("SELECT
					(SELECT sin_leer_usuario FROM soporte_conversacion WHERE idusuario='$idusuario') AS sin_leer,
					(SELECT MAX(idsoporte_mensaje) FROM soporte_mensaje WHERE idusuario='$idusuario') AS ultimo");
			if ($reg) {
				soporte_senal_escribir('u'.$idusuario, (int)$reg['sin_leer'], (int)$reg['ultimo']);
			}
		} catch (Throwable $e) {
		}
	}

	//Para soporte, "sin leer" es el número de conversaciones con mensajes sin leer
	public function actualizar_senal_soporte()
	{
		try {
			$reg=ejecutarConsultaSimpleFila("SELECT
					(SELECT COUNT(*) FROM soporte_conversacion WHERE sin_leer_soporte>0) AS sin_leer,
					(SELECT MAX(idsoporte_mensaje) FROM soporte_mensaje) AS ultimo");
			if ($reg) {
				soporte_senal_escribir('soporte', (int)$reg['sin_leer'], (int)$reg['ultimo']);
			}
		} catch (Throwable $e) {
		}
	}
}
?>
