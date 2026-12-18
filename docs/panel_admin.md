# Panel de administración

`panel_admin.php` reúne las configuraciones del sistema. **Solo lo pueden usar los developers** (categoría `developer`), y
cada vez piden **contraseña + código de 6 dígitos** de una app de autenticación (TOTP: Google Authenticator, Microsoft
Authenticator, Authy, 1Password…).

Se abre desde el menú *Panel de administración* o el enlace *Panel* de la barra flotante de los developers.

| Pestaña | Qué cambia |
|---|---|
| Menú | Menú nuevo o anterior para todos los usuarios |
| Chat de soporte | Activar o desactivar el botón de soporte; mensaje de bienvenida |
| Mantenimiento | Modo mantenimiento y el mensaje que ven los usuarios |
| Login y sesiones | Intentos fallidos antes de bloquear, minutos de bloqueo, cierre de sesión por inactividad |
| Flujos | Ajustes de captura del módulo Flujos (antes estaban en `flujos.php`) |
| Monitor BD | Conexiones a la base, consultas y módulos que más cargan; ver [monitor_bd.md](monitor_bd.md) |
| Errores | Errores de todo el sistema (servidor y navegador) con la ruta que siguió el usuario; ver [errores_sistema.md](errores_sistema.md) |
| Bitácora | Accesos, intentos fallidos y cada cambio con su valor anterior y nuevo |

## Instalación (una vez por servidor)

1. **Tablas.** Ejecutar `sql/2026_12_04_panel_admin.sql`. Crea `admin_totp`, `bitacora_configuracion` y
   `seguridad_intento`, y agrega a `configuracion_sistema` los valores iniciales (con `INSERT IGNORE`: no cambia
   valores que ya existan). Se puede ejecutar más de una vez.
2. **Archivo de entorno.** Copiar `config/entorno_admin.ejemplo.php` como `config/entorno_admin.php` y poner los dos
   valores:
   - `llave_cifrado`: `php -r "echo base64_encode(random_bytes(32));"`
   - `codigo_inscripcion`: `php -r "echo bin2hex(random_bytes(12));"`

   Si no hay línea de comandos, el panel muestra valores nuevos generados al azar mientras el archivo no exista.
   **Use valores distintos en QA y en producción.** El archivo está en `.gitignore` y el `.htaccess` lo bloquea por web;
   nunca lo suba a git. Guarde el `codigo_inscripcion` en un lugar seguro (gestor de contraseñas).
3. **Primer uso de cada developer.** Al abrir el panel pide contraseña + código de instalación, muestra una clave para
   agregar en la app y pide el primer código de la app para confirmar. Desde entonces se entra con contraseña + código
   de la app.

## Cómo protege

- **Dos factores, fuera de la base.** Las contraseñas del sistema están en texto plano en la base. Por eso el segundo
  factor no depende de ella: el secreto TOTP se guarda cifrado (AES-256-GCM) con la llave de `config/entorno_admin.php`,
  y para inscribir un teléfono hace falta el `codigo_inscripcion` de ese mismo archivo. Quien lea la base (o conozca la
  contraseña de un developer) no puede entrar al panel ni inscribir su propio teléfono.
- **Cada código sirve una sola vez.** Se acepta el código actual y uno de 30 s antes o después (por relojes
  desfasados), pero un código ya usado se rechaza.
- **Verificación corta.** Dura 15 min sin actividad y 2 h como máximo. Si llega una petición desde otro navegador con
  la misma sesión, la verificación se anula. Un intento fallido también la anula. *Cerrar panel* la termina y borra de
  la página los datos cargados.
- **Peticiones.** Solo POST, del mismo sitio (Origin/Referer), con token CSRF; la categoría developer se revisa en la
  base en cada petición. La página no se puede incrustar en otro sitio (`X-Frame-Options: DENY`) ni guardar en caché.
- **Bloqueo por intentos.** 5 intentos fallidos en 15 min bloquean el panel para ese developer desde esa IP.
- **Bitácora.** Todo acceso, intento fallido y cambio queda registrado. Desde el sistema solo se agregan registros:
  nadie puede editarlos ni borrarlos.

## Ajustes que afectan a todo el sistema

Se aplican desde `config/politicas.php`, que corre en cada vista (`header_selector.php`) y en cada petición que usa la
base (`config/Conexion.php`). Los valores se leen de `configuracion_sistema` y se guardan en caché 5 min en un archivo
temporal, sin abrir conexiones extra. Al guardar desde el panel la caché se renueva en el acto.

