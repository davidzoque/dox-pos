/**
 * "Úsala en tu teléfono": todo lo de la app de Dox POS vive en esta ventana, no en los ajustes.
 *
 * - Dos pasos a la izquierda: bajar la app (un QR que se lee con la cámara y las insignias) y conectarla. Se abre
 *   en el primero si no hay teléfonos conectados. En el navegador de un teléfono no hay QR que valga, porque está
 *   en la misma pantalla: sale el botón de su tienda y la dirección para escribirla en la app.
 * - La invitación: una ventana al abrir la caja, una vez por persona (AVISO.invite; se apunta en POST /notices/app).
 * - El QR que conecta un teléfono. El código lo crea el servidor (POST /app/code), vale una vez y
 *   caduca a los 2 minutos: la ventana lo renueva sola dos veces y luego pide un toque, y al cerrarla
 *   se anula (DELETE /app/code). Con el código fuera de la vista (otro paso, otra pestaña) no se hace ninguno. Se dibuja aquí mismo con qrcode-generator; no se manda a ningún sitio.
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
		["Google Play", "https://play.google.com/store/apps/details?id=com.doxstudio.doxpos", "google-play", "png", 646, 250, true],
	];
	const TELEFONO = '<svg class="aq-tel" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M11 18.5h2"/></svg>';
	// El teléfono en el que está abierta la caja, si lo es. Una tableta cuenta como caja: la app va en otro aparato.
	const ESTE = /iPhone|iPod/.test(navigator.userAgent) ? "app-store" : /Android.+Mobile/.test(navigator.userAgent) ? "google-play" : "";
	const FLECHA = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
	const BOLSA = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8h12l1 12H5L6 8Z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>';
	let paso = 1; // 1: bajar la app; 2: conectarla
	let otro = false; // en un teléfono, el código solo se hace si van a conectar otro
	let sabe = false; // ya contestó app/devices: se sabe qué QR toca
	let mal = false; // app/devices falló: al volver al paso 2 se pregunta otra vez
	let direccion = ""; // caja con PIN: el QR de la dirección
	let timer = 0;
	let espero = 0; // para quién es el código: si otra caja cambió de titular, el servidor dice que no en vez de dar el de otra persona
	const pedirSuyo = () => post("app/code", { user: espero });
	let pedir = pedirSuyo; // de dónde sale el código; un añadido puede pedirlo a otra ruta
	let pedido = 0; // número de la última petición de código: las respuestas anteriores se descartan
	let renovadas = 0;
	let hasta = 0; // cuándo caduca el que se ve; 0 si no hay ninguno
	let falta = false; // caducó fuera de la vista: al volver se hace otro
	let pidio = false; // esta ventana pidió algún código: hay que anularlo
	let cambio = Promise.resolve(); // el cambio de titular que se está guardando: nadie pregunta por los teléfonos hasta que acabe
	let consulta = 0; // la última pregunta por los teléfonos: las respuestas anteriores se descartan
	let tienda = ""; // la del paso 1
	let cola = Promise.resolve(); // de una en una: un código nuevo anula el anterior, el orden importa
	let vigia = null; // avisa de que la ventana se cerró

	function svg(text, alt) {
		const qr = window.qrcode(0, "M");
		qr.addData(text);
		qr.make();
		return qr.createSvgTag({ cellSize: 6, margin: 24, scalable: true, alt: alt || __("QR code to connect the app", "dox-pos") });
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
		soltar();
		if (vigia) vigia.disconnect();
		vigia = null;
	}

	// Quita el código de la pantalla y lo anula: ni se renueva ni vale lo que esté en camino.
	function soltar() {
		clearTimeout(timer);
		pedido++;
		hasta = 0;
		falta = false;
		if (abierta()) $("#aq-code").innerHTML = silueta();
		if (pidio) cola = cola.then(anular);
		pidio = false;
	}

	// Solo se hacen códigos con el segundo paso a la vista.
	const conCodigo = () => abierta() && paso === 2 && (!ESTE || otro);

	// Y además a la vista: en una pantalla angosta puede estar puesta la pestaña de los teléfonos.
	const aLaVista = () => conCodigo() && !document.hidden && $("#aq-code").getClientRects().length > 0;

	// Al volver a la vista: si el código caducó mientras tanto (o el equipo durmió), otro.
	function repasar() {
		if (!aLaVista()) return;
		if (falta && sabe) {
			renovadas++; // cuenta como una renovación
			pintarQR(true);
		}
		else if (hasta && Date.now() >= hasta) vencido();
	}

	function pintarCodigo() {
		if (!sabe || !conCodigo()) return;
		if (direccion) pintarDireccion(direccion);
		else pintarQR();
	}

	function pintarQR(sola, fn) {
		clearTimeout(timer);
		if (fn) pedir = fn;
		if (AVISO.pin || direccion) return; // caja con PIN: solo la dirección
		if (!sola) renovadas = 0;
		hasta = 0;
		const n = ++pedido;
		falta = !aLaVista();
		if (fn) quien("");
		if (!conCodigo()) return;
		$("#aq-code").innerHTML = silueta();
		if (falta) return;
		cola = cola.then(() => pedirQR(n));
	}

	async function pedirQR(n) {
		if (n !== pedido || !abierta()) return;
		if (!aLaVista()) { // se escondió mientras esperaba su turno
			falta = true;
			return;
		}
		const desde = Date.now(); // la vida del código se cuenta desde que se pide, no desde que llega
		pidio = true;
		try {
			const r = await pedir();
			if (n !== pedido || !abierta()) return;
			// Se renueva un poco antes de caducar, para que nunca se escanee uno vencido.
			hasta = desde + (r.expires_in - 10) * 1000;
			if (Date.now() >= hasta) { // tardó tanto que llegó vencido
				vencido();
				return;
			}
			$("#aq-code").innerHTML = '<div class="aq-qr">' + svg(r.qr) + "</div>";
			quien(fraseQR(r.user));
			timer = setTimeout(vencido, hasta - Date.now());
		} catch (e) {
			if (n !== pedido || !abierta()) return;
			fallo(e.message);
		}
	}

	// Un añadido eligió de quién es el código: se enseña, aunque se estuviera en el paso de bajar la app.
	function deQuien(fn) {
		if (AVISO.pin || direccion || !abierta()) return;
		if (ESTE && !otro) verOtro(true);
		if (paso === 2) {
			soltar(); // el de la persona anterior
			pintarQR(false, fn);
			return;
		}
		pedir = fn;
		quien("");
		irA(2);
	}

	// En un teléfono: la dirección para este, o el código para conectar otro.
	function verOtro(si) {
		otro = si;
		$("#modal-card .aq-este").hidden = si;
		$("#modal-card .aq-otro").hidden = !si;
	}

	function fallo(texto) {
		$("#aq-code").innerHTML = '<div class="aq-fallo"><p class="login-err" role="alert">' + esc(texto) + '</p><button type="button" class="mini" id="aq-otra-vez">' + esc(__("Retry", "dox-pos")) + "</button></div>";
		quien("");
		$("#aq-otra-vez").onclick = () => {
			enfocarPaso();
			reintentar();
		};
	}

	function reintentar() {
		sabe = false; // hasta que conteste no se hace ningún código
		$("#aq-code").innerHTML = silueta();
		const t = $("#aq-titular");
		if (t) t.dataset.viejo = "1"; // puede haber cambiado en otra caja
		pintarTelefonos(true);
	}

	// El botón que se tocó puede haberse escondido: el foco se queda en el paso que se ve.
	function enfocarPaso() {
		const b = $(".aq-pasos [aria-current]") || $("#m-no");
		if (b) b.focus();
	}

	// Una ventana olvidada no debe estar enseñando códigos toda la tarde.
	function vencido() {
		if (!conCodigo()) return;
		clearTimeout(timer);
		hasta = 0;
		if (renovadas < RENOVACIONES) {
			if (!aLaVista()) {
				falta = true;
				$("#aq-code").innerHTML = silueta();
				return;
			}
			renovadas++;
			pintarQR(true);
			return;
		}
		$("#aq-code").innerHTML = '<button type="button" class="go" id="aq-otro">' + esc(__("Show a new code", "dox-pos")) + "</button>";
		quien("");
		$("#aq-otro").onclick = () => {
			enfocarPaso();
			pintarQR();
		};
	}

	// Caja con PIN: es compartida, así que aquí no se crea ningún código ni se pide ninguna contraseña.
	function pintarDireccion(texto) {
		clearTimeout(timer);
		pedido++;
		falta = false;
		$("#aq-code").innerHTML = '<div class="aq-qr">' + svg(texto) + "</div>";
		quien(frasePIN());
	}

	// primera: al abrir la ventana, la respuesta decide qué QR se pinta.
	async function pintarTelefonos(primera) {
		const box = $("#aq-tels");
		if (!box) return;
		const n = ++consulta;
		const vieja = () => n !== consulta || box !== $("#aq-tels") || !abierta();
		primera = primera || !sabe; // si deja atrás a la que abría la ventana, hace su trabajo
		await cambio;
		if (vieja()) return;
		let r;
		try {
			r = await api("app/devices");
		} catch (e) {
			if (vieja()) return; // se cerró, o ya es otra ventana
			if (!primera) {
				toast(e.message); // la lista que había sigue ahí
				return;
			}
			box.innerHTML = "";
			$("#aq-sel").className = "";
			if ($("#aq-sel .aq-espera, #aq-titular[data-viejo]")) $("#aq-sel").innerHTML = "";
			mal = true;
			if (!conCodigo()) toast(e.message); // el sitio del código no se ve
			fallo(e.message); // sin saber de quién es la caja no se hace ningún código
			return;
		}
		if (vieja()) return;
		AVISO.pin = !!r.pin;
		if (AVISO.no && !r.no) { // le dieron acceso con la caja abierta: la ventana vuelve a tener sus pasos
			AVISO.no = false;
			abrir();
			return;
		}
		if (primera) {
			const suyo = AVISO.choose && r.holder && r.holder.name;
			if (suyo) AVISO.holder = AVISO.name = suyo; // para la próxima vez que se abra
			sabe = true;
			mal = false;
			direccion = r.pin ? r.address : "";
			espero = ((r.choices || []).length && r.holder && r.holder.id) || r.me;
			pintarCodigo();
		}
		const mas = D.appWindow || {};
		const ctx = { r, sel: $("#aq-sel"), fila, desconectar, pintarQR: deQuien, repintar: () => pintarTelefonos() };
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
		if (!gente.length) return;
		const actual = (r.holder && gente.some((p) => p.id === r.holder.id) && r.holder.id) || 0;
		if ($("#aq-titular")) {
			$("#aq-titular").value = actual || ""; // siempre el mismo del código
			return;
		}
		const opts = gente.map((p) => '<option value="' + p.id + '"' + (p.id === actual ? " selected" : "") + ">" + esc(p.name) + "</option>").join("");
		$("#aq-sel").innerHTML = campoTitular(actual, opts);
		if (r.team) $("#aq-plan").innerHTML = tarjetaPro([(r.holder && r.holder.name) || ""].concat(gente.filter((p) => p.id !== actual).map((p) => p.name)));
		$("#aq-titular").onchange = async (ev) => {
			const sel = ev.target;
			sel.disabled = true;
			soltar(); // el código que se veía es de la otra persona
			sabe = false;
			quien("");
			const user = parseInt(sel.value, 10);
			cambio = cambio.then(() => post("app/holder", { user })).then((q) => toast(sprintf(__("Done. %s now uses the app.", "dox-pos"), q.holder.name)), (e) => toast(e.message));
			await cambio;
			if (sel !== $("#aq-titular") || !abierta()) return; // la ventana de ahora ya esperó a este cambio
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

	const insignia = (t) => '<a href="' + t[1] + '" target="_blank" rel="noopener"><img class="' + t[2] + "-" + AVISO.lang + '" src="' + esc(AVISO.badges + t[2] + "-" + AVISO.lang + "." + t[3]) + '" width="' + t[4] + '" height="' + t[5] + '" alt="' + t[0] + '"></a>';

	// Paso 1: bajar la app. En el computador, un QR para la cámara; en un teléfono, el botón de su tienda.
	function pasoBajar(activas) {
		const guia = '<p class="aq-guia">' + esc(__("Download the free app on your phone", "dox-pos")) + "</p>";
		const seguir = '<button type="button" class="aq-sigue" data-paso="2">' + esc(__("I already have the app", "dox-pos")) + FLECHA + "</button>";
		if (ESTE) return guia + '<div class="aq-tiendas">' + activas.filter((t) => t[2] === ESTE).map(insignia).join("") + "</div>" + seguir;
		return guia +
			'<div class="aq-marca" role="group" aria-label="' + esc(__("Your phone", "dox-pos")) + '">' + activas.map((t, i) => '<button type="button" data-tienda="' + t[2] + '" aria-pressed="' + !i + '">' + (t[2] === "app-store" ? "iPhone" : "Android") + "</button>").join("") + "</div>" +
			'<div id="aq-baja" class="aq-code"></div>' +
			'<p class="aq-nota">' + esc(__("Open the camera on your phone and point it at this code.", "dox-pos")) + "</p>" + seguir;
	}

	// Paso 2: conectarla. En un teléfono, la dirección para escribirla; el código queda para conectar otro.
	function pasoConectar() {
		const codigo = '<p class="aq-guia">' + esc(__("Open Dox POS on your phone, tap the scan button and point it at this code", "dox-pos")) + "</p>" +
			'<div id="aq-code" class="aq-code">' + silueta() + "</div>" +
			'<p class="aq-nota" id="aq-quien">' + esc(AVISO.pin ? frasePIN() : fraseQR(AVISO.name || "")) + "</p>";
		if (!ESTE) return codigo;
		return '<div class="aq-este"><p class="aq-guia">' + esc(__("Copy your store address, open Dox POS, tap “Enter my store address” and paste it", "dox-pos")) + "</p>" +
			'<button type="button" class="aq-copia" id="aq-copia"><b>' + esc(AVISO.site) + "</b><small>" + esc(__("Copy", "dox-pos")) + "</small></button>" +
			'<button type="button" class="aq-sigue" id="aq-otro-tel">' + esc(__("Connect a different phone", "dox-pos")) + "</button></div>" +
			'<div class="aq-otro" hidden>' + codigo + '<button type="button" class="aq-sigue" id="aq-este-tel">' + esc(__("Connect this phone", "dox-pos")) + "</button></div>";
	}

	function pintarBaja(id) {
		const t = TIENDAS.find((x) => x[2] === id);
		tienda = id;
		// translators: %s: App Store or Google Play.
		const alt = sprintf(__("QR code to download the app from %s", "dox-pos"), t[0]);
		$("#aq-baja").innerHTML = '<div class="aq-qr">' + svg(t[1], alt) + "</div>";
		$("#modal-card").querySelectorAll("[data-tienda]").forEach((o) => o.setAttribute("aria-pressed", String(o.dataset.tienda === id)));
	}

	function irA(n) {
		if (n === paso && n === 2 && hasta) return; // ya está a la vista: tocarlo otra vez no cambia el código que alguien escanea
		paso = n;
		const card = $("#modal-card");
		card.querySelectorAll(".aq-pasos button").forEach((o) => {
			if (+o.dataset.paso === n) o.setAttribute("aria-current", "step");
			else o.removeAttribute("aria-current");
		});
		card.querySelectorAll(".aq-paso").forEach((o) => { o.hidden = +o.dataset.n !== n; });
		if (n === 2) {
			if (mal) reintentar();
			else pintarCodigo();
			return;
		}
		soltar(); // al volver se hace otro
	}

	function abrir() {
		if (AVISO.invite) vista(); // ya la encontró: no hace falta invitar
		pedir = pedirSuyo;
		paso = 1;
		hasta = 0;
		falta = false;
		pidio = false;
		espero = 0;
		otro = false;
		sabe = false;
		mal = false;
		direccion = "";
		const activas = TIENDAS.filter((t) => t[6]);
		// Dos zonas: el código a un lado y la gente al otro. En pantallas angostas la segunda pasa a otra pestaña.
		modal(
			'<div class="aq-top"><h3>' + esc(__("Use it on your phone", "dox-pos")) + '</h3><button type="button" class="aq-x" id="m-no" aria-label="' + esc(__("Close", "dox-pos")) + '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>' +
			'<div class="seg aq-seg"><button type="button" data-aq="code" aria-pressed="true">' + esc(__("The app", "dox-pos")) + '</button><button type="button" data-aq="team" aria-pressed="false">' + esc(AVISO.pro ? __("Team", "dox-pos") : __("Phones", "dox-pos")) + "</button></div>" +
			'<div class="aq-lado">' +
			'<div class="aq-pasos"><button type="button" data-paso="1"><i aria-hidden="true">1</i>' + esc(__("Download", "dox-pos")) + '</button><button type="button" data-paso="2"><i aria-hidden="true">2</i>' + esc(__("Connect", "dox-pos")) + "</button></div>" +
			'<div class="aq-paso" data-n="1">' + pasoBajar(activas) + "</div>" +
			'<div class="aq-paso" data-n="2" hidden>' + pasoConectar() + "</div>" +
			(ESTE ? "" : '<div class="aq-tiendas">' + activas.map(insignia).join("") + "</div>") + // en los dos pasos: con un teléfono ya conectado se abre en el segundo
			"</div>" +
			'<div id="aq-sel"' + (!AVISO.choose && !AVISO.pin && (D.appWindow || {}).after ? ' class="aq-reserva"' : "") + ">" + (AVISO.choose ? campoTitular(AVISO.holder, AVISO.holder ? "<option>" + esc(AVISO.holder) + "</option>" : "", true) : "") + "</div>" +
			'<div class="aq-gente"><div id="aq-plan">' + tarjetaPro([AVISO.holder || ""]) + "</div>" +
			'<div id="aq-tels" class="aq-tels">' + huecoTelefonos() + "</div>" +
			(ESTE ? "" : '<p class="mp aq-dir">' + esc(sprintf(__("Already on the phone? Open the app and type the address of your shop: %s", "dox-pos"), AVISO.site)) + "</p>") + "</div>",
			"aq"
		);
		const card = $("#modal-card");
		card.dataset.aq = "code";
		card.querySelectorAll(".aq-seg button").forEach((b) => {
			b.onclick = () => {
				card.dataset.aq = b.dataset.aq;
				card.querySelectorAll(".aq-seg button").forEach((o) => o.setAttribute("aria-pressed", String(o === b)));
				repasar();
			};
		});
		card.querySelectorAll("button[data-paso]").forEach((b) => {
			b.onclick = () => {
				irA(+b.dataset.paso);
				enfocarPaso();
			};
		});
		card.querySelectorAll("[data-tienda]").forEach((b) => { b.onclick = () => pintarBaja(b.dataset.tienda); });
		if (ESTE) {
			$("#aq-copia").onclick = () => {
				const b = $("#aq-copia small");
				const dir = $("#aq-copia b");
				const listo = () => { b.textContent = __("Copied", "dox-pos"); };
				// Sin permiso para copiar: queda seleccionada para copiarla a mano.
				const aMano = () => {
					b.textContent = __("Copy", "dox-pos");
					if (dir.isConnected) window.getSelection().selectAllChildren(dir);
				};
				if (navigator.clipboard) navigator.clipboard.writeText(AVISO.site).then(listo, aMano);
				else aMano();
			};
			const deOtro = (si) => {
				verOtro(si);
				enfocarPaso();
				if (si && mal) reintentar();
				else if (si) pintarCodigo();
				else soltar();
			};
			$("#aq-otro-tel").onclick = () => deOtro(true);
			$("#aq-este-tel").onclick = () => deOtro(false);
		} else pintarBaja((activas.find((t) => t[2] === tienda) || activas[0])[2]);
		$("#m-no").onclick = () => cerrarModal();
		if (AVISO.no) { // no puede conectar: sin pasos, el servidor dice por qué donde iría el código
			card.querySelectorAll(".aq-pasos, .aq-lado > .aq-tiendas, .aq-lado .aq-guia, .aq-dir, #aq-este-tel").forEach((o) => o.remove());
			if (ESTE) verOtro(true);
			quien("");
		}
		irA(AVISO.phones || AVISO.no ? 2 : 1);
		$("#modal-card").scrollTop = 0; // siempre se abre desde arriba
		if (vigia) vigia.disconnect();
		vigia = new MutationObserver(cerrada);
		vigia.observe($("#modal"), { attributes: true, attributeFilter: ["class", "hidden"] });
		vigia.observe($("#modal-card"), { childList: true });
		pintarTelefonos(true);
	}

	// La invitación: una vez por persona, al abrir la caja. Con verla basta: no vuelve a salir sola.
	let tocada = false; // ya empezaron a trabajar: no se les pone una ventana delante
	function vista() {
		AVISO.invite = false;
		post("notices/app", {}).catch(() => {}); // sin conexión sale otra vez, no pasa nada
	}
	const TOQUES = ["pointerdown", "keydown"];
	const tocar = () => { tocada = true; };
	function invitar() {
		TOQUES.forEach((t) => document.removeEventListener(t, tocar, true));
		const m = $("#modal");
		if (tocada || !m || !m.hidden || document.hidden) return; // o hay otra ventana (una venta por recuperar): la próxima vez que se abra la caja
		modal(
			'<div class="ai-arte" aria-hidden="true"><div class="ai-tel"><span class="ai-isla"></span><div class="ai-aviso">' + BOLSA + "<span><b>" + esc(__("New sale", "dox-pos")) + "</b><small>" + esc(__("Just now", "dox-pos")) + "</small></span></div><i></i><i></i><i></i></div></div>" +
			'<h3 id="ai-t" tabindex="-1">' + esc(__("Dox POS is now on your phone too", "dox-pos")) + "</h3>" +
			'<p class="mp">' + esc(__("Download the free app for iPhone or Android to sell, check your orders and get an alert with every sale.", "dox-pos")) + "</p>" +
			'<div class="mbtn"><button type="button" class="go" id="ai-si">' + esc(__("Get the app", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Not now", "dox-pos")) + "</button></div>" +
			'<p class="mp ai-pie">' + esc(__("You can open this later with the App button, at the top right.", "dox-pos")) + "</p>",
			"ai"
		);
		$("#ai-t").focus(); // en el título y no en un botón: el Enter de un lector de códigos no la cierra sin que la vean
		vista();
		$("#ai-si").onclick = abrir;
		$("#m-no").onclick = () => cerrarModal();
	}

	const b = $("#app-qr");
	if (b) b.addEventListener("click", abrir);
	// La caja arranca en un script posterior (dox-pos-start): se espera a que termine para saber si abrió otra ventana.
	if (b && AVISO.invite) {
		TOQUES.forEach((t) => document.addEventListener(t, tocar, true));
		setTimeout(invitar, 600);
	}
	document.addEventListener("visibilitychange", repasar);
})();
