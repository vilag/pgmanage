<?php 
require_once "global.php";
//Captura de flujos del módulo de developers: sin config/entorno_dev.php no hace nada
require_once __DIR__."/flujos_captura.php";

$conexion = new mysqli(DB_HOST,DB_USERNAME,DB_PASSWORD,DB_NAME);

mysqli_query( $conexion, 'SET NAMES "'.DB_ENCODE.'"');

//Si tenemos un posible error en la conexión lo devolvemos como JSON
if (mysqli_connect_errno())
{
	header('Content-Type: application/json');
	http_response_code(503);
	echo json_encode(['error' => true, 'message' => 'Falló conexión a la base de datos: '.mysqli_connect_error()]);
	exit();
}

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