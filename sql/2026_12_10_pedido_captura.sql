-- Captura nueva de pedidos (pedido_captura.php). Ver docs/pedido_captura.md.
-- Ajuste del panel de administración (pestaña Pedidos). Inactivo al instalar: solo los developers ven la captura nueva
-- hasta que un developer la active para todos en el panel.
-- IGNORE: no cambia el valor si ya existe. Debe coincidir con config/ajustes_sistema.php.
INSERT IGNORE INTO `configuracion_sistema` (`clave`, `valor`) VALUES
('pedido_nuevo_activo', '0');
