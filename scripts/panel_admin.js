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

  function peticion(op, campos) {
    var cuerpo = Object.keys(campos || {}).map(function (k) {
      return encodeURIComponent(k) + "=" + encodeURIComponent(campos[k]);
    }).join("&");
    return fetch("ajax/panel_admin.php?op=" + encodeURIComponent(op), {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
        "X-Requested-With": "XMLHttpRequest",
        "X-CSRF-Token": csrf
      },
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
    ["pa_tab_soporte", "pa_tab_mantenimiento", "pa_tab_login", "pa_tab_pedidos"].forEach(function (id) { el(id).innerHTML = ""; });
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
      ["soporte", "mantenimiento", "login", "pedidos"].forEach(pintarSeccion);
      pintarFlujos();
      contar(r.restante);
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
        ? " Al dar clic en Pedidos > Nuevo, cada usuario ve el aviso y elige entre la captura nueva y la anterior."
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
        "Elección: lo último que eligió cada usuario en el aviso de Pedidos > Nuevo (o en \"Usar la captura anterior\"). " +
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
    });
  }

  //Guardar una sección: solo los campos que cambiaron, todos juntos (o todos o ninguno)
  ["soporte", "mantenimiento", "login", "pedidos"].forEach(function (seccion) {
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
          !confirm("TODOS los usuarios verán el aviso de la nueva versión al dar clic en Pedidos > Nuevo y podrán elegir entre la captura nueva y la anterior.\n\n¿Continuar?")) return;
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

  iniciar();
})();
