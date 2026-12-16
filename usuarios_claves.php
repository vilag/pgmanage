<?php
//Usuarios y contraseñas: tabla de SOLO CONSULTA para el nivel administrador (administrador del sistema y developer).
//Reemplaza a la vista de accesos (accesos.php) en el perfil de administrador; esa vista ahora es solo de developers.
//No tiene ninguna operación de edición. Los usuarios developer no aparecen (Accesos::listar_usuarios_consulta).
//Las contraseñas NO vienen en la página: el botón Ver de cada fila pide la contraseña del administrador y
//ajax/usuarios_claves.php devuelve solo esa (Accesos::ver_clave_usuario, con límite de intentos y bitácora).
//Exportar a Excel también pide la contraseña; el servidor manda la lista con contraseñas, el navegador arma el archivo
//con SheetJS y cada exportación queda en el historial (tabla exportacion_usuarios, sql/2026_12_08_exportacion_usuarios.sql).
//Activamos el almacenamiento en el buffer
ob_start();
session_start();

if (!isset($_SESSION["nombre"]))
{
  header("Location: login.php");
}
else
{
//Token CSRF de la página: ajax/usuarios_claves.php lo exige en cada petición
if (empty($_SESSION['claves_csrf'])) {
  $_SESSION['claves_csrf']=bin2hex(random_bytes(32));
}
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
if (accesos_menu()->es_admin_sistema($_SESSION['idusuario']))
{
  $rspta=accesos_menu()->listar_usuarios_consulta();
?>
                  <div class="x_title">
                    <h2><i class="fa fa-users"></i> Usuarios y contraseñas <small>solo consulta</small></h2>
                    <button type="button" class="btn btn-secondary btn-sm pull-right" id="btn_historial_export"><i class="fa fa-history"></i> Historial de exportaciones</button>
                    <button type="button" class="btn btn-dark btn-sm pull-right" id="btn_exportar_usuarios"><i class="fa fa-file-excel-o"></i> Exportar a Excel</button>
                    <div class="clearfix"></div>
                  </div>

                  <!-- data-hj-suppress: Hotjar no graba los usuarios y contraseñas de esta vista -->
                  <div class="x_content" data-hj-suppress id="usuarios_claves" data-csrf="<?php echo htmlspecialchars($_SESSION['claves_csrf'], ENT_QUOTES, 'UTF-8'); ?>">
                    <p style="color: #73879C; font-size: 12px;">
                      <i class="fa fa-lock"></i> Las contraseñas están ocultas. Para ver una, use el botón <b>Ver</b> y escriba su propia contraseña;
                      cada consulta queda registrada. Exportar a Excel (con contraseñas) también pide su contraseña y queda en el historial.
                    </p>
                    <div class="row" style="margin-bottom: 10px;">
                      <div class="col-md-4 col-sm-12">
                        <label>Buscar</label>
                        <input type="text" class="form-control" id="filtro_claves" placeholder="Nombre, puesto, usuario o categoría" onkeyup="filtrar_claves();">
                      </div>
                      <div class="col-md-3 col-sm-12">
                        <label>Estatus</label>
                        <select class="form-control" id="filtro_estatus" onchange="filtrar_claves();">
                          <option value="">Todos</option>
                          <option value="1" selected>Activos</option>
                          <option value="0">Inactivos</option>
                        </select>
                      </div>
                      <div class="col-md-3 col-sm-12">
                        <label>Sesión</label>
                        <select class="form-control" id="filtro_sesion" onchange="filtrar_claves();">
                          <option value="">Todas</option>
                          <option value="1">Con sesión activa</option>
                          <option value="0">Sin sesión</option>
                        </select>
                      </div>
                    </div>

                    <div style="overflow-x: auto;">
                      <table class="table table-hover table-sm" id="tbl_claves">
                        <thead>
                          <tr>
                            <th>ID</th>
                            <th>Nombre</th>
                            <th>Puesto</th>
                            <th>Categoría</th>
                            <th>Lugar</th>
                            <th>Usuario</th>
                            <th>Contraseña</th>
                            <th>Estatus</th>
                            <th>Sesión</th>
                          </tr>
                        </thead>
                        <tbody>
<?php
  $filas=0;
  while ($rspta && $reg = $rspta->fetch_object())
    {
      $filas++;
      $activo=(string)$reg->estatus=='1';
      $nombre=trim(implode(' ', array_filter(array($reg->nombre, $reg->apellido_p, $reg->apellido_m), 'strlen')));
      //Solo la máscara y el botón: la contraseña se pide al servidor al pulsar Ver.
      //Ancho mínimo para que la tabla no se mueva al mostrar una contraseña
      $clave='<span class="clave_texto" style="font-family: monospace; color: #2A3F54; margin-right: 8px; display: inline-block; min-width: 9em;">••••••••</span>'
        .'<button type="button" class="btn btn-secondary btn-sm btn_ver_clave" style="margin: 0;" data-idusuario="'.(int)$reg->idusuario.'"'
        .' data-nombre="'.htmlspecialchars($nombre.' ('.$reg->login.')').'"><i class="fa fa-eye"></i> Ver</button>';
      $buscar=mb_strtolower($nombre.' '.$reg->puesto.' '.$reg->login.' '.$reg->categoria.' '.$reg->lugar, 'UTF-8');

      echo '<tr data-estatus="'.($activo ? 1 : 0).'" data-id="'.(int)$reg->idusuario.'" data-buscar="'.htmlspecialchars($buscar).'">
              <td>'.(int)$reg->idusuario.'</td>
              <td>'.htmlspecialchars($nombre).'</td>
              <td>'.htmlspecialchars((string)$reg->puesto).'</td>
              <td>'.htmlspecialchars((string)$reg->categoria).'</td>
              <td>'.htmlspecialchars((string)$reg->lugar).'</td>
              <td><b>'.htmlspecialchars((string)$reg->login).'</b></td>
              <td style="white-space: nowrap;">'.$clave.'</td>
              <td>'.($activo ? '<span class="badge" style="background-color: #2E7D32; color: #fff;">Activo</span>'
                : '<span class="badge" style="background-color: #757575; color: #fff;">Inactivo</span>').'</td>
              <td class="col_sesion" style="white-space: nowrap;"><span style="color: #999;">…</span></td>
            </tr>';
    }
  if ($filas==0) {
    echo '<tr><td colspan="9" style="text-align: center; color: #999;">Sin usuarios</td></tr>';
  }
?>
                        </tbody>
                      </table>
                    </div>
                    <p style="color: #73879C; font-size: 12px;">
                      <span id="conteo_claves"></span>
                      <span id="resumen_sesiones"></span>
                    </p>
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

    <!-- Historial de exportaciones (solo consulta) -->
    <div class="modal fade" tabindex="-1" role="dialog" aria-hidden="true" id="modal_historial_export">
      <div class="modal-dialog modal-lg">
        <div class="modal-content" data-hj-suppress>
          <div class="modal-header">
            <h4 class="modal-title" style="font-size: 17px;"><i class="fa fa-history"></i> Historial de exportaciones</h4>
            <button type="button" class="close" data-dismiss="modal"><span aria-hidden="true">×</span></button>
          </div>
          <div class="modal-body" style="overflow: auto; max-height: 550px;">
            <p style="color: #73879C; font-size: 12px;">Últimas 200 exportaciones de la lista de usuarios. Los registros no se pueden editar ni borrar desde el sistema.</p>
            <table class="table table-sm" id="tbl_historial_export" style="font-size: 12px;">
              <thead>
                <tr><th>Fecha</th><th>Exportó</th><th>Usuarios exportados</th><th>IP</th></tr>
              </thead>
              <tbody></tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- Confirmación con la contraseña del administrador antes de mostrar una contraseña o exportar -->
    <div class="modal fade" tabindex="-1" role="dialog" aria-hidden="true" id="modal_ver_clave">
      <div class="modal-dialog modal-sm">
        <div class="modal-content" data-hj-suppress>
          <form id="form_ver_clave" autocomplete="off">
            <div class="modal-header">
              <h4 class="modal-title" style="font-size: 17px;"><i class="fa fa-lock"></i> Confirme su contraseña</h4>
              <button type="button" class="close" data-dismiss="modal"><span aria-hidden="true">×</span></button>
            </div>
            <div class="modal-body">
              <p style="font-size: 12px; color: #73879C;" id="ver_clave_motivo"></p>
              <input type="password" class="form-control" id="ver_clave_admin" autocomplete="new-password" placeholder="Su contraseña">
              <div id="ver_clave_error" style="display: none; color: #C62828; font-size: 12px; margin-top: 8px;"></div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancelar</button>
              <button type="submit" class="btn btn-dark" id="btn_confirmar_ver_clave"></button>
            </div>
          </form>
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
    <!-- SheetJS para Exportar a Excel (la misma versión que op.php, productos.php y reportes.php). Esta página maneja
         contraseñas: integrity hace que el navegador solo ejecute exactamente este archivo; si el CDN lo cambiara, no se
         carga y Exportar avisa sin pedir nada al servidor. Si se cambia de versión, recalcular el hash (sha384). -->
    <script src="https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js"
      integrity="sha384-EnyY0/GSHQGSxSgMwaIPzSESbqoOLSexfnSMN2AP+39Ckmn92stwABZynq1JyzdT" crossorigin="anonymous"></script>

    <script type="text/javascript">
      //Filtro en la página: la tabla ya viene completa del servidor (sin las contraseñas)
      function filtrar_claves() {
        var texto = ($("#filtro_claves").val() || "").toLowerCase().trim();
        var estatus = $("#filtro_estatus").val();
        var sesion = $("#filtro_sesion").val();
        var visibles = 0, total = 0;
        $("#tbl_claves tbody tr[data-estatus]").each(function () {
          total++;
          var fila = $(this);
          //attr y no data: data() convierte textos que parecen números o JSON
          var ok = (estatus === "" || fila.attr("data-estatus") === estatus)
            && (sesion === "" || (fila.attr("data-sesion") || "0") === sesion)
            && (texto === "" || (fila.attr("data-buscar") || "").indexOf(texto) !== -1);
          fila.toggle(ok);
          if (ok) visibles++;
        });
        $("#conteo_claves").text("Mostrando " + visibles + " de " + total + " usuarios.");
      }
      $(filtrar_claves);

      //Ver una contraseña o exportar: cada vez se pide la contraseña del administrador (ajax/usuarios_claves.php).
      //Lo que responde el servidor se pinta con text(), nunca como HTML. Ocultar la vuelve a quitar de la página.
      var ver_clave_boton = null;   //fila cuya contraseña se pidió (modo "ver")
      var modo_clave = "";          //"ver" o "exportar"

      //Petición POST con el token CSRF. En un error HTTP (403, 401...) la respuesta JSON viene en el xhr.
      function pedir_claves(op, datos, listo) {
        $.ajax({
          url: "ajax/usuarios_claves.php?op=" + op,
          type: "POST",
          dataType: "json",
          headers: { "X-CSRF-Token": $("#usuarios_claves").attr("data-csrf") },
          data: datos
        }).always(function (r, estado) {
          if (estado !== "success") {
            r = (r && r.responseJSON) ? r.responseJSON : { ok: false, message: "No se pudo consultar. Intente de nuevo." };
          }
          listo(r || { ok: false, message: "No se pudo consultar." });
        });
      }

      function pedir_contrasena(modo, motivo, boton_texto) {
        modo_clave = modo;
        $("#ver_clave_motivo").text(motivo);
        $("#btn_confirmar_ver_clave").text(boton_texto).prop("disabled", false);
        $("#ver_clave_admin").val("");
        $("#ver_clave_error").hide().text("");
        $("#modal_ver_clave").modal("show");
      }

      $(document).on("click", ".btn_ver_clave", function () {
        var boton = $(this);
        if (boton.data("visible")) {
          ocultar_clave(boton);
          return;
        }
        ver_clave_boton = boton;
        pedir_contrasena("ver", "Para ver la contraseña de " + boton.attr("data-nombre") + " escriba su propia contraseña.", "Ver contraseña");
      });

      $("#btn_exportar_usuarios").on("click", function () {
        //Sin la librería de Excel no se pide nada al servidor: así no queda en el historial una exportación sin archivo
        if (typeof XLSX === "undefined") {
          alert("No se pudo cargar la librería de Excel. Revise su conexión a internet y recargue la página.");
          return;
        }
        pedir_contrasena("exportar", "Para exportar la lista de usuarios con sus contraseñas escriba su propia contraseña. La exportación queda en el historial.", "Exportar");
      });

      $("#modal_ver_clave").on("shown.bs.modal", function () {
        $("#ver_clave_admin").trigger("focus");
      }).on("hidden.bs.modal", function () {
        $("#ver_clave_admin").val("");
      });

      $("#form_ver_clave").on("submit", function (e) {
        e.preventDefault();
        var clave = $("#ver_clave_admin").val();
        var modo = modo_clave;
        var boton = ver_clave_boton;
        if (modo === "ver" && !boton) return;
        if (clave === "") {
          $("#ver_clave_error").text("Escriba su contraseña.").show();
          return;
        }
        $("#btn_confirmar_ver_clave").prop("disabled", true);
        var datos = modo === "ver" ? { idusuario: boton.attr("data-idusuario"), clave: clave } : { clave: clave };
        pedir_claves(modo, datos, function (r) {
          $("#btn_confirmar_ver_clave").prop("disabled", false);
          $("#ver_clave_admin").val("");
          if (!r.ok) {
            $("#ver_clave_error").text(r.message ? r.message : "No se pudo consultar.").show();
            $("#ver_clave_admin").trigger("focus");
            return;
          }
          if (modo === "ver") {
            boton.closest("td").find(".clave_texto").text(r.clave);
            boton.data("visible", true).html('<i class="fa fa-eye-slash"></i> Ocultar');
          } else {
            try {
              descargar_excel(r.usuarios || []);
            } catch (err) {
              //El servidor ya la registró en el historial: se avisa en lugar de dejar la ventana abierta sin explicación
              $("#ver_clave_error").text("La exportación quedó registrada, pero no se pudo generar el archivo. Intente de nuevo.").show();
              return;
            }
          }
          $("#modal_ver_clave").modal("hide");
        });
      });

      //Excel con SheetJS (la misma librería que op.php, productos.php y reportes.php). Todas las celdas van como texto:
      //una contraseña como "00123" no se convierte en número.
      function descargar_excel(usuarios) {
        var filas = [["ID", "Nombre", "Puesto", "Categoría", "Lugar", "Usuario", "Contraseña", "Estatus"]];
        for (var i = 0; i < usuarios.length; i++) {
          var u = usuarios[i];
          filas.push([String(u.id), u.nombre, u.puesto, u.categoria, u.lugar, u.usuario, u.clave, u.estatus]);
        }
        var hoja = XLSX.utils.aoa_to_sheet(filas);
        hoja["!cols"] = [{ wch: 6 }, { wch: 32 }, { wch: 26 }, { wch: 24 }, { wch: 16 }, { wch: 18 }, { wch: 18 }, { wch: 10 }];
        var libro = XLSX.utils.book_new();
        XLSX.utils.book_append_sheet(libro, hoja, "Usuarios");
        var hoy = new Date();
        var fecha = hoy.getFullYear() + "-" + ("0" + (hoy.getMonth() + 1)).slice(-2) + "-" + ("0" + hoy.getDate()).slice(-2);
        XLSX.writeFile(libro, "Usuarios_" + fecha + ".xlsx");
      }

      $("#btn_historial_export").on("click", function () {
        var cuerpo = $("#tbl_historial_export tbody");
        cuerpo.empty().append($("<tr>").append($("<td colspan='4' style='text-align: center; color: #999;'>").text("Cargando...")));
        $("#modal_historial_export").modal("show");
        pedir_claves("historial", {}, function (r) {
          cuerpo.empty();
          if (!r.ok) {
            cuerpo.append($("<tr>").append($("<td colspan='4' style='text-align: center; color: #C62828;'>").text(r.message || "No se pudo consultar.")));
            return;
          }
          if (!r.filas || r.filas.length === 0) {
            cuerpo.append($("<tr>").append($("<td colspan='4' style='text-align: center; color: #999;'>").text("Sin exportaciones registradas")));
            return;
          }
          $.each(r.filas, function (i, f) {
            cuerpo.append($("<tr>")
              .append($("<td style='white-space: nowrap;'>").text(f.fecha))
              .append($("<td>").text(f.nombre + " (" + f.usuario + ")"))
              .append($("<td>").text(f.num_usuarios))
              .append($("<td>").text(f.ip)));
          });
        });
      });

      //Columna "Sesión" en tiempo real: se pregunta a ajax/sesiones_estado.php cada 20 s, solo mientras la pestaña está
      //visible (al volver a ella se actualiza enseguida). Esa petición no abre la base ni cuenta como actividad.
      var SESIONES_CADA_MS = 20000;
      var sesiones_pidiendo = false;

      function texto_hace(seg) {
        if (seg < 60) return "hace menos de 1 min";
        var min = Math.floor(seg / 60);
        if (min < 60) return "hace " + min + " min";
        var h = Math.floor(min / 60);
        if (h < 24) return "hace " + h + " h";
        var d = Math.floor(h / 24);
        return "hace " + d + (d == 1 ? " día" : " días");
      }

      function pintar_sesiones(r) {
        var activas = 0;
        $("#tbl_claves tbody tr[data-id]").each(function () {
          var fila = $(this);
          var p = r.usuarios[fila.attr("data-id")];
          var celda = fila.find(".col_sesion").empty();
          var activa = !!(p && p.activa);
          fila.attr("data-sesion", activa ? "1" : "0");
          if (activa) {
            activas++;
            //Azul con punto: distinto del verde "Activo" de la columna Estatus
            celda.append($("<span class='badge' style='background-color: #0277BD; color: #fff;'>").text("● Activa"));
          } else {
            celda.append($("<span class='badge' style='background-color: #BDBDBD; color: #fff;'>").text("Sin sesión"));
          }
          if (p && p.ultima) {
            celda.append($("<small style='color: #999; margin-left: 6px;'>").text((activa ? "" : "última: ") + texto_hace(Math.max(0, r.ahora - p.ultima)))
              .attr("title", "Última actividad: " + new Date(p.ultima * 1000).toLocaleString()));
          }
        });
        $("#resumen_sesiones").text("· " + activas + (activas == 1 ? " usuario" : " usuarios") + " con sesión activa. Se actualiza cada "
          + (SESIONES_CADA_MS / 1000) + " s; una sesión sin actividad por " + r.ventana_min + " min deja de estar activa.");
        filtrar_claves();
      }

      function consultar_sesiones() {
        if (sesiones_pidiendo || document.hidden) return;
        sesiones_pidiendo = true;
        $.ajax({ url: "ajax/sesiones_estado.php", type: "GET", dataType: "json", cache: false }).always(function (r, estado) {
          sesiones_pidiendo = false;
          if (estado === "success" && r && r.ok) {
            pintar_sesiones(r);
            return;
          }
          var xhr = r, datos = (xhr && xhr.responseJSON) ? xhr.responseJSON : null;
          //La sesión de quien consulta caducó: al inicio de sesión, como cualquier otra pantalla
          if (xhr && xhr.status === 401) {
            location.href = "login.php" + (datos && datos.motivo === "inactividad" ? "?motivo=inactividad" : "");
            return;
          }
          $("#resumen_sesiones").text("· " + (datos && datos.message ? datos.message : "No se pudo consultar las sesiones; se reintentará."));
        });
      }

      if ($("#tbl_claves").length) {
        consultar_sesiones();
        setInterval(consultar_sesiones, SESIONES_CADA_MS);
        document.addEventListener("visibilitychange", function () {
          if (!document.hidden) consultar_sesiones();
        });
      }

      function ocultar_clave(boton) {
        boton.closest("td").find(".clave_texto").text("••••••••");
        boton.data("visible", false).html('<i class="fa fa-eye"></i> Ver');
      }
    </script>
    <!-- Custom Theme Scripts -->
    <script src="build/js/custom.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
