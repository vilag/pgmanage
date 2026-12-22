# Captura nueva de pedidos (pedido_captura.php)

Asistente por pasos para capturar un pedido. **No sustituye** a `sale_product.php`: las dos conviven y un developer
decide cuándo usar la nueva para todos, igual que con el menú nuevo.

| Archivo | Qué hace |
|---|---|
| `pedido_captura.php` | Vista: esqueleto, estilos y aviso de vista previa. |
| `scripts/pedido_captura.js` | El asistente: pasos, búsqueda, borrador local, resumen, guardado y modo práctica. |
| `scripts/pedido_captura_guia.js` | Guía paso a paso sobre el modo práctica (ver «Guía y modo práctica»). |
| `ajax/pedido_captura.php` | Peticiones: `iniciar`, `catalogo`, `clientes`, `cliente`, `historial`, `practica`, `guardar`, `comentario`. |
| `modelos/PedidoCaptura.php` | Reglas, validación y el guardado en una sola transacción. |
| `sql/2026_12_10_pedido_captura.sql` | Ajuste `pedido_nuevo_activo` (inactivo). |
| `scripts/pedido_eleccion.js`, `css/pedido_eleccion.css` | Aviso de la nueva versión en Pedidos > Nuevo y al abrir `sale_product.php` para capturar (ver «Aviso de la nueva versión»). |
| `ajax/pedido_eleccion.php` | Registra lo que elige cada usuario en el aviso. |
| `modelos/PedidoCapturaUso.php` | Elecciones, pedidos guardados con la nueva y el resumen del panel. |
| `sql/2026_12_15_pedido_captura_uso.sql` | Tablas `pedido_captura_eleccion` y `pedido_captura_pedido`. |
| `sql/2026_12_17_pedido_captura_comentario.sql` | Tabla `pedido_captura_comentario` (ver «Comentarios y sugerencias»). |

## Activación

1. Ejecutar `sql/2026_12_10_pedido_captura.sql` y `sql/2026_12_15_pedido_captura_uso.sql`, en QA y en producción. Si
   no se ejecuta el primero, el panel crea el registro al guardar por primera vez, pero así queda igual que los demás
   ajustes. Sin el segundo todo funciona, pero no se registra el uso y el panel pide el script.
2. Mientras el ajuste esté inactivo:
   - Los **developers** ven la captura nueva en el enlace **Pedidos > Nuevo**, con el aviso "Vista previa para developers".
   - Los **demás usuarios** siguen en `sale_product.php`. Si abren `pedido_captura.php` directamente, se les redirige ahí.
   - No hay aviso de la nueva versión ni resumen de uso en el panel.
3. Para activarla para todos: **Panel de administración > Pedidos > "Usar la captura nueva de pedidos para todos"**.
   - Pide contraseña y código TOTP, como todo el panel.
   - El cambio queda en la bitácora.
   - Aplica en la siguiente página de cada usuario. Los ajustes se leen de `ajustes.json`, sin abrir conexión a la base.
   - Desde ese momento, **Pedidos > Nuevo** (y abrir `sale_product.php` para capturar) muestra a todos (developers
     incluidos) el aviso de la nueva versión y cada
     usuario elige con cuál capturar. El panel muestra cuántos usan cada una.
4. Para volver atrás, se desmarca el mismo ajuste. No hay que migrar nada: los pedidos que guarda la captura nueva son
   iguales a los de la anterior.
5. Desde la captura nueva siempre hay un enlace **"Usar la captura anterior"**.

## Aviso de la nueva versión (con la captura nueva activa para todos)

Al dar clic en **Pedidos > Nuevo**, en lugar de abrir una captura, se muestra una ventana: "Una nueva forma de
capturar pedidos", con tres ventajas y dos botones, **Usar la nueva versión** y **Seguir con la anterior**.
- Diseño "Aviso de nueva captura de pedidos" (`css/pedido_eleccion.css`):
  - En escritorio va en dos columnas: el texto y, a la derecha, un dibujo de la captura nueva (pasos, resumen y
    "Guardar pedido").
  - Entre 600 y 999 px va en una columna, sin el dibujo.
  - En celular es una hoja desde abajo, con los botones uno sobre otro.
