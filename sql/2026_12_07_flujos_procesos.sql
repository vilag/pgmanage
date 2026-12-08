-- Pestaña "Procesos" del módulo "Flujos del sistema" (flujos.php, solo developers).
-- Una fila por proceso analizado (por ahora 'pedido_op_salida': pedido -> OP -> producción -> salida -> entregado) con
-- el resumen en JSON que calcula modelos/Flujos_procesos.php: tiempos por etapa, cómo terminan los pedidos, caminos,
-- correcciones y pedidos abiertos. Se recalcula en la consolidación nocturna o con el botón "Recalcular".
-- El cálculo solo LEE las tablas del negocio; lo único que escribe es esta tabla. Las fechas están en hora de Guadalajara.
-- No modifica tablas existentes. Se puede ejecutar más de una vez.
--
-- Sin esta tabla el resto del módulo sigue funcionando: la pestaña Procesos solo avisa que falta.

CREATE TABLE IF NOT EXISTS `dev_proceso` (
  `idproceso` int(11) NOT NULL AUTO_INCREMENT,
  `clave` varchar(60) NOT NULL,
  `datos` longtext NOT NULL,
  `calculado` datetime DEFAULT NULL,
  `intento` datetime NOT NULL,
  `segundos` decimal(8,2) NOT NULL DEFAULT 0,
  `origen` varchar(20) NOT NULL,
  `idusuario` int(11) DEFAULT NULL,
  `resultado` varchar(10) NOT NULL,
  `mensaje` text DEFAULT NULL,
  PRIMARY KEY (`idproceso`),
  UNIQUE KEY `uk_dev_proceso_clave` (`clave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
