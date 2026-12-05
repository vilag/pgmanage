-- Panel de administración del sistema (panel_admin.php), solo developers.
-- Requiere 2026_10_29_menu_global.sql (tabla configuracion_sistema). No modifica tablas existentes.
-- Se puede ejecutar más de una vez. Ver docs/panel_admin.md.

-- Este archivo está en UTF-8: sin esto, un cliente con otro juego de caracteres guardaría mal los acentos
SET NAMES utf8;

-- Segundo factor (TOTP) de cada developer. El secreto se guarda CIFRADO con la llave de config/entorno_admin.php,
-- que no está en la base: leer esta tabla no basta para generar códigos.
-- Perder el teléfono: borrar la fila del developer y volver a inscribirse (pide el código de instalación).
CREATE TABLE IF NOT EXISTS `admin_totp` (
  `idusuario` int(11) NOT NULL,
  `secreto` varchar(255) NOT NULL,
  -- Último paso de 30 s usado: un código no se puede usar dos veces
  `ultimo_paso` bigint(20) NOT NULL DEFAULT 0,
  `fecha_alta` datetime NOT NULL,
  PRIMARY KEY (`idusuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Bitácora del panel: accesos, intentos fallidos y cada cambio con su valor anterior y nuevo.
-- La aplicación solo inserta; no edita ni borra.
CREATE TABLE IF NOT EXISTS `bitacora_configuracion` (
  `idbitacora_configuracion` int(11) NOT NULL AUTO_INCREMENT,
  `fecha` datetime NOT NULL,
  `idusuario` int(11) NOT NULL,
  -- acceso, acceso_fallido, bloqueo, inscripcion_totp, cambio, cerrar
  `accion` varchar(30) NOT NULL,
  `clave` varchar(60) DEFAULT NULL,
  `valor_antes` text,
  `valor_despues` text,
  `ip` varchar(45) DEFAULT NULL,
  `agente` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`idbitacora_configuracion`),
  KEY `ix_bitacora_configuracion_fecha` (`fecha`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Intentos de inicio de sesión y de entrada al panel, para bloquear tras varios fallos.
-- El usuario escrito se guarda como hash (SHA-256): a veces se escribe la contraseña en el campo de usuario.
CREATE TABLE IF NOT EXISTS `seguridad_intento` (
  `idseguridad_intento` int(11) NOT NULL AUTO_INCREMENT,
  -- login / panel
  `tipo` varchar(10) NOT NULL,
  `login_hash` char(64) NOT NULL,
  `idusuario` int(11) DEFAULT NULL,
  `ip` varchar(45) NOT NULL,
  `exito` tinyint(1) NOT NULL DEFAULT 0,
  `fecha` datetime NOT NULL,
  PRIMARY KEY (`idseguridad_intento`),
  KEY `ix_seguridad_intento_login` (`tipo`, `login_hash`, `ip`, `fecha`),
  KEY `ix_seguridad_intento_ip` (`tipo`, `ip`, `fecha`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Valores iniciales (IGNORE: no cambia los que ya existan). Deben coincidir con config/ajustes_sistema.php.
-- sesion_inactividad_minutos=0: desactivado al instalar, para no cerrar sesiones sin aviso; se activa en el panel.
INSERT IGNORE INTO `configuracion_sistema` (`clave`, `valor`) VALUES
('soporte_activo', '1'),
('soporte_bienvenida', '¿Necesita ayuda con el sistema? Escriba su mensaje y soporte le responderá aquí mismo.'),
('mantenimiento_activo', '0'),
('mantenimiento_mensaje', 'El sistema está en mantenimiento. Intente de nuevo en unos minutos.'),
('login_max_intentos', '5'),
('login_bloqueo_minutos', '15'),
('sesion_inactividad_minutos', '0');
