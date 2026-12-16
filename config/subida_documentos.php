<?php
//Subida de documentos de pedidos a files/<carpeta>/ (comprobantes, licitaciones). La usan ajax/diseno.php y
//ajax/nuevo_pedido.php.
//
//Antes cualquiera, sin sesión, podía subir cualquier archivo (incluido .php) con el nombre y la carpeta que quisiera
//(incluso fuera de files/ con ".."). Ahora:
// - exige sesión iniciada;
// - la carpeta solo puede ser un número (id del pedido o de la precarga);
// - solo se aceptan los tipos de documento que se usan en el sistema (SUBIDA_EXTENSIONES);
// - el nombre se limpia: sin rutas, sin caracteres que rompan el enlace o el SQL (#, %, comillas...), sin punto inicial;
// - se rechaza un archivo con código PHP dentro, aunque tenga extensión de documento;
// - si ya existe un archivo con el mismo nombre en la carpeta no se sobrescribe: se le agrega " (2)", " (3)"...
//Los nombres que se guardan solo tienen letras, números, espacio, punto, guion, guion bajo y paréntesis, así que
//son seguros en las consultas y en los enlaces que ya arman los modelos y las vistas.

if (!function_exists('subida_guardar'))
{
	//Tipos de documento permitidos (los que se han subido al sistema hasta 2026-10). Para aceptar otro, agregarlo aquí.
	//No agregar nunca extensiones que el servidor pueda ejecutar o que el navegador pueda mostrar como página (html, svg).
	define('SUBIDA_EXTENSIONES', 'pdf,doc,docx,xls,xlsx,csv,txt,ppt,pptx,odt,ods,jpg,jpeg,png,gif,webp,bmp,heic,zip,rar,7z,xml');
	define('SUBIDA_MAX_BYTES', 52428800);
	//Largo máximo del nombre sin extensión. Con prefijo ("1_"), " (200)" y ".xlsx" queda en 91 caracteres: en
	//documentos.nombre ya hay nombres de 92, así que cabe aunque no se conozca el largo exacto de la columna.
	define('SUBIDA_MAX_NOMBRE', 78);

	//Termina la petición si no hay sesión iniciada. No deja la sesión abierta (no bloquea las demás peticiones).
	function subida_exigir_sesion()
	{
		//Una cookie de sesión con caracteres no válidos hace que session_start() emita una advertencia; si el servidor
		//muestra los errores, saldría antes de la respuesta (con rutas internas) y se perdería el 401
		$iniciada=session_status()==PHP_SESSION_ACTIVE || (session_status()==PHP_SESSION_NONE && @session_start());
		$idusuario=$iniciada && isset($_SESSION['idusuario']) ? (int)$_SESSION['idusuario'] : 0;
		if ($iniciada) {
			session_write_close();
		}
		if ($idusuario<=0) {
			http_response_code(401);
			echo json_encode(array('error'=>true, 'message'=>'Su sesión terminó. Vuelva a iniciar sesión e intente de nuevo.'));
			exit();
		}
		return $idusuario;
	}

	//Id de la carpeta (pedido o precarga): solo dígitos. '' si no es válido.
	//La precarga es idusuario+fecha y hora juntos y puede pasar del entero más grande de PHP: se valida como texto.
	function subida_carpeta($valor)
	{
		$valor=is_scalar($valor) ? trim((string)$valor) : '';
		return preg_match('/^[1-9][0-9]{0,24}$/', $valor) ? $valor : '';
	}

	//Nombre de archivo limpio, sin la extensión validada. '' si no queda nada usable.
	function subida_nombre_seguro($nombre)
	{
		$nombre=is_scalar($nombre) ? (string)$nombre : '';
		//Algunos navegadores mandan la ruta completa (C:\fakepath\...)
		$nombre=preg_replace('/^.*[\\\\\/]/', '', $nombre);
		if (!mb_check_encoding($nombre, 'UTF-8')) {
			$nombre=mb_convert_encoding($nombre, 'UTF-8', 'Windows-1252');
		}
		//\p{M}: acentos combinados (Mac y iPhone escriben "é" como "e" + acento)
		$nombre=preg_replace('/[^\p{L}\p{M}\p{N} ._\-()]/u', '_', $nombre);
		$nombre=preg_replace('/\s+/u', ' ', $nombre);
		$nombre=preg_replace('/_{2,}/', '_', $nombre);
		//Sin puntos ni espacios al inicio (.htaccess, archivos ocultos) ni al final
		$nombre=trim($nombre, " ._");
		return $nombre===null ? '' : $nombre;
	}

	function subida_extension($nombre)
	{
		$punto=strrpos($nombre, '.');
		return $punto===false ? '' : strtolower(substr($nombre, $punto+1));
	}

	//Nombre con el que se guardaría (o se buscaría) un archivo: limpio y con extensión permitida.
	//Devuelve array('nombre'=>..., 'error'=>'').
	function subida_nombre_final($nombre_original)
	{
		$nombre=subida_nombre_seguro($nombre_original);
		$extension=subida_extension($nombre);
		if ($nombre=='' || $extension=='') {
			return array('nombre'=>'', 'error'=>'El archivo debe tener nombre y extensión (por ejemplo .pdf).');
		}
		if (!in_array($extension, explode(',', SUBIDA_EXTENSIONES))) {
			return array('nombre'=>'', 'error'=>'No se permiten archivos .'.$extension.'. Tipos permitidos: '.str_replace(',', ', ', SUBIDA_EXTENSIONES).'.');
		}
		$base=substr($nombre, 0, -strlen($extension)-1);
		//Una sola extensión: "factura.php.pdf" queda "factura_php.pdf"
		$base=trim(str_replace('.', '_', $base), " _");
		if ($base=='') {
			$base='documento';
		}
		if (mb_strlen($base)>SUBIDA_MAX_NOMBRE) {
			$base=rtrim(mb_substr($base, 0, SUBIDA_MAX_NOMBRE), " _");
		}
		return array('nombre'=>$base.'.'.strtolower($extension), 'error'=>'');
	}

	//Guarda el archivo del campo $campo en files/<carpeta>/<prefijo><nombre>.
	//Devuelve array('ok'=>true, 'nombre'=>...) o array('ok'=>false, 'message'=>...).
	function subida_guardar($campo, $carpeta, $prefijo='')
	{
		$errores=array(
			UPLOAD_ERR_INI_SIZE=>'El archivo es más grande de lo que permite el servidor.',
			UPLOAD_ERR_FORM_SIZE=>'El archivo es demasiado grande.',
			UPLOAD_ERR_PARTIAL=>'El archivo se subió incompleto. Intente de nuevo.',
			UPLOAD_ERR_NO_FILE=>'No se seleccionó ningún archivo.',
		);
		if (!isset($_FILES[$campo]) || !is_array($_FILES[$campo]) || is_array($_FILES[$campo]['name'])) {
			return array('ok'=>false, 'message'=>'No se recibió ningún archivo.');
		}
		$archivo=$_FILES[$campo];
		if ($archivo['error']!=UPLOAD_ERR_OK) {
			return array('ok'=>false, 'message'=>isset($errores[$archivo['error']]) ? $errores[$archivo['error']] : 'No se pudo recibir el archivo (error '.(int)$archivo['error'].').');
		}
		if (!is_uploaded_file($archivo['tmp_name'])) {
			return array('ok'=>false, 'message'=>'No se recibió ningún archivo.');
		}
		if ($archivo['size']>SUBIDA_MAX_BYTES) {
			return array('ok'=>false, 'message'=>'El archivo pesa más de '.round(SUBIDA_MAX_BYTES/1048576).' MB.');
		}
		if ($archivo['size']==0) {
			return array('ok'=>false, 'message'=>'El archivo está vacío.');
		}

		$carpeta=subida_carpeta($carpeta);
		if ($carpeta=='') {
			return array('ok'=>false, 'message'=>'Pedido no válido. Recargue la página e intente de nuevo.');
		}

		$final=subida_nombre_final($archivo['name']);
		if ($final['error']!='') {
			return array('ok'=>false, 'message'=>$final['error']);
		}

		//Un documento no lleva código PHP: si lo trae, es un intento de subir un script con otra extensión.
		//Solo "<?php": secuencias más cortas como "<?=" aparecen al azar en fotos e imágenes y las rechazarían.
		$inicio=(string)@file_get_contents($archivo['tmp_name'], false, null, 0, 65536);
		if (stripos($inicio, '<?php')!==false) {
			return array('ok'=>false, 'message'=>'El archivo no es un documento válido.');
		}

		$base_files=realpath(__DIR__.'/../files');
		if ($base_files===false) {
			return array('ok'=>false, 'message'=>'No existe la carpeta de documentos del servidor.');
		}
		$directorio=$base_files.DIRECTORY_SEPARATOR.$carpeta;
		//La captura anterior sube varios documentos a la vez, cada uno en su petición: si otra creó la carpeta entre la
		//revisión y el mkdir, este falla pero la carpeta ya existe
		if (!is_dir($directorio) && !@mkdir($directorio, 0755, true) && !is_dir($directorio)) {
			return array('ok'=>false, 'message'=>'No se pudo crear la carpeta del pedido en el servidor.');
		}

		//Sin sobrescribir: "Factura.pdf", "Factura (2).pdf", "Factura (3).pdf"...
		$extension=subida_extension($final['nombre']);
		$base=substr($final['nombre'], 0, -strlen($extension)-1);
		$nombre=$prefijo.$final['nombre'];
		for ($n=2; file_exists($directorio.DIRECTORY_SEPARATOR.$nombre); $n++) {
			if ($n>200) {
				return array('ok'=>false, 'message'=>'Ya hay demasiados archivos con ese nombre en el pedido.');
			}
			$nombre=$prefijo.$base.' ('.$n.').'.$extension;
		}

		if (!@move_uploaded_file($archivo['tmp_name'], $directorio.DIRECTORY_SEPARATOR.$nombre)) {
			return array('ok'=>false, 'message'=>'No se pudo guardar el archivo en el servidor.');
		}
		@chmod($directorio.DIRECTORY_SEPARATOR.$nombre, 0644);
		return array('ok'=>true, 'nombre'=>$nombre, 'ruta'=>$directorio.DIRECTORY_SEPARATOR.$nombre);
	}

	//Si no se pudo registrar el documento en la base, se borra el archivo (si no, quedaría en disco sin aparecer en
	//el pedido) y se avisa al usuario
	function subida_deshacer($subida)
	{
		if (!empty($subida['ruta'])) {
			@unlink($subida['ruta']);
		}
		subida_responder_error('No se pudo registrar el documento. Intente de nuevo.');
	}

	//Respuesta de error para los AJAX de subida
	function subida_responder_error($mensaje)
	{
		echo json_encode(array('error'=>true, 'message'=>$mensaje));
	}
}
?>
