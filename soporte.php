<?php
//Bandeja del chat de soporte: los developers ven y responden las conversaciones de todos los usuarios.
//Los usuarios escriben desde el botón flotante de cualquier vista (scripts/soporte_chat.js).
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
                    #soporte_bandeja { display: flex; gap: 14px; height: calc(100vh - 230px); min-height: 460px; }
                    #sp_columna_lista { width: 340px; min-width: 260px; display: flex; flex-direction: column; }
                    #sp_lista { flex: 1; overflow-y: auto; overflow-x: hidden; }
                    .sp_conv { display: block; width: 100%; box-sizing: border-box; text-align: left; border: 1px solid #e5e5e5; border-radius: 4px; padding: 8px 10px; margin-bottom: 6px; cursor: pointer; color: #2A3F54; background-color: #fff; }
                    .sp_conv:hover, .sp_conv.activo { border-color: #2A3F54; background-color: #F2F5F7; }
                    .sp_conv .sp_nombre { font-weight: bold; }
                    .sp_conv .sp_fecha { float: right; color: #8a97a3; font-size: 11px; }
                    .sp_conv .sp_texto { color: #73879C; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                    .sp_conv .sp_num { float: right; background-color: #E74C3C; color: #fff; border-radius: 10px; padding: 0 7px; font-size: 11px; margin-right: 6px; }
                    .sp_conv.sp_resuelta { opacity: 0.65; }
                    #sp_columna_chat { flex: 1; display: flex; flex-direction: column; border: 1px solid #e5e5e5; border-radius: 4px; min-width: 0; }
                    #sp_encabezado { padding: 10px 12px; border-bottom: 1px solid #e5e5e5; }
                    #sp_encabezado small { color: #73879C; }
                    #sp_mensajes { flex: 1; overflow-y: auto; padding: 12px; background-color: #F2F5F7; }
                    #sp_escribir { border-top: 1px solid #e5e5e5; padding: 8px; display: flex; gap: 6px; align-items: flex-end; }
                    #sp_caja { flex: 1; resize: none; border: 1px solid #d5dbe0; border-radius: 6px; padding: 6px 8px; height: 38px; max-height: 110px; font-family: inherit; }
                    #sp_error { color: #C62828; font-size: 12px; padding: 0 12px; }
                    .sp_vacio { color: #999; font-size: 12px; padding: 20px 0; text-align: center; }
                    #sp_mensajes .sc_burbuja { max-width: 70%; }
                    @media (max-width: 767px) {
                      #soporte_bandeja { flex-direction: column; height: auto; }
                      #sp_columna_lista { width: 100%; max-height: 300px; }
                      #sp_columna_chat { min-height: 420px; }
                    }
                  </style>

                  <div class="x_title">
                    <h2><i class="fa fa-inbox"></i> Soporte <small>conversaciones con los usuarios</small></h2>
                    <div class="clearfix"></div>
                  </div>

                  <div class="x_content">
                    <div id="soporte_bandeja">

                      <div id="sp_columna_lista">
                        <div style="display: flex; gap: 6px; margin-bottom: 8px;">
                          <select class="form-control" id="sp_filtro" style="max-width: 130px;">
                            <option value="abierta">Abiertas</option>
                            <option value="resuelta">Resueltas</option>
                            <option value="">Todas</option>
                          </select>
                          <input type="text" class="form-control" id="sp_buscar" placeholder="Buscar usuario">
                          <button type="button" class="btn btn-dark btn-sm" id="sp_nueva" title="Escribir a un usuario" style="margin: 0;"><i class="fa fa-plus"></i></button>
                        </div>
                        <div id="sp_lista"><p class="sp_vacio">Cargando...</p></div>
                      </div>

                      <div id="sp_columna_chat">
                        <div id="sp_encabezado"><span class="sp_vacio" style="padding: 0;">Seleccione una conversación.</span></div>
                        <div id="sp_mensajes"></div>
                        <div id="sp_error"></div>
                        <div id="sp_escribir" style="display: none;">
                          <textarea id="sp_caja" maxlength="2000" placeholder="Responder como Soporte (Enter envía, Shift+Enter salto de línea)" aria-label="Respuesta"></textarea>
                          <button type="button" class="btn btn-dark" id="sp_enviar" style="margin: 0; height: 38px;"><i class="fa fa-paper-plane"></i> Enviar</button>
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

    <div class="modal fade" tabindex="-1" role="dialog" aria-hidden="true" id="modal_sp_nueva">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <h4 class="modal-title">Escribir a un usuario</h4>
            <button type="button" class="close" data-dismiss="modal"><span aria-hidden="true">×</span></button>
          </div>
          <div class="modal-body">
            <input type="text" class="form-control" id="sp_buscar_usuario" placeholder="Buscar por nombre, usuario o puesto" style="margin-bottom: 8px;">
            <div id="sp_usuarios" style="max-height: 360px; overflow-y: auto;"></div>
          </div>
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
    <script type="text/javascript" src="scripts/soporte.js?v=<?php echo (int)@filemtime(__DIR__.'/scripts/soporte.js'); ?>"></script>
    <script src="build/js/custom.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
