# Flujos del sistema

Módulo `flujos.php` (menú **Flujos del sistema**, solo categoría **developer**). Aprende cómo se usa cada proceso mientras los usuarios trabajan: qué vistas y ventanas abren, qué botones usan y en qué orden, qué peticiones AJAX disparan, qué código ejecuta cada una (JS → `ajax/` → `modelos/`) y qué tablas lee o modifica.

## Cómo guarda la información

- **Un registro JSON por flujo** en la tabla `dev_flujo` (clave única `vista:<archivo>`). Si se detecta algo nuevo (una acción, una ventana, una tabla, un archivo, una forma de llegar a la vista), se actualiza **el mismo registro**, sube su `version` y queda anotado en su historial de cambios. Nunca se crea otro registro para el mismo flujo.
- **Capturas de pantalla en base64** en `dev_flujo_captura`, una por elemento (la vista o cada ventana). Una captura nueva reemplaza a la anterior.
- **Historial de consolidaciones** en `dev_flujo_consolidacion` (pestaña **Consolidaciones**): una fila por corrida (nocturna, botón, al abrir el módulo o **Descartar eventos**) con los eventos consolidados, los archivos de eventos que se borraron después, los que no se pudieron borrar, y si fue correcta, incompleta o falló, con el motivo. Si la base no responde, la corrida se anota en un archivo de la carpeta de datos y pasa a la tabla en la siguiente consolidación.
- El developer puede ponerle nombre y notas a cada flujo, volver a analizar su código u olvidarlo.

## Pestaña Procesos (pedido → OP → salida)

Línea base para optimizar el proceso sin tocarlo. Arma la línea de tiempo de cada pedido guardado en los últimos 24 meses con las fechas que el sistema ya guarda y la resume:

- **Tiempo por etapa**: mediana, 75% y 90% de captura del pedido, espera de OP, producción, surtido sin OP y cierre.
  - Producción y surtido sin OP terminan cuando todas las partidas quedan fabricadas, surtidas, de existencia o canceladas. Es la misma fecha que `fecha_valid_term` de welcome.php.
  - Aparte se muestran la espera de salida, de la OP a la primera salida y hasta el último avance.
  - También se cuentan los pedidos con fechas *fuera de orden*, que no entran en los tiempos.
- **Indicadores de producción y entrega** (sustituyen a welcome.php, que ya no se usa): producción a tiempo y entrega después de terminar, de los últimos 12 meses, con la misma regla de `modelos/Welcome.php` y `calculos_base1.php`. Se calculan directo de las partidas, sin depender de `calculos_base1.php`. Validado contra los valores que guardó ese script en 2024: coinciden, con diferencias de 1 o 2 pedidos por mes.
  - Debajo, las listas de **pedidos fuera de tiempo** de los últimos 3 meses con datos (la "Tabla de resultados" de welcome.php), con la justificación que se capturó en welcome.php (`coment_vencim` y `coment_entrega_ind`). Ya no hay dónde capturar justificaciones nuevas.
- **Por año** (toda la historia, como el resumen de welcome.php que llenaba `calculos_ind.php`): pedidos, con partidas terminadas, entregados y cancelados. Cuenta como terminado lo que cumple la regla de hoy o lo que `calculos_base1.php` ya había registrado (`cant_est`), porque muchas partidas de pedidos viejos ya entregados quedaron después como "Apartado".
- **Por lugar** (el lugar del usuario que capturó el pedido, como en welcome.php) y **productos más pedidos** en pedidos comerciales y de licitación del periodo.
- Como en welcome.php, **no se cuentan los pedidos de reposición de existencias** (cliente EXISTENCIAS PG, IDs 2509, 2511 y 2512, o tipo Existencias).
- **Cómo terminan** (estatus_pedido_fab) y sus motivos de retraso y cancelación. También la **entrega contra la fecha prometida**.
- **Caminos**: los hitos en el orden en que ocurrieron (por ejemplo, avances de producción capturados después de la salida).
- **Correcciones** (historial_mov): reasignaciones de fecha y cambios de producto después de la OP.
- **Pedidos abiertos**: en qué etapa están y cuántos días llevan en ella.
- Desgloses **por mes** y **por tipo**, y **calidad de los datos**: qué porcentaje de pedidos tiene cada fecha.