- Usa la letra Figtree, servida desde `css/fuentes/`. Su licencia OFL está en `css/fuentes/figtree-OFL.txt`; no se
  pide a Google. Solo trae caracteres latinos, que incluyen los del español. Si no carga, se usa la letra del sistema.
- Aparece cada vez que se da clic en Nuevo: el usuario puede cambiar de captura en cualquier pedido. Si ya eligió
  antes, la ventana dice cuál y deja el foco en ese botón (con Enter repite la elección). La última elección se
  recuerda en el navegador (`localStorage`), sin consultar la base.
- Esc, la ✕ o un clic fuera la cierran sin elegir y sin registrar nada.
- Ctrl/Cmd + clic o clic con la rueda abren la captura nueva en otra pestaña, sin la ventana.
- Si el script no carga, el enlace abre la captura nueva, que tiene "Usar la captura anterior".
- Los dos menús (`header.php` y `header_nuevo.php`) marcan el enlace con `data-pedido-nuevo`; `header_selector.php`
  carga el script solo con el ajuste activo.
- **Al abrir `sale_product.php` para capturar** (sin `?pedido=N`; por ejemplo, con un marcador o escribiendo la
  dirección) aparece
  la misma ventana. "Seguir con la anterior" registra la elección y la cierra; "Usar la nueva versión" lleva a
  `pedido_captura.php`; Esc o la ✕ la cierran sin registrar.
  - No aparece si en esa pestaña se acaba de elegir la anterior en el menú o con "Usar la captura anterior" de la
    nueva. Es una marca en `sessionStorage` de una sola vez y 2 minutos; si después se recarga la página, vuelve a
    preguntar.
  - Tampoco aparece en `sale_product.php?pedido=N` (consulta de un pedido), ni a quien no tiene los permisos de la
    captura. `header_selector.php` lo indica con `data-al-abrir="1"` en el script.

**Qué se registra** (`modelos/PedidoCapturaUso.php`):
- `pedido_captura_eleccion`: por usuario, la última elección, cuántas veces eligió cada una y las fechas. Cuenta el
  aviso y el enlace "Usar la captura anterior" de la nueva. Lo manda `ajax/pedido_eleccion.php` (POST, mismo sitio,
  token CSRF de la sesión); si no responde en 1.5 s la página abre la captura de todos modos.
- `pedido_captura_pedido`: cada pedido guardado con la captura nueva, después de confirmar el guardado. Si falla, solo
  queda en el log: nunca impide guardar. Los demás pedidos guardados (`estatus2 = 1`) son de la anterior, que no se
  modifica.

**En el panel** (pestaña Pedidos, solo con el ajuste activo): usuarios que eligen la nueva y la anterior (por su
última elección); usuarios y pedidos guardados con cada una desde la activación (fecha del último cambio del ajuste);
y el detalle por usuario. No cuenta a los developers. Quien guardó con las dos cuenta en ambas.

Los demás enlaces a `sale_product.php?pedido=N` no cambian; por ejemplo, los de notificaciones y listas. Esa vista
sigue siendo la consulta del pedido.

## Comentarios y sugerencias

En la confirmación, después de guardar un pedido, hay un campo opcional **"¿Algo que podamos mejorar?"** para enviar
comentarios o sugerencias sobre la captura.
- Hasta 2000 caracteres (`PedidoCaptura::COMENTARIO_MAX` y `COMENTARIO_MAX` en el script). El servidor quita los
  emojis y demás caracteres de 4 bytes (la tabla es `utf8`) y los de control.
- Se envía con `op=comentario` (mismas reglas que las demás peticiones) a `pedido_captura_comentario`, con el usuario,
  la fecha y el pedido recién guardado. El pedido solo se asocia si ese usuario lo guardó en su sesión
  (`pedido_captura_hechos`); si no, queda `0`.
