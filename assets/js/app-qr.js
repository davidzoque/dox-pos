/**
 * "Úsala en tu teléfono": todo lo de la app de Dox POS vive en esta ventana, no en los ajustes.
 *
 * - El QR que conecta un teléfono. El código lo crea el servidor (POST /app/code), vale una vez y
 *   caduca a los 2 minutos: la ventana lo renueva sola dos veces y luego pide un toque, y al cerrarla
 *   se anula (DELETE /app/code). Se dibuja aquí mismo con qrcode-generator; no se manda a ningún sitio.
 * - Si la caja pide PIN no hay códigos: el QR lleva solo la dirección de la tienda.
 * - "Quién usa la app": una persona por tienda. Lo ve y lo cambia solo un administrador, y el código que se
 *   enseña es el de esa persona.
 * - Los teléfonos conectados, con "Desconectar": los propios y, para quien administra, el de quien usa la app.
 *   Uno en pausa (perdió un permiso) también sale: vuelve a entrar solo si se le devuelve.
 * - Un añadido puede poner lo suyo con DoxPOS.appWindow = { before(box, ctx), after(box, ctx) }: antes y después
 *   de los teléfonos. ctx trae la respuesta de app/devices, un hueco (ctx.sel) encima del código, fila() para
 *   pintar un teléfono, desconectar() y pintarQR(fn), que enseña el código que pida fn.
 *
 * @package DoxPos
 */
