<?php
//Decide qué menú mostrar: header.php (actual, por idusuario) o header_nuevo.php (ligado a la vista de accesos).
//El menú de TODOS los usuarios lo cambia solo un developer, desde el Panel de administración (contraseña + código de
//verificación, con bitácora). Quien se autorice de Dirección o Administrativo puede probar el otro menú solo para sí
//mismo (ver Accesos::menu_efectivo).
//Si algo falla con el menú nuevo, abrir cualquier página con ?menu=anterior regresa a ese usuario al menú anterior.
//
//El menú de cada usuario se guarda MENU_CACHE_SEGUNDOS en su sesión: mientras tanto las páginas no abren
//conexión a la base (antes del nuevo menú el header no la usaba, y el hosting limita las conexiones por hora).
//Un cambio de permisos hecho por otro usuario tarda como máximo ese tiempo en verse.
require_once __DIR__."/config/seguridad.php";
//Captura de flujos del módulo de developers (flujos.php): sin config/entorno_dev.php no hace nada
require_once __DIR__."/config/flujos_captura.php";
//Registro de errores (panel de administración, pestaña Errores): errores de PHP de la vista y ruta del usuario. Sin base.
require_once __DIR__."/config/errores_registro.php";
errores_iniciar();
//Modo mantenimiento y cierre por inactividad (panel de administración). Antes de mostrar nada.
//Lee los ajustes de una copia en archivo: no abre conexión a la base.
require_once __DIR__."/config/politicas.php";
politicas_aplicar();

if (!defined('MENU_CACHE_SEGUNDOS')) {
  define('MENU_CACHE_SEGUNDOS', 60);
}
if (!defined('MENU_CACHE_VERSION')) {
  //Subir este número si cambia lo que devuelve Accesos::contexto_menu: invalida los menús ya guardados
  define('MENU_CACHE_VERSION', 3);
}

//Modelo de accesos bajo demanda: incluirlo abre la conexión a la base (config/Conexion.php)
if (!function_exists('accesos_menu'))
{
  function accesos_menu()
  {
    //config/Conexion.php crea $conexion al incluirse; dentro de esta función quedaría local y las consultas
    //(que usan la global) fallarían. Declararla global antes de incluir hace que se cree como global.
    global $conexion;
    static $accesos=null;
    if ($accesos===null) {
      require_once __DIR__."/modelos/Accesos.php";
      $accesos=new Accesos();
    }
    return $accesos;
  }
}

$ctx_menu=null;
$menu_desde_cache=false;
$cache_menu=isset($_SESSION['ctx_menu']) ? $_SESSION['ctx_menu'] : null;
if (!isset($_GET['menu']) && is_array($cache_menu) && isset($cache_menu['version']) && $cache_menu['version']==MENU_CACHE_VERSION
    && $cache_menu['idusuario']==$_SESSION['idusuario'] && $cache_menu['hasta']>time()) {
  $ctx_menu=$cache_menu['ctx'];
  $menu_desde_cache=true;
} else {
  //Una sola consulta (ver Accesos::contexto_menu)
  $ctx_menu=accesos_menu()->contexto_menu($_SESSION['idusuario']);
}
$es_admin_menu=$ctx_menu['es_admin'];
$puede_cambiar_menu=$ctx_menu['puede_cambiar'];

//Salida de emergencia por dirección (?menu=anterior): regresa al menú anterior a quien la abre, solo a él.
//?menu=nuevo solo para quien puede probar el menú nuevo para sí mismo.
//El nivel administrador (administrador del sistema y developer) siempre ve el menú de todos y no tiene elección
//personal: para él no hace nada. El menú de todos se cambia solo en el Panel de administración; si el menú nuevo
//fallara y no se pudiera abrir el panel, ver docs/panel_admin.md (Problemas comunes).
if (isset($_GET['menu'])) {
  if (!$es_admin_menu && ($_GET['menu']=='anterior' || ($_GET['menu']=='nuevo' && $puede_cambiar_menu))) {
    accesos_menu()->cambiar_menu($_SESSION['idusuario'], $_GET['menu']=='nuevo' ? 1 : 0);
    $ctx_menu=accesos_menu()->contexto_menu($_SESSION['idusuario'], true);
  }
}

