<?php
//Panel de administración del sistema: configuraciones generales. Solo developers, con contraseña y código de
//verificación (TOTP). Ver docs/panel_admin.md, modelos/PanelAdmin.php y ajax/panel_admin.php.
//Activamos el almacenamiento en el buffer
ob_start();
session_start();

if (!isset($_SESSION["nombre"]))
{
  header("Location: login.php");
}
else
{
//Encabezados propios del panel (antes de cualquier salida): no se muestra dentro de otra página, no se guarda en
//caché del navegador y no manda su dirección a otros sitios. seguridad.php va primero: envía X-Frame-Options
//SAMEORIGIN y, si se incluyera después (header_selector.php lo incluye), reemplazaría el DENY de aquí.
require_once __DIR__.'/config/seguridad.php';
header('X-Frame-Options: DENY');
header("Content-Security-Policy: base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self'");
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

//Token CSRF de la página: ajax/panel_admin.php lo exige en cada petición
if (empty($_SESSION['panel_csrf'])) {
  $_SESSION['panel_csrf']=bin2hex(random_bytes(32));
}

require 'header_selector.php';
$es_developer_panel=accesos_menu()->es_developer($_SESSION['idusuario']);
?>

        <!-- page content -->
        <div class="right_col" role="main">
          <div class="">
            <div class="clearfix"></div>
            <div class="row">
              <div class="col-md-12 col-sm-12 ">
                <div class="x_panel">

<?php if ($es_developer_panel) { ?>
                  <style type="text/css">
                    #pa_verificacion { max-width: 460px; margin: 20px auto; }
                    #pa_verificacion .tarjeta { border: 1px solid #e5e5e5; border-radius: 6px; padding: 20px 22px; background-color: #fff; }
                    #pa_verificacion h4 { color: #2A3F54; margin-top: 0; }
                    .pa_nota { color: #73879C; font-size: 12px; }
                    .pa_error { color: #C62828; font-size: 13px; min-height: 18px; margin: 6px 0; }
                    .pa_ok { color: #2E7D32; font-size: 13px; min-height: 18px; margin: 6px 0; }
                    .pa_secreto { font-family: monospace; font-size: 18px; letter-spacing: 1px; background-color: #F2F5F7; border: 1px dashed #b0b8bf; border-radius: 4px; padding: 10px; text-align: center; word-break: break-all; user-select: all; }
                    .pa_codigo { font-family: monospace; font-size: 22px; letter-spacing: 6px; text-align: center; }
                    #pa_barra { background-color: #F2F5F7; border: 1px solid #e5e5e5; border-radius: 4px; padding: 8px 12px; margin-bottom: 12px; }
                    .pa_seccion { max-width: 760px; }
                    .pa_seccion .form-group { margin-bottom: 16px; }
                    .pa_seccion label.titulo { font-weight: bold; color: #2A3F54; display: block; }
                    .pa_ayuda { color: #73879C; font-size: 12px; display: block; margin-top: 3px; }
                    .pa_estado { display: inline-block; padding: 2px 9px; border-radius: 10px; font-size: 12px; color: #fff; }
                    .pa_estado.si { background-color: #C62828; }
                    .pa_estado.no { background-color: #2E7D32; }
                    #pa_tbl_bitacora td, #pa_tbl_bitacora th { font-size: 12px; vertical-align: top !important; }
                    #pa_tbl_bitacora .valor { max-width: 260px; word-break: break-all; color: #555; }
                    .pa_aviso_critico { border-left: 4px solid #C62828; background-color: #FFF5F5; padding: 8px 12px; margin-bottom: 12px; }
                    .pa_uso { border: 1px solid #e5e5e5; border-radius: 6px; padding: 12px 14px; margin-bottom: 16px; }
                    .pa_uso_cabeza { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 8px; }
                    .pa_uso_cabeza label.titulo { margin: 0; }
                    .pa_uso_kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 6px; }
                    .pa_kpi { background-color: #F7F9FA; border-radius: 6px; padding: 10px 12px; display: flex; flex-direction: column; }
                    .pa_kpi_etq { color: #73879C; font-size: 12px; }
                    .pa_kpi_val { color: #2A3F54; font-size: 26px; font-weight: 600; line-height: 1.2; font-variant-numeric: tabular-nums; }
                    .pa_kpi_det { color: #73879C; font-size: 11.5px; }
                    .pa_uso_detalle { margin-top: 10px; }
                    .pa_uso_detalle summary { cursor: pointer; color: #2A3F54; font-weight: 600; font-size: 12.5px; }
                    .pa_tbl_uso { margin-top: 8px; }
                    .pa_tbl_uso td, .pa_tbl_uso th { font-size: 12px; white-space: nowrap; }
                    .pa_tbl_uso th { white-space: normal; vertical-align: bottom !important; }
                    .pa_tbl_uso .num { text-align: right; font-variant-numeric: tabular-nums; }
                  </style>

                  <div class="x_title">
                    <h2><i class="fa fa-shield"></i> Panel de administración <small>configuración del sistema · solo developers</small></h2>
                    <div class="clearfix"></div>
                  </div>

                  <div class="x_content" id="panel_admin" data-csrf="<?php echo htmlspecialchars($_SESSION['panel_csrf'], ENT_QUOTES, 'UTF-8'); ?>">

                    <!-- Verificación: el contenido de abajo no se carga hasta pasarla -->
                    <div id="pa_verificacion">
                      <div class="tarjeta" id="pa_cargando"><p class="pa_nota">Cargando...</p></div>

                      <div class="tarjeta" id="pa_sin_configurar" style="display: none;">
                        <h4><i class="fa fa-wrench"></i> Falta configurar el panel en este servidor</h4>
                        <p id="pa_motivo_config"></p>
                        <ol class="pa_nota" style="padding-left: 18px;">
                          <li>Copie <b>config/entorno_admin.ejemplo.php</b> como <b>config/entorno_admin.php</b>.</li>
                          <li>Pegue estos valores (se generaron al azar ahora y no se guardaron en ningún lado). Use valores distintos en QA y en producción.</li>
                          <li>Recargue esta página.</li>
                        </ol>
                        <label class="pa_nota">llave_cifrado</label>
                        <div class="pa_secreto" id="pa_sug_llave" style="font-size: 13px;"></div>
                        <label class="pa_nota" style="margin-top: 8px;">codigo_inscripcion</label>
                        <div class="pa_secreto" id="pa_sug_codigo" style="font-size: 13px;"></div>
                        <p class="pa_nota" style="margin-top: 10px;">Guarde el código de inscripción en un lugar seguro: se pide al configurar el código de verificación de cada developer.</p>
                      </div>

                      <form class="tarjeta" id="pa_form_inscripcion" style="display: none;" autocomplete="off">
                        <h4 id="pa_ins_titulo"><i class="fa fa-mobile"></i> Configure su código de verificación</h4>
                        <p class="pa_nota" id="pa_ins_nota">Es la primera vez que entra. Además de su contraseña, el panel pedirá un código de 6 dígitos de una app autenticadora (Google Authenticator, Microsoft Authenticator, Authy...).</p>
                        <div class="pa_nota" id="pa_ins_reinscribir" style="display: none;">
                          <p>Su código de verificación se configuró en <b>otro servidor</b> y la llave de este servidor no lo puede leer. Pasa, por ejemplo, al copiar la base de producción a QA. Su cuenta en producción no cambia.</p>
                          <p>Configúrelo de nuevo: se agrega una cuenta nueva en su app, solo para este servidor.</p>
                        </div>
                        <div class="form-group">
                          <label for="pa_ins_clave">Su contraseña</label>
                          <input type="password" class="form-control" id="pa_ins_clave" autocomplete="current-password" required>
                        </div>
                        <div class="form-group">
                          <label for="pa_ins_instalacion">Código de instalación</label>
                          <input type="password" class="form-control" id="pa_ins_instalacion" autocomplete="off" required>
                          <span class="pa_ayuda">Valor <b>codigo_inscripcion</b> de config/entorno_admin.php en el servidor.</span>
                        </div>
                        <div class="pa_error" id="pa_ins_error"></div>
                        <button type="submit" class="btn btn-dark btn-block">Continuar</button>
                      </form>

                      <form class="tarjeta" id="pa_form_confirmar" style="display: none;" autocomplete="off">
                        <h4><i class="fa fa-mobile"></i> Agregue la cuenta en su app</h4>
                        <p class="pa_nota">En la app elija <b>Agregar cuenta</b> &gt; <b>Introducir clave de configuración</b> (o "ingresar manualmente"), tipo <b>basada en tiempo</b>, y escriba esta clave:</p>
                        <div class="pa_secreto" id="pa_secreto"></div>
                        <details style="margin: 8px 0;">
                          <summary class="pa_nota" style="cursor: pointer;">Enlace otpauth (algunas apps permiten pegarlo)</summary>
                          <div class="pa_secreto" id="pa_uri" style="font-size: 11px; text-align: left;"></div>
                        </details>
                        <p class="pa_nota">Si la app pide un nombre para la cuenta, escriba <b id="pa_conf_emisor"></b>: así la distingue de la de otros servidores (producción y QA usan códigos distintos).</p>
                        <p class="pa_nota">No comparta esta clave ni le tome captura. Desaparece al salir de esta pantalla.</p>
                        <div class="form-group">
                          <label for="pa_conf_codigo">Código de 6 dígitos que muestra la app</label>
                          <input type="text" class="form-control pa_codigo" id="pa_conf_codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}" required>
                        </div>
                        <div class="pa_error" id="pa_conf_error"></div>
                        <button type="submit" class="btn btn-dark btn-block">Confirmar y entrar</button>
                      </form>

                      <form class="tarjeta" id="pa_form_entrar" style="display: none;" autocomplete="off">
                        <h4><i class="fa fa-lock"></i> Verifique su identidad</h4>
                        <p class="pa_nota">El panel cambia la configuración de todo el sistema. Se cierra tras <span class="pa_min_inactivo">15</span> minutos sin usarlo.</p>
                        <div class="form-group">
                          <label for="pa_clave">Contraseña</label>
                          <input type="password" class="form-control" id="pa_clave" autocomplete="current-password" required>
                        </div>
                        <div class="form-group">
                          <label for="pa_codigo">Código de su app autenticadora</label>
                          <input type="text" class="form-control pa_codigo" id="pa_codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="\d{6}" required>
                        </div>
                        <div class="pa_error" id="pa_entrar_error"></div>
                        <button type="submit" class="btn btn-dark btn-block"><i class="fa fa-unlock-alt"></i> Entrar al panel</button>
                        <p class="pa_nota" style="margin-top: 10px;">¿Perdió su teléfono? Vea docs/panel_admin.md (requiere acceso al servidor).</p>
                      </form>
                    </div>

                    <!-- Contenido del panel (solo tras la verificación) -->
                    <div id="pa_contenido" style="display: none;">
                      <div id="pa_barra">
                        <i class="fa fa-unlock-alt"></i> Verificado. El panel se cierra en <b id="pa_restante">--</b> min sin actividad.
                        <button type="button" class="btn btn-secondary btn-sm pull-right" id="pa_cerrar" style="margin: -3px 0 0 0;"><i class="fa fa-lock"></i> Cerrar panel</button>
                        <div class="clearfix"></div>
                      </div>

                      <ul class="nav nav-tabs bar_tabs" role="tablist">
                        <li class="nav-item"><a class="nav-link active" data-toggle="tab" href="#pa_tab_general" role="tab"><i class="fa fa-bars"></i> Menú</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_soporte" role="tab"><i class="fa fa-headphones"></i> Chat de soporte</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_mantenimiento" role="tab"><i class="fa fa-wrench"></i> Mantenimiento</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_login" role="tab"><i class="fa fa-key"></i> Seguridad del login</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_pedidos" role="tab"><i class="fa fa-file-text-o"></i> Pedidos</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_flujos" role="tab"><i class="fa fa-sitemap"></i> Flujos</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_bitacora" role="tab" id="pa_ver_bitacora"><i class="fa fa-history"></i> Bitácora</a></li>
                      </ul>

                      <div class="tab-content">
                        <div class="tab-pane fade show active pa_seccion" id="pa_tab_general" role="tabpanel">
                          <div class="form-group">
                            <label class="titulo">Menú del sistema para todos los usuarios</label>
                            <p id="pa_menu_estado"></p>
                            <button type="button" class="btn btn-dark" id="pa_menu_cambiar"></button>
                            <span class="pa_ayuda">Borra las elecciones personales de menú. Los usuarios lo ven en su siguiente página (máximo 1 minuto). El developer siempre ve el menú nuevo.</span>
                          </div>
                          <div class="pa_ok" id="pa_menu_msg"></div>
                        </div>

                        <form class="tab-pane fade pa_seccion" id="pa_tab_soporte" role="tabpanel" data-seccion="soporte"></form>
                        <form class="tab-pane fade pa_seccion" id="pa_tab_mantenimiento" role="tabpanel" data-seccion="mantenimiento"></form>
                        <form class="tab-pane fade pa_seccion" id="pa_tab_login" role="tabpanel" data-seccion="login"></form>
                        <form class="tab-pane fade pa_seccion" id="pa_tab_pedidos" role="tabpanel" data-seccion="pedidos"></form>

                        <form class="tab-pane fade pa_seccion" id="pa_tab_flujos" role="tabpanel">
                          <div id="pa_flujos_inactivo" class="pa_nota" style="display: none;">El módulo Flujos no está activo en este servidor (falta config/entorno_dev.php).</div>
                          <div id="pa_flujos_campos" style="display: none;">
                            <div class="checkbox"><label><input type="checkbox" name="captura"> <b>Capturar flujos</b> mientras los usuarios usan el sistema</label></div>
                            <div class="checkbox"><label><input type="checkbox" name="interfaz"> Incluir botones y ventanas (modales) usados, no solo las peticiones al servidor</label></div>
                            <div class="checkbox"><label><input type="checkbox" name="capturas_pantalla"> Mostrar el botón <b>Capturar pantalla</b> a los developers</label></div>
                            <div class="form-group" style="margin-top: 10px;"><label class="titulo">Porcentaje de sesiones que se capturan</label><input type="number" class="form-control" name="muestreo" min="1" max="100" style="max-width: 120px;"></div>
                            <div class="form-group"><label class="titulo">Tope por día (MB de eventos)</label><input type="number" class="form-control" name="max_mb_dia" min="1" max="500" style="max-width: 120px;"></div>
                            <div class="form-group"><label class="titulo">No capturar a estos usuarios (ID, separados por coma)</label><input type="text" class="form-control" name="excluir_usuarios" maxlength="500" style="max-width: 320px;"></div>
                            <div class="checkbox"><label><input type="checkbox" name="nocturna"> Consolidar y limpiar automáticamente cada día a las <b>3:00 a.m.</b> (Guadalajara)</label></div>
                            <div class="form-group" style="margin-top: 10px;"><label class="titulo">Borrar eventos sin consolidar con más de (días)</label><input type="number" class="form-control" name="dias_conservar" min="1" max="365" style="max-width: 120px;"></div>
                            <p class="pa_nota" id="pa_flujos_carpeta"></p>
                            <div class="pa_msg pa_error"></div>
                            <button type="submit" class="btn btn-dark"><i class="fa fa-save"></i> Guardar ajustes de Flujos</button>
                          </div>
                        </form>

                        <div class="tab-pane fade" id="pa_tab_bitacora" role="tabpanel">
                          <p class="pa_nota">Accesos al panel, intentos fallidos y cada cambio con su valor anterior y nuevo. Solo se agregan registros: nadie puede editarlos ni borrarlos desde el sistema. Horas de Guadalajara.</p>
                          <div style="overflow-x: auto;"><table class="table table-sm" id="pa_tbl_bitacora"></table></div>
                        </div>
                      </div>
                    </div>

                  </div>
<?php } else { ?>
                  <div class="x_content">
                    <h4>No tiene acceso a esta vista.</h4>
                  </div>
<?php } ?>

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
    <script type="text/javascript" src="scripts/panel_admin.js?v=<?php echo (int)@filemtime(__DIR__.'/scripts/panel_admin.js'); ?>"></script>
    <script src="build/js/custom.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
