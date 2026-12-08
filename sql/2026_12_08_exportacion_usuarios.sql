-- Historial de exportaciones de la lista de usuarios (con contraseñas) desde usuarios_claves.php
-- No modifica tablas existentes. Se puede ejecutar más de una vez.
-- La aplicación solo inserta y consulta; no hay forma de editar ni borrar registros desde ella.
-- Sin esta tabla la exportación no funciona: no se entrega el archivo si no se puede registrar.

CREATE TABLE IF NOT EXISTS `exportacion_usuarios` (
  `idexportacion_usuarios` int(11) NOT NULL AUTO_INCREMENT,
  `fecha` datetime NOT NULL,
  `idusuario` int(11) NOT NULL,
  `num_usuarios` int(11) NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  PRIMARY KEY (`idexportacion_usuarios`),
  KEY `idx_exportacion_usuarios_fecha` (`fecha`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
