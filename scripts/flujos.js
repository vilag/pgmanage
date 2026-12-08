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

// ---------------------------------------------------------------- procesos (pedido -> OP -> salida)

var procesos_cache = null;
//Colores de estado (con icono y texto, nunca solo el color). Listo para entrega y apartado cuentan como abiertos.
var ESTADOS_PEDIDO = {
	a_tiempo: { nombre: "Entregado a tiempo", color: "#0aac23", tinta: "#191919", icono: "fa-check" },
	retraso: { nombre: "Entregado con retraso", color: "#f18a59", tinta: "#191919", icono: "fa-clock-o" },
	entregado: { nombre: "Entregado sin clasificar", color: "#9c9c9c", tinta: "#191919", icono: "fa-check-circle-o" },
	cancelado: { nombre: "Cancelado", color: "#dc3c3d", tinta: "#ffffff", icono: "fa-times" },
	abierto: { nombre: "Abierto", color: "#d5d5d5", tinta: "#191919", icono: "fa-hourglass-half" }
};
var ORIGENES_PROCESOS = { nocturna: "consolidación nocturna", boton: "botón Recalcular" };

function cargar_procesos()
{
	get("procesos", {}, function (r) {
		if (!r.ok) {
			$("#contenido_procesos").html(vacio(r.message || "No se pudo cargar."));
			return;
		}
		procesos_cache = r;
		pintar_procesos();
	});
}

function recalcular_procesos()
{
	var boton = $("#btn_recalcular_procesos");
	boton.prop("disabled", true).html('<i class="fa fa-spinner fa-spin"></i> Calculando...');
	post("procesos_calcular", {}, function (r) {
		boton.prop("disabled", false).html('<i class="fa fa-refresh"></i> Recalcular');
		if (!r.ok) {
			bootbox.alert(texto(r.message || "No se pudo calcular."));
		}
		cargar_procesos();
	});
}

//Duración legible a partir de horas
function duracion(h)
{
	if (h === null || h === undefined) {
		return "—";
	}
	if (h < 1) {
		return Math.round(h * 60) + " min";
	}
	if (h < 48) {
		return (Math.round(h * 10) / 10) + " h";
	}
	return (Math.round(h / 24 * 10) / 10) + " días";
}

function dias(d)
{
	return d === null || d === undefined ? "—" : d + (d == 1 ? " día" : " días");
}

function pct(a, b)
{
	return b ? Math.round(a * 100 / b) + "%" : "—";
}

//Barra horizontal de una sola serie con su valor afuera del extremo; el detalle va en el tooltip
function barra(valor, maximo, etiqueta, titulo, ancho_max)
{
	var ancho = maximo > 0 && valor > 0 ? Math.max(2, Math.round(valor / maximo * (ancho_max || 220))) : 0;
	return '<div class="barra_fila" title="' + texto(titulo) + '">'
		+ (ancho ? '<span class="barra" style="width: ' + ancho + 'px;"></span>' : "")
		+ '<span class="barra_valor">' + etiqueta + "</span></div>";
}

function estado_pedido(clave)
{
	var e = ESTADOS_PEDIDO[clave] || ESTADOS_PEDIDO.abierto;
	return '<span style="white-space: nowrap;"><span class="punto" style="background-color: ' + e.color + '; border-radius: 2px;"></span>'
		+ '<i class="fa ' + e.icono + '" style="color: #73879C;"></i> ' + texto(e.nombre) + "</span>";
}

