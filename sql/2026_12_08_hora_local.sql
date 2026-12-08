-- Hora local de México (config/zona_horaria.php): corrige lo que el servidor guardó en UTC antes del cambio.
-- Ejecutar una vez justo después del Deploy, en QA y en producción. Se puede ejecutar más de una vez sin dañar nada.
SET time_zone='-06:00';

-- Flujos del sistema: el último uso se vuelve a calcular exacto desde el dato original (segundos Unix) de cada flujo
UPDATE dev_flujo
SET fecha_ultimo_uso=FROM_UNIXTIME(JSON_EXTRACT(datos, '$.estadistica.ultima_vez'))
WHERE JSON_EXTRACT(datos, '$.estadistica.ultima_vez')>0;

-- Intentos de inicio de sesión de las últimas 6 horas: guardados en UTC quedarían "en el futuro" y bloquearían de más
-- (o dejarían de bloquear). Solo se mueven los que están en el futuro, así que una segunda ejecución no los mueve otra vez.
UPDATE seguridad_intento
SET fecha=fecha-INTERVAL 6 HOUR
WHERE fecha>NOW()+INTERVAL 1 MINUTE;
