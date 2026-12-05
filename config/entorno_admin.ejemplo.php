<?php
//PLANTILLA del archivo config/entorno_admin.php, que activa el panel de administración (panel_admin.php).
//
//Copie este archivo como config/entorno_admin.php en cada servidor (QA y producción, con valores DISTINTOS) y
//reemplace los dos valores. config/entorno_admin.php está en .gitignore: nunca se sube a git.
//El panel muestra valores nuevos generados al azar para copiar aquí, si no puede usar la línea de comandos.
//
//Por qué existe: las contraseñas del sistema están en la base en texto plano. Lo que está aquí no está en la base,
//así que quien logre leer la base no puede entrar al panel. Ver docs/panel_admin.md.

return array(

	//Llave con la que se cifra el secreto del código de verificación (TOTP) de cada developer: 32 bytes en base64.
	//Generar con:  php -r "echo base64_encode(random_bytes(32));"
	//Si se cambia, los developers deben volver a inscribir su código (ver docs/panel_admin.md).
	'llave_cifrado' => 'CAMBIE_ESTE_VALOR',

	//Se pide UNA vez, al configurar el código de verificación por primera vez. Así, quien conozca la contraseña de un
	//developer no puede inscribir su propio teléfono. Mínimo 16 caracteres.
	//Generar con:  php -r "echo bin2hex(random_bytes(12));"
	'codigo_inscripcion' => 'CAMBIE_ESTE_VALOR',
);
