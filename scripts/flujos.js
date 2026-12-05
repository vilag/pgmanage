//Pantalla del módulo "Flujos del sistema" (flujos.php)
var flujos_cache = [];
var acciones_comunes = [];
var flujo_actual = null;
var mapa_cache = [];
var procesando = false;
var consolidado_al_abrir = false;
var estado_actual = null;
var consolidaciones_cache = [];
var ORDEN_OPS = ["INSERT", "UPDATE", "DELETE", "REPLACE", "SELECT"];

//Escapa para HTML, también comillas: los textos de los flujos vienen del navegador de cada usuario y se usan en atributos
function texto(t)
{
	return $("<div>").text(t === null || t === undefined ? "" : t).html().replace(/"/g, "&quot;").replace(/'/g, "&#39;");
}

function post(op, datos, listo)
{
	$.ajax({ url: "ajax/flujos.php?op=" + op, type: "POST", data: datos || {}, dataType: "json" })
		.done(listo)
		.fail(function (x) {
			listo(x.responseJSON ? x.responseJSON : { ok: false, message: "No hubo respuesta del servidor (HTTP " + x.status + ")." });
		});
}

function get(op, datos, listo)
{
	$.ajax({ url: "ajax/flujos.php?op=" + op, type: "GET", data: datos || {}, dataType: "json" })
		.done(listo)
		.fail(function (x) {
			listo(x.responseJSON ? x.responseJSON : { ok: false, message: "No hubo respuesta del servidor (HTTP " + x.status + ")." });
		});
}

//Los mapas vacíos llegan de PHP como [] y los llenos como {}
function llaves(obj)
{
	return obj && typeof obj == "object" && !$.isArray(obj) ? Object.keys(obj) : [];
}

function fecha(ts)
{
	if (!ts) {
		return "";
	}
	var d = new Date(ts * 1000);
	var dos = function (n) { return (n < 10 ? "0" : "") + n; };
	return d.getFullYear() + "-" + dos(d.getMonth() + 1) + "-" + dos(d.getDate()) + " " + dos(d.getHours()) + ":" + dos(d.getMinutes());
}

function tamano(bytes)
{
	if (bytes >= 1048576) {
		return (bytes / 1048576).toFixed(1) + " MB";
	}
	return Math.round(bytes / 1024) + " KB";
}

function vacio(mensaje)
{
	return '<p class="vacio">' + texto(mensaje) + "</p>";
}

//Etiquetas de colores por tipo de operación: {SELECT: 3, INSERT: 1}
function ops_html(ops)
{
	var html = "";
	for (var i = 0; i < ORDEN_OPS.length; i++) {
		var op = ORDEN_OPS[i];
		if (ops && ops[op]) {
			html += '<span class="op op_' + op + '" title="' + ops[op] + ' consulta(s)">' + op + "</span>";
		}
	}
	return html;
}

// ---------------------------------------------------------------- estado y consolidación

function cargar_estado()
{
	get("estado", {}, function (r) {
		if (!r.ok) {
			$("#avisos_flujos").html('<div class="alert alert-danger">' + texto(r.message) + "</div>");
			return;
		}
		var e = r.estado;
		var avisos = "";
		if (!e.configurado) {
			avisos += aviso("Módulo desactivado: falta <b>config/entorno_dev.php</b> (copie config/entorno_dev.ejemplo.php). Sin ese archivo no se captura nada.");
		} else if (!e.carpeta_existe) {
			avisos += aviso("La carpeta de datos <b>" + texto(e.carpeta) + "</b> todavía no existe. Se crea al guardar los ajustes de Flujos en el <a href='panel_admin.php'>Panel de administración</a>.");
		} else if (!e.carpeta_escribible) {
			avisos += aviso("PHP no puede escribir en la carpeta de datos <b>" + texto(e.carpeta) + "</b>.");
		}
		if (e.carpeta_publica) {
			avisos += aviso("La carpeta de datos está dentro de la carpeta pública del sitio. Se protegió con .htaccess, pero es mejor moverla fuera (config/entorno_dev.php).");
		}
		if (!e.tablas) {
			avisos += aviso("Faltan las tablas del módulo: ejecute <b>sql/2026_10_30_flujos.sql</b> en esta base.");
		} else if (!e.tabla_consolidaciones) {
			avisos += aviso("Falta la tabla del historial de consolidaciones: ejecute <b>sql/2026_10_31_flujos_consolidacion.sql</b>. Mientras tanto el historial se guarda en un archivo y se pasa a la tabla cuando exista.");
		}
		$("#avisos_flujos").html(avisos);
		estado_actual = e;

		var a = e.ajustes;
		$("#estado_captura").html(a.captura && e.configurado
			? '<span class="punto" style="background-color: #2E7D32;"></span>Activa' + (a.muestreo < 100 ? " (" + a.muestreo + "% de sesiones)" : "")
			: '<span class="punto" style="background-color: #999;"></span>Pausada');
		$("#estado_pendientes").text(e.pendientes.archivos ? tamano(e.pendientes.bytes) + " en " + e.pendientes.archivos + " archivo(s)" : "Ninguno");
		$("#estado_hoy").text(tamano(e.hoy_bytes) + " de " + a.max_mb_dia + " MB");
		$("#estado_ultima").text(e.ultima_consolidacion || "Nunca");
		pintar_nocturna(e);
		$("#info_carpeta").html("Carpeta de eventos: <b>" + texto(e.carpeta || "(sin configurar)") + "</b>");

		$("#btn_procesar").prop("disabled", !e.configurado || !e.tablas);
		//Al abrir el módulo se consolida lo pendiente, una sola vez, solo si es poco (un tramo): así los flujos se ven al
		//día sin cargar el servidor; si hay más, espera a la consolidación nocturna o al botón
		if (e.configurado && e.tablas && e.pendientes.archivos && !procesando && !consolidado_al_abrir) {
			consolidado_al_abrir = true;
			if (e.pendientes.bytes <= e.auto_max_bytes) {
				procesar_pendientes("al_abrir");
			} else {
				$("#progreso_proceso").show().html('<i class="fa fa-clock-o"></i> Hay ' + tamano(e.pendientes.bytes)
					+ " de eventos pendientes: se consolidarán a las 3:00 a.m. o con el botón <b>Consolidar ahora</b>.");
			}
		}
	});
}

//Botón: si hay mucho pendiente avisa antes, porque en hora pico puede hacer más lentas algunas páginas
function consolidar_ahora()
{
	var e = estado_actual;
	if (e && e.pendientes.bytes > e.auto_max_bytes) {
		bootbox.confirm("Hay " + tamano(e.pendientes.bytes) + " de eventos pendientes. Consolidarlos ocupa al servidor alrededor de "
			+ Math.max(1, Math.ceil(e.pendientes.bytes / e.auto_max_bytes * 9 / 60)) + " minuto(s) y en hora pico algunas páginas podrían tardar un poco más."
			+ " Si no es urgente, la consolidación nocturna lo hace a las 3:00 a.m. ¿Consolidar ahora?", function (si) {
			if (si) {
				procesar_pendientes("boton");
			}
		});
		return;
	}
	procesar_pendientes("boton");
}

function nueva_corrida(prefijo)
{
	var id = prefijo;
	for (var i = 0; i < 12; i++) {
		id += Math.floor(Math.random() * 16).toString(16);
	}
	return id;
}

//Resultado de la última consolidación nocturna (cli/flujos_nocturno.php)
function pintar_nocturna(e)
{
	var n = e.nocturna;
	var color = "#999", txt;
	if (!e.configurado || !e.ajustes.nocturna) {
		txt = "Apagada";
	} else if (!n) {
		color = "#EF6C00";
		txt = "Todavía no ha corrido (¿falta el Cron Job?)";
	} else if (n.resultado == "en_curso") {
		color = "#EF6C00";
		txt = "En curso o interrumpida (inició " + n.inicio + ")";
	} else {
		color = (RESULTADOS[n.resultado] || ["", "#73879C"])[1];
		txt = n.fin + ": " + (RESULTADOS[n.resultado] || [n.resultado])[0].toLowerCase() + ", " + num(n.eventos) + " eventos, " + num(n.novedades) + " novedades"
			+ (num(n.archivos_no_borrados) ? ", " + n.archivos_no_borrados + " archivo(s) sin poder borrar" : "");
	}
	$("#estado_nocturna").html('<span class="punto" style="background-color: ' + color + ';"></span>' + texto(txt))
		.attr("title", n && n.mensaje ? n.mensaje : "");
	//Si dejó de correr (el Cron Job se borró o falla) se avisa: los eventos se acumularían en disco
	if (e.ajustes.nocturna && n && n.fecha) {
		var dias = (Date.now() - new Date(n.fecha + "T03:00:00").getTime()) / 86400000;
		if (dias > 2.5) {
			$("#avisos_flujos").append(aviso("La consolidación nocturna no corre desde el <b>" + texto(n.fecha) + "</b>. Revise el Cron Job del servidor (docs/flujos_sistema.md)."));
		}
	}
	if (n && n.resultado == "error") {
		$("#avisos_flujos").append(aviso("La última consolidación nocturna falló: " + texto(n.mensaje)));
	}
}

function aviso(html)
{
	return '<div class="alert" style="background-color: #fcf8e3; border: 1px solid #faebcc; color: #8a6d3b;"><i class="fa fa-exclamation-triangle"></i> ' + html + "</div>";
}

//Un tramo a la vez hasta que no queden eventos pendientes. Todos los tramos van con el mismo id de corrida: en el
//historial de consolidaciones son una sola fila. origen: boton o al_abrir.
function procesar_pendientes(origen)
{
	if (procesando) {
		return;
	}
	procesando = true;
	var eventos = 0, novedades = 0, no_borrados = 0;
	var corrida = nueva_corrida(origen == "al_abrir" ? "abr" : "btn");
	$("#btn_procesar").prop("disabled", true);
	$("#progreso_proceso").show().html('<i class="fa fa-spinner fa-spin"></i> Consolidando eventos...');

	var tramo = function (reintentos) {
		post("procesar", { corrida: corrida, origen: origen }, function (r) {
			if (!r.ok) {
				procesando = false;
				$("#btn_procesar").prop("disabled", false);
				$("#progreso_proceso").html('<span style="color: #C62828;"><i class="fa fa-times"></i> ' + texto(r.message)
					+ " (quedó anotado en la pestaña Consolidaciones)</span>");
				refrescar_consolidaciones();
				return;
			}
			if (r.ocupado) {
				$("#progreso_proceso").html('<i class="fa fa-spinner fa-spin"></i> Otra sesión está consolidando; esperando...');
				if (reintentos < 10) {
					setTimeout(function () { tramo(reintentos + 1); }, 3000);
				} else {
					procesando = false;
					$("#btn_procesar").prop("disabled", false);
				}
				return;
			}
			eventos += r.eventos;
			novedades += r.novedades;
			no_borrados += r.archivos_no_borrados;
			$("#estado_pendientes").text(r.pendientes.archivos ? tamano(r.pendientes.bytes) + " en " + r.pendientes.archivos + " archivo(s)" : "Ninguno");
			//Solo se sigue si el tramo se cortó por tiempo: lo que los usuarios generen mientras tanto queda para la siguiente vez
			if (!r.completo) {
				$("#progreso_proceso").html('<i class="fa fa-spinner fa-spin"></i> ' + eventos + " eventos consolidados, " + novedades + " novedades. Faltan " + tamano(r.pendientes.bytes) + "...");
				tramo(0);
				return;
			}
			procesando = false;
			$("#btn_procesar").prop("disabled", false);
			$("#progreso_proceso").html(no_borrados
				? '<span style="color: #C62828;"><i class="fa fa-times"></i> ' + eventos + " eventos consolidados, pero " + no_borrados
					+ " archivo(s) de eventos no se pudieron borrar (ver pestaña Consolidaciones).</span>"
				: '<i class="fa fa-check" style="color: #2E7D32;"></i> ' + eventos + " eventos consolidados, " + novedades + " novedades.");
			cargar_lista();
			cargar_estado();
			refrescar_consolidaciones();
		});
	};
	tramo(0);
}

//Los ajustes de captura se guardan en el panel de administración (panel_admin.php), que pide verificación

function descartar_pendientes()
{
	bootbox.confirm("Se borrarán los eventos capturados que todavía no se consolidan. Los flujos ya guardados no cambian. ¿Continuar?", function (si) {
		if (!si) {
			return;
		}
		post("descartar", {}, function (r) {
			bootbox.alert(!r.ok ? texto(r.message) : r.archivos + " archivo(s) descartado(s)."
				+ (r.fallidos.length ? " No se pudieron borrar: " + texto(r.fallidos.join(", ")) + "." : ""));
			cargar_estado();
			refrescar_consolidaciones();
		});
	});
}

// ---------------------------------------------------------------- lista de flujos

function cargar_lista()
{
	get("listar", {}, function (r) {
		if (!r.ok) {
			$("#lista_flujos").html(vacio(r.message));
			return;
		}
		flujos_cache = r.flujos;
		acciones_comunes = r.comunes || [];
		pintar_lista();
	});
}

function nombre_flujo(f)
{
	return f.nombre ? f.nombre : f.vista;
}

function pintar_lista()
{
	var buscar = $("#buscar_flujo").val().toLowerCase();
	var html = "";
	for (var i = 0; i < flujos_cache.length; i++) {
		var f = flujos_cache[i];
		var r = f.resumen || {};
		var indice = (f.vista + " " + (f.nombre || "") + " " + (r.acciones || []).join(" ") + " " + llaves(r.tablas).join(" ")).toLowerCase();
		if (buscar && indice.indexOf(buscar) < 0) {
			continue;
		}
		var errores = r.errores ? ' <span class="badge bg-red" title="Errores registrados">' + r.errores + "</span>" : "";
		var tipo = r.tipo == "vista" ? '<i class="fa fa-desktop" title="Vista del sistema"></i>' : '<i class="fa fa-exchange" title="Página sin el menú del sistema (p. ej. login) o peticiones sin vista conocida"></i>';
		html += '<a class="flujo' + (flujo_actual && flujo_actual.clave == f.clave ? " activo" : "") + '" data-clave="' + texto(f.clave) + '">'
			+ "<b>" + tipo + " " + texto(nombre_flujo(f)) + errores + "</b>"
			+ (f.nombre ? "<small>" + texto(f.vista) + "</small><br>" : "")
			+ "<small>" + (r.tipo == "vista" ? (r.visitas || 0) + " visitas · " : (r.peticiones || 0) + " peticiones · ")
			+ (r.acciones || []).length + " acciones · " + llaves(r.tablas).length + " tablas · v" + f.version + "</small>"
			+ '<br><small>Último uso: ' + texto(f.fecha_ultimo_uso || "-") + "</small></a>";
	}
	if (!flujos_cache.length) {
		html = vacio("Todavía no hay flujos. Active la captura en Ajustes de developer, use el sistema y consolide los eventos.");
	} else if (!html) {
		html = vacio("Ningún flujo coincide con la búsqueda.");
	}
	$("#lista_flujos").html(html);
}

$(document).on("click", "#lista_flujos .flujo", function () {
	abrir_flujo($(this).data("clave"));
});

// ---------------------------------------------------------------- detalle de un flujo

function abrir_flujo(clave)
{
	$("#detalle_flujo").html('<p class="vacio" style="padding-top: 20px;"><i class="fa fa-spinner fa-spin"></i> Cargando flujo...</p>');
	get("detalle", { clave: clave }, function (r) {
		if (!r.ok) {
			$("#detalle_flujo").html(vacio(r.message));
			return;
		}
		flujo_actual = r.flujo;
		pintar_lista();
		pintar_detalle(r.flujo);
	});
}

function seccion(titulo, nota, cuerpo)
{
	return '<div class="seccion_flujo"><h4>' + titulo + (nota ? " <small>" + nota + "</small>" : "") + "</h4>" + cuerpo + "</div>";
}

function tarjeta(valor, etiqueta)
{
	return '<div class="tarjeta_dato"><b>' + valor + "</b><small>" + etiqueta + "</small></div>";
}

function paso_html(paso)
{
	var i = paso.indexOf(": ");
	var tipo = paso.substring(0, i);
	var valor = paso.substring(i + 2);
	var icono = { clic: "fa-hand-pointer-o", ventana: "fa-window-maximize", ajax: "fa-exchange" }[tipo] || "fa-circle";
	return '<span class="paso paso_' + texto(tipo) + '" title="' + texto(paso) + '"><i class="fa ' + icono + '"></i> ' + texto(valor) + "</span>";
}

function codigo_html(codigo)
{
	if (!codigo) {
		return '<span class="vacio">Pendiente de analizar</span>';
	}
	var partes = [];
	var js = [];
	for (var i = 0; i < codigo.js.length && i < 4; i++) {
		js.push('<span class="codigo_ref">' + texto(codigo.js[i].archivo + ":" + codigo.js[i].linea) + (codigo.js[i].funcion ? " " + texto(codigo.js[i].funcion) + "()" : "") + "</span>");
	}
	if (codigo.js.length > 4) {
		js.push('<span class="vacio">y ' + (codigo.js.length - 4) + " más</span>");
	}
	if (js.length) {
		partes.push(js.join("<br>"));
	}
	var php = [];
	for (var j = 0; j < codigo.php.length; j++) {
		var p = codigo.php[j];
		php.push('<span class="codigo_ref">' + texto(p.archivo + (p.linea ? ":" + p.linea : "")) + (p.funcion ? " " + texto(p.funcion) : "") + "</span>");
	}
	if (php.length) {
		partes.push(php.join("<br>"));
	}
	return partes.length ? partes.join('<br><i class="fa fa-long-arrow-down flecha_paso"></i><br>') : '<span class="vacio">No se encontró en el código</span>';
}

function disparadores_html(mapa)
{
	var lista = llaves(mapa).sort(function (a, b) { return mapa[b] - mapa[a]; });
	var html = [];
	for (var i = 0; i < lista.length && i < 3; i++) {
		html.push(texto(lista[i]) + ' <small class="vacio">(' + mapa[lista[i]] + ")</small>");
	}
	return html.length ? html.join("<br>") : '<span class="vacio">-</span>';
}

function tabla_acciones(f, llaves_acciones)
{
	if (!llaves_acciones.length) {
		return vacio("Sin acciones.");
	}
	var html = '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead><tr><th>Acción</th><th>Disparada por</th><th>Código (JS &rarr; AJAX &rarr; modelo)</th><th>Tablas</th><th>Usos</th><th>ms prom / máx</th><th>Errores</th></tr></thead><tbody>';
	for (var i = 0; i < llaves_acciones.length; i++) {
		var a = f.acciones[llaves_acciones[i]];
		var tablas = llaves(a.tablas).map(function (t) { return '<span class="codigo_ref">' + texto(t) + "</span> " + ops_html(a.tablas[t]); }).join("<br>");
		var prom = a.usos ? Math.round(a.ms_total / a.usos) : 0;
		var error = a.ultimo_error ? '<br><small style="color: #C62828;" title="' + texto(fecha(a.ultimo_error.t)) + '">' + texto(a.ultimo_error.texto) + "</small>" : "";
		html += "<tr><td><b class=\"codigo_ref\">" + texto(llaves_acciones[i]) + '</b><br><small class="vacio">desde ' + texto(fecha(a.primera_vez)) + "</small></td>"
			+ "<td>" + disparadores_html(a.disparadores) + "</td>"
			+ "<td>" + codigo_html(a.codigo) + "</td>"
			+ "<td>" + (tablas || '<span class="vacio">-</span>') + "</td>"
			+ "<td>" + a.usos + "</td>"
			+ "<td" + (prom > 2000 ? ' style="color: #EF6C00;"' : "") + ">" + prom + " / " + a.ms_max + "</td>"
			+ "<td" + (a.errores || a.errores_http ? ' style="color: #C62828;"' : "") + ">" + (a.errores + a.errores_http) + error + "</td></tr>";
	}
	return html + "</tbody></table></div>";
}

function pintar_detalle(flujo)
{
	var f = flujo.datos;
	var est = f.estadistica;
	var html = "";

	html += '<div class="row"><div class="col-md-8">'
		+ '<input type="text" class="form-control" id="nombre_flujo" placeholder="Nombre del proceso (ej. Alta de pedido)" value="' + texto(flujo.nombre || "") + '" style="font-size: 16px; font-weight: bold;">'
		+ '<small class="vacio">' + texto(flujo.clave) + " · versión " + (flujo.version || 1) + " · actualizado " + texto(flujo.fecha_actualizacion || "-") + "</small></div>"
		+ '<div class="col-md-4" style="text-align: right;">'
		+ '<button type="button" class="btn btn-dark btn-sm" onclick="guardar_info();"><i class="fa fa-save"></i> Guardar</button>'
		+ '<div class="btn-group"><button type="button" class="btn btn-secondary btn-sm dropdown-toggle" data-toggle="dropdown">Más</button>'
		+ '<div class="dropdown-menu dropdown-menu-right">'
		+ '<a class="dropdown-item" href="#" onclick="ver_json(); return false;"><i class="fa fa-code"></i> Ver JSON del flujo</a>'
		+ '<a class="dropdown-item" href="#" onclick="reanalizar(); return false;"><i class="fa fa-search"></i> Volver a analizar el código</a>'
		+ '<a class="dropdown-item" href="#" onclick="olvidar(); return false;" style="color: #C62828;"><i class="fa fa-eraser"></i> Olvidar este flujo</a>'
		+ "</div></div></div></div>";
	html += '<textarea class="form-control" id="notas_flujo" rows="2" placeholder="Notas del developer: qué hace este proceso, reglas, pendientes..." style="margin-top: 8px;">' + texto(flujo.notas || "") + "</textarea>";

	var prom_vista = est.visitas ? Math.round(est.ms_vista / est.visitas) + " ms" : "-";
	html += '<div style="margin-top: 12px;">' + tarjeta(est.visitas, "visitas") + tarjeta(est.peticiones, "peticiones") + tarjeta(llaves(f.usuarios).length, "usuarios")
		+ tarjeta(prom_vista, "carga de la vista") + tarjeta('<span style="color: ' + (est.errores ? "#C62828" : "#2A3F54") + ';">' + est.errores + "</span>", "errores") + "</div>";
	if (f.ultimo_error) {
		html += '<div class="alert" style="background-color: #FFEBEE; border: 1px solid #FFCDD2; color: #C62828; font-size: 12px;">Último error (' + texto(fecha(f.ultimo_error.t)) + ", " + texto(f.ultimo_error.donde) + "): " + texto(f.ultimo_error.texto) + "</div>";
	}

	//Quién lo usa
	var cats = llaves(f.categorias).sort(function (a, b) { return f.categorias[b] - f.categorias[a]; })
		.map(function (c) { return '<span class="badge" style="background-color: #2A3F54; color: #fff;">' + texto(c) + " " + f.categorias[c] + "</span>"; }).join(" ");
	var usuarios = llaves(f.usuarios).sort(function (a, b) { return f.usuarios[b].usos - f.usuarios[a].usos; })
		.map(function (u) { return texto(flujo.usuarios[u] || u) + ' <small class="vacio">(' + f.usuarios[u].usos + ")</small>"; }).join(" · ");
	html += seccion('<i class="fa fa-users"></i> Quién lo usa', "", (cats || vacio("Sin datos.")) + '<p style="margin-top: 6px; font-size: 12px;">' + usuarios + "</p>");

	//Recorridos
	var secuencias = (f.secuencias || []).slice().sort(function (a, b) { return b.veces - a.veces; });
	var rec = "";
	for (var s = 0; s < secuencias.length && s < 6; s++) {
		rec += '<div style="margin-bottom: 8px;"><small class="vacio">' + secuencias[s].veces + " vez/veces · última " + texto(fecha(secuencias[s].ultima_vez)) + "</small><br>"
			+ secuencias[s].pasos.map(paso_html).join('<i class="fa fa-angle-right flecha_paso"></i>') + "</div>";
	}
	html += seccion('<i class="fa fa-road"></i> Recorridos típicos', "orden en que el usuario usa la vista", rec || vacio("Aún no hay recorridos (se arman con los botones, ventanas y peticiones de cada visita)."));

	//Acciones: primero las propias de esta vista, aparte las comunes a casi todas (menú, notificaciones)
	var propias = [], comunes = [];
	llaves(f.acciones).sort(function (a, b) { return f.acciones[b].usos - f.acciones[a].usos; }).forEach(function (k) {
		(acciones_comunes.indexOf(k) >= 0 ? comunes : propias).push(k);
	});
	html += seccion('<i class="fa fa-exchange"></i> Acciones (peticiones al servidor)', propias.length + " propias", tabla_acciones(f, propias));
	if (comunes.length) {
		html += '<p><a href="#" onclick="$(\'#acciones_comunes\').toggle(); return false;" class="vacio">Ver ' + comunes.length + " acciones comunes a casi todas las vistas (menú, notificaciones)</a></p>"
			+ '<div id="acciones_comunes" class="accion_comun" style="display: none;">' + tabla_acciones(f, comunes) + "</div>";
	}

	//Ventanas y capturas
	var capturas = {};
	for (var c = 0; c < flujo.capturas.length; c++) {
		capturas[flujo.capturas[c].elemento] = flujo.capturas[c];
	}
	var ventanas = '<table class="table table-sm tabla_flujo"><thead><tr><th>Elemento</th><th>Título</th><th>Veces</th><th>Captura</th></tr></thead><tbody>';
	ventanas += "<tr><td><b>Vista</b></td><td>" + texto(f.vista) + "</td><td>" + est.visitas + "</td><td>" + boton_captura(capturas.vista) + "</td></tr>";
	llaves(f.modales).sort(function (a, b) { return f.modales[b].usos - f.modales[a].usos; }).forEach(function (m) {
		ventanas += '<tr><td class="codigo_ref">' + texto(m) + "</td><td>" + texto(f.modales[m].titulo) + "</td><td>" + f.modales[m].usos + "</td><td>" + boton_captura(capturas[m]) + "</td></tr>";
	});
	html += seccion('<i class="fa fa-window-maximize"></i> Vista y ventanas', "capturas en base64, una por elemento", ventanas + "</tbody></table>");

	//Navegación
	var lista_nav = function (mapa) {
		return llaves(mapa).sort(function (a, b) { return mapa[b] - mapa[a]; })
			.map(function (p) { return '<a href="#" class="ir_flujo codigo_ref" data-clave="vista:' + texto(p) + '">' + texto(p) + "</a> <small class=\"vacio\">(" + mapa[p] + ")</small>"; }).join("<br>") || '<span class="vacio">-</span>';
	};
	html += seccion('<i class="fa fa-random"></i> Navegación', "", '<div class="row"><div class="col-md-6"><b>Llega desde</b><br>' + lista_nav(f.entradas)
		+ '</div><div class="col-md-6"><b>Va hacia</b><br>' + lista_nav(f.salidas) + "</div></div>");

	//Tablas
	var tablas = llaves(f.tablas).sort();
	html += seccion('<i class="fa fa-database"></i> Tablas que toca', tablas.length + " tablas",
		tablas.length ? tablas.map(function (t) { return '<span style="display: inline-block; margin: 0 14px 6px 0;"><span class="codigo_ref">' + texto(t) + "</span> " + ops_html(f.tablas[t]) + "</span>"; }).join("") : vacio("Sin tablas."));

	//Código de la vista
	var codigo = (f.codigo.vista || []).concat(f.codigo.scripts || []);
	html += seccion('<i class="fa fa-file-code-o"></i> Código de la vista', "archivos PHP ejecutados al abrirla y scripts que carga",
		codigo.length ? codigo.map(function (a) { return '<span class="codigo_ref">' + texto(a) + "</span>"; }).join("<br>") : vacio("Sin datos."));

	//Historial
	html += seccion('<i class="fa fa-history"></i> Historial de cambios', "lo nuevo detectado en este flujo",
		(f.cambios || []).length ? "<ul style=\"padding-left: 18px; font-size: 12px;\">" + f.cambios.map(function (c) { return "<li><small class=\"vacio\">" + texto(fecha(c.t)) + "</small> " + texto(c.texto) + "</li>"; }).join("") + "</ul>" : vacio("Sin cambios."));

	$("#detalle_flujo").html(html);
}

function boton_captura(c)
{
	if (!c) {
		return '<span class="vacio">-</span>';
	}
	return '<a href="#" class="ver_captura" data-id="' + c.idcaptura + '"><i class="fa fa-picture-o"></i> Ver</a> <small class="vacio">' + texto(c.fecha) + " · " + tamano(c.bytes) + "</small>"
		+ ' <a href="#" class="borrar_captura" data-id="' + c.idcaptura + '" title="Borrar captura" style="color: #C62828;"><i class="fa fa-times"></i></a>';
}

$(document).on("click", ".ir_flujo", function (e) {
	e.preventDefault();
	abrir_flujo($(this).data("clave"));
});

$(document).on("click", ".ver_captura", function (e) {
	e.preventDefault();
	get("captura", { id: $(this).data("id") }, function (r) {
		if (!r.ok) {
			bootbox.alert("No se encontró la captura.");
			return;
		}
		var c = r.captura;
		$("#titulo_flujo_extra").text(c.clave_flujo.substring(6) + " · " + c.elemento + (c.titulo ? " · " + c.titulo : ""));
		//La imagen se valida en el servidor (data:image/jpeg|png;base64); se asigna como atributo, no como HTML
		var img = $('<img style="max-width: 100%; border: 1px solid #e5e5e5;">').attr("src", c.imagen);
		$("#cuerpo_flujo_extra").empty().append($("<p class=\"vacio\">").text(c.ancho + " x " + c.alto + " px · " + c.fecha)).append(img);
		$("#modal_flujo_extra").modal("show");
	});
});

$(document).on("click", ".borrar_captura", function (e) {
	e.preventDefault();
	var id = $(this).data("id");
	bootbox.confirm("¿Borrar esta captura?", function (si) {
		if (si) {
			post("borrar_captura", { id: id }, function () { abrir_flujo(flujo_actual.clave); });
		}
	});
});

function guardar_info()
{
	post("guardar_info", { clave: flujo_actual.clave, nombre: $("#nombre_flujo").val(), notas: $("#notas_flujo").val() }, function (r) {
		if (!r.ok) {
			bootbox.alert("No se pudo guardar. Si el flujo aún no tiene eventos consolidados, consolide primero.");
			return;
		}
		cargar_lista();
		abrir_flujo(flujo_actual.clave);
	});
}

function reanalizar()
{
	post("reanalizar", { clave: flujo_actual.clave }, function (r) {
		if (!r.ok) {
			bootbox.alert(texto(r.message || "No se pudo analizar."));
			return;
		}
		abrir_flujo(flujo_actual.clave);
	});
}

function olvidar()
{
	bootbox.confirm("Se borrará todo lo aprendido de <b>" + texto(flujo_actual.clave) + "</b> (incluidas sus capturas). Si se sigue usando, se volverá a aprender desde cero. ¿Continuar?", function (si) {
		if (!si) {
			return;
		}
		post("olvidar", { clave: flujo_actual.clave }, function () {
			flujo_actual = null;
			$("#detalle_flujo").html(vacio("Flujo olvidado."));
			cargar_lista();
		});
	});
}

function ver_json()
{
	$("#titulo_flujo_extra").text("JSON de " + flujo_actual.clave);
	$("#cuerpo_flujo_extra").html('<pre style="font-size: 11px; white-space: pre-wrap;">' + texto(JSON.stringify(flujo_actual.datos, null, 2)) + "</pre>");
	$("#modal_flujo_extra").modal("show");
}

// ---------------------------------------------------------------- mapa de datos y novedades

function cargar_mapa()
{
	$("#tbl_mapa").html('<tr><td class="vacio"><i class="fa fa-spinner fa-spin"></i> Cargando...</td></tr>');
	get("mapa", {}, function (r) {
		mapa_cache = r.ok ? r.tablas : [];
		pintar_mapa();
	});
}

function pintar_mapa()
{
	var buscar = $("#buscar_tabla").val().toLowerCase();
	var enlace = function (x) {
		return '<a href="#" class="ir_flujo_tab" data-clave="' + texto(x.clave) + '">' + texto(x.nombre) + "</a> " + ops_html(x.ops.reduce(function (o, op) { o[op] = 1; return o; }, {}));
	};
	var html = "<thead><tr><th>Tabla</th><th>La modifican</th><th>La leen</th></tr></thead><tbody>";
	var filas = 0;
	for (var i = 0; i < mapa_cache.length; i++) {
		var t = mapa_cache[i];
		if (buscar && t.tabla.toLowerCase().indexOf(buscar) < 0) {
			continue;
		}
		filas++;
		html += '<tr><td class="codigo_ref"><b>' + texto(t.tabla) + "</b></td><td>" + (t.escribe.map(enlace).join("<br>") || '<span class="vacio">-</span>')
			+ "</td><td>" + (t.lee.map(enlace).join("<br>") || '<span class="vacio">-</span>') + "</td></tr>";
	}
	if (!filas) {
		html += '<tr><td colspan="3" class="vacio">Sin tablas registradas todavía.</td></tr>';
	}
	$("#tbl_mapa").html(html + "</tbody>");
}

$(document).on("click", ".ir_flujo_tab", function (e) {
	e.preventDefault();
	$('a[href="#tab_flujos"]').tab("show");
	abrir_flujo($(this).data("clave"));
});

function cargar_novedades()
{
	$("#tbl_novedades").html('<tr><td class="vacio"><i class="fa fa-spinner fa-spin"></i> Cargando...</td></tr>');
	get("novedades", {}, function (r) {
		var html = "<thead><tr><th>Fecha</th><th>Flujo</th><th>Novedad</th></tr></thead><tbody>";
		var lista = r.ok ? r.novedades : [];
		for (var i = 0; i < lista.length; i++) {
			html += '<tr><td style="white-space: nowrap;">' + texto(fecha(lista[i].t)) + '</td><td><a href="#" class="ir_flujo_tab" data-clave="' + texto(lista[i].clave) + '">'
				+ texto(lista[i].nombre) + "</a></td><td>" + texto(lista[i].texto) + "</td></tr>";
		}
		if (!lista.length) {
			html += '<tr><td colspan="3" class="vacio">Sin novedades todavía.</td></tr>';
		}
		$("#tbl_novedades").html(html + "</tbody>");
	});
}

// ---------------------------------------------------------------- historial de consolidaciones

var ORIGENES = { nocturna: "Nocturna (3:00 a.m.)", boton: "Botón Consolidar ahora", al_abrir: "Al abrir el módulo", descartar: "Descartar eventos" };
var RESULTADOS = {
	ok: ["Correcta", "#2E7D32"],
	parcial: ["Incompleta", "#EF6C00"],
	error: ["Falló", "#C62828"],
	en_curso: ["En curso", "#73879C"]
};

//Números del historial (los registros que quedaron en archivo pueden no traerlos todos)
function num(n)
{
	return +n || 0;
}

function cargar_consolidaciones()
{
	$("#tbl_consolidaciones").html('<tr><td class="vacio"><i class="fa fa-spinner fa-spin"></i> Cargando...</td></tr>');
	get("consolidaciones", {}, function (r) {
		if (!r.ok) {
			$("#tbl_consolidaciones").html('<tr><td class="vacio">' + texto(r.message) + "</td></tr>");
			return;
		}
		consolidaciones_cache = r.consolidaciones;
		pintar_consolidaciones();
	});
}

//Después de consolidar o descartar, si la pestaña está abierta
function refrescar_consolidaciones()
{
	if ($("#tab_consolidaciones").hasClass("active")) {
		cargar_consolidaciones();
	}
}

function pintar_consolidaciones()
{
	var lista = consolidaciones_cache;
	var filtro = $("#filtro_consolidaciones").val();
	var ultima_ok = null, ultima_falla = null;
	for (var i = 0; i < lista.length; i++) {
		if (!ultima_ok && lista[i].resultado == "ok") {
			ultima_ok = lista[i];
		}
		if (!ultima_falla && lista[i].resultado == "error") {
			ultima_falla = lista[i];
		}
	}
	$("#resumen_consolidaciones").html(lista.length
		? '<span class="tarjeta_dato"><small>Última correcta</small><b style="font-size: 14px;">' + texto(ultima_ok ? ultima_ok.inicio : "Ninguna") + "</b></span>"
			+ '<span class="tarjeta_dato"><small>Última que falló</small><b style="font-size: 14px; color: ' + (ultima_falla ? "#C62828" : "#2A3F54") + ';">'
			+ texto(ultima_falla ? ultima_falla.inicio : "Ninguna") + "</b></span>"
		: "");

	var html = "<thead><tr><th>Inicio</th><th>Origen</th><th>Duración</th><th>Eventos</th><th>Flujos</th><th>Novedades</th>"
		+ '<th title="Archivos de eventos que se consolidaron y después se borraron">Archivos consolidados y borrados</th>'
		+ '<th title="Archivos de eventos borrados sin consolidar: los de más días de los ajustes (nocturna) o con Descartar eventos">Archivos viejos o descartados borrados</th>'
		+ '<th title="Archivos de eventos que no se pudieron borrar">Sin poder borrar</th><th>Resultado</th><th>Detalle</th></tr></thead><tbody>';
	var n = 0;
	for (var j = 0; j < lista.length; j++) {
		var c = lista[j];
		if (filtro && c.resultado != filtro) {
			continue;
		}
		n++;
		var res = RESULTADOS[c.resultado] || [c.resultado, "#73879C"];
		var segundos = Math.max(0, Math.round((new Date(String(c.fin).replace(" ", "T")) - new Date(String(c.inicio).replace(" ", "T"))) / 1000));
		var detalle = c.mensaje || (c.resultado == "ok" ? (c.origen == "descartar" ? "Archivos borrados correctamente." : "Todo consolidado y los archivos de eventos se borraron correctamente.") : "");
		if (c.sin_base) {
			detalle = "(Todavía no está en la base: se anotó en archivo porque la base no respondió.) " + detalle;
		}
		html += "<tr>"
			+ '<td style="white-space: nowrap;">' + texto(c.inicio) + "</td>"
			+ "<td>" + texto(ORIGENES[c.origen] || c.origen) + (c.login ? '<br><small style="color: #73879C;">' + texto(c.login) + "</small>" : "") + "</td>"
			+ "<td>" + (isNaN(segundos) ? "" : segundos + " s") + "</td>"
			+ "<td>" + num(c.eventos) + "</td><td>" + num(c.flujos) + "</td><td>" + num(c.novedades) + "</td>"
			+ "<td>" + num(c.archivos_consolidados) + "</td><td>" + num(c.archivos_descartados) + "</td>"
			+ '<td style="' + (num(c.archivos_no_borrados) ? "color: #C62828; font-weight: bold;" : "") + '">' + num(c.archivos_no_borrados) + "</td>"
			+ '<td style="white-space: nowrap;"><span class="punto" style="background-color: ' + res[1] + ';"></span>' + texto(res[0]) + "</td>"
			+ '<td style="font-size: 11px;">' + texto(detalle) + "</td>"
			+ "</tr>";
	}
	if (!n) {
		html += '<tr><td colspan="11" class="vacio">' + (lista.length ? "Ninguna con ese filtro." : "Todavía no hay consolidaciones.") + "</td></tr>";
	}
	$("#tbl_consolidaciones").html(html + "</tbody>");
}

if ($("#lista_flujos").length) {
	cargar_estado();
	cargar_lista();
}