function pintar_procesos()
{
	var r = procesos_cache;
	var html = "";
	var boton = '<button type="button" class="btn btn-dark btn-sm pull-right" id="btn_recalcular_procesos" onclick="recalcular_procesos();"><i class="fa fa-refresh"></i> Recalcular</button>';
	html += '<p class="nota_procesos">' + boton
		+ "Línea base del proceso <b>pedido → OP → producción → salida → entregado</b>, armada con las fechas que el sistema ya guarda. "
		+ "Solo lee las tablas del negocio: no cambia nada. Se recalcula cada noche (3:00 a.m.) o con <b>Recalcular</b> (unos segundos).</p>"
		+ '<div class="clearfix"></div>';
	if (!r.tabla) {
		$("#contenido_procesos").html(html + '<div class="alert alert-warning">Falta crear la tabla <b>dev_proceso</b>: ejecute '
			+ "<b>sql/2026_12_07_flujos_procesos.sql</b> en la base.</div>");
		return;
	}
	var p = r.procesos && r.procesos.pedido_op_salida;
	if (!p || !p.datos || !p.datos.generado) {
		html += p && p.resultado == "error"
			? '<div class="alert alert-danger">El cálculo falló (' + texto(p.intento) + "): " + texto(p.mensaje) + "</div>"
			: vacio("Todavía no se calcula. Use Recalcular o espere a la consolidación nocturna.");
		$("#contenido_procesos").html(html);
		return;
	}
	var d = p.datos;
	html += '<p class="nota_procesos">Pedidos guardados desde el <b>' + texto(d.desde) + "</b> (" + d.meses_ventana + " meses): <b>" + d.pedidos + "</b>. "
		+ "Calculado el " + texto(p.calculado) + " por " + texto(ORIGENES_PROCESOS[p.origen] || p.origen) + (p.login ? " (" + texto(p.login) + ")" : "")
		+ " en " + texto(d.segundos) + " s. Dato más reciente: " + texto(d.dato_mas_reciente || "—") + ". Horas de Guadalajara."
		+ (d.internos_excluidos ? " No se cuentan " + d.internos_excluidos + " pedidos de reposición de existencias (cliente EXISTENCIAS PG / tipo Existencias), igual que en los indicadores de welcome.php." : "")
		+ "</p>";
	if (p.resultado == "error") {
		html += '<div class="alert alert-danger">El último intento (' + texto(p.intento) + ") falló: " + texto(p.mensaje)
			+ ". Se muestra el cálculo anterior.</div>";
	}
	if (d.dato_mas_reciente && (new Date(d.generado.replace(" ", "T")) - new Date(d.dato_mas_reciente.replace(" ", "T"))) > 7 * 86400000) {
		html += '<div class="alert alert-warning" style="font-size: 12px;">El movimiento más reciente es del ' + texto(d.dato_mas_reciente)
			+ ": la base no tiene actividad desde entonces (por ejemplo, una copia vieja en QA). Los días de los pedidos abiertos se cuentan hasta hoy.</div>";
	}
	if (!d.pedidos) {
		$("#contenido_procesos").html(html + vacio("No hay pedidos en el periodo."));
		return;
	}

	var res = d.resultados || {};
	var a_tiempo = res.a_tiempo || 0, retraso = res.retraso || 0;
	var abiertos_total = (res.abierto || 0) + (res.listo || 0) + (res.apartado || 0);
	var reprog = d.correcciones ? d.correcciones.reprogramados : 0;
	html += '<div style="margin-top: 8px;">'
		+ tarjeta(d.pedidos, "Pedidos")
		+ tarjeta(duracion(d.ciclo.mediana), "Mediana pedido → entregado")
		+ tarjeta(duracion(d.ciclo.p90), "9 de cada 10 se entregan antes de")
		+ tarjeta(pct(a_tiempo, a_tiempo + retraso), "Marcados entregados a tiempo")
		+ tarjeta(pct(res.cancelado || 0, d.pedidos), "Cancelados")
		+ tarjeta(abiertos_total, "Abiertos")
		+ "</div>";

	html += procesos_etapas(d);
	html += procesos_indicadores(d);
	html += procesos_resultados(d, abiertos_total);
	html += procesos_promesa(d);
	html += procesos_variantes(d);
	html += procesos_correcciones(d);
	html += procesos_abiertos(d);
	html += procesos_periodos(d);
	html += procesos_productos(d);
	html += procesos_cobertura(d);
	$("#contenido_procesos").html(html);
}

