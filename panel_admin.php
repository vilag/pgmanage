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
                    .pa_seccion label.pa_coment_titulo { margin-top: 18px; }
                    .pa_tbl_uso td.pa_coment_texto { white-space: pre-wrap; word-break: break-word; min-width: 260px; }
                    .pa_tbl_uso td.pa_coment_fecha { font-variant-numeric: tabular-nums; }
                    /* Monitor BD */
                    .pm_filtros { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 12px; }
                    .pm_filtros .btn-group .btn.active { background-color: #2A3F54; border-color: #2A3F54; color: #fff; }
                    .pm_auto { margin: 0; font-weight: normal; color: #73879C; font-size: 12.5px; }
                    .pm_caja { border: 1px solid #e5e5e5; border-radius: 6px; padding: 10px 12px 6px; margin-bottom: 12px; background-color: #fff; }
                    .pm_titulo { color: #2A3F54; font-weight: 600; font-size: 13px; margin-bottom: 4px; }
                    .pm_leyenda { display: flex; gap: 14px; color: #666; font-size: 12px; margin-bottom: 4px; }
                    .pm_llave { display: inline-block; width: 10px; height: 10px; border-radius: 2px; vertical-align: -1px; }
                    .pm_grafica { position: relative; width: 100%; }
                    .pm_grafica svg { display: block; width: 100%; overflow: visible; }
                    .pm_grafica text { font-size: 11px; fill: #666; font-variant-numeric: tabular-nums; }
                    .pm_tooltip { position: fixed; z-index: 2000; pointer-events: none; background-color: #fff; border: 1px solid rgba(11,11,11,0.12); border-radius: 6px; box-shadow: 0 4px 14px rgba(0,0,0,0.12); padding: 8px 10px; font-size: 12px; color: #191919; min-width: 170px; }
                    .pm_tooltip .t { color: #666; margin-bottom: 4px; }
                    .pm_tooltip .f { display: flex; justify-content: space-between; gap: 14px; }
                    .pm_tooltip .f b { font-variant-numeric: tabular-nums; }
                    .pm_h { color: #2A3F54; font-size: 15px; margin: 22px 0 4px; }
                    .pm_tabla { overflow-x: auto; max-height: 520px; overflow-y: auto; }
                    .pm_tabla table { margin-bottom: 0; }
                    .pm_tabla th { position: sticky; top: 0; background-color: #F7F9FA; font-size: 12px; white-space: nowrap; }
                    .pm_tabla th.ordenable { cursor: pointer; user-select: none; }
                    .pm_tabla th.orden::after { content: " \25BC"; font-size: 9px; }
                    .pm_tabla td { font-size: 12px; vertical-align: top !important; }
                    .pm_tabla .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
                    .pm_tabla .huella { font-family: monospace; font-size: 11.5px; max-width: 520px; word-break: break-word; color: #333; }
                    .pm_op { display: inline-block; background-color: #EEF2F5; color: #2A3F54; border-radius: 3px; padding: 0 5px; margin-left: 4px; font-size: 11px; }
                    .pm_barra { display: inline-block; height: 6px; border-radius: 3px; background-color: #257de0; vertical-align: middle; margin-left: 6px; }
                    .pm_senal { display: inline-block; font-size: 11px; border-radius: 3px; padding: 0 5px; margin: 1px 3px 1px 0; white-space: nowrap; }
                    .pm_senal.alerta { background-color: #FDECEC; color: #A32020; }
                    .pm_senal.aviso { background-color: #FFF4DC; color: #7A5200; }
                    .pm_senal.info { background-color: #EEF2F5; color: #2A3F54; }
                    #pm_kpis { grid-template-columns: repeat(auto-fit, minmax(128px, 1fr)); }
                    .pa_kpi.critico { background-color: #FDECEC; }
                    .pa_kpi.critico .pa_kpi_val { color: #A32020; }
                    /* Errores */
                    .pe_select { width: auto; display: inline-block; }
                    .pe_buscar { width: 220px; display: inline-block; }
                    .pe_fila { cursor: pointer; }
                    .pe_fila:focus { outline: 2px solid #257de0; outline-offset: -2px; }
                    .pe_msg { font-family: monospace; font-size: 11.5px; max-width: 560px; word-break: break-word; color: #222; }
                    .pe_donde { color: #73879C; font-size: 11.5px; word-break: break-all; }
                    .pe_estado { display: inline-block; font-size: 11px; border-radius: 10px; padding: 0 7px; white-space: nowrap; }
                    .pe_estado.nuevo { background-color: #FDECEC; color: #A32020; }
                    .pe_estado.reaparecio { background-color: #A32020; color: #fff; }
                    .pe_estado.resuelto { background-color: #E6F4EA; color: #1E6B34; }
                    .pe_estado.ignorado { background-color: #EEF2F5; color: #555; }
                    .pe_cabeza { border: 1px solid #e5e5e5; border-radius: 6px; padding: 12px 14px; margin-bottom: 12px; background-color: #fff; }
                    .pe_cabeza .pe_msg { font-size: 13px; max-width: none; margin: 6px 0; white-space: pre-wrap; }
                    .pe_acciones { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; align-items: center; }
                    .pe_vez { border: 1px solid #e5e5e5; border-radius: 6px; margin-bottom: 8px; background-color: #fff; }
                    .pe_vez > summary { cursor: pointer; padding: 8px 12px; font-size: 12.5px; color: #2A3F54; }
                    .pe_vez > summary b { font-variant-numeric: tabular-nums; }
                    .pe_vez_cuerpo { padding: 4px 12px 12px; }
                    .pe_sub { color: #2A3F54; font-weight: 600; font-size: 12.5px; margin: 10px 0 4px; }
                    .pe_datos { font-size: 12px; margin: 0; }
                    .pe_datos dt { color: #73879C; font-weight: normal; float: left; clear: left; width: 120px; }
                    .pe_datos dd { margin-left: 128px; word-break: break-word; margin-bottom: 2px; }
                    .pe_pre { font-family: monospace; font-size: 11.5px; background-color: #F7F9FA; border-radius: 4px; padding: 8px 10px; white-space: pre-wrap; word-break: break-word; max-height: 260px; overflow-y: auto; margin: 0; }
                    .pe_ruta { width: 100%; font-size: 12px; border-collapse: collapse; }
                    .pe_ruta td { padding: 3px 6px; vertical-align: top; border-bottom: 1px solid #f0f0f0; }
                    .pe_ruta .hora { font-variant-numeric: tabular-nums; color: #73879C; white-space: nowrap; width: 1%; }
                    .pe_ruta .orig { white-space: nowrap; width: 1%; color: #73879C; }
                    .pe_ruta .txt { word-break: break-word; }
                    .pe_ruta .extra { color: #73879C; font-size: 11px; }
                    .pe_ruta tr.falla td { background-color: #FDECEC; }
                    .pe_ruta tr.actual td { background-color: #FFF4DC; font-weight: 600; }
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
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_login" role="tab"><i class="fa fa-key"></i> Login y sesiones</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_pedidos" role="tab"><i class="fa fa-file-text-o"></i> Pedidos</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_flujos" role="tab"><i class="fa fa-sitemap"></i> Flujos</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_monitor_bd" role="tab" id="pa_ver_monitor"><i class="fa fa-area-chart"></i> Monitor BD</a></li>
                        <li class="nav-item"><a class="nav-link" data-toggle="tab" href="#pa_tab_errores_vista" role="tab" id="pa_ver_errores"><i class="fa fa-bug"></i> Errores</a></li>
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

                        <!-- Monitor BD: conexiones y consultas por módulo (config/monitor_bd.php, modelos/MonitorBD.php) -->
                        <div class="tab-pane fade" id="pa_tab_monitor_bd" role="tabpanel">
                          <div class="pm_filtros">
                            <div class="btn-group btn-group-sm" role="group" id="pm_periodos" aria-label="Periodo">
                              <button type="button" class="btn btn-outline-secondary active" data-periodo="1h">Última hora</button>
                              <button type="button" class="btn btn-outline-secondary" data-periodo="6h">6 horas</button>
                              <button type="button" class="btn btn-outline-secondary" data-periodo="24h">24 horas</button>
                              <button type="button" class="btn btn-outline-secondary" data-periodo="7d">7 días</button>
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" id="pm_actualizar"><i class="fa fa-refresh"></i> Actualizar</button>
                            <label class="pm_auto"><input type="checkbox" id="pm_auto"> Actualizar cada minuto</label>
                            <span class="pa_nota" id="pm_rango"></span>
                          </div>
                          <div id="pm_aviso"></div>
                          <div class="pa_uso_kpis" id="pm_kpis"></div>

                          <div class="pm_caja">
                            <div class="pm_titulo">Conexiones a la base <span class="pa_nota" id="pm_sub_conexiones"></span></div>
                            <div class="pm_leyenda">
                              <span><i class="pm_llave" style="background-color: #257de0;"></i> Abiertas</span>
                              <span><i class="pm_llave" style="background-color: #dc3c3d;"></i> <i class="fa fa-exclamation-triangle" style="color: #dc3c3d;"></i> Fallidas</span>
                            </div>
                            <div class="pm_grafica" id="pm_g_conexiones"></div>
                          </div>
                          <div class="pm_caja">
                            <div class="pm_titulo">Conexiones abiertas al mismo tiempo <span class="pa_nota" id="pm_sub_pico"></span></div>
                            <div class="pm_grafica" id="pm_g_pico"></div>
                          </div>
                          <div class="pm_caja">
                            <div class="pm_titulo">Tiempo esperando a la base <span class="pa_nota">segundos sumados de todas las consultas, por intervalo</span></div>
                            <div class="pm_grafica" id="pm_g_tiempo"></div>
                          </div>
                          <details class="pa_uso_detalle" id="pm_tabla_serie"><summary>Ver las gráficas como tabla</summary></details>

                          <h4 class="pm_h">Módulos que más cargan a la base</h4>
                          <p class="pa_nota">Ordenado por tiempo esperando a la base. Clic en un encabezado para ordenar por esa columna. <i>Automáticas</i>: peticiones que una pantalla repite sola (notificaciones, chat).</p>
                          <div class="pm_tabla" id="pm_modulos"></div>

                          <h4 class="pm_h">Consultas que más pesan</h4>
                          <p class="pa_nota">Huella: el SQL sin valores (cada <b>?</b> es un dato). Solo se guardan, por petición, las 3 que más tardan, las lentas y las que se repiten 10 veces o más.</p>
                          <div class="pm_tabla" id="pm_consultas"></div>

                          <h4 class="pm_h">Usuarios que más consultas generan</h4>
                          <div class="pm_tabla" id="pm_usuarios"></div>

                          <h4 class="pm_h">En vivo <small class="pa_nota">conexiones abiertas ahora del usuario de la base</small></h4>
                          <div class="pm_filtros">
                            <button type="button" class="btn btn-secondary btn-sm" id="pm_vivo_ver"><i class="fa fa-plug"></i> Ver conexiones abiertas</button>
                            <label class="pm_auto"><input type="checkbox" id="pm_vivo_auto"> Cada 15 segundos</label>
                            <span class="pa_nota" id="pm_vivo_hora"></span>
                          </div>
                          <div id="pm_vivo"></div>

                          <h4 class="pm_h">Ajustes del monitor</h4>
                          <p class="pa_nota" id="pm_carpeta"></p>
                          <form class="pa_seccion" id="pa_tab_monitor" data-seccion="monitor"></form>
                          <div class="pm_tooltip" id="pm_tooltip" role="status" style="display: none;"></div>
                        </div>

                        <!-- Errores: registro de errores de todo el sistema con la ruta del usuario (config/errores_registro.php,
                             modelos/ErroresSistema.php, scripts/panel_errores.js) -->
                        <div class="tab-pane fade" id="pa_tab_errores_vista" role="tabpanel">
                          <div class="pm_filtros">
                            <div class="btn-group btn-group-sm" role="group" id="pe_periodos" aria-label="Periodo">
                              <button type="button" class="btn btn-outline-secondary" data-periodo="24h">24 horas</button>
                              <button type="button" class="btn btn-outline-secondary active" data-periodo="7d">7 días</button>
                              <button type="button" class="btn btn-outline-secondary" data-periodo="30d">30 días</button>
                              <button type="button" class="btn btn-outline-secondary" data-periodo="90d">90 días</button>
                            </div>
                            <select class="form-control form-control-sm pe_select" id="pe_estado" aria-label="Estado">
                              <option value="pendientes">Pendientes</option>
                              <option value="todos">Todos</option>
                              <option value="resuelto">Resueltos</option>
                              <option value="ignorado">Ignorados</option>
                            </select>
                            <select class="form-control form-control-sm pe_select" id="pe_origen" aria-label="Origen">
                              <option value="todos">Servidor y navegador</option>
                              <option value="servidor">Solo servidor</option>
                              <option value="navegador">Solo navegador</option>
                            </select>
                            <label class="pm_auto"><input type="checkbox" id="pe_sin_avisos" checked> Sin avisos</label>
                            <input type="search" class="form-control form-control-sm pe_buscar" id="pe_busqueda" maxlength="100" placeholder="Buscar en mensaje o archivo" aria-label="Buscar">
                            <button type="button" class="btn btn-secondary btn-sm" id="pe_actualizar"><i class="fa fa-refresh"></i> Actualizar</button>
                            <span class="pa_nota" id="pe_hora"></span>
                          </div>
                          <div id="pe_aviso"></div>
                          <div class="pa_uso_kpis" id="pe_kpis"></div>
                          <div id="pe_lista"></div>
                          <div id="pe_detalle" style="display: none;"></div>

                          <h4 class="pm_h">Ajustes del registro</h4>
                          <p class="pa_nota" id="pe_carpeta"></p>
                          <form class="pa_seccion" id="pa_tab_errores" data-seccion="errores"></form>
                        </div>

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
    <script type="text/javascript" src="scripts/panel_errores.js?v=<?php echo (int)@filemtime(__DIR__.'/scripts/panel_errores.js'); ?>"></script>
    <script src="build/js/custom.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
