<?php
//Usuarios y contraseñas: tabla de SOLO CONSULTA para el nivel administrador (administrador del sistema y developer).
//Reemplaza a la vista de accesos (accesos.php) en el perfil de administrador; esa vista ahora es solo de developers.
//No tiene ninguna operación de edición. Las contraseñas de los developers solo las ve otro developer.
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
if (accesos_menu()->es_admin_sistema($_SESSION['idusuario']))
{
  $viendo_developer=accesos_menu()->es_developer($_SESSION['idusuario']);
  $rspta=accesos_menu()->listar_claves_usuarios();
?>
                  <div class="x_title">
                    <h2><i class="fa fa-users"></i> Usuarios y contraseñas <small>solo consulta</small></h2>
                    <div class="clearfix"></div>
                  </div>

                  <!-- data-hj-suppress: Hotjar no graba los usuarios y contraseñas de esta vista -->
                  <div class="x_content" data-hj-suppress>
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
      //Un administrador no ve la contraseña de un developer (está por encima de él)
      $oculta=$reg->categoria_clave==Accesos::CATEGORIA_DEVELOPER && !$viendo_developer;
      $clave=$oculta ? '<span style="color: #999;"><i class="fa fa-lock"></i> Solo visible para developers</span>'
        : '<code style="color: #2A3F54; background: none;">'.htmlspecialchars((string)$reg->clave).'</code>';
      $buscar=mb_strtolower($nombre.' '.$reg->puesto.' '.$reg->login.' '.$reg->categoria.' '.$reg->lugar, 'UTF-8');

      echo '<tr data-estatus="'.($activo ? 1 : 0).'" data-buscar="'.htmlspecialchars($buscar).'">
              <td>'.(int)$reg->idusuario.'</td>
              <td>'.htmlspecialchars($nombre).'</td>
              <td>'.htmlspecialchars((string)$reg->puesto).'</td>
              <td>'.htmlspecialchars((string)$reg->categoria).'</td>
              <td>'.htmlspecialchars((string)$reg->lugar).'</td>
              <td><b>'.htmlspecialchars((string)$reg->login).'</b></td>
              <td>'.$clave.'</td>
              <td>'.($activo ? '<span class="badge" style="background-color: #2E7D32; color: #fff;">Activo</span>'
                : '<span class="badge" style="background-color: #757575; color: #fff;">Inactivo</span>').'</td>
            </tr>';
    }
  if ($filas==0) {
    echo '<tr><td colspan="8" style="text-align: center; color: #999;">Sin usuarios</td></tr>';
  }
?>
                        </tbody>
                      </table>
                    </div>
                    <p style="color: #73879C; font-size: 12px;" id="conteo_claves"></p>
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

    <script type="text/javascript">
      //Filtro en la página: la tabla ya viene completa del servidor (no hay peticiones AJAX ni edición)
      function filtrar_claves() {
        var texto = ($("#filtro_claves").val() || "").toLowerCase().trim();
        var estatus = $("#filtro_estatus").val();
        var visibles = 0, total = 0;
        $("#tbl_claves tbody tr[data-estatus]").each(function () {
          total++;
          var fila = $(this);
          //attr y no data: data() convierte textos que parecen números o JSON
          var ok = (estatus === "" || fila.attr("data-estatus") === estatus)
            && (texto === "" || (fila.attr("data-buscar") || "").indexOf(texto) !== -1);
          fila.toggle(ok);
          if (ok) visibles++;
        });
        $("#conteo_claves").text("Mostrando " + visibles + " de " + total + " usuarios.");
      }
      $(filtrar_claves);
    </script>
    <!-- Custom Theme Scripts -->
    <script src="build/js/custom.min.js"></script>

  </body>
</html>

<?php
}
ob_end_flush();
?>
