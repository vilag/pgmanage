<?php
//Activamos el almacenamiento en el buffer
ob_start();
session_start();

if (!isset($_SESSION["nombre"]))
{
  header("Location: login.php");
}
else
{
require 'header_selector.php';
?>

        <!-- page content -->
        <div class="right_col" role="main">

          <div class="">

            <div class="clearfix"></div>

            <div class="row">
              <div class="col-md-12 col-sm-12 ">
                <div class="x_panel">

<?php
if (accesos_menu()->es_developer($_SESSION['idusuario']))
{
?>
                  <style type="text/css">
                    #barra_estado { background-color: #F2F5F7; border: 1px solid #e5e5e5; border-radius: 4px; padding: 10px 14px; margin-bottom: 12px; }
                    #barra_estado .dato { display: inline-block; margin-right: 18px; color: #2A3F54; }
                    #barra_estado .dato small { color: #73879C; display: block; font-size: 11px; }
                    .punto { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 4px; }
                    #lista_flujos { max-height: 640px; overflow-y: auto; }
                    #lista_flujos .flujo { display: block; border: 1px solid #e5e5e5; border-radius: 4px; padding: 8px 10px; margin-bottom: 6px; cursor: pointer; color: #2A3F54; background-color: #fff; }
                    #lista_flujos .flujo:hover, #lista_flujos .flujo.activo { border-color: #2A3F54; background-color: #F2F5F7; }
                    #lista_flujos .flujo b { display: block; }
                    #lista_flujos .flujo small { color: #73879C; }
                    .seccion_flujo { margin-top: 18px; }
                    .seccion_flujo h4 { font-size: 15px; border-bottom: 1px solid #e5e5e5; padding-bottom: 5px; color: #2A3F54; }
                    .seccion_flujo h4 small { color: #73879C; font-size: 12px; }
                    .tarjeta_dato { display: inline-block; border: 1px solid #e5e5e5; border-radius: 4px; padding: 6px 12px; margin: 0 8px 8px 0; min-width: 95px; }
                    .tarjeta_dato b { font-size: 18px; display: block; color: #2A3F54; }
                    .tarjeta_dato small { color: #73879C; }
                    .op { color: #fff; font-size: 10px; padding: 2px 5px; border-radius: 3px; margin-right: 2px; display: inline-block; }
                    .op_SELECT { background-color: #1565C0; }
                    .op_INSERT { background-color: #2E7D32; }
                    .op_UPDATE { background-color: #EF6C00; }
                    .op_DELETE { background-color: #C62828; }
                    .op_REPLACE { background-color: #6A1B9A; }
                    .paso { display: inline-block; border: 1px solid #d5dbe0; border-radius: 12px; padding: 2px 9px; margin: 2px 0; font-size: 11px; background-color: #fff; }
                    .paso_clic { border-color: #9FA8DA; }
                    .paso_ventana { border-color: #FFCC80; background-color: #FFF8E1; }
                    .paso_ajax { border-color: #A5D6A7; background-color: #F1F8E9; }
                    .flecha_paso { color: #b0b8bf; margin: 0 3px; font-size: 11px; }
                    .codigo_ref { font-family: monospace; font-size: 11px; color: #2A3F54; white-space: nowrap; }
                    .tabla_flujo td, .tabla_flujo th { font-size: 12px; vertical-align: top !important; }
                    .accion_comun { opacity: 0.6; }
                    .vacio { color: #999; font-size: 12px; }
                    /* Pestaña Procesos: barras de una sola serie (azul) y barra segmentada con colores de estado + icono y texto */
                    .barra_fila { display: flex; align-items: center; white-space: nowrap; }
                    .barra { display: inline-block; height: 14px; background-color: #257de0; border-radius: 0 4px 4px 0; margin-right: 6px; }
                    .barra_valor { font-size: 12px; color: #2A3F54; }
                    .segmentos { display: flex; height: 28px; margin: 6px 0 4px 0; }
                    .segmento { height: 28px; border-radius: 4px; margin-right: 2px; font-size: 12px; line-height: 28px; padding-left: 6px; white-space: nowrap; }
                    .segmento:last-child { margin-right: 0; }
                    .leyenda_estado { display: inline-block; margin: 0 14px 4px 0; font-size: 12px; color: #2A3F54; }
                    .leyenda_estado .punto { border-radius: 2px; }
                    .marca_texto { display: inline-block; font-size: 10px; padding: 1px 6px; border-radius: 3px; background-color: #2A3F54; color: #fff; margin-left: 4px; }
                    .marca_suave { background-color: #E6E9ED; color: #2A3F54; }
                    .nota_procesos { color: #73879C; font-size: 12px; }
                  </style>

                  <div class="x_title">
                    <h2><i class="fa fa-sitemap"></i> Flujos del sistema <small>solo developers</small></h2>
                    <div class="clearfix"></div>
                  </div>

                  <div class="x_content">

                    <div id="avisos_flujos"></div>

                    <div id="barra_estado">
                      <div class="dato"><small>Captura</small><span id="estado_captura">...</span></div>
                      <div class="dato"><small>Eventos por consolidar</small><span id="estado_pendientes">...</span></div>
                      <div class="dato"><small>Capturado hoy</small><span id="estado_hoy">...</span></div>
                      <div class="dato"><small>Última consolidación</small><span id="estado_ultima">...</span></div>
                      <div class="dato"><small>Consolidación nocturna (3:00 a.m. Guadalajara)</small><span id="estado_nocturna">...</span></div>
                      <div class="pull-right" style="padding-top: 6px;">
                        <button type="button" class="btn btn-dark btn-sm" id="btn_procesar" onclick="consolidar_ahora();"><i class="fa fa-refresh"></i> Consolidar ahora</button>
                        <a class="btn btn-secondary btn-sm" href="ajax/flujos.php?op=exportar"><i class="fa fa-download"></i> Exportar JSON</a>
                      </div>
                      <div class="clearfix"></div>
                      <div id="progreso_proceso" style="display: none; color: #73879C; font-size: 12px; margin-top: 6px;"></div>
                    </div>

                    <ul class="nav nav-tabs bar_tabs" role="tablist">
                      <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#tab_flujos" role="tab"><i class="fa fa-sitemap"></i> Flujos</a></li>
                      <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab_mapa" role="tab" onclick="cargar_mapa();"><i class="fa fa-table"></i> Mapa de datos</a></li>
                      <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab_novedades" role="tab" onclick="cargar_novedades();"><i class="fa fa-bell-o"></i> Novedades</a></li>
                      <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab_procesos" role="tab" onclick="cargar_procesos();"><i class="fa fa-line-chart"></i> Procesos</a></li>
                      <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab_consolidaciones" role="tab" onclick="cargar_consolidaciones();"><i class="fa fa-history"></i> Consolidaciones</a></li>
                      <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#tab_ajustes" role="tab"><i class="fa fa-cog"></i> Ajustes de developer</a></li>
                    </ul>

                    <div class="tab-content">

                      <div class="tab-pane fade show active" id="tab_flujos" role="tabpanel">
                        <div class="row">
                          <div class="col-md-4 col-sm-12">
                            <input type="text" class="form-control" id="buscar_flujo" placeholder="Buscar vista, acción o tabla" onkeyup="pintar_lista();" style="margin-bottom: 8px;">
                            <div id="lista_flujos"><p class="vacio">Cargando...</p></div>
                          </div>
                          <div class="col-md-8 col-sm-12">
                            <div id="detalle_flujo">
                              <p class="vacio" style="padding-top: 20px;">Seleccione un flujo de la lista.</p>
                            </div>
                          </div>
                        </div>
                      </div>

                      <div class="tab-pane fade" id="tab_mapa" role="tabpanel">
                        <p style="color: #73879C;">
                          Qué flujos modifican y qué flujos leen cada tabla. Una tabla que un flujo modifica y otro lee es el punto
                          donde se conectan dos procesos (por ejemplo, el pedido que captura Ventas y que después consulta Producción).
                        </p>
                        <input type="text" class="form-control" id="buscar_tabla" placeholder="Buscar tabla" onkeyup="pintar_mapa();" style="max-width: 320px; margin-bottom: 8px;">
                        <div style="overflow-x: auto;">
                          <table class="table table-sm tabla_flujo" id="tbl_mapa"></table>
                        </div>
                      </div>

                      <div class="tab-pane fade" id="tab_novedades" role="tabpanel">
                        <p style="color: #73879C;">Lo nuevo que se ha detectado en los flujos: acciones, ventanas, tablas, archivos y formas de navegar.</p>
                        <div style="overflow-x: auto;">
                          <table class="table table-sm tabla_flujo" id="tbl_novedades"></table>
                        </div>
                      </div>

                      <div class="tab-pane fade" id="tab_procesos" role="tabpanel">
                        <div id="contenido_procesos"><p class="vacio">Cargando...</p></div>
                      </div>

                      <div class="tab-pane fade" id="tab_consolidaciones" role="tabpanel">
                        <p style="color: #73879C;">
                          Cada consolidación (nocturna, botón <b>Consolidar ahora</b>, al abrir este módulo o <b>Descartar eventos</b>):
                          lo que se guardó en los flujos, los archivos de eventos que se borraron después y si algo falló. Horas de Guadalajara.
                        </p>
                        <div id="resumen_consolidaciones" style="margin-bottom: 8px;"></div>
                        <select class="form-control" id="filtro_consolidaciones" onchange="pintar_consolidaciones();" style="max-width: 220px; margin-bottom: 8px;">
                          <option value="">Todas</option>
                          <option value="error">Solo las que fallaron</option>
                          <option value="parcial">Solo las incompletas</option>
                        </select>
                        <div style="overflow-x: auto;">
                          <table class="table table-sm tabla_flujo" id="tbl_consolidaciones"></table>
                        </div>
                      </div>

                      <div class="tab-pane fade" id="tab_ajustes" role="tabpanel">
                        <div class="row">
                          <div class="col-md-6 col-sm-12">
                            <h4>Ajustes de captura</h4>
                            <p style="color: #73879C;">Los ajustes de captura y de la consolidación nocturna se cambian en el
                              <a href="panel_admin.php"><b><i class="fa fa-shield"></i> Panel de administración</b></a> (pestaña Flujos), que pide
                              contraseña y código de verificación y registra cada cambio en su bitácora.</p>
                            <p style="color: #73879C; font-size: 12px;">La consolidación nocturna requiere el Cron Job del servidor (ver docs/flujos_sistema.md). Solo borra archivos de eventos; nunca los flujos ya guardados ni datos del sistema.</p>
                          </div>
                          <div class="col-md-6 col-sm-12">
                            <h4>Impacto en el sistema</h4>
                            <ul style="color: #73879C; padding-left: 18px;">
                              <li>Las peticiones de los usuarios <b>no consultan ni escriben la base de datos</b> para la captura: cada una agrega una línea a un archivo del día.</li>
                              <li>En el navegador todo se junta en memoria y se envía <b>un solo paquete al salir de cada vista</b>, sin esperar respuesta.</li>
                              <li>No se guarda lo que el usuario escribe, ni el SQL, ni las respuestas: solo archivo, operación, tablas y tipo de operación, tiempos y errores.</li>
                              <li>La consolidación en la base solo ocurre a las 3:00 a.m. (una conexión para todo), con el botón <b>Consolidar ahora</b> o al abrir este módulo si lo pendiente es poco (un solo tramo de pocos segundos); si hay más, espera a la noche o al botón.</li>
                              <li>Las capturas de pantalla solo las toma un developer, con permiso del navegador; a los usuarios nunca se les toman.</li>
                            </ul>
                            <h4>Datos</h4>
                            <p style="color: #73879C;" id="info_carpeta"></p>
                            <button type="button" class="btn btn-secondary btn-sm" onclick="descartar_pendientes();"><i class="fa fa-trash"></i> Descartar eventos sin consolidar</button>
                          </div>
                        </div>
                      </div>

                    </div>
                  </div>
<?php
}
else
{
?>
                  <div class="x_content">
                    <h4>No tiene acceso a esta vista.</h4>
                  </div>
<?php
}
?>

                </div>
              </div>
            </div>

          </div>

        </div>
        <!-- /page content -->

      </div>
    </div>

    <div class="modal fade" tabindex="-1" role="dialog" aria-hidden="true" id="modal_flujo_extra">
      <div class="modal-dialog modal-lg" style="max-width: 1200px;">
        <div class="modal-content">
          <div class="modal-header">
            <h4 class="modal-title" id="titulo_flujo_extra"></h4>
            <button type="button" class="close" data-dismiss="modal"><span aria-hidden="true">×</span></button>
          </div>
          <div class="modal-body" id="cuerpo_flujo_extra" style="overflow: auto; max-height: 75vh;"></div>
        </div>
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
    <script type="text/javascript" src="scripts/flujos.js?v=<?php echo (int)@filemtime(__DIR__.'/scripts/flujos.js'); ?>"></script>
    <script src="build/js/custom.min.js"></script>
    <script src="public/js/bootbox.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
