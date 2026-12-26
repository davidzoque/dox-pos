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
	const TIENDAS = [
		["App Store", "https://apps.apple.com/app/id6851744344", '<path fill="currentColor" d="M12.152 6.896c-.948 0-2.415-1.078-3.96-1.04-2.04.027-3.91 1.183-4.961 3.014-2.117 3.675-.546 9.103 1.519 12.09 1.013 1.454 2.208 3.09 3.792 3.039 1.52-.065 2.09-.987 3.935-.987 1.831 0 2.35.987 3.96.948 1.637-.026 2.676-1.48 3.676-2.948 1.156-1.688 1.636-3.325 1.662-3.415-.039-.013-3.182-1.221-3.22-4.857-.026-3.04 2.48-4.494 2.597-4.559-1.429-2.09-3.623-2.324-4.39-2.376-2-.156-3.675 1.09-4.61 1.09zM15.53 3.83c.843-1.012 1.4-2.427 1.245-3.83-1.207.052-2.662.805-3.532 1.818-.78.896-1.454 2.338-1.273 3.714 1.338.104 2.715-.688 3.559-1.701"/>', "0 0 24 24"],
		["Google Play", "https://play.google.com/store/apps/details?id=com.doxstudio.doxpos", '<path fill="#EA4335" d="M325.3 234.3 104.6 13l280.8 161.2z"/><path fill="#4285F4" d="M47 0C34 6.8 25.3 19.2 25.3 35.3v441.3c0 16.1 8.7 28.5 21.7 35.3l256.6-256z"/><path fill="#FBBC04" d="m472.2 225.6-58.9-34.1-65.7 64.5 65.7 64.5 60.1-34.1c18-14.3 18-46.5-1.2-60.8z"/><path fill="#34A853" d="m104.6 499 280.8-161.2-60.1-60.1z"/>', "0 0 512 512"],
	];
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
		if (mas.after) mas.after(box, ctx);
		AVISO.phones = filas.length; // la próxima vez que se abra
	}

	function lista(filas) {
		return filas.length ? "<h4>" + esc(__("Connected phones", "dox-pos")) + '</h4><ul class="aq-lista">' + filas.join("") + '</ul><p class="mp">' + esc(__("Signing out of sessions does not disconnect phones: use Disconnect.", "dox-pos")) + "</p>" : "";
	}

	// El hueco de la lista: tantas filas como teléfonos había, con un texto de largo parecido que se ve como barras grises.
	function huecoTelefonos() {
		const ahora = Date.now() / 1000;
		const f = fila({ user: 0, name: "" }, { uuid: "", name: "iPhone", created: ahora, last_used: ahora }, 0);
		return AVISO.phones ? '<div class="aq-espera" aria-hidden="true">' + lista(Array(AVISO.phones).fill(f)) + "</div>" : "";
	}

	// El campo de "Quién usa la app". En espera (al abrir, sin respuesta todavía) va apagado y con el nombre que ya se sabe.
	function campoTitular(actual, opts, equipo, espera) {
		return '<div class="field' + (espera ? " aq-espera" : "") + '"><label for="aq-titular">' + esc(__("Who uses the app", "dox-pos")) + "</label><select" + (espera ? " disabled" : ' id="aq-titular"') + ">" +
			(actual ? "" : '<option value="" selected disabled>' + esc(__("Choose a person", "dox-pos")) + "</option>") + opts + "</select>" +
			'<p class="mp">' + esc(actual ? __("If you change the person, the previous one's phone is disconnected.", "dox-pos") : "") + " " + esc(__("Connecting another phone disconnects the previous one.", "dox-pos")) + "</p>" +
			(equipo ? '<p class="mp">' + esc(__("One person uses the app here. With Dox POS Pro the whole team can, each with their own user.", "dox-pos")) + "</p>" : "") +
			"</div>";
	}

	// "Quién usa la app": sin nadie elegido, el código es el de quien administra.
	function pintarTitular(r) {
		const gente = r.choices || [];
		if (!gente.length || $("#aq-titular")) return;
		const actual = (r.holder && r.holder.id) || 0;
		const opts = gente.map((p) => '<option value="' + p.id + '"' + (p.id === actual ? " selected" : "") + ">" + esc(p.name) + "</option>").join("");
		$("#aq-sel").innerHTML = campoTitular(actual, opts, r.team);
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
			"<li>" + esc(__("Install the Dox POS app from the App Store or Google Play.", "dox-pos")) +
			'<span class="aq-tiendas">' + TIENDAS.map((t) => '<a href="' + t[1] + '" target="_blank" rel="noopener"><svg viewBox="' + t[3] + '" aria-hidden="true">' + t[2] + "</svg>" + t[0] + "</a>").join("") + "</span></li>" +
			"<li>" + esc(__("Open it and tap Scan the code.", "dox-pos")) + "</li>" +
			"<li>" + esc(__("Point the camera at this code.", "dox-pos")) + "</li>" +
			"</ol>" +
			'<div id="aq-sel">' + (AVISO.choose ? campoTitular(AVISO.holder, AVISO.holder ? "<option>" + esc(AVISO.holder) + "</option>" : "", false, true) : "") + "</div>" +
			'<div id="aq-code" class="aq-code">' + silueta() + "</div>" +
			'<p class="mp" id="aq-quien">' + esc(AVISO.pin ? frasePIN() : fraseQR(AVISO.name || "")) + "</p>" +
			'<p class="mp">' + esc(sprintf(__("Already on the phone? Open the app and type the address of your shop: %s", "dox-pos"), location.host)) + "</p>" +
			'<div id="aq-tels" class="aq-tels">' + huecoTelefonos() + "</div>" +
			'<div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>",
			"aq"
		);
		$("#m-no").onclick = () => cerrarModal();
		$("#modal-card").scrollTop = 0; // el foco va a "Cerrar", que está abajo: en el celular dejaba fuera el primer paso
		if (vigia) vigia.disconnect();
		vigia = new MutationObserver(cerrada);
		vigia.observe($("#modal"), { attributes: true, attributeFilter: ["class", "hidden"] });
		vigia.observe($("#modal-card"), { childList: true });
		pintarTelefonos(true);
	}

	const b = $("#app-qr");
	if (b) b.addEventListener("click", abrir);
})();
