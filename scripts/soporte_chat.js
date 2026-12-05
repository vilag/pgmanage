//Chat de soporte: botón flotante en todas las vistas (lo incluye header_selector.php).
// - Usuarios: abren una ventana para escribir a soporte y ver sus respuestas.
// - Soporte (developers): el botón muestra cuántas conversaciones tienen mensajes sin leer y abre soporte.php.
//
//Cada pocos segundos pregunta a ajax/soporte_estado.php si hay algo nuevo; esa pregunta NO usa la base de datos.
//Solo cuando cambió algo (o al abrir la ventana) se piden los mensajes a ajax/soporte.php.
//Las funciones de dibujo (SoporteChat.*) también las usa la bandeja de soporte (scripts/soporte.js).
(function () {
  "use strict";

  var ESPERA_ABIERTO = 5000;   //ventana abierta: respuesta casi inmediata
  var ESPERA_CERRADO = 20000;  //ventana cerrada: solo el aviso de mensajes nuevos
  var ESPERA_OCULTO = 60000;   //pestaña en segundo plano
  var ESPERA_SIN_SENAL = 30000; //sin carpeta de señales: cada cuánto se piden los mensajes a la base (solo chat abierto)
  var CLAVE_ABIERTO = "soporte_chat_abierto";

  var script = document.currentScript;
  var esSoporte = script && script.getAttribute("data-soporte") == "1";
  //Mensaje de bienvenida configurado en el panel de administración (se pinta como texto, nunca como HTML)
  var bienvenida = (script && script.getAttribute("data-bienvenida")) ||
    "¿Necesita ayuda con el sistema? Escriba su mensaje y soporte le responderá aquí mismo.";

  //===== Utilidades compartidas con scripts/soporte.js =====

  function peticion(url, datos) {
    var opciones = { credentials: "same-origin", headers: { "X-Requested-With": "XMLHttpRequest" } };
    if (datos) {
      opciones.method = "POST";
      opciones.headers["Content-Type"] = "application/x-www-form-urlencoded; charset=UTF-8";
      opciones.body = Object.keys(datos).map(function (k) {
        return encodeURIComponent(k) + "=" + encodeURIComponent(datos[k]);
      }).join("&");
    }
    //La respuesta lleva _estado (código HTTP): 401 significa que la sesión caducó
    return fetch(url, opciones).then(function (r) {
      return r.json().catch(function () {
        return { ok: false, message: "Respuesta no válida del servidor (" + r.status + ")." };
      }).then(function (datos) {
        datos._estado = r.status;
        if (r.status == 401) datos.message = "Su sesión terminó. Recargue la página para entrar de nuevo.";
        return datos;
      });
    });
  }

  function dos(n) { return (n < 10 ? "0" : "") + n; }

  //"2026-12-03 14:05:00" -> partes; las fechas vienen en hora de Guadalajara
  function partes(fecha) {
    var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(fecha || "");
    return m ? { dia: m[1] + "-" + m[2] + "-" + m[3], texto_dia: m[3] + "/" + m[2] + "/" + m[1], hora: m[4] + ":" + m[5] } : null;
  }

  function hoy() {
    var d = new Date();
    return d.getFullYear() + "-" + dos(d.getMonth() + 1) + "-" + dos(d.getDate());
  }

  //Agrega mensajes a un contenedor. propio(m) dice si el mensaje va a la derecha.
  //El texto se pone con textContent: nunca se interpreta como HTML.
  function pintarMensajes(contenedor, mensajes, propio, conAutor) {
    var ultimoDia = contenedor.getAttribute("data-ultimo-dia") || "";
    mensajes.forEach(function (m) {
      if (contenedor.querySelector('[data-id="' + m.id + '"]')) return;
      var p = partes(m.fecha);
      if (p && p.dia != ultimoDia) {
        var dia = document.createElement("div");
        dia.className = "sc_dia";
        dia.textContent = p.dia == hoy() ? "Hoy" : p.texto_dia;
        contenedor.appendChild(dia);
        ultimoDia = p.dia;
      }
      var caja = document.createElement("div");
      caja.className = "sc_msg " + (propio(m) ? "sc_propio" : "sc_otro");
      caja.setAttribute("data-id", m.id);
      var burbuja = document.createElement("div");
      burbuja.className = "sc_burbuja";
      burbuja.textContent = m.texto;
      var meta = document.createElement("div");
      meta.className = "sc_meta";
      var textoMeta = [];
      if (conAutor && m.autor) textoMeta.push(m.autor);
      if (p) textoMeta.push(p.hora);
      if (conAutor && m.pagina) textoMeta.push("desde " + m.pagina);
      meta.textContent = textoMeta.join(" · ");
      caja.appendChild(burbuja);
      caja.appendChild(meta);
      contenedor.appendChild(caja);
    });
    contenedor.setAttribute("data-ultimo-dia", ultimoDia);
  }

  function alFinal(contenedor) {
    contenedor.scrollTop = contenedor.scrollHeight;
  }

  //Enter envía; Shift+Enter hace salto de línea. La caja crece con el texto.
  function prepararCaja(caja, enviar) {
    caja.addEventListener("keydown", function (e) {
      if (e.key == "Enter" && !e.shiftKey && !e.isComposing) {
        e.preventDefault();
        enviar();
      }
    });
    caja.addEventListener("input", function () {
      caja.style.height = "auto";
      caja.style.height = Math.min(caja.scrollHeight + 2, 110) + "px";
    });
  }

  window.SoporteChat = {
    peticion: peticion,
    pintarMensajes: pintarMensajes,
    alFinal: alFinal,
    prepararCaja: prepararCaja,
    partes: partes,
    hoy: hoy,
    ESPERA_ABIERTO: ESPERA_ABIERTO,
    ESPERA_OCULTO: ESPERA_OCULTO,
    ESPERA_SIN_SENAL: ESPERA_SIN_SENAL
  };

  //===== Botón flotante =====

  function iniciar() {
    //En la bandeja de soporte el botón no hace falta: la página ya revisa los mensajes nuevos
    if (document.getElementById("soporte_bandeja")) return;

    var boton = document.createElement("button");
    boton.type = "button";
    boton.id = "sc_boton";
    boton.title = esSoporte ? "Bandeja de soporte" : "Contactar a soporte";
    boton.setAttribute("aria-label", boton.title);
    boton.innerHTML = '<i class="fa ' + (esSoporte ? "fa-inbox" : "fa-headphones") + '"></i><span class="sc_badge"></span>';
    document.body.appendChild(boton);
    var badge = boton.querySelector(".sc_badge");

    //Encima del aviso del menú (switch_menu de header_selector.php), si está
    var switchMenu = document.getElementById("switch_menu");
    var bottom = switchMenu ? 15 + switchMenu.offsetHeight + 10 : 15;
    boton.style.bottom = bottom + "px";

    var panel = null, lista = null, caja = null, btnEnviar = null, aviso = null;
    var abierto = false, cargado = false, cargando = false, ultimoVisto = 0, sinLeerAntes = 0;
    var temporizador = null, detenido = false, ultimaCargaDirecta = 0;

    function mostrarBadge(n) {
      badge.textContent = n > 99 ? "99+" : String(n);
      badge.style.display = n > 0 && !abierto ? "block" : "none";
      if (n > sinLeerAntes && !abierto) {
        boton.classList.remove("sc_aviso");
        void boton.offsetWidth;
        boton.classList.add("sc_aviso");
      }
      sinLeerAntes = n;
    }

    function crearPanel() {
      panel = document.createElement("div");
      panel.id = "sc_panel";
      panel.setAttribute("role", "dialog");
      panel.setAttribute("aria-label", "Chat con soporte");
      panel.style.bottom = (bottom + 63) + "px";
      panel.innerHTML =
        '<div class="sc_encabezado"><button type="button" class="sc_cerrar" aria-label="Cerrar">&times;</button>' +
        '<b><i class="fa fa-headphones"></i> Soporte</b><small>Escríbanos su duda o problema; le responderemos aquí.</small></div>' +
        '<div class="sc_mensajes"><div class="sc_vacio">Cargando...</div></div>' +
        '<div class="sc_aviso_error"></div>' +
        '<div class="sc_escribir"><textarea maxlength="2000" placeholder="Escriba su mensaje..." aria-label="Mensaje"></textarea>' +
        '<button type="button" class="sc_enviar" aria-label="Enviar"><i class="fa fa-paper-plane"></i></button></div>';
      document.body.appendChild(panel);
      lista = panel.querySelector(".sc_mensajes");
      caja = panel.querySelector("textarea");
      btnEnviar = panel.querySelector(".sc_enviar");
      aviso = panel.querySelector(".sc_aviso_error");
      panel.querySelector(".sc_cerrar").addEventListener("click", function () { alternar(false); });
      btnEnviar.addEventListener("click", enviar);
      prepararCaja(caja, enviar);
    }

    function mostrarError(texto) {
      aviso.textContent = texto || "";
      aviso.style.display = texto ? "block" : "none";
    }

    function cargarMensajes() {
      if (cargando) return Promise.resolve();
      cargando = true;
      ultimaCargaDirecta = Date.now();
      return peticion("ajax/soporte.php?op=mis_mensajes&leer=1&desde=" + ultimoVisto).then(function (r) {
        cargando = false;
        if (r._estado == 401) detener();
        if (!r.ok) {
          mostrarError(r.message || "No se pudieron cargar los mensajes.");
          return;
        }
        mostrarError("");
        if (!cargado) {
          lista.innerHTML = "";
          if (!r.mensajes.length) {
            var vacio = document.createElement("div");
            vacio.className = "sc_vacio";
            vacio.innerHTML = '<i class="fa fa-comments-o" style="font-size: 28px;"></i><br>';
            vacio.appendChild(document.createTextNode(bienvenida));
            lista.appendChild(vacio);
          }
          cargado = true;
        }
        if (r.mensajes.length) {
          var vacio = lista.querySelector(".sc_vacio");
          if (vacio) vacio.remove();
          pintarMensajes(lista, r.mensajes, function (m) { return !m.de_soporte; }, true);
          ultimoVisto = Math.max(ultimoVisto, r.mensajes[r.mensajes.length - 1].id);
          alFinal(lista);
        }
        mostrarBadge(0);
      }, function () {
        cargando = false;
        mostrarError("Sin conexión con el servidor. Se reintentará en unos segundos.");
      });
    }

    function enviar() {
      var texto = caja.value.trim();
      if (!texto || btnEnviar.disabled) return;
      btnEnviar.disabled = true;
      var pagina = location.pathname.split("/").pop() || "index.php";
      peticion("ajax/soporte.php?op=enviar", { texto: texto, pagina: pagina }).then(function (r) {
        btnEnviar.disabled = false;
        if (r._estado == 401) detener();
        if (!r.ok) {
          mostrarError(r.message || "No se pudo enviar el mensaje.");
          return;
        }
        caja.value = "";
        caja.style.height = "";
        mostrarError("");
        cargarMensajes();
        caja.focus();
      }, function () {
        btnEnviar.disabled = false;
        mostrarError("No se pudo enviar: sin conexión con el servidor. Su mensaje sigue escrito.");
      });
    }

    //enfocar: solo cuando el usuario abre el chat con un clic. Al reabrirlo solo al cambiar de vista, no le quita el
    //foco a los campos de la página.
    function alternar(abrir, enfocar) {
      if (esSoporte) {
        location.href = "soporte.php";
        return;
      }
      abierto = abrir;
      try { sessionStorage.setItem(CLAVE_ABIERTO, abrir ? "1" : "0"); } catch (e) { }
      if (abrir && !panel) crearPanel();
      if (panel) panel.classList.toggle("sc_abierto", abrir);
      if (abrir) {
        badge.style.display = "none";
        cargarMensajes().then(function () { if (enfocar) caja.focus(); });
      }
      programar(abrir ? ESPERA_ABIERTO : ESPERA_CERRADO);
    }

    function revisar() {
      peticion("ajax/soporte_estado.php").then(function (r) {
        if (r._estado == 401) {
          detener();
          return;
        }
        if (r.ok) {
          //Sin carpeta de señales nunca habría aviso: con el chat abierto se pregunta a la base cada 30 s
          var sinSenal = !r.senal_ok && abierto && Date.now() - ultimaCargaDirecta >= ESPERA_SIN_SENAL;
          if (abierto && (r.ultimo > ultimoVisto || r.sin_leer > 0 || sinSenal)) {
            cargarMensajes();
          } else {
            mostrarBadge(r.sin_leer);
          }
        }
        programar();
      }, function () {
        programar();
      });
    }

    //Sesión terminada: deja de preguntar. Al hacer clic se recarga la página, que lleva al inicio de sesión.
    function detener() {
      detenido = true;
      clearTimeout(temporizador);
      if (aviso) mostrarError("Su sesión terminó. Recargue la página para entrar de nuevo.");
      if (btnEnviar) btnEnviar.disabled = true;
    }

    function programar(espera) {
      clearTimeout(temporizador);
      if (detenido) return;
      if (espera === undefined) {
        espera = document.hidden ? ESPERA_OCULTO : (abierto ? ESPERA_ABIERTO : ESPERA_CERRADO);
      }
      temporizador = setTimeout(revisar, espera);
    }

    //Al volver a la pestaña se revisa de inmediato
    document.addEventListener("visibilitychange", function () {
      if (!document.hidden) programar(300);
    });

    boton.addEventListener("click", function () {
      if (detenido) {
        location.reload();
        return;
      }
      alternar(!abierto, true);
    });

    document.addEventListener("keydown", function (e) {
      if (e.key == "Escape" && abierto) alternar(false);
    });

    //La ventana sigue abierta al cambiar de vista
    var estabaAbierto = false;
    try { estabaAbierto = !esSoporte && sessionStorage.getItem(CLAVE_ABIERTO) == "1"; } catch (e) { }
    if (estabaAbierto) {
      alternar(true);
    } else {
      programar(800);
    }
  }

  if (document.readyState == "loading") {
    document.addEventListener("DOMContentLoaded", iniciar);
  } else {
    iniciar();
  }
})();
