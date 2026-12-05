-- Módulo "Flujos del sistema" (flujos.php, solo developers).
-- No modifica tablas existentes. Se puede ejecutar más de una vez.
--
-- dev_flujo: UN registro por flujo (proceso que empieza en una vista). Cuando se detecta algo nuevo en el flujo
-- se actualiza el mismo registro (clave única); nunca se crea otro registro para el mismo flujo.
--   datos   = el flujo completo en JSON (acciones, código, tablas, ventanas, recorridos, historial de cambios)
--   resumen = JSON pequeño para listar y armar el mapa de datos sin leer todos los flujos completos
-- dev_flujo_captura: capturas de pantalla en base64, una por elemento (vista o ventana) de cada flujo.
--
-- Estas tablas solo las lee y escribe el módulo, en peticiones del developer. Las peticiones de los demás
-- usuarios no las tocan (la captura escribe en archivos; ver config/flujos_captura.php).

CREATE TABLE IF NOT EXISTS `dev_flujo` (
  `idflujo` int(11) NOT NULL AUTO_INCREMENT,
  `clave` varchar(190) NOT NULL,
  `vista` varchar(150) NOT NULL,
  `nombre` varchar(150) DEFAULT NULL,
  `notas` text DEFAULT NULL,
  `usos` int(11) NOT NULL DEFAULT 0,
  `version` int(11) NOT NULL DEFAULT 1,
  `resumen` mediumtext NOT NULL,
  `datos` longtext NOT NULL,
  `fecha_creacion` datetime NOT NULL,
  `fecha_actualizacion` datetime NOT NULL,
  `fecha_ultimo_uso` datetime DEFAULT NULL,
  PRIMARY KEY (`idflujo`),
  UNIQUE KEY `uk_dev_flujo_clave` (`clave`),
  CONSTRAINT `chk_dev_flujo_json` CHECK (JSON_VALID(`datos`) AND JSON_VALID(`resumen`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- huella = SHA1(clave_flujo + '|' + elemento): una sola captura por elemento; una captura nueva reemplaza a la anterior
CREATE TABLE IF NOT EXISTS `dev_flujo_captura` (
  `idcaptura` int(11) NOT NULL AUTO_INCREMENT,
  `huella` char(40) NOT NULL,
  `clave_flujo` varchar(190) NOT NULL,
  `elemento` varchar(150) NOT NULL,
  `titulo` varchar(150) DEFAULT NULL,
  `imagen` mediumtext NOT NULL,
  `ancho` int(11) NOT NULL DEFAULT 0,
  `alto` int(11) NOT NULL DEFAULT 0,
  `bytes` int(11) NOT NULL DEFAULT 0,
  `idusuario` int(11) NOT NULL,
  `fecha` datetime NOT NULL,
  PRIMARY KEY (`idcaptura`),
  UNIQUE KEY `uk_dev_flujo_captura_huella` (`huella`),
  KEY `idx_dev_flujo_captura_flujo` (`clave_flujo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
