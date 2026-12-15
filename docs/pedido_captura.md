# Captura nueva de pedidos (pedido_captura.php)

Asistente por pasos para capturar un pedido. **No sustituye** a `sale_product.php`: las dos conviven y un developer
decide cuándo usar la nueva para todos, igual que con el menú nuevo.

| Archivo | Qué hace |
|---|---|
| `pedido_captura.php` | Vista: esqueleto, estilos y aviso de vista previa. |
| `scripts/pedido_captura.js` | El asistente: pasos, búsqueda, borrador local, resumen, guardado y modo práctica. |
| `scripts/pedido_captura_guia.js` | Guía paso a paso sobre el modo práctica (ver «Guía y modo práctica»). |
| `ajax/pedido_captura.php` | Peticiones: `iniciar`, `catalogo`, `clientes`, `cliente`, `historial`, `practica`, `guardar`. |
| `modelos/PedidoCaptura.php` | Reglas, validación y el guardado en una sola transacción. |
| `sql/2026_12_10_pedido_captura.sql` | Ajuste `pedido_nuevo_activo` (inactivo). |

## Activación

1. Ejecutar `sql/2026_12_10_pedido_captura.sql`, en QA y en producción. Si no se ejecuta, el panel crea el registro al
   guardar por primera vez, pero así queda igual que los demás ajustes.
2. Mientras el ajuste esté inactivo:
   - Los **developers** ven la captura nueva en el enlace **Pedidos > Nuevo**, con el aviso "Vista previa para developers".
   - Los **demás usuarios** siguen en `sale_product.php`. Si abren `pedido_captura.php` directamente, se les redirige ahí.
3. Para activarla para todos: **Panel de administración > Pedidos > "Usar la captura nueva de pedidos para todos"**.
   - Pide contraseña y código TOTP, como todo el panel.
   - El cambio queda en la bitácora.
   - Aplica en la siguiente página de cada usuario. Los ajustes se leen de `ajustes.json`, sin abrir conexión a la base.
4. Para volver atrás, se desmarca el mismo ajuste. No hay que migrar nada: los pedidos que guarda la captura nueva son
   iguales a los de la anterior.
5. Desde la captura nueva siempre hay un enlace **"Usar la captura anterior"**.

Los demás enlaces a `sale_product.php?pedido=N` no cambian; por ejemplo, los de notificaciones y listas. Esa vista
sigue siendo la consulta del pedido.

## El proceso: antes y ahora

### Captura anterior (`sale_product.php` + `scripts/diseno.js` + `ajax/diseno.php`)

1. **Al elegir el tipo** crea el pedido en la base:
   - `pg_pedidos` con estatus `'0'`, estatus2 `0`, `fecha_pedido` `0000-00-00`.
   - `clientes_detalle`.

   Si el usuario no termina, el borrador se queda en la base para siempre.
2. Cada paso escribe en la base al momento:
   - el cliente;
   - la facturación, que al editarla actualizaba **todas** las direcciones del cliente;
   - la dirección de entrega;
   - cada producto agregado;
   - los documentos.
3. **Al guardar**:
   - Copia las direcciones a `dir_entregas_esp` y `dir_facturacion_esp`.
   - Calcula el No. de control y el No. de pedido **en el navegador**: cuenta + 1, y + 3 en AJM.
   - Actualiza `pg_pedidos` a `Control PG` / estatus2 `1`.

   Todo esto se hace sin transacción.
4. Problemas que no se arrastran a la nueva:
   - las peticiones no revisan la sesión;
   - las consultas se arman con el texto recibido;
   - el usuario, el lugar y los importes llegan desde el navegador.

### Captura nueva

1. **Mientras se captura no se escribe nada en la base.**
   - Todo vive en el navegador, con una copia en `localStorage` por usuario, que vence a los 14 días.
   - Si se cierra la página, al volver se ofrece **"Continuar donde se quedó"** o **"Empezar uno nuevo"**, y las dos se pueden deshacer.
   - Los documentos no se guardan en la copia (el navegador no lo permite); al continuar se piden de nuevo.
