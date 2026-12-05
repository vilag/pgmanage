<?php
//Señales del chat de soporte: archivos pequeños que dicen si hay mensajes nuevos, SIN usar la base de datos.
//
//El botón de soporte de cada vista pregunta cada pocos segundos si hay algo nuevo (ajax/soporte_estado.php). Si esa
//pregunta abriera una conexión a la base, cada usuario con el sistema abierto gastaría cientos de conexiones por hora
//(el hosting las limita). Por eso la pregunta solo lee un archivo; la base solo se consulta cuando el archivo dice que
//cambió algo, o cuando el usuario abre el chat.
//
//La base (tablas soporte_conversacion y soporte_mensaje) es la fuente de verdad: modelos/Soporte.php reescribe estos
//archivos después de cada mensaje o lectura. Si se borran (por ejemplo, al limpiar /tmp), el aviso de mensajes sin leer
//se pierde hasta el siguiente mensaje, pero ningún mensaje se pierde.
//Los archivos solo guardan números (mensajes sin leer y el ID del último mensaje), nunca el texto.
//
//Carpeta: la constante SOPORTE_CARPETA_DATOS (si se define en config/global.php) o una carpeta dentro de la carpeta
//temporal del sistema, distinta para cada copia del proyecto (QA y producción no se mezclan).

if (!function_exists('soporte_carpeta'))
{
	function soporte_carpeta()
	{
		static $carpeta=null;
		if ($carpeta===null) {
			if (defined('SOPORTE_CARPETA_DATOS') && SOPORTE_CARPETA_DATOS!='') {
				$carpeta=rtrim(str_replace('\\', '/', (string)SOPORTE_CARPETA_DATOS), '/');
			} else {
				$carpeta=rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/').'/pgmanage_soporte_'
					.substr(md5(str_replace('\\', '/', dirname(__DIR__))), 0, 10);
			}
			if (!is_dir($carpeta)) {
				@mkdir($carpeta, 0700, true);
			}
		}
		return $carpeta;
	}

	//'soporte' (bandeja de los developers) o 'u<idusuario>' (conversación de un usuario)
	function soporte_senal_archivo($clave)
	{
		if (!preg_match('/^(soporte|u\d{1,10})$/', $clave)) {
			return '';
		}
		return soporte_carpeta().'/'.$clave.'.json';
	}

	//array('sin_leer'=>int, 'ultimo'=>int) o null si no existe o no se pudo leer
	function soporte_senal_leer($clave)
	{
		$archivo=soporte_senal_archivo($clave);
		if ($archivo=='' || !is_file($archivo)) {
			return null;
		}
		$f=@fopen($archivo, 'rb');
		if (!$f) {
			return null;
		}
		@flock($f, LOCK_SH);
		$contenido=stream_get_contents($f);
		@flock($f, LOCK_UN);
		fclose($f);
		$datos=json_decode((string)$contenido, true);
		if (!is_array($datos)) {
			return null;
		}
		return array('sin_leer'=>isset($datos['sin_leer']) ? (int)$datos['sin_leer'] : 0,
			'ultimo'=>isset($datos['ultimo']) ? (int)$datos['ultimo'] : 0);
	}

	//Nunca interrumpe a quien la llama: si la carpeta no se puede escribir, solo se pierde el aviso
	function soporte_senal_escribir($clave, $sin_leer, $ultimo)
	{
		$archivo=soporte_senal_archivo($clave);
		if ($archivo=='') {
			return false;
		}
		$json=json_encode(array('sin_leer'=>max(0, (int)$sin_leer), 'ultimo'=>max(0, (int)$ultimo)));
		return @file_put_contents($archivo, $json, LOCK_EX)!==false;
	}
}
?>
