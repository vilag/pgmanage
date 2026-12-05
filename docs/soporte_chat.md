# Chat de soporte

Cualquier usuario puede escribir a soporte desde el botón flotante (audífonos, abajo a la derecha) de todas las vistas.
Los developers (categoría `developer`, como el usuario `developer`) responden desde **soporte.php**: opción
*Soporte (chat)* del menú lateral, junto a *Flujos del sistema*. Para ellos el botón flotante cambia a una bandeja con el número de conversaciones
sin leer.

## Instalación

1. Ejecutar `sql/2026_12_03_soporte_chat.sql` (crea `soporte_conversacion` y `soporte_mensaje`; no toca tablas existentes).
2. Nada más. Opcional: definir `SOPORTE_CARPETA_DATOS` en `config/global.php` para elegir dónde se guardan las señales
   (por defecto, una carpeta dentro de la carpeta temporal del sistema).

## Cómo funciona

- Una conversación por usuario. Al usuario, las respuestas le aparecen como "Soporte"; en la bandeja se ve qué developer
  respondió y desde qué vista escribió el usuario.
- Soporte puede marcar una conversación como resuelta; si el usuario vuelve a escribir, se reabre sola. También puede
  escribirle primero a cualquier usuario activo (botón **+**).
- **No gasta conexiones a la base al revisar si hay algo nuevo.** El navegador pregunta a `ajax/soporte_estado.php`
  cada 5 s con el chat abierto, cada 20 s con el chat cerrado y cada 60 s con la pestaña en segundo plano. Esa petición
  solo lee un archivo de señal (`config/soporte_senal.php`). La base se consulta al abrir el chat, al enviar y cuando
  la señal indica un mensaje nuevo.
- La base es la fuente de verdad. Si se borran los archivos de señal, solo se pierde el aviso de "sin leer" hasta el
  siguiente mensaje (o hasta que se abre el chat o la bandeja). Los archivos solo guardan números, nunca el texto.
- Límites: 2000 caracteres por mensaje, 15 mensajes por minuto por sesión. Los emojis se quitan, porque la conexión es
  `utf8` de 3 bytes. Para enviar se pide POST y el encabezado `X-Requested-With`, así que una página de otro sitio no
  puede mandar mensajes a nombre del usuario.
