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
  var sugerencias = {};   //por campo del paso Detalle: { valores: [...], defecto: "" } (ajax op=iniciar)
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
  //Modo práctica (guía paso a paso): un pedido de prueba que nunca se guarda ni toca el borrador real.
  //Mientras dura, aquí queda lo que el usuario tenía, para devolvérselo al salir.
  var practica = null;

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
    ["calle", "Calle", "s6", { max: 100, reqUno: true }], ["numero", "Número", "s3", { max: 100 }], ["interior", "Interior", "s3", { max: 10 }],
    ["colonia", "Colonia", "s4", { max: 100 }], ["ciudad", "Ciudad o municipio", "s4", { max: 100, reqUno: true }], ["estado", "Estado", "s2", { max: 100 }],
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
    //En la práctica el pedido nunca se envía (además, el servidor rechaza las claves de práctica)
    if (practica && op === "guardar") {
      return Promise.resolve({ ok: false, message: "Está en modo práctica: el pedido no se guarda." });
    }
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
          //Registro de errores (panel, pestaña Errores): lo que llegó en lugar del JSON
          if (window.pgErrores) {
            window.pgErrores.registrar({ tipo: "ajax", mensaje: "Respuesta no válida de ajax/pedido_captura.php?op=" + op + " (" + x.status + ")",
              fuente: "ajax/pedido_captura.php?op=" + op, estado: x.status, detalle: String(x.responseText || "(vacía)").slice(0, 1500) });
          }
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
    var e = {
      version: VERSION_BORRADOR, clave: clave32(), creado: Date.now(), inicio: null, guardado: null,
      paso: "tipo", visitados: { tipo: true }, tipo: 0,
      cliente: { modo: "", id: 0, numero: "", nombre: "", rfc: "", ciudad: "", lugar: "",
        nuevo: { nombre: "", numero: "", rfc: "", telefono: "", email: "", calle: "", numero_ext: "", interior: "", colonia: "", ciudad: "", estado: "", cp: "" } },
      productos: [],
      facturacion: { modo: "", id: 0, original: null, razon: "", rfc: "", calle: "", numero: "", interior: "", colonia: "", ciudad: "", estado: "", cp: "", telefono: "", email: "" },
      entrega: { modo: "", id: 0, original: null, contacto: "", telefono: "", email: "", calle: "", numero: "", interior: "", colonia: "", ciudad: "", estado: "", cp: "",
        referencia: "", hora1: "", hora2: "", forma: "", detalle: "", empaque: "", adjunta_factura: "" },
      detalle: { condiciones: "", asesor: "", levanto: "", medio: "", lab: "", autorizacion: "", reglamentos: "No aplicables",
        metodo_pago: "", forma_pago: "", uso_cfdi: "", fecha_envio_enlace: "", factura: "", otros: "" },
      observaciones: "",
      //Campos llenados solos (de lo que el usuario pone casi siempre o del último pedido del cliente): "usuario" o
      //"cliente". Al editarlos dejan de ser automáticos y ya no se reemplazan.
      auto: {}, autoPedido: null
    };
    CAMPOS_ULTIMO.concat(["empaque"]).forEach(function (k) { e.auto[k] = "usuario"; });
    CAMPOS_SUGERIDOS.forEach(function (k) { e.detalle[k] = defectoUsuario(k); });
    return e;
  }

  //Detalle y pago: en 12 meses, cuando el pedido anterior del cliente con el mismo usuario traía el dato, el siguiente
  //lo repite: LAB 99%, asesor 98%, método de pago 97%, autorización 94%, medio 93%, uso de CFDI 92%, forma de pago
  //90%, empaque 85% y condiciones 83%. Por eso se precargan y se avisa de dónde salieron, para revisarlos.
  var CAMPOS_SUGERIDOS = ["condiciones", "asesor", "levanto", "medio", "lab", "autorizacion"];
  var CAMPOS_ULTIMO = CAMPOS_SUGERIDOS.concat(["metodo_pago", "forma_pago", "uso_cfdi"]);
  var NOMBRES_DETALLE = { condiciones: "condiciones", asesor: "asesor", levanto: "levantó", medio: "medio", lab: "LAB",
    autorizacion: "autorización", metodo_pago: "método de pago", forma_pago: "forma de pago", uso_cfdi: "uso de CFDI", empaque: "empaque" };

  //Lo que el usuario pone casi siempre; si no hay, su nombre en asesor y levantó (como la captura anterior)
  function defectoUsuario(campo) {
    var s = sugerencias[campo];
    if (s && s.defecto) return s.defecto;
    return campo === "asesor" || campo === "levanto" ? usuario.nombre : "";
  }

  //Con un cliente existente, lo que sigue automático toma lo de su último pedido con este usuario; sin cliente (o uno
  //sin pedidos) regresa a lo del usuario. Lo que el usuario ya cambió no se toca.
  function aplicarUltimoPedido() {
    var cl = estado.cliente;
    var u = cl.modo === "existente" && clienteDatos && clienteDatos.id === cl.id ? clienteDatos.ultimo : null;
    var auto = estado.auto || (estado.auto = {});
    CAMPOS_ULTIMO.forEach(function (k) {
      if (!auto[k]) return;
      var delCliente = !!(u && u.detalle[k]);
      estado.detalle[k] = delCliente ? u.detalle[k] : CAMPOS_SUGERIDOS.indexOf(k) >= 0 ? defectoUsuario(k) : "";
      auto[k] = delCliente ? "cliente" : "usuario";
    });
    if (auto.empaque) {
      estado.entrega.empaque = u && u.empaque ? u.empaque : "";
      auto.empaque = u && u.empaque ? "cliente" : "usuario";
    }
    estado.autoPedido = u ? { no_pedido: u.no_pedido, fecha: u.fecha } : null;
  }

  function manual(campo) { if (estado.auto) delete estado.auto[campo]; }

  function hayAlgo() { return estado && estado.tipo > 0; }

  function escribirBorrador() {
    //La práctica no se guarda: el borrador real queda intacto
    if (!hayAlgo() || guardando || practica) return;
    estado.guardado = Date.now();
    try {
      localStorage.setItem(claveBorrador, JSON.stringify(estado));
    } catch (e) {
      return;
    }
    pintarBorrador();
  }
  var guardarBorrador = debounce(escribirBorrador, 350);

  function cambio() {
    guardarBorrador();
    pintarResumen();
    pintarPasos();
  }

  function leerBorrador() {
    try {
      var b = JSON.parse(localStorage.getItem(claveBorrador) || "null");
      if (!b || b.practica || b.version !== VERSION_BORRADOR || !b.tipo || !b.guardado || Date.now() - b.guardado > DIAS_BORRADOR * 86400000) return null;
      return b;
    } catch (e) {
      return null;
    }
  }

  function borrarBorrador() {
    if (practica) return;
    try { localStorage.removeItem(claveBorrador); } catch (e) { /* sin almacenamiento */ }
  }

  function pintarBorrador() {
    var e = $("pc_borrador");
    vaciar(e);
    $("pc_descartar").hidden = !hayAlgo();
    if (practica) {
      agregar(e, [ico("fa-graduation-cap"), " Práctica: no se guarda nada"]);
      e.title = "";
    } else if (hayAlgo() && estado.guardado) {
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
  //Cada mensaje tiene su versión corta en m.cortos, para la lista «Para guardar falta» del resumen.
  function validar(paso) {
    var m = [];
    m.cortos = [];
    function falta(largo, corto) { m.push(largo); m.cortos.push(corto); }
    var e = estado;
    switch (paso) {
      case "tipo":
        if (!e.tipo) falta("Elija el tipo de pedido.", "elegir el tipo de pedido");
        break;
      case "cliente":
        if (e.cliente.modo === "existente" && !e.cliente.id) falta("Elija un cliente.", "elegir el cliente");
        else if (e.cliente.modo === "nuevo" && !e.cliente.nuevo.nombre.trim()) falta("Escriba el nombre del cliente nuevo.", "nombre del cliente nuevo");
        else if (!e.cliente.modo) falta("Elija un cliente o registre uno nuevo.", "elegir el cliente");
        break;
      case "productos":
        if (!e.productos.length) falta("Agregue al menos un producto.", "al menos un producto");
        if (e.productos.length > opciones.max_lineas) {
          falta("El pedido tiene más de " + opciones.max_lineas + " productos.", "máximo " + opciones.max_lineas + " productos");
        }
        e.productos.forEach(function (p, i) {
          if (p.inactivo) falta("«" + p.codigo + "» ya no está activo en el catálogo: quítelo del pedido.", "quitar «" + p.codigo + "», ya no está activo");
          if (!/^\d+$/.test(String(p.cantidad)) || +p.cantidad < 1 || +p.cantidad > 1000000) {
            falta("Revise la cantidad del producto " + (i + 1) + " (" + p.codigo + ").", "cantidad de «" + p.codigo + "»");
          }
        });
        break;
      case "documentos":
        var d = docsDelTipo();
        if (d) {
          d.requeridos.forEach(function (c) {
            if (!archivos[c]) falta("Adjunte: " + nombreDoc(c) + ".", nombreDoc(c).toLowerCase());
          });
        }
        break;
      case "facturacion":
        if (!e.facturacion.modo) falta("Elija los datos de facturación o capture unos nuevos.", "elegir los datos de facturación");
        else if (!e.facturacion.razon.trim()) falta("Falta la razón social.", "razón social");
        break;
      case "entrega":
        if (!e.entrega.modo) falta("Elija la dirección de entrega o capture una nueva.", "elegir la dirección");
        else if (!e.entrega.calle.trim() && !e.entrega.ciudad.trim()) falta("Falta la dirección (al menos la calle o la ciudad).", "calle o ciudad");
        if (!e.entrega.empaque) falta("Elija el empaque.", "empaque");
        if (!e.entrega.adjunta_factura) falta("Indique si la entrega lleva factura o recibo.", "¿lleva factura o recibo?");
        if (["hora1", "hora2"].some(function (k) { return e.entrega[k] && !/^([01]\d|2[0-3]):[0-5]\d$/.test(e.entrega[k]); })) {
          falta("Revise el horario de recepción.", "horario de recepción");
        }
        break;
      case "detalle":
        if (e.detalle.fecha_envio_enlace && !/^\d{4}-\d{2}-\d{2}$/.test(e.detalle.fecha_envio_enlace)) {
          falta("Revise la fecha de envío a enlace.", "fecha de envío a enlace");
        }
        break;
    }
    return m;
  }

  //Todo lo que falta para guardar, en el orden de los pasos: [{ paso, titulo, texto }]
  function faltantes() {
    var r = [];
    pasosActivos().forEach(function (p) {
      if (p.id === "revisar") return;
      validar(p.id).cortos.forEach(function (t) { r.push({ paso: p.id, titulo: p.titulo, texto: t }); });
    });
    return r;
  }

  //Lo que muestra «Para guardar falta»: sin tipo, solo el tipo (los demás pasos dependen de él)
  function faltaParaGuardar() {
    return estado.tipo ? faltantes() : [{ paso: "tipo", titulo: "Tipo", texto: "elegir el tipo de pedido" }];
  }

  //Lleva al paso donde falta algo, con sus campos marcados. Sin tipo, ningún otro paso está disponible.
  function irAFalta(paso) {
    if (!estado.tipo) paso = "tipo";
    errores[paso] = validar(paso);
    irA(paso);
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
      //reqUno: obligatorio uno de varios campos (en la entrega, la calle o la ciudad)
      f.appendChild(h("div", { class: "pc-campo " + ancho }, [
        h("label", { for: id }, [et, o.req || o.reqUno ? h("span", { class: "req", text: " *" }) : null]), input]));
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
        aplicarUltimoPedido();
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
      //Lo que venía del pedido anterior del otro cliente regresa a lo del usuario hasta que carguen los de este
      aplicarUltimoPedido();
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
      aplicarUltimoPedido();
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
        //Familia = el tipo del producto (el mismo dato que usaba el filtro «Tipo»); sin tipo, su propio grupo
        o.familia = o.tipo || SIN_FAMILIA;
        o.busca = normalizar([o.codigo, o.descripcion, o.tipo, o.subtipo, o.modelo, o.submodelo, o.tamano, o.color].join(" "));
        //El color va en las dos últimas letras del código (SBCOSOL13AZ, MRFOR61275NA); el resto es el producto
        var m = /^(.{3,}?)([A-Z]{2})$/.exec(String(o.codigo || "").trim().toUpperCase());
        o.raiz = m ? o.familia + "|" + m[1] : "";
        o.sufijo = m ? m[2] : "";
        return o;
      });
      var porId = {};
      var cuenta = {};
      var porRaiz = {};
      lista.forEach(function (p) {
        porId[p.id] = p;
        cuenta[p.familia] = (cuenta[p.familia] || 0) + 1;
        if (p.raiz) (porRaiz[p.raiz] = porRaiz[p.raiz] || []).push(p);
      });
      //Familias de la más numerosa a la menor; «Sin tipo» al final
      var familias = Object.keys(cuenta).sort(function (a, b) {
        if (a === SIN_FAMILIA || b === SIN_FAMILIA) return a === SIN_FAMILIA ? 1 : -1;
        return cuenta[b] - cuenta[a] || a.localeCompare(b, "es");
      });
      catalogo = { lista: lista, porId: porId, familias: familias, porRaiz: porRaiz };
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

  //La familia se elige en su propia lista; subtipo, modelo, submodelo, tamaño y color en listas desplegables (los
  //mismos niveles que la búsqueda por niveles de sale_product.php: tipo → subtipo → modelo → submodelo → tamaño).
  //Cada filtro compara el mismo campo del catálogo de siempre: ningún producto queda fuera de todas las familias.
  //Subtipo y submodelo solo aparecen si los productos que se ven los tienen (sillas con o sin paleta, pizarrones…).
  var SIN_FAMILIA = "\u0000sin";
  //«raiz»: los colores o versiones de un producto (mismo código sin las dos letras finales), desde «Otros colores»
  function filtrosNuevos() { return { texto: "", familia: "", subtipo: "", modelo: "", submodelo: "", tamano: "", color: "", raiz: "" }; }
  var filtros = filtrosNuevos();
  var FILTROS = [["familia", "Familia"], ["subtipo", "Subtipo"], ["modelo", "Modelo"], ["submodelo", "Submodelo"], ["tamano", "Tamaño"], ["color", "Color"]];
  var FILTROS_LISTA = FILTROS.filter(function (f) { return f[0] !== "familia"; });
  var FILTROS_OPCIONALES = { subtipo: 1, submodelo: 1 };
  function hayFiltroLista() { return !!filtros.raiz || FILTROS_LISTA.some(function (f) { return !!filtros[f[0]]; }); }
  function quitarFiltrosLista() { filtros.raiz = ""; FILTROS_LISTA.forEach(function (f) { filtros[f[0]] = ""; }); }

  function nombreFamilia(v) {
    if (!v || v === SIN_FAMILIA) return "Sin tipo";
    var s = String(v).toLocaleLowerCase("es-MX");
    return s.charAt(0).toLocaleUpperCase("es-MX") + s.slice(1);
  }

  //Vista viva del paso de productos: al agregar o quitar se actualizan los resultados y el último agregado sin
  //volver a pintar el buscador, para que la pantalla no se mueva. pintarContenido la reinicia.
  var vistaProd = null;
  //Controles de cada línea en la ventana «Productos del pedido» (solo mientras está abierta)
  var filasCarrito = {};
  var ultimoCtl = null;

  function pasoProductos(c) {
    titulo(c, "¿Qué productos lleva?", "Elija una familia o busque por código o descripción, y agregue con Enter o con el botón +. " +
      "Un producto va una sola vez. La lista del pedido está en el resumen.");
    var familias = h("nav", { class: "pc-familias", "aria-label": "Familias de productos" });
    var zonaBusqueda = h("div", { class: "pc-prod-buscar" });

    if (!catalogo) {
      c.appendChild(h("div", { class: "pc-prod" }, h("div", { class: "pc-prod-grid" }, [familias, zonaBusqueda])));
      zonaBusqueda.appendChild(h("div", { class: "pc-buscador" }, [ico("fa-search"),
        h("input", { type: "search", disabled: true, placeholder: "Cargando el catálogo de productos…" }),
        h("span", { class: "pc-cargando" }, ico("fa-circle-o-notch fa-spin"))]));
      cargarCatalogo().then(function (cat) {
        if (cat && estado.paso === "productos") { pintarContenido(); }
      });
      return;
    }

    c.appendChild(panelHistorial());
    c.appendChild(h("div", { class: "pc-prod" }, h("div", { class: "pc-prod-grid" }, [familias, zonaBusqueda])));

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
    var limite = MAX_RESULTADOS;   //crece con «Mostrar más»: todos los resultados quedan al alcance
    function coincide(p, excepto) {
      for (var i = 0; i < FILTROS.length; i++) {
        var k = FILTROS[i][0];
        if (k !== excepto && filtros[k] && p[k] !== filtros[k]) return false;
      }
      return !filtros.raiz || p.raiz === filtros.raiz;
    }
    function coincideTexto(p, palabras) {
      for (var i = 0; i < palabras.length; i++) if (p.busca.indexOf(palabras[i]) < 0) return false;
      return true;
    }
    function filtrar() { limite = MAX_RESULTADOS; pintarFiltros(); buscar(); }
    //Familias con cuántos productos coinciden con lo escrito y los demás filtros. Todas se muestran siempre (aunque
    //tengan 0), y la suma de todas es lo que dice «Todo el catálogo»: cada producto está en una y solo una.
    function pintarFamilias(palabras) {
      var cuenta = {}, total = 0;
      catalogo.lista.forEach(function (p) {
        if (!coincide(p, "familia") || !coincideTexto(p, palabras)) return;
        total++;
        cuenta[p.familia] = (cuenta[p.familia] || 0) + 1;
      });
      vaciar(familias);
      familias.appendChild(h("div", { class: "pc-familias-tit", text: "Familia" }));
      var lista = h("div", { class: "pc-familias-lista" });
      function boton(valor, texto, n) {
        var activa = filtros.familia === valor;
        lista.appendChild(h("button", { type: "button", class: "pc-familia" + (activa ? " activa" : "") + (n ? "" : " vacia"),
          "aria-pressed": activa ? "true" : "false", "data-familia": valor === "" ? "*" : valor,
          onclick: function () { filtros.familia = valor; filtrar(); } }, [h("span", { class: "nom", text: texto }), h("span", { class: "n", text: n.toLocaleString("es-MX") })]));
      }
      boton("", "Todo el catálogo", total);
      catalogo.familias.forEach(function (v) { boton(v, nombreFamilia(v), cuenta[v] || 0); });
      familias.appendChild(lista);
      var act = lista.querySelector(".activa");
      if (act && lista.scrollWidth > lista.clientWidth) lista.scrollLeft = Math.max(0, act.offsetLeft - 12);
    }
    function pintarFiltros() {
      vaciar(cajaFiltros);
      FILTROS_LISTA.forEach(function (f) {
        var k = f[0];
        var valores = {};
        catalogo.lista.forEach(function (p) { if (p[k] && coincide(p, k)) valores[p[k]] = (valores[p[k]] || 0) + 1; });
        if (FILTROS_OPCIONALES[k] && !filtros[k] && !Object.keys(valores).length) return;
        var sel = h("select", { class: filtros[k] ? "activo" : "", "aria-label": f[1],
          onchange: function () { filtros[k] = this.value; filtrar(); } },
          [h("option", { value: "", text: f[1] + ": todos" })].concat(Object.keys(valores).sort(function (a, b) { return a.localeCompare(b, "es"); }).map(function (v) {
            return h("option", { value: v, text: v + " (" + valores[v] + ")" });
          })));
        sel.value = filtros[k];
        cajaFiltros.appendChild(sel);
      });
      if (filtros.raiz) {
        var base = (catalogo.porRaiz[filtros.raiz] || [])[0];
        cajaFiltros.appendChild(h("button", { type: "button", class: "pc-chip-filtro", title: "Quitar este filtro",
          onclick: function () { filtros.raiz = ""; filtrar(); } },
          [rotuloVariantes(filtros.raiz) + " de " + (base ? base.codigo.trim().slice(0, -2) : ""), " ", ico("fa-times")]));
      }
      if (hayFiltroLista()) {
        cajaFiltros.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-txt",
          onclick: function () { quitarFiltrosLista(); filtrar(); } }, [ico("fa-times"), " Quitar filtros"]));
      }
    }
    function buscar() {
      filtros.texto = entrada.value;
      var palabras = normalizar(entrada.value).split(/\s+/).filter(Boolean);
      pintarFamilias(palabras);
      var hayFiltro = palabras.length || filtros.familia || hayFiltroLista();
      vaciar(res);
      encontrados = [];
      if (!hayFiltro) {
        res.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-cubes"), catalogo.lista.length.toLocaleString("es-MX") +
          " productos activos en el catálogo. Elija una familia, escriba o use los filtros."]));
        return;
      }
      var total = 0;
      catalogo.lista.forEach(function (p) {
        if (!coincide(p) || !coincideTexto(p, palabras)) return;
        total++;
        if (encontrados.length < limite) encontrados.push(p);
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
            h("span", { class: "meta" }, [h("span", { class: "pc-codigo", text: p.codigo }), metaProducto(p) ? " · " + metaProducto(p) : ""])
          ]),
          linea ? h("span", { class: "pc-chip verde" }, [ico("fa-check"), " En el pedido (" + linea.cantidad + ")"]) : null,
          precioChip(p.precio),
          h("span", { class: "pc-mas-btn", "aria-hidden": "true" }, ico("fa-plus"))
        ]));
      });
      if (total > encontrados.length) {
        var faltan = total - encontrados.length;
        res.appendChild(h("div", { class: "pc-mas" }, ["Se muestran " + encontrados.length.toLocaleString("es-MX") + " de " + total.toLocaleString("es-MX") + ". ",
          h("button", { type: "button", class: "pc-btn pc-btn-txt pc-mostrar-mas", onclick: function () {
            var arriba = res.scrollTop;
            limite += MAX_RESULTADOS;
            buscar();
            res.scrollTop = arriba;
          } }, "Mostrar " + Math.min(MAX_RESULTADOS, faltan) + " más")]));
      }
    }
    var buscarLuego = debounce(buscar, 120);
    entrada.addEventListener("input", function () { limite = MAX_RESULTADOS; buscarLuego(); });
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
      var prod = catalogo.porId[l.id];
      var otros = variantesDe(prod).length;
      var rotulo = [yaEstaba ? "Ya estaba en el pedido: ajuste la cantidad" : "Agregado al pedido"];
      if (otros) {
        rotulo.push(" · ", h("button", { type: "button", class: "pc-ultimo-var", title: "Ver este producto en sus otros colores o versiones, para agregarlos con +",
          onclick: function () { verVariantes(prod); } }, (rotuloVariantes(prod.raiz) === "Colores" ? "Otros colores" : "Otras versiones") + " (" + otros + ")"));
      }
      agregar(ultimo, [
        h("span", { class: "pc-ultimo-ico" + (yaEstaba ? " ya" : "") }, ico(yaEstaba ? "fa-info" : "fa-check")),
        h("span", { class: "pc-ultimo-txt" }, [h("small", null, rotulo),
          h("b", { title: nombreLinea(l), text: nombreLinea(l) })]),
        h("span", { class: "pc-ultimo-cant" }, ctl.caja),
        h("button", { type: "button", class: "pc-btn pc-btn-txt pc-ultimo-ver", onclick: function () { abrirProductos(l.id); } },
          ["Descripción y nota ", ico("fa-external-link")])
      ]);
    }

    //Deja en los resultados solo los colores o versiones del producto, para agregar cada uno con +
    function verVariantes(p) {
      if (!p || !p.raiz) return;
      quitarFiltrosLista();
      filtros.familia = p.familia;
      filtros.raiz = p.raiz;
      entrada.value = "";
      limite = MAX_RESULTADOS;
      pintarFiltros();
      buscar();
      res.scrollTop = 0;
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
        if (l) pintarUltimo(l, yaEstaba);
        else if (ultimoCtl && !lineaDe(ultimoCtl.id)) pintarUltimo(null);
        refrescarErroresProd();
      }
    };

    pintarUltimo(null);
    pintarFiltros();
    buscar();
  }

  //Subtipo, modelo, submodelo, tamaño y color de un producto, sin repetir
  function metaProducto(p) {
    var r = [];
    [p.subtipo, p.modelo, p.submodelo, p.tamano, p.color].forEach(function (v) { if (v && r.indexOf(v) < 0) r.push(v); });
    return r.join(" · ");
  }

  //El mismo producto en otros colores o versiones: el 12% de los pedidos lleva un modelo en varios colores (3.5 en
  //promedio). Modelo y tamaño del catálogo no sirven para esto: la silla con solera y la de parrilla comparten modelo y
  //tamaño, y los colores de una misma mesa traen tamaños distintos (y casi ninguna tiene color). El código sí: mismo
  //código salvo las dos letras del color (en el catálogo, 317 grupos con 2,041 productos).
  function variantesDe(p) {
    if (!p || !p.raiz || !catalogo) return [];
    return (catalogo.porRaiz[p.raiz] || []).filter(function (x) { return x.id !== p.id; });
  }
  //«Colores» si todas las terminaciones son de color; si no (letras sueltas, estructuras…), «Versiones»
  var SUFIJOS_COLOR = { AZ: 1, VE: 1, RO: 1, NA: 1, AM: 1, NE: 1, GR: 1, TI: 1, BL: 1, BE: 1, CA: 1, EN: 1, TE: 1, TK: 1, CO: 1, LI: 1, MO: 1 };
  function rotuloVariantes(raiz) {
    var g = catalogo && catalogo.porRaiz[raiz] || [];
    return g.every(function (x) { return SUFIJOS_COLOR[x.sufijo]; }) ? "Colores" : "Versiones";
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

  //La cantidad se escribe junto al buscador (último agregado), sin mover la página
  function enfocarCantidad(id) {
    setTimeout(function () {
      if (ultimoCtl && ultimoCtl.id === id && ultimoCtl.caja.offsetParent !== null) {
        try { ultimoCtl.input.focus({ preventScroll: true }); } catch (e) { ultimoCtl.input.focus(); }
        ultimoCtl.input.select();
      }
    }, 30);
  }

  //Desplaza solo la lista de la ventana de productos para que la línea quede a la vista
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
      onkeydown: function (e) {
        if (e.key !== "Enter") return;
        e.preventDefault();
        //En la ventana, Enter pasa a la cantidad del siguiente producto (o a «Listo»): el foco no sale de ella
        if (origen === "carrito") {
          var todas = [].slice.call($("pc_modal").querySelectorAll(".pc-linea input[type=number]"));
          var sig = todas[todas.indexOf(input) + 1];
          if (sig) { sig.focus(); sig.select(); } else $("pc_modal_listo").focus();
          return;
        }
        enfocarBuscador();
      } });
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
      h("h3", { class: "pc-carrito-tit", id: "pc_modal_tit" }, [ico("fa-shopping-cart"), "Productos del pedido", h("span", { class: "pc-carrito-num", text: String(ps.length) })]),
      h("div", { class: "pc-carrito-tot", id: "pc_car_tot" }),
      h("button", { type: "button", class: "pc-modal-cerrar", "aria-label": "Cerrar", title: "Cerrar (Esc)", onclick: cerrarProductos }, ico("fa-times"))
    ]));
    var cuerpoCar = h("div", { class: "pc-carrito-cuerpo" });
    zona.appendChild(cuerpoCar);
    pintarTotCarrito();
    if (!ps.length) {
      cuerpoCar.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-shopping-basket"), "Aún no hay productos. Agréguelos en el paso Productos."]));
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

  //Tras quitar o reponer productos: el paso de productos (marcas y último agregado), la revisión y la ventana
  function repintarProductos() {
    if (vistaProd) vistaProd.actualizar(null);
    else if (estado.paso === "revisar") pintarContenido();
    refrescarModal();
  }

  // ---------------------------------------------------------------- ventana «Productos del pedido»

  var modalAbierto = false;
  var modalOrigen = null;

  //Abre la lista completa del pedido; idFoco: la línea a mostrar con su cantidad lista para escribir
  function abrirProductos(idFoco) {
    if (!estado) return;
    if (!modalAbierto) modalOrigen = document.activeElement;
    modalAbierto = true;
    $("pc_modal").hidden = false;
    document.body.classList.add("pc-modal-abierto");
    refrescarModal();
    setTimeout(function () {
      var f = idFoco ? filasCarrito[idFoco] : null;
      if (f) {
        mostrarEnCarrito(f.fila);
        f.fila.classList.remove("nuevo");
        void f.fila.offsetWidth;
        f.fila.classList.add("nuevo");
        try { f.input.focus({ preventScroll: true }); } catch (e) { f.input.focus(); }
        f.input.select();
      } else {
        var primero = $("pc_modal").querySelector(".pc-carrito-cuerpo input, .pc-modal-cerrar");
        if (primero) primero.focus();
      }
    }, 30);
  }

  function cerrarProductos() {
    if (!modalAbierto) return;
    modalAbierto = false;
    $("pc_modal").hidden = true;
    vaciar($("pc_modal_lineas"));
    filasCarrito = {};
    document.body.classList.remove("pc-modal-abierto");
    //La revisión muestra cantidades y notas: se actualiza con lo que se cambió en la ventana
    if (estado && estado.paso === "revisar") pintarContenido();
    //El botón que la abrió pudo repintarse (el resumen se repinta con cada cambio)
    var volver = modalOrigen && document.body.contains(modalOrigen) ? modalOrigen : $("pc_resumen").querySelector(".pc-res-ver");
    modalOrigen = null;
    if (volver && volver.focus) volver.focus();
  }

  function refrescarModal() {
    if (!modalAbierto || !estado) return;
    var m = $("pc_modal");
    var dentro = m.contains(document.activeElement);
    pintarLineas($("pc_modal_lineas"));
    //Si el elemento con el foco se repintó (por ejemplo, al quitar un producto), el foco sigue en la ventana
    if (dentro && !m.contains(document.activeElement)) m.querySelector(".pc-modal-caja").focus();
  }

  $("pc_modal").addEventListener("mousedown", function (e) { if (e.target === this) cerrarProductos(); });
  $("pc_modal").addEventListener("keydown", function (e) {
    if (e.key === "Escape") { e.preventDefault(); cerrarProductos(); return; }
    if (e.key !== "Tab") return;
    //El foco no sale de la ventana
    var f = [].slice.call(this.querySelectorAll("button, input, textarea, select, a[href]")).filter(function (x) { return !x.disabled && x.offsetParent !== null; });
    if (!f.length) return;
    var i = f.indexOf(document.activeElement);
    if (e.shiftKey && i <= 0) { e.preventDefault(); f[f.length - 1].focus(); }
    else if (!e.shiftKey && i === f.length - 1) { e.preventDefault(); f[0].focus(); }
  });
  $("pc_modal_listo").addEventListener("click", cerrarProductos);
  $("pc_modal_agregar").addEventListener("click", function () {
    cerrarProductos();
    if (estado && estado.tipo && estado.paso !== "productos") irA("productos");
    else enfocarBuscador();
  });

  function quitarProducto(i) {
    var l = estado.productos.splice(i, 1)[0];
    cambio();
    repintarProductos();
    deshacer("Se quitó «" + l.codigo + "».", function () {
      //Si ya lo volvió a agregar, no se duplica
      if (!estado || lineaDe(l.id)) return;
      estado.productos.splice(Math.min(i, estado.productos.length), 0, l);
      cambio();
      repintarProductos();
    });
  }

  // ---------------------------------------------------------------- copiar productos de un pedido anterior

  //Pedidos recientes del cliente del pedido (o de existencias). clave: de quién son los pedidos cargados.
  var historial = { clave: "", pedidos: null, cargando: false, error: "", abierto: false, ver: {} };

  function claveHistorial() {
    if (estado.tipo === 4) return "existencias";
    if (estado.cliente.modo === "existente" && estado.cliente.id) return "c" + estado.cliente.id;
    return "";
  }

  function panelHistorial() {
    var caja = h("section", { class: "pc-hist", "aria-label": "Copiar productos de un pedido anterior" });
    pintarHist(caja);
    return caja;
  }

  function pintarHist(caja) {
    vaciar(caja);
    var clave = claveHistorial();
    var de = estado.tipo === 4 ? "de existencias" : "de este cliente";
    var cab = h("button", { type: "button", class: "pc-hist-cab", "aria-expanded": historial.abierto ? "true" : "false",
      onclick: function () {
        historial.abierto = !historial.abierto;
        pintarHist(caja);
        if (historial.abierto && clave && historial.clave !== clave) cargarHistorial(caja);
      } }, [ico("fa-history"), h("span", { class: "pc-hist-tit", text: "Copiar productos de un pedido anterior" }),
      h("small", { text: clave ? "Pedidos recientes " + de : "Disponible con un cliente registrado" }),
      ico(historial.abierto ? "fa-chevron-up" : "fa-chevron-down")]);
    caja.appendChild(cab);
    if (!historial.abierto) return;
    var cuerpo = h("div", { class: "pc-hist-cuerpo" });
    caja.appendChild(cuerpo);
    if (!clave) {
      cuerpo.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-user-o"),
        estado.cliente.modo === "nuevo" ? "El cliente es nuevo: aún no tiene pedidos." : "Elija primero el cliente del pedido para ver sus pedidos anteriores."]));
      return;
    }
    if (historial.clave !== clave && !historial.cargando) {
      //Quedó abierto con los pedidos de otro cliente (o de otro tipo): se cargan los del actual
      cargarHistorial(caja);
      return;
    }
    if (historial.clave !== clave || historial.cargando) {
      cuerpo.appendChild(h("div", { class: "pc-esqueleto" }));
      return;
    }
    if (historial.error) {
      cuerpo.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-exclamation-triangle"), historial.error + " ",
        h("button", { type: "button", class: "pc-btn pc-btn-txt", onclick: function () { historial.clave = ""; cargarHistorial(caja); } }, "Reintentar")]));
      return;
    }
    if (!historial.pedidos.length) {
      cuerpo.appendChild(h("div", { class: "pc-vacio" }, [ico("fa-inbox"), "No hay pedidos anteriores " + de + "."]));
      return;
    }
    historial.pedidos.forEach(function (p) {
      var piezas = 0;
      p.lineas.forEach(function (l) { piezas += +l.cantidad || 0; });
      var abierto = !!historial.ver[p.id];
      var vistos = {};
      var nuevas = p.lineas.filter(function (l) {
        if (!l.id || !catalogo.porId[l.id] || lineaDe(l.id) || vistos[l.id]) return false;
        return (vistos[l.id] = true);
      }).length;
      var fila = h("div", { class: "pc-hist-ped" + (abierto ? " abierto" : "") });
      fila.appendChild(h("div", { class: "pc-hist-fila" }, [
        h("button", { type: "button", class: "pc-hist-ver", "aria-expanded": abierto ? "true" : "false",
          onclick: function () { historial.ver[p.id] = !abierto; pintarHist(caja); } }, [
          ico(abierto ? "fa-caret-down" : "fa-caret-right"),
          h("span", { class: "principal" }, [
            h("b", { text: "Pedido " + (p.no_pedido || "s/n") + " · " + fechaCorta(p.fecha) }),
            h("span", { class: "meta", text: ["Control " + (p.no_control || "—"), p.tipo ? nombreTipo(p.tipo) : "", p.estatus, p.lineas.length + " producto(s) · " + piezas.toLocaleString("es-MX") + " pzas."].filter(Boolean).join(" · ") })
          ])
        ]),
        h("button", { type: "button", class: "pc-btn pc-btn-sec", disabled: !nuevas,
          title: nuevas ? "Agrega al pedido los productos que aún no tiene" : "Todos sus productos ya están en el pedido o ya no están activos",
          onclick: function () { repetirLineas(p, p.lineas); } }, [ico("fa-clone"), nuevas ? " Copiar " + nuevas : " Copiado"])
      ]));
      if (abierto) {
        var ul = h("ul", { class: "pc-hist-lineas" });
        p.lineas.forEach(function (l) {
          var activo = l.id && catalogo.porId[l.id];
          var ya = activo && lineaDe(l.id);
          ul.appendChild(h("li", { class: activo ? "" : "inactivo" }, [
            h("span", { class: "cant", text: String(l.cantidad) }),
            h("span", { class: "principal" }, [h("span", { class: "nombre", text: l.descripcion || l.nombre || "(sin descripción)" }),
              h("span", { class: "meta" }, [h("span", { class: "pc-codigo", text: l.codigo || "—" }), l.observacion ? " · Nota: " + l.observacion : ""])]),
            !activo ? h("span", { class: "pc-chip rojo", text: "Ya no está activo" })
              : ya ? h("span", { class: "pc-chip verde" }, [ico("fa-check"), " En el pedido"])
              : h("button", { type: "button", class: "pc-btn pc-btn-txt", onclick: function () { repetirLineas(p, [l]); } }, [ico("fa-plus"), " Agregar"])
          ]));
        });
        fila.appendChild(ul);
      }
      cuerpo.appendChild(fila);
    });
    cuerpo.appendChild(h("p", { class: "pc-ayuda", style: "margin: 8px 0 0;",
      text: "Se copian cantidad, descripción y nota de cada producto; el precio es el del catálogo actual. Los que ya están en el pedido no se duplican." }));
  }

  function fechaCorta(f) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(f || "");
    if (!m) return f || "";
    return new Date(+m[1], +m[2] - 1, +m[3]).toLocaleDateString("es-MX", { day: "numeric", month: "short", year: "numeric" });
  }

  function cargarHistorial(caja) {
    var clave = claveHistorial();
    if (!clave) return;
    historial.clave = clave;
    historial.cargando = true;
    historial.error = "";
    historial.pedidos = null;
    historial.ver = {};
    pintarHist(caja);
    api("historial", clave === "existencias" ? { existencias: "1" } : { id: estado.cliente.id }).then(function (r) {
      //Si mientras tanto cambió el cliente, la respuesta ya no sirve
      if (!estado || historial.clave !== clave) return;
      historial.cargando = false;
      if (!r.ok) {
        historial.error = r.message || "No se pudieron cargar los pedidos anteriores.";
        if (r.sesion) errorRespuesta(r);
      } else {
        historial.pedidos = r.pedidos || [];
        if (historial.pedidos.length) historial.ver[historial.pedidos[0].id] = true;
      }
      //El paso pudo repintarse mientras cargaba: se actualiza el panel que esté en pantalla
      var visible = $("pc_contenido").querySelector(".pc-hist");
      if (visible) pintarHist(visible);
    });
  }

  //Agrega las líneas de un pedido anterior que aún no están en este. El precio, código y nombre son los del
  //catálogo actual; la cantidad, la descripción propia y la nota, las del pedido anterior.
  function repetirLineas(p, lineas) {
    var agregados = [], ya = 0, inactivos = 0, sinLugar = 0;
    lineas.forEach(function (l) {
      var c = l.id ? catalogo.porId[l.id] : null;
      if (!c) { inactivos++; return; }
      if (lineaDe(c.id)) { ya++; return; }
      if (estado.productos.length >= opciones.max_lineas) { sinLugar++; return; }
      var cant = parseInt(l.cantidad, 10);
      estado.productos.push({ id: c.id, codigo: c.codigo, nombre: c.descripcion, precio: c.precio,
        cantidad: cant >= 1 && cant <= 1000000 ? cant : 1,
        descripcion: String(l.descripcion || "").slice(0, 2000), observacion: String(l.observacion || "").slice(0, 2000) });
      agregados.push(c.id);
    });
    var notas = [];
    if (ya) notas.push(ya + " ya estaba(n) en el pedido");
    if (inactivos) notas.push(inactivos + " ya no está(n) activo(s)");
    if (sinLugar) notas.push(sinLugar + " no cupieron (máximo " + opciones.max_lineas + ")");
    if (!agregados.length) {
      aviso("No se agregó ningún producto" + (notas.length ? ": " + notas.join(", ") : "") + ".", "", 5000);
      return;
    }
    cambio();
    if (estado.paso === "productos") pintarContenido();
    refrescarModal();
    deshacer("Se copiaron " + agregados.length + " producto(s) del pedido " + (p.no_pedido || "") + (notas.length ? " (" + notas.join(", ") + ")" : "") + ".",
      function () {
        if (!estado) return;
        estado.productos = estado.productos.filter(function (x) { return agregados.indexOf(x.id) < 0; });
        cambio();
        //El aviso dura unos segundos: pudo pasar ya a Revisar, que también muestra los productos
        if (estado.paso === "productos" || estado.paso === "revisar") pintarContenido();
        refrescarModal();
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
    c.appendChild(h("p", { class: "pc-req-nota" }, [h("span", { class: "req", text: "*" }), " Obligatorio. De la dirección basta la calle o la ciudad."]));
    c.appendChild(h("div", { class: "pc-req-tit" + (marcar && !d.modo ? " pc-invalido-txt" : "") }, ["Dirección de entrega", h("span", { class: "req", text: " *" })]));
    var g = h("div", { class: "pc-dirs" + (marcar && !d.modo ? " pc-invalido" : ""), role: "radiogroup", "aria-label": "Dirección de entrega" });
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
    //Los dos datos obligatorios van cada uno en su renglón, con la etiqueta más grande
    function obligatorio(id, texto, control, invalido) {
      control.setAttribute("aria-labelledby", id);
      return h("div", { class: "pc-campo s12 pc-req-grande" + (invalido ? " falta" : "") }, [
        h("div", { class: "pc-req-tit", id: id }, [texto, h("span", { class: "req", text: " *" })]), control]);
    }
    var empaque = obligatorio("pc_et_empaque", "Empaque", segmentos(opciones.empaques.map(function (x) { return [x, x === "Paqueteria" ? "Paquetería" : x]; }), d.empaque,
      function (v) { d.empaque = v; manual("empaque"); cambio(); pintarContenido(); }, marcar && !d.empaque), marcar && !d.empaque);
    if (d.empaque && estado.auto && estado.auto.empaque === "cliente" && estado.autoPedido) {
      empaque.appendChild(h("div", { class: "pc-auto-nota" }, [ico("fa-magic"), " Como en el último pedido de este cliente (No. " +
        estado.autoPedido.no_pedido + "). Cámbielo si este va distinto."]));
    }
    c.appendChild(empaque);
    var f = h("div", { class: "pc-form" });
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
    c.appendChild(f);
    c.appendChild(obligatorio("pc_et_factura", "¿La entrega lleva factura o recibo?", segmentos([["1", "Sí"], ["2", "No"]], d.adjunta_factura,
      function (v) { d.adjunta_factura = v; cambio(); pintarContenido(); }, marcar && !d.adjunta_factura), marcar && !d.adjunta_factura));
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
    //De dónde salieron los datos que se llenaron solos
    var auto = estado.auto || {};
    var delCliente = CAMPOS_ULTIMO.filter(function (k) { return auto[k] === "cliente" && d[k]; });
    var delUsuario = CAMPOS_SUGERIDOS.filter(function (k) { return auto[k] === "usuario" && d[k] && sugerencias[k] && sugerencias[k].defecto === d[k]; });
    if ((delCliente.length && estado.autoPedido) || delUsuario.length) {
      var avisoAuto = h("div", { class: "pc-info pc-info-auto" }, [ico("fa-magic"), " "]);
      if (delCliente.length && estado.autoPedido) {
        agregar(avisoAuto, ["Tomado del último pedido de este cliente (No. " + estado.autoPedido.no_pedido + ", " + fechaCorta(estado.autoPedido.fecha) + "): ",
          h("b", { text: delCliente.map(function (k) { return NOMBRES_DETALLE[k]; }).join(", ") }), ". "]);
      }
      if (delUsuario.length) {
        agregar(avisoAuto, ["Lo que usted pone casi siempre: ", h("b", { text: delUsuario.map(function (k) { return NOMBRES_DETALLE[k]; }).join(", ") }), ". "]);
      }
      agregar(avisoAuto, ["Revíselos y cambie lo que este pedido lleve distinto."]);
      c.appendChild(avisoAuto);
    }
    function texto(clave, et, ancho, max, extra) {
      extra = extra || {};
      //Los valores que más se usan, para escribirlos igual siempre ("Gdl", no "gdl")
      var sug = sugerencias[clave] && sugerencias[clave].valores && sugerencias[clave].valores.length ? sugerencias[clave].valores : null;
      return h("div", { class: "pc-campo " + ancho }, [h("label", { for: "pc_f_d_" + clave, text: et }),
        h("input", { type: extra.tipo || "text", id: "pc_f_d_" + clave, maxlength: max, value: d[clave], placeholder: extra.ph || null, "data-foco": extra.foco || null,
          list: sug ? "pc_dl_" + clave : null, autocomplete: sug ? "off" : null,
          oninput: function () { d[clave] = this.value; manual(clave); cambio(); } }),
        sug ? h("datalist", { id: "pc_dl_" + clave }, sug.map(function (v) { return h("option", { value: v }); })) : null]);
    }
    function lista(clave, et, ancho, valores) {
      var sel = h("select", { id: "pc_f_d_" + clave, onchange: function () { d[clave] = this.value; manual(clave); cambio(); } },
        [h("option", { value: "", text: "Sin especificar" })].concat(valores.map(function (v) { return h("option", { value: v[0], text: v[1] }); })));
      sel.value = d[clave];
      return h("div", { class: "pc-campo " + ancho }, [h("label", { for: "pc_f_d_" + clave, text: et }), sel]);
    }
    c.appendChild(h("div", { class: "pc-subtitulo", text: "Detalle del pedido" }));
    c.appendChild(h("div", { class: "pc-form" }, [
      texto("condiciones", "Condiciones", "s4", 50, { ph: "Contado, con anticipo, crédito…", foco: true }),
      texto("asesor", "Asesor", "s4", 100), texto("levanto", "Levantó el pedido", "s4", 100),
      texto("medio", "Medio", "s4", 50, { ph: "Recomendación, internet, visita…" }), texto("lab", "LAB", "s4", 50),
      texto("autorizacion", "Autorización del ejecutivo de ventas", "s4", 100),
      texto("reglamentos", "Reglamentos legales y reglamentos aplicables", "s12", 256)
    ]));
    c.appendChild(h("div", { class: "pc-subtitulo", text: "Pago" }));
    var metodos = Object.keys(opciones.metodos_pago).map(function (k) { return [k, opciones.metodos_pago[k]]; });
    c.appendChild(h("div", { class: "pc-form" }, [
      lista("metodo_pago", "Método de pago", "s4", metodos),
      lista("forma_pago", "Forma de pago", "s3", opciones.formas_pago.map(function (v) { return [v, v]; })),
      lista("uso_cfdi", "Uso de CFDI", "s5", opciones.usos_cfdi.map(function (v) { return [v, v]; }))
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

    //El pedido se guarda desde el resumen (un solo botón Guardar en toda la pantalla)
    var falta = faltantes();
    var nav = h("div", { class: "pc-nav" });
    nav.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-sec", onclick: atras }, [ico("fa-arrow-left"), " Atrás"]));
    if (falta.length) {
      nav.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-osc", onclick: function () { irAFalta(falta[0].paso); } },
        [ico("fa-exclamation-circle"), " Completar lo que falta"]));
    } else {
      nav.appendChild(h("span", { class: "pc-nav-listo" }, [ico("fa-check-circle"), " Todo está completo: guarde desde el resumen."]));
    }
    nav.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-txt pc-ir-resumen", onclick: irAResumen }, ["Ver resumen y guardar ", ico("fa-arrow-down")]));
    c.appendChild(nav);
  }

  //En pantallas angostas el resumen queda abajo del paso
  function irAResumen() {
    var r = $("pc_resumen");
    r.scrollIntoView({ behavior: "smooth", block: "start" });
    var g = $("pc_guardar");
    if (g) setTimeout(function () { try { g.focus({ preventScroll: true }); } catch (e) { g.focus(); } }, 350);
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
    //Se repinta con cada cambio: la lista de productos conserva hasta dónde se había bajado
    var previa = $("pc_resumen").querySelector(".pc-res-prod");
    var arribaLista = previa ? previa.scrollTop : 0;
    var a = vaciar($("pc_resumen"));
    if (!estado) return;
    var t = totales();
    var ps = estado.productos;
    var tarjeta = h("div", { class: "pc-tarjeta" });
    tarjeta.appendChild(h("h3", null, ["Resumen del pedido", estado.tipo ? h("span", { class: "pc-chip azul", style: "margin: 0;", text: nombreTipo(estado.tipo) }) : null]));
    var cl = estado.cliente;
    if (estado.tipo !== 4) {
      tarjeta.appendChild(h("div", { class: "pc-res-dato" }, [h("span", { text: "Cliente" }),
        h("span", { title: cl.modo === "nuevo" ? cl.nuevo.nombre : cl.nombre, text: cl.modo === "nuevo" ? (cl.nuevo.nombre || "—") + " (nuevo)" : cl.modo === "existente" ? cl.nombre : "—" })]));
      var en = estado.entrega;
      var entregaTxt = [en.ciudad, en.empaque === "Paqueteria" ? "Paquetería" : en.empaque].filter(Boolean).join(" · ");
      tarjeta.appendChild(h("div", { class: "pc-res-dato" }, [h("span", { text: "Entrega" }), h("span", { title: entregaTxt, text: entregaTxt || "—" })]));
    } else if (estado.tipo) {
      tarjeta.appendChild(h("div", { class: "pc-res-dato" }, [h("span", { text: "Cliente" }), h("span", { text: "EXISTENCIAS PG" })]));
    }

    //Productos: lista corta (cada uno abre la ventana con su detalle) y el botón para ver y editar todo
    tarjeta.appendChild(h("div", { class: "pc-res-prod-cab" }, [h("span", { text: "Productos" }),
      h("span", { text: ps.length + " · " + t.piezas.toLocaleString("es-MX") + " pzas." })]));
    if (ps.length) {
      var ul = h("ul", { class: "pc-res-prod", "aria-label": "Productos del pedido" });
      ps.forEach(function (l) {
        var mal = l.inactivo || !/^\d+$/.test(String(l.cantidad)) || +l.cantidad < 1;
        ul.appendChild(h("li", null, h("button", { type: "button", class: mal ? "mal" : "", title: "Ver y editar «" + nombreLinea(l) + "»",
          onclick: function () { abrirProductos(l.id); } }, [
          h("span", { class: "cant", text: String(l.cantidad || "?") }),
          h("span", { class: "principal" }, [h("span", { class: "nombre", text: nombreLinea(l) }), h("span", { class: "pc-codigo", text: l.codigo })]),
          h("span", { class: "imp", text: l.precio === null ? "sin precio" : dinero((l.precio || 0) * (+l.cantidad || 0)) })
        ])));
      });
      tarjeta.appendChild(ul);
      tarjeta.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-sec pc-btn-bloque pc-res-ver", onclick: function () { abrirProductos(null); } },
        [ico("fa-list"), " Ver y editar productos"]));
    } else {
      tarjeta.appendChild(h("p", { class: "pc-res-nota", style: "text-align: left;", text: "Aún no hay productos." }));
    }

    tarjeta.appendChild(h("div", { class: "pc-totales" }, [
      h("div", null, [h("span", { text: "Subtotal" }), h("span", { text: dinero(t.subtotal) })]),
      h("div", null, [h("span", { text: "IVA 16%" }), h("span", { text: dinero(t.iva) })]),
      h("div", { class: "total" }, [h("span", { text: "Total" }), h("span", { text: dinero(t.total) })]),
      h("small", { text: "Estimado con los precios del catálogo." + (t.sinPrecio ? " " + t.sinPrecio + " producto(s) sin precio." : "") })
    ]));

    //Lo que falta para guardar, según el tipo de pedido (cada renglón lleva a su paso)
    var falta = faltaParaGuardar();
    if (falta.length) {
      var MAX_FALTA = 7;
      var lf = h("ul");
      falta.slice(0, MAX_FALTA).forEach(function (x) {
        lf.appendChild(h("li", null, h("button", { type: "button", onclick: function () { irAFalta(x.paso); } },
          [h("b", { text: x.titulo + ":" }), " " + x.texto])));
      });
      if (falta.length > MAX_FALTA) lf.appendChild(h("li", { class: "mas", text: "y " + (falta.length - MAX_FALTA) + " más" }));
      tarjeta.appendChild(h("div", { class: "pc-res-falta", id: "pc_res_falta" }, [h("div", { class: "tit" }, [ico("fa-exclamation-circle"), " Para guardar falta:"]), lf]));
    } else {
      tarjeta.appendChild(h("div", { class: "pc-res-listo" }, [ico("fa-check-circle"), " Todo lo obligatorio está completo."]));
    }
    tarjeta.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-pri pc-btn-lg pc-btn-bloque" + (falta.length ? " pc-btn-apagado" : ""), id: "pc_guardar",
      "aria-disabled": falta.length ? "true" : null, "aria-describedby": falta.length ? "pc_res_falta" : null, onclick: guardar }, [ico("fa-check"), " Guardar pedido"]));
    tarjeta.appendChild(h("button", { type: "button", class: "pc-btn pc-btn-txt pc-btn-bloque pc-res-imprimir", disabled: !estado.tipo, onclick: imprimir },
      [ico("fa-print"), " Imprimir vista previa"]));
    tarjeta.appendChild(practica
      ? h("p", { class: "pc-res-nota pc-res-practica" }, [ico("fa-graduation-cap"), " Modo práctica: este botón no guarda el pedido."])
      : h("p", { class: "pc-res-nota", text: "El No. de control y el No. de pedido se asignan al guardar." }));
    a.appendChild(tarjeta);
    if (arribaLista) { var nueva = a.querySelector(".pc-res-prod"); if (nueva) nueva.scrollTop = arribaLista; }
  }

  // ===================================================================== vista previa para imprimir

  //Arma en #pc_impresion una hoja con todo lo capturado (solo se ve al imprimir)
  function armarImpresion() {
    var z = vaciar($("pc_impresion"));
    if (!estado || !estado.tipo) return false;
    var e = estado, ex = e.tipo === 4, t = totales();
    function fila(et, v) { return h("tr", null, [h("th", { text: et }), h("td", { text: String(v || "—") })]); }
    function seccion(tit, filas) { z.appendChild(h("h2", { text: tit })); z.appendChild(h("table", { class: "datos" }, h("tbody", null, filas))); }
    function dir(o) { return [[o.calle, o.numero].filter(Boolean).join(" "), o.interior ? "Int. " + o.interior : "", o.colonia, o.ciudad, o.estado, o.cp ? "C.P. " + o.cp : ""].filter(Boolean).join(", "); }

    z.appendChild(h("div", { class: "marca", text: practica ? "PRÁCTICA · NO ES UN PEDIDO" : "VISTA PREVIA · PEDIDO SIN GUARDAR" }));
    z.appendChild(h("h1", { text: "Pedido " + nombreTipo(e.tipo) }));
    z.appendChild(h("p", { class: "sub", text: "Impreso el " + new Date().toLocaleString("es-MX") + " por " + usuario.nombre +
      ". El No. de control y el No. de pedido se asignan al guardar." }));

    var cl = e.cliente;
    seccion("Cliente", ex ? [fila("Cliente", "EXISTENCIAS PG")] : cl.modo === "nuevo"
      ? [fila("Cliente nuevo", cl.nuevo.nombre), fila("No. de cliente", cl.nuevo.numero), fila("RFC", cl.nuevo.rfc), fila("Teléfono", cl.nuevo.telefono),
        fila("Correo", cl.nuevo.email), fila("Dirección", dir({ calle: cl.nuevo.calle, numero: cl.nuevo.numero_ext, interior: cl.nuevo.interior, colonia: cl.nuevo.colonia,
          ciudad: cl.nuevo.ciudad, estado: cl.nuevo.estado, cp: cl.nuevo.cp }))]
      : [fila("Cliente", cl.nombre), fila("No. de cliente", cl.numero), fila("RFC", cl.rfc), fila("Ciudad", cl.ciudad)]);
    if (!ex) {
      var f = e.facturacion;
      seccion("Facturación", [fila("Razón social", f.razon), fila("RFC", f.rfc), fila("Dirección", dir(f)), fila("Teléfono", f.telefono), fila("Correo", f.email)]);
      var en = e.entrega;
      seccion("Entrega", [fila("Dirección", dir(en)), fila("Referencias", en.referencia), fila("Recibe", [en.contacto, en.telefono, en.email].filter(Boolean).join(" · ")),
        fila("Empaque", en.empaque === "Paqueteria" ? "Paquetería" : en.empaque), fila("Forma", [opciones.formas_entrega[en.forma], en.detalle].filter(Boolean).join(" · ")),
        fila("Horario", en.hora1 || en.hora2 ? (en.hora1 || "—") + " a " + (en.hora2 || "—") : ""),
        fila("Factura o recibo", en.adjunta_factura === "1" ? "Sí" : en.adjunta_factura === "2" ? "No (autorización de entrega sin factura o recibo)" : "")]);
      var d = e.detalle;
      seccion("Detalle y pago", [fila("Condiciones", d.condiciones), fila("Asesor", d.asesor), fila("Levantó", d.levanto), fila("Medio", d.medio), fila("LAB", d.lab),
        fila("Autorización", d.autorizacion), fila("Reglamentos", d.reglamentos), fila("Método de pago", opciones.metodos_pago[d.metodo_pago] || d.metodo_pago),
        fila("Forma de pago", d.forma_pago), fila("Uso de CFDI", d.uso_cfdi.replace(/\s+/g, " ")),
        fila("Envío a enlace", [d.fecha_envio_enlace, d.factura ? "Factura " + d.factura : "", d.otros].filter(Boolean).join(" · "))]);
    }
    var docs = docsDelTipo();
    if (docs) {
      seccion("Documentos", docs.requeridos.concat(docs.opcionales).map(function (c) {
        return fila(nombreDoc(c), archivos[c] ? archivos[c].name : docs.requeridos.indexOf(c) >= 0 ? "FALTA (requerido)" : "Sin archivo");
      }));
    }

    z.appendChild(h("h2", { text: "Productos (" + e.productos.length + " · " + t.piezas.toLocaleString("es-MX") + " piezas)" }));
    z.appendChild(h("table", { class: "prod" }, [
      h("thead", null, h("tr", null, [h("th", { text: "#" }), h("th", { text: "Código" }), h("th", { text: "Producto" }), h("th", { class: "num", text: "Cant." }),
        h("th", { class: "num", text: "Precio" }), h("th", { class: "num", text: "Importe" })])),
      h("tbody", null, e.productos.length ? e.productos.map(function (l, i) {
        return h("tr", null, [h("td", { text: String(i + 1) }), h("td", { text: l.codigo }),
          h("td", null, [h("div", { text: nombreLinea(l) }),
            String(l.descripcion || "").trim() && l.nombre ? h("div", { class: "nota", text: "En catálogo: " + l.nombre }) : null,
            l.observacion ? h("div", { class: "nota", text: "Nota para producción: " + l.observacion }) : null,
            l.inactivo ? h("div", { class: "nota", text: "Ya no está activo en el catálogo" }) : null]),
          h("td", { class: "num", text: String(l.cantidad) }), h("td", { class: "num", text: l.precio === null ? "—" : dinero(l.precio) }),
          h("td", { class: "num", text: dinero((l.precio || 0) * (+l.cantidad || 0)) })]);
      }) : h("tr", null, h("td", { colspan: 6, text: "Sin productos" }))),
      h("tfoot", null, [
        h("tr", null, [h("td", { colspan: 5, class: "num", text: "Subtotal" }), h("td", { class: "num", text: dinero(t.subtotal) })]),
        h("tr", null, [h("td", { colspan: 5, class: "num", text: "IVA 16%" }), h("td", { class: "num", text: dinero(t.iva) })]),
        h("tr", { class: "total" }, [h("td", { colspan: 5, class: "num", text: "Total estimado" }), h("td", { class: "num", text: dinero(t.total) })])
      ])
    ]));
    if (t.sinPrecio) z.appendChild(h("p", { class: "sub", text: t.sinPrecio + " producto(s) sin precio en el catálogo: se guardan con precio 0." }));
    if (String(e.observaciones || "").trim()) {
      z.appendChild(h("h2", { text: "Observaciones" }));
      z.appendChild(h("p", { class: "obs", text: e.observaciones }));
    }
    var falta = faltantes();
    if (falta.length) {
      z.appendChild(h("h2", { text: "Para guardar falta" }));
      z.appendChild(h("ul", null, falta.map(function (x) { return h("li", { text: x.titulo + ": " + x.texto }); })));
    }
    return true;
  }

  //La clase pc-imprime hace que al imprimir salga solo la hoja (sin ella se imprime la página como siempre)
  function prepararImpresion() {
    var ok = armarImpresion();
    document.body.classList.toggle("pc-imprime", ok);
    return ok;
  }

  function imprimir() {
    if (!prepararImpresion()) return;
    window.print();
  }

  //También con Ctrl+P: la hoja sale con lo capturado en ese momento
  window.addEventListener("beforeprint", prepararImpresion);
  window.addEventListener("afterprint", function () { document.body.classList.remove("pc-imprime"); });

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
    if (guardando || !estado) return;
    if (practica) {
      aviso("Está en modo práctica: este pedido no se guarda. Para capturar uno real, use «Salir de la práctica».", "", 7000);
      return;
    }
    var faltan = pendientes();
    if (faltan.length) {
      //Se marcan todos los pasos incompletos y se lleva al primero
      faltan.forEach(function (p) { errores[p] = validar(p); });
      var n = faltaParaGuardar().length;
      aviso("Aún no se puede guardar: falta" + (n === 1 ? " 1 dato" : "n " + n + " datos") + ". Están en «Para guardar falta», en el resumen.", "error", 6000);
      irAFalta(faltan[0]);
      return;
    }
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
    cerrarProductos();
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
        h("button", { type: "button", class: "pc-btn pc-btn-sec pc-btn-lg", onclick: function () { if (dejarComentario()) empezar(); } },
          [ico("fa-plus"), " Capturar otro pedido"])
      ]),
      cajaComentario(r.idpedido)
    ]));
    window.scrollTo(0, 0);
  }

  //Comentarios y sugerencias sobre la captura (ajax op=comentario; se leen en el Panel de administración, pestaña Pedidos)
  var COMENTARIO_MAX = 2000; //igual que PedidoCaptura::COMENTARIO_MAX

  function cajaComentario(idpedido) {
    var caja = h("div", { class: "pc-comentario" });
    function formulario(enfocar) {
      vaciar(caja);
      var campo = h("textarea", { id: "pc_comentario", class: "pc-control", rows: "3", maxlength: String(COMENTARIO_MAX),
        placeholder: "Ej. Me gustaría poder… / Se me dificultó…" });
      var cuenta = h("span", { class: "pc-comentario-cuenta", "aria-live": "polite" });
      var enviar = h("button", { type: "button", class: "pc-btn pc-btn-sec", disabled: true }, [ico("fa-paper-plane"), " Enviar comentario"]);
      function actualizar() {
        var n = campo.value.length;
        cuenta.textContent = n > COMENTARIO_MAX * 0.8 ? n + " / " + COMENTARIO_MAX : "";
        enviar.disabled = !campo.value.trim();
      }
      campo.addEventListener("input", actualizar);
      enviar.addEventListener("click", function () {
        var texto = campo.value.trim();
        if (!texto) return;
        enviar.disabled = true;
        campo.disabled = true;
        api("comentario", { comentario: texto, idpedido: idpedido || 0 }).then(function (r) {
          if (!r.ok) {
            campo.disabled = false;
            actualizar();
            errorRespuesta(r);
            return;
          }
          vaciar(caja);
          agregar(caja, [
            h("p", { class: "pc-comentario-gracias", role: "status" }, [ico("fa-check-circle"), " ¡Gracias! Recibimos su comentario."]),
            h("button", { type: "button", class: "pc-btn pc-btn-txt", onclick: function () { formulario(true); } }, "Enviar otro comentario")
          ]);
        });
      });
      agregar(caja, [
        h("label", { for: "pc_comentario" }, [ico("fa-comment-o"), " ¿Algo que podamos mejorar?"]),
        h("p", { class: "pc-ayuda", text: "Opcional. Cuéntenos qué se le dificultó o qué le gustaría que tuviera la captura." }),
        campo,
        h("div", { class: "pc-comentario-pie" }, [cuenta, enviar])
      ]);
      if (enfocar) campo.focus();
    }
    formulario(false);
    return caja;
  }

  //Hay un comentario escrito en la confirmación que no se ha enviado (ni se está enviando)
  function comentarioPendiente() {
    var campo = $("pc_comentario");
    return !!(campo && !campo.disabled && campo.value.trim());
  }

  //Capturar otro pedido desde la confirmación (al salir de la página pregunta el beforeunload)
  function dejarComentario() {
    return !comentarioPendiente() || confirm("Escribió un comentario y no lo ha enviado. ¿Salir sin enviarlo?");
  }

  // ===================================================================== inicio

  function empezar() {
    estado = estadoNuevo();
    archivos = {};
    errores = {};
    clienteDatos = null;
    recientes = null; //tras guardar, el último cliente usado debe aparecer
    filtros = filtrosNuevos();
    historial = { clave: "", pedidos: null, cargando: false, error: "", abierto: false, ver: {} };
    cerrarProductos();
    pintarTodo();
  }

  function restaurar(b) {
    estado = b;
    //Borradores de antes: sin campos automáticos, y el uso de CFDI pudo quedar con doble espacio
    if (!estado.auto) estado.auto = {};
    if (estado.detalle) estado.detalle.uso_cfdi = String(estado.detalle.uso_cfdi || "").replace(/\s+/g, " ").trim();
    //Las vistas ya no apuntan a pasos que no existan
    if (indicePaso(estado.paso) < 0) estado.paso = "tipo";
    archivos = {};
    errores = {};
    clienteDatos = null;
    cerrarProductos();
    sincronizarLineas();
    pintarTodo();
    cargarCliente(false);
    if (docsDelTipo()) aviso("Recuerde volver a adjuntar los documentos: no se guardan en el borrador.", "", 7000);
  }

  $("pc_atras").addEventListener("click", atras);
  $("pc_siguiente").addEventListener("click", siguiente);
  $("pc_ir_resumen").addEventListener("click", irAResumen);
  //La hoja para imprimir va directo en <body>: al imprimir se oculta todo lo demás (menú, encabezado, la captura)
  document.body.appendChild($("pc_impresion"));
  $("pc_descartar").addEventListener("click", function () {
    if (practica) {
      //En la práctica solo se empieza otro pedido de prueba: el borrador real no se toca
      if (!confirm("Se borrará el pedido de práctica. ¿Continuar?")) return;
      nuevaPractica();
      return;
    }
    if (!confirm("Se borrará todo lo capturado de este pedido. ¿Continuar?")) return;
    borrarBorrador();
    empezar();
  });

  // ===================================================================== modo práctica (guía)

  //Empieza un pedido de prueba. Su clave se registra en el servidor, que se niega a guardar un pedido con ella:
  //aunque algo fallara en la página, la práctica no puede convertirse en un pedido real.
  function nuevaPractica() {
    cerrarProductos();
    estado = estadoNuevo();
    estado.practica = true;
    archivos = {};
    errores = {};
    clienteDatos = null;
    filtros = filtrosNuevos();
    historial = { clave: "", pedidos: null, cargando: false, error: "", abierto: false, ver: {} };
    api("practica", { clave: estado.clave });
    pintarTodo();
  }

  function iniciarPractica() {
    if (!opciones || guardando) return false;
    if (!practica) {
      //Lo último del pedido real queda escrito ya (el guardado con retraso no corre durante la práctica)
      escribirBorrador();
      practica = { estado: estado, archivos: archivos, errores: errores, clienteDatos: clienteDatos, filtros: filtros, historial: historial,
        borradorPendiente: borradorPendiente, restaurarVisible: !$("pc_restaurar").hidden };
      $("pc_restaurar").hidden = true;
      //Un «Deshacer» de antes de la práctica no debe aplicarse sobre ella
      vaciar($("pc-avisos"));
      raiz.classList.add("pc-en-practica");
      $("pc_practica").hidden = false;
    }
    nuevaPractica();
    return true;
  }

  //Descarta la práctica y devuelve al usuario exactamente lo que tenía (mensaje: aviso propio de la guía)
  function terminarPractica(mensaje) {
    if (!practica) return;
    cerrarProductos();
    var r = practica;
    practica = null;
    estado = r.estado;
    archivos = r.archivos;
    errores = r.errores;
    clienteDatos = r.clienteDatos;
    filtros = r.filtros;
    historial = r.historial;
    borradorPendiente = r.borradorPendiente;
    $("pc_restaurar").hidden = !r.restaurarVisible;
    $("pc_practica").hidden = true;
    raiz.classList.remove("pc-en-practica");
    vaciar($("pc-avisos"));
    pintarTodo();
    window.scrollTo(0, 0);
    aviso(typeof mensaje === "string" ? mensaje : "Salió de la práctica. Nada de lo que capturó en ella se guardó.", "ok", 5000);
  }

  //Lo que la guía (scripts/pedido_captura_guia.js) puede consultar y hacer. Va en el elemento #pc, no en window.
  raiz.pcGuia = {
    listo: function () { return !!opciones; },
    usuarioId: function () { return usuario ? usuario.id : 0; },
    enPractica: function () { return !!practica; },
    //Un pedido a medias en pantalla o un borrador que aún no decide si continuar
    teniaPedido: function () { return !!(practica && ((practica.estado && practica.estado.tipo) || practica.borradorPendiente)); },
    iniciarPractica: iniciarPractica,
    terminarPractica: terminarPractica,
    estado: function () { return estado; },
    paso: function () { return estado ? estado.paso : ""; },
    tienePaso: function (id) { return !!estado && indicePaso(id) >= 0; },
    irA: function (id) { if (estado && indicePaso(id) >= 0 && estado.paso !== id) irA(id); },
    siguiente: function () { if (estado) siguiente(); },
    ventanaAbierta: function () { return modalAbierto; },
    //«Hacerlo por mí»: lo mínimo de cada paso, solo dentro de la práctica
    hacer: function (que) {
      if (!practica || !estado) return;
      if (que === "tipo") { elegirTipo(1); return; }
      if (que === "cliente") {
        if (recientes && recientes.clientes && recientes.clientes.length) { elegirCliente(recientes.clientes[0]); return; }
        estado.cliente.modo = "nuevo";
        estado.cliente.nuevo.nombre = "CLIENTE DE PRÁCTICA";
        cambio();
        siguiente();
        return;
      }
      if (que === "producto") {
        cargarCatalogo().then(function (cat) {
          if (!cat || !practica) return;
          var p = cat.lista.filter(function (x) { return x.precio > 0; })[0] || cat.lista[0];
          if (estado.paso !== "productos") irA("productos");
          if (p) agregarProducto(p);
        });
        return;
      }
      if (que === "entrega") {
        var en = estado.entrega;
        if (!en.empaque) en.empaque = opciones.empaques[0];
        if (!en.adjunta_factura) en.adjunta_factura = "1";
        cambio();
        if (estado.paso === "entrega") pintarContenido();
      }
    }
  };
  $("pc_practica_salir").addEventListener("click", terminarPractica);
  window.addEventListener("beforeunload", function (e) {
    //Guardando, o con un comentario sin enviar en la confirmación (Abrir el pedido, el menú, cerrar la pestaña)
    if (guardando || comentarioPendiente()) { e.preventDefault(); e.returnValue = ""; }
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
    sugerencias = r.sugerencias || {};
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
    //Aviso para la guía paso a paso
    raiz.dispatchEvent(new CustomEvent("pc:listo"));
  });
})();