2. Los pasos dependen del tipo:

   | Tipo | Pasos |
   |---|---|
   | Comercial / Muestras / Licitación | Tipo → Cliente → Productos → (Documentos) → Facturación → Entrega → Detalle y pago → Revisar |
   | Existencias (solo Fábrica) | Tipo → Productos → Revisar |

   Documentos solo aparece en licitación (OC, contrato y especificaciones requeridos; anexo opcional) y en muestras
   (especificaciones requeridas; anexo opcional).
3. **Guardar** manda todo en una sola petición, con los documentos incluidos. El servidor:
   - valida todo con las mismas reglas que la pantalla (`PedidoCaptura::validar`);
   - toma el usuario y su lugar **de la base**;
   - toma los precios del catálogo;
   - numera con un candado (`GET_LOCK`), así dos guardados al mismo tiempo no sacan el mismo número;
   - escribe todo **en una transacción**: o queda el pedido completo o no queda nada. Si algo falla, borra los archivos ya subidos.
4. Al terminar muestra el No. de control y el No. de pedido, con **Abrir el pedido** (`list_pedidos.php?pedido=N`) y
   **Capturar otro pedido**.
5. Si se pierde la respuesta y el usuario vuelve a guardar, no se crea un segundo pedido. Cada captura lleva una clave
   única, y el servidor recuerda en la sesión los últimos 20 pedidos guardados con su clave.

### Límites conocidos

- **Pedido repetido.** Lo que evita guardar dos veces el mismo pedido funciona dentro de la misma sesión. Puede fallar
  si se pierde la respuesta del guardado, el usuario vuelve a iniciar sesión y continúa el borrador: el servidor ya no
  reconoce la clave y crearía un segundo pedido. Es poco probable, pero conviene saberlo.
- **Números repetidos con la captura anterior.** Mientras las dos capturas convivan, la anterior sigue calculando los
  números en el navegador y sin candado. Si se guarda un pedido en cada captura al mismo tiempo, podrían repetir número.
  La nueva salta los números ya usados, pero la anterior no. El riesgo desaparece al activar la nueva para todos.
- **Borrador con días.** Al continuarlo, precio, código y nombre se toman del catálogo actual. Los productos que ya
  no están activos se marcan y no dejan avanzar hasta quitarlos.
- **Acentos perdidos en el catálogo (dato, no código).** En QA, 408 de los 2,829 productos de `productos_clasif` tienen
  "??" en lugar de una letra acentuada o una Ñ. Ejemplos: "ENTREPA??O" y "LIM??N". Está guardado así en la base
  (bytes `3F3F`), así que se ve igual en las dos capturas y en los pedidos. Se corrige en los datos, no en este
  módulo.

## Qué queda en la base (igual que la captura anterior)

Se comparó con el pedido 49813 de QA (captura anterior) y con pedidos de existencias reales.

| Tabla | Qué se escribe |
|---|---|
| `clientes` | Solo si es cliente nuevo. Lleva el lugar del usuario y `fecha_reg`. |
| `dir_facturacion` | Nueva, o la elegida si se corrigió. |
| `dir_entregas` | Todas las del cliente pasan a `estatus=0`. La del pedido queda en `estatus=1`, con el horario y la forma de entrega; puede ser nueva o la elegida. |
| `pg_pedidos` | `estatus='Control PG'`, `estatus2=1`, `aplicar_iva='Si'`, más el detalle, el pago y el empaque. `fecha_entrega` queda vacía, como antes; se asigna después en la consulta. |
| `clientes_detalle` | `num_ped_cli` = máximo del cliente + 1. En existencias, cliente NULL y número 1. |
| `pg_detalle_pedidos` | Una línea por producto, con `Pza.`, el precio del catálogo y el importe. Un producto va una sola vez por pedido. |
| `productos` / `productos_clasif` | Si el producto del catálogo no tenía `productos` ligado, se crea con precio 0 y se liga (igual que antes). Siempre se sincronizan código, nombre, color y medida. |
| `dir_entregas_esp` / `dir_facturacion_esp` | Copia de las direcciones tal como quedaron. `pg_pedidos.id_entrega` / `idfacturacion` apuntan a estas copias. |
| `documentos` | Tipo `1`: "Autorización de entrega sin factura o recibo", si se indica que no lleva. Tipos `2` a `5`: los archivos en `files/<pedido>/`. |