- Al enviarlo muestra "¡Gracias!" y permite mandar otro. Si el usuario escribió algo y no lo envió, se le pregunta
  antes de perderlo: con un `confirm` en Capturar otro pedido y con el aviso del navegador (`beforeunload`) al salir
  de la página (Abrir el pedido, el menú, cerrar la pestaña).
- Sin la tabla, el pedido se guarda igual y el campo avisa que no se pudo enviar el comentario.
- **En el panel** (pestaña Pedidos, debajo del uso de las capturas, solo con el ajuste activo): los 200 más
  recientes, con fecha, usuario, enlace al pedido y el texto. Sin la tabla pide el script.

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
4. Al terminar muestra el No. de control y el No. de pedido, con **Abrir el pedido** (`list_pedidos.php?pedido=N`),
   **Capturar otro pedido** y el campo de comentarios (ver «Comentarios y sugerencias»).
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
- **Acentos perdidos en el catálogo (dato, no código).** En la copia de producción, 408 de los 2,885 productos activos de `productos_clasif` tienen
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
- **Uso de CFDI con un solo espacio.** En la captura anterior las opciones no tienen `value`, así que el navegador manda
  el texto con los espacios juntados: en la base queda "G03 - Gastos en General". La nueva tenía "G03 -  Gastos en
  General" (doble espacio, copiado del HTML) en G03, I02 y demás. Ahora guarda el mismo texto que la anterior; el
  servidor junta los espacios antes de comparar y los borradores de antes se corrigen al continuarlos. Ningún código
  depende del doble espacio.

## Revisión con los datos de producción (QA actualizado el 2026-12-15)

QA es ahora una copia de producción (11,386 pedidos, el último 50532), con los flujos, procesos y el mapa de datos de
todo lo recopilado. Se volvió a comparar el guardado de `sale_product.php` con este módulo, solo con consultas de
lectura.

### Lo que se confirmó igual

- **Numeración.** La regla del servidor da el siguiente número correcto en todos los lugares (No. de control 8674; Zuno
  4260, AJM 2412, Fábrica 1163, Ventas Alterno 832, AnaVentas 12). En 12 meses no hay números repetidos.
- **Lo que se llena después de guardar** no le toca a la captura, ni a la anterior ni a esta:
  - `fecha_entrega` la asigna Embarques (444 veces en 12 meses, en promedio 28 h después de guardar);
  - `pg_detped`, `cant_procesada` y `check_entrega` los llenan producción y entregas desde `list_pedidos.php`
    (dividir producto, entregas parciales);
  - `subtotal`, `iva` y `total` de `pg_pedidos` quedan vacíos en el 97% de los pedidos: solo los llena
    `upd_importes`, que usan los administradores.
- **Columnas que ya no se usan.** `coordenadas`, `empaque`, `horario_ent` y `dir_ent` de `dir_entregas_esp` están
  vacías en el 100% de los pedidos recientes; la captura nueva tampoco las llena.
- **Borradores abandonados.** La anterior deja 2,713 pedidos a medias en la base (54 en los últimos 30 días). La
  nueva no deja ninguno.
- **Permisos.** Los distribuidores (la categoría que más usa `sale_product.php`) tienen los mismos permisos aquí.

### Lo nuevo que se agregó

Del flujo de `sale_product.php` (91 visitas) y de los 752 pares de pedidos seguidos de un mismo cliente con el mismo
usuario (12 meses), contando solo cuando el pedido anterior traía el dato (así se mide lo que hace el precargado):

| Dato | Igual en el siguiente | Distinto | Quedó vacío |
|---|---|---|---|
| LAB | 99% | 0% | 1% |
| Asesor, levantó | 98% | 2% | 0% |
| Método de pago | 97% | 1% | 2% |
| Autorización | 94% | 2% | 3% |
| Medio | 93% | 6% | 1% |
| Uso de CFDI | 92% | 6% | 1% |
| Forma de pago | 90% | 7% | 2% |
| Empaque | 85% | 15% | 0% |
| Condiciones | 83% | 16% | 0% |

