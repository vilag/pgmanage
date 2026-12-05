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
                    .verif_ok { color: #2E7D32; }
                    .verif_mal { color: #C62828; }
                    .verif_aviso { color: #EF6C00; }
                    #lista_verificaciones li { list-style: none; margin-bottom: 6px; }
                    #lista_verificaciones small { color: #73879C; display: block; margin-left: 22px; }
                    #bitacora_refresco { background-color: #2A3F54; color: #E7E7E7; font-family: monospace; font-size: 12px; height: 260px; overflow-y: auto; padding: 10px; white-space: pre-wrap; }
                  </style>

                  <div class="x_title">
                    <h2><i class="fa fa-database"></i> Refrescar QA con producción <small>solo developers</small></h2>
                    <div class="clearfix"></div>
                  </div>

                  <div class="x_content">

                    <div class="alert" style="background-color: #fcf8e3; border: 1px solid #faebcc; color: #8a6d3b;">
                      <b>Esta opción reemplaza la base de QA completa con una copia de producción.</b>
                      Antes de copiar se guarda un respaldo de QA. Mientras corre, los demás usuarios de QA pueden ver errores;
                      tarda varios minutos y no debe cerrar esta página. A producción solo se le lee información.
                    </div>

                    <div class="row">
                      <div class="col-md-6 col-sm-12">
                        <h4>Verificaciones</h4>
                        <ul id="lista_verificaciones" style="padding-left: 0;"></ul>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="cargar_estado(true);" id="btn_probar_origen">
                          <i class="fa fa-plug"></i> Probar conexión con producción
                        </button>
                      </div>

                      <div class="col-md-6 col-sm-12">
                        <h4>Refrescar</h4>
                        <p style="color: #73879C;">Para confirmar, escriba el nombre de la base de QA: <b id="nombre_destino"></b></p>
                        <input type="text" class="form-control" id="confirmacion_refresco" autocomplete="off" placeholder="Nombre de la base de QA">
                        <div id="caja_origen_escribe" style="display: none; margin-top: 10px;">
                          <label style="font-weight: normal;">
                            <input type="checkbox" id="acepta_origen_escribe">
                            Entiendo que el usuario de producción también puede escribir (el módulo solo lee).
                          </label>
                        </div>
                        <button type="button" class="btn btn-danger" style="margin-top: 10px;" onclick="iniciar_refresco();" id="btn_refrescar" disabled>
                          <i class="fa fa-refresh"></i> Refrescar QA con producción
                        </button>
                      </div>
                    </div>

                    <div id="panel_progreso" style="display: none; margin-top: 20px;">
                      <h4 id="titulo_progreso">Progreso</h4>
                      <div class="progress" style="height: 22px;">
                        <div class="progress-bar progress-bar-striped" id="barra_progreso" role="progressbar" style="width: 0%; background-color: #1565C0;">0%</div>
                      </div>
                      <p id="fase_progreso" style="color: #73879C;"></p>
                      <div id="bitacora_refresco"></div>
                      <button type="button" class="btn btn-secondary btn-sm" style="margin-top: 8px;" onclick="cancelar_trabajo();" id="btn_cancelar">Cancelar</button>
                    </div>

                    <div class="row" style="margin-top: 25px;">
                      <div class="col-md-7 col-sm-12">
                        <h4>Historial</h4>
                        <div style="overflow-x: auto;">
                          <table class="table table-sm" id="tbl_historial" style="font-size: 12px;"></table>
                        </div>
                      </div>
                      <div class="col-md-5 col-sm-12">
                        <h4>Respaldos de QA</h4>
                        <table class="table table-sm" id="tbl_respaldos" style="font-size: 12px;"></table>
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

    <script src="vendors/jquery/dist/jquery.min.js"></script>
    <!-- Bootstrap -->
    <script src="vendors/bootstrap/dist/js/bootstrap.bundle.min.js"></script>
    <!-- FastClick -->
    <script src="vendors/fastclick/lib/fastclick.js"></script>
    <!-- NProgress -->
    <script src="vendors/nprogress/nprogress.js"></script>

    <!-- Custom Theme Scripts -->
    <script type="text/javascript" src="scripts/qa_refresco.js?v=<?php echo(rand()); ?>"></script>
    <script src="build/js/custom.min.js"></script>
    <script src="public/js/bootbox.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
