//Aviso de la nueva captura de pedidos. header_selector.php carga este script solo si un developer activó la captura
//nueva para todos (Panel de administración, pestaña Pedidos). Ver docs/pedido_captura.md («Aviso de la nueva versión»).
// - Enlace con data-pedido-nuevo (Pedidos > Nuevo, en los dos menús): abre una ventana para elegir entre la captura
//   nueva (pedido_captura.php) y la anterior (sale_product.php).
// - Enlace con data-pedido-eleccion="anterior|nueva" (p. ej. "Usar la captura anterior" en la nueva): solo registra.
// - Con data-al-abrir="1" (sale_product.php para capturar): la misma ventana aparece al abrir la página. "Seguir con la
//   anterior" registra y la cierra; "Usar la nueva versión" lleva a pedido_captura.php. No aparece si en esta pestaña se
//   acaba de elegir la anterior (en el menú o en el enlace de la nueva): ya eligió.
//La elección se manda a ajax/pedido_eleccion.php para el resumen del panel; si no responde en 1.5 s se navega igual.
//Ctrl/Cmd/Shift + clic o clic con la rueda abren el enlace normal (la captura nueva) sin preguntar.
(function () {
  "use strict";

  var script = document.currentScript;
  if (!script || !window.fetch || !window.Promise) return;
  var csrf = script.getAttribute("data-csrf") || "";
  var CLAVE = "pgmanage_pedido_eleccion_" + (script.getAttribute("data-usuario") || "");
  var AL_ABRIR = script.getAttribute("data-al-abrir") === "1";
  //Marca de una sola vez (por pestaña): se acaba de elegir la anterior y se va a sale_product.php
  var RECIEN = "pgmanage_pedido_anterior_elegida";
  var URL_ANTERIOR = "sale_product.php";
  var URL_NUEVA = "pedido_captura.php";

  var fondo = null, dialogo = null, previa = null, botones = {}, enlace = null, foco_previo = null, yendo = false;

  function ultima() {
    try { return localStorage.getItem(CLAVE) || ""; } catch (e) { return ""; }
  }

  function registrar(eleccion) {
    try { localStorage.setItem(CLAVE, eleccion); } catch (e) { /* modo privado: solo no se recuerda */ }
    var envio = fetch("ajax/pedido_eleccion.php", {
      method: "POST",
      credentials: "same-origin",
      keepalive: true,
      headers: {
        "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
        "X-Requested-With": "XMLHttpRequest",
        "X-CSRF-Token": csrf
      },
      body: "eleccion=" + encodeURIComponent(eleccion)
    }).catch(function () {});
    return Promise.race([envio, new Promise(function (listo) { setTimeout(listo, 1500); })]);
  }

  function ir(eleccion, url) {
    yendo = true;
    if (eleccion === "anterior") {
      try { sessionStorage.setItem(RECIEN, String(Date.now())); } catch (e) { /* solo volvería a preguntar */ }
    }
    registrar(eleccion).then(function () { location.href = url; });
  }

  function crear(etiqueta, clase, texto) {
    var e = document.createElement(etiqueta);
    if (clase) e.className = clase;
    if (texto) e.textContent = texto;
    return e;
  }

  function construir() {
    fondo = crear("div", "pe-fondo");
    fondo.hidden = true;
    dialogo = crear("div", "pe-dialogo");
    dialogo.setAttribute("role", "dialog");
    dialogo.setAttribute("aria-modal", "true");
    dialogo.setAttribute("aria-labelledby", "pe_titulo");
    dialogo.setAttribute("aria-describedby", "pe_texto");

    var cerrar_x = crear("button", "pe-cerrar");
    cerrar_x.type = "button";
    cerrar_x.setAttribute("aria-label", "Cerrar sin elegir");
    cerrar_x.innerHTML = "&times;";
    cerrar_x.addEventListener("click", cerrar);

    var cabeza = crear("div", "pe-cabeza");
    var icono = crear("span", "pe-icono");
    icono.setAttribute("aria-hidden", "true");
    icono.innerHTML = '<i class="fa fa-star"></i>';
    cabeza.appendChild(icono);
    cabeza.appendChild(crear("span", "pe-etiqueta", "Nueva versión"));

    var titulo = crear("h2", "", "Ya está disponible una nueva forma de capturar pedidos");
    titulo.id = "pe_titulo";
    var texto = crear("p", "pe-texto", "Puede usarla desde ahora o seguir con la captura de siempre. El pedido se guarda igual con cualquiera de las dos.");
    texto.id = "pe_texto";

    var puntos = crear("ul", "pe-puntos");
    ["Pasos guiados y todo el pedido a la vista antes de guardarlo.",
     "Propone las condiciones y datos de pago de su último pedido a ese cliente, y guarda todo de una sola vez.",
     "Incluye una guía paso a paso y un modo práctica que no guarda nada."].forEach(function (t) {
      puntos.appendChild(crear("li", "", t));
    });

    previa = crear("p", "pe-previa");

    var acciones = crear("div", "pe-acciones");
    botones.anterior = crear("button", "pe-btn pe-sec", "Seguir con la anterior");
    botones.nueva = crear("button", "pe-btn pe-pri", "Usar la nueva versión");
    ["anterior", "nueva"].forEach(function (k) {
      var b = botones[k];
      b.type = "button";
      b.addEventListener("click", function () { elegir(k); });
      acciones.appendChild(b);
    });

    dialogo.appendChild(cerrar_x);
    dialogo.appendChild(cabeza);
    dialogo.appendChild(titulo);
    dialogo.appendChild(texto);
    dialogo.appendChild(puntos);
    dialogo.appendChild(previa);
    dialogo.appendChild(acciones);
    dialogo.appendChild(crear("p", "pe-nota", "Puede elegir cada vez que capture un pedido."));
    fondo.appendChild(dialogo);
    document.body.appendChild(fondo);

    //Clic fuera de la ventana: se cierra sin elegir
    fondo.addEventListener("mousedown", function (e) { if (e.target === fondo) cerrar(); });
    fondo.addEventListener("keydown", teclado);
  }

  function abrir(a) {
    if (!fondo) construir();
    enlace = a;
    yendo = false;
    foco_previo = document.activeElement;
    var u = ultima();
    previa.textContent = u === "nueva" ? "La última vez eligió la nueva versión."
      : u === "anterior" ? "La última vez eligió la captura anterior." : "";
    previa.hidden = !u;
    ["anterior", "nueva"].forEach(function (k) {
      botones[k].disabled = false;
      botones[k].textContent = k === "nueva" ? "Usar la nueva versión" : "Seguir con la anterior";
    });
    fondo.hidden = false;
    document.documentElement.classList.add("pe-abierta");
    (u === "anterior" ? botones.anterior : botones.nueva).focus();
  }

  function cerrar() {
    if (!fondo || fondo.hidden || yendo) return;
    fondo.hidden = true;
    document.documentElement.classList.remove("pe-abierta");
    if (foco_previo && foco_previo.focus) foco_previo.focus();
  }

  function elegir(k) {
    if (yendo) return;
    //Abierta por la página (ya está en la captura anterior): elegir la anterior solo registra y cierra
    if (!enlace && AL_ABRIR && k === "anterior") {
      registrar(k);
      cerrar();
      return;
    }
    botones.anterior.disabled = true;
    botones.nueva.disabled = true;
    botones[k].textContent = "Abriendo...";
    ir(k, k === "nueva" ? (enlace && enlace.href ? enlace.href : URL_NUEVA) : URL_ANTERIOR);
  }

  //Esc cierra; Tab no sale de la ventana
  function teclado(e) {
    if (e.key === "Escape" || e.key === "Esc") {
      e.preventDefault();
      cerrar();
    } else if (e.key === "Tab") {
      var focos = Array.prototype.filter.call(dialogo.querySelectorAll("button"), function (b) { return !b.disabled; });
      if (!focos.length) { e.preventDefault(); return; }
      var primero = focos[0], ultimo = focos[focos.length - 1];
      if (e.shiftKey && document.activeElement === primero) { e.preventDefault(); ultimo.focus(); }
      else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primero.focus(); }
    }
  }

  //En fase de captura: antes que el menú lateral del tema
  document.addEventListener("click", function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    var a = e.target && e.target.closest ? e.target.closest("a[data-pedido-nuevo], a[data-pedido-eleccion]") : null;
    if (!a) return;
    if (a.hasAttribute("data-pedido-nuevo")) {
      e.preventDefault();
      abrir(a);
      return;
    }
    var eleccion = a.getAttribute("data-pedido-eleccion");
    if (eleccion !== "nueva" && eleccion !== "anterior") return;
    e.preventDefault();
    ir(eleccion, a.href);
  }, true);

  //Al regresar con el botón Atrás el navegador puede mostrar la página como se dejó: con la ventana abierta y los
  //botones desactivados
  window.addEventListener("pageshow", function (e) {
    if (e.persisted && fondo) {
      yendo = false;
      cerrar();
    }
  });

  //sale_product.php para capturar: pregunta al abrir, salvo que en esta pestaña se acabe de elegir la anterior (la marca
  //vale una vez y 2 minutos: si se recarga la página después, vuelve a preguntar)
  if (AL_ABRIR) {
    var recien = 0;
    try {
      recien = +sessionStorage.getItem(RECIEN) || 0;
      sessionStorage.removeItem(RECIEN);
    } catch (e) { /* sin sessionStorage: pregunta */ }
    if (!(recien && Date.now() - recien < 120000)) {
      var abrir_al_cargar = function () { abrir(null); };
      if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", abrir_al_cargar);
      else abrir_al_cargar();
    }
  }
})();
