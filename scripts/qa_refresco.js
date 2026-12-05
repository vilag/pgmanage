//Pantalla del módulo "Refrescar QA" (qa_refresco.php)
var trabajo_actual = 0;
var reintentos = 0;
var nombres_fase = {
	respaldo: "Respaldando QA", copia: "Copiando producción a QA", scripts: "Aplicando scripts de QA",
	cuentas: "Reponiendo cuentas developer", claves: "Reemplazando contraseñas", verificar: "Verificando conteos",
	restaurar: "Restaurando respaldo", fin: "Terminando"
};

function texto(t)
{
	return $("<div>").text(t === null || t === undefined ? "" : t).html();
}

function post(op, datos, listo)
{
	$.ajax({ url: "ajax/qa_refresco.php?op=" + op, type: "POST", data: datos || {}, dataType: "json" })
		.done(listo)
		.fail(function (x) {
			listo(x.responseJSON ? x.responseJSON : { ok: false, message: "No hubo respuesta del servidor (HTTP " + x.status + ")." });
		});
}

function cargar_estado(probar_origen)
{
	$("#btn_probar_origen").prop("disabled", true);
	$("#lista_verificaciones").html('<li><i class="fa fa-spinner fa-spin"></i> ' + (probar_origen ? "Probando conexión con producción..." : "Revisando...") + "</li>");

	post("estado", { probar_origen: probar_origen ? 1 : 0 }, function (r) {
		$("#btn_probar_origen").prop("disabled", false);
		if (!r.ok) {
			$("#lista_verificaciones").html('<li class="verif_mal">' + texto(r.message) + "</li>");
			return;
		}

		var html = "";
		for (var i = 0; i < r.verificaciones.length; i++) {
			var v = r.verificaciones[i];
			var clase = v.ok ? "verif_ok" : (v.bloquea ? "verif_mal" : "verif_aviso");
			var icono = v.ok ? "fa-check-circle" : (v.bloquea ? "fa-times-circle" : "fa-exclamation-triangle");
			html += '<li class="' + clase + '"><i class="fa ' + icono + '"></i> ' + texto(v.texto) + (v.detalle ? "<small>" + texto(v.detalle) + "</small>" : "") + "</li>";
		}
		if (!probar_origen) {
			html += '<li style="color: #73879C;"><i class="fa fa-info-circle"></i> Pruebe la conexión con producción antes de refrescar.</li>';
		}
		$("#lista_verificaciones").html(html);
		$("#nombre_destino").text(r.destino);
		$("#caja_origen_escribe").toggle(r.origen_escribe);

		//Solo se puede refrescar después de probar el origen y sin bloqueos
		$("#btn_refrescar").prop("disabled", !probar_origen || r.bloqueado || r.activo !== null);

		if (r.activo) {
			mostrar_activo(r.activo);
		}
	});
}

function mostrar_activo(a)
{
	trabajo_actual = a.id;
	$("#panel_progreso").show();
	actualizar_progreso(a.progreso, a.fase, a.tipo);
	if (a.propio) {
		$("#titulo_progreso").text("Trabajo #" + a.id + " en curso (continuando)");
		avanzar();
	} else {
		$("#titulo_progreso").text("Trabajo #" + a.id + " en curso, iniciado en otra sesión" + (a.abandonado ? " (sin avance en más de 10 minutos)" : ""));
		$("#btn_cancelar").toggle(a.abandonado);
	}
}

function actualizar_progreso(progreso, fase, tipo)
{
	$("#barra_progreso").css("width", progreso + "%").text(progreso + "%");
	$("#fase_progreso").text((tipo == "restauracion" ? "Restauración: " : "") + (nombres_fase[fase] || fase));
}

function agregar_bitacora(lineas)
{
	var caja = $("#bitacora_refresco");
	for (var i = 0; i < lineas.length; i++) {
		caja.append(texto(lineas[i]) + "\n");
	}
	caja.scrollTop(caja[0].scrollHeight);
}

function iniciar_refresco()
{
	var confirmacion = $("#confirmacion_refresco").val();
	if (confirmacion != $("#nombre_destino").text()) {
		bootbox.alert("Escriba exactamente el nombre de la base de QA para confirmar.");
		return;
	}
	bootbox.confirm("Se reemplazará la base de QA <b>" + texto(confirmacion) + "</b> con una copia de producción. ¿Continuar?", function (si) {
		if (!si) {
			return;
		}
		$("#btn_refrescar").prop("disabled", true);
		post("iniciar", { confirmacion: confirmacion, acepta_origen_escribe: $("#acepta_origen_escribe").is(":checked") ? 1 : 0 }, function (r) {
			if (!r.ok) {
				$("#btn_refrescar").prop("disabled", false);
				bootbox.alert(texto(r.message));
				return;
			}
			empezar_trabajo(r.id, "Refresco #" + r.id);
		});
	});
}

