# Registro de errores

Pestaña **Errores** del [panel de administración](panel_admin.md) (solo developers). Junta en un solo lugar los errores
de todo el sistema, del servidor y del navegador. De cada error guarda la ruta que siguió el usuario hasta que falló,
para poder reproducirlo.

## Qué registra

| Origen | Tipo | Cuándo |
|---|---|---|
| Servidor | PHP | Advertencias (`Warning`) y errores de PHP. Los avisos (`Notice`, `Deprecated`) solo si se activan en los ajustes. Se registran aunque la configuración de PHP los oculte (en QA `error_reporting` no incluye los avisos); lo suprimido con `@` no |
| Servidor | PHP · Fatal | Errores fatales y excepciones que nadie atrapó (`Uncaught ...`), incluidos tiempo o memoria agotados |
| Servidor | Excepción | Excepciones que el código atrapa y anota con `errores_excepcion($e, 'contexto')` |
| Servidor | Respuesta | Peticiones que terminan con código 5xx sin un error de PHP (menos 503: mantenimiento o base sin conexión, que ya deja su advertencia) |
| Navegador | JavaScript, Promesa | Errores de JavaScript y promesas rechazadas sin atender |
| Navegador | Archivo no cargó | Un script o una hoja de estilos que no cargó (las imágenes rotas no se registran) |
| Navegador | Petición | Peticiones que respondieron 5xx, o 200 con un error de PHP impreso (rompe el JSON y la pantalla falla) |
| Navegador | Sin conexión | Peticiones sin respuesta del servidor (no cuenta las que se cortan al salir de la página) |
| Navegador | Módulo | Lo que un módulo anota con `window.pgErrores.registrar({ tipo: "modulo", ... })`. Para una petición que falló se usa `tipo: "ajax"`: así lo hace la captura de pedidos cuando una respuesta no es JSON válido, con lo que llegó |

Los tipos del navegador nunca se llaman igual que los del servidor (`php`, `excepcion`, `respuesta`): el panel separa el
origen por el tipo.

Un error de PHP impreso dentro de una respuesta suele quedar dos veces: del lado del servidor, con su archivo, línea y
traza, y del lado del navegador, con lo que vio el usuario. En el detalle de cada uno, *Otros errores de la misma
sesión* une los dos.

## La ruta del usuario

Con cada error se guardan dos rutas, que el panel muestra juntas y en orden:

- **Servidor**: las últimas 30 peticiones de la sesión: vista o `ajax/archivo.php?op=`, parámetros GET, nombres de los
  campos enviados por POST, código de respuesta, duración y si tuvo errores. Cada petición de una sesión agrega una
  línea a su archivo de ruta. Las revisiones automáticas (`X-Sondeo`) solo se anotan si tienen error. En el panel, la
  misma petición repetida seguida y sin errores (una pantalla que se refresca sola) va en un solo renglón con las veces.
- **Navegador**: las últimas 40 acciones de esa pestaña: vistas que abrió, clics (texto del botón, enlace o renglón),
  opciones elegidas en listas, ventanas (modales) abiertas, peticiones y errores. Se guardan en `sessionStorage` y
  viajan solo cuando hay un error. En el panel, de las peticiones del navegador solo se muestran las que fallaron: las
  demás ya están del lado del servidor.

**Qué no guarda.** Lo que el usuario escribe, contraseñas, valores de POST (salvo los campos que parecen id y traen un
número), argumentos de las funciones en las trazas, ni el id de sesión (el archivo de ruta se nombra con un hash). Los
parámetros GET cuyo nombre parece clave o token (`clave`, `pass`, `token`, `csrf`, `key`...) se guardan como `***`
(`codigo` no: en el sistema es el código de producto).
En los mensajes de MySQL, el usuario de la base se cambia por `***`.

## La pestaña

- **Filtros**: periodo (24 horas a 90 días, sin pasar de los días que se conservan), estado, origen, sin avisos y
  búsqueda en el mensaje, archivo o módulo.
- **Indicadores**: pendientes, errores distintos, veces, última hora y usuarios afectados.
- **Lista**: un renglón por error distinto (misma firma: tipo, archivo, línea y mensaje sin números ni textos entre
  comillas). Veces en el periodo y hoy, usuarios, primera y última vez.
- **Detalle** (clic en un renglón): las últimas 40 veces, cada una con usuario, petición, lo que llegó al navegador, la
  traza, la ruta y otros errores de la misma sesión 3 minutos antes o después. En la ruta, en rojo lo que falló y en
  amarillo esta vez.
- **Estados**: *Marcar como resuelto* lo saca de pendientes; si vuelve a pasar regresa como *Reapareció*. *Ignorar*
  lo saca de pendientes para siempre. *Regresar a pendientes* deshace las dos.

## Cómo registra sin cargar al sistema