function procesos_etapas(d)
{
	var principal = [], detalle = [];
	var maximo = 0, lenta = null;
	for (var i = 0; i < d.etapas.length; i++) {
		var e = d.etapas[i];
		(e.grupo == "detalle" ? detalle : principal).push(e);
		if (e.mediana !== null && e.mediana > maximo) {
			maximo = e.mediana;
		}
		if (e.grupo != "detalle" && e.n >= 20 && (!lenta || e.mediana > lenta.mediana)) {
			lenta = e;
		}
	}
	var filas = function (lista) {
		var h = "";
		for (var j = 0; j < lista.length; j++) {
			var e = lista[j];
			h += "<tr><td><b>" + texto(e.nombre) + "</b>" + (lenta && e.clave == lenta.clave ? '<span class="marca_texto">la más lenta</span>' : "")
				+ '<br><small style="color: #73879C;">' + texto(e.detalle) + "</small></td>"
				+ '<td style="min-width: 300px;">' + barra(e.mediana, maximo, duracion(e.mediana),
					e.nombre + ": mediana " + duracion(e.mediana) + ", p75 " + duracion(e.p75) + ", p90 " + duracion(e.p90) + " (" + e.n + " pedidos)") + "</td>"
				+ "<td>" + duracion(e.p75) + "</td><td>" + duracion(e.p90) + "</td><td>" + e.n + "</td>"
				+ '<td title="La segunda fecha es anterior a la primera: no entra en los tiempos">' + (e.fuera_de_orden || 0) + "</td></tr>";
		}
		return h;
	};
	var encabezado = "<thead><tr><th>Etapa</th><th>Mediana</th><th>75% en menos de</th><th>90% en menos de</th><th>Pedidos</th>"
		+ '<th title="La segunda fecha es anterior a la primera">Fuera de orden</th></tr></thead>';
	return seccion("Tiempo por etapa", "la mitad de los pedidos tarda menos que la mediana; el 90% es el caso lento típico",
		'<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo">' + encabezado + "<tbody>" + filas(principal) + "</tbody></table></div>"
		+ '<p class="nota_procesos"><b>Otras formas de medir:</b> en muchos pedidos las partidas quedan terminadas <b>después</b> de la primera salida '
		+ "(el surtido se registra al salir, o hay entregas parciales); esos pedidos aparecen en <i>Fuera de orden</i> de la espera de salida. "
		+ "Lo mismo pasa con el último avance de producción, que a veces se captura tarde.</p>"
		+ '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo">' + encabezado + "<tbody>" + filas(detalle) + "</tbody></table></div>");
}

