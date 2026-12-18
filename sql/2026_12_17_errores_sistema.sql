-- Registro de errores del panel de administración (pestaña "Errores"). Ver docs/errores_sistema.md.
-- No crea tablas: los errores se guardan en archivos, sin usar la base (muchas fallas son justo de la base). Solo
-- agrega sus ajustes a configuracion_sistema (IGNORE: no cambia los que ya existan). Sin este script el registro
-- funciona igual con los valores por defecto de config/ajustes_sistema.php; el panel crea la fila al guardar un cambio.
-- Requiere 2026_10_29_menu_global.sql (tabla configuracion_sistema). Se puede ejecutar más de una vez.

SET NAMES utf8;

INSERT IGNORE INTO `configuracion_sistema` (`clave`, `valor`) VALUES
('errores_activo', '1'),
('errores_navegador', '1'),
('errores_rastro', '1'),
('errores_avisos', '0'),
('errores_dias', '30');
