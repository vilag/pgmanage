//Panel de administración del sistema (panel_admin.php). Todas las peticiones van a ajax/panel_admin.php por POST,
//con el token CSRF de la página. Los datos del servidor se pintan con textContent o .value, nunca como HTML.
//Al cerrar el panel o al caducar la verificación se borran de la página los valores cargados.
(function () {
  "use strict";

  var raiz = document.getElementById("panel_admin");
  if (!raiz) return;

  var csrf = raiz.getAttribute("data-csrf");
  var datos = null;          //respuesta de "leer"
  var reloj = null;
  var restante = 0;

  var MOTIVOS = {
    falta: "No existe config/entorno_admin.php.",
    invalido: "config/entorno_admin.php tiene un error y no se pudo leer.",
    llave: "llave_cifrado no es válida: deben ser 32 bytes en base64.",
    codigo: "codigo_inscripcion debe tener al menos 16 caracteres.",
    openssl: "PHP de este servidor no tiene OpenSSL con AES-256-GCM."
  };
  var ACCIONES = {
    acceso: "Entró al panel", acceso_fallido: "Intento fallido de entrada", bloqueo: "Panel bloqueado",
    inscripcion_totp: "Configuró su código de verificación", inscripcion_fallida: "Intento fallido al configurar código",
    reinscripcion_totp: "Volvió a configurar su código (el anterior era de otro servidor)",
    cambio: "Cambio", cerrar: "Cerró el panel"
  };
  var NOMBRES_EXTRA = { menu_nuevo_global: "Menú del sistema para todos", flujos_ajustes: "Ajustes de Flujos" };

  function el(id) { return document.getElementById(id); }

  function crear(etiqueta, clase, texto) {
    var e = document.createElement(etiqueta);
    if (clase) e.className = clase;
    if (texto !== undefined && texto !== null) e.textContent = texto;
    return e;
  }

  //automatica: petición que la pantalla repite sola (Monitor BD); con X-Sondeo no cuenta como actividad de la sesión
  function peticion(op, campos, automatica) {
    var cuerpo = Object.keys(campos || {}).map(function (k) {
      return encodeURIComponent(k) + "=" + encodeURIComponent(campos[k]);
    }).join("&");
    var encabezados = {
      "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
      "X-Requested-With": "XMLHttpRequest",
      "X-CSRF-Token": csrf
    };
    if (automatica) encabezados["X-Sondeo"] = "1";
    return fetch("ajax/panel_admin.php?op=" + encodeURIComponent(op), {
      method: "POST",
      credentials: "same-origin",
      headers: encabezados,
      body: cuerpo
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, message: "Respuesta no válida del servidor (" + r.status + ")." }; })
        .then(function (d) { d._estado = r.status; return d; });
    }, function () {
      return { ok: false, message: "Sin conexión con el servidor." };
    }).then(function (d) {
      if (d._estado == 401 && !d.verificar) {
        //La sesión del sistema terminó; si fue por inactividad (config/politicas.php) el login lo explica
        location.href = d.motivo == "inactividad" ? "login.php?motivo=inactividad" : "login.php";
      } else if (d.verificar) {
        bloquear(d.message);
      } else if (d.recargar) {
        alert(d.message);
        location.reload();
      }
      return d;
    });
  }

  // ===================== Verificación =====================

  var TARJETAS = ["pa_cargando", "pa_sin_configurar", "pa_form_inscripcion", "pa_form_confirmar", "pa_form_entrar"];

  function mostrarTarjeta(id) {
    el("pa_verificacion").style.display = "";
    el("pa_contenido").style.display = "none";
    TARJETAS.forEach(function (t) { el(t).style.display = t == id ? "" : "none"; });
    var primero = el(id).querySelector("input");
    if (primero) primero.focus();
  }

  function error(id, texto) { el(id).textContent = texto || ""; }

  function ocupado(form, si) {
    Array.prototype.forEach.call(form.querySelectorAll("button, input"), function (b) { b.disabled = si; });
  }

  function iniciar() {
    peticion("estado").then(function (r) {
      if (!r.ok) {
        el("pa_cargando").querySelector("p").textContent = r.message || "No se pudo abrir el panel.";
        return;
      }
      Array.prototype.forEach.call(document.querySelectorAll(".pa_min_inactivo"), function (s) { s.textContent = r.minutos_inactivo; });
      if (!r.configurado) {
        el("pa_motivo_config").textContent = MOTIVOS[r.motivo] || "Configuración incompleta.";
        el("pa_sug_llave").textContent = r.sugeridos.llave_cifrado;
        el("pa_sug_codigo").textContent = r.sugeridos.codigo_inscripcion;
        mostrarTarjeta("pa_sin_configurar");
      } else if (!r.inscrito || r.reinscribir) {
        mostrarInscripcion(r.reinscribir);
      } else if (r.restante > 0) {
        entrar();
      } else {
        mostrarTarjeta("pa_form_entrar");
      }
    });
  }

  //reinscribir: ya tenía código, pero se configuró con la llave de otro servidor (base copiada de producción)
  function mostrarInscripcion(reinscribir) {
    el("pa_ins_titulo").lastChild.textContent = reinscribir ? " Vuelva a configurar su código de verificación" : " Configure su código de verificación";
    el("pa_ins_nota").style.display = reinscribir ? "none" : "";
    el("pa_ins_reinscribir").style.display = reinscribir ? "" : "none";
    mostrarTarjeta("pa_form_inscripcion");
  }

  el("pa_form_inscripcion").addEventListener("submit", function (e) {
    e.preventDefault();
    var form = this;
    error("pa_ins_error", "");
    ocupado(form, true);
    peticion("iniciar_inscripcion", { clave: el("pa_ins_clave").value, codigo_instalacion: el("pa_ins_instalacion").value }).then(function (r) {
      ocupado(form, false);
      el("pa_ins_clave").value = "";
      el("pa_ins_instalacion").value = "";
      if (!r.ok) { error("pa_ins_error", r.message); return; }
      el("pa_secreto").textContent = r.secreto;
      el("pa_uri").textContent = r.uri;
      el("pa_conf_emisor").textContent = r.emisor || "";
      mostrarTarjeta("pa_form_confirmar");
    });
  });

  el("pa_form_confirmar").addEventListener("submit", function (e) {
    e.preventDefault();
    var form = this;
    error("pa_conf_error", "");
    ocupado(form, true);
    peticion("confirmar_inscripcion", { codigo: el("pa_conf_codigo").value }).then(function (r) {
      ocupado(form, false);
      el("pa_conf_codigo").value = "";
      if (!r.ok) {
        error("pa_conf_error", r.message);
        //Si el tiempo terminó hay que empezar de nuevo
        if (/terminó/.test(r.message || "")) { error("pa_ins_error", r.message); iniciar(); }
        return;
      }
      el("pa_secreto").textContent = "";
      el("pa_uri").textContent = "";
      csrf = r.csrf;
      entrar();
    });
  });

  el("pa_form_entrar").addEventListener("submit", function (e) {
    e.preventDefault();
    var form = this;
    error("pa_entrar_error", "");
    ocupado(form, true);
    peticion("autenticar", { clave: el("pa_clave").value, codigo: el("pa_codigo").value }).then(function (r) {
      ocupado(form, false);
      el("pa_clave").value = "";
      el("pa_codigo").value = "";
      if (r.reinscribir) { mostrarInscripcion(true); return; }
      if (!r.ok) { error("pa_entrar_error", r.message); el("pa_clave").focus(); return; }
      csrf = r.csrf;
      entrar();
    });
  });

  //Cierra el panel en la página: borra lo cargado y vuelve a pedir la verificación
  function bloquear(mensaje) {
    clearInterval(reloj);
    datos = null;
    ["pa_tab_soporte", "pa_tab_mantenimiento", "pa_tab_login", "pa_tab_pedidos", "pa_tab_monitor", "pa_tab_errores"].forEach(function (id) { el(id).innerHTML = ""; });
    limpiarMonitor();
    if (window.panelErrores) window.panelErrores.limpiar();
    el("pa_tab_flujos").reset();
    el("pa_tbl_bitacora").innerHTML = "";
    el("pa_menu_estado").textContent = "";
    mostrarTarjeta("pa_form_entrar");
    error("pa_entrar_error", mensaje || "");
  }

  // ===================== Contenido =====================

  function entrar() {
    peticion("leer").then(function (r) {
      if (!r.ok) {
        if (!r.verificar) { mostrarTarjeta("pa_form_entrar"); error("pa_entrar_error", r.message); }
        return;
      }
      datos = r;
      el("pa_verificacion").style.display = "none";
      el("pa_contenido").style.display = "";
      pintarMenu();
      ["soporte", "mantenimiento", "login", "pedidos", "monitor", "errores"].forEach(pintarSeccion);
      pintarFlujos();
      contar(r.restante);
      if (window.panelErrores) window.panelErrores.alEntrar();
    });
  }

  //Minutos que le quedan a la verificación; cada petición correcta los renueva
  function contar(minutos) {
    restante = minutos;
    el("pa_restante").textContent = restante;
    clearInterval(reloj);
    reloj = setInterval(function () {
      restante--;
      el("pa_restante").textContent = Math.max(0, restante);
      if (restante <= 0) bloquear("El panel se cerró por inactividad. Verifique su identidad de nuevo.");
    }, 60000);
  }

  //Cada petición verificada renueva el tiempo; el servidor dice cuántos minutos quedan
  function renovar(r) {
    if (r && r.restante) contar(r.restante);
  }

  function pintarMenu() {
    var m = datos.menu || { valor: 0 };
    var nuevo = m.valor == 1;
    el("pa_menu_estado").textContent = "Actualmente: menú " + (nuevo ? "NUEVO" : "ANTERIOR") + " para todos" +
      (m.fecha ? " (cambiado " + m.fecha + (m.quien ? " por " + m.quien : "") + ")." : ".");
    el("pa_menu_cambiar").textContent = nuevo ? "Volver al menú anterior para todos" : "Activar el menú nuevo para todos";
    el("pa_menu_cambiar").setAttribute("data-valor", nuevo ? "0" : "1");
  }

  el("pa_menu_cambiar").addEventListener("click", function () {
    var valor = this.getAttribute("data-valor");
    if (!confirm(valor == "1" ? "Se activará el MENÚ NUEVO para TODOS los usuarios. ¿Continuar?" : "Se regresará al MENÚ ANTERIOR a TODOS los usuarios. ¿Continuar?")) return;
    var boton = this;
    boton.disabled = true;
    el("pa_menu_msg").textContent = "";
    peticion("menu_global", { menu_nuevo: valor }).then(function (r) {
      boton.disabled = false;
      if (!r.ok) { el("pa_menu_msg").textContent = r.message || "No se pudo cambiar."; return; }
      renovar(r);
      datos.menu = r.menu;
      pintarMenu();
      el("pa_menu_msg").textContent = "Guardado.";
    });
  });

  //Arma los campos de una sección a partir de las definiciones del servidor (config/ajustes_sistema.php)
  function pintarSeccion(seccion) {
    var form = el("pa_tab_" + seccion);
    form.innerHTML = "";
    var claves = Object.keys(datos.definiciones).filter(function (k) { return datos.definiciones[k].seccion == seccion; });

    if (seccion == "mantenimiento") {
      var activo = datos.ajustes.mantenimiento_activo == 1;
      var aviso = crear("div", activo ? "pa_aviso_critico" : "pa_nota");
      aviso.appendChild(crear("span", "pa_estado " + (activo ? "si" : "no"), activo ? "ACTIVO" : "Inactivo"));
      aviso.appendChild(document.createTextNode(activo
        ? " Solo los developers pueden usar el sistema en este momento."
        : " El sistema está disponible para todos."));
      form.appendChild(aviso);
    }

    if (seccion == "pedidos") {
      var nueva = datos.ajustes.pedido_nuevo_activo == 1;
      var nota = crear("div", "pa_nota");
      nota.style.marginBottom = "12px";
      nota.appendChild(crear("span", "pa_estado " + (nueva ? "no" : "si"), nueva ? "Captura nueva" : "Captura anterior"));
      nota.appendChild(document.createTextNode(nueva
        ? " Al dar clic en Pedidos > Nuevo o al abrir la captura anterior, cada usuario ve el aviso y elige entre la captura nueva y la anterior."
        : " Los usuarios capturan en sale_product.php; solo los developers ven la captura nueva."));
      form.appendChild(nota);
      var probar = crear("a", "", "Abrir la captura nueva");
      probar.href = "pedido_captura.php";
      probar.target = "_blank";
      probar.rel = "noopener";
      var p = crear("p", "pa_nota");
      p.appendChild(probar);
      p.appendChild(document.createTextNode(" · ver docs/pedido_captura.md antes de activarla"));
      form.appendChild(p);
      //Cuántos usuarios usan cada captura: solo con la nueva activa para todos (es cuando aparece el aviso)
      if (nueva) {
        var uso = crear("div", "pa_uso");
        form.appendChild(uso);
        cargarUso(uso);
      }
    }

    claves.forEach(function (k) {
      var d = datos.definiciones[k];
      var valor = datos.ajustes[k];
      var grupo = crear("div", "form-group");
      var campo;
      if (d.tipo == "bool") {
        var label = crear("label", "");
        campo = crear("input");
        campo.type = "checkbox";
        campo.checked = valor == 1;
        label.appendChild(campo);
        label.appendChild(document.createTextNode(" "));
        label.appendChild(crear("b", "", d.etiqueta));
        grupo.className = "checkbox";
        grupo.appendChild(label);
      } else {
        grupo.appendChild(crear("label", "titulo", d.etiqueta));
        if (d.tipo == "entero") {
          campo = crear("input", "form-control");
          campo.type = "number";
          campo.min = d.min;
          campo.max = d.max;
          campo.step = 1;
          campo.style.maxWidth = "140px";
          campo.value = valor;
        } else {
          campo = crear("textarea", "form-control");
          campo.rows = 3;
          campo.maxLength = d.max;
          campo.value = valor;
        }
        grupo.appendChild(campo);
      }
      campo.setAttribute("data-clave", k);
      if (d.ayuda) grupo.appendChild(crear("span", "pa_ayuda", d.ayuda));
      form.appendChild(grupo);
    });

    //pa_msg es fijo (para encontrarlo); pa_error / pa_ok solo cambian el color
    form.appendChild(crear("div", "pa_msg pa_error"));
    var boton = crear("button", "btn btn-dark");
    boton.type = "submit";
    boton.innerHTML = '<i class="fa fa-save"></i> Guardar';
    form.appendChild(boton);
  }

  // ===================== Uso de las capturas de pedidos =====================
  //Elección de cada usuario en el aviso de Pedidos > Nuevo y pedidos guardados con cada captura desde la activación
  //(ajax/panel_admin.php?op=uso_pedidos, modelos/PedidoCapturaUso.php). Sin developers.

  function tarjetaUso(etiqueta, valor, detalle) {
    var t = crear("div", "pa_kpi");
    t.appendChild(crear("span", "pa_kpi_etq", etiqueta));
    t.appendChild(crear("span", "pa_kpi_val", String(valor)));
    t.appendChild(crear("span", "pa_kpi_det", detalle));
    return t;
  }

  function plural(n, palabra) { return n + " " + palabra + (n == 1 ? "" : "s"); }
  function fechaCorta(f) { return f ? String(f).slice(0, 16) : ""; }

  function cargarUso(caja) {
    caja.innerHTML = "";
    var cabeza = crear("div", "pa_uso_cabeza");
    cabeza.appendChild(crear("label", "titulo", "Uso de las capturas"));
    var actualizar = crear("button", "btn btn-secondary btn-sm");
    actualizar.type = "button";
    actualizar.innerHTML = '<i class="fa fa-refresh"></i> Actualizar';
    actualizar.addEventListener("click", function () { cargarUso(caja); });
    cabeza.appendChild(actualizar);
    caja.appendChild(cabeza);
    var estado = crear("p", "pa_nota", "Cargando...");
    caja.appendChild(estado);

    peticion("uso_pedidos").then(function (r) {
      if (!document.body.contains(caja)) return;
      if (!r.ok) {
        estado.className = "pa_error";
        estado.textContent = r.message || "No se pudo cargar el uso.";
        return;
      }
      renovar(r);
      caja.removeChild(estado);
      if (r.falta_sql) {
        caja.appendChild(crear("div", "pa_aviso_critico",
          "Falta ejecutar sql/2026_12_15_pedido_captura_uso.sql en esta base: sin esas tablas no se registra qué captura usa cada usuario."));
        pintarComentarios(caja, r.comentarios);
        return;
      }
      var t = r.totales;
      var fila = crear("div", "pa_uso_kpis");
      var usuarios = function (n) { return n == 1 ? "usuario" : "usuarios"; };
      fila.appendChild(tarjetaUso("Eligen la nueva", t.eligen_nueva, usuarios(t.eligen_nueva) + ", por su última elección"));
      fila.appendChild(tarjetaUso("Eligen la anterior", t.eligen_anterior, usuarios(t.eligen_anterior) + ", por su última elección"));
      fila.appendChild(tarjetaUso("Guardaron en la nueva", t.usuarios_nueva, usuarios(t.usuarios_nueva) + " · " + plural(t.pedidos_nueva, "pedido")));
      fila.appendChild(tarjetaUso("Guardaron en la anterior", t.usuarios_anterior, usuarios(t.usuarios_anterior) + " · " + plural(t.pedidos_anterior, "pedido")));
      caja.appendChild(fila);
      caja.appendChild(crear("span", "pa_ayuda",
        "Elección: lo último que eligió cada usuario en el aviso (Pedidos > Nuevo o al abrir la captura anterior) o en \"Usar la captura anterior\". " +
        "Pedidos: guardados desde la activación" + (r.desde ? " (" + fechaCorta(r.desde) + ")" : "") + "; quien usó las dos cuenta en ambas. " +
        "No incluye developers."));

      var detalle = crear("details", "pa_uso_detalle");
      detalle.appendChild(crear("summary", "", "Ver por usuario (" + r.usuarios.length + ")"));
      if (!r.usuarios.length) {
        detalle.appendChild(crear("p", "pa_nota", "Aún no hay registros: aparecen cuando los usuarios eligen en el aviso o guardan pedidos."));
      } else {
        var envoltura = crear("div", "");
        envoltura.style.overflowX = "auto";
        var tabla = crear("table", "table table-sm pa_tbl_uso");
        var cab = crear("tr");
        ["Usuario", "Lugar", "Eligió", "Elecciones (nueva / anterior)", "Pedidos (nueva / anterior)", "Último uso"]
          .forEach(function (c, i) { cab.appendChild(crear("th", i == 3 || i == 4 ? "num" : "", c)); });
        var thead = crear("thead");
        thead.appendChild(cab);
        tabla.appendChild(thead);
        var cuerpo = crear("tbody");
        r.usuarios.forEach(function (u) {
          var tr = crear("tr");
          tr.appendChild(crear("td", "", u.nombre + (u.login ? " (" + u.login + ")" : "")));
          tr.appendChild(crear("td", "", u.lugar));
          tr.appendChild(crear("td", "", u.eleccion == "nueva" ? "Nueva" : u.eleccion == "anterior" ? "Anterior" : "Sin elegir"));
          tr.appendChild(crear("td", "num", u.veces_nueva + " / " + u.veces_anterior));
          tr.appendChild(crear("td", "num", u.pedidos_nueva + " / " + u.pedidos_anterior));
          var ultimo = [u.fecha_eleccion, u.ultimo_pedido].filter(Boolean).sort().pop();
          tr.appendChild(crear("td", "", fechaCorta(ultimo)));
          cuerpo.appendChild(tr);
        });
        tabla.appendChild(cuerpo);
        envoltura.appendChild(tabla);
        detalle.appendChild(envoltura);
      }
      caja.appendChild(detalle);
      pintarComentarios(caja, r.comentarios);
    });
  }

  //Comentarios y sugerencias que dejan los usuarios en la confirmación del pedido (los 200 más recientes)
  function pintarComentarios(caja, lista) {
    caja.appendChild(crear("label", "titulo pa_coment_titulo", "Comentarios y sugerencias"));
    if (lista === null || lista === undefined) {
      caja.appendChild(crear("div", "pa_aviso_critico",
        "Falta ejecutar sql/2026_12_17_pedido_captura_comentario.sql en esta base: sin esa tabla los usuarios no pueden enviar comentarios."));
      return;
    }
    if (!lista.length) {
      caja.appendChild(crear("p", "pa_nota", "Aún no hay comentarios: los usuarios los escriben al terminar de guardar un pedido en la captura nueva."));
      return;
    }
    var envoltura = crear("div", "");
    envoltura.style.overflowX = "auto";
    var tabla = crear("table", "table table-sm pa_tbl_uso");
    var cab = crear("tr");
    ["Fecha", "Usuario", "Pedido", "Comentario"].forEach(function (c) { cab.appendChild(crear("th", "", c)); });
    var thead = crear("thead");
    thead.appendChild(cab);
    tabla.appendChild(thead);
    var cuerpo = crear("tbody");
    lista.forEach(function (c) {
      var tr = crear("tr");
      tr.appendChild(crear("td", "pa_coment_fecha", fechaCorta(c.fecha)));
      tr.appendChild(crear("td", "", c.nombre + (c.login ? " (" + c.login + ")" : "") + (c.lugar ? " · " + c.lugar : "")));
      var pedido = crear("td", "");
      //Sin número de control: el pedido ya no está en pg_pedidos
      if (c.idpedido && c.no_control) {
        var a = crear("a", "", "Control " + c.no_control + (c.no_pedido ? " / Pedido " + c.no_pedido : ""));
        a.href = "list_pedidos.php?pedido=" + encodeURIComponent(c.idpedido);
        a.target = "_blank";
        a.rel = "noopener";
        pedido.appendChild(a);
      }
      tr.appendChild(pedido);
      tr.appendChild(crear("td", "pa_coment_texto", c.comentario));
      cuerpo.appendChild(tr);
    });
    tabla.appendChild(cuerpo);
    envoltura.appendChild(tabla);
    caja.appendChild(envoltura);
  }

  //Guardar una sección: solo los campos que cambiaron, todos juntos (o todos o ninguno)
  ["soporte", "mantenimiento", "login", "pedidos", "monitor", "errores"].forEach(function (seccion) {
    el("pa_tab_" + seccion).addEventListener("submit", function (e) {
      e.preventDefault();
      var form = this;
      var cambios = {};
      Array.prototype.forEach.call(form.querySelectorAll("[data-clave]"), function (c) {
        var k = c.getAttribute("data-clave");
        var v = c.type == "checkbox" ? (c.checked ? "1" : "0") : c.value;
        if (String(datos.ajustes[k]) !== v) cambios[k] = v;
      });
      var msg = form.querySelector(".pa_msg");
      msg.className = "pa_msg pa_error";
      if (!Object.keys(cambios).length) { msg.textContent = "No hay cambios."; return; }
      if (cambios.mantenimiento_activo === "1" &&
          !confirm("Se activará el MODO MANTENIMIENTO: todos los usuarios que no sean developers quedarán fuera del sistema de inmediato.\n\n¿Continuar?")) return;
      if (cambios.soporte_activo === "0" && !confirm("Los usuarios dejarán de ver el botón de soporte. ¿Continuar?")) return;
      if (cambios.pedido_nuevo_activo === "1" &&
          !confirm("TODOS los usuarios verán el aviso de la nueva versión al dar clic en Pedidos > Nuevo o al abrir la captura anterior, y podrán elegir entre la captura nueva y la anterior.\n\n¿Continuar?")) return;
      if (cambios.pedido_nuevo_activo === "0" &&
          !confirm("Se quita el aviso: todos los usuarios regresarán a la captura anterior (sale_product.php). ¿Continuar?")) return;
      msg.textContent = "";
      ocupado(form, true);
      peticion("guardar", { cambios: JSON.stringify(cambios) }).then(function (r) {
        ocupado(form, false);
        if (!r.ok) { msg.textContent = r.message || "No se pudo guardar."; return; }
        renovar(r);
        datos.ajustes = r.ajustes;
        pintarSeccion(seccion);
        var ok = form.querySelector(".pa_msg");
        ok.className = "pa_msg pa_ok";
        ok.textContent = "Guardado. Aplica desde la siguiente petición de cada usuario.";
      });
    });
  });

  function pintarFlujos() {
    var f = datos.flujos;
    el("pa_flujos_inactivo").style.display = f.activo ? "none" : "";
    el("pa_flujos_campos").style.display = f.activo ? "" : "none";
    if (!f.activo) return;
    var form = el("pa_tab_flujos");
    var a = f.ajustes;
    ["captura", "interfaz", "capturas_pantalla", "nocturna"].forEach(function (n) { form.elements[n].checked = !!a[n]; });
    ["muestreo", "max_mb_dia", "dias_conservar"].forEach(function (n) { form.elements[n].value = a[n]; });
    form.elements.excluir_usuarios.value = (a.excluir_usuarios || []).join(", ");
    el("pa_flujos_carpeta").textContent = "Carpeta de eventos: " + (f.carpeta || "");
  }

  el("pa_tab_flujos").addEventListener("submit", function (e) {
    e.preventDefault();
    var form = this;
    var campos = {};
    ["captura", "interfaz", "capturas_pantalla", "nocturna"].forEach(function (n) { campos[n] = form.elements[n].checked ? "1" : ""; });
    ["muestreo", "max_mb_dia", "dias_conservar", "excluir_usuarios"].forEach(function (n) { campos[n] = form.elements[n].value; });
    var msg = form.querySelector(".pa_msg");
    msg.className = "pa_msg pa_error";
    msg.textContent = "";
    ocupado(form, true);
    peticion("guardar_flujos", campos).then(function (r) {
      ocupado(form, false);
      if (!r.ok) { msg.textContent = r.message || "No se pudo guardar."; return; }
      renovar(r);
      datos.flujos.ajustes = r.ajustes;
      pintarFlujos();
      msg.className = "pa_msg pa_ok";
      msg.textContent = "Guardado.";
    });
  });

  // ===================== Monitor BD =====================
  //Resúmenes de config/monitor_bd.php (ajax/panel_admin.php?op=monitor_resumen y monitor_vivo). Para no sumar carga:
  //se consulta al abrir la pestaña o con Actualizar; lo automático es opcional, solo corre con la pestaña a la vista y
  //no renueva la verificación del panel (se cierra a los 15 min igual).
  //Serie: [inicio, conexiones, fallidas, pico simultáneas, consultas, ms en la base, ms conectando] por intervalo.

  var SVG = "http://www.w3.org/2000/svg";
  var COLOR = { serie: "#257de0", critico: "#dc3c3d", rejilla: "#e7e7e7", eje: "#c2c2c2" };
  var monitor = { periodo: "1h", datos: null, cargando: false, auto: null, vivoAuto: null,
    orden: { modulos: "ms_bd", consultas: "ms_total" } };

  function fmt(n, decimales) {
    var d = decimales || 0;
    return Number(n || 0).toLocaleString("es-MX", { minimumFractionDigits: d, maximumFractionDigits: d });
  }
  function fmtCorto(v) {
    if (v >= 1000000) return fmt(v / 1000000, v % 1000000 ? 1 : 0) + " M";
    if (v >= 1000) return fmt(v / 1000, v % 1000 ? 1 : 0) + " mil";
    return fmt(v, v % 1 ? 1 : 0);
  }
  function tiempo(ms) {
    if (ms >= 100000) return fmt(ms / 1000) + " s";
    if (ms >= 1000) return fmt(ms / 1000, 1) + " s";
    return fmt(ms, ms > 0 && ms < 10 ? 1 : 0) + " ms";
  }
  //Hora de Guadalajara con el desfase que manda el servidor, sin depender de la zona del navegador
  function hora(ts, conFecha) {
    var d = new Date((ts + (monitor.datos ? monitor.datos.desfase : 0)) * 1000);
    var p = function (x) { return (x < 10 ? "0" : "") + x; };
    var h = p(d.getUTCHours()) + ":" + p(d.getUTCMinutes());
    return conFecha ? p(d.getUTCDate()) + "/" + p(d.getUTCMonth() + 1) + " " + h : h;
  }
  function conFecha() { return monitor.datos && (monitor.datos.periodo == "24h" || monitor.datos.periodo == "7d"); }

  function monitorVisible() {
    return el("pa_contenido").style.display != "none" && el("pa_tab_monitor_bd").classList.contains("active") &&
      document.visibilityState == "visible";
  }

  function limpiarMonitor() {
    clearInterval(monitor.auto);
    clearInterval(monitor.vivoAuto);
    monitor.auto = monitor.vivoAuto = null;
    monitor.datos = null;
    el("pm_auto").checked = false;
    el("pm_vivo_auto").checked = false;
    ["pm_aviso", "pm_kpis", "pm_g_conexiones", "pm_g_pico", "pm_g_tiempo", "pm_modulos", "pm_consultas", "pm_usuarios", "pm_vivo"]
      .forEach(function (id) { el(id).innerHTML = ""; });
    ["pm_rango", "pm_sub_conexiones", "pm_sub_pico", "pm_vivo_hora", "pm_carpeta"].forEach(function (id) { el(id).textContent = ""; });
    var tablaSerie = el("pm_tabla_serie");
    while (tablaSerie.childNodes.length > 1) tablaSerie.removeChild(tablaSerie.lastChild);
    el("pm_tooltip").style.display = "none";
  }

  function cargarMonitor(automatica) {
    if (monitor.cargando) return;
    monitor.cargando = true;
    if (!automatica) el("pm_rango").textContent = "Cargando...";
    peticion("monitor_resumen", { periodo: monitor.periodo, auto: automatica ? "1" : "0" }, automatica).then(function (r) {
      monitor.cargando = false;
      if (!r.ok) { if (!r.verificar) el("pm_rango").textContent = r.message || "No se pudo cargar el monitor."; return; }
      renovar(r);
      monitor.datos = r;
      pintarMonitor();
    });
  }

  function pintarMonitor() {
    var r = monitor.datos;
    if (!r) return;
    var t = r.totales;
    var nombres = { 60: "1 minuto", 300: "5 minutos", 900: "15 minutos", 3600: "1 hora" };
    el("pm_rango").textContent = "Del " + hora(r.desde, true) + " a las " + hora(r.hasta) + " · barras de " +
      (nombres[r.cubeta] || r.cubeta + " s") + " · consultado a las " + hora(r.hasta);

    //Avisos: monitor apagado, sin datos, fallas de conexión
    var aviso = el("pm_aviso");
    aviso.innerHTML = "";
    if (!r.activo) {
      aviso.appendChild(crear("div", "pa_aviso_critico", "El monitor está apagado: no se están midiendo las peticiones. Actívelo abajo, en Ajustes del monitor."));
    } else if (!r.horas_con_datos) {
      aviso.appendChild(crear("p", "pa_nota", "Aún no hay datos en este periodo. Se registran al terminar cada petición que usa la base."));
    }
    if (r.errores_conexion.length) {
      var caja = crear("div", "pa_aviso_critico");
      var titulo = crear("b");
      titulo.appendChild(crear("i", "fa fa-exclamation-triangle"));
      titulo.appendChild(document.createTextNode(" Fallas al conectar a la base en este periodo"));
      caja.appendChild(titulo);
      var lista = crear("ul");
      lista.style.margin = "4px 0 0";
      r.errores_conexion.forEach(function (e) {
        lista.appendChild(crear("li", "", e.texto + " (código " + e.codigo + "): " + fmt(e.veces) + (e.veces == 1 ? " vez" : " veces")));
      });
      caja.appendChild(lista);
      aviso.appendChild(caja);
    }

    //Indicadores
    var kpis = el("pm_kpis");
    kpis.innerHTML = "";
    var minutos = Math.max(1, (r.hasta - r.desde) / 60);
    var peticiones = Math.max(1, t.peticiones);
    var limiteTexto = r.limites.max_user_connections ? "límite del usuario: " + r.limites.max_user_connections
      : (r.limites.max_connections ? "límite del servidor: " + r.limites.max_connections : "");
    kpis.appendChild(tarjetaUso("Conexiones", fmt(t.peticiones), fmt(t.peticiones / minutos, 1) + " por minuto en promedio"));
    kpis.appendChild(tarjetaUso("Pico al mismo tiempo", fmt(t.pico),
      (t.pico ? "a las " + hora(t.pico_hora, conFecha()) : "sin conexiones") + (limiteTexto ? " · " + limiteTexto : "")));
    var fallidas = tarjetaUso("Conexiones fallidas", fmt(t.fallidas), t.fallidas ? "vea el aviso de arriba" : "ninguna");
    if (t.fallidas) fallidas.className += " critico";
    kpis.appendChild(fallidas);
    kpis.appendChild(tarjetaUso("Consultas", fmtCorto(t.consultas), fmt(t.consultas / peticiones, 1) + " por petición en promedio"));
    kpis.appendChild(tarjetaUso("Tiempo en la base", tiempo(t.ms_bd), fmt(t.ms_bd / peticiones) + " ms por petición en promedio"));
    kpis.appendChild(tarjetaUso("Consultas lentas", fmt(t.lentas), "de " + fmt(r.lenta_ms) + " ms o más"));
    kpis.appendChild(tarjetaUso("Conectar", fmt(t.ms_conexion / peticiones) + " ms", "en promedio, antes de la primera consulta"));
    kpis.appendChild(tarjetaUso("Automáticas", fmt(t.automaticas), Math.round(t.automaticas * 100 / peticiones) + "% de las peticiones se repiten solas"));

    el("pm_sub_conexiones").textContent = "una por cada petición que usa la base, por intervalo";
    el("pm_sub_pico").textContent = "máximo de cada intervalo" + (limiteTexto ? " · " + limiteTexto : "");
    pintarGraficas();
    pintarTablaSerie();
    pintarModulos();
    pintarConsultas();
    pintarUsuarios();
    el("pm_carpeta").textContent = "Los datos ocupan " + fmt(r.carpeta_kb) + " KB en la carpeta temporal del servidor. " +
      "Una petición medida agrega una línea al terminar; el monitor no consulta la base para medir.";
  }

  function pintarGraficas() {
    var r = monitor.datos;
    if (!r) return;
    var limite = r.limites.max_user_connections || r.limites.max_connections || 0;
    grafica(el("pm_g_conexiones"), {
      tipo: "barras", total: function (s) { return s[1]; },
      capas: [{ valor: function (s) { return s[1] - s[2]; }, color: COLOR.serie },
              { valor: function (s) { return s[2]; }, color: COLOR.critico }]
    });
    grafica(el("pm_g_pico"), { tipo: "linea", total: function (s) { return s[3]; }, referencia: limite });
    grafica(el("pm_g_tiempo"), {
      tipo: "barras", decimal: true, total: function (s) { return s[5] / 1000; },
      capas: [{ valor: function (s) { return s[5] / 1000; }, color: COLOR.serie }]
    });
  }

  //Escala "redonda" del eje vertical: 0 .. tope en 3-5 pasos. entero: conteos (nunca pasos de 0.5).
  //decimales: los que necesita el paso para que las etiquetas no se repitan (0.02, 0.04...).
  function escala(maximo, entero) {
    if (maximo <= 0) return { tope: 1, pasos: [0, 1], decimales: 0 };
    var bruto = maximo / 4;
    var magnitud = Math.pow(10, Math.floor(Math.log(bruto) / Math.LN10));
    var n = bruto / magnitud;
    var paso = (n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10) * magnitud;
    if (entero) paso = Math.max(1, Math.round(paso));
    var decimales = Math.max(0, Math.min(4, Math.ceil(-Math.log(paso) / Math.LN10 - 1e-9)));
    var tope = Math.ceil(maximo / paso - 1e-9) * paso;
    var pasos = [];
    for (var i = 0; i * paso <= tope + paso / 2; i++) pasos.push(Number((i * paso).toFixed(decimales)));
    return { tope: tope, pasos: pasos, decimales: decimales };
  }

  function nodo(etiqueta, atributos, padre) {
    var e = document.createElementNS(SVG, etiqueta);
    Object.keys(atributos).forEach(function (k) { e.setAttribute(k, atributos[k]); });
    if (padre) padre.appendChild(e);
    return e;
  }

  function grafica(contenedor, o) {
    var serie = monitor.datos.serie;
    contenedor.innerHTML = "";
    var ancho = Math.max(320, contenedor.clientWidth || 900);
    var alto = 150;
    var m = { izq: 48, der: 10, arr: 10, abj: 22 };
    var w = ancho - m.izq - m.der;
    var h = alto - m.arr - m.abj;
    var n = serie.length;
    var paso = w / n;
    var maximo = 0;
    serie.forEach(function (s) { maximo = Math.max(maximo, o.total(s)); });
    //La línea del límite solo se dibuja si el pico se le acerca; si no, aplastaría la gráfica (el límite va en el título)
    var conReferencia = o.referencia && maximo >= o.referencia * 0.5;
    var esc = escala(conReferencia ? Math.max(maximo, o.referencia) : maximo, !o.decimal);
    var y = function (v) { return m.arr + h - v / esc.tope * h; };

    var svg = nodo("svg", { viewBox: "0 0 " + ancho + " " + alto, height: alto, tabindex: 0, role: "img",
      "aria-label": "Gráfica por intervalo. Use las flechas para recorrerla; los mismos datos están en la tabla de abajo." });
    esc.pasos.forEach(function (v) {
      nodo("line", { x1: m.izq, x2: ancho - m.der, y1: y(v), y2: y(v), stroke: v ? COLOR.rejilla : COLOR.eje, "stroke-width": 1 }, svg);
      var etiqueta = nodo("text", { x: m.izq - 6, y: y(v) + 4, "text-anchor": "end" }, svg);
      etiqueta.textContent = v >= 1000 ? fmtCorto(v) : fmt(v, esc.decimales);
    });
    //Etiquetas de tiempo en horas redondas (:00, :15, :30...), separadas al menos ~80 px
    var cubeta = monitor.datos.cubeta;
    var intervalo = [300, 600, 900, 1800, 3600, 7200, 10800, 21600, 43200, 86400].filter(function (s) {
      return s >= cubeta && s / cubeta * paso >= 80;
    })[0] || 86400;
    serie.forEach(function (s, i) {
      if ((s[0] + monitor.datos.desfase) % intervalo) return;
      var tx = nodo("text", { x: m.izq + i * paso, y: alto - 6, "text-anchor": "middle" }, svg);
      tx.textContent = hora(s[0], conFecha() && intervalo >= 21600);
    });

    if (o.tipo == "barras") {
      var hueco = paso >= 5 ? 2 : paso >= 3 ? 1 : 0;
      var anchoBarra = Math.max(1, paso - hueco);
      serie.forEach(function (s, i) {
        var base = y(0);
        o.capas.forEach(function (c, j) {
          var v = c.valor(s);
          if (v <= 0) return;
          var alturaBarra = Math.max(1, v / esc.tope * h);
          //Separación de 1 px entre la parte abierta y la fallida
          var sep = j > 0 ? Math.min(1, alturaBarra / 2) : 0;
          nodo("rect", { x: m.izq + i * paso + hueco / 2, y: base - alturaBarra, width: anchoBarra,
            height: Math.max(1, alturaBarra - sep), rx: Math.min(2, anchoBarra / 2), fill: c.color }, svg);
          base -= alturaBarra;
        });
      });
    } else {
      var puntos = serie.map(function (s, i) { return [m.izq + (i + 0.5) * paso, y(o.total(s))]; });
      var d = puntos.map(function (p, i) { return (i ? "L" : "M") + p[0].toFixed(1) + " " + p[1].toFixed(1); }).join(" ");
      nodo("path", { d: d + " L" + puntos[n - 1][0].toFixed(1) + " " + y(0) + " L" + puntos[0][0].toFixed(1) + " " + y(0) + " Z",
        fill: COLOR.serie, "fill-opacity": 0.1, stroke: "none" }, svg);
      nodo("path", { d: d, fill: "none", stroke: COLOR.serie, "stroke-width": 2, "stroke-linejoin": "round" }, svg);
      if (conReferencia) {
        nodo("line", { x1: m.izq, x2: ancho - m.der, y1: y(o.referencia), y2: y(o.referencia), stroke: COLOR.critico,
          "stroke-width": 1.5, "stroke-dasharray": "5 4" }, svg);
        var lt = nodo("text", { x: ancho - m.der, y: y(o.referencia) - 4, "text-anchor": "end" }, svg);
        lt.textContent = "límite " + fmt(o.referencia);
      }
    }

    //Capa para el cursor: línea vertical y tooltip con todos los datos del intervalo
    var guia = nodo("line", { y1: m.arr, y2: m.arr + h, stroke: "#191919", "stroke-opacity": 0.35, "stroke-width": 1, visibility: "hidden" }, svg);
    var zona = nodo("rect", { x: m.izq, y: 0, width: w, height: alto, fill: "transparent" }, svg);
    var actual = -1;
    function mostrar(i, cx, cy) {
      actual = Math.max(0, Math.min(n - 1, i));
      var gx = m.izq + (actual + 0.5) * paso;
      guia.setAttribute("x1", gx);
      guia.setAttribute("x2", gx);
      guia.setAttribute("visibility", "visible");
      if (cx === undefined) {
        var caja = svg.getBoundingClientRect();
        cx = caja.left + gx * caja.width / ancho;
        cy = caja.top + m.arr;
      }
      tooltip(serie[actual], cx, cy);
    }
    function ocultar() { guia.setAttribute("visibility", "hidden"); el("pm_tooltip").style.display = "none"; }
    zona.addEventListener("pointermove", function (e) {
      var caja = svg.getBoundingClientRect();
      var x = (e.clientX - caja.left) * ancho / caja.width;
      mostrar(Math.floor((x - m.izq) / paso), e.clientX, e.clientY);
    });
    zona.addEventListener("pointerleave", ocultar);
    svg.addEventListener("blur", ocultar);
    svg.addEventListener("keydown", function (e) {
      if (e.key != "ArrowLeft" && e.key != "ArrowRight") return;
      e.preventDefault();
      mostrar(actual < 0 ? n - 1 : actual + (e.key == "ArrowRight" ? 1 : -1));
    });
    contenedor.appendChild(svg);
  }

  function tooltip(s, x, y) {
    var r = monitor.datos;
    var t = el("pm_tooltip");
    t.innerHTML = "";
    t.appendChild(crear("div", "t", hora(s[0], conFecha()) + " a " + hora(s[0] + r.cubeta)));
    var filas = [["Conexiones", fmt(s[1])], ["Fallidas", fmt(s[2])], ["Pico al mismo tiempo", fmt(s[3])],
      ["Consultas", fmt(s[4])], ["Tiempo en la base", tiempo(s[5])], ["Conectar (promedio)", s[1] ? fmt(s[6] / s[1]) + " ms" : "-"]];
    filas.forEach(function (f) {
      if (f[0] == "Fallidas" && !s[2]) return;
      var fila = crear("div", "f");
      fila.appendChild(crear("span", "", f[0]));
      fila.appendChild(crear("b", "", f[1]));
      if (f[0] == "Fallidas") fila.style.color = "#A32020";
      t.appendChild(fila);
    });
    t.style.display = "";
    var izq = x + 14;
    if (izq + t.offsetWidth > window.innerWidth - 8) izq = x - t.offsetWidth - 14;
    t.style.left = Math.max(8, izq) + "px";
    t.style.top = Math.max(8, Math.min(y - 10, window.innerHeight - t.offsetHeight - 8)) + "px";
  }

  //Tabla de la serie (intervalos con datos), para leer las gráficas sin el cursor
  function pintarTablaSerie() {
    var caja = el("pm_tabla_serie");
    while (caja.childNodes.length > 1) caja.removeChild(caja.lastChild);
    var filas = monitor.datos.serie.filter(function (s) { return s[1] > 0; }).map(function (s) {
      return { ts: s[0], conexiones: s[1], fallidas: s[2], pico: s[3], consultas: s[4], ms_bd: s[5] };
    });
    var envoltura = crear("div", "pm_tabla");
    tabla(envoltura, [
      { t: "Intervalo", k: "ts", celda: function (f) { return hora(f.ts, conFecha()); } },
      { t: "Conexiones", k: "conexiones", num: true },
      { t: "Fallidas", k: "fallidas", num: true },
      { t: "Pico al mismo tiempo", k: "pico", num: true },
      { t: "Consultas", k: "consultas", num: true },
      { t: "Tiempo en la base", k: "ms_bd", num: true, celda: function (f) { return tiempo(f.ms_bd); } }
    ], filas, null, "Sin peticiones en el periodo.");
    caja.appendChild(envoltura);
  }

  //Tabla genérica. columnas: {t: título, k: clave, num, celda(fila) -> texto o nodo}. orden: clave que manda; al dar
  //clic en un encabezado se llama alOrdenar(clave).
  function tabla(caja, columnas, filas, orden, vacio, alOrdenar) {
    caja.innerHTML = "";
    if (orden) {
      filas = filas.slice().sort(function (a, b) {
        var x = a[orden], y = b[orden];
        return typeof x == "string" ? String(x).localeCompare(String(y)) : (y || 0) - (x || 0);
      });
    }
    var t = crear("table", "table table-sm table-hover");
    var cabeza = crear("tr");
    columnas.forEach(function (c) {
      var th = crear("th", (c.num ? "num " : "") + (orden && c.k == orden ? "orden" : ""), c.t);
      if (c.ayuda) th.title = c.ayuda;
      if (alOrdenar && c.k) {
        th.className += " ordenable";
        th.addEventListener("click", function () { alOrdenar(c.k); });
      }
      cabeza.appendChild(th);
    });
    var thead = crear("thead");
    thead.appendChild(cabeza);
    t.appendChild(thead);
    var cuerpo = crear("tbody");
    filas.forEach(function (f) {
      var tr = crear("tr");
      columnas.forEach(function (c) {
        var td = crear("td", c.clase || (c.num ? "num" : ""));
        var v = c.celda ? c.celda(f) : fmt(f[c.k]);
        if (v instanceof Node) td.appendChild(v); else td.textContent = v;
        tr.appendChild(td);
      });
      cuerpo.appendChild(tr);
    });
    if (!filas.length) {
      var tr = crear("tr");
      var td = crear("td", "pa_nota", vacio || "Sin datos.");
      td.colSpan = columnas.length;
      tr.appendChild(td);
      cuerpo.appendChild(tr);
    }
    t.appendChild(cuerpo);
    caja.appendChild(t);
  }

  //Valor con una barrita proporcional al mayor de la columna
  function conBarra(texto, valor, maximo) {
    var s = crear("span", "", texto);
    var b = crear("span", "pm_barra");
    b.style.width = Math.max(2, Math.round(70 * (maximo ? valor / maximo : 0))) + "px";
    var cont = crear("span");
    cont.appendChild(s);
    cont.appendChild(b);
    return cont;
  }

  function senal(contenedor, clase, texto, ayuda) {
    var s = crear("span", "pm_senal " + clase, texto);
    if (ayuda) s.title = ayuda;
    contenedor.appendChild(s);
  }

  function nombreModulo(archivo, op) {
    var c = crear("span");
    c.appendChild(document.createTextNode(archivo));
    if (op) c.appendChild(crear("span", "pm_op", op));
    return c;
  }

  function pintarModulos() {
    var r = monitor.datos;
    var filas = r.modulos.map(function (x) {
      var f = Object.assign({}, x);
      f.prom_consultas = x.consultas / Math.max(1, x.peticiones);
      f.bd_peticion = x.ms_bd / Math.max(1, x.peticiones);
      f.prom_ms = x.ms_peticion / Math.max(1, x.peticiones);
      return f;
    });
    var maxBd = filas.reduce(function (a, f) { return Math.max(a, f.ms_bd); }, 0);
    var totalBd = Math.max(1, r.totales.ms_bd);
    tabla(el("pm_modulos"), [
      { t: "Módulo", k: "archivo", celda: function (f) { return nombreModulo(f.archivo, f.op); } },
      { t: "Peticiones", k: "peticiones", num: true },
      { t: "Consultas", k: "consultas", num: true },
      { t: "Consultas por petición", k: "prom_consultas", num: true, ayuda: "Promedio · la petición con más",
        celda: function (f) { return fmt(f.prom_consultas, 1) + " · máx " + fmt(f.max_consultas); } },
      { t: "Tiempo en la base", k: "ms_bd", num: true, ayuda: "Suma del periodo y su parte del total",
        celda: function (f) { return conBarra(tiempo(f.ms_bd) + " (" + Math.round(f.ms_bd * 100 / totalBd) + "%)", f.ms_bd, maxBd); } },
      { t: "Base por petición", k: "bd_peticion", num: true, celda: function (f) { return fmt(f.bd_peticion) + " ms"; } },
      { t: "Duración de la petición", k: "prom_ms", num: true, ayuda: "Promedio · la más larga. Todo ese tiempo la conexión queda abierta.",
        celda: function (f) { return tiempo(f.prom_ms) + " · máx " + tiempo(f.max_ms); } },
      { t: "Señales", k: "", celda: function (f) {
        var c = crear("span");
        if (f.fallidas) senal(c, "alerta", f.fallidas + " sin conexión", "Conexiones que fallaron al abrir");
        if (f.errores) senal(c, "alerta", f.errores + " errores SQL");
        if (f.max_consultas >= 100) senal(c, "aviso", "hasta " + fmt(f.max_consultas) + " consultas", "Muchas consultas en una sola petición: suele ser una consulta dentro de un ciclo (N+1)");
        else if (f.prom_consultas >= 30) senal(c, "aviso", "muchas consultas", "Más de 30 consultas por petición en promedio");
        if (f.lentas) senal(c, "aviso", f.lentas + " lentas", "Consultas de " + r.lenta_ms + " ms o más");
        if (f.max_ms >= 10000) senal(c, "aviso", "retiene la conexión", "Alguna petición tardó " + tiempo(f.max_ms) + " con la conexión abierta");
        if (f.automaticas && f.automaticas * 2 >= f.peticiones) senal(c, "info", "se repite sola", "La pantalla la pide sola cada cierto tiempo");
        return c;
      } }
    ], filas, monitor.orden.modulos, "Sin peticiones en el periodo.", function (k) { monitor.orden.modulos = k; pintarModulos(); });
    if (r.total_modulos > r.modulos.length) {
      el("pm_modulos").appendChild(crear("p", "pa_nota", "Se muestran los " + r.modulos.length + " que más tiempo usan, de " + r.total_modulos + "."));
    }
  }

  function pintarConsultas() {
    var r = monitor.datos;
    var filas = r.consultas.map(function (x) {
      var f = Object.assign({}, x);
      f.por_peticion = x.veces / Math.max(1, x.peticiones);
      f.prom = x.ms_total / Math.max(1, x.veces);
      return f;
    });
    var maxMs = filas.reduce(function (a, f) { return Math.max(a, f.ms_total); }, 0);
    tabla(el("pm_consultas"), [
      { t: "Consulta (huella)", k: "huella", clase: "huella", celda: function (f) {
        var c = crear("span");
        c.appendChild(crear("span", "", f.huella));
        var s = crear("div");
        if (f.por_peticion >= 10) senal(s, "aviso", "se repite " + fmt(f.por_peticion) + " veces por petición", "Suele ser una consulta dentro de un ciclo: conviene traer todo en una sola consulta");
        if (f.ms_max >= r.lenta_ms) senal(s, "aviso", "lenta", "Alguna vez tardó " + tiempo(f.ms_max));
        if (s.childNodes.length) c.appendChild(s);
        return c;
      } },
      { t: "Veces", k: "veces", num: true },
      { t: "Por petición", k: "por_peticion", num: true, celda: function (f) { return fmt(f.por_peticion, 1); } },
      { t: "Tiempo total", k: "ms_total", num: true, celda: function (f) { return conBarra(tiempo(f.ms_total), f.ms_total, maxMs); } },
      { t: "Promedio", k: "prom", num: true, celda: function (f) { return tiempo(f.prom); } },
      { t: "Máximo", k: "ms_max", num: true, celda: function (f) { return tiempo(f.ms_max); } },
      { t: "Desde", k: "", celda: function (f) {
        var c = crear("span");
        f.modulos.forEach(function (mo, i) {
          var p = mo.split("|");
          if (i) c.appendChild(crear("br"));
          c.appendChild(nombreModulo(p[0], p[1] || ""));
        });
        return c;
      } }
    ], filas, monitor.orden.consultas, "Sin consultas registradas en el periodo.", function (k) { monitor.orden.consultas = k; pintarConsultas(); });
  }

  function pintarUsuarios() {
    var r = monitor.datos;
    var maxMs = r.usuarios.reduce(function (a, f) { return Math.max(a, f.ms_bd); }, 0);
    tabla(el("pm_usuarios"), [
      { t: "Usuario", k: "nombre", celda: function (f) { return (f.nombre || "Usuario " + f.idusuario) + (f.login ? " (" + f.login + ")" : ""); } },
      { t: "Peticiones", k: "peticiones", num: true },
      { t: "Consultas", k: "consultas", num: true },
      { t: "Tiempo en la base", k: "ms_bd", num: true, celda: function (f) { return conBarra(tiempo(f.ms_bd), f.ms_bd, maxMs); } }
    ], r.usuarios, "ms_bd", "Sin peticiones con sesión en el periodo.");
  }

  // ----- En vivo -----

  function cargarVivo(automatica) {
    var caja = el("pm_vivo");
    if (!automatica) el("pm_vivo_hora").textContent = "Consultando...";
    peticion("monitor_vivo", { auto: automatica ? "1" : "0" }, automatica).then(function (r) {
      if (!r.ok) { if (!r.verificar) el("pm_vivo_hora").textContent = r.message || "No se pudo consultar."; return; }
      renovar(r);
      var d = new Date((r.hora + r.desfase) * 1000);
      var p = function (x) { return (x < 10 ? "0" : "") + x; };
      el("pm_vivo_hora").textContent = "a las " + p(d.getUTCHours()) + ":" + p(d.getUTCMinutes()) + ":" + p(d.getUTCSeconds());
      caja.innerHTML = "";
      var n = r.conexiones.length;
      var limite = r.limites.max_user_connections || r.limites.max_connections || 0;
      var resumen = crear("div", limite && n >= limite * 0.8 ? "pa_aviso_critico" : "pa_nota");
      var mi = r.ultimo_minuto;
      resumen.textContent = fmt(n) + (n == 1 ? " conexión abierta" : " conexiones abiertas") + " además de la del panel" +
        (limite ? " · límite " + (r.limites.max_user_connections ? "del usuario" : "del servidor") + ": " + fmt(limite) : "") +
        " · último minuto: " + fmt(mi.peticiones) + (mi.peticiones == 1 ? " petición terminada" : " peticiones terminadas") +
        (mi.fallidas ? ", " + fmt(mi.fallidas) + " fallidas" : "") + ".";
      caja.appendChild(resumen);
      var envoltura = crear("div", "pm_tabla");
      tabla(envoltura, [
        { t: "Id", k: "id", num: true, celda: function (f) { return String(f.id); } },
        { t: "Estado", k: "comando", celda: function (f) { return f.comando == "Sleep" ? "Abierta, sin consulta" : f.comando + (f.estado ? " · " + f.estado : ""); } },
        { t: "Segundos", k: "segundos", num: true },
        { t: "Consulta en curso (huella)", k: "huella", clase: "huella", celda: function (f) { return f.huella || "-"; } },
        { t: "Módulo probable", k: "modulo", celda: function (f) {
          if (!f.modulo) return "-";
          var x = f.modulo.split("|");
          return nombreModulo(x[0], x[1] || "");
        } }
      ], r.conexiones, null, "No hay otras conexiones abiertas en este momento.");
      caja.appendChild(envoltura);
      caja.appendChild(crear("p", "pa_nota", "\"Abierta, sin consulta\": el script sigue trabajando con la conexión abierta o no la ha cerrado. " +
        "Muchas por muchos segundos indican peticiones lentas que acaparan conexiones. El módulo probable sale del último resumen de la hora en curso (se renueva al consultar las gráficas)."));
    });
  }

  // ----- Controles -----

  Array.prototype.forEach.call(el("pm_periodos").querySelectorAll("button"), function (b) {
    b.addEventListener("click", function () {
      Array.prototype.forEach.call(el("pm_periodos").querySelectorAll("button"), function (x) { x.classList.toggle("active", x === b); });
      monitor.periodo = b.getAttribute("data-periodo");
      cargarMonitor(false);
    });
  });
  el("pm_actualizar").addEventListener("click", function () { cargarMonitor(false); });
  el("pm_auto").addEventListener("change", function () {
    clearInterval(monitor.auto);
    monitor.auto = this.checked ? setInterval(function () { if (monitorVisible()) cargarMonitor(true); }, 60000) : null;
  });
  el("pm_vivo_ver").addEventListener("click", function () { cargarVivo(false); });
  el("pm_vivo_auto").addEventListener("change", function () {
    clearInterval(monitor.vivoAuto);
    monitor.vivoAuto = this.checked ? setInterval(function () { if (monitorVisible()) cargarVivo(true); }, 15000) : null;
    if (this.checked) cargarVivo(false);
  });

  //Al mostrar la pestaña: la primera vez carga; después solo vuelve a dibujar (las gráficas toman el ancho visible)
  function alMostrarMonitor() {
    if (!monitor.datos) cargarMonitor(false); else pintarGraficas();
  }
  if (window.jQuery) {
    window.jQuery(el("pa_ver_monitor")).on("shown.bs.tab", alMostrarMonitor);
  } else {
    el("pa_ver_monitor").addEventListener("click", function () { setTimeout(alMostrarMonitor, 250); });
  }
  var redibujar = null;
  window.addEventListener("resize", function () {
    clearTimeout(redibujar);
    redibujar = setTimeout(function () { if (monitor.datos && monitorVisible()) pintarGraficas(); }, 200);
  });

  // ===================== Bitácora =====================

  function nombreClave(k) {
    if (!k) return "";
    if (NOMBRES_EXTRA[k]) return NOMBRES_EXTRA[k];
    return datos && datos.definiciones[k] ? datos.definiciones[k].etiqueta : k;
  }

  el("pa_ver_bitacora").addEventListener("click", function () {
    var tabla = el("pa_tbl_bitacora");
    tabla.innerHTML = "";
    tabla.appendChild(crear("caption", "pa_nota", "Cargando..."));
    peticion("bitacora").then(function (r) {
      tabla.innerHTML = "";
      if (!r.ok) { tabla.appendChild(crear("caption", "pa_error", r.message || "No se pudo cargar.")); return; }
      renovar(r);
      var cabeza = crear("thead");
      var fila = crear("tr");
      ["Fecha", "Usuario", "Acción", "Ajuste", "Antes", "Después", "IP"].forEach(function (t) { fila.appendChild(crear("th", "", t)); });
      cabeza.appendChild(fila);
      tabla.appendChild(cabeza);
      var cuerpo = crear("tbody");
      r.bitacora.forEach(function (b) {
        var tr = crear("tr");
        tr.appendChild(crear("td", "", b.fecha));
        tr.appendChild(crear("td", "", b.usuario + (b.login ? " (" + b.login + ")" : "")));
        tr.appendChild(crear("td", "", ACCIONES[b.accion] || b.accion));
        tr.appendChild(crear("td", "", nombreClave(b.clave)));
        tr.appendChild(crear("td", "valor", b.antes === null ? "" : b.antes));
        tr.appendChild(crear("td", "valor", b.despues === null ? "" : b.despues));
        tr.appendChild(crear("td", "", b.ip));
        if (b.accion == "acceso_fallido" || b.accion == "bloqueo" || b.accion == "inscripcion_fallida") tr.style.color = "#C62828";
        cuerpo.appendChild(tr);
      });
      if (!r.bitacora.length) {
        var vacia = crear("tr");
        var td = crear("td", "pa_nota", "Sin registros.");
        td.colSpan = 7;
        vacia.appendChild(td);
        cuerpo.appendChild(vacia);
      }
      tabla.appendChild(cuerpo);
    });
  });

  el("pa_cerrar").addEventListener("click", function () {
    peticion("cerrar").then(function () { bloquear("Panel cerrado."); });
  });

  //Para las pestañas que viven en su propio script (scripts/panel_errores.js)
  window.panelAdmin = { peticion: peticion, renovar: renovar, crear: crear, tabla: tabla, fmt: fmt, senal: senal, nombreModulo: nombreModulo };

  iniciar();
})();