Condiciones y empaque son los que más cambian (uno de cada seis pedidos): por eso el aviso pide revisarlos.

Además, cada usuario pone casi siempre lo mismo: Aldo (Zuno, 403 pedidos) pone asesor "Ana" 367 veces, autorización
"Adriana Ponce", medio "recomendacion" y LAB "Gdl"; Ventas pone asesor "Ventas" y condiciones "Contado". En la
anterior se escribe a mano cada vez, con variantes ("Recomendación", "recomendacion", "Adriana Por"…).

1. **Precargar del último pedido del cliente.** Al elegir un cliente existente, condiciones, asesor, levantó, medio,
   LAB, autorización, método y forma de pago, uso de CFDI y empaque toman lo de su último pedido guardado **con el
   mismo usuario** (`PedidoCaptura::ultimo_pedido`, que llega en `op=cliente` como `ultimo`). La forma de pago y el uso
   de CFDI se buscan por su clave en la lista actual; lo que ya no existe en la lista se deja vacío.
2. **Lo que el usuario pone casi siempre.** `op=iniciar` trae `sugerencias` (`PedidoCaptura::sugerencias`): de los
   pedidos de 12 meses, los valores que el usuario usó al menos 2 veces (y, en condiciones, medio y LAB, los de todos
   con al menos 3), sin distinguir mayúsculas ni acentos y con la forma más usada. Si un valor está en el 60% o más
   de sus pedidos (con 5 o más), se pone solo en un pedido nuevo. Si no hay, asesor y levantó llevan el nombre del
   usuario, como antes. Los demás valores se ofrecen como sugerencias al escribir (lista del navegador).
3. **Qué es automático.** Cada campo precargado se marca como "del cliente" o "del usuario" (`estado.auto`). Al
   editarlo deja de ser automático y ya no se reemplaza. Al cambiar de cliente, los automáticos toman lo del nuevo
   cliente; con cliente nuevo regresan a lo del usuario.
4. **Se dice de dónde salió.** En Detalle y pago: "Tomado del último pedido de este cliente (No. 4259, 14 dic 2026):
   … Lo que usted pone casi siempre: … Revíselos y cambie lo que este pedido lleve distinto." En Entrega, bajo el
   empaque: "Como en el último pedido de este cliente (No. N)".
5. **Filtros de subtipo y submodelo.** Desde el 10 de diciembre `sale_product.php` busca por niveles: tipo → subtipo →
   modelo → submodelo → tamaño. La nueva agrega Subtipo (sillas con o sin paleta, pizarrón, corte, rotafolio…) y
   Submodelo a los filtros. Solo aparecen cuando los productos que se ven los tienen.
6. **Otros colores.** El 12% de los pedidos lleva el mismo modelo y tamaño en varios colores (3.5 en promedio), y
   "Cambio de producto" después de guardar (131 veces, 92 pedidos) es casi siempre cambiar el color. La franja del
   último agregado ofrece "Otros colores (N)": deja en los resultados ese producto en todos sus colores para
   agregarlos con +, con un filtro "Colores de SBCOSOL13 ✕" que se quita con un clic.
   - Los colores se reconocen por el **código**, no por modelo y tamaño del catálogo: mismo código y familia salvo
     las dos letras finales (SBCOSOL13**AZ**, MRFOR61275**NA**). Modelo y tamaño no sirven: la silla con solera, la de
     parrilla y la de raqueta comparten modelo "CONCHA" y tamaño "PRIMARIA"; los 12 colores de la mesa MRFOR61275
     traen tres tamaños distintos ("SECUNDARIA", "60 cm x 120 cm", "MAESTRO"); y 843 de 846 mesas no tienen color en
     el catálogo. Con el código salen 317 grupos con 2,041 productos.
   - Si todas las terminaciones son de color (AZ, VE, RO, NA, AM, NE, GR, TI, BL…) dice "Otros colores"; si no (letras
     sueltas A–Z, estructuras), "Otras versiones".

