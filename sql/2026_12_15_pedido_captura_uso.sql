-- Uso de las dos capturas de pedidos mientras conviven (ver docs/pedido_captura.md, «Aviso de la nueva versión»).
-- Ejecutar en QA y en producción ANTES de activar la captura nueva para todos. Sin estas tablas todo sigue funcionando
-- (el aviso abre la captura elegida y los pedidos se guardan), pero no se registra el uso y el panel pide este script.

-- Lo que eligió cada usuario en el aviso de Pedidos > Nuevo (o en "Usar la captura anterior" de la nueva):
-- una fila por usuario con la última elección y cuántas veces eligió cada una.
CREATE TABLE IF NOT EXISTS `pedido_captura_eleccion` (
  `idusuario` int(11) NOT NULL,
  -- nueva | anterior
  `eleccion` varchar(10) NOT NULL,
  `veces_nueva` int(11) NOT NULL DEFAULT 0,
  `veces_anterior` int(11) NOT NULL DEFAULT 0,
  `fecha_primera` datetime NOT NULL,
  `fecha_ultima` datetime NOT NULL,
  PRIMARY KEY (`idusuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Pedidos guardados con la captura nueva. Los demás pedidos guardados son de la anterior, que no se modifica.
CREATE TABLE IF NOT EXISTS `pedido_captura_pedido` (
  `idpg_pedidos` int(11) NOT NULL,
  `idusuario` int(11) NOT NULL,
  `fecha` datetime NOT NULL,
  PRIMARY KEY (`idpg_pedidos`),
  KEY `ix_pedido_captura_pedido_usuario` (`idusuario`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
