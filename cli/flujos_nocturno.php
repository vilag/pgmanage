<?php
//Consolidación nocturna del módulo "Flujos del sistema" (flujos.php). Solo se ejecuta desde la línea de comandos,
//con un Cron Job del servidor programado CADA HORA:
//    0 * * * *   php /ruta/del/sistema/cli/flujos_nocturno.php
//El script solo trabaja a las 3:00 a.m. de Guadalajara, una vez por día; en las demás horas termina sin abrir la
//base. Así funciona igual sin importar la zona horaria del servidor.
//Para probarlo a cualquier hora:   php cli/flujos_nocturno.php --ahora
//
//Hace lo mismo que el botón "Consolidar ahora" del módulo, pero con UNA sola conexión a la base para todo, y después
//borra los archivos de eventos sin consolidar de hace más de los días de los ajustes ("dias_conservar") y recalcula
//la pestaña Procesos (modelos/Flujos_procesos.php, solo lectura de las tablas del negocio).
//Cada ejecución queda en el historial de consolidaciones (tabla dev_flujo_consolidacion, pestaña Consolidaciones),
//incluso si falla la conexión a la base, y la última en nocturna.json de la carpeta de datos.
//Sin config/entorno_dev.php, o con la consolidación nocturna apagada en los ajustes, no hace nada.

if (PHP_SAPI!=='cli') {
	http_response_code(404);
	exit();
}

const NOCTURNA_HORA=3;
//Tope de la consolidación: un día al tope de MB se consolida en mucho menos
const NOCTURNA_SEGUNDOS=300;

require_once __DIR__.'/../config/flujos_captura.php';

function nocturna_leer($carpeta)
{
	$n=is_file($carpeta.'/nocturna.json') ? json_decode((string)@file_get_contents($carpeta.'/nocturna.json'), true) : null;
	return is_array($n) ? $n : array();
}

function nocturna_guardar($carpeta, $registro)
{
	$temporal=$carpeta.'/nocturna.json.'.uniqid().'.tmp';
	if (@file_put_contents($temporal, json_encode($registro, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE))===false
			|| !@rename($temporal, $carpeta.'/nocturna.json')) {
		@unlink($temporal);
		fwrite(STDERR, "No se pudo escribir $carpeta/nocturna.json\n");
	}
}

$forzar=in_array('--ahora', $argv);
$carpeta=flujo_carpeta();
if ($carpeta=='' || !is_dir($carpeta)) {
	if ($forzar) {
		echo "Módulo desactivado: falta config/entorno_dev.php o su carpeta de datos todavía no existe.\n";
	}
	exit(0);
}
$ajustes=flujo_ajustes();
$ahora=flujo_ahora();
$hoy=$ahora->format('Y-m-d');
if (!$forzar) {
	$anterior=nocturna_leer($carpeta);
	if (empty($ajustes['nocturna']) || (int)$ahora->format('G')!=NOCTURNA_HORA || (isset($anterior['fecha']) && $anterior['fecha']==$hoy)) {
		exit(0);
	}
}

$corrida='noc'.$ahora->format('Ymd').bin2hex(random_bytes(4));
$registro=array(
	'corrida'=>$corrida,
	'fecha'=>$hoy,
	'inicio'=>$ahora->format('Y-m-d H:i:s'),
	'fin'=>null,
	'resultado'=>'en_curso',
	'eventos'=>0,
	'flujos'=>0,
	'novedades'=>0,
	'completo'=>false,
	'archivos_consolidados'=>0,
	'archivos_descartados'=>0,
	'archivos_no_borrados'=>0,
	'mensaje'=>''
);
//Se anota antes de abrir la base: si la conexión falla, config/Conexion.php termina el proceso y aquí queda el error,
//también en el historial (en archivo, porque la base no responde; pasa a la tabla en la siguiente consolidación)
nocturna_guardar($carpeta, $registro);
register_shutdown_function(function () use (&$registro, $carpeta) {
	if ($registro['resultado']!='en_curso') {
		return;
	}
	$error=error_get_last();
	//Solo la primera línea del error, sin la ruta del archivo ni la traza
	$detalle=$error ? preg_replace('/ in \S+:\d+$/', '', strtok((string)$error['message'], "\n")) : '';
	$registro['resultado']='error';
	$registro['fin']=flujo_ahora()->format('Y-m-d H:i:s');
	$registro['mensaje']='Se interrumpió'.($detalle!='' ? ': '.substr($detalle, 0, 300) : ' (¿falló la conexión a la base?)');
	nocturna_guardar($carpeta, $registro);
	flujo_corrida_sin_base(array('corrida'=>$registro['corrida'], 'origen'=>'nocturna', 'inicio'=>$registro['inicio'], 'fin'=>$registro['fin'],
		'completo'=>false, 'resultado'=>'error', 'mensaje'=>$registro['mensaje']));
});