//Los dos indicadores de welcome.php, recalculados con su misma regla directo de las partidas
function procesos_indicadores(d)
{
	var ind = d.indicadores_welcome;
	if (!ind) {
		return "";
	}
	var origen_calculos = '<p class="nota_procesos">Sustituyen a welcome.php, que ya no se usa. Se calculan aquí directo de las partidas, sin depender de '
		+ "<b>calculos_base1.php</b>" + (d.calculos_base ? " (su última ejecución en esta base fue " + texto(d.calculos_base) + ")" : "") + ". "
		+ "Los comentarios de justificación que se capturaban en welcome.php se muestran tal como quedaron; ya no hay dónde capturar nuevos.</p>";
	var fuera_prod = lista_fuera("Producción fuera de tiempo, últimos " + ind.meses_lista + " meses con datos", ind.prod_fuera || [], ind.prod_fuera_total || 0,
		"<th>Pedido (ID)</th><th>Control</th><th>Mes</th><th>Fecha de entrega</th><th>Partidas terminadas</th><th>Días tarde</th><th>Justificación</th>",
		function (p) {
			return "<tr><td>" + p.id + "</td><td>" + texto(p.control) + "</td><td>" + texto(p.mes) + "</td><td>" + texto(p.prometida) + "</td>"
				+ "<td>" + (p.terminado ? texto(p.terminado) : '<span class="marca_texto marca_suave">sin terminar</span>') + "</td><td>" + p.dias + "</td>"
				+ "<td>" + (p.comentario ? texto(p.comentario) : "—") + "</td></tr>";
		});
	var fuera_ent = lista_fuera("Entregas fuera de tiempo, últimos " + ind.meses_lista + " meses con datos", ind.ent_fuera || [], ind.ent_fuera_total || 0,
		"<th>Pedido (ID)</th><th>Control</th><th>Mes</th><th>Partidas terminadas</th><th>Entregado</th><th>Días después de terminar</th><th>Justificación</th>",
		function (p) {
			return "<tr><td>" + p.id + "</td><td>" + texto(p.control) + "</td><td>" + texto(p.mes) + "</td><td>" + texto(p.terminado) + "</td>"
				+ "<td>" + (p.entregado ? texto(p.entregado) : '<span class="marca_texto marca_suave">sin entregar</span>') + "</td><td>" + p.dias + "</td>"
				+ "<td>" + (p.comentario ? texto(p.comentario) : "—") + "</td></tr>";
		});
	var t = { prod_pedidos: 0, prod_a_tiempo: 0, prod_tarde: 0, prod_sin_terminar: 0, ent_pedidos: 0, ent_a_tiempo: 0, ent_tarde: 0, ent_sin_entregar: 0, ent_justificados: 0 };
	var fila = function (m, nombre, negrita) {
		var abre = negrita ? "<b>" : "", cierra = negrita ? "</b>" : "";
		return "<tr><td>" + abre + texto(nombre) + cierra + "</td>"
			+ "<td>" + m.prod_pedidos + "</td><td>" + abre + pct(m.prod_a_tiempo, m.prod_pedidos) + cierra + "</td><td>" + m.prod_tarde + "</td><td>" + m.prod_sin_terminar + "</td>"
			+ '<td style="border-left: 2px solid #e5e5e5;">' + m.ent_pedidos + "</td><td>" + abre + pct(m.ent_a_tiempo, m.ent_pedidos) + cierra + "</td><td>" + m.ent_tarde + "</td>"
			+ "<td>" + m.ent_sin_entregar + "</td><td>" + m.ent_justificados + "</td></tr>";
	};
	var filas = "";
	for (var i = 0; i < ind.meses.length; i++) {
		var m = ind.meses[i];
		for (var k in t) {
			t[k] += m[k] || 0;
		}
		filas += fila(m, m.mes, false);
	}
	if (ind.meses.length) {
		filas += fila(t, "Total", true);
	}
	return seccion("Indicadores de producción y entrega", "los de welcome.php, con su misma regla",
		origen_calculos
		+ '<p class="nota_procesos"><b>Producción a tiempo:</b> pedidos con partidas en producción o fabricadas, por mes de su fecha de entrega; '
		+ "a tiempo si todas sus partidas quedaron terminadas a más tardar ese día. "
		+ "<b>Entrega después de terminar:</b> pedidos con partidas terminadas, por mes de la terminación; a tiempo si se marcó entregado "
		+ "a más tardar un día después del día hábil siguiente a la terminación. Como en welcome.php, los que no han terminado o no se han entregado "
		+ "cuentan como no a tiempo, y no entran los cancelados. welcome.php además suma a \"a tiempo\" los que tienen comentario de justificación; "
		+ "aquí se muestran aparte."
		+ (ind.sin_fecha_entrega ? " " + ind.sin_fecha_entrega + " pedido(s) con producción no tienen fecha de entrega y no entran en el de producción." : "") + "</p>"
		+ '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead>'
		+ '<tr><th></th><th colspan="4">Producción a tiempo</th><th colspan="5" style="border-left: 2px solid #e5e5e5;">Entrega después de terminar</th></tr>'
		+ "<tr><th>Mes</th><th>Pedidos</th><th>A tiempo</th><th>Tarde</th><th>Sin terminar</th>"
		+ '<th style="border-left: 2px solid #e5e5e5;">Pedidos</th><th>A tiempo</th><th>Tarde</th><th>Sin entregar</th><th>Con justificación</th></tr></thead><tbody>'
		+ (filas || '<tr><td colspan="10" class="vacio">Sin datos en el periodo.</td></tr>') + "</tbody></table></div>"
		+ fuera_prod + fuera_ent);
}

function procesos_resultados(d, abiertos_total)
{
	var res = d.resultados || {};
	var grupos = [["a_tiempo", res.a_tiempo || 0], ["retraso", res.retraso || 0], ["entregado", res.entregado || 0],
		["cancelado", res.cancelado || 0], ["abierto", abiertos_total]];
	var barra_seg = '<div class="segmentos" role="img" aria-label="Cómo terminan los pedidos">';
	var leyenda = "";
	for (var i = 0; i < grupos.length; i++) {
		var g = grupos[i], e = ESTADOS_PEDIDO[g[0]];
		if (!g[1]) {
			continue;
		}
		var parte = g[1] / d.pedidos;
		var porcentaje = Math.round(parte * 100) + "%";
		barra_seg += '<div class="segmento" style="flex: ' + g[1] + " 0 0; background-color: " + e.color + "; color: " + e.tinta + ';" title="'
			+ texto(e.nombre + ": " + g[1] + " pedidos (" + porcentaje + ")") + '">' + (parte >= 0.08 ? porcentaje : "") + "</div>";
		leyenda += '<span class="leyenda_estado">' + estado_pedido(g[0]) + " <b>" + g[1] + "</b></span>";
	}
	barra_seg += "</div>";

	var motivos = "";
	for (var j = 0; j < (d.motivos || []).length; j++) {
		var m = d.motivos[j];
		motivos += "<tr><td>" + texto(m.motivo) + "</td><td>" + estado_pedido(m.resultado) + "</td><td>" + m.pedidos + "</td></tr>";
	}
	return seccion("Cómo terminan los pedidos", "último estado que marcó el sistema (estatus_pedido_fab)",
		barra_seg + '<div style="margin-bottom: 10px;">' + leyenda + "</div>"
		+ '<p class="nota_procesos">Motivos que se capturan al cerrar el pedido (los entregados a tiempo sin motivo no se listan). '
		+ 'Un motivo de retraso en un pedido marcado "a tiempo" es una inconsistencia de captura.</p>'
		+ '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead><tr><th>Motivo</th><th>Estado</th><th>Pedidos</th></tr></thead><tbody>'
		+ (motivos || '<tr><td colspan="3" class="vacio">Sin motivos.</td></tr>') + "</tbody></table></div>");
}

