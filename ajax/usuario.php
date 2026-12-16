<?php
//Cookie de sesión no legible desde JavaScript y no enviada en peticiones iniciadas por otros sitios.
//Aplica a la cookie que se crea o se regenera aquí (en el login), que es la que usa el resto del sistema.
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_samesite', 'Lax');
session_start();
require_once "../modelos/Usuario.php";
require_once "../config/seguridad.php";
//Sesiones activas (columna "Sesión" de usuarios_claves.php)
require_once "../config/sesiones_presencia.php";

$usuario=new Usuario();


switch ($_GET["op"]){
	

	case 'permisos':
		//Obtenemos todos los permisos de la tabla permisos
		require_once "../modelos/Permiso.php";
		$permiso = new Permiso();
		$rspta = $permiso->listar();

		//Obtener los permisos asignados al usuario
		$id=$_GET['id'];
		$marcados = $usuario->listarmarcados($id);
		//Declaramos el array para almacenar todos los permisos marcados
		$valores=array();

		//Almacenar los permisos asignados al usuario en el array
		while ($per = $marcados->fetch_object())
			{
				array_push($valores, $per->idpermiso);
			}

		//Mostramos la lista de permisos en la vista y si están o no marcados
		while ($reg = $rspta->fetch_object())
				{
					$sw=in_array($reg->idpermiso,$valores)?'checked':'';
					echo '<li> <input type="checkbox" '.$sw.'  name="permiso[]" value="'.$reg->idpermiso.'">'.$reg->nombre.'</li>';
				}
	break;

	case 'verificar':
		$logina=isset($_POST['logina']) ? $_POST['logina'] : '';
	    $clavea=isset($_POST['clavea']) ? $_POST['clavea'] : '';

	    //Hash SHA256 en la contraseña
		//$clavehash=hash("SHA256",$clavea);

		//Límite de intentos fallidos y modo mantenimiento (panel de administración, config/ajustes_sistema.php).
		//Las respuestas con "bloqueo" las muestra scripts/login.js; un fallo normal sigue respondiendo null.
		require_once "../modelos/Seguridad.php";
		$seguridad=new Seguridad();
		$ajustes=ajustes_sistema();
		$espera=$seguridad->segundos_bloqueo('login', $logina, $ajustes['login_max_intentos'], $ajustes['login_bloqueo_minutos']);
		if ($espera>0)
		{
			echo json_encode(array('bloqueo'=>true, 'message'=>'Demasiados intentos fallidos. Intente de nuevo en '.Seguridad::texto_espera($espera).'.'));
			break;
		}

		$fetch=$usuario->verificar($logina, $clavea);
		$seguridad->registrar('login', $logina, isset($fetch) ? $fetch->idusuario : null, isset($fetch));

		if (isset($fetch) && !empty($ajustes['mantenimiento_activo']) && !politicas_es_developer((int)$fetch->idusuario))
		{
			echo json_encode(array('bloqueo'=>true, 'message'=>$ajustes['mantenimiento_mensaje']));
			break;
		}

		if (isset($fetch))
	    {
	        //Nuevo id de sesión al iniciar: un id conocido antes del login (fijación de sesión) deja de servir
	        session_regenerate_id(true);
	        //Si en este navegador ya había otra sesión abierta (sin cerrar), deja de contar como activa
	        presencia_cerrar();

	        //Declaramos las variables de sesión
	        $_SESSION['idusuario']=$fetch->idusuario;
	        $_SESSION['nombre']=$fetch->nombre;
	        $_SESSION['imagen']=$fetch->imagen;
	        $_SESSION['login']=$fetch->login;
	        $_SESSION['lugar']=$fetch->lugar;
			$_SESSION['area']=$fetch->area;
			//Inicio del conteo de inactividad (config/politicas.php)
			$_SESSION['ultima_actividad']=time();
			//Un acceso al panel de administración de otra sesión en este navegador no se hereda
			unset($_SESSION['panel_auth'], $_SESSION['panel_inscripcion'], $_SESSION['ctx_menu'], $_SESSION['presencia'], $_SESSION['presencia_admin']);
			//Sesión activa desde ya (sin esperar al primer minuto). La categoría se pregunta a la base: el menú aún no existe.
			presencia_marcar(politicas_es_developer((int)$fetch->idusuario));

	        //Obtenemos los permisos del usuario
	    	$marcados = $usuario->listarmarcados($fetch->idusuario);

	    	//Declaramos el array para almacenar todos los permisos marcados
			$valores=array();

			//Almacenamos los permisos marcados en el array
			while ($per = $marcados->fetch_object())
				{
					array_push($valores, $per->idpermiso);
				}

			//Determinamos los accesos del usuario
			in_array(1,$valores)?$_SESSION['administrador']=1:$_SESSION['administrador']=0;
			in_array(2,$valores)?$_SESSION['agente_ventas1']=1:$_SESSION['agente_ventas1']=0;
			in_array(3,$valores)?$_SESSION['Administrativo']=1:$_SESSION['Administrativo']=0;
			in_array(4,$valores)?$_SESSION['consulta1']=1:$_SESSION['consulta1']=0;
			in_array(5,$valores)?$_SESSION['Produccion']=1:$_SESSION['Produccion']=0;
			

	    }
	    echo json_encode($fetch);
	break;

	case 'salir':
		//La sesión deja de contar como activa (conserva la última actividad)
		presencia_cerrar();
		//Limpiamos las variables de sesión
        session_unset();
        //Destruìmos la sesión
        session_destroy();
        //Redireccionamos al login
        header("Location: ../login.php");

	break;
}
?>