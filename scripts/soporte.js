//Bandeja del chat de soporte (soporte.php, solo developers).
//Usa las funciones de dibujo de scripts/soporte_chat.js (window.SoporteChat), que header_selector.php carga en todas las vistas.
//Cada pocos segundos pregunta a ajax/soporte_estado.php (sin base de datos) si hay mensajes nuevos; solo entonces
//vuelve a pedir la lista y los mensajes a ajax/soporte.php.
(function () {
  "use strict";

  if (!document.getElementById("soporte_bandeja") || !window.SoporteChat) return;

  var SC = window.SoporteChat;
  var $lista = document.getElementById("sp_lista");
  var $encabezado = document.getElementById("sp_encabezado");
  var $mensajes = document.getElementById("sp_mensajes");
  var $escribir = document.getElementById("sp_escribir");
  var $caja = document.getElementById("sp_caja");
  var $enviar = document.getElementById("sp_enviar");
  var $error = document.getElementById("sp_error");
  var $filtro = document.getElementById("sp_filtro");
  var $buscar = document.getElementById("sp_buscar");

  var conversaciones = [];
  var usuarios = null;
  var actual = null;          //conversación abierta: { idusuario, nombre, ... }
  var ultimoVisto = 0;        //último mensaje dibujado de la conversación abierta
  var senal = { ultimo: -1, sin_leer: -1 };
  var temporizador = null;
  var tituloOriginal = document.title;

  function texto(etiqueta, contenido, clase) {
    var el = document.createElement(etiqueta);
    if (clase) el.className = clase;
    el.textContent = contenido;
    return el;
  }

  function mostrarError(t) {
    $error.textContent = t || "";
  }

  function fechaCorta(fecha) {
    var p = SC.partes(fecha);
    if (!p) return "";
    return p.dia == SC.hoy() ? p.hora : p.texto_dia.substring(0, 5);
  }

  //===== Lista de conversaciones =====

  function cargarLista(sincronizar) {
    return SC.peticion("ajax/soporte.php?op=conversaciones" + (sincronizar ? "&sincronizar=1" : "")).then(function (r) {
      if (!r.ok) {
        $lista.innerHTML = "";
        $lista.appendChild(texto("p", r.message || "No se pudo cargar la bandeja.", "sp_vacio"));
        return;
      }
      conversaciones = r.conversaciones;
      pintarLista();
      var pendientes = conversaciones.filter(function (c) { return c.sin_leer > 0; }).length;
      document.title = (pendientes ? "(" + pendientes + ") " : "") + tituloOriginal;
      //La conversación abierta recibió mensajes mientras la pestaña estaba oculta: se marcan leídos al volver
      if (actual && !document.hidden) {
        var c = buscarConversacion(actual.idusuario);
        if (c) {
          actual = c;
          pintarEncabezado();
          if (c.sin_leer > 0) cargarMensajes();
        }
      }
    });
  }

  function buscarConversacion(idusuario) {
    for (var i = 0; i < conversaciones.length; i++) {
      if (conversaciones[i].idusuario == idusuario) return conversaciones[i];
    }
    return null;
  }

  function pintarLista() {
    var filtro = $filtro.value;
    var busqueda = $buscar.value.trim().toLowerCase();
    $lista.innerHTML = "";
    var visibles = conversaciones.filter(function (c) {
      //Las que tienen mensajes sin leer siempre se ven, aunque estén resueltas
      if (filtro && c.estado != filtro && c.sin_leer == 0) return false;
      if (busqueda && (c.nombre + " " + c.login + " " + c.puesto).toLowerCase().indexOf(busqueda) < 0) return false;
      return true;
    });
    if (!visibles.length) {
      $lista.appendChild(texto("p", conversaciones.length ? "No hay conversaciones con este filtro." : "Aún no hay conversaciones.", "sp_vacio"));
      return;
    }
    visibles.forEach(function (c) {
      var b = document.createElement("button");
      b.type = "button";
      b.className = "sp_conv" + (actual && actual.idusuario == c.idusuario ? " activo" : "") + (c.estado == "resuelta" ? " sp_resuelta" : "");
      b.appendChild(texto("span", fechaCorta(c.fecha_ultimo), "sp_fecha"));
      if (c.sin_leer > 0) b.appendChild(texto("span", String(c.sin_leer), "sp_num"));
      b.appendChild(texto("div", c.nombre + (c.login ? " (" + c.login + ")" : ""), "sp_nombre"));
      b.appendChild(texto("div", (c.ultimo_de_soporte ? "Tú: " : "") + c.ultimo_texto, "sp_texto"));
      b.addEventListener("click", function () { abrir(c); });
      $lista.appendChild(b);
    });
  }

  //===== Conversación abierta =====

  function pintarEncabezado() {
    $encabezado.innerHTML = "";
    var c = actual;
    if (c.estado) {
      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn btn-sm pull-right " + (c.estado == "resuelta" ? "btn-secondary" : "btn-success");
      btn.style.margin = "0";
      btn.innerHTML = c.estado == "resuelta" ? '<i class="fa fa-undo"></i> Reabrir' : '<i class="fa fa-check"></i> Marcar resuelta';
      btn.addEventListener("click", function () { cambiarEstado(c.estado == "resuelta" ? "abierta" : "resuelta"); });
      $encabezado.appendChild(btn);
    }
    $encabezado.appendChild(texto("b", c.nombre));
    var datos = [c.login, c.puesto, c.lugar].filter(function (x) { return x; });
    if (c.activo === false) datos.push("usuario inactivo");
    if (c.sin_leer_usuario > 0) datos.push(c.sin_leer_usuario + " respuesta(s) que aún no ve");
    if (datos.length) {
      $encabezado.appendChild(document.createElement("br"));
      $encabezado.appendChild(texto("small", datos.join(" · ")));
    }
  }

  function abrir(c) {
    actual = c;
    ultimoVisto = 0;
    $mensajes.innerHTML = "";
    $mensajes.removeAttribute("data-ultimo-dia");
    mostrarError("");
    pintarEncabezado();
    pintarLista();
    $escribir.style.display = c.activo === false ? "none" : "flex";
    if (c.activo === false) mostrarError("El usuario está inactivo: no se le pueden enviar mensajes.");
    cargarMensajes().then(function () { $caja.focus(); });
  }

  function cargarMensajes() {
    var id = actual.idusuario;
    var leer = document.hidden ? 0 : 1;
    return SC.peticion("ajax/soporte.php?op=mensajes&idusuario=" + id + "&desde=" + ultimoVisto + "&leer=" + leer).then(function (r) {
      if (!actual || actual.idusuario != id) return;
      if (!r.ok) {
        mostrarError(r.message || "No se pudieron cargar los mensajes.");
        return;
      }
      if (!r.mensajes.length && !ultimoVisto && !$mensajes.childNodes.length) {
        $mensajes.appendChild(texto("p", "Sin mensajes. Escriba el primero.", "sp_vacio"));
      }
      if (r.mensajes.length) {
        var vacio = $mensajes.querySelector(".sp_vacio");
        if (vacio) vacio.remove();
        SC.pintarMensajes($mensajes, r.mensajes, function (m) { return m.de_soporte; }, true);
        ultimoVisto = Math.max(ultimoVisto, r.mensajes[r.mensajes.length - 1].id);
        SC.alFinal($mensajes);
      }
      if (leer && actual.sin_leer > 0) {
        actual.sin_leer = 0;
        pintarLista();
      }
    });
  }

  function enviar() {
    var t = $caja.value.trim();
    if (!t || !actual || $enviar.disabled) return;
    $enviar.disabled = true;
    SC.peticion("ajax/soporte.php?op=responder", { idusuario: actual.idusuario, texto: t }).then(function (r) {
      $enviar.disabled = false;
      if (!r.ok) {
        mostrarError(r.message || "No se pudo enviar.");
        return;
      }
      $caja.value = "";
      $caja.style.height = "";
      mostrarError("");
      cargarMensajes();
      cargarLista();
      $caja.focus();
    }, function () {
      $enviar.disabled = false;
      mostrarError("Sin conexión con el servidor. Su mensaje sigue escrito.");
    });
  }

  function cambiarEstado(estado) {
    SC.peticion("ajax/soporte.php?op=estado_conversacion", { idusuario: actual.idusuario, estado: estado }).then(function (r) {
      if (!r.ok) {
        mostrarError(r.message || "No se pudo cambiar el estado.");
        return;
      }
      actual.estado = r.estado;
      pintarEncabezado();
      cargarLista();
    });
  }

  //===== Escribir a un usuario sin conversación =====

  function pintarUsuarios() {
    var cont = document.getElementById("sp_usuarios");
    var busqueda = document.getElementById("sp_buscar_usuario").value.trim().toLowerCase();
    cont.innerHTML = "";
    (usuarios || []).filter(function (u) {
      return !busqueda || (u.nombre + " " + u.login + " " + u.puesto).toLowerCase().indexOf(busqueda) >= 0;
    }).slice(0, 200).forEach(function (u) {
      var b = document.createElement("button");
      b.type = "button";
      b.className = "sp_conv";
      b.appendChild(texto("div", u.nombre + (u.login ? " (" + u.login + ")" : ""), "sp_nombre"));
      if (u.puesto) b.appendChild(texto("div", u.puesto, "sp_texto"));
      b.addEventListener("click", function () {
        $("#modal_sp_nueva").modal("hide");
        var c = buscarConversacion(u.idusuario);
        abrir(c || { idusuario: u.idusuario, nombre: u.nombre, login: u.login, puesto: u.puesto, lugar: "", activo: true, estado: "", sin_leer: 0 });
      });
      cont.appendChild(b);
    });
    if (!cont.childNodes.length) cont.appendChild(texto("p", usuarios ? "Sin resultados." : "Cargando...", "sp_vacio"));
  }

  document.getElementById("sp_nueva").addEventListener("click", function () {
    $("#modal_sp_nueva").modal("show");
    pintarUsuarios();
    if (usuarios === null) {
      SC.peticion("ajax/soporte.php?op=usuarios").then(function (r) {
        usuarios = r.ok ? r.usuarios : [];
        pintarUsuarios();
      });
    }
  });
  document.getElementById("sp_buscar_usuario").addEventListener("input", pintarUsuarios);

  //===== Revisión periódica =====

  var detenido = false, ultimaCargaDirecta = Date.now();

  function revisar() {
    SC.peticion("ajax/soporte_estado.php").then(function (r) {
      if (r._estado == 401) {
        detenido = true;
        mostrarError(r.message);
        $enviar.disabled = true;
        return;
      }
      if (r.ok) {
        //No se pudo leer la señal al abrir la bandeja: se toma ahora como punto de partida
        if (senal.ultimo < 0) {
          senal = { ultimo: r.ultimo, sin_leer: r.sin_leer };
        } else if (r.ultimo != senal.ultimo || r.sin_leer != senal.sin_leer) {
          var hayNuevos = r.ultimo > senal.ultimo;
          senal = { ultimo: r.ultimo, sin_leer: r.sin_leer };
          ultimaCargaDirecta = Date.now();
          cargarLista();
          if (hayNuevos && actual) cargarMensajes();
        } else if (!r.senal_ok && Date.now() - ultimaCargaDirecta >= SC.ESPERA_SIN_SENAL) {
          //Sin carpeta de señales nunca habría aviso: se pregunta a la base cada 30 s
          ultimaCargaDirecta = Date.now();
          cargarLista();
          if (actual) cargarMensajes();
        }
      }
      programar();
    }, function () { programar(); });
  }

  function programar(espera) {
    clearTimeout(temporizador);
    if (detenido) return;
    temporizador = setTimeout(revisar, espera !== undefined ? espera : (document.hidden ? SC.ESPERA_OCULTO : SC.ESPERA_ABIERTO));
  }

  document.addEventListener("visibilitychange", function () {
    if (!document.hidden) {
      programar(300);
      //Lo que llegó con la pestaña oculta se marca leído al volver
      if (actual && actual.sin_leer > 0) cargarMensajes();
    }
  });

  $enviar.addEventListener("click", enviar);
  SC.prepararCaja($caja, enviar);
  $filtro.addEventListener("change", pintarLista);
  $buscar.addEventListener("input", pintarLista);

  //Primera carga: primero la señal y después la lista, para que un mensaje que llegue entre las dos se detecte en la
  //siguiente revisión. sincronizar=1 repone la señal de la bandeja por si el archivo se perdió.
  SC.peticion("ajax/soporte_estado.php").then(function (r) {
    if (r.ok) senal = { ultimo: r.ultimo, sin_leer: r.sin_leer };
  }, function () { }).then(function () {
    return cargarLista(true);
  }).then(function () { programar(); }, function () { programar(); });
})();