require_once __DIR__.'/../modelos/Flujos.php';
$flujos=new Flujos();
$limite=microtime(true)+NOCTURNA_SEGUNDOS;
$ocupado=false;
$fallo=false;
$mensajes=array();

try {
	do {
		$r=$flujos->procesar($corrida, 'nocturna', 0);
		if ($r['ocupado']) {
			$ocupado=true;
			$mensajes[]='Un developer estaba consolidando desde el módulo; lo que falte se consolida al abrirlo o mañana.';
			break;
		}
		$registro['eventos']+=$r['eventos'];
		$registro['flujos']+=$r['flujos'];
		$registro['novedades']+=$r['novedades'];
		$registro['archivos_consolidados']+=$r['archivos_consolidados'];
		$registro['archivos_no_borrados']+=$r['archivos_no_borrados'];
		$registro['completo']=$r['completo'];
	} while (!$r['completo'] && microtime(true)<$limite);
	if (!$registro['completo'] && !$ocupado) {
		$mensajes[]='Quedaron eventos pendientes por el tope de '.NOCTURNA_SEGUNDOS.' segundos; se consolidan mañana o al abrir el módulo.';
	}
} catch (Throwable $e) {
	$fallo=true;
	$mensajes[]='Consolidación: '.$e->getMessage();
}

//La limpieza no depende de que la consolidación haya funcionado: es la protección del disco
$descartados=0;
$fallidos=array();
if (!$ocupado) {
	try {
		$d=$flujos->descartar_pendientes(max(1, (int)$ajustes['dias_conservar']));
		$descartados=$d['borrados'];
		$fallidos=$d['fallidos'];
		if ($fallidos) {
			$mensajes[]='Limpieza: no se pudieron borrar '.implode(', ', $fallidos).'.';
		}
	} catch (Throwable $e) {
		$fallo=true;
		$mensajes[]='Limpieza: '.$e->getMessage();
	}
}
$registro['archivos_descartados']=$descartados;
$registro['archivos_no_borrados']+=count($fallidos);

//Pestaña Procesos: resumen de pedido -> OP -> salida, de solo lectura sobre las tablas del negocio (unos segundos)
require_once __DIR__.'/../modelos/Flujos_procesos.php';
$procesos=new Flujos_procesos();
try {
	if (!$procesos->tabla_existe()) {
		$mensajes[]='Procesos: no se calcularon porque falta la tabla dev_proceso (sql/2026_12_07_flujos_procesos.sql).';
	} else {
		$p=$procesos->calcular('nocturna');
		if (!$p['ok']) {
			$mensajes[]='Procesos: '.$p['message'];
		}
	}
} catch (Throwable $e) {
	$fallo=true;
	$mensajes[]='Procesos: '.$e->getMessage();
}

if ($fallo || $registro['archivos_no_borrados']) {
	$registro['resultado']='error';
} else {
	$registro['resultado']=$registro['completo'] ? 'ok' : 'parcial';
}
$registro['fin']=flujo_ahora()->format('Y-m-d H:i:s');
$registro['mensaje']=implode(' ', $mensajes);
nocturna_guardar($carpeta, $registro);
//Cierre de la corrida en el historial: los tramos ya sumaron lo consolidado; aquí va la limpieza y el resultado final
$flujos->registrar_corrida(array('corrida'=>$corrida, 'origen'=>'nocturna', 'inicio'=>$registro['inicio'], 'fin'=>$registro['fin'],
	'archivos_descartados'=>$descartados, 'archivos_no_borrados'=>count($fallidos), 'completo'=>$registro['completo'],
	'resultado'=>$registro['resultado'], 'mensaje'=>$registro['mensaje']));

echo $registro['fin'].' (Guadalajara) '.$registro['resultado'].': '.$registro['eventos'].' eventos, '.$registro['flujos'].' flujos actualizados, '
	.$registro['novedades'].' novedades, '.$registro['archivos_consolidados'].' archivo(s) consolidado(s) y borrado(s), '
	.$descartados.' archivo(s) viejo(s) borrado(s), '.$registro['archivos_no_borrados'].' sin poder borrar. '.$registro['mensaje']."\n";
exit($registro['resultado']=='error' ? 1 : 0);
