<?php
//Módulo "Flujos del sistema" (flujos.php). Solo para developers (ver modelos/Flujos.php).
session_start();
require_once "../modelos/Accesos.php";
require_once "../modelos/Flujos.php";
require_once "../config/seguridad.php";

$op=isset($_GET['op']) ? $_GET['op'] : '';

header('Content-Type: application/json; charset=utf-8');
if ($op=='exportar')
{
	header('Content-Disposition: attachment; filename="flujos_'.date('Ymd_His').'.json"');
}

if (!isset($_SESSION['idusuario']))
{
	http_response_code(401);
	echo json_encode(array('ok'=>false, 'message'=>'Sesión no iniciada'));
	exit();
}

$idusuario_sesion=(int)$_SESSION['idusuario'];
$accesos=new Accesos();
if (!$accesos->es_developer($idusuario_sesion))
{
	http_response_code(403);
	echo json_encode(array('ok'=>false, 'message'=>'Solo un developer puede usar esta opción.'));
	exit();
}
//Nada de lo que sigue cambia la sesión: se libera para no bloquear las demás pestañas del developer
session_write_close();

//Las operaciones que modifican algo solo se aceptan por POST
$modifican=array('procesar', 'descartar', 'guardar_info', 'reanalizar', 'olvidar', 'guardar_captura', 'borrar_captura', 'procesos_calcular');
if (in_array($op, $modifican) && $_SERVER['REQUEST_METHOD']!='POST')
{
	http_response_code(405);
	echo json_encode(array('ok'=>false, 'message'=>'Use POST.'));
	exit();
}

$flujos=new Flujos();

try {
	switch ($op)
		{
			case 'estado':
				echo json_encode(array('ok'=>true, 'estado'=>$flujos->estado()));
			break;

			//guardar_ajustes se movió al panel de administración (ajax/panel_admin.php), que exige verificación

			case 'procesar':
				//Todos los tramos de una misma consolidación traen el mismo id y suman en la misma fila del historial
				$corrida=isset($_POST['corrida']) && is_string($_POST['corrida']) && preg_match('/^[a-z0-9]{8,32}$/', $_POST['corrida'])
					? $_POST['corrida'] : 'web'.bin2hex(random_bytes(6));
				$origen=isset($_POST['origen']) && in_array($_POST['origen'], array('boton', 'al_abrir'), true) ? $_POST['origen'] : 'boton';
				try {
					$r=$flujos->procesar($corrida, $origen, $idusuario_sesion);
				} catch (Throwable $e) {
					$flujos->registrar_corrida(array('corrida'=>$corrida, 'origen'=>$origen, 'idusuario'=>$idusuario_sesion, 'resultado'=>'error',
						'mensaje'=>$e->getMessage()));
					throw $e;
				}
				echo json_encode(array_merge(array('ok'=>true), $r));
			break;

			case 'descartar':
				$d=$flujos->descartar_pendientes();
				$flujos->registrar_corrida(array('corrida'=>'des'.bin2hex(random_bytes(6)), 'origen'=>'descartar', 'idusuario'=>$idusuario_sesion,
					'archivos_descartados'=>$d['borrados'], 'archivos_no_borrados'=>count($d['fallidos']), 'completo'=>!$d['fallidos'],
					'resultado'=>$d['fallidos'] ? 'error' : 'ok', 'mensaje'=>$d['fallidos'] ? 'No se pudieron borrar: '.implode(', ', $d['fallidos']).'.' : ''));
				echo json_encode(array('ok'=>true, 'archivos'=>$d['borrados'], 'fallidos'=>$d['fallidos']));
			break;

			case 'consolidaciones':
				echo json_encode(array('ok'=>true, 'consolidaciones'=>$flujos->consolidaciones()));
			break;

			//Pestaña Procesos (modelos/Flujos_procesos.php): solo lee las tablas del negocio
			case 'procesos':
				require_once "../modelos/Flujos_procesos.php";
				$procesos=new Flujos_procesos();
				echo json_encode(array_merge(array('ok'=>true), $procesos->obtener()), JSON_INVALID_UTF8_SUBSTITUTE);
			break;

			case 'procesos_calcular':
				require_once "../modelos/Flujos_procesos.php";
				$procesos=new Flujos_procesos();
				echo json_encode($procesos->calcular('boton', $idusuario_sesion));
			break;

			case 'listar':
				echo json_encode(array_merge(array('ok'=>true), $flujos->listar()));
			break;

			case 'detalle':
				$d=$flujos->detalle(isset($_GET['clave']) ? (string)$_GET['clave'] : '');
				echo json_encode(array('ok'=>(bool)$d, 'flujo'=>$d, 'message'=>$d ? '' : 'El flujo no existe.'));
			break;

			case 'guardar_info':
				$ok=$flujos->guardar_info(isset($_POST['clave']) ? $_POST['clave'] : '', isset($_POST['nombre']) ? $_POST['nombre'] : '',
					isset($_POST['notas']) ? $_POST['notas'] : '');
				echo json_encode(array('ok'=>(bool)$ok));
			break;

			case 'reanalizar':
				echo json_encode(array('ok'=>$flujos->reanalizar(isset($_POST['clave']) ? (string)$_POST['clave'] : '')));
			break;

			case 'olvidar':
				echo json_encode(array('ok'=>(bool)$flujos->olvidar(isset($_POST['clave']) ? (string)$_POST['clave'] : '')));
			break;

			case 'mapa':
				echo json_encode(array('ok'=>true, 'tablas'=>$flujos->mapa()));
			break;

			case 'novedades':
				echo json_encode(array('ok'=>true, 'novedades'=>$flujos->novedades()));
			break;

			case 'exportar':
				echo json_encode(array('generado'=>date('Y-m-d H:i:s'), 'flujos'=>$flujos->exportar()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			break;

			case 'guardar_captura':
				$flujos->guardar_captura($idusuario_sesion, isset($_POST['pagina']) ? $_POST['pagina'] : '', isset($_POST['elemento']) ? $_POST['elemento'] : '',
					isset($_POST['titulo']) ? $_POST['titulo'] : '', isset($_POST['imagen']) ? $_POST['imagen'] : '',
					isset($_POST['ancho']) ? $_POST['ancho'] : 0, isset($_POST['alto']) ? $_POST['alto'] : 0);
				echo json_encode(array('ok'=>true));
			break;

			case 'captura':
				$c=$flujos->captura(isset($_GET['id']) ? $_GET['id'] : 0);
				echo json_encode(array('ok'=>(bool)$c, 'captura'=>$c));
			break;

			case 'borrar_captura':
				echo json_encode(array('ok'=>(bool)$flujos->borrar_captura(isset($_POST['id']) ? $_POST['id'] : 0)));
			break;

			default:
				echo json_encode(array('ok'=>false, 'message'=>'Operación no válida.'));
		}
} catch (Throwable $e) {
	echo json_encode(array('ok'=>false, 'message'=>$e->getMessage()));
}
?>