- **Modo mantenimiento.** Quien no sea developer recibe el mensaje en las vistas (página 503) y en las peticiones
  (JSON 503) y no puede iniciar sesión. Los developers siguen trabajando normal. El panel siempre queda disponible para
  poder desactivarlo.
- **Intentos de login.** Cuenta los fallos por usuario + IP, y además pone un tope por IP de 10 veces el máximo contra
  quien prueba muchos usuarios. El tope es holgado porque una oficina suele salir por una sola IP. Al bloquear, el login
  muestra cuánto falta. Un inicio de sesión correcto reinicia la cuenta de ese usuario.
- **Si la base no responde** (por ejemplo, por el límite de conexiones del hosting), se usan los últimos ajustes
  guardados en la copia, no los valores por defecto.
- **Inactividad.** Viene en 0 (desactivado). Con un valor (mínimo 5 min), la sesión que pase ese tiempo sin abrir vistas
  ni hacer acciones se cierra y el login avisa por qué. Recomendado: 30. Las revisiones automáticas **no** cuentan como
  actividad: la del chat de soporte, las notificaciones de `list_pedidos.php` (llevan el encabezado `X-Sondeo`) y la
  columna *Sesión* de Usuarios. Si PHP borra las sesiones antes (`session.gc_maxlifetime` menor que este tiempo; suele
  ser 24 min), súbalo en la configuración de PHP del hosting.
- **Sesiones activas** (columna *Sesión* de `usuarios_claves.php`, solo administradores y developers). Cada sesión
  abierta tiene un archivo vacío en `<carpeta pgmanage_sistema_*>/sesiones`, sin usar la base. Su fecha es la última
  actividad y se actualiza como máximo una vez por minuto. Una sesión cuenta como activa si tuvo actividad dentro del
  tiempo de inactividad de arriba, o de `session.gc_maxlifetime` si está en 0. Al cerrar sesión deja de contar enseguida.
  La pantalla pregunta cada 20 s, solo con la pestaña visible, a `ajax/sesiones_estado.php`, que normalmente no abre la
  base. Los archivos sin actividad en 7 días se borran solos.

## Hora local

El servidor de Hostinger y su MySQL están en UTC. `config/zona_horaria.php` (incluido por `config/Conexion.php` y
`config/flujos_captura.php`) fija la hora del centro de México (Guadalajara, UTC-6 todo el año) para PHP (`date()`,
`strtotime()`) y `config/Conexion.php` la fija en la sesión de MySQL (`NOW()`, `CURDATE()`, `FROM_UNIXTIME()`). Así
coinciden con las fechas que manda el navegador. Si el PHP trae una base de zonas horarias anterior a 2022 (todavía con
horario de verano), usa UTC-6 fijo.

Al instalar el cambio se ejecuta una vez `sql/2026_12_08_hora_local.sql`: recalcula el último uso de los flujos y mueve
los intentos de login de las últimas 6 horas, que quedaron guardados en UTC. Lo demás que se guardó antes con la hora
del servidor (movimientos del historial, bitácoras) se queda como está: 6 horas adelantado.

## Problemas comunes

**Un developer perdió o cambió de teléfono.** Borre su registro y vuelva a inscribirse con el código de instalación:

```sql
DELETE FROM admin_totp WHERE idusuario = <id del developer>;
```

