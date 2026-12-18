<?php 
require_once "global.php";
//Hora local de México para PHP (date(), strtotime()...) y, más abajo, para MySQL (NOW(), CURDATE()...)
require_once __DIR__."/zona_horaria.php";
//Captura de flujos del módulo de developers: sin config/entorno_dev.php no hace nada
require_once __DIR__."/flujos_captura.php";
//Registro de errores del panel de administración (pestaña Errores): antes de conectar, para anotar también las fallas
//de conexión. Sin la base.
require_once __DIR__."/errores_registro.php";
errores_iniciar();
//Monitor BD del panel de administración: mide la conexión y las consultas sin usar la base. Apagado, la conexión es
//un mysqli normal.
require_once __DIR__."/monitor_bd.php";
$monitor_bd_activo = monitor_iniciar();

try {
	$conexion = $monitor_bd_activo
		? new MonitorMysqli(DB_HOST,DB_USERNAME,DB_PASSWORD,DB_NAME)
		: new mysqli(DB_HOST,DB_USERNAME,DB_PASSWORD,DB_NAME);
} catch (Throwable $e) {
	//PHP 8.1 o mayor lanza la falla de conexión como excepción: se anota en el monitor y sigue igual que antes
	if ($monitor_bd_activo) monitor_conectado($e->getCode() ? $e->getCode() : -1);
	throw $e;
}

mysqli_query( $conexion, 'SET NAMES "'.DB_ENCODE.'"');

//Si tenemos un posible error en la conexión lo devolvemos como JSON
if (mysqli_connect_errno())
{
	if ($monitor_bd_activo) monitor_conectado(mysqli_connect_errno());
	header('Content-Type: application/json');
	http_response_code(503);
	echo json_encode(['error' => true, 'message' => 'Falló conexión a la base de datos: '.mysqli_connect_error()]);
	exit();
}

//NOW(), CURDATE() y FROM_UNIXTIME() en hora local, no en la del servidor (UTC en Hostinger)
mysqli_query($conexion, "SET time_zone='".zona_horaria_mysql()."'");
//Tiempo de conexión, con SET NAMES y la zona horaria
if ($monitor_bd_activo) monitor_conectado();

if (!function_exists('ejecutarConsulta'))
{
	function ejecutarConsulta($sql)
	{
		global $conexion;
		$query = $conexion->query($sql);
		if (isset($GLOBALS['flujo_captura'])) flujo_sql($sql, $query);
		return $query;
	}

	function ejecutarConsultaSimpleFila($sql)
	{
		global $conexion;
		$query = $conexion->query($sql);
		if (isset($GLOBALS['flujo_captura'])) flujo_sql($sql, $query);
		$row = $query->fetch_assoc();
		return $row;
	}

	function ejecutarConsulta_retornarID($sql)
	{
		global $conexion;
		$query = $conexion->query($sql);
		if (isset($GLOBALS['flujo_captura'])) flujo_sql($sql, $query);
		return $conexion->insert_id;
	}


	function limpiarCadena($str)
	{
		global $conexion;
		$str = mysqli_real_escape_string($conexion,trim($str));
		return htmlspecialchars($str);
	}
}

//Modo mantenimiento y cierre por inactividad (panel de administración). Corre una sola vez por petición.
require_once __DIR__."/politicas.php";
politicas_aplicar();
?>