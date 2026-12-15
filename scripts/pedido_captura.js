//Captura nueva de pedidos (pedido_captura.php). Ver docs/pedido_captura.md.
//
//Todo lo capturado vive en el navegador (estado) con copia en localStorage por usuario: no se escribe nada en la
//base hasta "Guardar pedido", que manda todo junto (con los documentos) a ajax/pedido_captura.php?op=guardar.
//Los documentos no se guardan en la copia (el navegador no lo permite): al continuar un borrador se piden de nuevo.
(function () {
  "use strict";

  var raiz = document.getElementById("pc");
  if (!raiz) return;

  var URL_AJAX = "ajax/pedido_captura.php";
  var IVA = 0.16;
  var VERSION_BORRADOR = 1;
  var DIAS_BORRADOR = 14;
  var MAX_RESULTADOS = 60;

  var csrf = raiz.getAttribute("data-csrf");
  var opciones = null;
  var usuario = null;
  var catalogo = null;          //{ lista: [...], porId: {} }
  var catalogoPromesa = null;
  var estado = null;
  var archivos = {};            //campo => File (no se guardan en el borrador)
  var clienteDatos = null;      //{ id, facturacion: [], entregas: [], ... } del cliente elegido
  var recientes = null;
  var guardando = false;
  var errores = {};             //paso => [mensajes] tras intentar avanzar
  var claveBorrador = "";
  var borradorPendiente = null; //borrador encontrado al abrir, mientras el usuario no decide

  var TIPOS_INFO = {
    1: { icono: "fa-shopping-cart", texto: "Venta a un cliente. Es el tipo de la mayoría de los pedidos.", chip: "El más usado" },
    2: { icono: "fa-gavel", texto: "Requiere orden de compra, contrato y especificaciones." },
    3: { icono: "fa-cube", texto: "Piezas de muestra. Requiere las especificaciones." },
    4: { icono: "fa-archive", texto: "Producción para inventario (cliente EXISTENCIAS PG). Sin cliente, entrega ni pago." }
  };

  var PASOS = [
    { id: "tipo", titulo: "Tipo" },
    { id: "cliente", titulo: "Cliente", si: noExistencias },
    { id: "productos", titulo: "Productos" },
    { id: "documentos", titulo: "Documentos", si: function () { return !!docsDelTipo(); } },
    { id: "facturacion", titulo: "Facturación", si: noExistencias },
    { id: "entrega", titulo: "Entrega", si: noExistencias },
    { id: "detalle", titulo: "Detalle y pago", si: noExistencias },
    { id: "revisar", titulo: "Revisar y guardar" }
  ];

  var CAMPOS_FACTURACION = [
    ["razon", "Razón social", "s8", { req: true, max: 256 }], ["rfc", "RFC", "s4", { max: 20, mayus: true }],
    ["calle", "Calle", "s6", { max: 100 }], ["numero", "Número", "s3", { max: 10 }], ["interior", "Interior", "s3", { max: 10 }],
    ["colonia", "Colonia", "s4", { max: 100 }], ["ciudad", "Ciudad o municipio", "s4", { max: 100 }], ["estado", "Estado", "s2", { max: 100 }],
    ["cp", "C.P.", "s2", { max: 10, num: true }], ["telefono", "Teléfono", "s4", { max: 20, tel: true }], ["email", "Correo", "s8", { max: 100, correo: true }]
  ];
  var CAMPOS_ENTREGA = [
    ["contacto", "Contacto que recibe", "s5", { max: 100 }], ["telefono", "Teléfono", "s3", { max: 20, tel: true }], ["email", "Correo", "s4", { max: 100, correo: true }],
    ["calle", "Calle", "s6", { max: 100 }], ["numero", "Número", "s3", { max: 100 }], ["interior", "Interior", "s3", { max: 10 }],
    ["colonia", "Colonia", "s4", { max: 100 }], ["ciudad", "Ciudad o municipio", "s4", { max: 100 }], ["estado", "Estado", "s2", { max: 100 }],
    ["cp", "C.P.", "s2", { max: 10, num: true }], ["referencia", "Referencias para llegar", "s12", { max: 256 }]
  ];
  var CAMPOS_CLIENTE = [
    ["nombre", "Nombre o razón social", "s8", { req: true, max: 256 }], ["numero", "No. de cliente", "s4", { max: 20 }],
    ["rfc", "RFC", "s4", { max: 20, mayus: true }], ["telefono", "Teléfono", "s4", { max: 60, tel: true }], ["email", "Correo", "s4", { max: 256, correo: true }],
    ["calle", "Calle", "s6", { max: 100 }], ["numero_ext", "Número", "s3", { max: 11, num: true }], ["interior", "Interior", "s3", { max: 10 }],
    ["colonia", "Colonia", "s4", { max: 100 }], ["ciudad", "Ciudad o municipio", "s4", { max: 100 }], ["estado", "Estado", "s2", { max: 100 }],
    ["cp", "C.P.", "s2", { max: 10, num: true }]
  ];

  // ===================================================================== utilidades

  function $(id) { return document.getElementById(id); }

  //Crea un elemento. Nunca usa innerHTML con datos: el texto va con textContent.
  function h(tag, attrs, hijos) {
    var e = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        var v = attrs[k];
        if (v === null || v === undefined || v === false) return;
        if (k === "class") e.className = v;
        else if (k === "text") e.textContent = v;
        else if (k.slice(0, 2) === "on" && typeof v === "function") e.addEventListener(k.slice(2), v);
        else if (k === "value") e.value = v;
        else if (k === "checked" || k === "disabled" || k === "hidden" || k === "required") e[k] = !!v;
        else e.setAttribute(k, v === true ? "" : v);
      });
    }
    agregar(e, hijos);
    return e;
  }
  function agregar(e, hijos) {
    if (hijos === null || hijos === undefined || hijos === false) return;
    if (!Array.isArray(hijos)) hijos = [hijos];
    hijos.forEach(function (c) {
      if (c === null || c === undefined || c === false) return;
      e.appendChild(typeof c === "string" || typeof c === "number" ? document.createTextNode(String(c)) : c);
    });
  }
  function vaciar(e) { while (e.firstChild) e.removeChild(e.firstChild); return e; }
  function ico(n) { return h("i", { class: "fa " + n, "aria-hidden": "true" }); }
  function dinero(n) {
    return "$" + Number(n || 0).toLocaleString("es-MX", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }
  function normalizar(t) {
    return String(t || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
  }
  function clave32() {
    var a = new Uint8Array(16);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ("0" + b.toString(16)).slice(-2); }).join("");
  }
  function pesoTexto(b) { return b >= 1048576 ? (b / 1048576).toFixed(1) + " MB" : Math.max(1, Math.round(b / 1024)) + " KB"; }
  function iniciales(t) {
    var p = String(t || "").trim().split(/\s+/).filter(function (x) { return /[A-Za-zÁÉÍÓÚÑáéíóúñ0-9]/.test(x); });
    return ((p[0] || "?").charAt(0) + (p[1] ? p[1].charAt(0) : "")).toUpperCase();
  }
  function hace(ms) {
    var s = Math.round((Date.now() - ms) / 1000);
    if (s < 60) return "hace un momento";
    if (s < 3600) return "hace " + Math.round(s / 60) + " min";
    if (s < 86400) return "hace " + Math.round(s / 3600) + " h";
    return "hace " + Math.round(s / 86400) + " días";
  }
  function copia(o) { return JSON.parse(JSON.stringify(o)); }
  function debounce(fn, ms) {
    var t;
    return function () { var a = arguments, yo = this; clearTimeout(t); t = setTimeout(function () { fn.apply(yo, a); }, ms); };
  }

  function aviso(texto, tipo, ms) {
    var caja = $("pc-avisos");
    var a = h("div", { class: "pc-aviso " + (tipo || ""), role: "status" },
      [ico(tipo === "error" ? "fa-exclamation-triangle" : tipo === "ok" ? "fa-check" : "fa-info-circle"), h("div", { text: texto })]);
    caja.appendChild(a);
    setTimeout(function () { if (a.parentNode) a.parentNode.removeChild(a); }, ms || (tipo === "error" ? 7000 : 3500));
  }

  //Petición al servidor (XHR para poder mostrar el avance al subir documentos)
  function api(op, datos, alAvanzar) {
    return new Promise(function (resolve) {
      var fd = new FormData();
      Object.keys(datos || {}).forEach(function (k) {
        var v = datos[k];
        if (typeof File !== "undefined" && v instanceof File) fd.append(k, v, v.name);
        else fd.append(k, v);
      });
      var x = new XMLHttpRequest();
      x.open("POST", URL_AJAX + "?op=" + encodeURIComponent(op));
      x.setRequestHeader("X-Requested-With", "XMLHttpRequest");
      x.setRequestHeader("X-CSRF-Token", csrf);
      x.timeout = op === "guardar" ? 600000 : 60000;
      if (alAvanzar && x.upload) {
        x.upload.onprogress = function (e) { if (e.lengthComputable) alAvanzar(e.loaded / e.total); };
      }
      x.onload = function () {
        var r = null;
        try { r = JSON.parse(x.responseText); } catch (e) { r = null; }
        if (!r || typeof r !== "object") {
          r = { ok: false, message: "El servidor respondió con un error (" + x.status + "). Intente de nuevo." };
        }
        resolve(r);
      };
      x.onerror = x.ontimeout = function () {
        resolve({ ok: false, red: true, message: "No hay conexión con el servidor. Revise su red e intente de nuevo." });
      };
      x.send(fd);
    });
  }

  //Errores generales de una respuesta (sesión vencida, página caducada)
  function errorRespuesta(r) {
    if (r.sesion) {
      aviso(r.message + " Abra el inicio de sesión en otra pestaña y regrese aquí.", "error", 12000);
    } else {
      aviso(r.message || "Ocurrió un error.", "error");
    }
  }

  // ===================================================================== estado y borrador

  function estadoNuevo() {
    return {
      version: VERSION_BORRADOR, clave: clave32(), creado: Date.now(), inicio: null, guardado: null,
      paso: "tipo", visitados: { tipo: true }, tipo: 0,
      cliente: { modo: "", id: 0, numero: "", nombre: "", rfc: "", ciudad: "", lugar: "",
        nuevo: { nombre: "", numero: "", rfc: "", telefono: "", email: "", calle: "", numero_ext: "", interior: "", colonia: "", ciudad: "", estado: "", cp: "" } },
      productos: [],
      facturacion: { modo: "", id: 0, original: null, razon: "", rfc: "", calle: "", numero: "", interior: "", colonia: "", ciudad: "", estado: "", cp: "", telefono: "", email: "" },
      entrega: { modo: "", id: 0, original: null, contacto: "", telefono: "", email: "", calle: "", numero: "", interior: "", colonia: "", ciudad: "", estado: "", cp: "",
        referencia: "", hora1: "", hora2: "", forma: "", detalle: "", empaque: "", adjunta_factura: "" },
      detalle: { condiciones: "", asesor: usuario.nombre, levanto: usuario.nombre, medio: "", lab: "", autorizacion: "", reglamentos: "No aplicables",
        metodo_pago: "", forma_pago: "", uso_cfdi: "", fecha_envio_enlace: "", factura: "", otros: "" },
      observaciones: ""
    };
  }

  function hayAlgo() { return estado && estado.tipo > 0; }

  var guardarBorrador = debounce(function () {
    if (!hayAlgo() || guardando) return;
    estado.guardado = Date.now();
    try {
      localStorage.setItem(claveBorrador, JSON.stringify(estado));
    } catch (e) {
      return;
    }
    pintarBorrador();
  }, 350);

  function cambio() {
    guardarBorrador();
    pintarResumen();
    pintarPasos();
  }

  function leerBorrador() {
    try {
      var b = JSON.parse(localStorage.getItem(claveBorrador) || "null");
      if (!b || b.version !== VERSION_BORRADOR || !b.tipo || !b.guardado || Date.now() - b.guardado > DIAS_BORRADOR * 86400000) return null;
      return b;
    } catch (e) {
      return null;
    }
  }

  function borrarBorrador() {
    try { localStorage.removeItem(claveBorrador); } catch (e) { /* sin almacenamiento */ }
  }

  function pintarBorrador() {
    var e = $("pc_borrador");
    vaciar(e);
    $("pc_descartar").hidden = !hayAlgo();
    if (hayAlgo() && estado.guardado) {
      agregar(e, [ico("fa-check-circle"), " Borrador guardado en este navegador"]);
      e.title = new Date(estado.guardado).toLocaleString("es-MX");
    }
  }

  // ===================================================================== pasos

  function noExistencias() { return estado.tipo !== 4; }
  function docsDelTipo() { return opciones.documentos_tipo[estado.tipo] || null; }
  function pasosActivos() { return PASOS.filter(function (p) { return !p.si || p.si(); }); }
  function indicePaso(id) {
    var ps = pasosActivos();
    for (var i = 0; i < ps.length; i++) if (ps[i].id === id) return i;
    return -1;
  }

  //Mensajes de lo que falta en un paso (vacío = completo). Las mismas reglas que valida el servidor.
  function validar(paso) {
    var m = [];
    var e = estado;
    switch (paso) {
      case "tipo":
        if (!e.tipo) m.push("Elija el tipo de pedido.");
        break;
      case "cliente":
        if (e.cliente.modo === "existente" && !e.cliente.id) m.push("Elija un cliente.");
        else if (e.cliente.modo === "nuevo" && !e.cliente.nuevo.nombre.trim()) m.push("Escriba el nombre del cliente nuevo.");
        else if (!e.cliente.modo) m.push("Elija un cliente o registre uno nuevo.");
        break;
      case "productos":
        if (!e.productos.length) m.push("Agregue al menos un producto.");
        if (e.productos.length > opciones.max_lineas) m.push("El pedido tiene más de " + opciones.max_lineas + " productos.");
        e.productos.forEach(function (p, i) {
          if (p.inactivo) m.push("«" + p.codigo + "» ya no está activo en el catálogo: quítelo del pedido.");
          if (!/^\d+$/.test(String(p.cantidad)) || +p.cantidad < 1 || +p.cantidad > 1000000) {
            m.push("Revise la cantidad del producto " + (i + 1) + " (" + p.codigo + ").");
          }
        });
        break;
      case "documentos":
        var d = docsDelTipo();
        if (d) {
          d.requeridos.forEach(function (c) {
            if (!archivos[c]) m.push("Adjunte: " + nombreDoc(c) + ".");
          });
        }
        break;
      case "facturacion":
        if (!e.facturacion.modo) m.push("Elija los datos de facturación o capture unos nuevos.");
        else if (!e.facturacion.razon.trim()) m.push("Falta la razón social.");
        break;
      case "entrega":
        if (!e.entrega.modo) m.push("Elija la dirección de entrega o capture una nueva.");
        else if (!e.entrega.calle.trim() && !e.entrega.ciudad.trim()) m.push("Falta la dirección (al menos la calle o la ciudad).");
        if (!e.entrega.empaque) m.push("Elija el empaque.");
        if (!e.entrega.adjunta_factura) m.push("Indique si la entrega lleva factura o recibo.");
        ["hora1", "hora2"].forEach(function (k) {
          if (e.entrega[k] && !/^([01]\d|2[0-3]):[0-5]\d$/.test(e.entrega[k])) m.push("Revise el horario de recepción.");
        });
        break;
      case "detalle":
        if (e.detalle.fecha_envio_enlace && !/^\d{4}-\d{2}-\d{2}$/.test(e.detalle.fecha_envio_enlace)) m.push("Revise la fecha de envío a enlace.");
        break;
    }
    return m;
  }

  function pendientes() {
    var r = [];
    pasosActivos().forEach(function (p) {
      if (p.id !== "revisar" && validar(p.id).length) r.push(p.id);
    });
    return r;
  }

  function irA(id) {
    if (indicePaso(id) < 0) id = "tipo";
    estado.paso = id;
    estado.visitados[id] = true;
    pintarTodo();
    var arriba = $("pc_pasos").getBoundingClientRect().top + window.pageYOffset - 70;
    if (window.pageYOffset > arriba) window.scrollTo(0, Math.max(0, arriba));
    guardarBorrador();
    //Foco al primer campo útil del paso
    setTimeout(function () {
      var f = $("pc_contenido").querySelector("[data-foco]") || null;
      if (f && f.focus) f.focus();
    }, 30);
  }

  //Avanza validando cada paso intermedio; se detiene en el primero incompleto
  function avanzarA(id) {
    var ps = pasosActivos();
    var desde = indicePaso(estado.paso), hasta = indicePaso(id);
    for (var i = desde; i < hasta; i++) {
      var m = validar(ps[i].id);
      if (m.length) {
        errores[ps[i].id] = m;
        if (ps[i].id !== estado.paso) irA(ps[i].id);
        else pintarContenido();
        return;
      }
      errores[ps[i].id] = null;
    }
    irA(id);
  }

  function siguiente() {
    var ps = pasosActivos();
    var i = indicePaso(estado.paso);
    if (i < ps.length - 1) avanzarA(ps[i + 1].id);
  }

  function atras() {
    var ps = pasosActivos();
    var i = indicePaso(estado.paso);
    if (i > 0) irA(ps[i - 1].id);
  }

  // ===================================================================== pintar

  function pintarTodo() {
    pintarPasos();
    pintarContenido();
    pintarResumen();
    pintarBorrador();
  }

  function pintarPasos() {
    var nav = vaciar($("pc_pasos"));
    var ps = pasosActivos();
    var actual = indicePaso(estado.paso);
    ps.forEach(function (p, i) {
      var completo = p.id !== "revisar" && !validar(p.id).length;
      var clase = i === actual ? "actual" : (estado.visitados[p.id] && errores[p.id] && errores[p.id].length ? "error" : (completo && estado.visitados[p.id] ? "hecho" : ""));
      var habilitado = !!estado.tipo || p.id === "tipo";
      nav.appendChild(h("button", { type: "button", class: clase, disabled: !habilitado, "aria-current": i === actual ? "step" : null,
        onclick: function () { if (i < actual || estado.visitados[p.id]) irA(p.id); else avanzarA(p.id); } },
        [h("span", { class: "num" }, clase === "hecho" ? ico("fa-check") : String(i + 1)), p.titulo]));
    });
    //Si los nombres no caben, solo el paso actual conserva el suyo (los demás quedan con su número)
    //y si tampoco así caben, todos quedan solo con su número (el nombre del paso es el título de la tarjeta)
    nav.classList.remove("compacto", "mini");
    if (nav.scrollWidth > nav.clientWidth) nav.classList.add("compacto");
    if (nav.scrollWidth > nav.clientWidth) nav.classList.add("mini");
    //Si aun así no cabe, la barra se desplaza: el paso actual siempre queda completo a la vista
    var b = nav.children[actual];
    if (b && nav.scrollWidth > nav.clientWidth) {
      var izq = b.offsetLeft; //.pc-pasos es position: relative
      if (izq < nav.scrollLeft || izq + b.offsetWidth > nav.scrollLeft + nav.clientWidth) {
        nav.scrollLeft = Math.max(0, izq - (nav.clientWidth - b.offsetWidth) / 2);
      }
    }
  }

  window.addEventListener("resize", debounce(function () { if (estado) pintarPasos(); }, 150));

  function pintarContenido() {
    var c = vaciar($("pc_contenido"));
    vistaProd = null;
    ultimoCtl = null;
    filasCarrito = {};
    var paso = estado.paso;
    var m = errores[paso];
    if (m && m.length) {
      //Se recalcula: si ya se corrigió, desaparece
      m = validar(paso);
      errores[paso] = m;
    }
    if (m && m.length) {
      c.appendChild(h("div", { class: "pc-errores", role: "alert" },
        [h("b", { text: "Para continuar:" }), h("ul", null, m.map(function (t) { return h("li", { text: t }); }))]));
    }
    var fn = { tipo: pasoTipo, cliente: pasoCliente, productos: pasoProductos, documentos: pasoDocumentos, facturacion: pasoFacturacion,
      entrega: pasoEntrega, detalle: pasoDetalle, revisar: pasoRevisar }[paso];
    fn(c);

    var ps = pasosActivos();
    var i = indicePaso(paso);
    $("pc_nav").hidden = !estado.tipo || paso === "revisar";
    $("pc_atras").style.visibility = i > 0 ? "visible" : "hidden";
    var sig = ps[i + 1];
    vaciar($("pc_siguiente"));
    agregar($("pc_siguiente"), sig ? ["Siguiente: " + sig.titulo + " ", ico("fa-arrow-right")] : null);
    $("pc_siguiente").hidden = !sig;
    var sub = $("pc_sub");
    sub.textContent = estado.tipo ? "Pedido " + nombreTipo(estado.tipo) + " · paso " + (i + 1) + " de " + ps.length
      : "Complete los pasos; puede regresar a cualquiera antes de guardar.";
  }

  function nombreTipo(t) {
    var r = "";
    opciones.tipos.forEach(function (x) { if (x.id === t) r = x.nombre; });
    return r || ({ 1: "Comercial", 2: "Licitación", 3: "Muestras", 4: "Existencias" })[t] || "";
  }
  function nombreDoc(campo) {
    var r = campo;
    opciones.documentos.forEach(function (d) { if (d.campo === campo) r = d.nombre; });
    return r;
  }

  function titulo(c, texto, ayuda) {
    c.appendChild(h("h2", { text: texto }));
    c.appendChild(h("p", { class: "pc-ayuda", text: ayuda || "" }));
  }

  //Formulario ligado a un objeto del estado: cada campo escribe en obj[clave] al teclear
  function formulario(defs, obj, alCambiar, opc) {
    opc = opc || {};
    var f = h("div", { class: "pc-form" });
    defs.forEach(function (d, i) {
      var clave = d[0], et = d[1], ancho = d[2], o = d[3] || {};
      var id = "pc_f_" + (opc.prefijo || "") + clave;
      var input = h("input", { type: o.correo ? "email" : o.tel ? "tel" : "text", id: id, maxlength: o.max || null, value: obj[clave] || "",
        inputmode: o.num ? "numeric" : null, autocomplete: "off", "data-foco": i === 0 && opc.foco ? true : null,
        oninput: function () {
          var v = this.value;
          if (o.mayus) { v = v.toUpperCase(); if (v !== this.value) this.value = v; }
          obj[clave] = v;
          this.classList.remove("pc-invalido");
          if (alCambiar) alCambiar(clave);
          cambio();
        } });
      if (o.req && opc.marcar && !String(obj[clave] || "").trim()) input.classList.add("pc-invalido");
      f.appendChild(h("div", { class: "pc-campo " + ancho }, [
        h("label", { for: id }, [et, o.req ? h("span", { class: "req", text: " *" }) : null]), input]));
    });
    return f;
  }

  //Botones de opción única (segmentos)
  function segmentos(lista, valor, alElegir, invalido) {
    var s = h("div", { class: "pc-segmentos" + (invalido ? " pc-invalido" : ""), role: "radiogroup" });
    lista.forEach(function (op) {
      s.appendChild(h("button", { type: "button", role: "radio", "aria-checked": op[0] === valor ? "true" : "false", class: op[0] === valor ? "elegido" : "",
        onclick: function () { alElegir(op[0]); } }, op[1]));
    });
    return s;
  }

  // ---------------------------------------------------------------- paso: tipo

  function pasoTipo(c) {
    titulo(c, "¿Qué tipo de pedido es?", "El tipo define qué datos y documentos se piden en los siguientes pasos.");
    var g = h("div", { class: "pc-tipos", role: "radiogroup" });
    opciones.tipos.forEach(function (t, i) {
      var info = TIPOS_INFO[t.id] || { icono: "fa-file-o", texto: "" };
      var docs = opciones.documentos_tipo[t.id];
      g.appendChild(h("button", { type: "button", role: "radio", "aria-checked": estado.tipo === t.id ? "true" : "false",
        class: "pc-opcion" + (estado.tipo === t.id ? " elegida" : ""), "data-foco": i === 0 ? true : null,
        onclick: function () { elegirTipo(t.id); } }, [
        h("span", { class: "ico" }, ico(info.icono)), h("b", { text: t.nombre }), h("small", { text: info.texto }),
        info.chip ? h("span", { class: "pc-chip verde", text: info.chip }) : null,
        docs ? h("span", { class: "pc-chip ambar" }, [ico("fa-paperclip"), " " + docs.requeridos.length + " documento" + (docs.requeridos.length > 1 ? "s" : "")]) : null
      ]));
    });
    c.appendChild(g);
  }

  function elegirTipo(t) {
    if (hayAlgo() && estado.tipo !== t && estado.tipo && (t === 4 || estado.tipo === 4)) {
      aviso(t === 4 ? "Los pedidos de existencias no llevan cliente, entrega ni pago: esos datos no se usarán." :
        "Ahora el pedido necesita cliente, facturación y entrega.", "", 5000);
    }
    //Si había un borrador sin decidir, el pedido nuevo lo reemplaza: se puede deshacer
    if (!$("pc_restaurar").hidden && borradorPendiente) {
      var anterior = borradorPendiente;
      $("pc_restaurar").hidden = true;
      deshacer("Empezó un pedido nuevo; el pedido sin terminar se descartó.", function () { restaurar(anterior); guardarBorrador(); });
    }
    borradorPendiente = null;
    estado.tipo = t;
    if (!estado.inicio) estado.inicio = Date.now();
    errores = {};
    pintarTodo();
    guardarBorrador();
    setTimeout(siguiente, 160);
  }

  // ---------------------------------------------------------------- paso: cliente

  function pasoCliente(c) {
    var cl = estado.cliente;
    titulo(c, "¿Para qué cliente es el pedido?", "Busque por nombre, número de cliente o RFC. Si no existe, regístrelo aquí mismo.");

    if (cl.modo === "existente" && cl.id) {
      c.appendChild(h("div", { class: "pc-elegido" }, [
        h("span", { class: "pc-avatar", text: iniciales(cl.nombre) }),
        h("div", { class: "principal", style: "flex: 1;" }, [
          h("b", { style: "font-size: 15px; color: #2A3F54; display: block;", text: cl.nombre }),
          h("span", { class: "pc-codigo", text: [cl.numero ? "No. " + cl.numero : "", cl.rfc, cl.ciudad, cl.lugar].filter(Boolean).join(" · ") })
        ]),
        h("button", { type: "button", class: "pc-btn pc-btn-sec", onclick: function () { cambiarCliente(); } }, [ico("fa-exchange"), " Cambiar"])
      ]));
      if (clienteDatos && clienteDatos.id === cl.id) {
        c.appendChild(h("p", { class: "pc-ayuda", style: "margin-top: 10px;",
          text: clienteDatos.facturacion.length + " dato(s) de facturación y " + clienteDatos.entregas.length + " dirección(es) de entrega registrados." }));
      }
      return;
    }

    if (cl.modo === "nuevo") {
      c.appendChild(h("div", { class: "pc-subtitulo", text: "Cliente nuevo" }));
      c.appendChild(formulario(CAMPOS_CLIENTE, cl.nuevo, null, { prefijo: "cli_", foco: true, marcar: !!errores.cliente }));
      c.appendChild(h("div", { class: "pc-info", text: "El cliente se registra al guardar el pedido, con el lugar de su usuario. En los siguientes pasos puede usar estos datos para la facturación y la entrega." }));
      c.appendChild(h("div", { style: "margin-top: 14px;" }, h("button", { type: "button", class: "pc-btn pc-btn-txt",
        onclick: function () { cl.modo = ""; cambio(); pintarContenido(); } }, [ico("fa-search"), " Mejor buscar un cliente existente"])));
      return;
    }

    var entrada = h("input", { type: "search", id: "pc_cli_texto", placeholder: "Nombre, número de cliente o RFC", autocomplete: "off", "data-foco": true,
      "aria-label": "Buscar cliente" });
    var cargando = h("span", { class: "pc-cargando", hidden: true }, ico("fa-circle-o-notch fa-spin"));
    var subt = h("div", { class: "pc-subtitulo", text: "Sus clientes recientes" });
    var lista = h("div", { class: "pc-lista", role: "listbox" });
    c.appendChild(h("div", { class: "pc-buscador" }, [ico("fa-search"), entrada, cargando]));
    c.appendChild(subt);
    c.appendChild(lista);
    c.appendChild(h("div", { style: "margin-top: 14px;" }, h("button", { type: "button", class: "pc-btn pc-btn-sec",
      onclick: function () {
        cl.modo = "nuevo";
        cl.id = 0;
        if (!cl.nuevo.nombre && entrada.value.trim() && !/^\d+$/.test(entrada.value.trim())) cl.nuevo.nombre = entrada.value.trim();
        //Las direcciones elegidas eran de otro cliente: el servidor las rechazaría
        if (estado.facturacion.modo === "existente") limpiarDireccion(estado.facturacion);
        if (estado.entrega.modo === "existente") limpiarDireccion(estado.entrega);
        cambio();
        pintarContenido();
      } }, [ico("fa-user-plus"), " Registrar cliente nuevo"])));

    var ultimo = 0;
    var resultados = [];
    var textoMostrado = null;   //texto al que corresponden los resultados en pantalla
    var elegirAlLlegar = false; //Enter antes de que llegaran los resultados del texto actual
    function mostrar(r, texto) {
      vaciar(lista);
      textoMostrado = texto;
      resultados = r.clientes || [];
      subt.textContent = texto ? "Resultados" : "Sus clientes recientes";
      if (!resultados.length) {
        lista.appendChild(h("div", { class: "pc-vacio" }, [ico(texto ? "fa-search" : "fa-users"),
          texto ? "No se encontró ningún cliente con «" + texto + "». Revise la escritura o regístrelo como nuevo." :
            "Aún no tiene pedidos guardados. Escriba arriba para buscar un cliente."]));
        return;
      }
      resultados.forEach(function (x, i) {
        lista.appendChild(h("button", { type: "button", class: "pc-fila" + (i === 0 && texto ? " activa" : ""), role: "option",
          onclick: function () { elegirCliente(x); } }, [
          h("span", { class: "pc-avatar", style: "width: 34px; height: 34px; flex-basis: 34px; font-size: 12px;", text: iniciales(x.nombre) }),
          h("span", { class: "principal" }, [h("span", { class: "nombre", text: x.nombre }),
            h("span", { class: "meta", text: [x.numero ? "No. " + x.numero : "", x.rfc, x.ciudad].filter(Boolean).join(" · ") })]),
          x.lugar ? h("span", { class: "pc-chip azul", text: x.lugar }) : null,
          ico("fa-chevron-right")
        ]));
      });
      if (r.mas) lista.appendChild(h("div", { class: "pc-mas", text: "Hay más resultados: escriba más letras para afinar la búsqueda." }));
    }
    function buscar() {
      var texto = entrada.value.trim();
      if (texto.length === 1) return;
      if (!texto && recientes) { mostrar(recientes, ""); return; }
      var n = ++ultimo;
      cargando.hidden = false;
      api("clientes", { texto: texto }).then(function (r) {
        if (n !== ultimo) return;
        cargando.hidden = true;
        if (!r.ok) { elegirAlLlegar = false; errorRespuesta(r); return; }
        if (!texto) recientes = r;
        mostrar(r, texto);
        if (elegirAlLlegar && texto && texto === entrada.value.trim() && resultados.length) elegirCliente(resultados[0]);
        elegirAlLlegar = false;
      });
    }
    var buscarLuego = debounce(buscar, 280);
    entrada.addEventListener("input", function () { elegirAlLlegar = false; buscarLuego(); });
    entrada.addEventListener("keydown", function (e) {
      if (e.key !== "Enter" || !entrada.value.trim()) return;
      e.preventDefault();
      //Los resultados en pantalla pueden ser de un texto anterior: se elige solo cuando correspondan al actual
      if (textoMostrado === entrada.value.trim()) {
        if (resultados.length) elegirCliente(resultados[0]);
      } else {
        elegirAlLlegar = true;
        buscar();
      }
    });
    if (recientes) mostrar(recientes, ""); else { lista.appendChild(h("div", { class: "pc-esqueleto", style: "margin: 14px;" })); buscar(); }
  }

  //Vuelve a la búsqueda. Se conserva el id: si elige de nuevo el mismo cliente, sus direcciones siguen elegidas.
  function cambiarCliente() {
    estado.cliente.modo = "";
    cambio();
    pintarContenido();
  }

  function elegirCliente(x) {
    var cl = estado.cliente;
    var otro = cl.id !== x.id;
    cl.modo = "existente";
    cl.id = x.id; cl.numero = x.numero; cl.nombre = x.nombre; cl.rfc = x.rfc; cl.ciudad = x.ciudad; cl.lugar = x.lugar;
    if (otro) {
      //Las direcciones elegidas eran del cliente anterior
      limpiarDireccion(estado.facturacion);
      limpiarDireccion(estado.entrega);
    }
    cambio();
    cargarCliente(true).then(function (ok) { if (ok) siguiente(); else pintarContenido(); });
  }

  function limpiarDireccion(d) {
    var conservar = { empaque: 1, adjunta_factura: 1 };
    Object.keys(d).forEach(function (k) {
      if (conservar[k]) return;
      d[k] = k === "id" ? 0 : k === "original" ? null : "";
    });
  }

  //Datos de facturación y entrega del cliente elegido. elegirPorDefecto: preselecciona las del último pedido.
  function cargarCliente(elegirPorDefecto) {
    var cl = estado.cliente;
    if (cl.modo !== "existente" || !cl.id) { clienteDatos = null; return Promise.resolve(true); }
    function defectos() {
      if (!elegirPorDefecto) return;
      if (!estado.facturacion.modo && clienteDatos.facturacion.length === 1) usarFacturacion(clienteDatos.facturacion[0]);
      if (!estado.entrega.modo) {
        var activa = clienteDatos.entregas.filter(function (e) { return e.activa; })[0];
        if (activa) usarEntrega(activa);
      }
    }
    if (clienteDatos && clienteDatos.id === cl.id) { defectos(); cambio(); return Promise.resolve(true); }
    var pedido = cl.id;
    return api("cliente", { id: pedido }).then(function (r) {
      if (!r.ok) { errorRespuesta(r); return false; }
      //Si mientras tanto eligió otro cliente, esta respuesta ya no sirve
      if (!estado || estado.cliente.id !== pedido) return false;
      clienteDatos = r.cliente;
      defectos();
      cambio();
      return true;
    });
  }

  // ---------------------------------------------------------------- paso: productos

  function cargarCatalogo() {
    if (catalogo) return Promise.resolve(catalogo);
    if (catalogoPromesa) return catalogoPromesa;
    catalogoPromesa = api("catalogo").then(function (r) {
      catalogoPromesa = null;
      if (!r.ok) { errorRespuesta(r); return null; }
      var lista = r.productos.map(function (p) {
        var o = { id: p[0], codigo: p[1], descripcion: p[2], tipo: p[3], subtipo: p[4], modelo: p[5], submodelo: p[6], tamano: p[7], color: p[8], precio: p[9] };
        o.busca = normalizar([o.codigo, o.descripcion, o.tipo, o.subtipo, o.modelo, o.submodelo, o.tamano, o.color].join(" "));
        return o;
      });
      var porId = {};
      lista.forEach(function (p) { porId[p.id] = p; });
      catalogo = { lista: lista, porId: porId };
      if (sincronizarLineas()) cambio();
      return catalogo;
    });
    return catalogoPromesa;
  }

  //Un borrador puede tener días: precio, código y nombre se toman del catálogo actual, y se marca lo que ya no está activo.
  //Devuelve true si algo cambió.
  function sincronizarLineas() {
    if (!catalogo || !estado) return false;
    var cambiado = false;
    estado.productos.forEach(function (l) {
      var p = catalogo.porId[l.id];
      var inactivo = !p;
      if (!!l.inactivo !== inactivo) { l.inactivo = inactivo; cambiado = true; }
      if (p && (l.precio !== p.precio || l.codigo !== p.codigo || l.nombre !== p.descripcion)) {
        l.precio = p.precio; l.codigo = p.codigo; l.nombre = p.descripcion;
        cambiado = true;
      }
    });
    return cambiado;
  }

  var filtros = { texto: "", tipo: "", modelo: "", tamano: "", color: "" };
  var FILTROS = [["tipo", "Tipo"], ["modelo", "Modelo"], ["tamano", "Tamaño"], ["color", "Color"]];

  //Vista viva del paso de productos: al agregar o quitar se actualizan la lista y los resultados sin volver a pintar
  //el buscador, para que la pantalla no se mueva. pintarContenido la reinicia.
  var vistaProd = null;
  var filasCarrito = {};
  var ultimoCtl = null;

  function pasoProductos(c) {
    titulo(c, "¿Qué productos lleva?", "Busque por código o descripción y agregue con Enter o con el botón +. Un producto va una sola vez; ajuste su cantidad en la lista.");
    var zonaBusqueda = h("div", { class: "pc-prod-buscar" });
    var carrito = h("section", { class: "pc-carrito", "aria-label": "Productos del pedido" });
    c.appendChild(h("div", { class: "pc-prod" }, h("div", { class: "pc-prod-grid" }, [zonaBusqueda, carrito])));
    pintarLineas(carrito);

    if (!catalogo) {
      zonaBusqueda.appendChild(h("div", { class: "pc-buscador" }, [ico("fa-search"),
        h("input", { type: "search", disabled: true, placeholder: "Cargando el catálogo de productos…" }),
        h("span", { class: "pc-cargando" }, ico("fa-circle-o-notch fa-spin"))]));
      cargarCatalogo().then(function (cat) {
        if (cat && estado.paso === "productos") { pintarContenido(); }
      });
      return;
    }

    var entrada = h("input", { type: "search", placeholder: "Código o descripción (por ejemplo: silla ejecutiva negra)", autocomplete: "off",
      value: filtros.texto, "data-foco": true, "aria-label": "Buscar producto" });
    zonaBusqueda.appendChild(h("div", { class: "pc-buscador" }, [ico("fa-search"), entrada]));
    //Último agregado: junto al buscador, con su cantidad. Ocupa siempre el mismo alto para que nada se recorra.
    var ultimo = h("div", { class: "pc-ultimo", "aria-live": "polite" });
    zonaBusqueda.appendChild(ultimo);
    var cajaFiltros = h("div", { class: "pc-filtros" });
    zonaBusqueda.appendChild(cajaFiltros);
    var res = h("div", { class: "pc-lista pc-resultados", role: "listbox" });
    zonaBusqueda.appendChild(res);

    var encontrados = [];
    function coincide(p, excepto) {
      for (var i = 0; i < FILTROS.length; i++) {
        var k = FILTROS[i][0];
        if (k !== excepto && filtros[k] && p[k] !== filtros[k]) return false;
      }
      return true;
    }
    function pintarFiltros() {
      vaciar(cajaFiltros);
      FILTROS.forEach(function (f) {
        var k = f[0];
        var valores = {};
        catalogo.lista.forEach(function (p) { if (p[k] && coincide(p, k)) valores[p[k]] = (valores[p[k]] || 0) + 1; });
        var sel = h("select", { class: filtros[k] ? "activo" : "", "aria-label": f[1],
          onchange: function () { filtros[k] = this.value; pintarFiltros(); buscar(); } },
          [h("option", { value: "", text: f[1] + ": todos" })].concat(Object.keys(valores).sort(function (a, b) { return a.localeCompare(b, "es"); }).map(function (v) {
            return h("option", { value: v, text: v + " (" + valores[v] + ")" });
          })));
        sel.value = filtros[k];
        cajaFiltros.appendChild(sel);
      });
      if (filtros.tipo || filtros.modelo || filtros.tamano || filtros.color) {
        cajaFiltros.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-txt",
          onclick: function () { filtros.tipo = filtros.modelo = filtros.tamano = filtros.color = ""; pintarFiltros(); buscar(); } }, [ico("fa-times"), " Quitar filtros"]));
      }
    }
    function buscar() {
      filtros.texto = entrada.value;
      var palabras = normalizar(entrada.value).split(/\s+/).filter(Boolean);
      var hayFiltro = palabras.length || filtros.tipo || filtros.modelo || filtros.tamano || filtros.color;
      vaciar(res);
      encontrados = [];
      if (!hayFiltro) {
        res.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-cubes"), catalogo.lista.length.toLocaleString("es-MX") + " productos activos en el catálogo. Escriba o use los filtros."]));
        return;
      }
      var total = 0;
      catalogo.lista.forEach(function (p) {
        if (!coincide(p)) return;
        for (var i = 0; i < palabras.length; i++) if (p.busca.indexOf(palabras[i]) < 0) return;
        total++;
        if (encontrados.length < MAX_RESULTADOS) encontrados.push(p);
      });
      if (!total) {
        res.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-search"), "Ningún producto coincide. Pruebe con menos palabras o quite filtros."]));
        return;
      }
      encontrados.forEach(function (p, i) {
        var linea = lineaDe(p.id);
        res.appendChild(h("button", { type: "button", class: "pc-fila" + (i === 0 && palabras.length ? " activa" : ""), role: "option",
          onclick: function () { agregarProducto(p); } }, [
          h("span", { class: "principal" }, [
            h("span", { class: "nombre", text: p.descripcion || "(sin descripción)" }),
            h("span", { class: "meta" }, [h("span", { class: "pc-codigo", text: p.codigo }), [p.modelo, p.tamano, p.color].filter(Boolean).length ? " · " + [p.modelo, p.tamano, p.color].filter(Boolean).join(" · ") : ""])
          ]),
          linea ? h("span", { class: "pc-chip verde" }, [ico("fa-check"), " En el pedido (" + linea.cantidad + ")"]) : null,
          precioChip(p.precio),
          h("span", { class: "pc-mas-btn", "aria-hidden": "true" }, ico("fa-plus"))
        ]));
      });
      if (total > encontrados.length) {
        res.appendChild(h("div", { class: "pc-mas", text: "Se muestran " + encontrados.length + " de " + total.toLocaleString("es-MX") + ". Escriba más palabras para afinar." }));
      }
    }
    entrada.addEventListener("input", debounce(buscar, 120));
    entrada.addEventListener("keydown", function (e) {
      if (e.key === "Enter") {
        e.preventDefault();
        //La búsqueda espera unos milisegundos tras teclear: se hace ya para no agregar un resultado del texto anterior
        buscar();
        if (encontrados.length && entrada.value.trim()) agregarProducto(encontrados[0]);
      }
    });

    function pintarUltimo(l, yaEstaba) {
      vaciar(ultimo);
      ultimoCtl = null;
      ultimo.className = "pc-ultimo" + (l ? " lleno" : "");
      if (!l) {
        ultimo.appendChild(h("span", { class: "pc-ultimo-txt" }, [ico("fa-keyboard-o"),
          " Enter agrega el primer resultado; escriba la cantidad y otro Enter para seguir buscando."]));
        return;
      }
      var ctl = controlCantidad(l, "ultimo");
      ultimoCtl = { id: l.id, input: ctl.input, caja: ctl.caja };
      agregar(ultimo, [
        h("span", { class: "pc-ultimo-ico" + (yaEstaba ? " ya" : "") }, ico(yaEstaba ? "fa-info" : "fa-check")),
        h("span", { class: "pc-ultimo-txt" }, [h("small", { text: yaEstaba ? "Ya estaba en el pedido: ajuste la cantidad" : "Agregado al pedido" }),
          h("b", { title: nombreLinea(l), text: nombreLinea(l) })]),
        h("span", { class: "pc-ultimo-cant" }, ctl.caja),
        h("button", { type: "button", class: "pc-btn pc-btn-txt pc-ultimo-ver", onclick: function () {
          var f = filasCarrito[l.id];
          if (f) f.fila.scrollIntoView({ block: "center", behavior: "smooth" });
        } }, ["Ver en la lista ", ico("fa-arrow-down")])
      ]);
    }

    vistaProd = {
      //Los resultados se repintan para la marca «En el pedido (n)», sin perder hasta dónde se había bajado
      marcas: function () {
        var arriba = res.scrollTop;
        buscar();
        res.scrollTop = arriba;
      },
      actualizar: function (l, yaEstaba) {
        vistaProd.marcas();
        pintarLineas(carrito);
        if (l) pintarUltimo(l, yaEstaba);
        else if (ultimoCtl && !lineaDe(ultimoCtl.id)) pintarUltimo(null);
        refrescarErroresProd();
      }
    };

    pintarUltimo(null);
    pintarFiltros();
    buscar();
  }

  function precioChip(precio) {
    if (precio === null || precio === undefined) return h("span", { class: "pc-chip ambar", title: "El producto aún no está dado de alta con precio: se agregará con precio 0.", text: "Sin precio" });
    if (+precio === 0) return h("span", { class: "pc-chip ambar", text: "$0.00" });
    return h("span", { class: "pc-precio", text: dinero(precio) });
  }

  //Nombre que se muestra de una línea: su descripción si se capturó (sin contar espacios), si no la del catálogo
  function nombreLinea(l) {
    return String(l.descripcion || "").trim() || l.nombre || l.codigo;
  }

  function lineaDe(id) {
    for (var i = 0; i < estado.productos.length; i++) if (estado.productos[i].id === id) return estado.productos[i];
    return null;
  }

  var resaltar = null;
  function agregarProducto(p) {
    var l = lineaDe(p.id);
    var yaEstaba = !!l;
    if (!l) {
      if (estado.productos.length >= opciones.max_lineas) { aviso("El pedido ya tiene el máximo de " + opciones.max_lineas + " productos.", "error"); return; }
      l = { id: p.id, codigo: p.codigo, nombre: p.descripcion, precio: p.precio, cantidad: 1, descripcion: "", observacion: "" };
      estado.productos.push(l);
      cambio();
    }
    resaltar = p.id;
    if (vistaProd) vistaProd.actualizar(l, yaEstaba);
    else pintarContenido();
    enfocarCantidad(p.id);
  }

  //La cantidad se escribe junto al buscador (último agregado) si está a la vista; si no, en la fila de la lista,
  //moviendo solo el desplazamiento interno de la lista y no la página
  function enfocarCantidad(id) {
    setTimeout(function () {
      if (ultimoCtl && ultimoCtl.id === id && ultimoCtl.caja.offsetParent !== null) {
        ultimoCtl.input.focus();
        ultimoCtl.input.select();
        return;
      }
      var f = filasCarrito[id];
      if (!f) return;
      mostrarEnCarrito(f.fila);
      try { f.input.focus({ preventScroll: true }); } catch (e) { f.input.focus(); }
      f.input.select();
    }, 30);
  }

  function mostrarEnCarrito(fila) {
    var cuerpo = fila.closest(".pc-carrito-cuerpo");
    if (!cuerpo || cuerpo.scrollHeight <= cuerpo.clientHeight) return;
    var rc = cuerpo.getBoundingClientRect(), rf = fila.getBoundingClientRect();
    var margen = 8;
    if (rf.top < rc.top + margen) cuerpo.scrollTop -= rc.top + margen - rf.top;
    else if (rf.bottom > rc.bottom) cuerpo.scrollTop += rf.bottom - rc.bottom + 6;
  }

  function enfocarBuscador() {
    var b = $("pc_contenido").querySelector(".pc-buscador input");
    if (b) { b.focus(); b.select(); }
  }

  //Una misma línea puede tener dos controles de cantidad (último agregado y su fila): se mantienen iguales
  function ponerCantidad(l, valor, origen) {
    var v = String(valor).trim();
    var ok = /^\d+$/.test(v) && +v >= 1 && +v <= 1000000;
    l.cantidad = ok ? +v : v;
    var f = filasCarrito[l.id];
    if (f) {
      f.caja.classList.toggle("pc-invalido", !ok);
      if (origen !== "carrito") f.input.value = v;
      f.importe.textContent = dinero((l.precio || 0) * (+l.cantidad || 0));
    }
    if (ultimoCtl && ultimoCtl.id === l.id) {
      ultimoCtl.caja.classList.toggle("pc-invalido", !ok);
      if (origen !== "ultimo") ultimoCtl.input.value = v;
    }
    pintarTotCarrito();
    refrescarErroresProd();
    marcasDiferidas();
    cambio();
  }

  //Mientras se escribe la cantidad, la marca «En el pedido (n)» de los resultados se actualiza al terminar
  var marcasDiferidas = debounce(function () { if (vistaProd) vistaProd.marcas(); }, 250);

  //El aviso «Para continuar» del paso se actualiza sin repintar el paso: se quita al corregirlo
  function refrescarErroresProd() {
    if (!estado || estado.paso !== "productos" || !errores.productos || !errores.productos.length) return;
    var caja = $("pc_contenido").querySelector(".pc-errores");
    if (!caja) return;
    errores.productos = validar("productos");
    if (!errores.productos.length) { caja.parentNode.removeChild(caja); return; }
    var ul = caja.querySelector("ul");
    if (ul) agregar(vaciar(ul), errores.productos.map(function (t) { return h("li", { text: t }); }));
  }

  function controlCantidad(l, origen) {
    var input = h("input", { type: "number", id: origen === "carrito" ? "pc_cant_" + l.id : null, min: 1, max: 1000000, step: 1, value: l.cantidad,
      "aria-label": "Cantidad de " + l.codigo,
      oninput: function () { ponerCantidad(l, this.value, origen); },
      onkeydown: function (e) { if (e.key === "Enter") { e.preventDefault(); enfocarBuscador(); } } });
    function sumar(n) {
      var v = Math.max(1, Math.min(1000000, (parseInt(input.value, 10) || 0) + n));
      input.value = v;
      ponerCantidad(l, v, origen);
    }
    var caja = h("div", { class: "pc-cantidad" }, [h("button", { type: "button", "aria-label": "Menos", onclick: function () { sumar(-1); } }, "−"), input,
      h("button", { type: "button", "aria-label": "Más", onclick: function () { sumar(1); } }, "+")]);
    return { input: input, caja: caja };
  }

  function pintarTotCarrito() {
    var e = $("pc_car_tot");
    if (!e) return;
    var t = totales();
    vaciar(e);
    agregar(e, [t.piezas.toLocaleString("es-MX") + " pzas. · Subtotal ", h("b", { text: dinero(t.subtotal) })]);
  }

  function pintarLineas(zona) {
    var ps = estado.productos;
    var previo = zona.querySelector(".pc-carrito-cuerpo");
    var arriba = previo ? previo.scrollTop : 0;
    vaciar(zona);
    filasCarrito = {};
    zona.appendChild(h("div", { class: "pc-carrito-cab" }, [
      h("div", { class: "pc-carrito-tit" }, [ico("fa-shopping-cart"), "Productos del pedido", h("span", { class: "pc-carrito-num", text: String(ps.length) })]),
      h("div", { class: "pc-carrito-tot", id: "pc_car_tot" })
    ]));
    var cuerpoCar = h("div", { class: "pc-carrito-cuerpo" });
    zona.appendChild(cuerpoCar);
    pintarTotCarrito();
    if (!ps.length) {
      cuerpoCar.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-shopping-basket"), "Aún no hay productos. Agréguelos con el buscador."]));
      return;
    }
    //Cada producto es una caja: nombre y quitar; código y precio; cantidad e importe; descripción y nota a todo el ancho
    var lista = h("div", { class: "pc-lineas", role: "list" });
    ps.forEach(function (l, i) {
      var importe = h("b", { class: "pc-linea-importe", text: dinero((l.precio || 0) * (+l.cantidad || 0)) });
      var ctl = controlCantidad(l, "carrito");
      var nombre = h("div", { class: "pc-linea-nombre", text: nombreLinea(l) });

      var extra = h("div", { class: "pc-linea-extra" });
      var btnDesc = h("button", { type: "button", "aria-expanded": "false" }, [ico("fa-pencil"), " Descripción"]);
      var btnNota = h("button", { type: "button", "aria-expanded": "false" }, [ico("fa-sticky-note-o"), " Nota para producción"]);
      function campo(etiqueta, ayuda, attrs) {
        var ta = h("textarea", attrs);
        extra.appendChild(h("div", { class: "pc-linea-campo" }, [h("label", { for: attrs.id }, [etiqueta, ayuda ? h("small", { text: " · " + ayuda }) : null]), ta]));
        return ta;
      }
      //Un campo con solo espacios cuenta como vacío
      function tiene(v) { return !!String(v || "").trim(); }
      function pintarExtra(enfocar) {
        vaciar(extra);
        var verD = !!l.verDescripcion || tiene(l.descripcion), verN = !!l.verObservacion || tiene(l.observacion);
        btnDesc.classList.toggle("activo", verD);
        btnDesc.setAttribute("aria-expanded", verD ? "true" : "false");
        btnNota.classList.toggle("activo", verN);
        btnNota.setAttribute("aria-expanded", verN ? "true" : "false");
        var foco = {};
        if (verD) {
          foco.desc = campo("Descripción en el pedido", "vacía = la del catálogo", { id: "pc_desc_" + l.id, class: "pc-control", maxlength: 2000,
            placeholder: l.nombre, value: l.descripcion, "aria-label": "Descripción en el pedido de " + l.codigo,
            oninput: function () { l.descripcion = this.value; nombre.textContent = nombreLinea(l); cambio(); } });
        }
        if (verN) {
          foco.nota = campo("Nota para producción", "", { id: "pc_nota_" + l.id, class: "pc-control", maxlength: 2000,
            placeholder: "Por ejemplo: tapiz especial, acabado, empaque individual…",
            value: l.observacion, "aria-label": "Nota para producción de " + l.codigo,
            oninput: function () { l.observacion = this.value; cambio(); } });
        }
        extra.hidden = !verD && !verN;
        if (enfocar && foco[enfocar]) foco[enfocar].focus();
      }
      //Abre o cierra el campo; si ya tiene texto se queda abierto para no esconder lo capturado.
      //Al cerrarlo vacío se descartan los espacios que hubiera, para que no viajen al pedido.
      btnDesc.addEventListener("click", function () {
        l.verDescripcion = !(l.verDescripcion || tiene(l.descripcion)) || tiene(l.descripcion);
        if (!l.verDescripcion && l.descripcion) { l.descripcion = ""; nombre.textContent = nombreLinea(l); cambio(); }
        pintarExtra(l.verDescripcion ? "desc" : null);
      });
      btnNota.addEventListener("click", function () {
        l.verObservacion = !(l.verObservacion || tiene(l.observacion)) || tiene(l.observacion);
        if (!l.verObservacion && l.observacion) { l.observacion = ""; cambio(); }
        pintarExtra(l.verObservacion ? "nota" : null);
      });
      pintarExtra();

      var caja = h("div", { class: "pc-linea" + (resaltar === l.id ? " nuevo" : "") + (l.inactivo ? " inactivo" : ""), role: "listitem" }, [
        h("div", { class: "pc-linea-cab" }, [
          nombre,
          h("button", { type: "button", class: "pc-btn pc-btn-txt peligro", title: "Quitar", "aria-label": "Quitar " + l.codigo,
            onclick: function () { quitarProducto(i); } }, ico("fa-trash-o"))
        ]),
        h("div", { class: "pc-linea-meta" }, [h("span", { class: "pc-codigo", text: l.codigo }),
          l.precio !== null ? h("span", { text: dinero(l.precio) + " c/u" }) : null,
          l.inactivo ? h("span", { class: "pc-chip rojo", text: "Ya no está activo: quítelo" })
          : l.precio === null ? h("span", { class: "pc-chip ambar", text: "Sin precio en catálogo" }) : null]),
        h("div", { class: "pc-linea-ctl" }, [
          h("div", { class: "pc-linea-dato" }, [h("span", { text: "Cantidad" }), ctl.caja]),
          h("div", { class: "pc-linea-dato der" }, [h("span", { text: "Importe" }), importe])
        ]),
        h("div", { class: "pc-linea-acc" }, [btnDesc, btnNota]),
        extra
      ]);
      filasCarrito[l.id] = { fila: caja, input: ctl.input, caja: ctl.caja, importe: importe };
      lista.appendChild(caja);
    });
    resaltar = null;
    cuerpoCar.appendChild(lista);
    cuerpoCar.scrollTop = arriba;
    var sinPrecio = ps.filter(function (l) { return l.precio === null || +l.precio === 0; }).length;
    if (sinPrecio) {
      zona.appendChild(h("div", { class: "pc-carrito-pie" }, h("div", { class: "pc-info",
        text: sinPrecio + " producto(s) sin precio en el catálogo: se guardan con precio 0 (igual que en la captura anterior) y el importe se ajusta después." })));
    }
  }

  function repintarProductos() {
    if (vistaProd) vistaProd.actualizar(null);
    else pintarContenido();
  }

  function quitarProducto(i) {
    var l = estado.productos.splice(i, 1)[0];
    cambio();
    repintarProductos();
    deshacer("Se quitó «" + l.codigo + "».", function () {
      //Si ya lo volvió a agregar, no se duplica
      if (!estado || lineaDe(l.id)) return;
      estado.productos.splice(Math.min(i, estado.productos.length), 0, l);
      cambio();
      //El aviso dura unos segundos: si ya pasó a Revisar, su tabla de productos también se actualiza
      if (estado.paso === "productos") repintarProductos();
      else if (estado.paso === "revisar") pintarContenido();
    });
  }

  function deshacer(texto, fn) {
    var caja = $("pc-avisos");
    var a = h("div", { class: "pc-aviso" }, [ico("fa-info-circle"), h("div", null, [texto + " ",
      h("a", { href: "#", onclick: function (e) { e.preventDefault(); fn(); if (a.parentNode) a.parentNode.removeChild(a); } }, "Deshacer")])]);
    caja.appendChild(a);
    setTimeout(function () { if (a.parentNode) a.parentNode.removeChild(a); }, 7000);
  }

  // ---------------------------------------------------------------- paso: documentos

  function pasoDocumentos(c) {
    var d = docsDelTipo();
    titulo(c, "Documentos del pedido", "Adjunte los documentos de " + nombreTipo(estado.tipo).toLowerCase() + ". Se suben al guardar el pedido.");
    var g = h("div", { class: "pc-docs" });
    d.requeridos.concat(d.opcionales).forEach(function (campo) {
      var req = d.requeridos.indexOf(campo) >= 0;
      var f = archivos[campo];
      var input = h("input", { type: "file", hidden: true, accept: opciones.extensiones.map(function (x) { return "." + x; }).join(","),
        onclick: function (e) { e.stopPropagation(); },
        onchange: function () { if (this.files && this.files[0]) ponerArchivo(campo, this.files[0]); } });
      var caja = h("div", { class: "pc-doc" + (f ? " listo" : "") + (!f && req && errores.documentos ? " pc-invalido" : ""), tabindex: f ? null : 0, role: f ? null : "button",
        "aria-label": f ? null : "Adjuntar " + nombreDoc(campo) }, [
        h("b", null, [nombreDoc(campo), " ", h("span", { class: "pc-chip " + (req ? "rojo" : ""), text: req ? "Requerido" : "Opcional" })]),
        f ? h("div", { class: "archivo" }, [ico("fa-file-text-o"), h("span", { style: "flex: 1;", text: f.name + " · " + pesoTexto(f.size) }),
          h("button", { type: "button", class: "pc-btn pc-btn-txt peligro", "aria-label": "Quitar archivo",
            onclick: function (e) { e.stopPropagation(); delete archivos[campo]; cambio(); pintarContenido(); } }, ico("fa-times"))])
          : h("div", { class: "pc-codigo", style: "margin-top: 6px;" }, [ico("fa-cloud-upload"), " Arrastre el archivo aquí o haga clic para elegirlo"]),
        input
      ]);
      if (!f) {
        caja.addEventListener("click", function () { input.click(); });
        caja.addEventListener("keydown", function (e) { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); input.click(); } });
      }
      caja.addEventListener("dragover", function (e) { e.preventDefault(); caja.classList.add("arrastre"); });
      caja.addEventListener("dragleave", function () { caja.classList.remove("arrastre"); });
      caja.addEventListener("drop", function (e) {
        e.preventDefault();
        caja.classList.remove("arrastre");
        if (e.dataTransfer.files && e.dataTransfer.files[0]) ponerArchivo(campo, e.dataTransfer.files[0]);
      });
      g.appendChild(caja);
    });
    c.appendChild(g);
    c.appendChild(h("div", { class: "pc-info", text: "Formatos permitidos: " + opciones.extensiones.join(", ") + ". Máximo " + pesoTexto(opciones.max_bytes_archivo) +
      " por archivo." + (hayAlgo() && estado.guardado ? " Los documentos no se guardan en el borrador: si cierra la página, vuelva a adjuntarlos." : "") }));
  }

  function ponerArchivo(campo, f) {
    var ext = (f.name.split(".").pop() || "").toLowerCase();
    if (opciones.extensiones.indexOf(ext) < 0) { aviso("«" + f.name + "»: formato no permitido. Use " + opciones.extensiones.join(", ") + ".", "error"); return; }
    if (f.size > opciones.max_bytes_archivo) { aviso("«" + f.name + "» pesa " + pesoTexto(f.size) + "; el máximo es " + pesoTexto(opciones.max_bytes_archivo) + ".", "error"); return; }
    if (!f.size) { aviso("«" + f.name + "» está vacío.", "error"); return; }
    archivos[campo] = f;
    cambio();
    pintarContenido();
  }

  // ---------------------------------------------------------------- paso: facturación

  function usarFacturacion(f) {
    var d = estado.facturacion;
    d.modo = "existente";
    d.id = f.id;
    d.original = {};
    CAMPOS_FACTURACION.forEach(function (c) { d[c[0]] = f[c[0]] || ""; d.original[c[0]] = d[c[0]]; });
  }

  function facturacionCambio() {
    var d = estado.facturacion;
    if (d.modo !== "existente" || !d.original) return false;
    return CAMPOS_FACTURACION.some(function (c) { return String(d[c[0]]) !== String(d.original[c[0]]); });
  }

  //Datos del cliente para empezar una dirección nueva
  function datosCliente() {
    var cl = estado.cliente;
    if (cl.modo === "nuevo") {
      var n = cl.nuevo;
      return { razon: n.nombre, rfc: n.rfc, calle: n.calle, numero: n.numero_ext, interior: n.interior, colonia: n.colonia, ciudad: n.ciudad, estado: n.estado,
        cp: n.cp, telefono: n.telefono, email: n.email, contacto: n.nombre };
    }
    if (clienteDatos && clienteDatos.id === cl.id) {
      var c = clienteDatos;
      return { razon: c.nombre, rfc: c.rfc, calle: c.calle, numero: c.numero_ext, interior: c.interior, colonia: c.colonia, ciudad: c.ciudad, estado: c.estado,
        cp: c.cp, telefono: c.telefono, email: c.email, contacto: c.nombre };
    }
    return null;
  }

  function copiarDatos(destino, campos) {
    var o = datosCliente();
    if (!o) return;
    campos.forEach(function (c) {
      var k = c[0];
      if (o[k] !== undefined && o[k] !== null) destino[k] = String(o[k]).slice(0, (c[3] && c[3].max) || 256);
    });
  }

  function pasoFacturacion(c) {
    var d = estado.facturacion;
    titulo(c, "Datos de facturación", "Elija los datos con los que se factura este pedido o capture unos nuevos.");
    if (estado.cliente.modo === "existente" && (!clienteDatos || clienteDatos.id !== estado.cliente.id)) {
      c.appendChild(h("div", { class: "pc-esqueleto" }));
      cargarCliente(false).then(function (ok) { if (ok && estado.paso === "facturacion") pintarContenido(); });
      return;
    }
    var lista = estado.cliente.modo === "existente" ? clienteDatos.facturacion : [];
    if (!d.modo && !lista.length) {
      //Sin datos registrados: se empieza con los del cliente
      d.modo = "nueva";
      copiarDatos(d, CAMPOS_FACTURACION);
      cambio();
    }
    var g = h("div", { class: "pc-dirs", role: "radiogroup" });
    lista.forEach(function (f) {
      var eleg = d.modo === "existente" && d.id === f.id;
      g.appendChild(h("button", { type: "button", role: "radio", "aria-checked": eleg ? "true" : "false", class: "pc-dir" + (eleg ? " elegida" : ""),
        onclick: function () { usarFacturacion(f); cambio(); pintarContenido(); } }, [
        h("b", { text: f.razon || "(sin razón social)" }), f.rfc ? h("span", { class: "pc-codigo", text: f.rfc }) : null,
        h("div", { text: [[f.calle, f.numero].filter(Boolean).join(" "), f.colonia, f.ciudad, f.estado].filter(Boolean).join(", ") })]));
    });
    g.appendChild(h("button", { type: "button", class: "pc-dir nueva" + (d.modo === "nueva" ? " elegida" : ""),
      onclick: function () {
        if (d.modo !== "nueva") {
          limpiarDireccion(d);
          d.modo = "nueva";
          copiarDatos(d, CAMPOS_FACTURACION);
        }
        cambio();
        pintarContenido();
      } }, [ico("fa-plus"), lista.length ? "Otros datos de facturación" : "Capturar datos de facturación"]));
    c.appendChild(g);

    if (!d.modo) return;
    c.appendChild(h("div", { class: "pc-subtitulo", text: d.modo === "nueva" ? "Nuevos datos de facturación" : "Datos elegidos (puede corregirlos)" }));
    var aviso1 = h("div", { class: "pc-info", hidden: !facturacionCambio(), text: "Hay cambios: al guardar el pedido se actualizarán estos datos de facturación del cliente." });
    c.appendChild(formulario(CAMPOS_FACTURACION, d, function () { aviso1.hidden = !facturacionCambio(); }, { prefijo: "fac_", marcar: !!errores.facturacion }));
    c.appendChild(aviso1);
    if (d.modo === "nueva" && datosCliente()) {
      c.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-txt", style: "margin-top: 8px;",
        onclick: function () { copiarDatos(d, CAMPOS_FACTURACION); cambio(); pintarContenido(); } }, [ico("fa-clone"), " Copiar los datos del cliente"]));
    }
  }

  // ---------------------------------------------------------------- paso: entrega

  function usarEntrega(e) {
    var d = estado.entrega;
    d.modo = "existente";
    d.id = e.id;
    d.original = {};
    CAMPOS_ENTREGA.forEach(function (c) { d[c[0]] = e[c[0]] || ""; d.original[c[0]] = d[c[0]]; });
    //Horario y forma: los de la última vez como sugerencia
    d.hora1 = e.hora1 || "";
    d.hora2 = e.hora2 || "";
    d.forma = opciones.formas_entrega[e.forma] ? e.forma : "";
    d.detalle = e.detalle || "";
  }

  function pasoEntrega(c) {
    var d = estado.entrega;
    titulo(c, "¿A dónde y cómo se entrega?", "Elija una dirección del cliente o capture una nueva. La fecha de entrega se asigna después, en la consulta del pedido (como hasta ahora).");
    if (estado.cliente.modo === "existente" && (!clienteDatos || clienteDatos.id !== estado.cliente.id)) {
      c.appendChild(h("div", { class: "pc-esqueleto" }));
      cargarCliente(false).then(function (ok) { if (ok && estado.paso === "entrega") pintarContenido(); });
      return;
    }
    var marcar = !!errores.entrega;
    var lista = estado.cliente.modo === "existente" ? clienteDatos.entregas : [];
    if (!d.modo && !lista.length) {
      d.modo = "nueva";
      cambio();
    }
    var g = h("div", { class: "pc-dirs", role: "radiogroup" });
    lista.forEach(function (e) {
      var eleg = d.modo === "existente" && d.id === e.id;
      g.appendChild(h("button", { type: "button", role: "radio", "aria-checked": eleg ? "true" : "false", class: "pc-dir" + (eleg ? " elegida" : ""),
        onclick: function () { usarEntrega(e); cambio(); pintarContenido(); } }, [
        h("b", { text: [e.calle, e.numero].filter(Boolean).join(" ") || e.ciudad || "(sin calle)" }),
        h("div", { text: [e.colonia, e.ciudad, e.estado, e.cp ? "C.P. " + e.cp : ""].filter(Boolean).join(", ") }),
        e.contacto ? h("div", { class: "pc-codigo", text: "Recibe: " + e.contacto }) : null,
        e.activa ? h("span", { class: "pc-chip verde", text: "Última usada" }) : null]));
    });
    g.appendChild(h("button", { type: "button", class: "pc-dir nueva" + (d.modo === "nueva" ? " elegida" : ""),
      onclick: function () {
        if (d.modo !== "nueva") {
          limpiarDireccion(d);
          d.modo = "nueva";
        }
        cambio();
        pintarContenido();
      } }, [ico("fa-plus"), "Nueva dirección de entrega"]));
    c.appendChild(g);

    if (d.modo) {
      c.appendChild(h("div", { class: "pc-subtitulo", text: d.modo === "nueva" ? "Nueva dirección" : "Dirección elegida (puede corregirla)" }));
      c.appendChild(formulario(CAMPOS_ENTREGA, d, null, { prefijo: "ent_" }));
      if (marcar && !d.calle.trim() && !d.ciudad.trim()) {
        ["pc_f_ent_calle", "pc_f_ent_ciudad"].forEach(function (id) { var x = c.querySelector("#" + id); if (x) x.classList.add("pc-invalido"); });
      }
      if (d.modo === "nueva" && datosCliente()) {
        c.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-txt", style: "margin-top: 8px;",
          onclick: function () { copiarDatos(d, CAMPOS_ENTREGA); cambio(); pintarContenido(); } }, [ico("fa-clone"), " Copiar la dirección del cliente"]));
      }
    }

    c.appendChild(h("div", { class: "pc-subtitulo", text: "Cómo se entrega" }));
    var f = h("div", { class: "pc-form" });
    f.appendChild(h("div", { class: "pc-campo s12" }, [h("label", null, ["Empaque", h("span", { class: "req", text: " *" })]),
      segmentos(opciones.empaques.map(function (x) { return [x, x === "Paqueteria" ? "Paquetería" : x]; }), d.empaque,
        function (v) { d.empaque = v; cambio(); pintarContenido(); }, marcar && !d.empaque)]));
    var formas = [h("option", { value: "", text: "Sin especificar" })];
    Object.keys(opciones.formas_entrega).forEach(function (k) { formas.push(h("option", { value: k, text: opciones.formas_entrega[k] })); });
    var selForma = h("select", { id: "pc_f_forma", onchange: function () { d.forma = this.value; cambio(); } }, formas);
    selForma.value = d.forma;
    f.appendChild(h("div", { class: "pc-campo s4" }, [h("label", { for: "pc_f_forma", text: "Forma de entrega" }), selForma]));
    f.appendChild(h("div", { class: "pc-campo s8" }, [h("label", { for: "pc_f_detalle", text: "Detalle de la forma de entrega" }),
      h("input", { type: "text", id: "pc_f_detalle", maxlength: 100, value: d.detalle, placeholder: "Por ejemplo: paquetería y número de guía, transporte del cliente…",
        oninput: function () { d.detalle = this.value; cambio(); } })]));
    f.appendChild(h("div", { class: "pc-campo s3" }, [h("label", { for: "pc_f_h1", text: "Recibe desde" }),
      h("input", { type: "time", id: "pc_f_h1", value: d.hora1, oninput: function () { d.hora1 = this.value; cambio(); } })]));
    f.appendChild(h("div", { class: "pc-campo s3" }, [h("label", { for: "pc_f_h2", text: "Hasta" }),
      h("input", { type: "time", id: "pc_f_h2", value: d.hora2, oninput: function () { d.hora2 = this.value; cambio(); } })]));
    f.appendChild(h("div", { class: "pc-campo s6" }, [h("label", null, ["¿La entrega lleva factura o recibo?", h("span", { class: "req", text: " *" })]),
      segmentos([["1", "Sí"], ["2", "No"]], d.adjunta_factura, function (v) { d.adjunta_factura = v; cambio(); pintarContenido(); }, marcar && !d.adjunta_factura)]));
    c.appendChild(f);
    if (d.adjunta_factura === "2") {
      c.appendChild(h("div", { class: "pc-info", text: "Se registrará en el pedido la «Autorización de entrega sin factura o recibo»." }));
    }
    if (d.modo === "existente") {
      c.appendChild(h("div", { class: "pc-info", text: "Como hasta ahora, la dirección elegida queda como la activa del cliente y guarda este horario y forma de entrega." }));
    }
  }

  // ---------------------------------------------------------------- paso: detalle y pago

  function pasoDetalle(c) {
    var d = estado.detalle;
    titulo(c, "Detalle y pago", "Ningún dato de este paso es obligatorio; complete los que conozca.");
    function texto(clave, et, ancho, max, extra) {
      extra = extra || {};
      return h("div", { class: "pc-campo " + ancho }, [h("label", { for: "pc_f_d_" + clave, text: et }),
        h("input", { type: extra.tipo || "text", id: "pc_f_d_" + clave, maxlength: max, value: d[clave], placeholder: extra.ph || null, "data-foco": extra.foco || null,
          oninput: function () { d[clave] = this.value; cambio(); } })]);
    }
    function lista(clave, et, ancho, valores) {
      var sel = h("select", { id: "pc_f_d_" + clave, onchange: function () { d[clave] = this.value; cambio(); } },
        [h("option", { value: "", text: "Sin especificar" })].concat(valores.map(function (v) { return h("option", { value: v[0], text: v[1] }); })));
      sel.value = d[clave];
      return h("div", { class: "pc-campo " + ancho }, [h("label", { for: "pc_f_d_" + clave, text: et }), sel]);
    }
    c.appendChild(h("div", { class: "pc-subtitulo", text: "Detalle del pedido" }));
    c.appendChild(h("div", { class: "pc-form" }, [
      texto("condiciones", "Condiciones", "s4", 50, { ph: "Contado, crédito 30 días…", foco: true }),
      texto("asesor", "Asesor", "s4", 100), texto("levanto", "Levantó el pedido", "s4", 100),
      texto("medio", "Medio", "s4", 50, { ph: "Teléfono, correo, visita…" }), texto("lab", "LAB", "s4", 50),
      texto("autorizacion", "Autorización del ejecutivo de ventas", "s4", 100),
      texto("reglamentos", "Reglamentos legales y reglamentos aplicables", "s12", 256)
    ]));
    c.appendChild(h("div", { class: "pc-subtitulo", text: "Pago" }));
    var metodos = Object.keys(opciones.metodos_pago).map(function (k) { return [k, opciones.metodos_pago[k]]; });
    c.appendChild(h("div", { class: "pc-form" }, [
      lista("metodo_pago", "Método de pago", "s4", metodos),
      lista("forma_pago", "Forma de pago", "s3", opciones.formas_pago.map(function (v) { return [v, v]; })),
      lista("uso_cfdi", "Uso de CFDI", "s5", opciones.usos_cfdi.map(function (v) { return [v, v.replace(/\s+/g, " ")]; }))
    ]));
    c.appendChild(h("div", { class: "pc-subtitulo", text: "Envío a enlace" }));
    c.appendChild(h("div", { class: "pc-form" }, [
      texto("fecha_envio_enlace", "Fecha", "s4", 10, { tipo: "date" }),
      texto("factura", "Factura", "s4", 50), texto("otros", "Otros", "s4", 50)
    ]));
    c.appendChild(h("div", { class: "pc-info", text: "Si deja la fecha de envío vacía, se guarda la de hoy (como la captura anterior)." }));
  }

  // ---------------------------------------------------------------- paso: revisar

  function bloque(c, paso, tituloTxt, contenido, lleno) {
    var cab = h("div", { class: "pc-rev-cab" }, [h("b", { text: tituloTxt }),
      h("button", { type: "button", class: "pc-btn pc-btn-txt", onclick: function () { irA(paso); } }, [ico("fa-pencil"), " Editar"])]);
    var falta = paso !== "revisar" ? validar(paso) : [];
    var cuerpo = h("div", { class: "pc-rev-cuerpo" + (lleno ? " lleno" : "") }, contenido);
    if (falta.length) cuerpo = h("div", { class: "pc-rev-cuerpo lleno" }, h("span", { class: "pc-chip ambar" }, [ico("fa-exclamation-circle"), " " + falta[0]]));
    c.appendChild(h("div", { class: "pc-rev" }, [cab, cuerpo]));
  }
  function dato(et, valor) { return h("div", null, [h("span", { class: "et", text: et }), String(valor || "—")]); }

  function pasoRevisar(c) {
    titulo(c, "Revise y guarde el pedido", "Confirme los datos. Al guardar se asignan el No. de control y el No. de pedido.");
    var e = estado;
    var ex = e.tipo === 4;
    bloque(c, "tipo", "Tipo", [dato("Tipo de pedido", nombreTipo(e.tipo))]);
    if (!ex) {
      var cl = e.cliente;
      bloque(c, "cliente", "Cliente", cl.modo === "nuevo"
        ? [dato("Cliente nuevo", cl.nuevo.nombre), dato("RFC", cl.nuevo.rfc), dato("Teléfono", cl.nuevo.telefono)]
        : [dato("Cliente", cl.nombre), dato("No. de cliente", cl.numero), dato("RFC", cl.rfc)]);
    }
    var t = totales();
    var tabla = h("table", { class: "pc-tabla" }, [
      h("thead", null, h("tr", null, [h("th", { text: "Producto" }), h("th", { class: "num", text: "Cant." }), h("th", { class: "num precio-u", text: "Precio" }), h("th", { class: "num", text: "Importe" })])),
      h("tbody", null, e.productos.map(function (l) {
        return h("tr", null, [h("td", null, [h("div", { text: nombreLinea(l) }), h("span", { class: "pc-codigo", text: l.codigo }),
          l.observacion ? h("div", { class: "pc-codigo", text: "Nota: " + l.observacion }) : null]),
          h("td", { class: "num", text: String(l.cantidad) }), h("td", { class: "num precio-u", text: l.precio === null ? "—" : dinero(l.precio) }),
          h("td", { class: "num", text: dinero((l.precio || 0) * (+l.cantidad || 0)) })]);
      }))
    ]);
    bloque(c, "productos", "Productos (" + e.productos.length + " · " + t.piezas.toLocaleString("es-MX") + " piezas)",
      [h("div", { style: "overflow-x: auto;" }, tabla), h("div", { style: "text-align: right; margin-top: 8px;" },
        "Subtotal estimado: " + dinero(t.subtotal) + " · IVA: " + dinero(t.iva) + " · Total: " + dinero(t.total))], true);
    var docs = docsDelTipo();
    if (docs) {
      bloque(c, "documentos", "Documentos", docs.requeridos.concat(docs.opcionales).map(function (campo) {
        return dato(nombreDoc(campo), archivos[campo] ? archivos[campo].name : "Sin archivo");
      }));
    }
    if (!ex) {
      var f = e.facturacion;
      bloque(c, "facturacion", "Facturación" + (facturacionCambio() ? " (se actualizará)" : f.modo === "nueva" ? " (nueva)" : ""),
        [dato("Razón social", f.razon), dato("RFC", f.rfc), dato("Dirección", [[f.calle, f.numero].filter(Boolean).join(" "), f.colonia, f.ciudad, f.estado].filter(Boolean).join(", "))]);
      var en = e.entrega;
      bloque(c, "entrega", "Entrega" + (en.modo === "nueva" ? " (dirección nueva)" : ""), [
        dato("Dirección", [[en.calle, en.numero].filter(Boolean).join(" "), en.colonia, en.ciudad, en.estado].filter(Boolean).join(", ")),
        dato("Recibe", en.contacto), dato("Empaque", en.empaque === "Paqueteria" ? "Paquetería" : en.empaque),
        dato("Forma", opciones.formas_entrega[en.forma] || ""), dato("Horario", en.hora1 || en.hora2 ? (en.hora1 || "—") + " a " + (en.hora2 || "—") : ""),
        dato("Factura o recibo", en.adjunta_factura === "1" ? "Sí" : en.adjunta_factura === "2" ? "No" : "")]);
      var d = e.detalle;
      bloque(c, "detalle", "Detalle y pago", [dato("Condiciones", d.condiciones), dato("Asesor", d.asesor), dato("Levantó", d.levanto),
        dato("Método de pago", d.metodo_pago), dato("Forma de pago", d.forma_pago), dato("Uso de CFDI", d.uso_cfdi.replace(/\s+/g, " "))]);
    }

    c.appendChild(h("div", { class: "pc-campo", style: "margin-top: 16px;" }, [
      h("label", { for: "pc_f_obs", text: "Observaciones del pedido" }),
      h("textarea", { id: "pc_f_obs", class: "pc-control", maxlength: 4000, value: e.observaciones,
        placeholder: "Indicaciones generales para producción, embarques o facturación (opcional).",
        oninput: function () { e.observaciones = this.value; cambio(); } })]));

    var faltan = pendientes();
    var nav = h("div", { class: "pc-nav" });
    nav.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-sec", onclick: atras }, [ico("fa-arrow-left"), " Atrás"]));
    if (faltan.length) {
      nav.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-osc", onclick: function () { avanzarA("revisar"); } },
        [ico("fa-exclamation-circle"), " Completar lo que falta"]));
    } else {
      nav.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-pri pc-btn-lg", id: "pc_guardar", onclick: guardar }, [ico("fa-check"), " Guardar pedido"]));
    }
    c.appendChild(nav);
  }

  // ===================================================================== resumen lateral

  function totales() {
    var s = 0, piezas = 0, sinPrecio = 0;
    estado.productos.forEach(function (l) {
      var n = +l.cantidad || 0;
      piezas += n;
      s += (l.precio || 0) * n;
      if (l.precio === null || +l.precio === 0) sinPrecio++;
    });
    s = Math.round(s * 100) / 100;
    var iva = Math.round(s * IVA * 100) / 100;
    return { subtotal: s, iva: iva, total: s + iva, piezas: piezas, sinPrecio: sinPrecio };
  }

  function pintarResumen() {
    var a = vaciar($("pc_resumen"));
    if (!estado) return;
    var t = totales();
    var tarjeta = h("div", { class: "pc-tarjeta" });
    tarjeta.appendChild(h("h3", null, ["Resumen", estado.tipo ? h("span", { class: "pc-chip azul", style: "margin: 0;", text: nombreTipo(estado.tipo) }) : null]));
    var cl = estado.cliente;
    if (estado.tipo !== 4) {
      tarjeta.appendChild(h("div", { class: "pc-res-dato" }, [h("span", { text: "Cliente" }),
        h("span", { title: cl.modo === "nuevo" ? cl.nuevo.nombre : cl.nombre, text: cl.modo === "nuevo" ? (cl.nuevo.nombre || "—") + " (nuevo)" : cl.modo === "existente" ? cl.nombre : "—" })]));
    } else {
      tarjeta.appendChild(h("div", { class: "pc-res-dato" }, [h("span", { text: "Cliente" }), h("span", { text: "EXISTENCIAS PG" })]));
    }
    tarjeta.appendChild(h("div", { class: "pc-res-dato" }, [h("span", { text: "Productos" }), h("span", { text: estado.productos.length + " · " + t.piezas.toLocaleString("es-MX") + " pzas." })]));
    tarjeta.appendChild(h("div", { class: "pc-totales" }, [
      h("div", null, [h("span", { text: "Subtotal" }), h("span", { text: dinero(t.subtotal) })]),
      h("div", null, [h("span", { text: "IVA 16%" }), h("span", { text: dinero(t.iva) })]),
      h("div", { class: "total" }, [h("span", { text: "Total" }), h("span", { text: dinero(t.total) })]),
      h("small", { text: "Estimado con los precios del catálogo." + (t.sinPrecio ? " " + t.sinPrecio + " producto(s) sin precio." : "") })
    ]));

    if (estado.tipo) {
      var lista = h("ul", { class: "pc-check" });
      pasosActivos().forEach(function (p) {
        if (p.id === "revisar" || p.id === "tipo") return;
        var ok = !validar(p.id).length;
        var opcional = p.id === "detalle";
        lista.appendChild(h("li", null, [ico(ok ? "fa-check-circle" : estado.visitados[p.id] ? "fa-exclamation-circle" : "fa-circle-o"),
          h("button", { type: "button", onclick: function () { if (estado.visitados[p.id]) irA(p.id); else avanzarA(p.id); } }, p.titulo + (opcional ? " (opcional)" : ""))]));
      });
      tarjeta.appendChild(lista);
      //En «Revisar» el único botón para guardar es el del final de la revisión
      if (estado.paso !== "revisar") {
        tarjeta.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-osc", style: "width: 100%;", onclick: function () { avanzarA("revisar"); } },
          ["Revisar y guardar ", ico("fa-arrow-right")]));
      }
    }
    a.appendChild(tarjeta);
  }

  // ===================================================================== guardar

  function datosEnvio() {
    var e = estado;
    var p = {
      tipo: e.tipo,
      productos: e.productos.map(function (l) { return { id: l.id, cantidad: +l.cantidad, descripcion: l.descripcion.trim(), observacion: l.observacion.trim() }; }),
      observaciones: e.observaciones
    };
    if (e.tipo === 4) return p;
    p.cliente = e.cliente.modo === "existente" ? { id: e.cliente.id } : { nuevo: e.cliente.nuevo };
    var f = copia(e.facturacion);
    p.facturacion = { id: f.modo === "existente" ? f.id : 0, cambio: facturacionCambio() ? 1 : 0 };
    CAMPOS_FACTURACION.forEach(function (c) { p.facturacion[c[0]] = f[c[0]]; });
    var en = e.entrega;
    p.entrega = { id: en.modo === "existente" ? en.id : 0, hora1: en.hora1, hora2: en.hora2, forma: en.forma, detalle: en.detalle, empaque: en.empaque,
      adjunta_factura: en.adjunta_factura };
    CAMPOS_ENTREGA.forEach(function (c) { p.entrega[c[0]] = en[c[0]]; });
    p.detalle = copia(e.detalle);
    return p;
  }

  function velo(visible, tituloTxt, texto, avance) {
    $("pc_velo").hidden = !visible;
    if (!visible) return;
    if (tituloTxt) $("pc_velo_titulo").textContent = tituloTxt;
    if (texto) $("pc_velo_txt").textContent = texto;
    $("pc_velo_barra").hidden = avance === undefined;
    if (avance !== undefined) $("pc_velo_barra").firstChild.style.width = Math.round(avance * 100) + "%";
  }

  function guardar() {
    if (guardando) return;
    var faltan = pendientes();
    if (faltan.length) { avanzarA("revisar"); return; }
    var envio = { clave: estado.clave, segundos: Math.round((Date.now() - (estado.inicio || estado.creado)) / 1000), datos: JSON.stringify(datosEnvio()) };
    var docs = docsDelTipo();
    var peso = 0;
    if (docs) {
      docs.requeridos.concat(docs.opcionales).forEach(function (c) { if (archivos[c]) { envio[c] = archivos[c]; peso += archivos[c].size; } });
    }
    if (opciones.max_bytes_envio && peso > opciones.max_bytes_envio * 0.95) {
      aviso("Los documentos suman " + pesoTexto(peso) + " y el servidor acepta hasta " + pesoTexto(opciones.max_bytes_envio) + " por envío. Reduzca su tamaño.", "error", 10000);
      return;
    }
    guardando = true;
    velo(true, "Guardando el pedido…", peso ? "Subiendo documentos. No cierre esta ventana." : "No cierre esta ventana.", peso ? 0 : undefined);
    api("guardar", envio, peso ? function (x) {
      velo(true, null, x >= 1 ? "Registrando el pedido…" : "Subiendo documentos (" + Math.round(x * 100) + "%). No cierre esta ventana.", x);
    } : null).then(function (r) {
      guardando = false;
      velo(false);
      if (!r.ok) {
        errorRespuesta(r);
        return;
      }
      borrarBorrador();
      pintarExito(r);
    });
  }

  function pintarExito(r) {
    var tipo = nombreTipo(estado.tipo);
    var url = "list_pedidos.php?pedido=" + encodeURIComponent(r.idpedido);
    estado = null;
    archivos = {};
    errores = {};
    vaciar($("pc_pasos"));
    $("pc_nav").hidden = true;
    vaciar($("pc_resumen"));
    pintarBorrador();
    $("pc_descartar").hidden = true;
    $("pc_sub").textContent = "Pedido guardado.";
    var c = vaciar($("pc_contenido"));
    c.appendChild(h("div", { class: "pc-exito" }, [
      h("div", { class: "circulo" }, ico("fa-check")),
      h("h2", { style: "font-size: 22px;", text: "Pedido " + tipo.toLowerCase() + " guardado" }),
      h("p", { class: "pc-ayuda", text: "Quedó en Control PG. La fecha de entrega se asigna en la consulta del pedido." }),
      h("div", { class: "pc-numeros" }, [h("div", null, [h("span", { text: "No. de control" }), h("b", { text: String(r.no_control) })]),
        h("div", null, [h("span", { text: "No. de pedido" }), h("b", { text: String(r.no_pedido) })])]),
      h("div", { style: "display: flex; gap: 10px; justify-content: center; flex-wrap: wrap;" }, [
        h("a", { class: "pc-btn pc-btn-pri pc-btn-lg", href: url }, [ico("fa-external-link"), " Abrir el pedido"]),
        h("button", { type: "button", class: "pc-btn pc-btn-sec pc-btn-lg", onclick: empezar }, [ico("fa-plus"), " Capturar otro pedido"])
      ])
    ]));
    window.scrollTo(0, 0);
  }

  // ===================================================================== inicio

  function empezar() {
    estado = estadoNuevo();
    archivos = {};
    errores = {};
    clienteDatos = null;
    recientes = null; //tras guardar, el último cliente usado debe aparecer
    filtros = { texto: "", tipo: "", modelo: "", tamano: "", color: "" };
    pintarTodo();
  }

  function restaurar(b) {
    estado = b;
    //Las vistas ya no apuntan a pasos que no existan
    if (indicePaso(estado.paso) < 0) estado.paso = "tipo";
    archivos = {};
    errores = {};
    clienteDatos = null;
    sincronizarLineas();
    pintarTodo();
    cargarCliente(false);
    if (docsDelTipo()) aviso("Recuerde volver a adjuntar los documentos: no se guardan en el borrador.", "", 7000);
  }

  $("pc_atras").addEventListener("click", atras);
  $("pc_siguiente").addEventListener("click", siguiente);
  $("pc_descartar").addEventListener("click", function () {
    if (!confirm("Se borrará todo lo capturado de este pedido. ¿Continuar?")) return;
    borrarBorrador();
    empezar();
  });
  window.addEventListener("beforeunload", function (e) {
    if (guardando) { e.preventDefault(); e.returnValue = ""; }
  });

  api("iniciar").then(function (r) {
    if (!r.ok) {
      var c = vaciar($("pc_contenido"));
      c.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-exclamation-triangle"), r.message || "No se pudo abrir la captura."]));
      if (r.sesion) c.appendChild(h("div", { style: "text-align: center;" }, h("a", { class: "pc-btn pc-btn-osc", href: "login.php" }, "Iniciar sesión")));
      return;
    }
    opciones = r.opciones;
    usuario = r.usuario;
    claveBorrador = "pgmanage_pedido_captura_" + usuario.id;
    var b = leerBorrador();
    empezar();
    if (b) {
      var partes = [nombreTipo(b.tipo)];
      if (b.tipo !== 4 && b.cliente) partes.push(b.cliente.modo === "nuevo" ? b.cliente.nuevo.nombre : b.cliente.nombre);
      partes.push((b.productos || []).length + " producto(s)");
      vaciar($("pc_restaurar_txt"));
      agregar($("pc_restaurar_txt"), [h("b", { text: "Tiene un pedido sin terminar" }), " (" + partes.filter(Boolean).join(" · ") + "), guardado " + hace(b.guardado) + "."]);
      $("pc_restaurar").hidden = false;
      borradorPendiente = b;
      $("pc_restaurar_si").onclick = function () { $("pc_restaurar").hidden = true; borradorPendiente = null; restaurar(b); };
      $("pc_restaurar_no").onclick = function () {
        $("pc_restaurar").hidden = true;
        borradorPendiente = null;
        borrarBorrador();
        deshacer("Se descartó el pedido sin terminar.", function () { restaurar(b); guardarBorrador(); });
      };
    }
    //El catálogo se descarga mientras el usuario elige tipo y cliente
    setTimeout(cargarCatalogo, 400);
  });
})();
