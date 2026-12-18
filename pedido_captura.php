<?php
//Captura nueva de pedidos: asistente por pasos (tipo, cliente, productos, documentos, facturación, entrega, detalle y
//pago, revisar). No sustituye a sale_product.php: el enlace "Nuevo" del menú abre esta vista solo si un developer la
//activa en el Panel de administración (pestaña Pedidos); los developers la ven siempre. Ver docs/pedido_captura.md.
//Lógica: modelos/PedidoCaptura.php, ajax/pedido_captura.php y scripts/pedido_captura.js.
//Activamos el almacenamiento en el buffer
ob_start();
session_start();

if (!isset($_SESSION["nombre"]))
{
  header("Location: login.php");
}
else
{
//Mismos permisos que sale_product.php (y que PedidoCaptura::puede_capturar). Se revisan aquí sin incluir el modelo: incluirlo
//abriría una conexión a la base en cada visita (el hosting limita las conexiones por hora).
$pc_permitido=false;
foreach (array('administrador', 'agente_ventas1', 'Administrativo', 'consulta1') as $pc_permiso) {
  if (isset($_SESSION[$pc_permiso]) && $_SESSION[$pc_permiso]==1) {
    $pc_permitido=true;
  }
}

//Token CSRF de la página: ajax/pedido_captura.php lo exige en cada petición
if (empty($_SESSION['pedido_captura_csrf'])) {
  $_SESSION['pedido_captura_csrf']=bin2hex(random_bytes(32));
}

require 'header_selector.php';
$pc_developer=!empty($ctx_menu['es_developer']);
$pc_activa=!empty($ajustes_menu['pedido_nuevo_activo']);

//Mientras no esté activa para todos, solo los developers la usan; los demás siguen en la captura anterior
if (!$pc_activa && !$pc_developer) {
  ob_end_clean();
  header('Location: sale_product.php');
  exit();
}

if ($pc_permitido)
{
?>
        <style type="text/css">
          #pc { --pc-azul: #2A3F54; --pc-verde: #1ABB9C; --pc-verde-osc: #169F85; --pc-texto: #34495E; --pc-suave: #73879C;
            --pc-borde: #E3E7EC; --pc-fondo: #F5F7FA; --pc-rojo: #D9534F; --pc-ambar: #E9A23B; --pc-radio: 10px;
            color: var(--pc-texto); font-size: 13px; padding: 6px 4px 60px; clear: both; }
          #pc *, #pc *::before, #pc *::after { box-sizing: border-box; }
          #pc [hidden] { display: none !important; }
          #pc h1, #pc h2, #pc h3 { color: var(--pc-azul); font-weight: 600; margin: 0; }
          #pc .pc-top { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; margin: 4px 0 14px; }
          #pc .pc-top h1 { font-size: 22px; }
          #pc .pc-sub { color: var(--pc-suave); margin: 3px 0 0; }
          #pc .pc-top-acc { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; }
          #pc .pc-borrador { color: var(--pc-suave); font-size: 12px; }
          #pc .pc-borrador .fa { color: var(--pc-verde); }
          #pc a.pc-link { color: var(--pc-suave); text-decoration: underline; font-size: 12px; }
          #pc a.pc-link:hover { color: var(--pc-azul); }

          #pc .pc-banda { border-radius: var(--pc-radio); padding: 11px 14px; margin-bottom: 12px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
          #pc .pc-banda.info { background: #EEF4FA; border: 1px solid #D3E2F0; }
          #pc .pc-banda.aviso { background: #FFF8EC; border: 1px solid #F3DDB4; }
          #pc .pc-banda .pc-banda-txt { flex: 1 1 180px; min-width: 0; }

          /* Pasos */
          #pc .pc-pasos { position: relative; scrollbar-width: thin; display: flex; gap: 4px; background: #fff; border: 1px solid var(--pc-borde); border-radius: var(--pc-radio); padding: 6px; margin-bottom: 16px; overflow-x: auto; }
          #pc .pc-pasos button { flex: 1 0 auto; display: flex; align-items: center; gap: 8px; border: 0; background: transparent; padding: 8px 12px; border-radius: 8px; color: var(--pc-suave); font-size: 13px; white-space: nowrap; cursor: pointer; }
          #pc .pc-pasos button:hover:not(:disabled) { background: var(--pc-fondo); }
          #pc .pc-pasos button:disabled { cursor: default; opacity: .55; }
          #pc .pc-pasos .num { width: 24px; height: 24px; border-radius: 50%; border: 2px solid #CBD3DB; display: inline-flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 700; flex: 0 0 24px; }
          #pc .pc-pasos .hecho .num { background: var(--pc-verde); border-color: var(--pc-verde); color: #fff; }
          #pc .pc-pasos .error .num { border-color: var(--pc-rojo); color: var(--pc-rojo); }
          #pc .pc-pasos .actual { background: var(--pc-azul) !important; color: #fff; }
          #pc .pc-pasos .actual .num { border-color: #fff; color: #fff; background: transparent; }
          #pc .pc-pasos.compacto button:not(.actual) { flex: 0 0 auto; font-size: 0; gap: 0; padding: 8px; }
          #pc .pc-pasos.mini { justify-content: space-between; gap: 2px; }
          #pc .pc-pasos.mini button:not(.actual), #pc .pc-pasos.mini button.actual { flex: 0 0 auto; font-size: 0; gap: 0; padding: 4px 2px; }

          #pc .pc-cuerpo { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 18px; align-items: start; }
          @media (max-width: 1100px) { #pc .pc-cuerpo { grid-template-columns: minmax(0, 1fr); } }
          #pc .pc-tarjeta { background: #fff; border: 1px solid var(--pc-borde); border-radius: var(--pc-radio); padding: 22px 24px; box-shadow: 0 1px 2px rgba(42,63,84,.04); }
          #pc .pc-paso h2 { font-size: 18px; }
          #pc .pc-ayuda { color: var(--pc-suave); margin: 4px 0 18px; }
          #pc .pc-subtitulo { font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: var(--pc-suave); font-weight: 700; margin: 22px 0 10px; }

          /* Botones */
          #pc .pc-btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; border-radius: 8px; border: 1px solid transparent; padding: 8px 16px; font-size: 13px; font-weight: 600; cursor: pointer; line-height: 1.3; text-decoration: none; transition: background .15s, border-color .15s, color .15s; }
          #pc .pc-btn:disabled { opacity: .5; cursor: not-allowed; }
          #pc .pc-btn-pri { background: var(--pc-verde); color: #fff; }
          #pc .pc-btn-pri:hover:not(:disabled) { background: var(--pc-verde-osc); }
          #pc .pc-btn-osc { background: var(--pc-azul); color: #fff; }
          #pc .pc-btn-osc:hover:not(:disabled) { background: #1f3042; }
          #pc .pc-btn-sec { background: #fff; color: var(--pc-azul); border-color: #CBD3DB; }
          #pc .pc-btn-sec:hover:not(:disabled) { border-color: var(--pc-azul); }
          #pc .pc-btn-txt { background: transparent; color: var(--pc-suave); padding: 6px 8px; }
          #pc .pc-btn-txt:hover { color: var(--pc-azul); }
          #pc .pc-btn-txt.peligro:hover { color: var(--pc-rojo); }
          #pc .pc-btn-lg { padding: 12px 22px; font-size: 15px; }
          #pc .pc-nav { display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-top: 26px; padding-top: 18px; border-top: 1px solid var(--pc-borde); }

          /* Tipo */
          /* Tipos y documentos son pocas tarjetas (3 o 4): todas en una fila si caben, si no 2 columnas, y 1 en celular.
             Se mide el ancho real del paso (container query), no el de la pantalla, porque cambia con el menú lateral. */
          #pc #pc_contenido { container-type: inline-size; }
          #pc .pc-tipos { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
          @container (min-width: 440px) { #pc .pc-tipos { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
          @container (min-width: 720px) { #pc .pc-tipos { grid-template-columns: none; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); } }
          /* Es un <button>: flex en columna para que el contenido vaya arriba (un botón lo centra en vertical y, al
             igualar alturas en la fila, la tarjeta con menos texto quedaba desfasada) */
          #pc .pc-opcion { display: flex; flex-direction: column; align-items: flex-start; justify-content: flex-start; text-align: left; background: #fff; border: 2px solid var(--pc-borde); border-radius: var(--pc-radio); padding: 16px; cursor: pointer; transition: border-color .15s, box-shadow .15s; width: 100%; color: var(--pc-texto); }
          #pc .pc-opcion > * { max-width: 100%; }
          #pc .pc-opcion:hover { border-color: #AFC0CF; }
          #pc .pc-opcion.elegida { border-color: var(--pc-verde); box-shadow: 0 0 0 3px rgba(26,187,156,.15); }
          #pc .pc-opcion .ico { width: 40px; height: 40px; border-radius: 10px; background: var(--pc-fondo); color: var(--pc-azul); display: flex; align-items: center; justify-content: center; font-size: 18px; line-height: 1; margin-bottom: 10px; }
          #pc .pc-opcion.elegida .ico { background: var(--pc-verde); color: #fff; }
          #pc .pc-opcion b { display: block; font-size: 15px; color: var(--pc-azul); margin-bottom: 3px; }
          #pc .pc-opcion small { color: var(--pc-suave); font-size: 12px; line-height: 1.45; display: block; }
          #pc .pc-chip { display: inline-block; font-size: 11px; font-weight: 600; border-radius: 20px; padding: 2px 9px; background: var(--pc-fondo); color: var(--pc-suave); margin: 6px 4px 0 0; }
          #pc .pc-chip.verde { background: #E3F7F2; color: #12866F; }
          #pc .pc-chip.ambar { background: #FDF1DC; color: #A0670E; }
          #pc .pc-chip.rojo { background: #FBE7E6; color: #B03A36; }
          #pc .pc-chip.azul { background: #E7EEF5; color: var(--pc-azul); }

          /* Buscador y listas */
          #pc .pc-buscador { position: relative; }
          #pc .pc-buscador .fa-search { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: var(--pc-suave); }
          #pc .pc-buscador input { width: 100%; height: 44px; border: 1px solid #CBD3DB; border-radius: 8px; padding: 0 40px; font-size: 14px; color: var(--pc-texto); }
          #pc .pc-buscador input:focus { outline: 0; border-color: var(--pc-verde); box-shadow: 0 0 0 3px rgba(26,187,156,.15); }
          #pc .pc-buscador .pc-cargando { position: absolute; right: 14px; top: 50%; transform: translateY(-50%); color: var(--pc-suave); }
          #pc .pc-lista { border: 1px solid var(--pc-borde); border-radius: 8px; overflow: hidden; margin-top: 10px; }
          #pc .pc-fila { display: flex; align-items: center; gap: 12px; padding: 10px 14px; border-bottom: 1px solid var(--pc-borde); background: #fff; width: 100%; text-align: left; border-left: 0; border-right: 0; border-top: 0; color: var(--pc-texto); }
          #pc .pc-fila:last-child { border-bottom: 0; }
          #pc button.pc-fila { cursor: pointer; }
          #pc button.pc-fila:hover, #pc .pc-fila.activa { background: #F2FBF9; }
          #pc .pc-fila .principal { flex: 1 1 auto; min-width: 0; }
          #pc .pc-fila .nombre { font-weight: 600; color: var(--pc-azul); display: block; overflow: hidden; text-overflow: ellipsis; }
          #pc .pc-fila .meta { color: var(--pc-suave); font-size: 12px; }
          #pc .pc-vacio { padding: 26px 14px; text-align: center; color: var(--pc-suave); }
          #pc .pc-vacio .fa { font-size: 26px; display: block; margin-bottom: 8px; color: #B8C3CE; }
          #pc .pc-mas { padding: 8px 14px; background: var(--pc-fondo); color: var(--pc-suave); font-size: 12px; }

          #pc .pc-elegido { display: flex; gap: 14px; align-items: center; border: 1px solid #BFE9DF; background: #F2FBF9; border-radius: var(--pc-radio); padding: 14px 16px; }
          #pc .pc-avatar { width: 44px; height: 44px; border-radius: 50%; background: var(--pc-azul); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 700; font-size: 16px; flex: 0 0 44px; }

          /* Formularios */
          #pc .pc-form { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 12px 14px; }
          #pc .pc-campo { grid-column: span 12; }
          #pc .pc-campo label { display: block; font-weight: 600; font-size: 12px; color: var(--pc-texto); margin-bottom: 4px; }
          #pc .pc-campo label .req { color: var(--pc-rojo); }
          #pc .pc-campo input, #pc .pc-campo select, #pc .pc-campo textarea, #pc .pc-control { width: 100%; height: 38px; border: 1px solid #CBD3DB; border-radius: 7px; padding: 0 11px; font-size: 13px; color: var(--pc-texto); background: #fff; }
          #pc .pc-campo textarea, #pc textarea.pc-control { height: auto; min-height: 76px; padding: 9px 11px; resize: vertical; }
          #pc .pc-campo input:focus, #pc .pc-campo select:focus, #pc .pc-campo textarea:focus, #pc .pc-control:focus { outline: 0; border-color: var(--pc-verde); box-shadow: 0 0 0 3px rgba(26,187,156,.15); }
          #pc .pc-invalido { border-color: var(--pc-rojo) !important; box-shadow: 0 0 0 3px rgba(217,83,79,.12) !important; }
          #pc .pc-campo .pc-nota { font-size: 11px; color: var(--pc-suave); margin-top: 3px; }
          @media (min-width: 768px) {
            #pc .s2 { grid-column: span 2; } #pc .s3 { grid-column: span 3; } #pc .s4 { grid-column: span 4; } #pc .s5 { grid-column: span 5; }
            #pc .s6 { grid-column: span 6; } #pc .s7 { grid-column: span 7; } #pc .s8 { grid-column: span 8; } #pc .s9 { grid-column: span 9; }
          }
          #pc .pc-segmentos { display: inline-flex; flex-wrap: wrap; border: 1px solid #CBD3DB; border-radius: 8px; overflow: hidden; }
          #pc .pc-segmentos button { border: 0; border-right: 1px solid #CBD3DB; background: #fff; padding: 9px 16px; font-size: 13px; color: var(--pc-texto); cursor: pointer; }
          #pc .pc-segmentos button:last-child { border-right: 0; }
          #pc .pc-segmentos button:hover { background: var(--pc-fondo); }
          #pc .pc-segmentos button.elegido { background: var(--pc-azul); color: #fff; }
          #pc .pc-segmentos.pc-invalido { border-color: var(--pc-rojo); }

          #pc .pc-errores { border: 1px solid #F1C4C2; background: #FDF3F2; color: #9E2F2B; border-radius: 8px; padding: 10px 14px; margin-bottom: 16px; }
          #pc .pc-errores ul { margin: 4px 0 0; padding-left: 18px; }
          #pc .pc-info { border-left: 3px solid #8FB3D6; background: #F3F7FB; padding: 9px 12px; border-radius: 0 8px 8px 0; color: #47617A; font-size: 12px; margin-top: 14px; }

          /* Tarjetas de direcciones */
          #pc .pc-dirs { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(230px, 100%), 1fr)); gap: 10px; }
          #pc .pc-dir { text-align: left; border: 2px solid var(--pc-borde); background: #fff; border-radius: var(--pc-radio); padding: 12px 14px; cursor: pointer; color: var(--pc-texto); font-size: 12px; line-height: 1.5; width: 100%; }
          #pc .pc-dir:hover { border-color: #AFC0CF; }
          #pc .pc-dir.elegida { border-color: var(--pc-verde); box-shadow: 0 0 0 3px rgba(26,187,156,.15); }
          #pc .pc-dir b { color: var(--pc-azul); font-size: 13px; display: block; }
          #pc .pc-dir.nueva { border-style: dashed; color: var(--pc-suave); display: flex; align-items: center; justify-content: center; gap: 8px; min-height: 84px; font-weight: 600; }

          /* Productos */
          #pc .pc-filtros { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; margin-top: 10px; }
          #pc .pc-filtros select { height: 34px; border: 1px solid #CBD3DB; border-radius: 7px; padding: 0 8px; font-size: 12px; background: #fff; color: var(--pc-texto); width: 100%; }
          #pc .pc-filtros select.activo { border-color: var(--pc-verde); background: #F2FBF9; }
          #pc .pc-chip-filtro { height: 34px; border: 1px solid var(--pc-verde); border-radius: 7px; padding: 0 10px; font-size: 12px; font-weight: 600; background: #F2FBF9; color: var(--pc-texto); cursor: pointer; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; min-width: 0; }
          #pc .pc-chip-filtro:hover { background: #E3F6F1; }
          #pc .pc-resultados { max-height: 320px; overflow-y: auto; }

          /* Familias y buscador: las familias en una fila que se desplaza; a la izquierda en lista cuando hay espacio */
          #pc .pc-prod { container-type: inline-size; }
          #pc .pc-prod-grid { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
          #pc .pc-familias { min-width: 0; }
          #pc .pc-familias-tit { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: var(--pc-suave); font-weight: 700; margin-bottom: 6px; }
          #pc .pc-familias-lista { position: relative; display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: thin; }
          #pc .pc-familia { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; border: 1px solid #CBD3DB; background: #fff; border-radius: 16px; padding: 5px 12px; font-size: 12px; color: var(--pc-texto); cursor: pointer; white-space: nowrap; text-align: left; }
          #pc .pc-familia:hover { border-color: var(--pc-azul); }
          #pc .pc-familia .n { font-size: 11px; color: var(--pc-suave); font-variant-numeric: tabular-nums; }
          #pc .pc-familia.vacia { color: #A3B1BE; }
          #pc .pc-familia.activa { background: var(--pc-azul); border-color: var(--pc-azul); color: #fff; font-weight: 600; }
          #pc .pc-familia.activa .n { color: #C9D5E0; }
          @container (min-width: 720px) {
            #pc .pc-prod-grid { grid-template-columns: 210px minmax(0, 1fr); gap: 18px; align-items: start; }
            #pc .pc-familias { border: 1px solid var(--pc-borde); border-radius: var(--pc-radio); padding: 10px 8px; background: #fff; }
            #pc .pc-familias-tit { padding: 0 6px; }
            #pc .pc-familias-lista { flex-direction: column; gap: 1px; overflow-x: visible; overflow-y: auto; max-height: calc(100vh - 300px); padding-bottom: 0; }
            #pc .pc-familia { width: 100%; justify-content: space-between; border: 0; border-radius: 7px; padding: 8px 10px; font-size: 13px; white-space: normal; }
            #pc .pc-familia:hover:not(.activa) { background: var(--pc-fondo); }
            #pc .pc-resultados { max-height: calc(100vh - 400px); min-height: 260px; }
          }

          /* Copiar productos de un pedido anterior */
          #pc .pc-hist { border: 1px solid var(--pc-borde); border-radius: var(--pc-radio); margin-bottom: 14px; background: #fff; }
          #pc .pc-hist-cab { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; width: 100%; border: 0; background: var(--pc-fondo); padding: 10px 14px; text-align: left; cursor: pointer; border-radius: var(--pc-radio); color: var(--pc-azul); }
          #pc .pc-hist-cab[aria-expanded="true"] { border-radius: var(--pc-radio) var(--pc-radio) 0 0; border-bottom: 1px solid var(--pc-borde); }
          #pc .pc-hist-tit { font-weight: 700; font-size: 13px; }
          #pc .pc-hist-cab small { color: var(--pc-suave); flex: 1 1 auto; font-size: 12px; }
          #pc .pc-hist-cuerpo { padding: 10px 12px; max-height: 380px; overflow-y: auto; }
          #pc .pc-hist-ped { border: 1px solid var(--pc-borde); border-radius: 8px; margin-bottom: 8px; }
          #pc .pc-hist-ped.abierto { border-color: #C6D5E4; }
          #pc .pc-hist-fila { display: flex; align-items: center; gap: 10px; padding: 8px 10px; }
          #pc .pc-hist-ver { flex: 1 1 auto; min-width: 0; display: flex; gap: 8px; align-items: flex-start; border: 0; background: none; text-align: left; cursor: pointer; padding: 0; color: var(--pc-texto); }
          #pc .pc-hist-ver .fa { width: 10px; margin-top: 3px; color: var(--pc-suave); }
          #pc .pc-hist-ver .principal { min-width: 0; }
          #pc .pc-hist-ver b { color: var(--pc-azul); display: block; }
          #pc .pc-hist-ver .meta { color: var(--pc-suave); font-size: 12px; display: block; }
          #pc .pc-hist-fila .pc-btn { flex: 0 0 auto; padding: 6px 12px; }
          #pc .pc-hist-lineas { list-style: none; margin: 0; padding: 0 10px 6px 28px; }
          #pc .pc-hist-lineas li { display: flex; gap: 10px; align-items: center; padding: 6px 0; border-top: 1px dashed var(--pc-borde); font-size: 12px; }
          #pc .pc-hist-lineas .cant { min-width: 34px; text-align: right; font-weight: 700; color: var(--pc-azul); }
          #pc .pc-hist-lineas .principal { flex: 1 1 auto; min-width: 0; }
          #pc .pc-hist-lineas .nombre { display: block; overflow-wrap: anywhere; color: var(--pc-texto); }
          #pc .pc-hist-lineas .meta { color: var(--pc-suave); overflow-wrap: anywhere; }
          #pc .pc-hist-lineas .pc-chip { margin: 0; white-space: nowrap; }
          #pc .pc-hist-lineas li.inactivo .nombre { color: var(--pc-suave); }
          #pc .pc-hist .pc-vacio { padding: 16px 10px; }
          #pc .pc-ultimo { display: flex; align-items: center; gap: 10px; height: 56px; margin-top: 8px; padding: 0 12px; border-radius: 8px; border: 1px dashed #D5DCE3; color: var(--pc-suave); font-size: 12px; line-height: 1.35; overflow: hidden; }
          #pc .pc-ultimo.lleno { border: 1px solid #BFE9DF; background: #F2FBF9; color: var(--pc-texto); }
          #pc .pc-ultimo-ico { width: 28px; height: 28px; border-radius: 50%; background: var(--pc-verde); color: #fff; display: inline-flex; align-items: center; justify-content: center; flex: 0 0 28px; }
          #pc .pc-ultimo-ico.ya { background: #5B7FA3; }
          #pc .pc-ultimo-txt { flex: 1 1 auto; min-width: 0; }
          #pc .pc-ultimo-txt small { display: block; color: #12866F; font-weight: 600; font-size: 11px; }
          #pc .pc-ultimo-ico.ya + .pc-ultimo-txt small { color: #47617A; }
          #pc .pc-ultimo-txt b { display: block; color: var(--pc-azul); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 13px; }
          #pc .pc-ultimo-ver { white-space: nowrap; }
          #pc .pc-ultimo-var { background: none; border: 0; padding: 0; font: inherit; color: #2A6FB0; text-decoration: underline; cursor: pointer; }
          #pc .pc-ultimo-var:hover { color: var(--pc-azul); }
          /* Datos que se llenaron solos (último pedido del cliente o lo que el usuario pone casi siempre) */
          #pc .pc-info-auto { margin: 0 0 14px; border-left-color: #B98BD6; background: #F8F3FC; color: #5B4470; }
          #pc .pc-info-auto b { color: #4A3360; }
          #pc .pc-auto-nota { margin-top: 6px; font-size: 12px; color: #6E5A80; }
          #pc .pc-carrito { border: 1px solid #A9DCCF; border-radius: 10px; overflow: hidden; background: #fff; box-shadow: 0 4px 14px rgba(42,63,84,.08); }
          #pc .pc-carrito-cab { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 4px 12px; padding: 11px 14px; background: var(--pc-azul); color: #fff; }
          #pc .pc-carrito-tit { font-weight: 700; font-size: 14px; display: flex; align-items: center; gap: 8px; }
          #pc .pc-carrito-num { background: var(--pc-verde); color: #fff; border-radius: 12px; font-size: 12px; padding: 1px 9px; min-width: 24px; text-align: center; }
          #pc .pc-carrito-tot { font-size: 12px; color: #C9D5E0; }
          #pc .pc-carrito-tot b { color: #fff; font-size: 14px; }
          #pc .pc-carrito-cuerpo { background: var(--pc-fondo); }
          #pc .pc-carrito .pc-vacio { padding: 34px 14px; background: #fff; }
          #pc .pc-carrito-pie { padding: 0 12px 12px; border-top: 1px solid var(--pc-borde); }

          /* Líneas del pedido en cajas */
          #pc .pc-lineas { display: flex; flex-direction: column; gap: 10px; padding: 10px; }
          #pc .pc-linea { background: #fff; border: 1px solid var(--pc-borde); border-radius: 8px; padding: 12px 14px; box-shadow: 0 1px 2px rgba(42,63,84,.05); }
          #pc .pc-linea.inactivo { border-color: #F1C4C2; }
          #pc .pc-linea.nuevo { animation: pcResaltaCaja 1.4s ease-out; }
          @keyframes pcResaltaCaja { from { background: #DDF6EF; border-color: var(--pc-verde); } to { background: #fff; border-color: var(--pc-borde); } }
          #pc .pc-linea-cab { display: flex; align-items: flex-start; gap: 8px; }
          #pc .pc-linea-nombre { flex: 1 1 auto; min-width: 0; font-weight: 600; color: var(--pc-azul); font-size: 13px; line-height: 1.35; overflow-wrap: anywhere; }
          #pc .pc-linea-cab .peligro { flex: 0 0 auto; margin: -4px -6px 0 0; }
          #pc .pc-linea-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; margin-top: 3px; font-size: 12px; color: var(--pc-suave); }
          #pc .pc-linea-meta .pc-chip { margin: 0; }
          #pc .pc-linea-ctl { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 8px 16px; margin-top: 10px; }
          #pc .pc-linea-dato > span { display: block; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--pc-suave); margin-bottom: 3px; }
          #pc .pc-linea-dato.der { text-align: right; }
          #pc .pc-linea-importe { display: block; font-size: 15px; color: var(--pc-azul); line-height: 32px; white-space: nowrap; }
          #pc .pc-linea-acc { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 10px; padding-top: 10px; border-top: 1px dashed var(--pc-borde); }
          #pc .pc-linea-acc button { display: inline-flex; align-items: center; gap: 5px; border: 1px solid var(--pc-borde); background: #fff; color: var(--pc-suave); font-size: 11px; font-weight: 600; padding: 4px 10px; border-radius: 14px; cursor: pointer; }
          #pc .pc-linea-acc button:hover { color: var(--pc-azul); border-color: #AFC0CF; }
          #pc .pc-linea-acc button.activo { background: #E7EEF5; border-color: #C6D5E4; color: var(--pc-azul); }
          #pc .pc-linea-extra { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr)); gap: 10px; margin-top: 10px; }
          #pc .pc-linea-campo label { display: block; font-size: 11px; font-weight: 600; color: var(--pc-texto); margin-bottom: 4px; }
          #pc .pc-linea-campo label small { font-weight: 400; color: var(--pc-suave); }
          #pc .pc-linea-campo textarea { min-height: 64px; font-size: 12px; line-height: 1.4; }

          /* Ventana «Productos del pedido» */
          body.pc-modal-abierto { overflow: hidden; }
          /* Con la ventana abierta los avisos (Deshacer) van abajo, para no tapar el botón de cerrar */
          body.pc-modal-abierto #pc-avisos { top: auto; bottom: 76px; }
          #pc .pc-modal { position: fixed; inset: 0; z-index: 10030; background: rgba(42,63,84,.55); display: flex; align-items: flex-start; justify-content: center; padding: 40px 12px; }
          #pc .pc-modal-caja:focus { outline: 0; }
          #pc .pc-modal-caja { width: min(780px, 100%); max-height: calc(100vh - 80px); background: #fff; border-radius: 12px; box-shadow: 0 18px 50px rgba(0,0,0,.25); display: flex; flex-direction: column; overflow: hidden; }
          #pc .pc-modal .pc-carrito { border: 0; border-radius: 0; box-shadow: none; display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }
          #pc .pc-modal .pc-carrito-cab, #pc .pc-modal .pc-carrito-pie { flex: 0 0 auto; }
          #pc .pc-modal .pc-carrito-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; }
          #pc .pc-modal .pc-carrito-tit { color: #fff; font-size: 15px; }
          #pc .pc-modal-cerrar { order: 3; width: 34px; height: 34px; border: 0; border-radius: 8px; background: transparent; color: #fff; font-size: 18px; cursor: pointer; }
          #pc .pc-modal-cerrar:hover { background: rgba(255,255,255,.12); }
          #pc .pc-modal .pc-carrito-tot { margin-left: auto; }
          #pc .pc-modal-pie { flex: 0 0 auto; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 10px; padding: 12px 14px; border-top: 1px solid var(--pc-borde); background: #fff; }
          @media (max-width: 640px) {
            #pc .pc-modal { padding: 0; }
            #pc .pc-modal-caja { max-height: none; height: 100%; border-radius: 0; }
            #pc .pc-modal-pie .pc-btn { flex: 1 1 auto; }
          }
          #pc .pc-codigo { font-family: Consolas, Menlo, monospace; font-size: 12px; color: var(--pc-suave); }
          #pc .pc-precio { font-weight: 600; white-space: nowrap; }
          #pc .pc-mas-btn { width: 34px; height: 34px; border-radius: 8px; border: 1px solid #CBD3DB; background: #fff; color: var(--pc-verde-osc); font-size: 14px; flex: 0 0 34px; display: inline-flex; align-items: center; justify-content: center; }
          #pc .pc-fila:hover .pc-mas-btn { background: var(--pc-verde); border-color: var(--pc-verde); color: #fff; }
          #pc .pc-tabla { width: 100%; border-collapse: separate; border-spacing: 0; border: 1px solid var(--pc-borde); border-radius: 8px; overflow: hidden; }
          #pc .pc-tabla th { background: var(--pc-fondo); font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: var(--pc-suave); padding: 9px 12px; text-align: left; font-weight: 700; border-bottom: 1px solid var(--pc-borde); }
          #pc .pc-tabla td { padding: 10px 12px; border-bottom: 1px solid var(--pc-borde); vertical-align: top; }
          #pc .pc-tabla tr:last-child td { border-bottom: 0; }
          #pc .pc-tabla .num { text-align: right; white-space: nowrap; }
          #pc .pc-cantidad { display: inline-flex; border: 1px solid #CBD3DB; border-radius: 7px; overflow: hidden; }
          #pc .pc-cantidad button { width: 28px; border: 0; background: var(--pc-fondo); color: var(--pc-azul); cursor: pointer; font-size: 14px; }
          #pc .pc-cantidad input { width: 64px; height: 32px; border: 0; text-align: center; font-weight: 600; font-size: 13px; -moz-appearance: textfield; }
          #pc .pc-cantidad input::-webkit-outer-spin-button, #pc .pc-cantidad input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
          #pc .pc-cantidad.pc-invalido { border-color: var(--pc-rojo); }
          @media (max-width: 640px) {
            #pc .pc-tarjeta { padding: 16px; }
            #pc .pc-fila { flex-wrap: wrap; }
            #pc .pc-fila .principal { flex-basis: calc(100% - 50px); }
            #pc .pc-tabla .precio-u { display: none; }
            #pc .pc-rev .pc-tabla th, #pc .pc-rev .pc-tabla td { padding: 8px; }
            #pc .pc-ultimo-ver { display: none; }
            #pc .pc-ultimo .pc-cantidad input { width: 46px; }
            /* Resultado: nombre y botón + en la primera línea; marca y precio abajo */
            #pc .pc-fila .principal { order: 0; }
            #pc .pc-fila .pc-mas-btn { order: 1; }
            #pc .pc-fila .pc-chip, #pc .pc-fila .pc-precio { order: 2; margin-top: 0; }
            #pc .pc-fila .pc-precio { margin-left: auto; }
            #pc .pc-fila .nombre { white-space: normal; overflow-wrap: anywhere; }
            #pc .pc-pasos button:not(.actual) { font-size: 0; gap: 0; padding: 8px; }
            /* Espacio para los botones flotantes de soporte del sistema */
            #pc { padding-bottom: 80px; }
            #pc .pc-nav .pc-btn { flex: 0 1 auto; }
            #pc .pc-nav #pc_siguiente, #pc .pc-nav .pc-btn-pri, #pc .pc-nav .pc-btn-osc { flex: 1 1 auto; }
          }
          @media (max-width: 400px) {
            #pc .pc-tarjeta { padding: 14px 12px; }
            #pc .pc-top h1 { font-size: 20px; }
            #pc #pc_contenido h2 { font-size: 16px; }
            #pc .pc-banda { padding: 10px 12px; }
            #pc .pc-banda .pc-btn { flex: 1 1 auto; }
            #pc .pc-filtros { grid-template-columns: 1fr 1fr; gap: 6px; }
            #pc .pc-filtros select { padding: 0 4px; font-size: 11px; }
            #pc .pc-chip-filtro { grid-column: 1 / -1; }
            #pc .pc-ultimo { height: 60px; padding: 0 8px; gap: 8px; }
            #pc .pc-ultimo-ico { display: none; }
            #pc .pc-ultimo-txt small { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            #pc .pc-cantidad button { width: 26px; }
            #pc .pc-cantidad input { width: 44px; }
            #pc .pc-ultimo .pc-cantidad input { width: 38px; }
            #pc .pc-carrito-cab { padding: 10px 12px; }
            #pc .pc-lineas { padding: 8px; gap: 8px; }
            #pc .pc-linea { padding: 10px; }
            #pc .pc-linea-acc button { flex: 1 1 auto; justify-content: center; }
            #pc .pc-fila { padding: 10px; gap: 8px 10px; }
            #pc .pc-btn-lg { padding: 11px 14px; font-size: 14px; }
            #pc .pc-segmentos { display: flex; }
            #pc .pc-segmentos button { flex: 1 1 auto; padding: 9px 10px; }
            #pc .pc-rev .pc-tabla th, #pc .pc-rev .pc-tabla td { padding: 7px 5px; }
            #pc .pc-rev .pc-tabla th { letter-spacing: 0; }
            /* Solo números: caben los 8 pasos; el nombre del paso es el título de la tarjeta */
            #pc .pc-pasos { gap: 2px; justify-content: space-between; padding: 5px; overflow: visible; }
            #pc .pc-pasos button:not(.actual), #pc .pc-pasos.compacto button:not(.actual), #pc .pc-pasos button.actual { flex: 0 0 auto; font-size: 0; gap: 0; padding: 4px 2px; min-width: 0; }
            #pc .pc-pasos .num { width: 22px; height: 22px; flex-basis: 22px; font-size: 10px; }
          }

          /* Documentos */
          #pc .pc-docs { display: grid; grid-template-columns: minmax(0, 1fr); gap: 12px; }
          @container (min-width: 480px) { #pc .pc-docs { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
          @container (min-width: 960px) { #pc .pc-docs { grid-template-columns: none; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); } }
          #pc .pc-doc { border: 2px dashed #CBD3DB; border-radius: var(--pc-radio); padding: 16px; background: #FBFCFD; cursor: pointer; transition: border-color .15s, background .15s; position: relative; }
          #pc .pc-doc:hover, #pc .pc-doc.arrastre { border-color: var(--pc-verde); background: #F2FBF9; }
          #pc .pc-doc.listo { border-style: solid; border-color: #BFE9DF; background: #F2FBF9; cursor: default; }
          #pc .pc-doc.pc-invalido { border-color: var(--pc-rojo); }
          #pc .pc-doc b { color: var(--pc-azul); display: block; margin-bottom: 4px; }
          #pc .pc-doc .archivo { display: flex; align-items: center; gap: 8px; margin-top: 8px; font-size: 12px; word-break: break-all; }

          /* Resumen lateral */
          #pc .pc-resumen { position: sticky; top: 70px; }
          #pc .pc-resumen .pc-tarjeta { padding: 18px; }
          #pc .pc-resumen h3 { font-size: 14px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; }
          #pc .pc-res-dato { display: flex; justify-content: space-between; gap: 10px; padding: 6px 0; border-bottom: 1px dashed var(--pc-borde); font-size: 12px; }
          #pc .pc-res-dato span:first-child { color: var(--pc-suave); flex: 0 0 auto; }
          #pc .pc-res-dato span:last-child { text-align: right; font-weight: 600; overflow: hidden; text-overflow: ellipsis; }
          #pc .pc-totales { margin-top: 12px; background: var(--pc-fondo); border-radius: 8px; padding: 10px 12px; }
          #pc .pc-totales div { display: flex; justify-content: space-between; padding: 2px 0; }
          #pc .pc-totales .total { font-size: 16px; font-weight: 700; color: var(--pc-azul); border-top: 1px solid var(--pc-borde); margin-top: 6px; padding-top: 7px; }
          #pc .pc-totales small { color: var(--pc-suave); display: block; margin-top: 6px; font-size: 11px; }
          @media (min-width: 1101px) {
            /* Al lado del paso: si el resumen es más alto que la pantalla, se desplaza por dentro y Guardar queda al alcance */
            #pc .pc-resumen { max-height: calc(100vh - 86px); overflow-y: auto; scrollbar-width: thin; }
            #pc .pc-nav .pc-ir-resumen { display: none; }
          }
          #pc .pc-res-prod-cab { display: flex; justify-content: space-between; gap: 10px; padding: 10px 0 6px; font-size: 12px; }
          #pc .pc-res-prod-cab span:first-child { color: var(--pc-suave); }
          #pc .pc-res-prod-cab span:last-child { font-weight: 600; }
          #pc .pc-res-prod { list-style: none; margin: 0 0 8px; padding: 0; border: 1px solid var(--pc-borde); border-radius: 8px; max-height: min(260px, 30vh); overflow-y: auto; scrollbar-width: thin; }
          #pc .pc-res-prod li + li { border-top: 1px solid var(--pc-borde); }
          #pc .pc-res-prod button { display: flex; gap: 8px; align-items: flex-start; width: 100%; border: 0; background: #fff; padding: 7px 10px; text-align: left; cursor: pointer; font-size: 12px; color: var(--pc-texto); line-height: 1.35; }
          #pc .pc-res-prod button:hover { background: #F2FBF9; }
          #pc .pc-res-prod button.mal { background: #FDF3F2; }
          #pc .pc-res-prod .cant { flex: 0 0 auto; min-width: 26px; font-weight: 700; color: var(--pc-azul); text-align: right; }
          #pc .pc-res-prod .principal { flex: 1 1 auto; min-width: 0; }
          #pc .pc-res-prod .nombre { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 600; color: var(--pc-azul); }
          #pc .pc-res-prod .pc-codigo { font-size: 11px; }
          #pc .pc-res-prod .imp { flex: 0 0 auto; white-space: nowrap; font-weight: 600; }
          #pc .pc-btn-bloque { width: 100%; }
          #pc .pc-res-falta { margin-top: 12px; border: 1px solid #F3DDB4; background: #FFF8EC; border-radius: 8px; padding: 10px 12px; font-size: 12px; }
          #pc .pc-res-falta .tit { font-weight: 700; color: #A0670E; margin-bottom: 4px; }
          #pc .pc-res-falta ul { list-style: none; margin: 0; padding: 0; }
          #pc .pc-res-falta li button { border: 0; background: none; padding: 3px 0; text-align: left; color: var(--pc-texto); cursor: pointer; font-size: 12px; line-height: 1.4; }
          #pc .pc-res-falta li button:hover { text-decoration: underline; }
          #pc .pc-res-falta li b { color: var(--pc-azul); }
          #pc .pc-res-falta li.mas { color: var(--pc-suave); padding-top: 3px; }
          #pc .pc-res-listo { margin-top: 12px; border: 1px solid #BFE9DF; background: #F2FBF9; color: #12866F; border-radius: 8px; padding: 10px 12px; font-weight: 600; font-size: 12px; }
          #pc #pc_guardar { margin-top: 12px; }
          #pc .pc-btn-pri.pc-btn-apagado { background: #9FD9CD; }
          #pc .pc-btn-pri.pc-btn-apagado:hover { background: #8CCFC1; }
          #pc .pc-res-imprimir { margin-top: 4px; }
          #pc .pc-res-nota { font-size: 11px; color: var(--pc-suave); text-align: center; margin: 6px 0 0; }
          #pc .pc-nav { flex-wrap: wrap; }
          #pc .pc-nav-listo { color: #12866F; font-weight: 600; font-size: 12px; }
          #pc .pc-nav .pc-ir-resumen { flex: 1 1 100%; order: 5; }

          /* Entrega: datos obligatorios resaltados */
          #pc .pc-req-nota { font-size: 12px; color: var(--pc-suave); margin: -8px 0 14px; }
          #pc .pc-req-nota .req, #pc .pc-req-tit .req { color: var(--pc-rojo); }
          #pc .pc-req-tit { font-size: 14px; font-weight: 700; color: var(--pc-azul); margin: 0 0 8px; }
          #pc .pc-req-tit.pc-invalido-txt { color: var(--pc-rojo); }
          #pc .pc-dirs.pc-invalido { border: 1px solid; border-radius: var(--pc-radio); padding: 6px; }
          #pc .pc-req-grande { margin: 14px 0; padding: 12px 14px; border: 1px solid var(--pc-borde); border-left: 3px solid var(--pc-azul); border-radius: 8px; background: #FBFCFD; }
          #pc .pc-req-grande.falta { border-color: #F1C4C2; border-left-color: var(--pc-rojo); background: #FDF3F2; }
          #pc .pc-req-grande .pc-segmentos button { padding: 10px 18px; font-size: 14px; }

          /* Revisar */
          #pc .pc-rev { border: 1px solid var(--pc-borde); border-radius: var(--pc-radio); margin-bottom: 12px; }
          #pc .pc-rev-cab { display: flex; justify-content: space-between; align-items: center; padding: 10px 14px; background: var(--pc-fondo); border-bottom: 1px solid var(--pc-borde); border-radius: var(--pc-radio) var(--pc-radio) 0 0; }
          #pc .pc-rev-cab b { color: var(--pc-azul); }
          #pc .pc-rev-cuerpo { padding: 12px 14px; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(220px, 100%), 1fr)); gap: 8px 18px; }
          #pc .pc-rev-cuerpo:not(.lleno) > * { min-width: 0; overflow-wrap: anywhere; }
          #pc .pc-rev-cuerpo.lleno { display: block; }
          #pc .pc-rev-cuerpo .et { color: var(--pc-suave); font-size: 11px; display: block; }

          /* Avisos, guardado, éxito */
          #pc-avisos { position: fixed; top: 70px; right: 20px; z-index: 10050; display: flex; flex-direction: column; gap: 8px; max-width: min(380px, calc(100vw - 24px)); }
          @media (max-width: 640px) { #pc-avisos { right: 12px; left: 12px; max-width: none; } }
          #pc-avisos .pc-aviso { background: #2A3F54; color: #fff; border-radius: 8px; padding: 11px 14px; box-shadow: 0 6px 20px rgba(0,0,0,.18); font-size: 13px; display: flex; gap: 10px; align-items: flex-start; }
          #pc-avisos .pc-aviso.error { background: #B03A36; }
          #pc-avisos .pc-aviso.ok { background: #12866F; }
          #pc-avisos .pc-aviso a { color: #fff; text-decoration: underline; }
          #pc .pc-velo { position: fixed; inset: 0; background: rgba(42,63,84,.55); z-index: 10040; display: flex; align-items: center; justify-content: center; }
          #pc .pc-velo .pc-tarjeta { width: 360px; max-width: 92vw; text-align: center; }
          #pc .pc-barra { height: 8px; border-radius: 4px; background: var(--pc-fondo); overflow: hidden; margin-top: 14px; }
          #pc .pc-barra div { height: 100%; width: 0; background: var(--pc-verde); transition: width .2s; }
          #pc .pc-exito { text-align: center; padding: 40px 20px; }
          #pc .pc-exito .circulo { width: 72px; height: 72px; border-radius: 50%; background: #E3F7F2; color: var(--pc-verde); display: inline-flex; align-items: center; justify-content: center; font-size: 34px; margin-bottom: 16px; }
          #pc .pc-numeros { display: inline-flex; gap: 12px; margin: 18px 0 24px; flex-wrap: wrap; justify-content: center; }
          #pc .pc-numeros div { border: 1px solid var(--pc-borde); border-radius: var(--pc-radio); padding: 12px 22px; min-width: 150px; }
          #pc .pc-numeros span { display: block; color: var(--pc-suave); font-size: 11px; text-transform: uppercase; letter-spacing: .05em; }
          #pc .pc-numeros b { font-size: 24px; color: var(--pc-azul); }
          #pc .pc-comentario { max-width: 520px; margin: 36px auto 0; padding-top: 24px; border-top: 1px solid var(--pc-borde); text-align: left; }
          #pc .pc-comentario label { display: block; font-weight: 600; color: var(--pc-azul); margin: 0; }
          #pc .pc-comentario .pc-ayuda { margin: 2px 0 10px; font-size: 12px; }
          #pc .pc-comentario textarea { width: 100%; }
          #pc .pc-comentario-pie { display: flex; align-items: center; justify-content: flex-end; gap: 12px; margin-top: 10px; }
          #pc .pc-comentario-cuenta { color: var(--pc-suave); font-size: 12px; margin-right: auto; }
          #pc .pc-comentario-gracias { color: var(--pc-verde-osc); font-weight: 600; margin: 0 0 4px; }
          #pc .pc-esqueleto { height: 14px; border-radius: 4px; background: linear-gradient(90deg, #EEF1F4 25%, #F7F8FA 50%, #EEF1F4 75%); background-size: 200% 100%; animation: pcCarga 1.2s infinite; margin: 10px 0; }
          @keyframes pcCarga { from { background-position: 200% 0; } to { background-position: -200% 0; } }
          #pc .sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
          /* Pantallas muy angostas, para reglas definidas arriba del bloque responsive de productos: va al final para
             que no las pise la regla base con la misma especificidad */
          @media (max-width: 400px) {
            #pc .pc-resumen .pc-tarjeta { padding: 14px 12px; }
            #pc .pc-rev-cuerpo { padding: 10px; }
            #pc .pc-velo .pc-tarjeta h3 { font-size: 17px; }
            #pc .pc-exito { padding: 24px 4px; }
            #pc .pc-numeros { display: flex; }
            #pc .pc-numeros div { min-width: 0; flex: 1 1 110px; padding: 10px 12px; }
            #pc .pc-numeros b { font-size: 20px; }
            #pc .pc-req-grande { padding: 10px; }
            #pc .pc-req-grande .pc-segmentos button { padding: 9px 10px; }
            #pc .pc-hist-cab { padding: 10px 12px; }
            #pc .pc-hist-cuerpo { padding: 8px; }
            #pc .pc-hist-fila { flex-wrap: wrap; }
            #pc .pc-hist-fila .pc-btn { flex: 1 1 100%; }
            #pc .pc-hist-lineas { padding-left: 10px; }
            #pc .pc-hist-lineas li { flex-wrap: wrap; gap: 4px 8px; }
            #pc .pc-hist-lineas li .principal { flex-basis: calc(100% - 50px); }
          }

          /* Modo práctica */
          #pc .pc-banda.practica { background: #FFF4E0; border: 1px solid #F3C77B; }
          #pc .pc-banda.practica > .fa { color: #A0670E; }
          #pc .pc-chip-practica { display: none; vertical-align: middle; font-size: 11px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; background: var(--pc-ambar); color: #fff; border-radius: 12px; padding: 3px 10px; margin-left: 6px; }
          #pc.pc-en-practica .pc-chip-practica { display: inline-block; }
          #pc.pc-en-practica #pc_main { box-shadow: inset 0 3px 0 var(--pc-ambar); }
          #pc .pc-res-practica { color: #A0670E; font-weight: 600; }

          /* Guía paso a paso (scripts/pedido_captura_guia.js): la capa va directo en <body> */
          .pcg-capa { position: fixed; inset: 0; z-index: 10044; pointer-events: none; font-size: 13px; line-height: 1.45; }
          .pcg-capa *, .pcg-capa *::before, .pcg-capa *::after { box-sizing: border-box; }
          /* Los cuatro bloqueos cubren todo menos lo resaltado: oscurecen y evitan clics fuera de él */
          .pcg-bloqueo { position: fixed; pointer-events: auto; background: rgba(19,31,43,.58); }
          .pcg-hoyo { position: fixed; border-radius: 8px; box-shadow: 0 0 0 4px rgba(26,187,156,.35); outline: 3px solid #1ABB9C; outline-offset: 0; pointer-events: none; }
          .pcg-hoyo.sin { outline: 0; }
          .pcg-globo { position: fixed; pointer-events: auto; width: 350px; max-width: calc(100vw - 16px); background: #2A3F54; color: #DDE6EE; border-radius: 12px; box-shadow: 0 18px 50px rgba(0,0,0,.35); padding: 18px 18px 14px; }
          .pcg-globo h3 { color: #fff; font-size: 17px; font-weight: 700; margin: 0 0 8px; padding-right: 24px; }
          .pcg-globo p { margin: 0 0 8px; }
          .pcg-globo b { color: #fff; }
          .pcg-ico { width: 46px; height: 46px; border-radius: 50%; background: rgba(26,187,156,.16); color: #1ABB9C; display: flex; align-items: center; justify-content: center; font-size: 21px; margin-bottom: 10px; }
          .pcg-cerrar { position: absolute; top: 8px; right: 8px; width: 32px; height: 32px; border: 0; border-radius: 7px; background: transparent; color: #C9D5E0; font-size: 16px; cursor: pointer; }
          .pcg-cerrar:hover { background: rgba(255,255,255,.1); color: #fff; }
          .pcg-nota { font-size: 12px; color: #BFEBDF; }
          .pcg-accion { background: rgba(255,255,255,.07); border-left: 3px solid var(--pcg-ambar, #E9A23B); border-radius: 0 8px 8px 0; padding: 9px 12px; margin: 12px 0 2px; color: #fff; }
          .pcg-accion .tit { font-size: 11px; text-transform: uppercase; letter-spacing: .07em; color: #F3C77B; font-weight: 700; margin-bottom: 3px; }
          .pcg-accion.hecha { border-left-color: #1ABB9C; background: rgba(26,187,156,.15); }
          .pcg-accion.hecha .tit { color: #1ABB9C; }
          .pcg-hacer { display: inline-block; margin-top: 6px; padding: 0; border: 0; background: none; color: #9FD9CD; text-decoration: underline; font-size: 12px; cursor: pointer; }
          .pcg-hacer:hover { color: #fff; }
          .pcg-pie { display: flex; align-items: center; gap: 8px; margin-top: 14px; }
          .pcg-cuenta { margin-right: auto; font-size: 11px; color: #A9B8C6; }
          .pcg-btn { border-radius: 7px; border: 1px solid transparent; padding: 8px 16px; font-size: 13px; font-weight: 600; cursor: pointer; }
          .pcg-btn.pri { background: #fff; color: #2A3F54; }
          .pcg-btn.pri:hover:not(:disabled) { background: #E3F7F2; }
          .pcg-btn.pri:disabled { opacity: .45; cursor: not-allowed; }
          .pcg-btn.sec { background: transparent; color: #fff; border-color: rgba(255,255,255,.35); }
          .pcg-btn.sec:hover { border-color: #fff; }
          .pcg-btn:focus-visible, .pcg-cerrar:focus-visible, .pcg-hacer:focus-visible { outline: 2px solid #1ABB9C; outline-offset: 2px; }
          .pcg-barra { height: 3px; border-radius: 2px; background: rgba(255,255,255,.15); margin-top: 12px; overflow: hidden; }
          .pcg-barra div { height: 100%; background: #1ABB9C; }
          .pcg-flecha { display: none; position: absolute; width: 14px; height: 14px; background: #2A3F54; transform: rotate(45deg); }
          .pcg-flecha.izq { display: block; left: -7px; }
          .pcg-flecha.der { display: block; right: -7px; }
          .pcg-flecha.arr { display: block; top: -7px; }
          .pcg-flecha.aba { display: block; bottom: -7px; }
          .pcg-globo.sacude { animation: pcgSacude .35s; }
          @keyframes pcgSacude { 25% { transform: translateX(-6px); } 75% { transform: translateX(6px); } }
          @media (max-width: 639px) {
            body.pcg-activa { padding-bottom: 50vh; }
            .pcg-globo { left: 8px; right: 8px; top: auto; bottom: 8px; width: auto; max-height: 46vh; overflow-y: auto; padding: 14px 14px 12px; }
            /* Sin nada resaltado (bienvenida y final) puede usar toda la altura */
            .pcg-globo.centrado { max-height: calc(100vh - 16px); }
            /* Si el texto no cabe, los botones quedan siempre a la vista */
            .pcg-pie { position: sticky; bottom: -12px; z-index: 1; background: #2A3F54; margin-top: 8px; padding: 8px 0 12px; }
            .pcg-barra { margin-top: 0; }
            .pcg-ico { width: 36px; height: 36px; font-size: 16px; margin-bottom: 6px; }
            .pcg-globo h3 { font-size: 15px; }
            .pcg-flecha { display: none !important; }
            .pcg-btn { padding: 8px 12px; }
          }

          /* Vista previa para imprimir: el script la pone directo en <body>; al imprimir con la clase pc-imprime
             solo sale esa hoja */
          #pc_impresion { display: none; }
          @media print {
            @page { margin: 14mm 12mm; }
            body.pc-imprime { background: #fff !important; }
            body.pc-imprime > * { display: none !important; }
            body.pc-imprime > #pc_impresion { display: block !important; }
            #pc_impresion { font: 10.5pt/1.35 Arial, Helvetica, sans-serif; color: #000; }
            #pc_impresion .marca { display: inline-block; border: 2px solid #000; padding: 2px 8px; font-weight: 700; letter-spacing: .08em; font-size: 9pt; }
            #pc_impresion h1 { font-size: 17pt; margin: 6px 0 2px; color: #000; }
            #pc_impresion h2 { font-size: 11.5pt; margin: 14px 0 4px; padding-bottom: 2px; border-bottom: 1px solid #888; color: #000; break-after: avoid; page-break-after: avoid; }
            #pc_impresion .sub { font-size: 9pt; color: #333; margin: 2px 0; }
            #pc_impresion table { width: 100%; border-collapse: collapse; }
            #pc_impresion table.datos th { text-align: left; width: 26%; font-weight: 600; padding: 2px 8px 2px 0; vertical-align: top; }
            #pc_impresion table.datos td { padding: 2px 0; vertical-align: top; }
            #pc_impresion table.prod th, #pc_impresion table.prod td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; font-size: 9.5pt; text-align: left; }
            #pc_impresion table.prod thead { display: table-header-group; }
            #pc_impresion tr { break-inside: avoid; page-break-inside: avoid; }
            #pc_impresion .num { text-align: right !important; white-space: nowrap; }
            #pc_impresion .nota { font-size: 8.5pt; color: #333; }
            #pc_impresion tfoot td { font-weight: 600; }
            #pc_impresion tfoot .total td { font-weight: 700; font-size: 10.5pt; }
            #pc_impresion .obs { white-space: pre-wrap; margin: 0; }
            #pc_impresion ul { margin: 0; padding-left: 18px; }
          }
        </style>

        <!-- page content -->
        <div class="right_col" role="main">
          <div class="clearfix"></div>
          <div id="pc" data-csrf="<?php echo htmlspecialchars($_SESSION['pedido_captura_csrf'], ENT_QUOTES, 'UTF-8'); ?>"
               data-activa="<?php echo $pc_activa ? 1 : 0; ?>">

            <div class="pc-top">
              <div>
                <h1>Nuevo pedido <span class="pc-chip-practica">Práctica</span></h1>
                <p class="pc-sub" id="pc_sub">Complete los pasos; puede regresar a cualquiera antes de guardar.</p>
              </div>
              <div class="pc-top-acc">
                <span class="pc-borrador" id="pc_borrador" aria-live="polite"></span>
                <button type="button" class="pc-btn pc-btn-sec" id="pc_guia" disabled><i class="fa fa-graduation-cap"></i> Guía paso a paso</button>
                <button type="button" class="pc-btn pc-btn-txt peligro" id="pc_descartar" hidden><i class="fa fa-trash-o"></i> Descartar</button>
                <a class="pc-link" href="sale_product.php" data-pedido-eleccion="anterior">Usar la captura anterior</a>
              </div>
            </div>

<?php if (!$pc_activa) { ?>
            <div class="pc-banda aviso">
              <i class="fa fa-flask"></i>
              <div class="pc-banda-txt"><b>Vista previa para developers.</b> Los demás usuarios siguen en la captura anterior hasta que se active en
                el <a href="panel_admin.php">Panel de administración</a>, pestaña Pedidos. Los pedidos que guarde aquí sí son reales.</div>
            </div>
<?php } ?>

            <div class="pc-banda practica" id="pc_practica" hidden>
              <i class="fa fa-graduation-cap"></i>
              <div class="pc-banda-txt"><b>Modo práctica.</b> Nada de lo que capture aquí se guarda: el botón Guardar no envía el pedido.
                Al salir regresa a lo que tenía antes de la práctica.</div>
              <button type="button" class="pc-btn pc-btn-sec" id="pc_practica_guia"><i class="fa fa-map-signs"></i> Ver la guía</button>
              <button type="button" class="pc-btn pc-btn-osc" id="pc_practica_salir">Salir de la práctica</button>
            </div>

            <div class="pc-banda info" id="pc_restaurar" hidden>
              <i class="fa fa-history"></i>
              <div class="pc-banda-txt" id="pc_restaurar_txt"></div>
              <button type="button" class="pc-btn pc-btn-osc" id="pc_restaurar_si">Continuar donde se quedó</button>
              <button type="button" class="pc-btn pc-btn-sec" id="pc_restaurar_no">Empezar uno nuevo</button>
            </div>

            <nav class="pc-pasos" id="pc_pasos" aria-label="Pasos de la captura"></nav>

            <div class="pc-cuerpo">
              <div class="pc-tarjeta" id="pc_main">
                <div id="pc_contenido">
                  <div class="pc-esqueleto" style="width: 40%;"></div>
                  <div class="pc-esqueleto"></div>
                  <div class="pc-esqueleto" style="width: 70%;"></div>
                </div>
                <div class="pc-nav" id="pc_nav" hidden>
                  <button type="button" class="pc-btn pc-btn-sec" id="pc_atras"><i class="fa fa-arrow-left"></i> Atrás</button>
                  <button type="button" class="pc-btn pc-btn-pri" id="pc_siguiente">Siguiente <i class="fa fa-arrow-right"></i></button>
                  <button type="button" class="pc-btn pc-btn-txt pc-ir-resumen" id="pc_ir_resumen">Ver resumen y guardar <i class="fa fa-arrow-down"></i></button>
                </div>
              </div>

              <aside class="pc-resumen" id="pc_resumen" aria-label="Resumen del pedido"></aside>
            </div>

            <div class="pc-velo" id="pc_velo" hidden>
              <div class="pc-tarjeta">
                <i class="fa fa-circle-o-notch fa-spin" style="font-size: 28px; color: #1ABB9C;"></i>
                <h3 style="margin-top: 12px;" id="pc_velo_titulo">Guardando el pedido…</h3>
                <p class="pc-ayuda" id="pc_velo_txt" style="margin-bottom: 0;">No cierre esta ventana.</p>
                <div class="pc-barra" id="pc_velo_barra" hidden><div></div></div>
              </div>
            </div>

            <div class="pc-modal" id="pc_modal" hidden>
              <div class="pc-modal-caja" role="dialog" aria-modal="true" aria-labelledby="pc_modal_tit" tabindex="-1">
                <section class="pc-carrito" id="pc_modal_lineas"></section>
                <div class="pc-modal-pie">
                  <button type="button" class="pc-btn pc-btn-sec" id="pc_modal_agregar"><i class="fa fa-plus"></i> Agregar más productos</button>
                  <button type="button" class="pc-btn pc-btn-pri" id="pc_modal_listo"><i class="fa fa-check"></i> Listo</button>
                </div>
              </div>
            </div>

            <div id="pc_impresion" aria-hidden="true"></div>
          </div>
          <div id="pc-avisos" aria-live="assertive"></div>
        </div>
        <!-- /page content -->

      </div>
    </div>

    <script src="vendors/jquery/dist/jquery.min.js"></script>
    <!-- Bootstrap -->
    <script src="vendors/bootstrap/dist/js/bootstrap.bundle.min.js"></script>
    <!-- FastClick -->
    <script src="vendors/fastclick/lib/fastclick.js"></script>
    <!-- NProgress -->
    <script src="vendors/nprogress/nprogress.js"></script>

    <!-- Custom Theme Scripts -->
    <script src="build/js/custom.min.js"></script>
    <script type="text/javascript" src="scripts/pedido_captura.js?v=<?php echo (int)@filemtime(__DIR__.'/scripts/pedido_captura.js'); ?>"></script>
    <script type="text/javascript" src="scripts/pedido_captura_guia.js?v=<?php echo (int)@filemtime(__DIR__.'/scripts/pedido_captura_guia.js'); ?>"></script>

  </body>
</html>
<?php
}
else
{
  require 'noacceso.php';
}
}
ob_end_flush();
?>
