function init()
{
  //Llegó aquí porque su sesión se cerró por inactividad (config/politicas.php)
  if (/[?&]motivo=inactividad(&|$)/.test(location.search)) {
    $(function () { bootbox.alert("Su sesión se cerró por inactividad. Vuelva a iniciar sesión."); });
  }

  //alert("entra");
//   location.href ="https://pgmanage.host/susp.php";
}


function login()
{
    //alert("entra");

    var logina = $("#logina").val();
    var clavea = $("#clavea").val();

    //alert(logina);
    //alert(clavea);

         $.post("ajax/usuario.php?op=verificar",
            {"logina":logina,"clavea":clavea},
            function(data)
        {
            try {
                data = JSON.parse(data);
            } catch (e) {
                bootbox.alert("No se pudo conectar con el servidor. Intenta de nuevo en unos minutos.");
                return;
            }

            //Bloqueo por intentos fallidos o sistema en mantenimiento (ajax/usuario.php): no se inicia sesión
            if (data && data.bloqueo)
            {
                bootbox.alert($("<div>").text(data.message || "No se pudo iniciar sesión.").html());
                return;
            }

            if (data && data.error)
            {
                bootbox.alert("No se pudo conectar con el servidor. Intenta de nuevo en unos minutos.");
                return;
            }

           // alert(data);
           //Contraseña incorrecta: el servidor responde null y abajo se avisa (antes esta línea fallaba y no se avisaba)
           var idusuario = data ? data.idusuario : null;
           //alert(idusuario);


            if (data!=null)
            {
                $(location).attr("href","welcomeUser.php");

                // if (idusuario>=15 && idusuario<=21) {

                //     $(location).attr("href","op.php");
                // }else{
                //     if (idusuario==22) {
                //         $(location).attr("href","almacen_pt.php");
                //     }else{
                //         $(location).attr("href","list_pedidos.php");
                //     }
                     
                // }
                
               
                                
            }
            else
            {
                if (data==null) {

                    bootbox.alert("Usuario y/o Password incorrectos");
                    
                }
                
            }
        });
}



init();

    /*$("#frmAcceso").on('submit',function(e)
    {
        e.preventDefault();
        var logina=$("#logina").val();
        var clavea=$("#clavea").val();

        alert(logina);

        $.post("ajax/usuario.php?op=verificar",
            {"logina":logina,"clavea":clavea},
            function(data)
        {
            if (data!="null")
            {
                $(location).attr("href","../sale_product.php");            
            }
            else
            {
                bootbox.alert("Usuario y/o Password incorrectos");
            }
        });
    })*/