De dónde sale cada fecha está al inicio de `modelos/Flujos_procesos.php`.

Solo **lee** las tablas del negocio. Lo único que escribe es la tabla `dev_proceso`, un JSON por proceso; si un cálculo falla, se conserva el anterior y se muestra el error. Se recalcula en la consolidación nocturna (el resultado aparece en su mensaje si falla) o con el botón **Recalcular**, como máximo una vez por minuto y uno a la vez. Son 12 consultas agrupadas (unos 1.5 segundos con la base de QA): las de los pedidos recorren cada tabla desde el primer pedido de la ventana y el resumen por año recorre toda la historia. Nunca hace una consulta por pedido, porque las tablas de seguimiento no tienen índice por `idpedido`.

## Por qué no sobrecarga el sistema

- Sin `config/entorno_dev.php` no hace nada (solo revisa que el archivo no existe). Con el archivo, la captura empieza **pausada**.
- Las peticiones de los usuarios **nunca consultan ni escriben la base** para la captura. Al terminar cada petición se agrega una línea JSON a un archivo del día (medido: ~1 µs por consulta analizada y ~0.15 ms por petición).
- En el navegador (`scripts/flujos_captura.js`) los eventos se juntan en memoria y se envían en **un solo paquete al salir de la vista**, con `navigator.sendBeacon`. El receptor (`ajax/flujos_evento.php`) no abre la base ni bloquea la sesión.
- La consolidación en la base se hace cada día a las 3:00 a.m. de Guadalajara (ver abajo), con una sola conexión, o con el botón **Consolidar ahora**, por tramos de 6 segundos. Al abrir el módulo solo se consolida sola si lo pendiente cabe en un tramo (1 MB); si hay más, espera a la noche o al botón, que avisa antes de empezar.
- Hay tope de MB por día, porcentaje de sesiones a capturar y lista de usuarios excluidos.
- Cualquier fallo de la captura se ignora: nunca interrumpe una vista ni una petición.

## Qué NO guarda

Lo que el usuario escribe, el SQL, los parámetros (solo `op`) ni las respuestas. De los botones de filas y celdas solo guarda el nombre de la función (su texto suele ser información de clientes). Los números se reemplazan por `#`. Las capturas de pantalla solo las toma un developer, con permiso del navegador.

## Puesta en marcha en QA

1. Ejecutar en la base de QA `sql/2026_10_30_flujos.sql`, `sql/2026_10_31_flujos_consolidacion.sql` y `sql/2026_12_07_flujos_procesos.sql`.
2. Crear el usuario developer: editar la contraseña en `sql/2026_10_30_usuario_developer.sql` (mínimo 12 caracteres; **no guardar el archivo con la contraseña**, el repositorio es público) y ejecutarlo. Crea el login `developer` (ID 9000) como copia del administrador del sistema (ID 1) con categoría Developer. El developer siempre ve el menú nuevo.
3. Copiar `config/entorno_dev.ejemplo.php` como `config/entorno_dev.php` y poner en `carpeta_datos` una carpeta **fuera de la carpeta pública** (en Hostinger, junto a `public_html`; en Docker, `/tmp/pgmanage_flujos`). Es la ruta **dentro del servidor**, no la dirección web del Administrador de archivos: en Hostinger empieza con `/home/<usuario>/` (por ejemplo `/home/u123456789/domains/<dominio>/pgmanage_flujos`).
4. Entrar como developer → **Panel de administración** (`panel_admin.php`) → pestaña **Flujos** → marcar **Capturar flujos** → **Guardar**. Al guardar se crea la carpeta de datos.
5. Dejar que los usuarios trabajen. Al abrir el módulo se consolida lo pendiente.