Ninguna de estas mejoras cambia lo que se escribe en la base: solo llena antes los mismos campos.

## Decisiones de diseño (con datos de Procesos y Flujos)

- **Captura rápida.** La mediana de captura es de 6 min y el p90 de 18 min.
  - El catálogo completo se descarga una vez (~340 KB, 2,885 productos) mientras el usuario elige tipo y cliente.
  - Buscar y filtrar es instantáneo y no vuelve al servidor.
  - **Familias.** Los productos se agrupan por familia, en una lista con su conteo ("Todo el catálogo 2,885, Mesa 846,
    Silla 825…"). La familia es el mismo dato que usaba el filtro "Tipo" (`prod_tipo` del catálogo); un producto sin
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
- **Sin precio.** 931 productos del catálogo no tienen precio (no están ligados a `productos`).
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
- **Revisión con datos de producción (2026-12-15).** Contra el QA nuevo, en Chrome a 300, 768 y 1440 px, con el
  guardado bloqueado en la red. Como el usuario developer no tiene pedidos propios, las respuestas de `iniciar` y
  `cliente` se completaron en el navegador con los valores reales de un usuario de Zuno:
  - consultas: sugerencias de los usuarios 2, 6 y 25 y último pedido de clientes reales (otro usuario recibe nada);
    `iniciar` responde en 0.3–0.6 s;
  - pedido nuevo con lo del usuario; al elegir cliente, todo lo del último pedido (y la autorización del usuario,
    que ese pedido no traía); avisos en Detalle y en Entrega; sugerencias al escribir;
  - un campo editado se queda al cambiar a cliente nuevo; los demás regresan a lo del usuario;
  - ninguna opción de uso de CFDI con doble espacio; un borrador de antes con "G03 -  Gastos en General" queda con un
    espacio al continuarlo;
  - Subtipo en Silla (con paleta, sin paleta, banco); la suma de familias sigue igual a "Todo el catálogo";
  - "Otros colores (4)" de SBCOSOL13AZ, "Otros colores (11)" de MRFOR61275NA y "Otras versiones (25)" de la letra
    suelta CL19SA dejan exactamente ese grupo (y las familias cuadran); el filtro se quita con su ✕;
  - la guía menciona los datos precargados (paso Detalle), "Otros colores" y el filtro de subtipo;
  - el catálogo cuadra con la base (2,885 y cada familia); las 66 comprobaciones de la captura y las 58 de la guía
    siguen bien en los tres anchos; sin desbordes ni errores de JavaScript propios.

## Comparación de lo guardado: captura anterior contra nueva (QA, 2026-12-15)

Se capturaron los mismos pedidos con las dos capturas, como el usuario developer (lugar Fábrica), manejando cada una
desde el navegador (la anterior con sus propios diálogos y botones; la nueva con su interfaz). Antes y después de
cada pedido se tomó una foto de la base: los registros nuevos de todas las tablas y el estado de los registros ya
existentes que el pedido podía tocar (cliente, sus direcciones de facturación y entrega, productos y su liga).

| Variante | Tipo | Cliente | Facturación | Entrega | Anterior | Nueva |
|---|---|---|---|---|---|---|
| V1 | Comercial | nuevo | nueva | nueva, copiando la del cliente; camión; con factura | 50535 | 50542 |
| V2 | Comercial | existente | existente | existente; local | 50536 | 50543 |
| V3 | Comercial | existente | existente corregida (teléfono y correo) | nueva, otra ciudad; paquetería | 50537 | 50544 |
| V4 | Licitación | existente | existente | existente; sin factura; 4 documentos; observaciones | 50539 | 50545 |
| V5 | Muestras | existente | existente | la nueva de V3; 1 documento | 50540 | 50546 |
| V6 | Existencias | (fijo) | (fijo) | (fijo) | 50541 | 50547 |

Hay productos con precio, con descripción y nota editadas, y un producto sin liga (V1, crea su registro en
`productos` y lo liga en `productos_clasif`).

**Resultado: lo guardado es igual.** Se compararon columna por columna `pg_pedidos`, `pg_detalle_pedidos`,
`dir_entregas_esp`, `dir_facturacion_esp`, `clientes_detalle`, `documentos`, los clientes y direcciones nuevos y los
cambios a direcciones existentes (estatus, horario, datos corregidos), sin ignorar más que ids, folios y fechas.
`fecha_envio_enlace` queda igual a `fecha_pedido` en las dos, la numeración (control y pedido) siguió consecutiva al
intercalar ambas, y los archivos quedan en `files/<pedido>/` con los mismos nombres (`1_orden_compra.pdf`,
`2_contrato.pdf`…) y los mismos tipos, incluido el tipo 1 "sin factura".

El producto sin liga se revisó aparte: la anterior lo creó en un intento previo que no se terminó (el 3332, ligado a
la clasificación 1073), así que en su V1 ya estaba ligado; la nueva creó el 3333 y lo ligó a la 1072. Los dos
registros son iguales salvo el código, nombre y color de cada clasificación (familia 7, medida 61x51, precio 0.00,
estatus 0, `idtbl_prod` 0, sin imagen). Fuera de eso, ninguna tabla (de las que tienen id autoincremental, que es como
se detectan los registros nuevos) recibió registros en una captura y no en la otra.

Las únicas diferencias son las correcciones ya descritas:
- `cant_prod_pedido`: 0 en la anterior, la suma de cantidades en la nueva (todas las variantes).
- Observaciones de licitación (V4): la anterior las guarda al teclear (`update_observ_lic`), pero al guardar el pedido
  el `UPDATE` de `guardar_pedido` (`modelos/Diseno.php`) pone `observaciones=''`; la nueva las conserva.

**Error encontrado en el camino (no es de la captura nueva).** La anterior sube los documentos de licitación a la
vez, cada uno en su petición. Desde la subida segura (`config/subida_documentos.php`, 2026-12-05), si dos peticiones
llegaban juntas y la carpeta `files/<pedido>/` no existía, una creaba la carpeta y la otra fallaba con "No se pudo
crear la carpeta del pedido en el servidor.". Ahora, si `mkdir` falla, se vuelve a revisar si la carpeta ya existe.
Depende de que las peticiones coincidan: en la copia de producción del 2026-12-15, las dos licitaciones con documentos
desde el 2026-12-05 (50495 y 50525) quedaron completas.

## Para producción

1. En la base de producción, comprobar que las tablas que escribe el guardado son InnoDB. Con MyISAM, el rollback no
   deshace nada y un error a medias dejaría un pedido incompleto:
   ```sql
   SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN
   ('pg_pedidos','pg_detalle_pedidos','clientes','clientes_detalle','dir_entregas','dir_entregas_esp',
    'dir_facturacion','dir_facturacion_esp','documentos','productos','productos_clasif');
   ```
2. Ejecutar `sql/2026_12_10_pedido_captura.sql`, `sql/2026_12_15_pedido_captura_uso.sql` y
   `sql/2026_12_17_pedido_captura_comentario.sql`. El primero deja el ajuste inactivo: nadie más que los developers ve
   la captura nueva. Los otros dos solo crean tablas vacías.
3. Push a `main` y Deploy.
4. Un developer captura desde **Pedidos > Nuevo** un pedido **real**, uno que de todos modos había que capturar, y
   revisa en la consulta:
   - el pedido, los productos, las direcciones y los números;
   - la línea de tiempo de Procesos.

   No conviene un pedido ficticio para luego cancelarlo o borrarlo: los números salen de contar pedidos, y con uno
   menos la captura anterior repetiría un número ya usado.
5. Cuando se decida, activarla en **Panel > Pedidos**: todos ven el aviso de la nueva versión y eligen. El uso se ve
   en la misma pestaña. Para volver atrás basta desmarcarla.
