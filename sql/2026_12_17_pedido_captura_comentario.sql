-- Comentarios y sugerencias de la captura nueva de pedidos (ver docs/pedido_captura.md, «Comentarios y sugerencias»).
-- Los envía el usuario desde la confirmación, después de guardar un pedido; se leen en el Panel de administración
-- (pestaña Pedidos). Ejecutar en QA y en producción. Sin esta tabla el pedido se guarda igual: el campo avisa que no se
-- pudo enviar el comentario y el panel pide este script.
CREATE TABLE IF NOT EXISTS `pedido_captura_comentario` (
  `idcomentario` int(11) NOT NULL AUTO_INCREMENT,
  `idusuario` int(11) NOT NULL,
  -- El pedido recién guardado desde cuya confirmación se escribió (0 si no se pudo confirmar)
  `idpg_pedidos` int(11) NOT NULL DEFAULT 0,
  `comentario` text NOT NULL,
  `fecha` datetime NOT NULL,
  PRIMARY KEY (`idcomentario`),
  KEY `ix_pedido_captura_comentario_fecha` (`fecha`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
