# Refrescar QA con producción

Módulo `qa_refresco.php` (menú **Refrescar QA**). Reemplaza la **base de datos** de QA con una copia de la de producción. No toca código, configuración ni archivos subidos (`files/`).

Solo lo ven los usuarios de categoría **developer** y solo funciona en QA.

## Qué hace, en orden

1. Respalda la base de QA completa en un archivo `.sql.gz` (en `carpeta_respaldos`, fuera de la carpeta pública).
2. Copia de producción todas las tablas (estructura y datos). Las tablas que solo existen en QA se conservan.
3. Vuelve a aplicar los scripts de `scripts_despues` (cambios que QA tiene y producción todavía no).
4. Repone las cuentas developer de QA (producción no las tiene).
5. Reemplaza las contraseñas copiadas de producción por `clave_pruebas` (o por valores aleatorios).
6. Compara el número de filas de cada tabla copiada.

Si algo sale mal, en la misma pantalla está la lista de **Respaldos de QA** con la opción **Restaurar**.

## Protecciones

- Sin `config/entorno_qa.php` el módulo está desactivado. Ese archivo está en `.gitignore`: no se sube a git ni a producción.
- El destino debe ser exactamente la base de QA configurada y la misma a la que está conectado el sistema; si no, se bloquea.
- A producción solo se le permiten consultas `SELECT` y `SHOW`, y la sesión se abre en modo solo lectura del servidor.
- Para iniciar hay que escribir el nombre exacto de la base de QA.

## Puesta en marcha (una sola vez)

### En QA

1. Ejecutar en la base de QA `sql/2026_10_29_developer.sql` y `sql/solo_qa/2026_10_29_qa_refresco.sql`.
2. Crear o clasificar al usuario developer (categoría **Developer** en la vista Accesos; solo otro developer puede asignarla, así que el primero se crea por SQL).
3. Copiar `config/entorno_qa.ejemplo.php` como `config/entorno_qa.php` y revisar `destino_base` y `carpeta_respaldos`.

### En producción (Hostinger, hPanel)

1. **Usuario de base de datos:** si el panel lo permite, crear un usuario exclusivo para esta tarea en la base de producción. Si solo se puede usar el usuario actual, el módulo lo detecta, pide una confirmación adicional y aun así nunca escribe en producción.
2. **MySQL remoto:** agregar la IP pública del equipo o servidor donde corre QA y elegir la base de producción. Si la IP cambia, actualizarla. Si QA corre en el mismo hosting que producción, normalmente no hace falta y el servidor es `localhost`.
3. Llenar en `config/entorno_qa.php` la sección `origen`: servidor (el que muestra *MySQL remoto*), puerto, usuario, contraseña y nombre de la base.

## Uso

1. Entrar a QA como developer → **Refrescar QA**.
2. **Probar conexión con producción** y revisar que ninguna verificación esté en rojo.
3. Escribir el nombre de la base de QA y presionar **Refrescar QA con producción**. No cerrar la página hasta que termine; si se cierra, al volver a abrirla con la misma sesión continúa donde se quedó.

Mientras corre, los demás usuarios de QA pueden ver errores. Hacerlo en un horario sin pruebas en curso.
