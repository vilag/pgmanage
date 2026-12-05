<?php
//Módulo "Refrescar QA" (qa_refresco.php). Solo para developers y solo en QA (ver modelos/QaRefresco.php).
session_start();
require_once "../modelos/Accesos.php";
require_once "../modelos/QaRefresco.php";
require_once "../config/seguridad.php";

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['idusuario']))
{
	http_response_code(401);
	echo json_encode(array('ok'=>false, 'message'=>'Sesión no iniciada'));
	exit();
}

$idusuario_sesion=(int)$_SESSION['idusuario'];
$trabajo_sesion=isset($_SESSION['qa_refresco_trabajo']) ? (int)$_SESSION['qa_refresco_trabajo'] : 0;
$ip=isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
$op=isset($_GET['op']) ? $_GET['op'] : '';

$qa=new QaRefresco();

//Durante un refresco la tabla usuario se borra y se vuelve a crear: los pasos de un trabajo en curso se
//autorizan con el trabajo guardado en la sesión de quien lo inició, sin consultar la base de usuarios.
if ($op=='paso')
{
	session_write_close();
	$id=(int)$_POST['id'];
	try {
		$t=$qa->trabajo($id);
		if (!$t || $id!=$trabajo_sesion || (int)$t['idusuario']!=$idusuario_sesion) {
			http_response_code(403);
			echo json_encode(array('ok'=>false, 'message'=>'Este trabajo no pertenece a su sesión.'));
			exit();
		}
		$r=$qa->paso($id);
		echo json_encode(array('ok'=>true, 'estado'=>$r['estado'], 'fase'=>$r['fase'], 'progreso'=>$r['progreso'], 'lineas'=>$r['lineas'],
			'ocupado'=>!empty($r['ocupado'])));
	} catch (Throwable $e) {
		echo json_encode(array('ok'=>false, 'message'=>$e->getMessage()));
	}
	exit();
}

//El resto de las operaciones: solo developers
$accesos=new Accesos();
if (!$accesos->es_developer($idusuario_sesion))
{
	http_response_code(403);
	echo json_encode(array('ok'=>false, 'message'=>'Solo un developer puede usar esta opción.'));
	exit();
}

try {
	switch ($op)
		{
			case 'estado':
				session_write_close();
				$probar=isset($_POST['probar_origen']) && $_POST['probar_origen']==1;
				$v=$qa->verificaciones($probar);
				$activo=null;
				try {
					$activo=$qa->trabajo_activo();
				} catch (Throwable $e) {
				}
				$c=$qa->config();
				echo json_encode(array(
					'ok'=>true,
					'verificaciones'=>$v,
					'bloqueado'=>QaRefresco::hay_bloqueos($v),
					'origen_escribe'=>QaRefresco::origen_puede_escribir($v),
					'destino'=>$c ? $c['destino_base'] : '',
					'activo'=>$activo ? array('id'=>(int)$activo['idqa_refresco'], 'tipo'=>$activo['tipo'], 'fase'=>$activo['fase'],
						'progreso'=>(int)$activo['progreso'], 'propio'=>(int)$activo['idqa_refresco']==$trabajo_sesion,
						'abandonado'=>strtotime($activo['fecha_actualizacion'])<time()-600) : null
				));
			break;

			case 'iniciar':
				$id=$qa->iniciar($idusuario_sesion, isset($_POST['confirmacion']) ? (string)$_POST['confirmacion'] : '',
					isset($_POST['acepta_origen_escribe']) && $_POST['acepta_origen_escribe']==1, $ip);
				$_SESSION['qa_refresco_trabajo']=$id;
				echo json_encode(array('ok'=>true, 'id'=>$id));
			break;

			case 'restaurar':
				$id=$qa->iniciar_restauracion($idusuario_sesion, isset($_POST['archivo']) ? (string)$_POST['archivo'] : '',
					isset($_POST['confirmacion']) ? (string)$_POST['confirmacion'] : '', $ip);
				$_SESSION['qa_refresco_trabajo']=$id;
				echo json_encode(array('ok'=>true, 'id'=>$id));
			break;

			//Cancela el trabajo propio, o uno abandonado (más de 10 minutos sin avanzar)
			case 'cancelar':
				$id=(int)$_POST['id'];
				$t=$qa->trabajo($id);
				$abandonado=$t && strtotime($t['fecha_actualizacion'])<time()-600;
				if (!$t || ($id!=$trabajo_sesion && !$abandonado)) {
					echo json_encode(array('ok'=>false, 'message'=>'Solo puede cancelar su propio trabajo o uno abandonado.'));
					exit();
				}
				echo json_encode(array('ok'=>$qa->cancelar($id)));
			break;

			case 'historial':
				session_write_close();
				echo json_encode(array('ok'=>true, 'historial'=>$qa->historial(), 'respaldos'=>$qa->respaldos()));
			break;

			case 'bitacora':
				session_write_close();
				$t=$qa->trabajo((int)$_GET['id']);
				echo json_encode(array('ok'=>(bool)$t, 'bitacora'=>$t ? (string)$t['bitacora'] : ''));
			break;

			default:
				echo json_encode(array('ok'=>false, 'message'=>'Operación no válida.'));
		}
} catch (Throwable $e) {
	echo json_encode(array('ok'=>false, 'message'=>$e->getMessage()));
}
?>
