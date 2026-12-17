-- Monitor BD del panel de administración (pestaña "Monitor BD"). Ver docs/monitor_bd.md.
-- No crea tablas: el monitor guarda sus datos en archivos, sin usar la base. Solo agrega sus ajustes a
-- configuracion_sistema (IGNORE: no cambia los que ya existan). Sin este script el monitor funciona igual con los
-- valores por defecto de config/ajustes_sistema.php; el panel crea la fila al guardar un cambio.
-- Requiere 2026_10_29_menu_global.sql (tabla configuracion_sistema). Se puede ejecutar más de una vez.

SET NAMES utf8;

INSERT IGNORE INTO `configuracion_sistema` (`clave`, `valor`) VALUES
('monitor_activo', '1'),
('monitor_lenta_ms', '500'),
('monitor_dias', '7');