function procesos_promesa(d)
{
	var p = d.promesa || {};
	var filas = [["antes", "Antes de la fecha"], ["mismo_dia", "El mismo día"], ["d1_3", "1 a 3 días tarde"], ["d4_7", "4 a 7 días tarde"],
		["d8_15", "8 a 15 días tarde"], ["d16", "Más de 15 días tarde"]];
	var total = 0, maximo = 0;
	for (var i = 0; i < filas.length; i++) {
		total += p[filas[i][0]] || 0;
		maximo = Math.max(maximo, p[filas[i][0]] || 0);
	}
	var html = "";
	for (var j = 0; j < filas.length; j++) {
		var n = p[filas[j][0]] || 0;
		html += "<tr><td>" + filas[j][1] + '</td><td style="min-width: 300px;">' + barra(n, maximo, n + " (" + pct(n, total) + ")", filas[j][1] + ": " + n + " pedidos") + "</td></tr>";
	}
	return seccion("Entrega contra la fecha prometida", "fecha en que se marcó entregado contra la última fecha de entrega asignada (la anterior no se guarda)",
		'<table class="table table-sm tabla_flujo" style="max-width: 620px;"><tbody>' + html + "</tbody></table>");
}

function procesos_variantes(d)
{
	var html = "";
	var total = 0;
	for (var t in d.resultados) {
		if (t != "abierto" && t != "listo" && t != "apartado") {
			total += d.resultados[t];
		}
	}
	for (var i = 0; i < (d.variantes || []).length; i++) {
		var v = d.variantes[i];
		var pasos = v.camino.split(" → ");
		var camino = "";
		for (var j = 0; j < pasos.length; j++) {
			camino += (j ? '<span class="flecha_paso">→</span>' : "") + '<span class="paso">' + texto(pasos[j]) + "</span>";
		}
		html += "<tr><td>" + camino + "</td><td>" + v.pedidos + "</td><td>" + pct(v.pedidos, total) + "</td><td>" + dias(v.mediana_dias) + "</td></tr>";
	}
	return seccion("Caminos de los pedidos cerrados", d.total_variantes + " caminos distintos; los " + (d.variantes || []).length + " más comunes",
		'<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead><tr><th>Hitos en el orden en que ocurrieron</th><th>Pedidos</th><th>%</th>'
		+ "<th>Mediana pedido → entregado</th></tr></thead><tbody>" + (html || '<tr><td colspan="4" class="vacio">Sin pedidos cerrados.</td></tr>') + "</tbody></table></div>");
}

function procesos_correcciones(d)
{
	var c = d.correcciones || { movimientos: [] };
	var html = "";
	for (var i = 0; i < c.movimientos.length; i++) {
		var m = c.movimientos[i];
		html += "<tr><td>" + texto(m.movimiento) + "</td><td>" + m.veces + "</td><td>" + m.pedidos + "</td>"
			+ '<td style="' + (m.despues_op ? "font-weight: bold;" : "") + '">' + m.despues_op + "</td></tr>";
	}
	return seccion("Correcciones al pedido", "historial_mov",
		tarjeta(pct(c.con_historial, d.pedidos), "Pedidos con algún movimiento")
		+ tarjeta(c.reprogramados, "Con la fecha de entrega asignada 2 o más veces")
		+ tarjeta(c.cambio_producto_despues_op, "Con cambios de producto después de la OP")
		+ '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead><tr><th>Movimiento</th><th>Veces</th><th>Pedidos</th>'
		+ '<th title="Movimientos registrados después de generar la OP: retrabajo para producción">Después de la OP</th></tr></thead><tbody>'
		+ (html || '<tr><td colspan="4" class="vacio">Sin movimientos.</td></tr>') + "</tbody></table></div>");
}

