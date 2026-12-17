# Monitor BD

Pestaña **Monitor BD** del [panel de administración](panel_admin.md) (solo developers). Sirve para ver cómo suben y
bajan las conexiones a la base y qué módulos generan más carga de consultas, para saber qué optimizar.

## Qué muestra

| Parte | Qué dice |
|---|---|
| Avisos | Fallas al conectar del periodo, con su causa (por ejemplo `1203`: el usuario llegó a `max_user_connections`) |
| Indicadores | Conexiones, pico de conexiones al mismo tiempo (y el límite del usuario de la base), fallidas, consultas, tiempo en la base, consultas lentas, tiempo para conectar, peticiones automáticas |
| Conexiones a la base | Barras por intervalo: abiertas y fallidas |
| Conexiones abiertas al mismo tiempo | Pico de cada intervalo. Si se acerca al límite, se dibuja la línea del límite |
| Tiempo esperando a la base | Segundos sumados de todas las consultas, por intervalo |
| Módulos que más cargan | Archivo + `op`, ordenado por tiempo en la base. *Señales*: muchas consultas por petición (posible consulta dentro de un ciclo), lentas, errores SQL, conexiones fallidas, peticiones que retienen la conexión, peticiones que la pantalla repite sola |
| Consultas que más pesan | Huella del SQL (sin valores), veces, veces por petición, tiempo total, promedio, máximo y desde qué módulos |
| Usuarios | Quién genera más consultas |
| En vivo | Conexiones abiertas ahora del usuario de la base (`SHOW PROCESSLIST`): estado, segundos, consulta en curso y módulo probable |

Periodos: última hora (barras de 1 min), 6 h (5 min), 24 h (15 min) y 7 días (1 h). Los periodos empiezan en hora
cerrada: "Última hora" a las 17:40 muestra desde las 16:00.

**Cómo leerlo.** Lo que satura al hosting es el número de conexiones abiertas al mismo tiempo: cada petición que usa
la base tiene una conexión abierta desde que empieza hasta que termina. Un módulo pesa por dos cosas: muchas consultas
(cada una es una ida y vuelta al servidor de la base) y peticiones largas que retienen su conexión. Empiece por los
primeros módulos de la tabla y por las consultas marcadas *se repite N veces por petición*: casi siempre es una
consulta dentro de un ciclo que se puede reemplazar por una sola con `JOIN` o `IN (...)`.

## Cómo mide sin cargar al sistema

- `config/Conexion.php` abre la conexión con `MonitorMysqli` (`config/monitor_bd.php`), que hereda de `mysqli` y solo
  toma el tiempo de `query()`, `prepare()` y `execute()`. Cuesta unos 0.002 ms por consulta.
- **Nunca usa la base.** Al terminar la petición agrega una línea JSON al archivo de la hora,
  `<carpeta pgmanage_sistema_*>/monitor/AAAAMMDDHH.jsonl` (la misma carpeta temporal de `ajustes.json`). Tope:
  10 MB por hora; al pasarlo se guardan las líneas sin huellas y al doble se deja de escribir esa hora.
- De cada consulta solo guarda su **huella**: el SQL con textos y números cambiados a `?`. No guarda valores, ni lo que
  escribe el usuario, ni resultados. Por petición guarda máximo 6 huellas: las 3 que más tardan, las lentas y las que
  se repiten 10 veces o más.
- **Resúmenes.** Una hora se da por cerrada 10 minutos después de terminar (una petición que empezó a las 16:59 escribe
  en el archivo de las 16 h al terminar). Cada hora cerrada se resume una sola vez (`r_AAAAMMDDHH.json`) y su archivo
  de líneas se borra, así que en disco solo quedan líneas de las últimas 2 horas. Lo hace la primera petición de cada
  hora (una sola, con candado; un archivo de 10 MB tarda unas décimas de segundo), que también borra lo que pasó de
  los días a conservar. La hora en curso se resume al consultarla y se guarda 20 s.
- **En vivo** no vuelve a leer el archivo de la hora: solo su final (el último minuto) y la última copia del resumen.
- **El panel** solo consulta al abrir la pestaña o con *Actualizar*. *Actualizar cada minuto* y *En vivo cada 15 s* son
  opcionales, solo corren con la pestaña a la vista y no renuevan la verificación del panel: si nadie lo usa se cierra a
  los 15 min y dejan de correr. Para el resumen, la base solo se usa para los nombres de usuarios y los límites de
  conexiones; *En vivo* hace dos consultas.
- Con *Medir conexiones y consultas* apagado, la conexión es un `mysqli` normal: no se mide ni se escribe nada.
- Cualquier falla del monitor se ignora: nunca interrumpe una vista ni una petición.

## Ajustes

En la misma pestaña, al final (se guardan en `configuracion_sistema`, con bitácora):

| Ajuste | Defecto |
|---|---|
| Medir conexiones y consultas | Activo |
| Consulta lenta a partir de (ms) | 500 |
| Días que se conservan los datos | 7 |

`sql/2026_12_16_monitor_bd.sql` agrega estos valores a la tabla; es opcional, sin él se usan los de arriba.

## Qué no se ve

- Consultas hechas con funciones de procedimiento (`mysqli_query($conexion, ...)`): no pasan por `MonitorMysqli`. La
  petición sí se cuenta (conexión y duración), pero no esas consultas. En `ajax/` ya se cambiaron a `$conn->query(...)`;
  quedan en los scripts `calculos_*.php`. Use siempre `$conexion->query()` o las funciones de `config/Conexion.php`.
- Peticiones que no usan la base: no abren conexión y no interesan aquí.
- *En vivo*: en hosting compartido MySQL solo deja ver las conexiones del propio usuario de la base, que son las que
  cuentan para `max_user_connections`. Una conexión "Abierta, sin consulta" es un script que sigue trabajando con ella.
  El módulo probable se deduce de las huellas del último resumen de la hora en curso.
- La línea se escribe al terminar la petición: una petición que todavía no termina aparece en *En vivo*, no en las
  gráficas.
- El pico de conexiones al mismo tiempo se calcula por hora: en el primer minuto de cada hora no suma las peticiones
  que empezaron en la hora anterior y siguen abiertas. Puede quedar un poco abajo en el minuto :00.
- Una petición que tarda más de 10 minutos y termina después de que su hora se resumió se descarta.

## Archivos

| Archivo | Qué hace |
|---|---|
| `config/monitor_bd.php` | Medición: `MonitorMysqli`, `MonitorStmt`, huellas y la línea de cada petición |
| `config/Conexion.php` | Abre la conexión con `MonitorMysqli` si el monitor está activo; anota las fallas de conexión |
| `modelos/MonitorBD.php` | Resúmenes por hora, periodos, limpieza y *En vivo* |
| `ajax/panel_admin.php` | Operaciones `monitor_resumen` y `monitor_vivo` |
| `panel_admin.php`, `scripts/panel_admin.js` | Pestaña, gráficas y tablas |
| `config/ajustes_sistema.php` | Ajustes `monitor_*` y `ajustes_copia()` (lectura sin base) |
| `config/politicas.php` | Anota el usuario de las peticiones que no tienen la sesión abierta al terminar |