function restaurar_respaldo(archivo)
{
	bootbox.prompt({
		title: "Restaurar " + texto(archivo) + "<br><small>Se reemplazará QA con este respaldo. Escriba el nombre de la base de QA para confirmar.</small>",
		callback: function (confirmacion) {
			if (confirmacion === null) {
				return;
			}
			post("restaurar", { archivo: archivo, confirmacion: confirmacion }, function (r) {
				if (!r.ok) {
					bootbox.alert(texto(r.message));
					return;
				}
				empezar_trabajo(r.id, "Restauración #" + r.id);
			});
		}
	});
}

function empezar_trabajo(id, titulo)
{
	trabajo_actual = id;
	reintentos = 0;
	$("#panel_progreso").show();
	$("#btn_cancelar").show();
	$("#titulo_progreso").text(titulo);
	$("#bitacora_refresco").text("");
	actualizar_progreso(0, "respaldo", "");
	avanzar();
}

//Un paso a la vez: el siguiente se pide cuando termina el anterior
function avanzar()
{
	post("paso", { id: trabajo_actual }, function (r) {
		if (!r.ok) {
			//Un fallo de red no detiene el trabajo: se reintenta (el estado está guardado en el servidor)
			if (reintentos < 5) {
				reintentos++;
				agregar_bitacora(["(sin respuesta, reintento " + reintentos + " de 5: " + r.message + ")"]);
				setTimeout(avanzar, 3000 * reintentos);
				return;
			}
			agregar_bitacora(["Se detuvo: " + r.message + ". Recargue la página para continuar."]);
			return;
		}
		reintentos = 0;
		//Otra pestaña está avanzando el mismo trabajo: se espera y se vuelve a intentar
		if (r.ocupado && r.estado == "en_curso") {
			actualizar_progreso(r.progreso, r.fase, "");
			setTimeout(avanzar, 2000);
			return;
		}
		agregar_bitacora(r.lineas);
		actualizar_progreso(r.progreso, r.fase, "");
		if (r.estado == "en_curso") {
			avanzar();
			return;
		}
		$("#btn_cancelar").hide();
		$("#barra_progreso").css("background-color", r.estado == "terminado" ? "#2E7D32" : (r.estado == "con_advertencias" ? "#EF6C00" : "#C62828"));
		$("#titulo_progreso").text($("#titulo_progreso").text() + ": " + r.estado.replace("_", " "));
		cargar_historial();
	});
}

function cancelar_trabajo()
{
	bootbox.confirm("¿Cancelar el trabajo? Si ya empezó a copiar, QA puede quedar incompleta y habrá que restaurar el respaldo.", function (si) {
		if (!si) {
			return;
		}
		post("cancelar", { id: trabajo_actual }, function (r) {
			bootbox.alert(r.ok ? "Trabajo cancelado." : texto(r.message || "No se pudo cancelar."));
			cargar_historial();
		});
	});
}

function cargar_historial()
{
	post("historial", {}, function (r) {
		if (!r.ok) {
			$("#tbl_historial").html('<tr><td style="color: #999;">' + texto(r.message) + "</td></tr>");
			return;
		}
		var h = "<thead><tr><th>#</th><th>Tipo</th><th>Estado</th><th>Inicio</th><th>Fin</th><th></th></tr></thead><tbody>";
		for (var i = 0; i < r.historial.length; i++) {
			var t = r.historial[i];
			h += "<tr><td>" + t.idqa_refresco + "</td><td>" + texto(t.tipo) + "</td><td>" + texto(t.estado.replace("_", " ")) + " (" + t.progreso + "%)</td><td>"
				+ texto(t.fecha_inicio) + "</td><td>" + texto(t.fecha_fin || "") + '</td><td><a href="#" onclick="ver_bitacora(' + t.idqa_refresco + '); return false;">Bitácora</a></td></tr>';
		}
		if (!r.historial.length) {
			h += '<tr><td colspan="6" style="color: #999;">Sin refrescos todavía</td></tr>';
		}
		$("#tbl_historial").html(h + "</tbody>");

		var b = "<thead><tr><th>Archivo</th><th>MB</th><th>Fecha</th><th></th></tr></thead><tbody>";
		for (var j = 0; j < r.respaldos.length; j++) {
			var x = r.respaldos[j];
			b += "<tr><td>" + texto(x.archivo) + "</td><td>" + x.tamano_mb + "</td><td>" + texto(x.fecha) + '</td><td><a href="#" class="restaurar" data-archivo="' + texto(x.archivo) + '">Restaurar</a></td></tr>';
		}
		if (!r.respaldos.length) {
			b += '<tr><td colspan="4" style="color: #999;">Sin respaldos</td></tr>';
		}
		$("#tbl_respaldos").html(b + "</tbody>");
	});
}

function ver_bitacora(id)
{
	$.getJSON("ajax/qa_refresco.php?op=bitacora&id=" + id, function (r) {
		bootbox.alert({ size: "large", title: "Bitácora del trabajo #" + id, message: '<pre style="max-height: 400px; overflow: auto; font-size: 12px;">' + texto(r.bitacora) + "</pre>" });
	});
}

$(document).on("click", "#tbl_respaldos .restaurar", function (e) {
	e.preventDefault();
	restaurar_respaldo($(this).data("archivo"));
});

cargar_estado(false);
cargar_historial();
