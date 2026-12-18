//Registro de errores del navegador (pestaña "Errores" del panel de administración). Ver docs/errores_sistema.md.
//La incluye header_selector.php en todas las vistas (config/errores_registro.php, errores_vista()).
//
// - Ruta: guarda en sessionStorage (solo esta pestaña) las últimas vistas, clics, elecciones en listas, ventanas y
//   peticiones al servidor. No guarda lo que el usuario escribe.
// - Errores: de JavaScript, promesas rechazadas, scripts o estilos que no cargaron, peticiones que respondieron 5xx o
//   con un error de PHP impreso, y peticiones sin respuesta (red).
// - Los manda a ajax/errores.php con navigator.sendBeacon, junto con la ruta. Máximo 10 por página.
// - Cualquier falla de aquí se ignora: nunca afecta a la página.
//
//Otros scripts pueden anotar un error propio: window.pgErrores.registrar({ tipo: "modulo" (o "ajax" si es una
//petición que falló), mensaje: "...", fuente: "ajax/x.php?op=y", detalle: "..." }).
(function () {
  "use strict";

  var script = document.currentScript;
  if (!script || window.pgErrores || !window.JSON || !window.XMLHttpRequest) return;

  var TOKEN = script.getAttribute("data-k") || "";
  var CON_RUTA = script.getAttribute("data-ruta") === "1";
  var CLAVE = "pg_errores_ruta";
  var MAX_RUTA = 40;
  var MAX_ENVIOS = 10;
  var SENSIBLE = /clave|pass|contra|token|csrf|secret|key|llave|otp/i;

  var vistos = {};
  var enviados = 0;
  var pendientes = [];
  var temporizador = null;
  var saliendo = false;

  function ahora() { return Date.now(); }

  function recortar(t, n) {
    return String(t === undefined || t === null ? "" : t).replace(/\s+/g, " ").trim().slice(0, n);
  }

  //Archivo y parámetros de una dirección de este sitio, sin el dominio ni valores que parezcan claves
  function corta(url) {
    try {
      var u = new URL(url, location.href);
      if (u.origin !== location.origin) return u.origin + u.pathname;
      var partes = u.pathname.split("/");
      var archivo = partes.pop() || "index.php";
      if (partes[partes.length - 1] === "ajax") archivo = "ajax/" + archivo;
      var q = [];
      u.searchParams.forEach(function (v, k) {
        if (k === "v" || k === "_") return;
        q.push(k + "=" + (SENSIBLE.test(k) ? "***" : recortar(v, 40)));
      });
      return archivo + (q.length ? "?" + q.slice(0, 6).join("&") : "");
    } catch (e) {
      return recortar(url, 120);
    }
  }

  var PAGINA = corta(location.href);
  //Sin parámetros: un mismo error de la página es uno solo aunque cambie el ?id=
  var ARCHIVO = PAGINA.split("?")[0];

  // ----------------------------------------------------------------- ruta

  function leerRuta() {
    try { return JSON.parse(sessionStorage.getItem(CLAVE)) || []; } catch (e) { return []; }
  }

  function anotar(tipo, texto) {
    if (!CON_RUTA) return;
    try {
      var r = leerRuta();
      r.push([ahora(), tipo, recortar(texto, 160)]);
      if (r.length > MAX_RUTA) r = r.slice(-MAX_RUTA);
      sessionStorage.setItem(CLAVE, JSON.stringify(r));
    } catch (e) {}
  }

  //Nombre visible de un elemento: su texto, o la descripción que tenga, o su id
  function nombre(el) {
    var t = el.getAttribute("aria-label") || el.getAttribute("title") || "";
    if (!t) {
      if (el.tagName === "INPUT") t = el.type === "submit" || el.type === "button" ? el.value : (el.name || el.id || el.type);
      else t = el.innerText || el.textContent || "";
    }
    t = recortar(t, 60);
    if (!t) t = el.id ? "#" + el.id : el.tagName.toLowerCase();
    return t;
  }

  anotar("v", PAGINA);

  document.addEventListener("click", function (ev) {
    try {
      var el = ev.target && ev.target.closest ? ev.target.closest("a, button, [role=button], input[type=submit], input[type=button], input[type=checkbox], input[type=radio], label, .btn, [onclick], tr, li") : null;
      if (!el) return;
      var t = nombre(el);
      if (el.tagName === "INPUT" && (el.type === "checkbox" || el.type === "radio")) t += el.checked ? " (marcado)" : " (desmarcado)";
      var donde = el.closest(".modal[id]");
      anotar("c", t + (donde ? " · en #" + donde.id : ""));
    } catch (e) {}
  }, true);

  document.addEventListener("change", function (ev) {
    try {
      var el = ev.target;
      if (!el || el.tagName !== "SELECT" || SENSIBLE.test(el.name || el.id || "")) return;
      var op = el.options[el.selectedIndex];
      anotar("s", (el.name || el.id || "lista") + ": " + (op ? recortar(op.text, 50) : ""));
    } catch (e) {}
  }, true);

  document.addEventListener("submit", function (ev) {
    try {
      var f = ev.target;
      anotar("c", "envió formulario " + (f.id ? "#" + f.id : "") + (f.getAttribute("action") ? " → " + corta(f.getAttribute("action")) : ""));
    } catch (e) {}
  }, true);

  //Ventanas de Bootstrap (jQuery se carga antes que este script en las vistas)
  if (window.jQuery) {
    try {
      window.jQuery(document).on("shown.bs.modal", function (ev) {
        var m = ev.target;
        var titulo = m.querySelector ? m.querySelector(".modal-title") : null;
        anotar("m", (m.id ? "#" + m.id : "ventana") + (titulo ? " · " + recortar(titulo.textContent, 50) : ""));
      });
    } catch (e) {}
  }

  //Si la página no se va (salida cancelada o un enlace de descarga), a los 3 s vuelve a registrar las fallas de red
  var salida = null;
  function marcarSalida() {
    saliendo = true;
    clearTimeout(salida);
    salida = setTimeout(function () { saliendo = false; }, 3000);
  }
  window.addEventListener("pagehide", function () { marcarSalida(); enviar(); });
  window.addEventListener("beforeunload", marcarSalida);

  // ----------------------------------------------------------------- envío

  function registrar(e) {
    try {
      if (!e || !e.tipo || !e.mensaje) return;
      var firma = e.tipo + "|" + e.mensaje + "|" + (e.fuente || "") + "|" + (e.linea || 0);
      if (vistos[firma] || enviados >= MAX_ENVIOS) return;
      vistos[firma] = true;
      enviados++;
      anotar("e", e.mensaje);
      pendientes.push({
        tipo: e.tipo, mensaje: recortar(e.mensaje, 500), fuente: recortar(e.fuente, 200), linea: e.linea || 0,
        pila: e.pila ? String(e.pila).slice(0, 2000) : "", detalle: e.detalle ? String(e.detalle).slice(0, 1500) : "",
        estado: e.estado || 0
      });
      //Junta los que pasan al mismo tiempo (un error suele provocar otros)
      clearTimeout(temporizador);
      temporizador = setTimeout(enviar, 800);
    } catch (x) {}
  }

  function enviar() {
    clearTimeout(temporizador);
    if (!pendientes.length || !TOKEN) return;
    var paquete = JSON.stringify({ k: TOKEN, p: PAGINA, h: ahora(), e: pendientes.splice(0, pendientes.length), r: CON_RUTA ? leerRuta() : [] });
    try {
      if (navigator.sendBeacon && navigator.sendBeacon("ajax/errores.php", new Blob([paquete], { type: "text/plain" }))) return;
    } catch (e) {}
    try {
      var x = new XMLHttpRequest();
      x.__pgeIgnorar = true;
      x.open("POST", "ajax/errores.php");
      x.send(paquete);
    } catch (e) {}
  }

  // ----------------------------------------------------------------- errores de JavaScript

  window.addEventListener("error", function (ev) {
    try {
      var t = ev.target;
      //Un script o una hoja de estilos que no cargó (las imágenes rotas no se registran)
      if (t && t !== window && (t.tagName === "SCRIPT" || (t.tagName === "LINK" && /stylesheet/i.test(t.rel)))) {
        var url = t.src || t.href || "";
        registrar({ tipo: "recurso", mensaje: "No cargó " + (t.tagName === "SCRIPT" ? "el script " : "la hoja de estilos ") + corta(url), fuente: ARCHIVO });
        return;
      }
      if (t && t !== window) return;
      //"Script error." sin archivo: error de un script de otro dominio, sin detalle que sirva
      if (!ev.filename && /^Script error\.?$/.test(ev.message || "")) return;
      registrar({ tipo: "js", mensaje: ev.message || "Error de JavaScript", fuente: ev.filename ? corta(ev.filename).split("?")[0] : ARCHIVO,
        linea: ev.lineno || 0, pila: ev.error && ev.error.stack ? ev.error.stack : "" });
    } catch (x) {}
  }, true);

  window.addEventListener("unhandledrejection", function (ev) {
    try {
      var r = ev.reason;
      var mensaje = r && r.message ? r.message : recortar(typeof r === "object" ? JSON.stringify(r) : r, 300);
      registrar({ tipo: "promesa", mensaje: "Promesa rechazada: " + (mensaje || "sin motivo"), fuente: ARCHIVO, pila: r && r.stack ? r.stack : "" });
    } catch (x) {}
  });

  // ----------------------------------------------------------------- peticiones al servidor

  //Error de PHP impreso en la respuesta (display_errors): rompe el JSON y la pantalla falla
  var PHP_HTML = /<b>(Fatal error|Parse error|Warning|Notice|Deprecated|Catchable fatal error|Recoverable fatal error)<\/b>:\s*([^<]{0,300})/;
  //Sin formato HTML (html_errors apagado): "Warning: mensaje in /ruta/archivo.php on line 12". Se exige el final
  //"on line N" para no confundirlo con un texto que diga "Warning:".
  var PHP_TEXTO = /(?:^|\n)(?:PHP )?(Fatal error|Parse error|Warning|Notice|Deprecated): +([^\n]{0,300}?) in [^\n]{1,300} on line \d+/;

  //Archivo y operación (?op=) de una petición, sin sus demás valores: así se agrupan las fallas de la misma operación
  function destino(u) {
    var p = u.split("?");
    var op = (p[1] || "").split("&").filter(function (x) { return x.indexOf("op=") === 0; })[0];
    return p[0] + (op ? "?" + op : "");
  }

  function revisarRespuesta(metodo, url, estado, ms, texto, abortada) {
    var u = corta(url);
    if (/^ajax\/errores\.php/.test(u)) return;
    anotar("x", metodo + " " + u + " → " + (abortada ? "cancelada" : estado) + " (" + ms + " ms)");
    if (abortada) return;
    if (estado === 0) {
      //Al salir de la página el navegador corta las peticiones pendientes: eso no es una falla
      if (!saliendo && document.visibilityState !== "hidden") {
        registrar({ tipo: "red", mensaje: "Sin respuesta del servidor: " + destino(u), fuente: destino(u), detalle: metodo + " " + u + " · " + ms + " ms" });
      }
      return;
    }
    var php = typeof texto === "string" && texto.length < 500000 ? (PHP_HTML.exec(texto) || PHP_TEXTO.exec(texto)) : null;
    if (estado >= 500 && !(estado === 503 && /mantenimiento/i.test(texto || ""))) {
      registrar({ tipo: "ajax", mensaje: "Respuesta " + estado + " de " + destino(u), fuente: destino(u), estado: estado,
        detalle: metodo + " " + u + "\n" + (php ? php[1] + ": " + php[2] : recortar(texto, 300)) });
    } else if (php) {
      registrar({ tipo: "ajax", mensaje: "Error de PHP (" + php[1] + ") en la respuesta de " + destino(u), fuente: destino(u), estado: estado,
        detalle: metodo + " " + u + "\n" + php[1] + ": " + php[2] });
    }
  }

  var abrir = XMLHttpRequest.prototype.open;
  var mandar = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (metodo, url) {
    try { this.__pge = { m: String(metodo || "GET").toUpperCase(), u: String(url) }; } catch (e) {}
    return abrir.apply(this, arguments);
  };
  XMLHttpRequest.prototype.send = function () {
    try {
      var x = this, info = x.__pge;
      if (info && !x.__pgeIgnorar) {
        info.t = ahora();
        info.abortada = false;
        x.addEventListener("abort", function () { info.abortada = true; });
        x.addEventListener("loadend", function () {
          try {
            var texto = x.responseType === "" || x.responseType === "text" ? x.responseText : "";
            revisarRespuesta(info.m, info.u, x.status, ahora() - info.t, texto, info.abortada);
          } catch (e) {}
        });
      }
    } catch (e) {}
    return mandar.apply(this, arguments);
  };

  if (window.fetch) {
    var traer = window.fetch;
    window.fetch = function (recurso, opciones) {
      var inicio = ahora();
      var metodo = String((opciones && opciones.method) || (recurso && recurso.method) || "GET").toUpperCase();
      var url = typeof recurso === "string" ? recurso : (recurso && recurso.url) || String(recurso);
      return traer.apply(this, arguments).then(function (r) {
        try {
          if (r.status >= 500) {
            r.clone().text().then(function (t) { revisarRespuesta(metodo, url, r.status, ahora() - inicio, t, false); }, function () {});
          } else {
            revisarRespuesta(metodo, url, r.status, ahora() - inicio, "", false);
          }
        } catch (e) {}
        return r;
      }, function (err) {
        try { revisarRespuesta(metodo, url, 0, ahora() - inicio, "", err && err.name === "AbortError"); } catch (e) {}
        throw err;
      });
    };
  }

  window.pgErrores = { registrar: registrar, anotar: anotar };
})();
