-- SOLO QA. No ejecutar en producción.
-- Control y bitácora del módulo "Refrescar QA" (qa_refresco.php). Esta tabla nunca se respalda ni se
-- sobrescribe al copiar producción, para conservar el historial de refrescos.

CREATE TABLE IF NOT EXISTS `qa_refresco` (
  `idqa_refresco` int(11) NOT NULL AUTO_INCREMENT,
  `tipo` varchar(20) NOT NULL,
  `estado` varchar(20) NOT NULL,
  `fase` varchar(20) NOT NULL,
  `progreso` int(11) NOT NULL DEFAULT 0,
  `idusuario` int(11) NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `fecha_inicio` datetime NOT NULL,
  `fecha_actualizacion` datetime NOT NULL,
  `fecha_fin` datetime DEFAULT NULL,
  `origen` varchar(255) DEFAULT NULL,
  `destino` varchar(255) DEFAULT NULL,
  `archivo_respaldo` varchar(255) DEFAULT NULL,
  `datos` mediumtext DEFAULT NULL,
  `bitacora` mediumtext DEFAULT NULL,
  PRIMARY KEY (`idqa_refresco`),
  KEY `idx_qa_refresco_estado` (`estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