- **Nunca usa la base**: muchas fallas son justo de la base (por ejemplo, el límite de conexiones por hora del
  hosting). Escribe líneas JSON en la carpeta de datos del sistema (la de `ajustes.json`):
  - `errores/AAAAMMDD.jsonl`: los errores del día (hora de Guadalajara).
  - `errores/rastros/<hash de sesión>.jsonl`: la ruta de cada sesión, con un tope de 64 KB.
  - `errores/marcas/`: contadores por hora.
  - `errores/estados.json`: resueltos e ignorados.
- **Repeticiones**: de un mismo error se guarda completo (traza y ruta) las primeras 5 veces de cada hora. Las demás
  solo se cuentan. Un error dentro de un ciclo se anota una vez por petición, con el número de veces. Máximo 20
  errores distintos por petición y 20 MB por día (al pasarlo, solo se cuentan; al doble, se deja de escribir ese día).
- **Navegador**: máximo 10 errores por página y 30 envíos por sesión cada 10 minutos. `ajax/errores.php` no abre la
  base ni bloquea la sesión; exige el token de la página y que venga del mismo sitio.
- **Costo por petición**: registrar el manejador de errores y, al terminar, agregar una línea al archivo de ruta de la
  sesión. El panel solo lee los archivos al abrir la pestaña o con *Actualizar*. La base la usa solo para los nombres
  de los usuarios.
- **No cambia lo que ve el usuario**: el manejador anota y deja que PHP siga igual (mismos avisos en pantalla, mismo
  `error_log`). Cualquier falla del registro se ignora.
- **Limpieza**: una vez por hora, la primera petición que lo nota borra los días que pasan de los que se conservan,
  las rutas de sesiones sin uso en 2 días y los contadores de horas pasadas.

## Ajustes

Al final de la pestaña (se guardan en `configuracion_sistema`, con bitácora):

| Ajuste | Defecto |
|---|---|
| Registrar los errores del sistema | Activo |
| Registrar también los errores del navegador | Activo |
| Guardar la ruta del usuario | Activo |
| Incluir avisos de PHP (Notice y Deprecated) | Inactivo: el código anterior genera muchos |
| Días que se conservan los errores | 30 (de 1 a 90) |

`sql/2026_12_17_errores_sistema.sql` agrega estos valores a la tabla. Es opcional: sin él se usan los de arriba.

## Dónde se engancha

| Archivo | Qué hace |
|---|---|
| `config/Conexion.php` | Llama a `errores_iniciar()` antes de conectar (todas las peticiones que usan la base; anota también las fallas de conexión) |
| `header_selector.php` | Llama a `errores_iniciar()` (todas las vistas) e incluye `scripts/errores_cliente.js` con `errores_vista()` |
| `config/errores_registro.php` | Manejador de errores, fatales al terminar, ruta de la sesión, escritura y limpieza |
| `ajax/errores.php` | Recibe los errores del navegador |
| `scripts/errores_cliente.js` | Errores, peticiones y ruta en el navegador; `window.pgErrores.registrar()` |
| `modelos/ErroresSistema.php` | Resumen, detalle y estados para el panel |
| `ajax/panel_admin.php` | Operaciones `errores_resumen`, `errores_detalle` y `errores_estado` |
| `panel_admin.php`, `scripts/panel_errores.js` | La pestaña |

## Qué no se ve

- **Errores antes de que corra el registro**: un error de sintaxis en `config/Conexion.php` o en `header_selector.php`,
  o en la parte de una vista que está antes de incluir `header_selector.php` y no usa la base.
- **Scripts que no usan la base ni son vistas**, por ejemplo `ajax/flujos_evento.php` o `ajax/loader.php`.
- **Un script que pone su propio `set_error_handler`** reemplaza el del registro en esa petición. Hoy ninguno lo hace.
- **Un script que cambia `error_reporting(...)` a mitad de la petición**: lo que el nivel nuevo oculte se toma como
  suprimido con `@` y no se registra. Hoy ninguno lo hace.
- **Lectura del panel**: si los archivos del periodo pasan de 150 MB, se dejan fuera los días más viejos y el panel lo
  avisa.
- **Excepciones atrapadas** que solo hacen `error_log(...)`: agregue `errores_excepcion($e, 'contexto')` en el `catch`.
  Ya está en `ajax/pedido_captura.php`, `ajax/panel_admin.php` y `modelos/PedidoCapturaUso.php`.
- **Páginas sin `header_selector.php`** (login): no tienen la captura del navegador.
- **Errores de JavaScript de scripts de otro dominio** (CDN): el navegador solo dice "Script error." y no se registran.

## Si la carpeta se borra

La carpeta de datos está, si no se configura otra, en la carpeta temporal del sistema. Algunos hostings la vacían al
reiniciar y entonces se pierde el historial de errores. Para conservarlo, defina `SISTEMA_CARPETA_DATOS` en
`config/global.php` con una carpeta fuera del sitio público y con permiso de escritura para PHP (aplica también a los
ajustes y al Monitor BD).