**"Su código de verificación se configuró en otro servidor".** El registro de `admin_totp` se cifró con otra llave:
se copió la base de producción a QA (ver [QA](#qa)) o cambió `llave_cifrado`. El panel lo detecta y muestra *Vuelva a
configurar su código de verificación*: pide contraseña + `codigo_inscripcion` **de este servidor** (lo mismo que la
primera inscripción), y el registro ilegible se reemplaza. Queda en la bitácora como *Volvió a configurar su código*.
Un registro que sí se puede leer nunca se reemplaza desde el panel. Cambiar la llave a propósito obliga a todos a
reconfigurarlo; cambiar solo `codigo_inscripcion` no afecta a quien ya está inscrito.

**El panel o el login quedaron bloqueados por intentos.** Espere los minutos indicados o borre los intentos fallidos:

```sql
DELETE FROM seguridad_intento WHERE tipo = 'panel' AND exito = 0;   -- panel
DELETE FROM seguridad_intento WHERE tipo = 'login' AND exito = 0;   -- login
```

**El código nunca coincide.** Revise que la hora del teléfono sea automática y que el servidor tenga la hora correcta.

**El menú nuevo falla y no se puede abrir el panel para regresar al anterior.** El menú de todos solo se cambia en la
pestaña *Menú* (la barra flotante y `?menu=anterior` ya no lo cambian para todos; `?menu=anterior` regresa al menú
anterior solo a quien lo abre, si no es administrador ni developer). Desde phpMyAdmin:

```sql
UPDATE configuracion_sistema SET valor = '0' WHERE clave = 'menu_nuevo_global';
```

Cada usuario lo ve al vencer su menú guardado en la sesión (máximo 1 minuto). A diferencia del botón del panel, esta
consulta no borra las elecciones personales: quien eligió el menú nuevo solo para sí mismo lo conserva y puede regresar
con `?menu=anterior`. Para regresar a todos sin excepción, agregue `DELETE FROM usuario_menu_pref;`

**Se activó el mantenimiento y nadie puede desactivarlo** (sin developers con acceso al panel):

```sql
UPDATE configuracion_sistema SET valor = '0' WHERE clave = 'mantenimiento_activo';
```

El cambio aplica cuando vence la caché (máximo 5 min) o al instante si se borra la carpeta `pgmanage_sistema_*` del
directorio temporal del servidor.

## QA

QA debe tener su propio `config/entorno_admin.php`, con una llave distinta a la de producción. **No copie la llave de
producción a QA para "arreglar" el acceso:** el archivo de QA vive en más equipos, y si se filtra serviría para leer
los secretos de producción.

**Después de copiar la base de producción a QA:**

1. Abra el panel en QA. Muestra *Vuelva a configurar su código de verificación*, porque los registros de `admin_totp`
   vienen cifrados con la llave de producción.
2. Escriba su contraseña (**la de producción**: la copia también trajo las contraseñas de producción) y el
   `codigo_inscripcion` de `config/entorno_admin.php` **de QA**.
3. En la app autenticadora agregue la cuenta nueva con el nombre que sugiere el panel, que incluye el servidor (por
   ejemplo *PG Management (localhost)*). La cuenta de producción no se toca y sigue sirviendo allá: no la borre.
   Las cuentas inscritas antes de este cambio se llaman solo *PG Management*.
4. Escriba el código de la cuenta nueva para confirmar.

Si el panel dice que está bloqueado por intentos, borre los intentos fallidos (consulta de arriba, en la base de QA).
Alternativa sin panel: `DELETE FROM admin_totp;` en la base de QA y cada developer se inscribe como la primera vez.

En cada copia nueva hay que repetirlo, y en la app se agrega otra cuenta para QA: borre la de QA anterior (la que dice
*localhost*), ya no sirve.

## Archivos

| Archivo | Qué hace |
|---|---|
| `panel_admin.php`, `scripts/panel_admin.js` | Vista del panel |
| `ajax/panel_admin.php` | Operaciones; reglas de verificación, CSRF y origen |
| `modelos/PanelAdmin.php` | TOTP, cifrado, validación de ajustes, bitácora |
| `modelos/Seguridad.php` | Conteo de intentos fallidos (login y panel) |
| `config/ajustes_sistema.php` | Definición de cada ajuste (tipo, límites, textos) y caché |
| `config/politicas.php` | Aplica mantenimiento e inactividad en todo el sistema |
| `config/sesiones_presencia.php`, `ajax/sesiones_estado.php` | Sesiones activas para la columna *Sesión* de Usuarios |
| `config/entorno_admin.ejemplo.php` | Plantilla de `config/entorno_admin.php` |
| `sql/2026_12_04_panel_admin.sql` | Tablas y valores iniciales |
| `config/monitor_bd.php`, `modelos/MonitorBD.php` | Monitor BD (ver [monitor_bd.md](monitor_bd.md)) |
| `config/errores_registro.php`, `modelos/ErroresSistema.php`, `scripts/panel_errores.js` | Errores (ver [errores_sistema.md](errores_sistema.md)) |
| `config/zona_horaria.php`, `sql/2026_12_08_hora_local.sql` | Hora local de México en PHP y MySQL; corrección única de lo guardado en UTC |

Para agregar un ajuste nuevo: definirlo en `ajustes_definiciones()` (`config/ajustes_sistema.php`) con su sección, y
aparece solo en la pestaña correspondiente con su validación. Agregue también su `INSERT IGNORE` al script SQL.
