//Guía paso a paso de la captura nueva de pedidos (pedido_captura.php). Ver docs/pedido_captura.md.
//
//Resalta cada parte de la pantalla con una explicación y, en los pasos clave, espera a que el usuario lo haga
//(con la opción «Hacerlo por mí»). Todo ocurre en el modo práctica de scripts/pedido_captura.js: el pedido de la
//guía nunca se guarda (la página no lo envía y el servidor rechaza su clave) y el borrador real no se toca.
(function () {
  "use strict";

  var raiz = document.getElementById("pc");
  if (!raiz || !raiz.pcGuia) return;
  var g = raiz.pcGuia;

  // ===================================================================== utilidades

  function $(id) { return document.getElementById(id); }
  function q(s) { return document.querySelector(s); }
  function qa(s) { return [].slice.call(document.querySelectorAll(s)); }
  //Crea un elemento; el texto va siempre con textContent
  function h(tag, attrs, hijos) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v === null || v === undefined || v === false) return;
      if (k === "class") e.className = v;
      else if (k === "text") e.textContent = v;
      else if (k.slice(0, 2) === "on" && typeof v === "function") e.addEventListener(k.slice(2), v);
      else if (k === "disabled") e.disabled = !!v;
      else e.setAttribute(k, v === true ? "" : v);
    });
    (Array.isArray(hijos) ? hijos : hijos === undefined || hijos === null ? [] : [hijos]).forEach(function (c) {
      if (c === null || c === undefined || c === false) return;
      e.appendChild(typeof c === "string" ? document.createTextNode(c) : c);
    });
    return e;
  }
  function ico(n) { return h("i", { class: "fa " + n, "aria-hidden": "true" }); }
  function vaciar(e) { while (e.firstChild) e.removeChild(e.firstChild); return e; }
  //Texto con negritas: ["Elija ", ["b", "Comercial"], "."]
  function rico(partes) { return partes.map(function (p) { return Array.isArray(p) ? h("b", { text: p[1] }) : p; }); }
  function noExistencias() { var e = g.estado(); return !!e && e.tipo !== 4; }

  // ===================================================================== pasos de la guía
  //paso: paso de la captura donde ocurre (la guía lo abre); sel: lo que se resalta; si: se muestra solo si devuelve true;
  //accion: lo que el usuario hace (la guía espera a que hecho() sea true); centrado: sin resaltar nada.

  var PASOS = [
    { id: "inicio", centrado: true, icono: "fa-map-signs", titulo: "Guía para capturar un pedido",
      texto: [["Le mostraremos cómo capturar un pedido. Usted hará cada paso en un ", ["b", "pedido de práctica"], "."],
        ["Está en modo práctica: ", ["b", "nada se guarda"], " y el botón Guardar no envía el pedido."],
        ["Puede cerrarla cuando quiera con la × y volver a verla con el botón ", ["b", "Guía paso a paso"], "."]],
      extra: function () { return g.teniaPedido() ? ["Su pedido sin terminar queda a salvo: regresa tal cual al salir de la práctica."] : null; },
      boton: "Empezar" },
    { id: "pasos", icono: "fa-list-ol", titulo: "Los pasos del pedido", sel: function () { return $("pc_pasos"); },
      texto: [["Arriba están los pasos del pedido. Cambian según el tipo: por ejemplo, Existencias solo pide productos."],
        ["Puede regresar a cualquier paso con un clic, sin perder lo capturado."]] },
    { id: "tipo", paso: "tipo", icono: "fa-shopping-cart", titulo: "1. Elija el tipo de pedido", sel: function () { return q("#pc_contenido .pc-tipos"); },
      texto: [["La mayoría son ", ["b", "Comercial"], ". Licitación y Muestras piden documentos; Existencias es producción para inventario."]],
      accion: { texto: ["Haga clic en ", ["b", "Comercial"], "."], hecho: function (e) { return e.tipo > 0; }, hacer: function () { g.hacer("tipo"); } } },
    { id: "cliente", paso: "cliente", si: noExistencias, icono: "fa-user", titulo: "2. Busque el cliente", sel: function () { return $("pc_contenido"); },
      texto: [["Escriba parte del nombre, el número de cliente o el RFC. Sin escribir nada aparecen sus clientes recientes."],
        ["Si no existe, use ", ["b", "Registrar cliente nuevo"], "."]],
      accion: { texto: ["Elija un cliente de la lista, o regístrelo y luego use ", ["b", "Siguiente"], " aquí abajo."], hecho: function (e) {
        return (e.cliente.modo === "existente" && !!e.cliente.id) || (e.cliente.modo === "nuevo" && !!e.cliente.nuevo.nombre.trim());
      },
      //Con cliente nuevo no avanza sola: la primera letra del nombre ya cuenta como hecho y faltaría el resto del formulario
      sola: function (e) { return e.cliente.modo === "existente"; },
      textoHecho: function (e) { return e.cliente.modo === "nuevo" ? ["Capture los demás datos que tenga del cliente y luego use ", ["b", "Siguiente"], "."] : null; },
      hacer: function () { g.hacer("cliente"); } } },
    { id: "resumen", icono: "fa-file-text-o", titulo: "El resumen del pedido", sel: function () { return q("#pc_resumen .pc-tarjeta"); },
      texto: [["Aquí se va armando el pedido: cliente, entrega, productos y total. En el celular está abajo."],
        [["b", "Para guardar falta"], " le dice qué le falta según el tipo de pedido. Cada renglón lo lleva al paso donde se captura."]] },
    { id: "familias", paso: "productos", icono: "fa-th-large", titulo: "3. Busque los productos", sel: function () { return q("#pc_contenido .pc-familias"); },
      texto: [["Elija una ", ["b", "familia"], " para ver solo esos productos. El número dice cuántos hay."],
        ["Se puede combinar con lo que escriba y con los filtros (subtipo, modelo, tamaño, color…)."]] },
    { id: "agregar", paso: "productos", icono: "fa-plus-circle", titulo: "Agregue un producto", sel: function () { return q("#pc_contenido .pc-prod-buscar"); },
      texto: [["Escriba, por ejemplo, ", ["b", "silla"], ", y pulse ", ["b", "Enter"], " para agregar el primer resultado, o haga clic en el que quiera."]],
      accion: { texto: ["Agregue un producto al pedido."], hecho: function (e) { return e.productos.length > 0; }, hacer: function () { g.hacer("producto"); } } },
    { id: "ultimo", paso: "productos", icono: "fa-sort-numeric-asc", titulo: "La cantidad", sel: function () { return q("#pc_contenido .pc-ultimo"); },
      texto: [["Aquí aparece lo último que agregó, con su cantidad lista para escribirla. Otro ", ["b", "Enter"], " regresa al buscador."],
        [["b", "Descripción y nota"], " abre el producto para cambiar su descripción o dejar una nota para producción."],
        ["Si el producto viene en varios colores, ", ["b", "Otros colores"], " los muestra para agregarlos con +."]] },
    { id: "anterior", paso: "productos", icono: "fa-history", titulo: "¿Repite un pedido?", sel: function () { return q("#pc_contenido .pc-hist"); },
      si: function () { var e = g.estado(); return !!e && (e.tipo === 4 || (e.cliente.modo === "existente" && !!e.cliente.id)); },
      texto: [["Aquí están los últimos pedidos del cliente. ", ["b", "Copiar"], " agrega sus productos con la misma cantidad, descripción y nota."],
        ["El precio es siempre el del catálogo actual."]] },
    { id: "lista", icono: "fa-list", titulo: "Sus productos", sel: function () { return [q("#pc_resumen .pc-res-prod-cab"), q("#pc_resumen .pc-res-prod"), q("#pc_resumen .pc-res-ver")]; },
      texto: [["Los productos del pedido están en el resumen. Haga clic en uno, o en ", ["b", "Ver y editar productos"],
        ", para cambiar cantidad, descripción o nota, o para quitarlo."]] },
    { id: "siguiente", paso: "productos", icono: "fa-arrow-right", titulo: "Pase al siguiente paso", sel: function () { return $("pc_siguiente"); },
      texto: [["Al terminar cada paso use ", ["b", "Siguiente"], ". Si falta algo, se lo indica arriba y marca los campos en rojo."]],
      accion: { texto: ["Haga clic en ", ["b", "Siguiente"], "."], hecho: function (e) { return e.paso !== "productos"; }, hacer: function () { g.siguiente(); } } },
    { id: "documentos", paso: "documentos", icono: "fa-paperclip", titulo: "Documentos", sel: function () { return q("#pc_contenido .pc-docs"); },
      texto: [["Licitación y Muestras piden documentos. Arrastre el archivo al recuadro o haga clic para elegirlo."],
        ["En la práctica puede probarlo: los archivos no se suben."]] },
    { id: "facturacion", paso: "facturacion", si: noExistencias, icono: "fa-file-text", titulo: "4. Datos de facturación",
      sel: function () { return q("#pc_contenido .pc-dirs"); },
      texto: [["Elija los datos con los que se factura o capture otros. Si el cliente tiene unos solos, ya vienen elegidos."]] },
    { id: "direccion", paso: "entrega", si: noExistencias, icono: "fa-map-marker", titulo: "5. Dirección de entrega",
      sel: function () { return [q("#pc_contenido .pc-req-tit"), q("#pc_contenido .pc-dirs")]; },
      texto: [["Elija una dirección del cliente o capture una nueva. Lo que lleva ", ["b", "*"], " es obligatorio; de la dirección basta la calle o la ciudad."]] },
    { id: "obligatorios", paso: "entrega", si: noExistencias, icono: "fa-asterisk", titulo: "Empaque y factura",
      sel: function () { return qa("#pc_contenido .pc-req-grande"); },
      texto: [["Estos dos datos son obligatorios y están resaltados. Si faltan, se marcan en rojo."]],
      accion: { texto: ["Elija el ", ["b", "empaque"], " y si la entrega ", ["b", "lleva factura o recibo"], "."],
        hecho: function (e) { return !!e.entrega.empaque && !!e.entrega.adjunta_factura; }, hacer: function () { g.hacer("entrega"); } } },
    { id: "detalle", paso: "detalle", si: noExistencias, icono: "fa-credit-card", titulo: "6. Detalle y pago", sel: function () { return $("pc_contenido"); },
      texto: [["Nada aquí es obligatorio: llene lo que sepa (condiciones, asesor, método y forma de pago, uso de CFDI)."],
        ["Con un cliente que ya tiene pedidos, estos datos vienen de su último pedido; si no, de lo que usted pone casi siempre. Revíselos: el aviso morado dice de dónde salió cada uno."]] },
    { id: "revisar", paso: "revisar", icono: "fa-check-square-o", titulo: "Revise el pedido", sel: function () { return $("pc_contenido"); },
      texto: [["Aquí ve todo junto. ", ["b", "Editar"], " lo lleva al paso para corregirlo."],
        ["Al final puede escribir observaciones para producción, embarques o facturación."]] },
    { id: "guardar", icono: "fa-floppy-o", titulo: "Guardar el pedido",
      sel: function () { return [q("#pc_res_falta") || q("#pc_resumen .pc-res-listo"), $("pc_guardar"), q("#pc_resumen .pc-res-practica")]; },
      texto: [["Cuando no falta nada, ", ["b", "Guardar pedido"], " se enciende. Al guardar se asignan el No. de control y el No. de pedido."],
        [["b", "En la práctica este botón no guarda."]]] },
    { id: "imprimir", icono: "fa-print", titulo: "Vista previa", sel: function () { return q("#pc_resumen .pc-res-imprimir"); },
      texto: [["Imprime una hoja con todo lo capturado, para revisarla o enviarla antes de guardar. En la práctica sale marcada como práctica."]] },
    { id: "fin", centrado: true, icono: "fa-flag-checkered", titulo: "¡Listo!",
      texto: [["Ya sabe capturar un pedido. Puede seguir practicando o salir: al salir se descarta el pedido de práctica."]],
      fin: true }
  ];

  // ===================================================================== estado de la guía

  var capa = null, hoyo = null, globo = null, flecha = null, bloqueos = [];
  var idx = -1, ultimoIdx = 0, reloj = null, avance = null;
  var accionHecha = false, accionAlEntrar = false, porMi = false, desplazado = false;
  var cajaAccion = null, btnSig = null;
  var MARGEN = 6;

  function claveVista() { return "pgmanage_pedido_guia_" + g.usuarioId(); }
  function marcarVista() { try { localStorage.setItem(claveVista(), "1"); } catch (e) { /* sin almacenamiento */ } }
  function yaVista() { try { return !!localStorage.getItem(claveVista()); } catch (e) { return true; } }

  function valido(p) {
    if (p.si && !p.si()) return false;
    if (p.paso && !g.tienePaso(p.paso)) return false;
    return true;
  }

  function objetivos(p) {
    if (p.centrado || !p.sel) return [];
    var r = p.sel();
    if (!Array.isArray(r)) r = [r];
    return r.filter(function (e) {
      if (!e) return false;
      var b = e.getBoundingClientRect();
      return b.width > 0 && b.height > 0;
    });
  }

  // ===================================================================== pintar

  function crearCapa() {
    capa = h("div", { class: "pcg-capa" });
    for (var i = 0; i < 4; i++) {
      var b = h("div", { class: "pcg-bloqueo", onclick: sacudir });
      bloqueos.push(b);
      capa.appendChild(b);
    }
    hoyo = h("div", { class: "pcg-hoyo" });
    globo = h("div", { class: "pcg-globo", role: "dialog", "aria-modal": "false", "aria-labelledby": "pcg_tit" });
    flecha = h("div", { class: "pcg-flecha", "aria-hidden": "true" });
    capa.appendChild(hoyo);
    capa.appendChild(globo);
    document.body.appendChild(capa);
    //En celular el globo tapa la parte de abajo: espacio extra para poder subir lo último de la página
    document.body.classList.add("pcg-activa");
  }

  function sacudir() {
    globo.classList.remove("sacude");
    void globo.offsetWidth;
    globo.classList.add("sacude");
  }

  function pintarGlobo(p) {
    vaciar(globo);
    globo.classList.toggle("centrado", !!p.centrado);
    globo.scrollTop = 0;
    globo.appendChild(h("button", { type: "button", class: "pcg-cerrar", "aria-label": "Salir de la guía", title: "Salir de la guía (Esc)", onclick: salir }, ico("fa-times")));
    globo.appendChild(h("div", { class: "pcg-ico" }, ico(p.icono)));
    globo.appendChild(h("h3", { id: "pcg_tit", text: p.titulo }));
    p.texto.forEach(function (par) { globo.appendChild(h("p", null, rico(par))); });
    var extra = p.extra && p.extra();
    if (extra) globo.appendChild(h("p", { class: "pcg-nota" }, [ico("fa-shield"), " "].concat(rico(extra))));
    cajaAccion = null;
    if (p.accion) {
      cajaAccion = h("div", { class: "pcg-accion", "aria-live": "polite" });
      globo.appendChild(cajaAccion);
    }

    var lista = PASOS.filter(valido);
    var pos = lista.indexOf(p) + 1;
    var pie = h("div", { class: "pcg-pie" });
    pie.appendChild(h("span", { class: "pcg-cuenta", text: p.centrado && !p.fin && idx === 0 ? "" : pos + " de " + lista.length }));
    if (p.fin) {
      pie.appendChild(h("button", { type: "button", class: "pcg-btn sec", onclick: function () { marcarVista(); salir(); } }, "Seguir practicando"));
      btnSig = h("button", { type: "button", class: "pcg-btn pri", onclick: function () { marcarVista(); salir(); g.terminarPractica(); } }, "Salir de la práctica");
    } else {
      if (idx > 0) pie.appendChild(h("button", { type: "button", class: "pcg-btn sec", onclick: function () { ir(idx - 1, -1); } }, "Atrás"));
      btnSig = h("button", { type: "button", class: "pcg-btn pri", onclick: function () { ir(idx + 1, 1); } }, p.boton || "Siguiente");
    }
    pie.appendChild(btnSig);
    globo.appendChild(pie);
    globo.appendChild(h("div", { class: "pcg-barra", "aria-hidden": "true" }, h("div", { style: "width: " + Math.round(pos / lista.length * 100) + "%;" })));
    globo.appendChild(flecha);
    if (p.accion) pintarAccion(p);
  }

  function pintarAccion(p) {
    vaciar(cajaAccion);
    cajaAccion.className = "pcg-accion" + (accionHecha ? " hecha" : "");
    cajaAccion.appendChild(h("div", { class: "tit" }, accionHecha ? [ico("fa-check"), " Hecho"] : [ico("fa-hand-pointer-o"), " Ahora usted"]));
    var hechoTxt = accionHecha && p.accion.textoHecho && g.estado() ? p.accion.textoHecho(g.estado()) : null;
    cajaAccion.appendChild(h("div", null, accionHecha ? (hechoTxt ? rico(hechoTxt) : ["¡Bien! Siga con el siguiente paso."]) : rico(p.accion.texto)));
    if (!accionHecha) {
      cajaAccion.appendChild(h("button", { type: "button", class: "pcg-hacer", onclick: function () { porMi = true; p.accion.hacer(); } }, "Hacerlo por mí"));
    }
    btnSig.disabled = !accionHecha;
    btnSig.title = accionHecha ? "" : "Primero haga el paso o use «Hacerlo por mí»";
  }

  //Ubica el recorte (lo resaltado), los bloqueos alrededor y el globo con su flecha
  function colocar(p) {
    var vw = document.documentElement.clientWidth, vh = window.innerHeight;
    var els = objetivos(p);
    var r = null;
    if (els.length) {
      r = { top: Infinity, left: Infinity, bottom: -Infinity, right: -Infinity };
      els.forEach(function (e) {
        var b = e.getBoundingClientRect();
        r.top = Math.min(r.top, b.top); r.left = Math.min(r.left, b.left);
        r.bottom = Math.max(r.bottom, b.bottom); r.right = Math.max(r.right, b.right);
      });
      r.top -= MARGEN; r.left -= MARGEN; r.bottom += MARGEN; r.right += MARGEN;
      //Al entrar al paso, lo resaltado se trae a la vista (una vez: luego el usuario puede desplazarse)
      if (!desplazado) {
        desplazado = true;
        var arriba = vw < 640 ? 64 : 80, abajo = vw < 640 ? vh - globo.offsetHeight - 16 : vh - 16;
        if (r.top < arriba || r.bottom > abajo) {
          window.scrollBy(0, r.top - arriba);
          return colocar(p);
        }
      }
    }
    var ht = 0, hl = 0, hb = 0, hr = 0, hay = false;
    if (r) {
      ht = Math.max(r.top, 2); hl = Math.max(r.left, 2); hb = Math.min(r.bottom, vh - 2); hr = Math.min(r.right, vw - 2);
      hay = hb > ht + 4 && hr > hl + 4;
    }
    var cajas = hay ? [[0, 0, vw, ht], [0, hb, vw, vh - hb], [0, ht, hl, hb - ht], [hr, ht, vw - hr, hb - ht]] : [[0, 0, vw, vh], [0, 0, 0, 0], [0, 0, 0, 0], [0, 0, 0, 0]];
    cajas.forEach(function (c, i) {
      var s = bloqueos[i].style;
      s.left = c[0] + "px"; s.top = c[1] + "px"; s.width = Math.max(0, c[2]) + "px"; s.height = Math.max(0, c[3]) + "px";
    });
    hoyo.classList.toggle("sin", !hay);
    hoyo.style.left = (hay ? hl : vw / 2) + "px";
    hoyo.style.top = (hay ? ht : vh / 2) + "px";
    hoyo.style.width = (hay ? hr - hl : 0) + "px";
    hoyo.style.height = (hay ? hb - ht : 0) + "px";

    //En pantallas angostas el globo va fijo abajo (CSS)
    flecha.className = "pcg-flecha";
    if (vw < 640) { globo.style.left = ""; globo.style.top = ""; return; }
    var gw = globo.offsetWidth, gh = globo.offsetHeight, M = 16, x, y;
    function entre(v, a, b) { return Math.max(a, Math.min(b, v)); }
    if (!hay) {
      x = (vw - gw) / 2; y = (vh - gh) / 2;
    } else if (hr + M + gw <= vw - 8) {
      x = hr + M; y = entre((ht + hb) / 2 - gh / 2, 8, vh - gh - 8);
      flecha.className = "pcg-flecha izq"; flecha.style.top = entre((ht + hb) / 2 - y - 7, 14, gh - 28) + "px"; flecha.style.left = "";
    } else if (hl - M - gw >= 8) {
      x = hl - M - gw; y = entre((ht + hb) / 2 - gh / 2, 8, vh - gh - 8);
      flecha.className = "pcg-flecha der"; flecha.style.top = entre((ht + hb) / 2 - y - 7, 14, gh - 28) + "px"; flecha.style.left = "";
    } else if (hb + M + gh <= vh - 8) {
      y = hb + M; x = entre((hl + hr) / 2 - gw / 2, 8, vw - gw - 8);
      flecha.className = "pcg-flecha arr"; flecha.style.left = entre((hl + hr) / 2 - x - 7, 14, gw - 28) + "px"; flecha.style.top = "";
    } else if (ht - M - gh >= 8) {
      y = ht - M - gh; x = entre((hl + hr) / 2 - gw / 2, 8, vw - gw - 8);
      flecha.className = "pcg-flecha aba"; flecha.style.left = entre((hl + hr) / 2 - x - 7, 14, gw - 28) + "px"; flecha.style.top = "";
    } else {
      //Lo resaltado ocupa casi toda la pantalla: el globo va en la esquina
      x = vw - gw - 20; y = vh - gh - 20;
    }
    globo.style.left = Math.round(x) + "px";
    globo.style.top = Math.round(y) + "px";
  }

  function tic() {
    if (!capa || idx < 0) return;
    //Con la ventana de productos abierta, la guía se aparta y regresa al cerrarla
    var aparte = g.ventanaAbierta() || !g.enPractica();
    capa.style.display = aparte ? "none" : "";
    if (!g.enPractica()) { salir(); return; }
    if (aparte) return;
    var p = PASOS[idx];
    if (p.accion && g.estado()) {
      var hecho = !!p.accion.hecho(g.estado());
      if (hecho !== accionHecha) {
        accionHecha = hecho;
        pintarAccion(p);
        //Al completarlo, la guía sigue sola (si ya estaba hecho al llegar, o el paso pide más datos, espera a «Siguiente»)
        var sola = porMi || !p.accion.sola || p.accion.sola(g.estado());
        if (hecho && sola && !accionAlEntrar && !avance) avance = setTimeout(function () { avance = null; if (capa && PASOS[idx] === p) ir(idx + 1, 1); }, 1100);
      }
    }
    colocar(p);
  }

  // ===================================================================== navegación

  function ir(n, dir) {
    dir = dir || 1;
    while (n >= 0 && n < PASOS.length && !valido(PASOS[n])) n += dir;
    if (n < 0) n = 0;
    if (n >= PASOS.length) n = PASOS.length - 1;
    clearTimeout(avance);
    avance = null;
    idx = n;
    ultimoIdx = n;
    var p = PASOS[n];
    if (p.paso && g.paso() !== p.paso) g.irA(p.paso);
    accionAlEntrar = accionHecha = p.accion ? !!p.accion.hecho(g.estado()) : false;
    porMi = false;
    desplazado = false;
    pintarGlobo(p);
    colocar(p);
    //Sin acción, el foco va al botón para seguir con el teclado; con acción, se queda en el campo que abre el paso
    if (!p.accion || accionHecha) {
      setTimeout(function () { if (btnSig && capa) { try { btnSig.focus({ preventScroll: true }); } catch (e) { btnSig.focus(); } } }, 60);
    }
  }

  function empezar(desde) {
    if (!g.listo()) return;
    //Desde el principio: un pedido de práctica nuevo. Al retomar, se sigue con el que ya tenía (si lo descartó, de nuevo).
    if (desde === 0 || !g.enPractica() || !g.estado().tipo) {
      if (!g.iniciarPractica()) return;
      desde = 0;
    }
    if (!capa) crearCapa();
    clearInterval(reloj);
    reloj = setInterval(tic, 150);
    window.addEventListener("scroll", alMover, true);
    window.addEventListener("resize", alMover);
    document.addEventListener("keydown", alTeclear, true);
    window.scrollTo(0, 0);
    ir(desde, 1);
  }

  function salir() {
    //Si la cierra en la bienvenida sin haber hecho nada, tampoco se queda en la práctica
    var sinEmpezar = idx === 0 && g.enPractica() && !g.estado().tipo;
    clearInterval(reloj);
    clearTimeout(avance);
    reloj = avance = null;
    window.removeEventListener("scroll", alMover, true);
    window.removeEventListener("resize", alMover);
    document.removeEventListener("keydown", alTeclear, true);
    if (capa && capa.parentNode) capa.parentNode.removeChild(capa);
    document.body.classList.remove("pcg-activa");
    capa = hoyo = globo = flecha = null;
    bloqueos = [];
    idx = -1;
    if (sinEmpezar) {
      g.terminarPractica("Puede ver la guía cuando quiera con el botón «Guía paso a paso».");
      $("pc_guia").focus();
      return;
    }
    var b = $("pc_practica_guia");
    if (b && !b.closest("[hidden]")) b.focus();
  }

  function alMover() { if (capa && idx >= 0 && capa.style.display !== "none") colocar(PASOS[idx]); }
  function alTeclear(e) {
    if (e.key === "Escape" && capa && capa.style.display !== "none") { e.preventDefault(); e.stopPropagation(); salir(); }
  }

  // ===================================================================== botones de la página

  //La primera vez que el usuario abre la captura, la guía empieza sola; se marca como vista desde ese momento, así que
  //después solo queda el botón «Guía paso a paso» (aunque la cierre al principio)
  function activar() {
    $("pc_guia").disabled = false;
    if (!yaVista() && !g.enPractica()) {
      marcarVista();
      empezar(0);
    }
  }
  $("pc_guia").addEventListener("click", function () { empezar(0); });
  $("pc_practica_guia").addEventListener("click", function () { empezar(ultimoIdx); });
  if (g.listo()) activar(); else raiz.addEventListener("pc:listo", activar);
})();
