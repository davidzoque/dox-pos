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
 * - Nada salta al llegar la respuesta: cada cosa guarda su sitio desde que se abre (aq-espera) y mientras se
 *   crea el código se ve la silueta de un QR del mismo tamaño.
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
	const AVISO = window.DOX_POS_QR || {}; // lo que se sabe antes de preguntar: qué huecos guardar
	// Las fichas de la app en las tiendas (los mismos identificadores de App Store Connect y Play Console).
	// Las insignias oficiales, tal cual las dan Apple y Google (no se recolorean ni se redibujan); la de Google trae su aire dentro.
	// El último campo controla si cada tienda ya está publicada (antes de aprobarla, el enlace da página no encontrada).
	const TIENDAS = [
		["App Store", "https://apps.apple.com/app/id6851744344", "app-store", "svg", 120, 40, true],
		["Google Play", "https://play.google.com/store/apps/details?id=com.doxstudio.doxpos", "google-play", "png", 646, 250, false],
	];
	const TELEFONO = '<svg class="aq-tel" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/></svg>';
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

	/* Mientras llega el código: la silueta de un QR. Las tres esquinas van donde irán las de verdad y las
	   celdas se encienden en diagonal; son doce bandas, así que solo se animan doce piezas. */
	function silueta() {
		const N = 41, U = 6, M = 24;
		const bandas = Array.from({ length: 12 }, () => "");
		let azar = 7;
		for (let y = 0; y < N - 1; y += 2) {
			for (let x = 0; x < N - 1; x += 2) {
				if ((x < 8 && y < 8) || (x > N - 9 && y < 8) || (x < 8 && y > N - 9)) continue;
				azar = (azar * 1103515245 + 12345) % 2147483648;
				if (azar / 2147483648 < 0.42) continue;
				bandas[Math.floor(((x + y) / (2 * N)) * 12)] += "M" + (M + x * U) + " " + (M + y * U) + "h10v10h-10z";
			}
		}
		const esquina = (x, y) => '<path d="M' + (M + x * U) + " " + (M + y * U) + 'h42v42h-42zm6 6v30h30v-30zm6 6h18v18h-18z"/>';
		return '<div class="aq-qr aq-carga" role="status"><svg viewBox="0 0 294 294" aria-hidden="true"><g class="aq-esq" fill-rule="evenodd">' + esquina(0, 0) + esquina(N - 7, 0) + esquina(0, N - 7) + "</g>" +
			bandas.map((d, i) => '<path style="--i:' + i + '" d="' + d + '"/>').join("") + '</svg><span class="sr-only">' + esc(__("Making the code…", "dox-pos")) + "</span></div>";
	}

	// La frase de debajo del código. Vacía se esconde pero guarda su sitio.
	function quien(texto) {
		const p = $("#aq-quien");
		if (texto) p.textContent = texto;
		p.classList.toggle("aq-hueco", !texto);
	}
	const fraseQR = (nombre) => sprintf(__("The code connects the phone as %s, works once and lasts 2 minutes.", "dox-pos"), nombre);
	const frasePIN = () => __("This register asks for a PIN, so this code only carries the address of your shop. Sign in with your own account on your phone.", "dox-pos");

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
		$("#aq-code").innerHTML = silueta();
		cola = cola.then(() => pedirQR(n));
	}

	async function pedirQR(n) {
		if (n !== pedido || !abierta()) return;
		try {
			const r = await pedir();
			if (n !== pedido || !abierta()) return;
			$("#aq-code").innerHTML = '<div class="aq-qr">' + svg(r.qr) + "</div>";
			quien(fraseQR(r.user));
			// Se renueva un poco antes de caducar, para que nunca se escanee uno vencido.
			timer = setTimeout(vencido, Math.max(30, r.expires_in - 10) * 1000);
		} catch (e) {
			if (n !== pedido || !abierta()) return;
			$("#aq-code").innerHTML = '<p class="login-err" role="alert">' + esc(e.message) + "</p>";
			quien("");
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
		quien("");
		$("#aq-otro").onclick = () => pintarQR();
	}

	// Caja con PIN: es compartida, así que aquí no se crea ningún código ni se pide ninguna contraseña.
	function pintarDireccion(texto) {
		clearTimeout(timer);
		pedido++;
		$("#aq-code").innerHTML = '<div class="aq-qr">' + svg(texto) + "</div>";
		quien(frasePIN());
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
			$("#aq-sel").className = "";
			if ($("#aq-sel .aq-espera, #aq-titular[data-viejo]")) $("#aq-sel").innerHTML = "";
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
		if ($("#aq-sel .aq-espera, #aq-titular[data-viejo]")) $("#aq-sel").innerHTML = ""; // el hueco cumplió: aquí va lo de verdad, o nada
		if (mas.before) mas.before(box, ctx);
		pintarTitular(r);
		const filas = [];
		(r.users || []).forEach((u) => u.devices.forEach((d) => filas.push(fila(u, d, r.me))));
		box.innerHTML = lista(filas);
		desconectar(box, "app/devices/");
		AVISO.phones = filas.length; // la próxima vez que se abra
		// El sitio del selector del añadido, guardado desde que se abre, se suelta si al final no puso nada.
		if (mas.after) await mas.after(box, ctx);
		// Con los teléfonos del equipo ya puestos por el añadido, sobra el "todavía no hay teléfonos".
		if (!filas.length && box.querySelector(".aq-equipo li")) box.querySelectorAll(":scope > h4, :scope > .mp").forEach((e) => e.remove());
		if (ctx.sel.isConnected && !ctx.sel.innerHTML) ctx.sel.className = "";
	}

	function lista(filas) {
		return "<h4>" + esc(__("Connected phones", "dox-pos")) + "</h4>" + (filas.length
			? '<ul class="aq-lista">' + filas.join("") + '</ul><p class="mp">' + esc(__("Signing out of sessions does not disconnect phones: use Disconnect.", "dox-pos")) + "</p>"
			: '<p class="mp">' + esc(__("No phones connected yet.", "dox-pos")) + "</p>");
	}

	// El hueco de la lista: tantas filas como teléfonos había, con un texto de largo parecido que se ve como barras grises.
	function huecoTelefonos() {
		const ahora = Date.now() / 1000;
		const f = fila({ user: 0, name: "" }, { uuid: "", name: "iPhone", created: ahora, last_used: ahora }, 0);
		return '<div class="aq-espera" aria-hidden="true">' + lista(Array(AVISO.phones || 0).fill(f)) + "</div>";
	}

	// El campo de "Quién usa la app". En espera (al abrir, sin respuesta todavía) va apagado y con el nombre que ya se sabe.
	function campoTitular(actual, opts, espera) {
		return '<div class="field' + (espera ? " aq-espera" : "") + '"><label for="aq-titular">' + esc(__("Who uses the app", "dox-pos")) + "</label><select" + (espera ? " disabled" : ' id="aq-titular"') + ">" +
			(actual ? "" : '<option value="" selected disabled>' + esc(__("Choose a person", "dox-pos")) + "</option>") + opts + "</select>" +
			'<p class="mp">' + esc(__("One phone at a time: connecting another one disconnects the previous one.", "dox-pos")) + "</p></div>";
	}

	// La tarjeta del Pro, con las iniciales de la gente de la tienda. Solo para quien administra y no lo tiene (AVISO.pro).
	function tarjetaPro(nombres) {
		if (!AVISO.pro) return "";
		const cara = (n) => "<i>" + esc((Array.from(n.trim())[0] || "").toUpperCase()) + "</i>";
		return '<section class="aq-pro"><div class="aq-caras" aria-hidden="true">' + nombres.filter((n) => n && n.trim()).slice(0, 4).map(cara).join("") + '<i class="mas">+</i></div>' +
			"<h4>" + esc(__("Bring your whole team", "dox-pos")) + "</h4>" +
			"<p>" + esc(__("With Dox POS Pro, everyone sells from their own phone, with their own user.", "dox-pos")) + "</p>" +
			'<a class="go" href="' + esc(AVISO.pro) + '" target="_blank" rel="noopener">' + esc(__("See Dox POS Pro", "dox-pos")) +
			'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a></section>';
	}

	// "Quién usa la app": sin nadie elegido, el código es el de quien administra.
	function pintarTitular(r) {
		const gente = r.choices || [];
		if (!gente.length || $("#aq-titular")) return;
		const actual = (r.holder && r.holder.id) || 0;
		const opts = gente.map((p) => '<option value="' + p.id + '"' + (p.id === actual ? " selected" : "") + ">" + esc(p.name) + "</option>").join("");
		$("#aq-sel").innerHTML = campoTitular(actual, opts);
		if (r.team) $("#aq-plan").innerHTML = tarjetaPro([(r.holder && r.holder.name) || ""].concat(gente.filter((p) => p.id !== actual).map((p) => p.name)));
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
			sel.dataset.viejo = "1"; // se pinta otra vez con lo que quedó guardado, sin quitarlo antes para que nada salte
			pintarTelefonos(true);
		};
	}

	function fila(u, d, yo) {
		const quien = (u.user === yo ? "" : esc(u.name) + " · ") + (d.by ? esc(sprintf(__("connected by %s", "dox-pos"), d.by)) + " · " : "");
		const usado = d.last_used ? sprintf(__("used %s", "dox-pos"), fecha(d.last_used)) : __("not used yet", "dox-pos");
		return '<li>' + TELEFONO + '<span><b>' + esc(d.name) + "</b><small>" + quien + esc(sprintf(__("connected %s", "dox-pos"), fecha(d.created))) + "&nbsp;· " + esc(usado) + "</small>" + (d.paused ? "<small>" + esc(__("Paused: it will work again if the missing permission is given back.", "dox-pos")) + "</small>" : "") + '</span><button type="button" class="mini" data-u="' + u.user + '" data-id="' + esc(d.uuid) + '">' + esc(__("Disconnect", "dox-pos")) + "</button></li>";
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
		const activas = TIENDAS.filter((t) => t[6]);
		// Dos zonas: el código a un lado y la gente al otro. En pantallas angostas la segunda pasa a otra pestaña.
		modal(
			'<div class="aq-top"><h3>' + esc(__("Use it on your phone", "dox-pos")) + '</h3><button type="button" class="aq-x" id="m-no" aria-label="' + esc(__("Close", "dox-pos")) + '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>' +
			'<div class="seg aq-seg"><button type="button" data-aq="code" aria-pressed="true">' + esc(__("Connect", "dox-pos")) + '</button><button type="button" data-aq="team" aria-pressed="false">' + esc(AVISO.pro ? __("Team", "dox-pos") : __("Phones", "dox-pos")) + "</button></div>" +
			'<div class="aq-lado">' +
			'<p class="aq-guia">' + esc(__("Install the app, open it and tap Scan the code.", "dox-pos")) + "</p>" +
			'<div id="aq-code" class="aq-code">' + silueta() + "</div>" +
			'<p class="aq-nota" id="aq-quien">' + esc(AVISO.pin ? frasePIN() : fraseQR(AVISO.name || "")) + "</p>" +
			(activas.length ? '<div class="aq-tiendas">' + activas.map((t) => '<a href="' + t[1] + '" target="_blank" rel="noopener"><img class="' + t[2] + "-" + AVISO.lang + '" src="' + esc(AVISO.badges + t[2] + "-" + AVISO.lang + "." + t[3]) + '" width="' + t[4] + '" height="' + t[5] + '" alt="' + t[0] + '"></a>').join("") + "</div>" : "") +
			"</div>" +
			'<div id="aq-sel"' + (!AVISO.choose && !AVISO.pin && (D.appWindow || {}).after ? ' class="aq-reserva"' : "") + ">" + (AVISO.choose ? campoTitular(AVISO.holder, AVISO.holder ? "<option>" + esc(AVISO.holder) + "</option>" : "", true) : "") + "</div>" +
			'<div class="aq-gente"><div id="aq-plan">' + tarjetaPro([AVISO.holder || ""]) + "</div>" +
			'<div id="aq-tels" class="aq-tels">' + huecoTelefonos() + "</div>" +
			'<p class="mp aq-dir">' + esc(sprintf(__("Already on the phone? Open the app and type the address of your shop: %s", "dox-pos"), location.host)) + "</p></div>",
			"aq"
		);
		const card = $("#modal-card");
		card.dataset.aq = "code";
		card.querySelectorAll(".aq-seg button").forEach((b) => {
			b.onclick = () => {
				card.dataset.aq = b.dataset.aq;
				card.querySelectorAll(".aq-seg button").forEach((o) => o.setAttribute("aria-pressed", String(o === b)));
			};
		});
		$("#m-no").onclick = () => cerrarModal();
		$("#modal-card").scrollTop = 0; // siempre se abre desde arriba
		if (vigia) vigia.disconnect();
		vigia = new MutationObserver(cerrada);
		vigia.observe($("#modal"), { attributes: true, attributeFilter: ["class", "hidden"] });
		vigia.observe($("#modal-card"), { childList: true });
		pintarTelefonos(true);
	}

	const b = $("#app-qr");
	if (b) b.addEventListener("click", abrir);
})();
