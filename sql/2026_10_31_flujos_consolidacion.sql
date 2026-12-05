-- Historial de consolidaciones del módulo "Flujos del sistema" (pestaña Consolidaciones de flujos.php).
-- Una fila por corrida: botón "Consolidar ahora", al abrir el módulo, la nocturna de las 3:00 a.m. o "Descartar
-- eventos". Guarda lo que se consolidó, cuántos archivos de eventos se borraron (y cuáles no se pudieron borrar) y si
-- algo falló. Las fechas están en hora de Guadalajara.
-- Requiere 2026_10_30_flujos.sql. No modifica tablas existentes. Se puede ejecutar más de una vez.
--
-- Sin esta tabla el módulo sigue funcionando: el historial se guarda en un archivo de la carpeta de datos y se pasa a
-- la tabla en cuanto exista.

CREATE TABLE IF NOT EXISTS `dev_flujo_consolidacion` (
  `idconsolidacion` int(11) NOT NULL AUTO_INCREMENT,
  `corrida` varchar(32) NOT NULL,
  `origen` varchar(20) NOT NULL,
  `idusuario` int(11) DEFAULT NULL,
  `inicio` datetime NOT NULL,
  `fin` datetime NOT NULL,
  `tramos` int(11) NOT NULL DEFAULT 0,
  `eventos` int(11) NOT NULL DEFAULT 0,
  `flujos` int(11) NOT NULL DEFAULT 0,
  `novedades` int(11) NOT NULL DEFAULT 0,
  `archivos_consolidados` int(11) NOT NULL DEFAULT 0,
  `archivos_descartados` int(11) NOT NULL DEFAULT 0,
  `archivos_no_borrados` int(11) NOT NULL DEFAULT 0,
  `completo` tinyint(1) NOT NULL DEFAULT 0,
  `resultado` varchar(10) NOT NULL,
  `mensaje` text DEFAULT NULL,
  PRIMARY KEY (`idconsolidacion`),
  UNIQUE KEY `uk_dev_flujo_consolidacion_corrida` (`corrida`),
  KEY `idx_dev_flujo_consolidacion_inicio` (`inicio`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
