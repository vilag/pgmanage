-- Usuario "developer" con categoría Developer: todo lo del administrador del sistema más las herramientas de
-- desarrollo (Refrescar QA y Flujos del sistema). Requiere 2026_10_29_developer.sql.
--
-- Se crea como copia del administrador del sistema (idusuario 1): mismas columnas (lugar, área, etc.) y mismos
-- permisos del sistema anterior (usuario_permiso). Usa el ID 9000 para no chocar con los usuarios que se creen
-- en producción (el refresco de QA repone las cuentas developer por su ID).
--
-- ANTES DE EJECUTAR: cambie la contraseña de la línea SET (mínimo 12 caracteres). Si la deja igual no se crea nada.
-- NO guarde este archivo con la contraseña escrita (el repositorio es público).
-- Se puede ejecutar más de una vez: si ya existe el login 'developer' o el ID 9000, no hace nada.

SET @clave_developer = 'CAMBIE_ESTA_CLAVE';
SET @crear_developer = (@clave_developer <> 'CAMBIE_ESTA_CLAVE' AND CHAR_LENGTH(@clave_developer) >= 12
  AND NOT EXISTS (SELECT 1 FROM usuario WHERE login = 'developer' OR idusuario = 9000)
  AND EXISTS (SELECT 1 FROM usuario WHERE idusuario = 1));

DROP TEMPORARY TABLE IF EXISTS `tmp_usuario_developer`;
CREATE TEMPORARY TABLE `tmp_usuario_developer` SELECT * FROM `usuario` WHERE idusuario = 1 AND @crear_developer;
UPDATE `tmp_usuario_developer` SET idusuario = 9000, nombre = 'Developer', apellido_p = '', apellido_m = '',
  puesto = 'Developer', login = 'developer', clave = @clave_developer, imagen = NULL, estatus = 1;
INSERT INTO `usuario` SELECT * FROM `tmp_usuario_developer`;
DROP TEMPORARY TABLE IF EXISTS `tmp_usuario_developer`;

INSERT IGNORE INTO `usuario_permiso` (`idusuario`, `idpermiso`)
SELECT 9000, idpermiso FROM `usuario_permiso` WHERE idusuario = 1 AND @crear_developer;

-- La categoría no depende de @crear_developer: si este script se ejecutó antes que 2026_10_29_developer.sql, el
-- usuario quedó sin categoría; al ejecutarlo otra vez (ya con la categoría creada) se le asigna.
-- IGNORE: si ya tiene una categoría, no se cambia.
INSERT IGNORE INTO `usuario_categoria` (`idusuario`, `idcategoria_usuario`)
SELECT 9000, idcategoria_usuario FROM `categoria_usuario`
WHERE clave = 'developer' AND EXISTS (SELECT 1 FROM `usuario` WHERE idusuario = 9000 AND login = 'developer');

-- Resultado: debe mostrar el usuario con la categoría Developer
SELECT u.idusuario, u.login, u.estatus, c.nombre AS categoria
FROM usuario u
LEFT JOIN usuario_categoria uc ON uc.idusuario = u.idusuario
LEFT JOIN categoria_usuario c ON c.idcategoria_usuario = uc.idcategoria_usuario
WHERE u.login = 'developer';
SET @clave_developer = NULL;