function procesos_abiertos(d)
{
	var a = d.abiertos || { por_etapa: [], lista: [], total: 0, antiguos: 0 };
	var resumen = "";
	for (var i = 0; i < a.por_etapa.length; i++) {
		var e = a.por_etapa[i];
		resumen += "<tr><td>" + texto(e.etapa) + "</td><td>" + e.pedidos + "</td><td>" + dias(e.mediana_dias) + "</td><td>" + e.vencidos + "</td><td>" + e.antiguos + "</td></tr>";
	}
	var lista = "";
	for (var j = 0; j < a.lista.length; j++) {
		var p = a.lista[j];
		lista += "<tr><td>" + p.id + "</td><td>" + texto(p.control) + "</td><td>" + texto(p.tipo) + "</td><td>" + texto(p.etapa) + "</td><td>" + dias(p.dias) + "</td>"
			+ "<td>" + texto(p.prometida || "—") + (p.vencido ? '<span class="marca_texto">vencida</span>' : "")
			+ (p.reprogramado ? '<span class="marca_texto marca_suave">reasignada</span>' : "") + "</td></tr>";
	}
	return seccion("Pedidos abiertos", "en qué etapa se quedaron y cuántos días llevan en ella",
		'<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo" style="max-width: 760px;"><thead><tr><th>Etapa actual</th><th>Pedidos</th>'
		+ "<th>Mediana de días en la etapa</th><th>Con fecha de entrega vencida</th><th>Más de " + d.dias_antiguo + " días</th></tr></thead><tbody>"
		+ (resumen || '<tr><td colspan="5" class="vacio">No hay pedidos abiertos.</td></tr>') + "</tbody></table></div>"
		+ (a.antiguos ? '<p class="nota_procesos">' + a.antiguos + " pedido(s) llevan más de " + d.dias_antiguo
			+ " días en su etapa: probablemente quedaron sin cerrar en el sistema. No están en la lista.</p>" : "")
		+ (lista ? "<p class=\"nota_procesos\">Los " + a.lista.length + " de " + a.total + " con más días en su etapa:</p>"
			+ '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead><tr><th>Pedido (ID)</th><th>Control</th><th>Tipo</th>'
			+ "<th>Etapa actual</th><th>Días en la etapa</th><th>Fecha de entrega</th></tr></thead><tbody>" + lista + "</tbody></table></div>" : ""));
}

function procesos_periodos(d)
{
	var tabla = function (lista, primera, nombre) {
		var maximo = 0;
		for (var i = 0; i < lista.length; i++) {
			maximo = Math.max(maximo, lista[i].mediana_dias || 0);
		}
		var h = "";
		for (var j = 0; j < lista.length; j++) {
			var g = lista[j];
			h += "<tr><td>" + texto(g[primera]) + "</td><td>" + g.pedidos + "</td><td>" + pct(g.a_tiempo, g.a_tiempo + g.retraso) + "</td>"
				+ "<td>" + g.retraso + "</td><td>" + g.cancelados + "</td><td>" + g.abiertos + "</td>"
				+ '<td style="min-width: 220px;">' + barra(g.mediana_dias, maximo, dias(g.mediana_dias), nombre + " " + g[primera] + ": mediana " + dias(g.mediana_dias), 150) + "</td></tr>";
		}
		return '<div style="overflow-x: auto;"><table class="table table-sm tabla_flujo"><thead><tr><th>' + nombre + "</th><th>Pedidos</th><th>A tiempo</th>"
			+ "<th>Con retraso</th><th>Cancelados</th><th>Abiertos</th><th>Mediana pedido → entregado</th></tr></thead><tbody>"
			+ (h || '<tr><td colspan="7" class="vacio">Sin datos.</td></tr>') + "</tbody></table></div>";
	};
	var anios = "";
	for (var j = 0; j < (d.anios || []).length; j++) {
		var a = d.anios[j];
		anios += "<tr><td>" + a.anio + "</td><td>" + a.pedidos + "</td><td>" + a.terminados + " (" + pct(a.terminados, a.pedidos) + ")</td>"
			+ "<td>" + a.entregados + " (" + pct(a.entregados, a.pedidos) + ")</td><td>" + a.cancelados + " (" + pct(a.cancelados, a.pedidos) + ")</td></tr>";
	}
	return seccion("Por mes", "mes en que se guardó el pedido; los meses recientes tienen más abiertos", tabla(d.meses || [], "mes", "Mes"))
		+ seccion("Por tipo de pedido", "", tabla(d.tipos || [], "tipo", "Tipo"))
		+ seccion("Por lugar", "lugar del usuario que capturó el pedido (welcome.php los agrupaba así)", tabla(d.lugares || [], "lugar", "Lugar"))
		+ seccion("Por año", "toda la historia, como el resumen de welcome.php; entregados y cancelados según el estatus del pedido; "
			+ "terminados también cuenta los que calculos_base1.php ya había registrado",
			'<table class="table table-sm tabla_flujo" style="max-width: 760px;"><thead><tr><th>Año</th><th>Pedidos</th><th>Con partidas terminadas</th>'
			+ "<th>Entregados</th><th>Cancelados</th></tr></thead><tbody>" + (anios || '<tr><td colspan="5" class="vacio">Sin datos.</td></tr>') + "</tbody></table>");
}

