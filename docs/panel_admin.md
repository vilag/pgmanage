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
| Seguridad del login | Intentos fallidos antes de bloquear, minutos de bloqueo, cierre de sesión por inactividad |
| Flujos | Ajustes de captura del módulo Flujos (antes estaban en `flujos.php`) |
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
  ni hacer acciones se cierra y el login avisa por qué. La revisión periódica del chat de soporte **no** cuenta como
  actividad.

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

**"La llave no es la que se usó al inscribirlo".** Cambió `llave_cifrado` (o se copió el archivo de otro servidor). Ponga
la llave anterior, o borre los registros de `admin_totp` y que cada developer se inscriba otra vez. Cambiar la llave a
propósito obliga a todos a reinscribirse; cambiar solo `codigo_inscripcion` no afecta a quien ya está inscrito.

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

*Refrescar QA* conserva `admin_totp` (como las demás tablas de cuentas), así que los developers no tienen que volver a
inscribirse. QA debe tener su propio `config/entorno_admin.php`: con la llave de producción también funcionarían allí
los secretos copiados.

## Archivos

| Archivo | Qué hace |
|---|---|
| `panel_admin.php`, `scripts/panel_admin.js` | Vista del panel |
| `ajax/panel_admin.php` | Operaciones; reglas de verificación, CSRF y origen |
| `modelos/PanelAdmin.php` | TOTP, cifrado, validación de ajustes, bitácora |
| `modelos/Seguridad.php` | Conteo de intentos fallidos (login y panel) |
| `config/ajustes_sistema.php` | Definición de cada ajuste (tipo, límites, textos) y caché |
| `config/politicas.php` | Aplica mantenimiento e inactividad en todo el sistema |
| `config/entorno_admin.ejemplo.php` | Plantilla de `config/entorno_admin.php` |
| `sql/2026_12_04_panel_admin.sql` | Tablas y valores iniciales |
| `config/zona_horaria.php`, `sql/2026_12_08_hora_local.sql` | Hora local de México en PHP y MySQL; corrección única de lo guardado en UTC |

Para agregar un ajuste nuevo: definirlo en `ajustes_definiciones()` (`config/ajustes_sistema.php`) con su sección, y
aparece solo en la pestaña correspondiente con su validación. Agregue también su `INSERT IGNORE` al script SQL.
