//Pestaña "Errores" del panel de administración (panel_admin.php). Registro de errores de todo el sistema
//(config/errores_registro.php) agrupados por firma, con el detalle de cada vez y la ruta que siguió el usuario.
//Usa las utilidades de scripts/panel_admin.js (window.panelAdmin): mismas peticiones verificadas y token CSRF.
//Todo se pinta con textContent, nunca como HTML: los mensajes y la ruta pueden traer texto de los usuarios.
(function () {
  "use strict";

  var P = window.panelAdmin;
  if (!P || !document.getElementById("pa_tab_errores_vista")) return;

  var crear = P.crear;
  var fmt = P.fmt;
  var est = { periodo: "7d", datos: null, cargando: false, firma: null, buscar: null };

  var TIPOS = { php: "PHP", excepcion: "Excepción", respuesta: "Respuesta", js: "JavaScript", promesa: "Promesa",
    recurso: "Archivo no cargó", ajax: "Petición", red: "Sin conexión", modulo: "Módulo" };
  var NIVELES = { fatal: ["alerta", "Fatal"], error: ["alerta", "Error"], advertencia: ["aviso", "Advertencia"], aviso: ["info", "Aviso"] };
  var ESTADOS = { nuevo: "Nuevo", reaparecio: "Reapareció", resuelto: "Resuelto", ignorado: "Ignorado" };
  var PASOS = { peticion: "Petición", vista: "Abrió", clic: "Clic", eligio: "Eligió", ventana: "Ventana", error: "Error" };

  function el(id) { return document.getElementById(id); }

  function insignias(cont, e) {
    var n = NIVELES[e.nivel] || ["info", e.nivel || ""];
    P.senal(cont, "info", (e.origen === "servidor" ? "Servidor · " : "Navegador · ") + (TIPOS[e.tipo] || e.tipo));
    if (n[1]) P.senal(cont, n[0], n[1]);
  }

  function insigniaEstado(estado) {
    return crear("span", "pe_estado " + estado, ESTADOS[estado] || estado);
  }

  function donde(e) {
    var t = e.archivo || "";
    if (e.linea) t += ":" + e.linea;
    return t;
  }

  // ===================== Lista =====================

  function filtros() {
    return { periodo: est.periodo, estado: el("pe_estado").value, origen: el("pe_origen").value,
      sin_avisos: el("pe_sin_avisos").checked ? "1" : "0", texto: el("pe_busqueda").value.trim() };
  }

  function cargar() {
    //Un filtro que cambia mientras carga: se vuelve a pedir al terminar, con los filtros de ese momento
    if (est.cargando) { est.otra = true; return; }
    est.cargando = true;
    est.otra = false;
    el("pe_hora").textContent = "Cargando...";
    P.peticion("errores_resumen", filtros()).then(function (r) {
      est.cargando = false;
      if (est.otra) { cargar(); return; }
      if (!r.ok) { if (!r.verificar) el("pe_hora").textContent = r.message || "No se pudo cargar."; return; }
      P.renovar(r);
      est.datos = r;
      pintarLista();
    });
  }

  function tarjeta(etiqueta, valor, detalle, critico) {
    var t = crear("div", "pa_kpi" + (critico ? " critico" : ""));
    t.appendChild(crear("span", "pa_kpi_etq", etiqueta));
    t.appendChild(crear("span", "pa_kpi_val", fmt(valor)));
    t.appendChild(crear("span", "pa_kpi_det", detalle || ""));
    return t;
  }

  function pintarLista() {
    var r = est.datos;
    el("pe_hora").textContent = "Actualizado: " + r.hora;
    el("pe_carpeta").textContent = "Archivos del registro: " + r.carpeta;

    var aviso = el("pe_aviso");
    aviso.innerHTML = "";
    if (!r.activo) aviso.appendChild(crear("div", "pa_aviso_critico", "El registro de errores está apagado: no se anota nada nuevo. Actívelo en los ajustes, al final de esta pestaña."));
    if (r.truncado) aviso.appendChild(crear("div", "pa_nota", "El periodo tiene demasiados registros: se dejaron fuera los días más viejos. Elija un periodo más corto para verlo completo."));
    if (r.dias < { "24h": 1, "7d": 7, "30d": 30, "90d": 90 }[est.periodo]) {
      aviso.appendChild(crear("div", "pa_nota", "Se conservan " + r.dias + " días de errores: el periodo se limitó a esos días."));
    }

    var k = r.kpis;
    var kpis = el("pe_kpis");
    kpis.innerHTML = "";
    kpis.appendChild(tarjeta("Pendientes", k.pendientes, k.reaparecidos ? k.reaparecidos + " reaparecieron" : "errores distintos sin revisar", k.pendientes > 0));
    kpis.appendChild(tarjeta("Errores distintos", k.distintos, "en el periodo"));
    kpis.appendChild(tarjeta("Veces", k.ocurrencias, "en el periodo"));
    kpis.appendChild(tarjeta("Última hora", k.ultima_hora, "veces"));
    kpis.appendChild(tarjeta("Usuarios afectados", k.usuarios, "con sesión"));

    var caja = el("pe_lista");
    var envoltura = crear("div", "pm_tabla");
    caja.innerHTML = "";
    caja.appendChild(envoltura);
    P.tabla(envoltura, [
      { t: "Estado", celda: function (f) { return insigniaEstado(f.estado); } },
      { t: "Error", clase: "", celda: function (f) {
        var c = crear("div");
        var s = crear("div");
        insignias(s, f);
        c.appendChild(s);
        c.appendChild(crear("div", "pe_msg", f.mensaje));
        var lugar = donde(f);
        var modulos = (f.modulos || []).map(function (m) { var x = m.split("|"); return x[0] + (x[1] ? "?op=" + x[1] : ""); });
        if (modulos.length && modulos[0] !== f.archivo) lugar += (lugar ? " · desde " : "") + modulos.join(", ");
        if (lugar) c.appendChild(crear("div", "pe_donde", lugar));
        return c;
      } },
      { t: "Veces", num: true, celda: function (f) { return fmt(f.total) + (f.hoy ? " (hoy " + fmt(f.hoy) + ")" : ""); } },
      { t: "Usuarios", num: true, celda: function (f) { return fmt(f.usuarios); } },
      { t: "Última vez", celda: function (f) { return f.ultima_txt; } },
      { t: "Primera vez", celda: function (f) { return f.primera_txt; } }
    ], r.errores, null, est.periodo === "24h" ? "Sin errores en las últimas 24 horas con estos filtros." : "Sin errores en el periodo con estos filtros.");

    //Cada fila abre el detalle (clic o Enter)
    var filas = envoltura.querySelectorAll("tbody tr");
    r.errores.forEach(function (f, i) {
      var tr = filas[i];
      if (!tr) return;
      tr.className = "pe_fila";
      tr.tabIndex = 0;
      tr.title = "Ver cada vez y la ruta del usuario";
      tr.addEventListener("click", function () { abrir(f.firma); });
      tr.addEventListener("keydown", function (ev) { if (ev.key === "Enter") abrir(f.firma); });
    });
    if (r.total_filas > r.errores.length) {
      caja.appendChild(crear("p", "pa_nota", "Se muestran los " + r.errores.length + " más recientes de " + fmt(r.total_filas) + ". Use los filtros para acotar."));
    }
  }

  // ===================== Detalle =====================

  function mostrarLista(si) {
    el("pe_lista").style.display = si ? "" : "none";
    el("pe_kpis").style.display = si ? "" : "none";
    el("pe_aviso").style.display = si ? "" : "none";
    el("pe_detalle").style.display = si ? "none" : "";
  }

  function abrir(firma) {
    est.firma = firma;
    mostrarLista(false);
    var d = el("pe_detalle");
    d.innerHTML = "";
    d.appendChild(crear("p", "pa_nota", "Cargando..."));
    P.peticion("errores_detalle", { firma: firma, periodo: est.periodo }).then(function (r) {
      if (est.firma !== firma) return;
      d.innerHTML = "";
      if (!r.ok) {
        if (!r.verificar) { d.appendChild(botonVolver()); d.appendChild(crear("p", "pa_error", r.message || "No se pudo cargar.")); }
        return;
      }
      P.renovar(r);
      pintarDetalle(r);
    });
    var tab = el("pa_tab_errores_vista");
    if (tab.getBoundingClientRect().top < 0) tab.scrollIntoView({ block: "start" });
  }

  function volver() {
    est.firma = null;
    el("pe_detalle").innerHTML = "";
    mostrarLista(true);
    if (!est.datos) cargar();
  }

  function botonVolver() {
    var b = crear("button", "btn btn-secondary btn-sm");
    b.type = "button";
    b.innerHTML = '<i class="fa fa-arrow-left"></i> ';
    b.appendChild(document.createTextNode("Volver a la lista"));
    b.style.marginBottom = "10px";
    b.addEventListener("click", volver);
    return b;
  }

  function cambiarEstado(firma, estado, boton) {
    boton.disabled = true;
    P.peticion("errores_estado", { firma: firma, estado: estado }).then(function (r) {
      boton.disabled = false;
      if (!r.ok) { if (!r.verificar) alert(r.message || "No se pudo cambiar."); return; }
      P.renovar(r);
      //La lista se vuelve a pedir al regresar
      est.datos = null;
      abrir(firma);
    });
  }

  function pintarDetalle(r) {
    var d = el("pe_detalle");
    var e = r.error;
    d.appendChild(botonVolver());

    var cabeza = crear("div", "pe_cabeza");
    var fila = crear("div");
    fila.appendChild(insigniaEstado(e.estado));
    fila.appendChild(document.createTextNode(" "));
    insignias(fila, e);
    cabeza.appendChild(fila);
    cabeza.appendChild(crear("div", "pe_msg", e.mensaje));
    if (donde(e)) cabeza.appendChild(crear("div", "pe_donde", donde(e)));

    var acciones = crear("div", "pe_acciones");
    function accion(texto, icono, estado, clase) {
      var b = crear("button", "btn btn-sm " + clase);
      b.type = "button";
      b.innerHTML = '<i class="fa ' + icono + '"></i> ';
      b.appendChild(document.createTextNode(texto));
      b.addEventListener("click", function () { cambiarEstado(e.firma, estado, b); });
      acciones.appendChild(b);
    }
    if (e.estado === "nuevo" || e.estado === "reaparecio") {
      accion("Marcar como resuelto", "fa-check", "resuelto", "btn-dark");
      accion("Ignorar", "fa-eye-slash", "ignorado", "btn-outline-secondary");
      acciones.appendChild(crear("span", "pa_nota", "Resuelto: si vuelve a pasar, regresa a pendientes como «Reapareció». Ignorado: ya no aparece en pendientes."));
    } else {
      accion("Regresar a pendientes", "fa-undo", "nuevo", "btn-outline-secondary");
    }
    cabeza.appendChild(acciones);
    d.appendChild(cabeza);

    if (r.resumidas) {
      d.appendChild(crear("p", "pa_nota", "Además pasó " + fmt(r.resumidas) + (r.resumidas == 1 ? " vez" : " veces") +
        " sin detalle: de un mismo error solo se guarda el detalle de las primeras veces de cada hora."));
    }
    if (!r.veces.length) return;
    d.appendChild(crear("h4", "pm_h", r.veces.length == 1 ? "La última vez" : "Las últimas " + r.veces.length + " veces"));
    r.veces.forEach(function (v, i) { d.appendChild(vez(v, i === 0, e)); });
  }

  function dato(dl, etiqueta, valor) {
    if (valor === undefined || valor === null || valor === "") return;
    dl.appendChild(crear("dt", "", etiqueta));
    dl.appendChild(crear("dd", "", String(valor)));
  }

  function vez(v, abierta, e) {
    var caja = crear("details", "pe_vez");
    caja.open = abierta;
    var p = v.peticion || {};
    var modulo = (p.f || "") + (p.o ? "?op=" + p.o : "");
    var resumen = crear("summary");
    resumen.appendChild(crear("b", "", v.fecha));
    resumen.appendChild(document.createTextNode(" · " + (v.usuario || "sin usuario") + (modulo ? " · " + modulo : "") +
      (v.veces > 1 ? " · " + v.veces + " veces en la misma petición" : "")));
    caja.appendChild(resumen);
    var cuerpo = crear("div", "pe_vez_cuerpo");
    caja.appendChild(cuerpo);

    cuerpo.appendChild(crear("div", "pe_sub", "Petición"));
    var dl = crear("dl", "pe_datos");
    dato(dl, "Módulo", modulo);
    dato(dl, "Método", p.m);
    dato(dl, "Respuesta", p.s ? "código " + p.s : "");
    dato(dl, "Duración", p.d !== undefined ? fmt(p.d) + " ms" : "");
    if (p.q) dato(dl, "Parámetros", Object.keys(p.q).map(function (k) { return k + "=" + p.q[k]; }).join("  ·  "));
    if (p.p && p.p.length) dato(dl, "Campos enviados", p.p.join(", "));
    dato(dl, "Navegador", v.navegador);
    dato(dl, "Contexto", v.contexto);
    cuerpo.appendChild(dl);
    var limpiar = crear("div");
    limpiar.style.clear = "both";
    cuerpo.appendChild(limpiar);

    if (v.detalle) {
      cuerpo.appendChild(crear("div", "pe_sub", "Lo que llegó al navegador"));
      cuerpo.appendChild(crear("pre", "pe_pre", v.detalle));
    }
    if (v.traza && v.traza.length) {
      cuerpo.appendChild(crear("div", "pe_sub", "Traza (de dónde se llamó)"));
      cuerpo.appendChild(crear("pre", "pe_pre", v.traza.join("\n")));
    }

    cuerpo.appendChild(crear("div", "pe_sub", "Ruta del usuario hasta el error"));
    if (!v.ruta || !v.ruta.length) {
      cuerpo.appendChild(crear("p", "pa_nota", "Sin ruta: la petición no traía sesión o el registro de la ruta estaba apagado."));
    } else {
      cuerpo.appendChild(crear("p", "pa_nota", "Peticiones de su sesión (servidor) y lo que hizo en la pantalla (navegador), en orden. En rojo lo que falló; en amarillo, esta vez."));
      cuerpo.appendChild(ruta(v, e));
    }

    if (v.relacionados && v.relacionados.length) {
      cuerpo.appendChild(crear("div", "pe_sub", "Otros errores de la misma sesión, 3 minutos antes o después"));
      var ul = crear("ul", "pa_nota");
      ul.style.paddingLeft = "18px";
      v.relacionados.forEach(function (x) {
        var li = crear("li");
        var a = crear("a", "", x.hora + " · " + (TIPOS[x.tipo] || x.tipo) + " · " + x.mensaje);
        a.href = "#";
        a.addEventListener("click", function (ev) { ev.preventDefault(); abrir(x.firma); });
        li.appendChild(a);
        if (x.modulo) li.appendChild(document.createTextNode(" (" + x.modulo + ")"));
        ul.appendChild(li);
      });
      cuerpo.appendChild(ul);
    }
    return caja;
  }

  //e: el error. Esta vez es, para un error del servidor, la última petición de su ruta (se anota al terminar la petición
  //que falló); para uno del navegador, el último paso "Error" con su mensaje.
  function ruta(v, e) {
    var t = crear("table", "pe_ruta");
    var cuerpo = crear("tbody");
    var actual = -1;
    v.ruta.forEach(function (paso, i) {
      if (e.origen === "servidor" ? paso.origen === "servidor" : (paso.tipo === "error" && e.mensaje.indexOf(paso.texto) === 0)) actual = i;
    });
    v.ruta.forEach(function (paso, i) {
      var tr = crear("tr");
      var falla = paso.errores > 0 || paso.estado >= 500 || paso.tipo === "error" || / → (0|5\d\d)\b/.test(paso.texto || "");
      if (i === actual) tr.className = "actual";
      else if (falla) tr.className = "falla";
      tr.appendChild(crear("td", "hora", paso.hora));
      var o = crear("td", "orig");
      var ic = crear("i", "fa " + (paso.origen === "servidor" ? "fa-server" : "fa-desktop"));
      ic.title = paso.origen === "servidor" ? "Servidor" : "Navegador";
      o.appendChild(ic);
      o.appendChild(document.createTextNode(" " + (PASOS[paso.tipo] || paso.tipo)));
      tr.appendChild(o);
      var txt = crear("td", "txt");
      txt.appendChild(document.createTextNode(paso.texto));
      var extra = [];
      if (paso.origen === "servidor") {
        if (paso.estado) extra.push("código " + paso.estado);
        if (paso.ms) extra.push(fmt(paso.ms) + " ms");
        if (paso.errores) extra.push(paso.errores + (paso.errores == 1 ? " error" : " errores"));
        if (paso.repite) extra.push("se repitió " + paso.repite + " veces seguidas, la última a las " + paso.hasta);
        if (paso.extra) extra.push(paso.extra);
      }
      if (extra.length) {
        txt.appendChild(crear("br"));
        txt.appendChild(crear("span", "extra", extra.join(" · ")));
      }
      tr.appendChild(txt);
      cuerpo.appendChild(tr);
    });
    t.appendChild(cuerpo);
    var envoltura = crear("div");
    envoltura.style.maxHeight = "420px";
    envoltura.style.overflowY = "auto";
    envoltura.appendChild(t);
    return envoltura;
  }

  // ===================== Controles =====================

  Array.prototype.forEach.call(el("pe_periodos").querySelectorAll("button"), function (b) {
    b.addEventListener("click", function () {
      Array.prototype.forEach.call(el("pe_periodos").querySelectorAll("button"), function (x) { x.classList.toggle("active", x === b); });
      est.periodo = b.getAttribute("data-periodo");
      if (est.firma) abrir(est.firma); else cargar();
      est.datos = est.firma ? null : est.datos;
    });
  });
  ["pe_estado", "pe_origen", "pe_sin_avisos"].forEach(function (id) {
    el(id).addEventListener("change", function () { if (est.firma) volver(); else cargar(); });
  });
  //(No "pe_texto": ese id es del aviso de la nueva captura, scripts/pedido_eleccion.js, que también carga esta página)
  el("pe_busqueda").addEventListener("input", function () {
    clearTimeout(est.buscar);
    est.buscar = setTimeout(function () { if (est.firma) volver(); else cargar(); }, 450);
  });
  el("pe_actualizar").addEventListener("click", function () { if (est.firma) abrir(est.firma); else cargar(); });

  function alMostrar() {
    if (!est.datos && !est.firma) cargar();
  }
  if (window.jQuery) {
    window.jQuery(el("pa_ver_errores")).on("shown.bs.tab", alMostrar);
  } else {
    el("pa_ver_errores").addEventListener("click", function () { setTimeout(alMostrar, 250); });
  }

  //limpiar: al cerrar el panel o caducar la verificación se borra lo cargado. alEntrar: al volver a verificarse, si la
  //pestaña sigue a la vista (no vuelve a dispararse "shown.bs.tab"), carga de nuevo.
  window.panelErrores = {
    alEntrar: function () {
      if (el("pa_tab_errores_vista").classList.contains("active")) alMostrar();
    },
    limpiar: function () {
      est.datos = null;
      est.firma = null;
      ["pe_aviso", "pe_kpis", "pe_lista", "pe_detalle"].forEach(function (id) { el(id).innerHTML = ""; });
      ["pe_hora", "pe_carpeta"].forEach(function (id) { el(id).textContent = ""; });
      mostrarLista(true);
    }
  };
})();
