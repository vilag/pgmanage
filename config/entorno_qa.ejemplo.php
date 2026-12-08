<?php
//PLANTILLA del archivo config/entorno_qa.php, que activa el módulo "Refrescar QA" (qa_refresco.php).
//
//Copie este archivo como config/entorno_qa.php SOLO en el servidor de QA y llene los datos.
//config/entorno_qa.php está en .gitignore: NUNCA debe subirse a git ni existir en producción.
//Sin ese archivo el módulo queda desactivado. Aunque existiera en producción, el módulo se bloquea porque
//la base del sistema (DB_NAME de config/global.php) no coincide con 'destino_base'.

return array(

	//Base de QA que se va a REEMPLAZAR. Debe ser exactamente igual a DB_NAME de config/global.php.
	'destino_base' => 'u690371019_pgmanage_qa',

	//Producción (origen). Solo se lee: el módulo solo permite consultas SELECT y SHOW y abre la sesión
	//en modo solo lectura. Use un usuario de base de datos dedicado a esto (ver docs/refrescar_qa.md).
	'origen' => array(
		'host'    => '',
		'puerto'  => 3306,
		'usuario' => '',
		'clave'   => '',
		'base'    => '',
	),

	//Contraseña que tendrán en QA los usuarios copiados de producción, para poder entrar a probar.
	//'' = una contraseña aleatoria distinta para cada usuario (nadie podrá entrar con ellos).
	//Las cuentas developer de QA conservan su propia contraseña.
	'clave_pruebas' => '',

	//Carpeta donde se guarda el respaldo de QA antes de cada refresco. Debe estar FUERA de la carpeta
	//pública del sitio (el respaldo contiene todos los datos). En Docker: '/tmp/pgmanage_respaldos_qa'.
	'carpeta_respaldos' => '/tmp/pgmanage_respaldos_qa',

	//Respaldos que se conservan; los más viejos se borran.
	'respaldos_a_conservar' => 3,

	//Scripts que se vuelven a aplicar en QA después de copiar producción: los cambios que QA tiene y
	//producción todavía no. Todos deben poder ejecutarse más de una vez. Cuando un cambio ya esté en
	//producción se puede quitar de la lista (dejarlo no hace daño).
	'scripts_despues' => array(
		'sql/2026_10_28_accesos_menu.sql',
		'sql/2026_10_28_categorias_usuario.sql',
		'sql/2026_10_29_bloqueos_accesos.sql',
		'sql/2026_10_29_bitacora_accesos.sql',
		'sql/2026_10_29_menu_global.sql',
		'sql/2026_10_29_developer.sql',
		'sql/2026_10_30_flujos.sql',
		'sql/2026_10_31_flujos_consolidacion.sql',
		'sql/2026_12_07_flujos_procesos.sql',
	),
);