function procesos_productos(d)
{
	var html = "";
	var productos = d.productos || {};
	for (var tipo in productos) {
		var lista = productos[tipo] || [];
		var maximo = lista.length ? lista[0].cantidad : 0;
		var filas = "";
		for (var i = 0; i < lista.length; i++) {
			var p = lista[i];
			filas += '<tr><td class="codigo_ref">' + texto(p.codigo) + "</td><td>" + texto(p.nombre) + '</td><td style="min-width: 220px;">'
				+ barra(p.cantidad, maximo, Math.round(p.cantidad).toLocaleString("es-MX"), p.nombre + ": " + p.cantidad + " piezas en " + p.pedidos + " pedidos", 150)
				+ "</td><td>" + p.pedidos + "</td></tr>";
		}
		html += '<div class="col-md-6 col-sm-12"><p><b>' + texto(tipo) + '</b></p><div style="overflow-x: auto;"><table class="table table-sm tabla_flujo">'
			+ "<thead><tr><th>Código</th><th>Producto</th><th>Piezas</th><th>Pedidos</th></tr></thead><tbody>"
			+ (filas || '<tr><td colspan="4" class="vacio">Sin pedidos de este tipo.</td></tr>') + "</tbody></table></div></div>";
	}
	return html ? seccion("Productos más pedidos", "pedidos comerciales y de licitación de los últimos " + d.meses_ventana + " meses, sin cancelados", '<div class="row">' + html + "</div>") : "";
}

//Pedidos fuera de tiempo de un indicador, con la justificación que se capturaba en welcome.php
function lista_fuera(titulo, lista, total, columnas, fila)
{
	if (!total) {
		return "";
	}
	var filas = "";
	for (var i = 0; i < lista.length; i++) {
		filas += fila(lista[i]);
	}
	return '<details style="margin-bottom: 8px;"><summary class="nota_procesos" style="cursor: pointer;"><b>' + texto(titulo) + "</b> (" + total
		+ (total > lista.length ? ", se muestran " + lista.length : "") + ")</summary>"
		+ '<div style="overflow-x: auto; max-height: 420px;"><table class="table table-sm tabla_flujo"><thead><tr>' + columnas + "</tr></thead><tbody>"
		+ filas + "</tbody></table></div></details>";
}

function procesos_cobertura(d)
{
	var c = d.cobertura || {};
	return seccion("Calidad de los datos", "porcentaje de pedidos que tienen cada dato; lo que falta no entra en los tiempos",
		tarjeta(pct(c.op, d.pedidos), "Con OP")
		+ tarjeta(pct(c.avance, d.pedidos), "Con avance de producción")
		+ tarjeta(pct(c.terminado, d.pedidos), "Con partidas terminadas")
		+ tarjeta(pct(c.salida, d.pedidos), "Con salida de almacén")
		+ tarjeta(pct(c.resultado, d.pedidos), "Con estado final")
		+ tarjeta(pct(c.prometida, d.pedidos), "Con fecha de entrega")
		+ tarjeta(pct(c.historial, d.pedidos), "Con historial de movimientos"));
}

if ($("#lista_flujos").length) {
	cargar_estado();
	cargar_lista();
}
