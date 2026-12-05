-- Chat de soporte: cualquier usuario escribe a soporte desde el botón flotante de todas las vistas y los developers
-- (categoría developer, por ejemplo el usuario "developer") le responden desde soporte.php.
-- No modifica tablas existentes. Se puede ejecutar más de una vez.
--
-- utf8 (no latin1 como las tablas anteriores): los mensajes llevan acentos, ñ y símbolos. La conexión del sistema usa
-- SET NAMES utf8, así que los emojis (4 bytes) se quitan antes de guardar (modelos/Soporte.php).

-- Una conversación por usuario: la abre su primer mensaje (o el primero que le manda soporte)
CREATE TABLE IF NOT EXISTS `soporte_conversacion` (
  `idusuario` int(11) NOT NULL,
  `fecha_inicio` datetime NOT NULL,
  `fecha_ultimo` datetime NOT NULL,
  `ultimo_de_soporte` tinyint(1) NOT NULL DEFAULT 0,
  -- Mensajes de soporte que el usuario no ha visto / mensajes del usuario que soporte no ha visto
  `sin_leer_usuario` int(11) NOT NULL DEFAULT 0,
  `sin_leer_soporte` int(11) NOT NULL DEFAULT 0,
  -- abierta / resuelta. Un mensaje nuevo del usuario la vuelve a abrir.
  `estado` varchar(10) NOT NULL DEFAULT 'abierta',
  PRIMARY KEY (`idusuario`),
  KEY `ix_soporte_conversacion_ultimo` (`fecha_ultimo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `soporte_mensaje` (
  `idsoporte_mensaje` int(11) NOT NULL AUTO_INCREMENT,
  -- Conversación: el usuario que pide soporte
  `idusuario` int(11) NOT NULL,
  -- Quien escribió: el mismo usuario o el developer que respondió
  `idusuario_autor` int(11) NOT NULL,
  `de_soporte` tinyint(1) NOT NULL DEFAULT 0,
  `texto` text NOT NULL,
  -- Vista desde la que escribió (contexto para soporte), por ejemplo list_pedidos.php
  `pagina` varchar(80) DEFAULT NULL,
  -- Hora de Guadalajara
  `fecha` datetime NOT NULL,
  PRIMARY KEY (`idsoporte_mensaje`),
  KEY `ix_soporte_mensaje_conversacion` (`idusuario`, `idsoporte_mensaje`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