Existencias usa el cliente 2509 y las direcciones 10. Asesor, pago y empaque quedan vacíos y reglamentos en
"No aplicables", igual que la captura anterior.

`fecha_activacion` = hora de guardar − tiempo que llevó la captura (máximo 7 días). Procesos y Flujos la usan como
inicio de la línea de tiempo; en la anterior era la hora en que se elegía el tipo.

### Correcciones respecto a la captura anterior

- `cant_prod_pedido` guarda la suma de las cantidades. La anterior guardaba 0 por un error y las listas lo recalculaban.
- Las observaciones del pedido se guardan. La anterior borraba las "observaciones adicionales" de licitación.
- "¿Se adjunta factura o recibo?" se pregunta también con dirección nueva; antes solo con una existente.
- Editar la facturación cambia solo la dirección elegida; antes cambiaba todas las del cliente.
- La numeración se calcula en el servidor con la misma regla. Si el número que sale ya existe, se toma el siguiente libre.

## Decisiones de diseño (con datos de Procesos y Flujos)

- **Captura rápida.** La mediana de captura es de 6 min y el p90 de 18 min.
  - El catálogo completo se descarga una vez (~340 KB, 2,829 productos) mientras el usuario elige tipo y cliente.
  - Buscar y filtrar es instantáneo y no vuelve al servidor.
  - **Familias.** Los productos se agrupan por familia, en una lista con su conteo ("Todo el catálogo 2,829, Mesa 824,
    Silla 796…"). La familia es el mismo dato que usaba el filtro "Tipo" (`prod_tipo` del catálogo); un producto sin
    tipo iría a "Sin tipo". Así cada producto está en una y solo una familia, y la suma de las familias siempre es
    igual a "Todo el catálogo", también con texto escrito o con filtros de modelo, tamaño y color. Las familias con 0
    se siguen mostrando (en gris). Con espacio (unos 720 px de paso) la lista va a la izquierda; en pantallas
    angostas es una fila de botones que se desplaza.
  - Se muestran 60 resultados y "Mostrar N más" agrega los siguientes sin mover la lista: todos quedan al alcance.
  - Enter agrega el primer resultado y lleva el foco a su cantidad; Enter en la cantidad regresa al buscador.
  - Al agregar o quitar, la pantalla no se mueve: solo se actualizan los resultados y la franja del último agregado.
  - Bajo el buscador hay una franja de alto fijo con el último producto agregado, su cantidad y "Descripción y
    nota", que abre la ventana de productos en esa línea.
  - **La lista del pedido ya no está en el centro**: está en el resumen. "Ver y editar productos" (o un clic en
    cualquier renglón del resumen) abre la **ventana "Productos del pedido"**, con una caja por producto: nombre y
    quitar; código, precio unitario y avisos; cantidad e importe; y "Descripción" y "Nota para producción". Cada
    botón abre su campo y lo cierra si está vacío. Enter en una cantidad pasa a la del siguiente producto (y al final
    a "Listo"). Se cierra con Esc, "Listo", la X o un clic fuera; el foco no sale
    de ella mientras está abierta y regresa al botón que la abrió.
  - **Copiar productos de un pedido anterior.** Arriba del buscador, un panel plegable muestra los últimos 10 pedidos
    del cliente elegido (o de existencias), con No. de pedido, fecha, No. de control, tipo, estatus y piezas. "Copiar
    N" agrega los productos que aún no están en el pedido; también se puede agregar línea por línea. Se copian la
    cantidad, la descripción propia (solo si era distinta de la del catálogo) y la nota; el precio, código y nombre
    son los del catálogo actual. Los productos que ya no están activos se muestran pero no se copian. Se puede
    deshacer. Lo da `ajax/pedido_captura.php?op=historial` (`PedidoCaptura::historial`), solo lectura.
- **Cliente.** Sin texto se muestran los clientes de los últimos pedidos del usuario.
  - Al elegir uno se preseleccionan su facturación (si solo tiene una) y su última dirección de entrega.
  - El cliente nuevo se registra en el mismo paso, sin salir de la pantalla.
- **Comercial** es el 95% de los pedidos: es la primera tarjeta y lleva la marca "El más usado".
- **Sin precio.** 955 productos del catálogo no tienen precio (no están ligados a `productos`).
  - Se marcan como "Sin precio" antes de agregarlos.
  - El resumen avisa cuántos lleva el pedido.
  - El total del resumen es un estimado con los precios del catálogo.
- **Fecha de entrega.** El 37% de los pedidos no tiene fecha de entrega y 1,032 la recibieron después de guardar. Por
  eso la captura no la pide y lo dice en el paso Entrega.
- **Observaciones.** Se agregaron en el paso Revisar porque 169 pedidos las editaron después de guardar.
- **Resumen siempre visible** (al lado del paso; abajo en pantallas de 1100 px o menos, con un botón "Ver resumen y
  guardar"). Lleva:
  - cliente, entrega (ciudad y empaque) y la lista corta de productos (cantidad, nombre, código e importe);
  - subtotal, IVA 16% y total estimado;
  - **"Para guardar falta:"**, lo que falta según el tipo de pedido (por ejemplo, licitación pide sus tres documentos y
    existencias solo productos). Muestra hasta 7 renglones y "y N más"; cada renglón lleva a su paso con los campos
    marcados. Sin faltantes dice "Todo lo obligatorio está completo.";
  - **"Guardar pedido"**, el único de la pantalla. Con faltantes se ve apagado; si se pulsa, avisa cuántos datos faltan
    y lleva al primero (no envía nada);
  - **"Imprimir vista previa"**: una hoja con todo lo capturado (cliente, facturación, entrega, detalle y pago,
    documentos, productos con totales, observaciones y lo que falta), marcada "VISTA PREVIA · PEDIDO SIN GUARDAR".
    También sale con Ctrl+P. Al imprimir se oculta el resto de la página.
  - En Revisar ya no hay botón Guardar propio: dice qué falta ("Completar lo que falta") o que todo está completo.
- **Entrega: obligatorios resaltados.** La dirección de entrega lleva título con * y la nota "De la dirección basta
  la calle o la ciudad" (ambas con *). Empaque y "¿La entrega lleva factura o recibo?" van cada uno en su renglón, con
  etiqueta grande, y se marcan en rojo si faltan.
- **Validación al avanzar.**
  - Al pulsar "Siguiente" se muestra arriba qué falta y se marcan los campos.
  - Se puede regresar a cualquier paso ya visitado sin perder nada.
- **Paleta y diseño** de Gentelella (azul #2A3F54, verde #1ABB9C). Los estilos van encapsulados en `#pc` para no
  afectar al resto del sistema.
- **Ancho completo.** El módulo no tiene ancho máximo: ocupa todo el contenedor del sistema, con 20 px de margen a
  cada lado, con el menú lateral abierto o cerrado y en cualquier tamaño de pantalla.
- **Responsivo desde 300 px de ancho.** Se probó en Chrome a 300, 360, 390, 768, 1024, 1440 y 1920 px, en todos
  los pasos, sin nada que se salga de la pantalla ni de las tarjetas.
  - Barra de pasos: se ajusta al espacio real, no a un ancho fijo, porque Existencias tiene 3 pasos y Licitación 8.
    Si los nombres no caben, solo el paso actual conserva el suyo. Si aun así no caben, todos quedan con su número
    (el nombre del paso es el título de la tarjeta). Se recalcula al cambiar el tamaño de la ventana.
  - Tipos y documentos son pocas tarjetas (3 o 4), así que se acomodan según el ancho real del paso (container
    query sobre `#pc_contenido`): todas en una fila si caben, si no 2 columnas, y 1 en celular. Nunca quedan
    columnas vacías ni filas de 3 + 1.
  - Direcciones y datos de la revisión usan `minmax(min(Npx, 100%), 1fr)`: tarjetas de ancho parejo, alineadas a
    la izquierda, en una columna en pantallas angostas.
  - Las líneas del pedido son cajas en todos los anchos, con el precio unitario («c/u») junto al código.
  - En los resultados de búsqueda, el botón + queda junto al nombre.
  - En pantallas angostas, la tabla de Revisar oculta la columna Precio y queda con Producto, Cantidad e Importe.
  - A 400 px o menos: filtros en dos columnas, menos relleno, botones de empaque y factura a lo ancho y avisos
    flotantes a todo el ancho.
  - Hay espacio abajo para que los botones flotantes de soporte del sistema no tapen el final del paso.

## Guía y modo práctica

La primera vez que el usuario abre la captura, la guía empieza sola; después solo queda el botón **Guía paso a
paso** para volver a verla. Es un recorrido de unos 20 pasos sobre la
pantalla real: oscurece todo menos la parte que explica, con un globo al lado (abajo, a lo ancho, en celular).

- **El usuario lo hace.** En los pasos clave (tipo, cliente, agregar un producto, pasar de paso, empaque y factura)
  el globo dice «Ahora usted» y Siguiente queda apagado hasta que lo hace; al terminar avanza solo. «Hacerlo por mí»
  lo hace en su lugar (primer cliente reciente o un cliente de práctica, primer producto con precio, etc.).
  Con **cliente nuevo** no avanza sola (la primera letra del nombre ya cuenta): espera a que llene el formulario y
  use Siguiente.
- **Fuera de lo resaltado no se puede hacer clic** (el globo se sacude); sí se puede desplazar la página. Esc cierra
  la guía y deja al usuario en la práctica; «Ver la guía» la retoma donde iba.
- Los pasos que no aplican se saltan solos (p. ej. pedidos anteriores en Existencias o cliente nuevo).
- Se marca como vista en cuanto empieza sola (aunque la cierre de inmediato), en `localStorage`
  (`pgmanage_pedido_guia_<usuario>`): es por navegador, así que en otra computadora o tras borrar los datos del
  navegador vuelve a aparecer una vez.
- Si la cierra en la bienvenida sin haber empezado, también sale de la práctica.

**Modo práctica: el pedido nunca se guarda.** La guía siempre corre sobre un pedido de práctica, con banda y chip
"Práctica" a la vista. Se bloquea en cuatro capas:

1. Interfaz: el resumen dice "Modo práctica: este botón no guarda el pedido"; la hoja impresa dice
   "PRÁCTICA · NO ES UN PEDIDO".
2. `guardar()` no envía nada y avisa cómo salir de la práctica.
3. `api()` se niega a mandar `op=guardar` mientras hay práctica.
4. Servidor: al empezar cada práctica se registra su clave con `op=practica` en
   `$_SESSION['pedido_captura_practica']` (últimas 50) y `guardar` responde **409** si recibe una de esas claves.

El pedido real que el usuario tuviera a medias no se toca: al entrar se respalda el estado en memoria, la práctica
no escribe ni borra el borrador de `localStorage` (y un borrador marcado como práctica nunca se restaura), y
«Salir de la práctica» devuelve todo como estaba.

## Seguridad

- **Peticiones.** Toda petición exige sesión, POST, mismo origen (Origin/Referer), `X-Requested-With` y el token CSRF
  de la página (`$_SESSION['pedido_captura_csrf']`).
- **Permisos.** Son los mismos que `sale_product.php`: administrador, agente_ventas1, Administrativo, consulta1.
  Existencias, solo con lugar Fábrica.
- **Consultas.** Todas son preparadas.
  - Se usa `get_result` si hay mysqlnd; si no, `bind_result`.
  - Los textos se recortan al largo de su columna y se quitan los caracteres de control.
- **Datos que deciden el servidor.**
  - El usuario, el lugar, los precios, los importes y los números.
  - Que las direcciones elegidas sean del cliente.
  - Que la forma de pago y el uso de CFDI estén en las listas.
  - Los documentos pasan por `config/subida_documentos.php`: extensiones permitidas, 50 MB y nombre seguro.
- **Errores.** Los internos van solo al log del servidor; el usuario ve un mensaje claro y sabe que no se guardó nada.

## Pruebas hechas (QA, 2026-12-10)

- **Sintaxis.**
  - `php -l` en PHP 8.2 y en PHP 7.4 (contenedor Docker, con mysqlnd) de todos los archivos tocados.
  - `node --check` de los dos JS.
- **Guardado contra la base de QA, sin dejar nada.** Se usó una copia del modelo que, antes del commit, imprime lo
  escrito y hace rollback. Se probaron tres casos: comercial con cliente existente, comercial con cliente nuevo y
  existencias. Las filas coinciden con las de la captura anterior. Solo quedan huecos en los autoincrementales.
- **Validaciones:**
  - sin tipo, sin productos, cantidad 0 y producto duplicado;
  - sin cliente y facturación de otro cliente;
  - sin empaque, licitación sin documentos y uso de CFDI inválido;
  - existencias con un usuario que no es de Fábrica.
- **Petición `ajax`:** las operaciones correctas responden bien. Se rechazan:
  - sin CSRF: 403;
  - otro origen: 403;
  - GET: 405;
  - sin sesión: 401;
  - operación desconocida: 400.
- **Interfaz en Chrome**, en escritorio de 1440 px y en celular de 390 px, recorrida completa hasta Revisar:
  - búsqueda de cliente y de productos;
  - mensajes de validación;
  - borrador al recargar y "Continuar".

  Sin errores de JavaScript propios. El header anterior sí marca errores de `$ is not defined`, que ya existían.
- **Guardados reales en QA (2026-12-11, app de Docker con PHP 7.4).** En las observaciones dicen "PRUEBA … Se
  puede borrar".
  - **Pedido 49820** (No. de control 8166, No. de pedido 1096): licitación por `ajax` con los cuatro documentos.
    - Quedaron las filas en `documentos` (tipos 2 a 5) y los archivos en `files/49820/`.
    - Se reenvió con la misma clave y devolvió el mismo pedido, sin duplicarlo.
  - **Pedido 49821** (No. de control 8167, No. de pedido 1097): comercial, capturado y guardado desde la interfaz.
    - Mostró la pantalla de éxito y se borró el borrador del navegador.
  - Los dos se abren bien en `list_pedidos.php?pedido=N`: productos, observaciones, documentos, facturación,
    entrega (horario y empaque) y datos de pago. No hubo errores en el log de Apache.
- **Pestaña Pedidos del Panel.** No se pudo abrir sin el TOTP. Usa el mismo mecanismo que las otras secciones.
- **Revisión del 2026-12-11.** Se corrigió:
  - al cambiar de un cliente existente a "cliente nuevo", la facturación y la entrega del anterior seguían elegidas, y
    el servidor rechazaba el pedido con un mensaje confuso;
  - Enter justo después de escribir podía elegir un cliente o producto de la búsqueda anterior;
  - "Deshacer" podía duplicar un producto que ya se había vuelto a agregar;
  - al volver a elegir el mismo cliente se perdían sus direcciones;
  - los borradores viejos no se actualizaban con el catálogo;
  - la vista abría una conexión a la base en cada visita;
  - el código y el nombre del producto guardaban espacios sobrantes;
  - el error de producto inactivo no decía cuál producto era.

  Cada corrección se comprobó en Chrome sin guardar pedidos, y las pruebas de guardado con rollback se repitieron.
- **Rediseño del 2026-12-14** (familias, faltantes y Guardar en el resumen, ventana de productos, pedidos anteriores,
  impresión, obligatorios de entrega). Probado en Chrome a 300, 768 y 1440 px contra QA, con el guardado bloqueado
  en la red (no se creó ningún pedido):
  - familias: "Todo el catálogo" = suma de familias = 2,829, y cada familia tiene el mismo conteo que su tipo en la
    base; recorriendo cada familia con "Mostrar más" aparecen las 2,829 filas. Con el texto "silla" (871) y con un
    modelo elegido la suma sigue cuadrando;
  - faltantes de Comercial, Licitación (con documentos y "y 2 más") y Existencias; el clic lleva al paso;
  - copiar de un pedido anterior (existencias y cliente), agregar una línea y deshacer;
  - ventana: cantidad y descripción se reflejan en el resumen, quitar y deshacer, Esc, Listo, clic fuera y foco;
  - Guardar con faltantes no envía nada; un solo botón Guardar en todos los pasos;
  - vista previa impresa (PDF) con solo la hoja;
  - sin desbordes horizontales y sin errores de JavaScript propios.
- **Guía y modo práctica (2026-12-15).** Probado en Chrome a 300, 768 y 1440 px contra QA, con un pedido real a
  medias en el borrador:
  - la guía empieza sola la primera vez y no después; Esc y «Ver la guía» retoman (si descartó la práctica, empieza de
    nuevo);
  - cliente nuevo: la guía espera y todo el formulario se puede llenar;
  - pasos de acción con Siguiente apagado, avance solo y «Hacerlo por mí»; clic fuera de lo resaltado no hace nada;
  - lo resaltado queda visible en los tres anchos (en celular, arriba del globo); también en un celular chico
    (320 × 568) los botones del globo se ven completos en cada paso;
  - Guardar en práctica no envía petición; el servidor respondió 409 a la clave de práctica (única petición
    `guardar` de la prueba, enviada a propósito);
  - al salir, el pedido real y su borrador quedan intactos;
  - las 66 comprobaciones de la captura siguen bien en los tres anchos.

## Para producción

1. En la base de producción, comprobar que las tablas que escribe el guardado son InnoDB. Con MyISAM, el rollback no
   deshace nada y un error a medias dejaría un pedido incompleto:
   ```sql
   SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
   ('pg_pedidos','pg_detalle_pedidos','clientes','clientes_detalle','dir_entregas','dir_entregas_esp',
    'dir_facturacion','dir_facturacion_esp','documentos','productos','productos_clasif');
   ```
2. Ejecutar `sql/2026_12_10_pedido_captura.sql`. Deja el ajuste inactivo: nadie más que los developers ve la captura
   nueva.
3. Push a `main` y Deploy.
4. Un developer captura desde **Pedidos > Nuevo** un pedido **real**, uno que de todos modos había que capturar, y
   revisa en la consulta:
   - el pedido, los productos, las direcciones y los números;
   - la línea de tiempo de Procesos.

   No conviene un pedido ficticio para luego cancelarlo o borrarlo: los números salen de contar pedidos, y con uno
   menos la captura anterior repetiría un número ya usado.
5. Cuando se decida, activarla en **Panel > Pedidos**. Para volver atrás basta desmarcarla.
