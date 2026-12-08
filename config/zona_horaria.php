<?php
//Hora local de todo el sistema: centro de México (Guadalajara), UTC-6 todo el año (sin horario de verano desde 2022).
//El servidor de Hostinger y su MySQL están en UTC. Las fechas que manda el navegador (moment()) ya son de hora local,
//pero las que pone el servidor (NOW() de MySQL, date() de PHP) quedaban 6 horas adelantadas. Este archivo fija la zona
//de PHP; config/Conexion.php fija la de la sesión de MySQL con zona_horaria_mysql().
//Si la base de zonas horarias de PHP es anterior a 2022 (el PHP 7.4 de Docker trae la de 2022), America/Mexico_City
//todavía aplicaría horario de verano: entonces se usa Etc/GMT+6, que es UTC-6 fijo (en las zonas Etc el signo va al revés).
if (!function_exists('zona_horaria_local')) {
	function zona_horaria_local()
	{
		static $zona=null;
		if ($zona===null) {
			$zona='America/Mexico_City';
			$julio=new DateTime(gmdate('Y').'-07-01 12:00:00', new DateTimeZone($zona));
			if ($julio->getOffset()!=-21600) {
				$zona='Etc/GMT+6';
			}
		}
		return $zona;
	}

	//Diferencia con UTC para SET time_zone (por ejemplo -06:00): no depende de que MySQL tenga cargadas las zonas horarias
	function zona_horaria_mysql()
	{
		$ahora=new DateTime('now', new DateTimeZone(zona_horaria_local()));
		return $ahora->format('P');
	}

	date_default_timezone_set(zona_horaria_local());
}
