//Captura de flujos en el navegador (módulo "Flujos del sistema"). Solo se carga cuando un developer activó la
//captura (ver config/flujos_captura.php).
//Registra en orden qué botones, ventanas (modales) y peticiones AJAX usa el usuario en esta vista. Nunca lee lo
//que el usuario escribe. Todo se guarda en memoria y se envía en UN solo paquete al salir de la página
//(navigator.sendBeacon), sin esperar respuesta. Cualquier error se ignora para no afectar a la página.
(function () {
	var script = document.currentScript;
	if (!script || !window.XMLHttpRequest || !window.JSON) {
		return;
	}
	var visita = script.getAttribute("data-visita") || "";
	var interfaz = script.getAttribute("data-interfaz") == "1";
	var pagina = location.pathname.split("/").pop() || "index.php";
	var inicio = new Date().getTime();
	var eventos = [];
	var total = 0;
	var MAXIMO = 300;

	function agregar(evento) {
		if (total >= MAXIMO) {
			return;
		}
		total++;
		evento.unshift(new Date().getTime() - inicio);
		eventos.push(evento);
	}

	//Sin números (folios, IDs, importes) y sin espacios de más
	function limpiar(texto, largo) {
		return String(texto || "").replace(/\s+/g, " ").replace(/\d+/g, "#").trim().substring(0, largo);
	}

	//"ajax/archivo.php?op=operacion" de una URL de este mismo sitio; null si es de otro sitio o del propio módulo
	function ruta_ajax(url) {
		var a = document.createElement("a");
		a.href = url;
		if (a.host && a.host != location.host) {
			return null;
		}
		var ruta = a.pathname.replace(/^\/?/, "/");
		var i = ruta.lastIndexOf("/ajax/");
		var archivo = i >= 0 ? ruta.substring(i + 1) : ruta.split("/").pop();
		//Tampoco la revisión automática de sesiones de usuarios_claves.php (cada 20 s): llenaría el límite de eventos
		if (/^ajax\/flujos/.test(archivo) || archivo == "ajax/sesiones_estado.php") {
			return null;
		}
		var op = /[?&]op=([\w\-]+)/.exec(a.search);
		return archivo + (op ? "?op=" + op[1] : "");
	}

	//Peticiones AJAX: se anotan y llevan el identificador de la visita para unirlas con lo que registra el servidor
	var abrir = XMLHttpRequest.prototype.open;
	var enviar = XMLHttpRequest.prototype.send;
	XMLHttpRequest.prototype.open = function (metodo, url) {
		try {
			this._flujo = ruta_ajax(url);
		} catch (e) {
			this._flujo = null;
		}
		return abrir.apply(this, arguments);
	};
	XMLHttpRequest.prototype.send = function () {
		try {
			if (this._flujo) {
				this.setRequestHeader("X-Flujo-Visita", visita);
				agregar(["x", this._flujo]);
			}
		} catch (e) {
		}
		return enviar.apply(this, arguments);
	};

	//Texto que identifica un botón o enlace. De filas, celdas u otros elementos con onclick solo se toma el
	//nombre de la función, porque su texto suele ser información de clientes o pedidos.
	function describir(el) {
		var funcion = "";
		var onclick = el.getAttribute("onclick");
		if (onclick) {
			var m = /^\s*(?:return\s+)?([\w$.]+)\s*\(/.exec(onclick);
			funcion = m ? m[1] : "";
		}
		var etiqueta = "";
		var tag = el.tagName.toLowerCase();
		var es_boton = tag == "button" || tag == "input" || /\bbtn\b/.test(el.className);
		var en_menu = tag == "a" && el.closest && el.closest(".nav, .side-menu, .nav_menu, .dropdown-menu, .modal-footer");
		var privado = el.closest && el.closest("[data-hj-suppress]");
		if ((es_boton || en_menu) && !privado) {
			etiqueta = limpiar(el.getAttribute("title") || el.innerText || el.value, 40);
		} else if (el.getAttribute("title")) {
			etiqueta = limpiar(el.getAttribute("title"), 40);
		}
		var destino = "";
		if (tag == "a" && el.href && el.host == location.host && /\.php$/.test(el.pathname)) {
			destino = el.pathname.split("/").pop();
		}
		var texto = etiqueta || (el.id ? "#" + el.id : "");
		if (funcion) {
			texto += (texto ? " " : "") + "[" + funcion + "]";
		}
		if (destino) {
			texto += (texto ? " " : "") + "-> " + destino;
		}
		return texto ? texto.substring(0, 90) : "";
	}

	if (interfaz) {
		document.addEventListener("click", function (ev) {
			try {
				var el = ev.target && ev.target.closest ? ev.target.closest("button, a, input[type=button], input[type=submit], [onclick], [data-toggle]") : null;
				var texto = el ? describir(el) : "";
				if (texto) {
					agregar(["k", texto]);
				}
			} catch (e) {
			}
		}, true);

		//Las ventanas de Bootstrap avisan con eventos de jQuery; las páginas cargan jQuery al final, por eso se
		//engancha cuando ya cargó todo
		window.addEventListener("load", function () {
			try {
				if (window.jQuery) {
					window.jQuery(document).on("shown.bs.modal", function (e) {
						var modal = e.target;
						if (!modal || !modal.id) {
							return;
						}
						var titulo = modal.querySelector(".modal-title");
						agregar(["m", "#" + modal.id, limpiar(titulo ? titulo.innerText : "", 60)]);
					});
				}
			} catch (e) {
			}
		});
	}

	function despachar() {
		try {
			if (!eventos.length || !navigator.sendBeacon) {
				return;
			}
			var paquete = JSON.stringify({ v: visita, p: pagina, e: eventos });
			eventos = [];
			navigator.sendBeacon("ajax/flujos_evento.php", paquete);
		} catch (e) {
		}
	}

	document.addEventListener("visibilitychange", function () {
		if (document.visibilityState == "hidden") {
			despachar();
		}
	});
	window.addEventListener("pagehide", despachar);
})();
