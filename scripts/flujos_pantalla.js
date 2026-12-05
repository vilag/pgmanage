//Capturas de pantalla para el módulo "Flujos del sistema". Solo se carga para developers con la opción activa.
//Usa la captura de pantalla del propio navegador (sin librerías): el navegador pide permiso la primera vez en
//cada vista. Mientras el permiso siga activo, cada ventana (modal) que se abra se captura sola una vez.
//La imagen se reduce a JPEG y se guarda en base64; una captura nueva del mismo elemento reemplaza a la anterior.
(function () {
	if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia || !window.fetch) {
		return;
	}
	var pagina = location.pathname.split("/").pop() || "index.php";
	var flujo = null;
	var capturados = {};
	var boton = null;
	var ocupado = false;

	function aviso(texto, color) {
		var caja = document.createElement("div");
		caja.textContent = texto;
		caja.style.cssText = "position: fixed; bottom: 60px; left: 15px; z-index: 9999; background-color: " + (color || "#2A3F54")
			+ "; color: #fff; padding: 6px 12px; border-radius: 4px; font-size: 12px; box-shadow: 0 0 10px rgba(0,0,0,0.3);";
		document.body.appendChild(caja);
		setTimeout(function () { caja.parentNode && caja.parentNode.removeChild(caja); }, 2500);
	}

	function pintar_boton() {
		boton.innerHTML = flujo ? '<i class="fa fa-camera"></i> Capturar &nbsp;<a href="#" style="color: #fff; text-decoration: underline;">detener</a>'
			: '<i class="fa fa-camera"></i> Capturar pantalla';
		boton.style.backgroundColor = flujo ? "#C62828" : "#2A3F54";
		boton.title = flujo ? "Capturando: cada ventana que abra se guarda en el flujo de esta vista" : "Guardar una captura de esta vista en su flujo";
	}

	function permiso() {
		if (flujo && flujo.active) {
			return Promise.resolve(false);
		}
		return navigator.mediaDevices.getDisplayMedia({ video: { displaySurface: "browser" }, audio: false, preferCurrentTab: true })
			.then(function (s) {
				flujo = s;
				s.getVideoTracks()[0].addEventListener("ended", function () {
					flujo = null;
					pintar_boton();
				});
				pintar_boton();
				return true;
			});
	}

	function detener() {
		if (flujo) {
			flujo.getTracks().forEach(function (t) { t.stop(); });
		}
		flujo = null;
		pintar_boton();
	}

	function esperar(ms) {
		return new Promise(function (listo) { setTimeout(listo, ms); });
	}

	//Un cuadro del video de la pantalla, reducido a 1366 px de ancho como máximo
	function cuadro() {
		return new Promise(function (listo, fallo) {
			var video = document.createElement("video");
			video.muted = true;
			video.srcObject = flujo;
			video.onloadedmetadata = function () {
				video.play().then(function () {
					setTimeout(function () {
						var escala = Math.min(1, 1366 / video.videoWidth);
						var lienzo = document.createElement("canvas");
						lienzo.width = Math.round(video.videoWidth * escala);
						lienzo.height = Math.round(video.videoHeight * escala);
						lienzo.getContext("2d").drawImage(video, 0, 0, lienzo.width, lienzo.height);
						video.pause();
						video.srcObject = null;
						listo(lienzo);
					}, 150);
				}, fallo);
			};
		});
	}

	//Qué se está viendo: la ventana (modal) abierta o la vista
	function elemento_actual() {
		var modales = document.querySelectorAll(".modal.show, .modal.in");
		var modal = modales.length ? modales[modales.length - 1] : null;
		if (modal && modal.id) {
			var titulo = modal.querySelector(".modal-title");
			return { elemento: "#" + modal.id, titulo: titulo ? titulo.innerText.replace(/\s+/g, " ").substring(0, 140) : "" };
		}
		return { elemento: "vista", titulo: document.title };
	}

	function capturar(automatica) {
		if (ocupado) {
			return;
		}
		ocupado = true;
		var actual = elemento_actual();
		permiso()
			.then(function (nuevo) {
				//Se oculta el botón y se espera a que se cierre el cuadro de permiso del navegador
				boton.style.visibility = "hidden";
				return esperar(nuevo ? 600 : 250);
			})
			.then(cuadro)
			.then(function (lienzo) {
				boton.style.visibility = "visible";
				var datos = new FormData();
				datos.append("pagina", pagina);
				datos.append("elemento", actual.elemento);
				datos.append("titulo", actual.titulo);
				datos.append("ancho", lienzo.width);
				datos.append("alto", lienzo.height);
				datos.append("imagen", lienzo.toDataURL("image/jpeg", 0.6));
				return fetch("ajax/flujos.php?op=guardar_captura", { method: "POST", body: datos, credentials: "same-origin" });
			})
			.then(function (r) { return r.json(); })
			.then(function (r) {
				capturados[actual.elemento] = true;
				aviso(r.ok ? "Captura guardada: " + actual.elemento : (r.message || "No se pudo guardar la captura"), r.ok ? "#2E7D32" : "#C62828");
			})
			.catch(function (e) {
				boton.style.visibility = "visible";
				if (!automatica) {
					aviso("Captura cancelada" + (e && e.message ? ": " + e.message : ""), "#757575");
				}
			})
			.then(function () { ocupado = false; });
	}

	window.addEventListener("load", function () {
		boton = document.createElement("div");
		boton.style.cssText = "position: fixed; bottom: 15px; left: 15px; z-index: 9998; color: #fff; border-radius: 20px; padding: 6px 14px; font-size: 12px; cursor: pointer; box-shadow: 0 0 10px rgba(0,0,0,0.3);";
		boton.addEventListener("click", function (ev) {
			ev.preventDefault();
			if (ev.target.tagName == "A") {
				detener();
			} else {
				capturar(false);
			}
		});
		pintar_boton();
		document.body.appendChild(boton);

		//Con el permiso activo, cada ventana se captura sola la primera vez que se abre en esta vista
		if (window.jQuery) {
			window.jQuery(document).on("shown.bs.modal", function (e) {
				if (flujo && e.target && e.target.id && !capturados["#" + e.target.id]) {
					setTimeout(function () { capturar(true); }, 400);
				}
			});
		}
	});
})();