Para capturas de pantalla: en la misma pestaña **Flujos** del panel, activar **Mostrar el botón Capturar pantalla a los developers**. Aparece abajo a la izquierda en cada vista; la primera vez el navegador pide permiso para compartir la pestaña. Mientras el permiso siga activo, cada ventana que se abra se captura sola una vez.

## Consolidación nocturna (Cron Job)

`cli/flujos_nocturno.php` consolida todo lo pendiente cada día a las **3:00 a.m. de Guadalajara**, sin que nadie abra el módulo, recalcula la pestaña **Procesos** y borra los archivos de eventos sin consolidar de hace más de N días (ajuste **Borrar eventos sin consolidar con más de**, 30 por defecto). Solo borra archivos `eventos_*.jsonl` / `proceso_*.jsonl` de la carpeta de datos: nunca los flujos guardados ni datos del sistema.

- El Cron Job se programa **cada hora**; el script solo trabaja cuando en Guadalajara son las 3 a.m. (una vez por día) y en las demás horas termina sin abrir la base. Así no importa la zona horaria del servidor.
- Usa una sola conexión a la base para toda la consolidación (tope de 5 minutos).
- No se puede abrir por internet: termina si no corre en línea de comandos (y `.htaccess` bloquea `/cli`).
- El resultado se ve en el módulo, en **Consolidación nocturna** y en la pestaña **Consolidaciones**; si deja de correr más de 2 días, el módulo avisa.
- Se apaga desmarcando **Consolidar y limpiar automáticamente** en el **Panel de administración**, pestaña **Flujos**.

**Hostinger** (hPanel → Avanzado → Cron Jobs → PHP), cada hora (`0 * * * *`):

```
/usr/bin/php /home/<usuario>/domains/<dominio>/public_html/cli/flujos_nocturno.php
```

(la ruta exacta de la carpeta del sitio aparece en el Administrador de archivos de hPanel). Crear uno en QA y otro en producción, cada uno con la ruta de su sitio.

**Probarlo sin esperar a las 3 a.m.** (`--ahora` ignora la hora y la fecha de la última ejecución):

```
php cli/flujos_nocturno.php --ahora
```

En Docker, con el mismo usuario que Apache (si se corre como root, Apache ya no podría escribir los archivos que cree):

```
docker compose exec -u www-data web php cli/flujos_nocturno.php --ahora
```

## Pasar a producción

Mismo procedimiento, más el Cron Job. Mientras no exista `config/entorno_dev.php` en producción, el código nuevo no captura nada (y el Cron Job no hace nada). Para apagarlo en cualquier momento: desmarcar **Capturar flujos**, o borrar `config/entorno_dev.php`.

## Archivos

| Archivo | Qué hace |
|---|---|
| `config/flujos_captura.php` | Captura en el servidor (incluido por `config/Conexion.php` y `header_selector.php`) |
| `scripts/flujos_captura.js` | Captura en el navegador |
| `ajax/flujos_evento.php` | Recibe el paquete del navegador |
| `scripts/flujos_pantalla.js` | Botón de captura de pantalla (solo developers) |
| `modelos/Flujos.php`, `ajax/flujos.php`, `flujos.php`, `scripts/flujos.js` | Consolidación, análisis de código y pantalla del módulo |
| `cli/flujos_nocturno.php` | Consolidación, limpieza y cálculo de Procesos nocturnos (Cron Job) |
| `modelos/Flujos_procesos.php` | Pestaña Procesos (solo lectura de las tablas del negocio) |
| `sql/2026_10_30_flujos.sql`, `sql/2026_10_31_flujos_consolidacion.sql`, `sql/2026_12_07_flujos_procesos.sql`, `sql/2026_10_30_usuario_developer.sql` | Tablas, historial de consolidaciones, procesos y usuario developer |