//Se guarda cada lectura nueva de la base, solo si fue correcta (si la base falló, la siguiente página reintenta)
if (!$menu_desde_cache && $ctx_menu['existe']) {
  $_SESSION['ctx_menu']=array('version'=>MENU_CACHE_VERSION, 'idusuario'=>$_SESSION['idusuario'], 'hasta'=>time()+MENU_CACHE_SEGUNDOS, 'ctx'=>$ctx_menu);
}

$claves_acceso=$ctx_menu['claves'];
$usar_menu_nuevo=$ctx_menu['usar_nuevo'];

if (!function_exists('tiene_acceso'))
{
  function tiene_acceso($clave)
  {
    global $claves_acceso;
    return in_array($clave, $claves_acceso);
  }
}

//Captura de pedidos del enlace "Nuevo": la nueva (pedido_captura.php) si un developer la activó para todos en el Panel
//de administración (pestaña Pedidos); los developers siempre la ven. Lee la copia en archivo de los ajustes.
$ajustes_menu=ajustes_sistema();
$url_pedido_nuevo=(!empty($ctx_menu['es_developer']) || !empty($ajustes_menu['pedido_nuevo_activo'])) ? 'pedido_captura.php' : 'sale_product.php';

if ($usar_menu_nuevo) {
  require 'header_nuevo.php';
} else {
  require 'header.php';
}

//Después del header (dentro de <body>) y antes de los scripts de la página
echo flujo_vista(!empty($ctx_menu['es_developer']));
//Errores del navegador y ruta del usuario (scripts/errores_cliente.js). Antes de los scripts de la página, para ver
//sus errores y sus peticiones.
echo errores_vista();

//Chat de soporte (botón flotante): los usuarios escriben a soporte; los developers ven la bandeja (soporte.php).
//No consulta la base al cargar: el script pregunta por mensajes nuevos a ajax/soporte_estado.php (sin base).
//Se activa o desactiva en el panel de administración; los developers siempre ven su bandeja.
$ajustes_chat=ajustes_sistema();
if (!empty($ctx_menu['es_developer']) || !empty($ajustes_chat['soporte_activo'])) {
  echo '<link rel="stylesheet" href="css/soporte_chat.css?v='.(int)@filemtime(__DIR__.'/css/soporte_chat.css').'">'
    .'<script src="scripts/soporte_chat.js?v='.(int)@filemtime(__DIR__.'/scripts/soporte_chat.js').'" data-soporte="'
    .(!empty($ctx_menu['es_developer']) ? 1 : 0).'" data-bienvenida="'
    .htmlspecialchars($ajustes_chat['soporte_bienvenida'], ENT_QUOTES, 'UTF-8').'"></script>';
}

//Aviso de la nueva captura de pedidos: solo cuando un developer la activó para todos. Al dar clic en Pedidos > Nuevo
//el usuario elige entre la nueva y la anterior, y la elección queda para el resumen del panel (scripts/pedido_eleccion.js,
//ajax/pedido_eleccion.php). No consulta la base al cargar.
//También pregunta al abrir sale_product.php para capturar y con los permisos de esa vista, que son los de
//pedido_captura.php: así se ofrece aunque se llegue por un marcador o escribiendo la dirección. Con ?pedido=N (N > 0,
//la misma regla que scripts/diseno.js) la vista es la consulta de un pedido y no pregunta.
if (!empty($ajustes_menu['pedido_nuevo_activo'])) {
  if (empty($_SESSION['pedido_eleccion_csrf'])) {
    $_SESSION['pedido_eleccion_csrf']=bin2hex(random_bytes(32));
  }
  $eleccion_al_abrir=basename($_SERVER['SCRIPT_NAME'])=='sale_product.php'
    && !(isset($_GET['pedido']) && is_scalar($_GET['pedido']) && (int)$_GET['pedido']>0)
    && (!empty($_SESSION['administrador']) || !empty($_SESSION['agente_ventas1']) || !empty($_SESSION['Administrativo']) || !empty($_SESSION['consulta1']));
  echo '<link rel="stylesheet" href="css/pedido_eleccion.css?v='.(int)@filemtime(__DIR__.'/css/pedido_eleccion.css').'">'
    .'<script src="scripts/pedido_eleccion.js?v='.(int)@filemtime(__DIR__.'/scripts/pedido_eleccion.js').'" data-csrf="'
    .htmlspecialchars($_SESSION['pedido_eleccion_csrf'], ENT_QUOTES, 'UTF-8').'" data-usuario="'.(int)$_SESSION['idusuario'].'"'
    .($eleccion_al_abrir ? ' data-al-abrir="1"' : '').'></script>';
}
?>