(function () {
	"use strict";
	const { __, sprintf } = (window.wp && window.wp.i18n) || { __: (s) => s, sprintf: (s, ...a) => a.reduce((t, v) => t.replace(/%(\d\$)?s/, v), s) };
	const D = window.DoxPOS;
	if (!D) return;
	const { $, esc, api, post, modal, cerrarModal, toast } = D;
	const RENOVACIONES = 2;
	let timer = 0;
	const pedirSuyo = () => post("app/code", {});
	let pedir = pedirSuyo; // de dónde sale el código; un añadido puede pedirlo a otra ruta
	let pedido = 0; // número de la última petición de código: las respuestas anteriores se descartan
	let renovadas = 0;
	let cola = Promise.resolve(); // de una en una: un código nuevo anula el anterior, el orden importa
	let vigia = null; // avisa de que la ventana se cerró

	function svg(text) {
		const qr = window.qrcode(0, "M");
		qr.addData(text);
		qr.make();
		return qr.createSvgTag({ cellSize: 6, margin: 24, scalable: true, alt: __("QR code to connect the app", "dox-pos") });
	}

	function fecha(ts) {
		if (!ts) return "";
		try {
			return new Date(ts * 1000).toLocaleDateString(document.documentElement.lang || undefined, { day: "numeric", month: "short", year: "numeric" });
		} catch (e) {
			return "";
		}
	}

	// Cerrada, la ventana sigue en la página (escondida): no basta con buscar #aq-code.
	function abierta() {
		const m = $("#modal");
		return !!$("#aq-code") && !!m && !m.hidden && !m.classList.contains("out");
	}

	function anular() {
		return api("app/code", { method: "DELETE" }).catch(() => {}); // si falla, caducan solos
	}

	function cerrada() {
		if (abierta()) return;
		clearTimeout(timer);
		pedido++;
		if (vigia) vigia.disconnect();
		vigia = null;
		cola = cola.then(anular);
	}

	function pintarQR(sola, fn) {
		clearTimeout(timer);
		if (fn) pedir = fn;
		if (!abierta()) return;
		if (!sola) renovadas = 0;
		const n = ++pedido;
		$("#aq-code").innerHTML = '<p class="mp">' + esc(__("Making the code…", "dox-pos")) + "</p>";
		cola = cola.then(() => pedirQR(n));
	}

	async function pedirQR(n) {
		if (n !== pedido || !abierta()) return;
		try {
			const r = await pedir();
			if (n !== pedido || !abierta()) return;
			$("#aq-code").innerHTML = '<div class="aq-qr">' + svg(r.qr) + "</div>";
			$("#aq-quien").textContent = sprintf(__("The code connects the phone as %s, works once and lasts 2 minutes.", "dox-pos"), r.user);
			// Se renueva un poco antes de caducar, para que nunca se escanee uno vencido.
			timer = setTimeout(vencido, Math.max(30, r.expires_in - 10) * 1000);
		} catch (e) {
			if (n !== pedido || !abierta()) return;
			$("#aq-code").innerHTML = '<p class="login-err" role="alert">' + esc(e.message) + "</p>";
			$("#aq-quien").textContent = "";
		}
	}

	// Una ventana olvidada no debe estar enseñando códigos toda la tarde.
	function vencido() {
		if (!abierta()) return;
		if (renovadas < RENOVACIONES) {
			renovadas++;
			pintarQR(true);
			return;
		}
		$("#aq-code").innerHTML = '<button type="button" class="go" id="aq-otro">' + esc(__("Show a new code", "dox-pos")) + "</button>";
		$("#aq-quien").textContent = "";
		$("#aq-otro").onclick = () => pintarQR();
	}

	// Caja con PIN: es compartida, así que aquí no se crea ningún código ni se pide ninguna contraseña.
	function pintarDireccion(texto) {
		clearTimeout(timer);
		pedido++;
		$("#aq-code").innerHTML = '<div class="aq-qr">' + svg(texto) + "</div>";
		$("#aq-quien").textContent = __("This register asks for a PIN, so this code only carries the address of your shop. Sign in with your own account on your phone.", "dox-pos");
	}

	// primera: al abrir la ventana, la respuesta decide qué QR se pinta.
	async function pintarTelefonos(primera) {
		const box = $("#aq-tels");
		if (!box) return;
		let r;
		try {
			r = await api("app/devices");
		} catch (e) {
			box.innerHTML = "";
			if (primera) pintarQR(); // Si la caja pide PIN, el servidor dirá que no.
			return;
		}
		if (!$("#aq-tels")) return;
		if (primera) {
			if (r.pin) pintarDireccion(r.address);
			else pintarQR();
		}
		const mas = D.appWindow || {};
		const ctx = { r, sel: $("#aq-sel"), fila, desconectar, pintarQR: (fn) => pintarQR(false, fn), repintar: () => pintarTelefonos() };
		if (mas.before) mas.before(box, ctx);
		pintarTitular(r);
		const filas = [];
		(r.users || []).forEach((u) => u.devices.forEach((d) => filas.push(fila(u, d, r.me))));
		box.innerHTML = filas.length ? "<h4>" + esc(__("Connected phones", "dox-pos")) + '</h4><ul class="aq-lista">' + filas.join("") + '</ul><p class="mp">' + esc(__("Signing out of sessions does not disconnect phones: use Disconnect.", "dox-pos")) + "</p>" : "";
		desconectar(box, "app/devices/");
		if (mas.after) mas.after(box, ctx);
	}

	// "Quién usa la app": sin nadie elegido, el código es el de quien administra.
	function pintarTitular(r) {
		const gente = r.choices || [];
		if (!gente.length || $("#aq-titular")) return;
		const actual = (r.holder && r.holder.id) || 0;
		const opts = gente.map((p) => '<option value="' + p.id + '"' + (p.id === actual ? " selected" : "") + ">" + esc(p.name) + "</option>").join("");
		$("#aq-sel").innerHTML =
			'<div class="field"><label for="aq-titular">' + esc(__("Who uses the app", "dox-pos")) + '</label><select id="aq-titular">' +
			(actual ? "" : '<option value="" selected disabled>' + esc(__("Choose a person", "dox-pos")) + "</option>") + opts + "</select>" +
			'<p class="mp">' + esc(actual ? __("If you change the person, the previous one's phone is disconnected.", "dox-pos") : "") + " " + esc(__("Connecting another phone disconnects the previous one.", "dox-pos")) + "</p>" +
			(r.team ? '<p class="mp">' + esc(__("One person uses the app here. With Dox POS Pro the whole team can, each with their own user.", "dox-pos")) + "</p>" : "") +
			"</div>";
		$("#aq-titular").onchange = async (ev) => {
			const sel = ev.target;
			sel.disabled = true;
			try {
				const q = await post("app/holder", { user: parseInt(sel.value, 10) });
				toast(sprintf(__("Done. %s now uses the app.", "dox-pos"), q.holder.name));
			} catch (e) {
				toast(e.message);
			}
			if (!abierta()) return;
			$("#aq-sel").innerHTML = ""; // se pinta otra vez con lo que quedó guardado
			pintarTelefonos(true);
		};
	}

	function fila(u, d, yo) {
		const quien = (u.user === yo ? "" : esc(u.name) + " · ") + (d.by ? esc(sprintf(__("connected by %s", "dox-pos"), d.by)) + " · " : "");
		const usado = d.last_used ? sprintf(__("used %s", "dox-pos"), fecha(d.last_used)) : __("not used yet", "dox-pos");
		return '<li><span><b>' + esc(d.name) + "</b><small>" + quien + esc(sprintf(__("connected %s", "dox-pos"), fecha(d.created))) + " · " + esc(usado) + "</small>" + (d.paused ? "<small>" + esc(__("Paused: it will work again if the missing permission is given back.", "dox-pos")) + "</small>" : "") + '</span><button type="button" class="mini" data-u="' + u.user + '" data-id="' + esc(d.uuid) + '">' + esc(__("Disconnect", "dox-pos")) + "</button></li>";
	}

	// Los botones de una lista de fila(). ruta: a dónde se pide.
	function desconectar(box, ruta) {
		box.querySelectorAll("button[data-id]").forEach((b) => {
			b.onclick = async () => {
				b.disabled = true;
				try {
					await api(ruta + b.dataset.u + "/" + b.dataset.id, { method: "DELETE" });
					toast(__("The phone was disconnected.", "dox-pos"));
					pintarTelefonos();
				} catch (e) {
					b.disabled = false;
					toast(e.message);
				}
			};
		});
	}

	function abrir() {
		pedir = pedirSuyo;
		modal(
			"<h3>" + esc(__("Use it on your phone", "dox-pos")) + "</h3>" +
			'<ol class="aq-pasos">' +
			"<li>" + esc(__("Install the Dox POS app from the App Store or Google Play.", "dox-pos")) + "</li>" +
			"<li>" + esc(__("Open it and tap Scan the code.", "dox-pos")) + "</li>" +
			"<li>" + esc(__("Point the camera at this code.", "dox-pos")) + "</li>" +
			"</ol>" +
			'<div id="aq-sel"></div>' +
			'<div id="aq-code" class="aq-code"></div>' +
			'<p class="mp" id="aq-quien"></p>' +
			'<p class="mp">' + esc(sprintf(__("Already on the phone? Open the app and type the address of your shop: %s", "dox-pos"), location.host)) + "</p>" +
			'<div id="aq-tels" class="aq-tels"></div>' +
			'<div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>",
			"aq"
		);
		$("#m-no").onclick = () => cerrarModal();
		if (vigia) vigia.disconnect();
		vigia = new MutationObserver(cerrada);
		vigia.observe($("#modal"), { attributes: true, attributeFilter: ["class", "hidden"] });
		vigia.observe($("#modal-card"), { childList: true });
		$("#aq-code").innerHTML = '<p class="mp">' + esc(__("Making the code…", "dox-pos")) + "</p>";
		pintarTelefonos(true);
	}

	const b = $("#app-qr");
	if (b) b.addEventListener("click", abrir);
})();
