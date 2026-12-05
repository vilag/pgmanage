<?php
//Revisión periódica del chat de soporte (scripts/soporte_chat.js y scripts/soporte.js).
//NO abre conexión a la base de datos: solo lee el archivo de señal (ver config/soporte_senal.php).
//Devuelve cuántos mensajes (o conversaciones, para soporte) hay sin leer y el ID del último mensaje; si cambió, el
//navegador pide los mensajes a ajax/soporte.php.
//read_and_close: lee la sesión sin escribirla. Una sesión que se abre y se guarda se renueva, y como esta petición se
//repite cada pocos segundos, la sesión de quien deja una pestaña abierta nunca caducaría por inactividad.
session_start(array('read_and_close'=>true));
require_once "../config/seguridad.php";
require_once "../config/soporte_senal.php";

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['idusuario']))
{
	http_response_code(401);
	echo json_encode(array('ok'=>false, 'message'=>'Sesión no iniciada'));
	exit();
}

//Cierre por inactividad (panel de administración): esta revisión periódica no cuenta como actividad y, si la sesión
//ya caducó, avisa para que el navegador deje de preguntar. Ajustes de la copia en archivo, sin base.
require_once "../config/ajustes_sistema.php";
$ajustes=ajustes_sistema(false);
$limite=(int)$ajustes['sesion_inactividad_minutos']*60;
if ($limite>0 && !empty($_SESSION['ultima_actividad']) && time()-(int)$_SESSION['ultima_actividad']>$limite)
{
	http_response_code(401);
	echo json_encode(array('ok'=>false, 'message'=>'Su sesión se cerró por inactividad.'));
	exit();
}

$idusuario=(int)$_SESSION['idusuario'];
//Si es developer sale del menú guardado en la sesión (header_selector.php), para no consultar la base. Aquí solo
//decide qué número se devuelve; los mensajes se piden a ajax/soporte.php, que sí revisa la categoría en la base.
$es_soporte=isset($_SESSION['ctx_menu']['ctx']['es_developer']) && $_SESSION['ctx_menu']['idusuario']==$idusuario
	&& !empty($_SESSION['ctx_menu']['ctx']['es_developer']);

$senal=soporte_senal_leer($es_soporte ? 'soporte' : 'u'.$idusuario);
//senal_ok=false: la carpeta de señales no se puede escribir, así que nunca avisaría de nada. El navegador entonces
//pide los mensajes a la base de vez en cuando, solo mientras el chat está abierto.
$carpeta=soporte_carpeta();
echo json_encode(array('ok'=>true, 'soporte'=>$es_soporte, 'senal_ok'=>is_dir($carpeta) && is_writable($carpeta),
	'sin_leer'=>$senal ? $senal['sin_leer'] : 0, 'ultimo'=>$senal ? $senal['ultimo'] : 0));
?>