<?php
//Barra inferior derecha. Para el nivel administrador ya no cambia el menú de todos (eso está solo en el Panel de
//administración, pestaña Menú, para developers): solo lleva sus enlaces. El menú anterior (header.php) no tiene
//la consulta de usuarios, por eso se agrega aquí; los developers (siempre en el menú nuevo) tienen sus herramientas.
//Accesos ya es solo de developers (Accesos::VISTA_ACCESOS).
$enlaces_admin=array();
if ($es_admin_menu) {
  if (!$usar_menu_nuevo) {
    $enlaces_admin[]='<a href="usuarios_claves.php"><i class="fa fa-users"></i> Usuarios</a>';
  }
  if (!empty($ctx_menu['es_developer'])) {
    $enlaces_admin[]='<a href="flujos.php"><i class="fa fa-sitemap"></i> Flujos</a>';
    $enlaces_admin[]='<a href="soporte.php"><i class="fa fa-inbox"></i> Soporte</a>';
    $enlaces_admin[]='<a href="panel_admin.php"><i class="fa fa-shield"></i> Panel</a>';
  }
}
$mostrar_barra_menu=$es_admin_menu ? count($enlaces_admin)>0
  : ($puede_cambiar_menu || (!$usar_menu_nuevo && tiene_acceso('admin_accesos')));
?>
<?php if ($mostrar_barra_menu) { ?>
<div id="switch_menu" style="position: fixed; bottom: 15px; right: 15px; z-index: 9998; background-color: #fff; box-shadow: 0px 0px 20px rgb(0,0,0,0.3); border-radius: 20px; padding: 6px 14px; font-size: 12px;">
  <?php if ($es_admin_menu) { ?>
    <?php echo implode(' &nbsp;|&nbsp; ', $enlaces_admin); ?>
  <?php } elseif ($usar_menu_nuevo) { ?>
    <i class="fa fa-flask"></i> Menú nuevo
    <?php if ($puede_cambiar_menu) { ?>
      &nbsp;|&nbsp; <a href="#" onclick="cambiar_menu(0); return false;">Volver al menú anterior (solo para mí)</a>
    <?php } ?>
  <?php } else { ?>
    <?php if ($puede_cambiar_menu) { ?>
      <a href="#" onclick="cambiar_menu(1); return false;"><i class="fa fa-flask"></i> Probar menú nuevo (solo para mí)</a>
    <?php } ?>
    <?php if ($puede_cambiar_menu && tiene_acceso('admin_accesos')) { ?>
      &nbsp;|&nbsp;
    <?php } ?>
    <?php if (tiene_acceso('admin_accesos')) { ?>
      <a href="accesos.php"><i class="fa fa-key"></i> Accesos</a>
    <?php } ?>
  <?php } ?>
</div>

<script type="text/javascript">
  //Elección personal de menú (solo para quien la hace). El menú de todos se cambia en el Panel de administración.
  function cambiar_menu(menu_nuevo) {
    $.post("ajax/accesos.php?op=cambiar_menu", { menu_nuevo: menu_nuevo }, function (data, status) {
      data = JSON.parse(data);

      if (data.ok) {
        //Quitamos ?menu= y el #ancla de la URL; con solo el ancla distinta el navegador no recarga
        var actual = location.href.split("#")[0];
        var url = actual.replace(/([?&])menu=(anterior|nuevo)&?/, "$1").replace(/[?&]$/, "");

        if (url == actual) {
          location.reload();
        } else {
          location.href = url;
        }
      } else {
        alert(data.message ? data.message : "No se pudo cambiar el menú. Verifique que se hayan ejecutado los scripts de la carpeta sql/");
      }
    });
  }
</script>
<?php } ?>
