<?php
//PLANTILLA del archivo config/entorno_dev.php, que activa el módulo "Flujos del sistema" (flujos.php).
//
//Copie este archivo como config/entorno_dev.php en el servidor donde se quieran aprender los flujos (primero QA).
//config/entorno_dev.php está en .gitignore: no se sube a git. Sin ese archivo no se captura nada y el módulo
//queda desactivado. Aun con el archivo, la captura empieza pausada hasta que un developer la activa en el módulo.

return array(

	//Carpeta donde se guardan los eventos capturados (antes de consolidarlos en la base) y los ajustes del módulo.
	//Debe estar FUERA de la carpeta pública del sitio y PHP debe poder escribir en ella; si no existe, el módulo
	//la crea. En Docker: '/tmp/pgmanage_flujos'. En Hostinger: una carpeta junto a public_html, no dentro.
	'carpeta_datos' => '/tmp/pgmanage_flujos',
);
