/* Dox POS: la caja. Habla con /wp-json/dox-pos/v1/ y todo lo que guarda lo guarda WooCommerce. */
(function () {
	"use strict";

	// Los textos salen del sistema de traducción de WordPress (wp.i18n). Sin él (un optimizador que
	// lo tire, por ejemplo), la caja sigue funcionando en inglés en vez de quedarse en blanco.
	const i18n = (window.wp && window.wp.i18n) || {};
	const __ = i18n.__ || ((s) => s);
	const _n = i18n._n || ((s, p, n) => (n === 1 ? s : p));
	const sprintf = i18n.sprintf || ((s) => s);

	const cfg = window.DOX_POS || {};
	const $ = (s) => document.querySelector(s);
	const esc = (s) => String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/"/g, "&quot;");
	const cssEsc = (s) => (window.CSS && typeof window.CSS.escape === "function" ? window.CSS.escape(String(s)) : String(s).replace(/["\\]/g, "\\$&"));

	// Por dónde se le escribe a la clienta: WhatsApp, o mensaje de texto donde no se usa (Ajustes > Ventas).
	// Cada texto va entero en las dos versiones, para que quien traduzca vea la frase completa.
	const SMS = cfg.messaging === "sms";
	const MSG = {
		name: cfg.messaging_name || "WhatsApp",
		open: SMS ? __("Open Messages", "dox-pos") : __("Open WhatsApp", "dox-pos"),
		tell: SMS ? __("Text them", "dox-pos") : __("Tell them on WhatsApp", "dox-pos"),
		also: SMS ? __("If you want, text them too: the message already carries the tracking number.", "dox-pos") : __("If you want, tell them on WhatsApp too: the message already carries the tracking number.", "dox-pos"),
		hold: SMS ? __("The product is already reserved. Messages opens with the text written: you only have to send it.", "dox-pos") : __("The product is already reserved. WhatsApp opens with the message written: you only have to send it.", "dox-pos"),
		recorded: SMS ? __("Layaway recorded: order #%s. The message button is in Orders.", "dox-pos") : __("Layaway recorded: order #%s. The WhatsApp button is in Orders.", "dox-pos"),
		noEmail: SMS ? __("No email address: when you mark it as shipped, the text message with the tracking number is ready for you.", "dox-pos") : __("No email address: when you mark it as shipped, the WhatsApp message with the tracking number is ready for you.", "dox-pos"),
	};

	// Los canales y las formas de pago vienen de los ajustes (WooCommerce > Dox POS).
	const IDIOMAS = cfg.customer_langs || []; // Los de la tienda, si tiene dos o más.
	const CANALES = (cfg.channels && cfg.channels.length) ? cfg.channels : [{ name: "WhatsApp", pickup: false }];
	const PAGOS = (cfg.payments && cfg.payments.length) ? cfg.payments.map((p) => [p.key, p.title]) : [["transferencia", __("Bank transfer", "dox-pos")]];
	const pagoInicial = PAGOS.some((p) => p[0] === cfg.default_payment) ? cfg.default_payment : PAGOS[0][0];

	// Un importe con el formato de la tienda ($189.000, 189.000 $, etc.).
	const M = Object.assign({ symbol: "$", pos: "left", thousand: ".", decimal: ",", decimals: 0 }, cfg.money || {});
	// Otras monedas, para pedidos viejos o de otra zona (cfg.currencies: {COP: {symbol, pos...}}), y la base de la tienda
	// (cfg.money_base): el formulario de producto edita el precio normal en ella. Sin añadidos, todo esto es M.
	const MONEDAS = cfg.currencies || {};
	const MB = Object.assign({}, M, cfg.money_base || {});
	let _mon = null; // La moneda con que se pinta ahora un pedido (enMoneda): "" la de la caja; null, ninguna fijada.
	let _monModal = ""; // La del pedido del modal abierto: lo que se escribe o se recalcula dentro sigue en ella (modal(), cerrarModal()).
	const monActual = () => (_mon !== null ? _mon : _monModal);
	const formatoDe = (cur) => (cur && MONEDAS[cur] ? Object.assign({}, M, MONEDAS[cur]) : M);
	function dineroF(n, m) {
		const v = Number(n) || 0;
		const parts = Math.abs(v).toFixed(m.decimals).split(".");
		let s = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, m.thousand);
		if (parts[1]) s += m.decimal + parts[1];
		const con = { left: m.symbol + s, right: s + m.symbol, left_space: m.symbol + " " + s, right_space: s + " " + m.symbol };
		return (v < 0 ? "\u2212" : "") + (con[m.pos] || con.left);
	}
	// Un importe de un pedido de otra moneda que la de la caja lleva su código al lado ("$39.00 USD"): con "$" en las dos, solo
	// los decimales las distinguirían. Las tiendas de una sola moneda no tienen pedidos así: no cambia nada.
	const CAJA = String(cfg.currency || "").toUpperCase();
	const BASE_CUR = String(cfg.base_currency || "").toUpperCase();
	const dinero = (n, cur) => {
		const c = cur === undefined ? monActual() : cur;
		const t = dineroF(n, formatoDe(c));
		return c && String(c).toUpperCase() !== CAJA ? t + " " + String(c).toUpperCase() : t;
	};
	const dineroB = (n) => dineroF(n, MB);
	const dineroBase = (n) => {
		const t = dineroF(n, MB);
		return BASE_CUR && CAJA && BASE_CUR !== CAJA ? t + " " + BASE_CUR : t;
	};
	// Pinta con la moneda de un pedido (el de otra zona o el de antes de elegir zona) lo que haga fn, y vuelve a la de la caja.
	function enMoneda(cur, fn) {
		const antes = _mon;
		_mon = cur || "";
		try { return fn(); } finally { _mon = antes; }
	}
	// Un importe tal como se escribe con el formato de la tienda ("189.000", "1.234,50", "12.50"): el separador de miles se quita,
	// el decimal se respeta y se redondea a los decimales de la tienda (con cero decimales, "189.000" son ciento ochenta y nueve mil).
	const numF = (m) => (s) => {
		let t = String(s == null ? "" : s).trim();
		if (m.thousand) t = t.split(m.thousand).join("");
		if (m.decimals > 0 && m.decimal && m.decimal !== ".") t = t.replace(m.decimal, ".");
		else if (m.decimals === 0) t = t.replace(/[.,]/g, "");
		const v = parseFloat(t.replace(/[^\d.]/g, ""));
		if (isNaN(v)) return 0;
		const p = Math.pow(10, m.decimals);
		return Math.round(v * p) / p;
	};
	const num = (s) => numF(formatoDe(monActual()))(s); // En un modal de un pedido de otra moneda, la de ese pedido.
	// Unidades: solo dígitos (para campos editables). uds0 conserva el signo para instantáneas de inventario negativo (backorders).
	const uds = (s) => parseInt(String(s == null ? "" : s).replace(/\D/g, ""), 10) || 0;
	const uds0 = (s) => { const n = parseInt(String(s == null ? "" : s).trim(), 10); return Number.isFinite(n) ? n : 0; };
	// Un importe redondeado a los decimales de la tienda.
	const redondearF = (m) => (v) => { const p = Math.pow(10, m.decimals); return Math.round((Number(v) || 0) * p) / p; };
	const redondear = (v) => redondearF(formatoDe(monActual()))(v);
	// Un número con el separador de miles de la tienda mientras se escribe, para que se vean los ceros; con decimales, los que haya.
	const milesF = (m) => (v) => {
		const n = Number(v) || 0;
		if (!n) return "";
		const parts = Math.abs(n).toFixed(m.decimals).split(".");
		let s = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, m.thousand);
		if (parts[1]) { const d = parts[1].replace(/0+$/, ""); if (d) s += m.decimal + d; }
		return (n < 0 ? "-" : "") + s;
	};
	const miles = (v) => milesF(formatoDe(monActual()))(v);
	// Lo mismo en la moneda base: los campos de precio normal y de costo del formulario de producto.
	const numB = numF(MB), redondearB = redondearF(MB), milesB = milesF(MB);
	// El teclado de los importes en los campos que se pintan desde aquí: con decimales, el que trae la coma.
	const imDe = (m) => (m.decimals > 0 ? "decimal" : "numeric");
	const IM = imDe(M);
	const IMB = MB.decimals > 0 ? "decimal" : "numeric"; // El de los costos, que van en la moneda base.

	const st = {
		tab: "vender",
		pane: "buscar",
		canal: CANALES[0].name,
		lang: IDIOMAS.length ? IDIOMAS[0].locale : "", // En qué idioma se le escribe a la clienta.
		pago: pagoInicial,
		partes: null,                             // el pago repartido: [{key, v, m}] (m: escrito a mano; el que no, se completa solo). null: una sola forma de pago
		lineas: [],                               // el pedido: [{vid, n}]
		libres: [],                               // lo que se vende sin producto: [{name, price, n, image, url}] (image: la foto subida, si tiene)
		abono: null,                              // un abono al saldo a favor: {name, amount}
		otras: [],                                // el saldo de esa clienta en otras monedas (solo informa): [{currency, balance, label}]
		saldo: null,                              // el saldo de la clienta del teléfono escrito: {key, name, balance}
		usar: 0,                                  // cuánto de ese saldo paga esta venta
		usarTodo: false,                          // true si pidió cubrir todo lo posible con saldo (se ajusta al llegar el impuesto)
		tax: 0,                                   // impuesto cotizado en tiendas con precios sin impuesto (cfg.tax_extra)
		taxKey: "",                               // huella de la última cotización de impuesto aplicada
		taxReq: "",                               // huella de la cotización en curso/programada
		taxPend: false,                           // true mientras se cotiza el impuesto
		entrada: [],                              // lo que llegó: [{vid, n}]
		res: { venta: [], entrada: [] },          // últimos resultados de cada pestaña
		abierto: { venta: null, entrada: null },  // producto desplegado en cada pestaña
		top: null,                                // lo más vendido, para Vender antes de buscar
		topAt: 0,                                 // cuándo se pidió
		topOn: false,                             // ¿la lista de Vender enseña eso ahora?
		cat: { items: [], page: 0, more: true, loading: false, at: 0, total: 0 }, // el catálogo de la A a la Z, para Inventario antes de buscar
		catOn: false,                             // ¿la lista de Inventario enseña eso ahora?
		vars: {},                                 // id de variación -> {v, p}
		rates: [],                                // opciones de envío que dio la tienda
		sinTarifa: false,                         // se preguntó por ese destino y la tienda no cobra nada ahí
		rate: null,                               // la elegida
		pedidos: [],
		pedEstado: "",                            // filtro de estado activo en Pedidos ("" = todos)
		pedCounts: null,                          // conteos reales del servidor por estado abierto
		entradas: [],
		ocupado: false,                           // mientras se guarda algo
		preparando: false,                        // mientras se cotiza el impuesto justo antes de enviar
		sincronizando: false,                     // mientras se vacía la cola sin señal
		flash: null,                              // la línea recién agregada, para iluminarla
	};
	// Si hay red de verdad, según la última petición real (no navigator.onLine: en algunos Chrome de Windows dice
	// false con la red funcionando). Solo pasa a false cuando una petición falla por la red, y vuelve a true con
	// cualquier respuesta del servidor.
	let conectado = true;
	function marcarRed(ok) {
		if (conectado === ok) return;
		conectado = ok;
		if (typeof pintarCola === "function") pintarCola();
	}
	// Los avisos de "necesita conexión": solo cuando una petición real acaba de fallar por la red. Mientras tanto
	// se comprueba la red por detrás, para que el siguiente toque ya encuentre el estado al día.
	function sinRed() {
		if (conectado) return false;
		ping();
		return true;
	}
	// Una comprobación barata y real de la red: pide /ping con un tope de 5 segundos y sin caché. Cualquier
	// respuesta del servidor (aunque sea un error) prueba que hay red; solo un fallo de red o el tope dicen que no.
	async function ping() {
		const ctrl = new AbortController();
		const t = setTimeout(() => ctrl.abort(), 5000);
		const extra = window.DoxPOS && typeof window.DoxPOS.cabeceras === "function" ? window.DoxPOS.cabeceras() : {};
		try {
			await fetch(restUrl("ping"), { credentials: "same-origin", cache: "no-store", signal: ctrl.signal, headers: Object.assign({ "X-WP-Nonce": cfg.nonce, Accept: "application/json" }, extra) });
			marcarRed(true);
			return true;
		} catch (e) {
			marcarRed(false);
			return false;
		} finally {
			clearTimeout(t);
		}
	}
	// El canal elegido se entrega en mano: sin ciudad ni envío.
	function sinEnvio() {
		const c = CANALES.find((x) => x.name === st.canal);
		return !!(c && c.pickup);
	}

	// ---------- API ----------
	// Con los enlaces permanentes en "Simple" la base ya trae su "?" (index.php?rest_route=..., index.php?dox_pos=1): lo que se le suma va con "&".
	const addQuery = (base, tail) => base + (base.includes("?") ? tail.replace("?", "&") : tail);
	// La dirección de una ruta de la API. Si la base trae parámetros (también el idioma, que lo ponen algunos plugins), la ruta va en su sitio y no detrás de ellos.
	function restUrl(path) {
		if (!cfg.rest.includes("?")) return cfg.rest + path;
		const u = new URL(cfg.rest, location.href), cut = path.indexOf("?");
		const route = cut < 0 ? path : path.slice(0, cut);
		if (u.searchParams.has("rest_route")) u.searchParams.set("rest_route", u.searchParams.get("rest_route") + route);
		else u.pathname += route;
		return u.href + (cut < 0 ? "" : "&" + path.slice(cut + 1));
	}
	// Sin tope, una petición colgada dejaría la caja ocupada para siempre: las que no traen su propia señal de
	// aborto (la búsqueda sí la trae) se cortan a los 40 segundos y cuentan como fallo de red (err.red).
	async function api(path, opts) {
		if (opts && opts.signal) return apiCall(path, opts, null);
		const ctrl = new AbortController();
		let vencio = false;
		const t = setTimeout(() => { vencio = true; ctrl.abort(); }, 40000);
		try {
			return await apiCall(path, Object.assign({}, opts, { signal: ctrl.signal }), () => vencio);
		} finally {
			clearTimeout(t);
		}
	}
	async function apiCall(path, opts, vencio) {
		const o = Object.assign({ credentials: "same-origin" }, opts || {});
		// Los añadidos pueden mandar sus cabeceras en cada llamada (el Pro: la caja del equipo y el cajero del PIN).
		const extra = window.DoxPOS && typeof window.DoxPOS.cabeceras === "function" ? window.DoxPOS.cabeceras() : {};
		const baseH = { "X-WP-Nonce": cfg.nonce, Accept: "application/json" };
		if (cfg.locale) baseH["X-Dox-Locale"] = cfg.locale;
		o.headers = Object.assign(baseH, extra, o.headers || {});
		let r;
		try {
			r = await fetch(restUrl(path), o);
		} catch (e) {
			if (e.name === "AbortError" && !(vencio && vencio())) throw e; // el aborto de quien lo pidió (la búsqueda) pasa tal cual
			marcarRed(false);
			const err = new Error(__("No signal", "dox-pos")); // fetch solo falla así cuando no hay red
			err.red = true;
			throw err;
		}
		marcarRed(true); // Cualquier respuesta, aunque sea un error, prueba que hay red.
		if (r.status === 401 || r.status === 403) {
			let j = null;
			try { j = await r.clone().json(); } catch (e) { /* sin cuerpo */ }
			// Un cajero de mostrador que pide algo de fuera del Mostrador: se le dice, sin cerrar la sesión.
			// Con la sesión viva pero sin permiso para eso (el cajero que pide algo de quien administra, el de
			// mostrador fuera del Mostrador): se dice, y la caja sigue como estaba, sin recargar ni perder la venta a medias.
			if (r.status === 403 && j && j.message && (/^dox_pos_/.test(j.code || "") || j.code === "rest_forbidden")) { const err = new Error(j.message); err.status = r.status; throw err; }
			sesionCaducada();
			throw new Error("sesion");
		}
		if (!r.ok) {
			let j = null;
			try { j = await r.json(); } catch (e) { /* sin cuerpo */ }
			const err = new Error(j && j.message ? j.message : sprintf(__("Could not reach the store (%s).", "dox-pos"), r.status));
			err.status = r.status;
			if (!j) err.sinJson = true; // un 502/52x de Cloudflare o del servidor: HTML, no una respuesta de la tienda
			if (j && j.code) err.code = j.code; // por ejemplo dox_pos_factura_repetida
			if (j && j.data) err.data = j.data; // lo que acompaña al error (el atributo parecido, por ejemplo)
			throw err;
		}
		// Con la red probada y algo guardado en el teléfono, se aprovecha para mandarlo (salvo si está pausado esperando PIN).
		if (!st.sincronizando && !st.pinPausa && leerCola().length) setTimeout(vaciarCola, 0);
		try {
			return await r.json();
		} catch (e) {
			// Un 200 que no es JSON (una página intermedia): no es una respuesta de la tienda.
			const err = new Error(sprintf(__("Could not reach the store (%s).", "dox-pos"), r.status));
			err.status = r.status;
			err.sinJson = true;
			throw err;
		}
	}
	const post = (path, body) => api(path, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body || {}) });
	function sesionCaducada() {
		toast(__("Your session expired. Please sign in again.", "dox-pos"));
		setTimeout(() => location.reload(), 1800);
	}

	// ---------- búsqueda ----------
	const pendientes = { venta: {}, entrada: {} }; // {timer, ctrl} por pestaña
	const inputDe = (modo) => (modo === "venta" ? $("#q") : $("#q2"));
	const listaDe = (modo) => (modo === "venta" ? $("#res") : $("#res2"));

	// Espera un momento a que termine de escribir antes de preguntar al servidor.
	function programar(modo) {
		clearTimeout(pendientes[modo].timer);
		pendientes[modo].timer = setTimeout(() => buscar(modo), 250);
	}
	async function buscar(modo) {
		const q = inputDe(modo).value.trim();
		const ul = listaDe(modo);
		const p = pendientes[modo];
		if (p.ctrl) p.ctrl.abort();
		if (q.length < 2) {
			st.res[modo] = [];
			if (modo === "venta") { mostrarTop(); return; } // Sin buscar nada: lo más vendido.
			mostrarCatalogo(); // En Inventario, el catálogo de la A a la Z.
			return;
			ul.innerHTML = vacio(__("Type two letters of the name, or the SKU.", "dox-pos"));
			return;
		}
		p.ctrl = new AbortController();
		if (!st.res[modo].length) ul.innerHTML = vacio(__("Searching\u2026", "dox-pos"));
		try {
			const data = await api("search?q=" + encodeURIComponent(q), { signal: p.ctrl.signal });
			data.items.forEach((prod) => prod.variations.forEach((v) => { st.vars[v.id] = { v: v, p: prod }; }));
			st.res[modo] = data.items;
			if (modo === "venta") st.topOn = false; else st.catOn = false;
			if (data.items.length === 1) st.abierto[modo] = data.items[0].id; // si hay uno solo, se abre
			else if (!data.items.some((x) => x.id === st.abierto[modo])) st.abierto[modo] = null;
			pintarResultados(modo);
			pintarLineas($("#lineas"), st.lineas, "venta");
			pintarLineas($("#lineas2"), st.entrada, "entrada");
		} catch (e) {
			if (e.name === "AbortError" || e.message === "sesion") return;
			ul.innerHTML = vacio(__("The search failed. Check the connection and try again.", "dox-pos"));
		}
	}
	// Lo más vendido en los últimos treinta días, para que Vender no salga vacío antes de buscar.
	// Se pide de nuevo al minuto, o después de una venta, para que las existencias estén al día.
	async function mostrarTop() {
		if (!st.top || Date.now() - st.topAt > 60000) {
			try {
				const d = await api("top");
				st.top = d.items || [];
				st.topAt = Date.now();
			} catch (e) {
				if (e.message === "sesion") return;
				st.top = st.top || [];
			}
		}
		if (inputDe("venta").value.trim().length >= 2) return; // Ya está escribiendo: manda la búsqueda.
		st.top.forEach((prod) => prod.variations.forEach((v) => { st.vars[v.id] = { v: v, p: prod }; }));
		st.res.venta = st.top;
		st.topOn = true;
		if (!st.top.some((x) => x.id === st.abierto.venta)) st.abierto.venta = null;
		pintarResultados("venta");
	}
	// Inventario no arranca vacío: el catálogo entero, de la A a la Z, de veinte en veinte; al llegar abajo carga más.
	// Se vuelve a pedir desde el principio al minuto de quieto, o después de guardar una entrada, para que las existencias estén al día.
	async function mostrarCatalogo(mas) {
		const c = st.cat;
		if (!mas && c.items.length && Date.now() - c.at > 60000) { c.items = []; c.page = 0; c.more = true; }
		if (c.loading) return;
		if ((!c.items.length || mas) && c.more) {
			c.loading = true;
			const ul = listaDe("entrada");
			if (mas) ul.insertAdjacentHTML("beforeend", '<li class="empty cargando">' + esc(__("Loading more\u2026", "dox-pos")) + "</li>");
			try {
				const d = await api("catalog?page=" + (c.page + 1));
				c.items = c.items.concat(d.items || []);
				c.page = d.page || c.page + 1;
				c.more = !!d.more;
				c.total = d.total || 0;
				c.at = Date.now();
			} catch (e) {
				c.loading = false;
				ul.querySelectorAll(".cargando").forEach((x) => x.remove());
				if (e.message === "sesion") return;
				if (!c.items.length) { ul.innerHTML = vacio(__("The catalogue could not be loaded. Check the connection and try again.", "dox-pos")); return; }
				if (e.red) toast(__("No signal: more products could not be loaded.", "dox-pos"));
				return;
			}
			c.loading = false;
		}
		if (inputDe("entrada").value.trim().length >= 2) return; // Ya está escribiendo: manda la búsqueda.
		c.items.forEach((prod) => prod.variations.forEach((v) => { st.vars[v.id] = { v: v, p: prod }; }));
		st.res.entrada = c.items;
		st.catOn = true;
		if (!c.items.some((x) => x.id === st.abierto.entrada)) st.abierto.entrada = null;
		pintarResultados("entrada");
	}
	const vacio = (txt) => '<li class="empty">' + esc(txt) + "</li>";
	function iniciales(n) {
		return n.replace(/[^\p{L} ]/gu, "").split(" ").filter(Boolean).slice(0, 2).map((w) => w[0].toUpperCase()).join("");
	}
	function miniatura(p, sm) {
		const t = document.createElement("span");
		t.className = "thumb" + (sm ? " sm" : "");
		t.textContent = iniciales(p.name);
		if (p.image) {
			const im = document.createElement("img");
			im.alt = "";
			im.loading = "lazy";
			im.onerror = () => im.remove();
			im.src = p.image;
			t.appendChild(im);
		}
		return t;
	}
	function enPedido(vid, modo) {
		const l = (modo === "venta" ? st.lineas : st.entrada).find((x) => x.vid === vid);
		return l ? l.n : 0;
	}
	// Las tallas que comparten un total (las existencias van en el producto, no en cada talla): lo que
	// este pedido ya lleva de cualquiera de ellas sale del mismo total.
	const bolsa = (v) => (v.shared ? (v.pool || "*") : ""); // Con quién comparte: todas las tallas ('*') o las de su color.
	function enPedidoCompartido(v, modo) {
		const b = bolsa(v);
		return (modo === "venta" ? st.lineas : st.entrada).reduce((a, l) => { const d = st.vars[l.vid]; return a + (d && d.v.shared && d.v.parent === v.parent && bolsa(d.v) === b ? l.n : 0); }, 0);
	}
	// Lo que queda libre: las existencias de la tienda menos lo que ya está en este pedido (y limitado por real_near si aplica).
	function libres(v) {
		if (v.status === "outofstock" || (v.split && v.split.avail === false)) return 0;
		if (v.stock === null) return null;
		let n = v.stock - (v.shared ? enPedidoCompartido(v, "venta") : enPedido(v.id, "venta"));
		if (v.split && typeof v.split.max === "number") {
			// Piezas reales cercanas disponibles menos las que este mismo pedido ya reservó de esas etiquetas.
			const picks = Array.isArray(v.split.picks) ? v.split.picks : [];
			const nearRem = (v.split.reals || []).reduce((a, r) => a + (picks.includes(r.id) ? Math.max(0, piezasLibres(r)) : 0), 0);
			n = Math.min(n, nearRem);
		}
		return Math.max(0, n);
	}
	function disponible(v) {
		if (v.status === "outofstock" || (v.split && v.split.avail === false)) return false;
		return v.stock === null ? true : libres(v) > 0;
	}
	// El grupo lleva prendas por talla real (0.52.0): el número es del grupo, y se dice de qué etiqueta hay.
	// Las prendas de una talla real que quedan, sin las que ya van en esta venta.
	const piezasLibres = (r) => r.qty - st.lineas.reduce((a, l) => a + (l.real === r.id ? l.n : 0), 0);
	function textoReparto(v, n, modo) {
		const s = v.split;
		// Con el tope de distancia, lo que se puede vender de esta talla no es lo que hay en el grupo.
		let t = sprintf(modo === "venta" && typeof s.max === "number" ? __("%s left", "dox-pos") : __("%s in the group", "dox-pos"), "<b>" + n + "</b>");
		if (s.state === "unsplit") return t + " · " + esc(__("not split by actual size yet", "dox-pos"));
		const mia = s.reals.find((r) => r.id === v.id) || s.reals.find((r) => s.picks.includes(r.id) && piezasLibres(r) > 0) || s.reals.find((r) => r.id === s.picks[0]);
		const quedan = mia ? Math.max(0, piezasLibres(mia)) : 0;
		if (mia && quedan > 0) t += " · " + esc(sprintf(_n("%1$d with tag %2$s", "%1$d with tag %2$s", quedan, "dox-pos"), quedan, mia.label));
		else if (!s.picks.length) t += " · " + esc(__("no piece with a tag close to this size", "dox-pos"));
		if (s.state === "mismatch") t += " · " + esc(__("does not add up", "dox-pos"));
		return t;
	}
	// Las prendas que pueden salir al vender esta talla, para elegir en la línea: "12-18 meses (2)".
	const opcionesPieza = (v, todas) => (todas ? v.split.reals : v.split.picks.map((id) => v.split.reals.find((r) => r.id === id)).filter(Boolean));
	function textoStock(v, modo) {
		if (v.stock === null) return v.status === "outofstock" ? __("out of stock", "dox-pos") : __("no limit", "dox-pos");
		if (v.far && modo === "venta") return esc(__("no piece with a tag close to this size", "dox-pos"));
		const n = modo === "venta" ? libres(v) : v.stock;
		if (n <= 0) return __("none left", "dox-pos");
		if (v.split) return textoReparto(v, n, modo);
		if (v.shared && v.pool && v.pool !== "*") return sprintf(__("%1$s left for all %2$s sizes", "dox-pos"), "<b>" + n + "</b>", esc(v.pool_name || ""));
		if (v.shared) return sprintf(v.talla ? __("%s left for all sizes", "dox-pos") : __("%s left for all options", "dox-pos"), "<b>" + n + "</b>");
		return sprintf(__("%s left", "dox-pos"), "<b>" + n + "</b>");
	}
	// Cuántas quedan, en color: verde hay, ámbar pocas (el umbral de WooCommerce), rojo ninguna.
	function nivelStock(v, modo) {
		if (modo === "venta" && !disponible(v)) return "bad";
		if (v.stock === null) return v.status === "outofstock" ? "bad" : "ok";
		const n = modo === "venta" ? libres(v) : v.stock;
		return n <= 0 ? "bad" : n <= (+cfg.low_stock || 0) ? "warn" : "ok";
	}
	function pintarResultados(modo) {
		const ul = listaDe(modo);
		const items = st.res[modo];
		const top = modo === "venta" && st.topOn; // La lista de arranque de Vender: lo más vendido.
		const cat = modo === "entrada" && st.catOn; // Y la de Inventario: el catálogo de la A a la Z.
		// Si se vuelve a pintar la misma lista (al elegir una talla, al cargar más), se queda donde estaba:
		// Safari del iPhone la devolvía arriba al rehacerla justo después de un toque.
		const sc = ul.parentElement;
		const cual = cat ? "cat" : top ? "top" : "q:" + inputDe(modo).value.trim();
		const y = sc && ul.dataset.lista === cual ? sc.scrollTop : 0;
		ul.dataset.lista = cual;
		ul.innerHTML = "";
		if (!items.length) {
			ul.innerHTML = vacio(cat ? __("There are no products yet.", "dox-pos") : top ? __("Type two letters of the name, or the SKU.", "dox-pos") : __("Nothing matches. Try a single word.", "dox-pos"));
			return;
		}
		if (top) ul.innerHTML = '<li class="rtit">' + esc(__("Best sellers of the last 30 days", "dox-pos")) + "</li>";
		if (cat) ul.innerHTML = '<li class="rtit">' + esc(__("All products", "dox-pos")) + (st.cat.total ? ' <span class="cnt">' + st.cat.items.length + " / " + st.cat.total + "</span>" : "") + "</li>";
		items.forEach((p) => ul.appendChild(filaProducto(p, modo)));
		if (sc && sc.scrollTop !== y) sc.scrollTop = y;
		if (cat && st.cat.more) { // Si lo cargado no llena el hueco (pantalla alta), se pide la siguiente página ya.
			if (sc && sc.scrollHeight <= sc.clientHeight + 10) mostrarCatalogo(true);
		}
	}
	// Una fila de la lista: el producto y, si está desplegado, sus tallas.
	// Con Polylang: la marca del producto al que le falta una traducción (Inventario y Editar producto).
	// Las marcas que los añadidos ponen en una fila de producto (el Pro: "Falta en English"); cada uno suma su HTML ya escapado.
	const marcaIdioma = (p) => { const x = { producto: p, html: "" }; emit("productoMarca", x); return x.html; };
	function filaProducto(p, modo) {
		// Las tallas que comparten un total lo cuentan una sola vez: cinco unidades entre tres tallas no son quince.
		const bolsas = {};
		let hay = 0;
		p.variations.forEach((v) => { if (v.shared) { if (v.stock) bolsas[bolsa(v)] = v.stock; } else hay += v.stock || 0; });
		hay += Object.values(bolsas).reduce((a, b) => a + b, 0);
		const sinLimite = p.variations.some((v) => v.stock === null && v.status !== "outofstock");
		const conTalla = p.variations.some((v) => v.talla);
		const que = conTalla ? _n("size", "sizes", p.variations.length, "dox-pos") : _n("option", "options", p.variations.length, "dox-pos");
		const li = document.createElement("li");
		const b = document.createElement("button");
		b.type = "button";
		b.className = "prod";
		b.setAttribute("aria-expanded", st.abierto[modo] === p.id);
		b.innerHTML =
			'<span class="n">' + esc(p.name) + "<i>" + p.variations.length + " " + que + "</i>" + (modo === "entrada" ? marcaIdioma(p) : "") + "</span>" +
			'<span class="p">' + dinero(p.price) + '<i class="' + (sinLimite || hay ? "" : "bad") + '">' + (sinLimite ? __("available", "dox-pos") : hay ? sprintf(__("%d in stock", "dox-pos"), hay) : __("out of stock", "dox-pos")) + "</i></span>";
		b.prepend(miniatura(p));
		b.onclick = () => desplegarProducto(p.id, modo);
		li.dataset.id = String(p.id);
		li.appendChild(b);
		if (st.abierto[modo] === p.id) li.appendChild(cajaTallas(p, modo));
		return li;
	}
	// Las tallas del producto desplegado, con "Editar este producto" al final.
	function cajaTallas(p, modo) {
		const box = document.createElement("div");
		box.className = "vars";
		p.variations.forEach((v) => {
			const vb = document.createElement("button");
			vb.type = "button";
			vb.className = "var" + (v.real ? " real" : v.real_of ? " alt" : ""); // La talla de la pieza física, o una que también le sirve.
			if (modo === "venta" && !disponible(v)) vb.disabled = true;
			const n = enPedido(v.id, modo); // Las que ya van en el pedido (o en lo que llegó).
			if (n) vb.classList.add("puesto");
			if (n && modo === "entrada") vb.classList.add("add"); // Lo que entra sube el inventario: en verde.
			vb.innerHTML =
				'<span class="l">' + esc(v.label) + (n ? '<span class="lleg">+' + n + "</span>" : "") + (v.real ? ' <span class="rt">' + esc(__("Actual size", "dox-pos")) + "</span>" : "") + "<i>" + esc(v.sku) + "</i></span>" +
				'<span class="s ' + nivelStock(v, modo) + '">' + (v.real_of && !v.split && !v.far ? esc(sprintf(__("Also fits · it is the %s one", "dox-pos"), v.real_of)) + "<br>" : "") + textoStock(v, modo) + "</span>";
			vb.onclick = () => añadir(v.id, modo);
			if (!n) { box.appendChild(vb); return; }
			// Al lado, quitar una sin ir a revisar: por si se tocó la que no era.
			const fila = document.createElement("div");
			fila.className = "varrow";
			const menos = document.createElement("button");
			menos.type = "button";
			menos.className = "menos";
			menos.textContent = "−";
			menos.setAttribute("aria-label", sprintf(__("One less %s", "dox-pos"), v.label));
			menos.onclick = () => quitarUna(v.id, modo);
			fila.append(vb, menos);
			box.appendChild(fila);
		});
		if (cfg.products && hayProducto()) { // Administradores y gerentes: editar el producto desde aquí.
			const eb = document.createElement("button");
			eb.type = "button";
			eb.className = "var editlink";
			eb.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>' + esc(__("Edit this product", "dox-pos"));
			eb.onclick = () => editarDesdeLista(p.id);
			box.appendChild(eb);
		}
		return box;
	}
	// Desplegar o recoger un producto toca solo esas filas, sin rehacer la lista: así no salta arriba
	// (en Safari del iPhone volvía al principio) y la fila tocada se queda donde estaba, aunque se
	// recoja otra más arriba.
	function desplegarProducto(id, modo) {
		const ul = listaDe(modo);
		const sc = ul.parentElement;
		const fila = (pid) => (pid ? ul.querySelector('li[data-id="' + pid + '"]') : null);
		const antes = st.abierto[modo];
		const li = fila(id);
		const y = li ? li.getBoundingClientRect().top : 0;
		st.abierto[modo] = antes === id ? null : id;
		[antes, st.abierto[modo]].forEach((pid) => {
			const f = fila(pid);
			const p = st.res[modo].find((x) => x.id === pid);
			if (!f || !p) return;
			const viejo = f.querySelector(".vars");
			if (viejo) viejo.remove();
			const abierto = st.abierto[modo] === pid;
			f.querySelector(".prod").setAttribute("aria-expanded", abierto);
			if (abierto) f.appendChild(cajaTallas(p, modo));
		});
		if (li && sc) sc.scrollTop += li.getBoundingClientRect().top - y;
	}

	// ---------- el pedido y la entrada ----------
	// El costo que la tienda conoce de una talla (solo llega a quien administra): la entrada lo propone como costo de compra.
	const costoConocido = (vid) => (cfg.costs && st.vars[vid] && st.vars[vid].v.cost > 0 ? redondearB(st.vars[vid].v.cost) : 0);
	function añadir(vid, modo) {
		const arr = modo === "venta" ? st.lineas : st.entrada;
		const ya = arr.find((l) => l.vid === vid);
		if (ya) ya.n++;
		else arr.push(modo === "entrada" ? { vid: vid, n: 1, c: costoConocido(vid) } : { vid: vid, n: 1 });
		st.flash = modo + ":" + vid;
		pintarTodo();
	}
	function quitarUna(vid, modo) {
		const arr = modo === "venta" ? st.lineas : st.entrada;
		const i = arr.findIndex((l) => l.vid === vid);
		if (i < 0) return;
		arr[i].n--;
		if (arr[i].n < 1) arr.splice(i, 1);
		pintarTodo();
	}
	// En el teléfono: la barra que aparece abajo al elegir algo y lleva a revisarlo. Se esconde mientras
	// se revisa (ahí ya está todo) y cuando no hay nada.
	const FLECHA = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>';
	const cestaN = { venta: 0, entrada: 0 };
	function pintarCestas() {
		[["venta", "#cesta", "#col-ord", "#vaciar"], ["entrada", "#cesta2", "#col-ord2", "#vaciar2"]].forEach(([modo, sel, ord, vac]) => {
			const b = $(sel);
			if (!b) return;
			const arr = modo === "venta" ? st.lineas : st.entrada;
			const u = arr.reduce((a, l) => a + l.n, 0) + (modo === "venta" ? st.libres.reduce((a, l) => a + l.n, 0) + (st.abono ? 1 : 0) : 0);
			if ($(vac)) $(vac).disabled = !u;
			const soloEntradas = modo === "entrada" && !u && st.entradas.length > 0;
			b.hidden = (!u && !soloEntradas) || $(ord).dataset.off === "0";
			b.dataset.modo = soloEntradas ? "entradas" : "";
			if (!b.hidden) {
				if (soloEntradas) {
					const nEnt = st.entradas.length;
					b.innerHTML = '<span class="t"><b>' + esc(__("Latest stock entries", "dox-pos")) + "</b><small>" +
						esc(sprintf(_n("%d recorded · labels", "%d recorded · labels", nEnt, "dox-pos"), nEnt)) + '</small></span><span class="ir">' +
						esc(__("View", "dox-pos")) + FLECHA + "</span>";
				} else {
					b.innerHTML = '<span class="t"><b>' + esc(sprintf(_n("%d unit", "%d units", u, "dox-pos"), u)) + "</b><small>" +
						esc(modo === "venta" ? dinero(totales().sub) : __("not saved yet", "dox-pos")) + '</small></span><span class="ir">' +
						esc(modo === "venta" ? __("View the order", "dox-pos") : __("Review and save", "dox-pos")) + FLECHA + "</span>";
					if (u > cestaN[modo]) { b.classList.remove("pop"); void b.offsetWidth; b.classList.add("pop"); }
				}
			}
			cestaN[modo] = u;
		});
	}
	// Cambia de vista en el teléfono (buscar o lo elegido) pulsando la pestaña escondida de arriba.
	function verPane(seg, p) {
		const b = document.querySelector(seg + ' button[data-p="' + p + '"]');
		if (b) b.click();
	}
	function pintarLineas(ul, arr, modo) {
		const extras = modo === "venta" && (st.libres.length || st.abono);
		ul.innerHTML = arr.length || extras ? "" : '<li class="empty" style="padding:8px 2px">' + esc(__("Tap a product on the left to add it.", "dox-pos")) + "</li>";
		arr.forEach((l, i) => {
			const d = st.vars[l.vid];
			if (!d) return;
			const li = document.createElement("li");
			const conCosto = modo === "entrada" && !!cfg.costs; // Cada línea de la entrada lleva lo que costó la unidad, en su propia fila.
			li.className = "lin" + (conCosto ? " cost" : "") + (st.flash === modo + ":" + l.vid ? " flash" : "");
			li.dataset.vid = String(l.vid);
			// Qué prenda sale (venta) o con qué etiqueta llegó (entrada), si el grupo lleva prendas por talla real.
			const sp = d.v.split && d.v.split.state !== "unsplit" ? opcionesPieza(d.v, modo === "entrada") : [];
			if (sp.length && !sp.some((r) => r.id === l.real)) l.real = modo === "entrada" ? d.v.split.entry : sp[0].id;
			const pieza = sp.length > 1
				? '<label class="pieza">' + esc(modo === "entrada" ? __("Tag", "dox-pos") : __("Piece", "dox-pos")) + ' <select aria-label="' + esc(modo === "entrada" ? __("Size on the tag of what arrived", "dox-pos") : __("Which piece leaves", "dox-pos")) + '">' + sp.map((r) => '<option value="' + r.id + '"' + (r.id === l.real ? " selected" : "") + ">" + esc(r.label) + (r.qty !== null && r.qty !== undefined ? " (" + r.qty + ")" : "") + "</option>").join("") + "</select></label>"
				: sp.length ? '<span class="pieza">' + esc(sprintf(modo === "entrada" ? __("Tag: %s", "dox-pos") : __("Piece: %s", "dox-pos"), sp[0].label)) + "</span>" : "";
			li.innerHTML =
				'<span class="n">' + esc(d.p.name) + "<i>" + esc(d.v.label) + " · " + esc(d.v.sku) + (modo === "entrada" && d.v.shared ? " · " + esc(__("goes to the total shared by all sizes", "dox-pos")) : "") + "</i>" + pieza + "</span>" +
				'<span class="qty"><button type="button" data-d="-1" aria-label="' + esc(__("One less", "dox-pos")) + '">−</button><span>' + l.n + '</span><button type="button" data-d="1" aria-label="' + esc(__("One more", "dox-pos")) + '">+</button></span>' +
				(conCosto
					? '<span class="cst"><label>' + esc(__("Cost per unit", "dox-pos")) + '</label><input inputmode="' + IMB + '" placeholder="0" value="' + esc(milesB(l.c || 0)) + '" aria-label="' + esc(__("Cost per unit", "dox-pos")) + '"><span class="vt">' + (l.c ? dineroB(l.n * l.c) : "") + "</span></span>"
					: '<span class="v">' + dinero(l.n * d.v.price) + "</span>");
			if (conCosto) {
				const inp = li.querySelector(".cst input");
				inp.addEventListener("focus", () => inp.select());
				inp.addEventListener("input", () => {
					const v = numB(inp.value), old = l.c || 0;
					l.c = v;
					// Las otras tallas del mismo producto que iban con el mismo costo cambian con esta: una compra suele costar igual en todas.
					arr.forEach((o) => { const od = st.vars[o.vid]; if (o !== l && od && od.p.id === d.p.id && (o.c || 0) === old) o.c = v; });
					ul.querySelectorAll("li[data-vid]").forEach((row) => {
						const o = arr.find((x) => String(x.vid) === row.dataset.vid);
						if (!o) return;
						const oi = row.querySelector(".cst input");
						if (oi && oi !== inp && numB(oi.value) !== (o.c || 0)) oi.value = milesB(o.c || 0);
						row.querySelector(".vt").textContent = o.c ? dineroB(o.n * o.c) : "";
					});
					formatearMiles(inp, false, MB); // El costo es de la moneda base.
					pintarSum();
				});
			}
			const ps = li.querySelector(".pieza select");
			if (ps) ps.onchange = () => { l.real = +ps.value; pintarTodo(); }; // Los cuadros de tallas cuentan con la prenda elegida.
			li.querySelectorAll(".qty button").forEach((b) => {
				b.onclick = () => {
					const delta = +b.dataset.d;
					if (delta > 0 && modo === "venta" && d.v.stock !== null && libres(d.v) < 1) return;
					l.n += delta;
					if (l.n < 1) arr.splice(i, 1);
					pintarTodo();
				};
			});
			li.prepend(miniatura(d.p, true));
			ul.appendChild(li);
		});
		if (modo === "venta") pintarExtras(ul);
	}
	// Lo que va en la venta sin ser un producto: las líneas libres (un diseño por encargo, un arreglo) y el abono al saldo.
	function pintarExtras(ul) {
		st.libres.forEach((l, i) => {
			const li = document.createElement("li");
			li.className = "lin libre";
			li.innerHTML = '<span class="thumb sm">' + (l.url ? '<img src="' + esc(l.url) + '" alt="" loading="lazy">' : "+") + '</span><span class="n">' + esc(l.name) + "<i>" + esc(__("Without a product", "dox-pos")) + "</i></span>" +
				'<span class="qty"><button type="button" data-d="-1" aria-label="' + esc(__("One less", "dox-pos")) + '">−</button><span>' + l.n + '</span><button type="button" data-d="1" aria-label="' + esc(__("One more", "dox-pos")) + '">+</button></span>' +
				'<span class="v">' + dinero(l.n * l.price) + "</span>";
			li.querySelectorAll(".qty button").forEach((b) => {
				b.onclick = () => {
					l.n += +b.dataset.d;
					if (l.n < 1) { st.libres.splice(i, 1); soltarFotoLibre(l.image); }
					pintarTodo();
				};
			});
			ul.appendChild(li);
		});
		if (st.abono) {
			const li = document.createElement("li");
			li.className = "lin libre abono";
			li.innerHTML = '<span class="thumb sm">+</span><span class="n">' + esc(st.abono.name || __("Deposit", "dox-pos")) + "<i>" + esc(__("Deposit to the customer’s store credit", "dox-pos")) + '</i></span><span class="qty"><button type="button" aria-label="' + esc(__("Remove", "dox-pos")) + '">×</button></span><span class="v">' + dinero(st.abono.amount) + "</span>";
			li.querySelector(".qty button").onclick = () => { st.abono = null; pintarTodo(); };
			ul.appendChild(li);
		}
	}
	// Una foto subida para una línea sin producto que al final no se usó: se borra del servidor
	// (si se cierra la ventana sin más, la limpieza diaria se lleva las que quedan pendientes).
	function soltarFotoLibre(id) {
		if (id) api("sale/image/" + id, { method: "DELETE" }).catch(() => {});
	}
	// "Sin producto": algo que se vende sin estar en el catálogo, o un abono que queda como saldo a favor.
	// Lo que se vende puede llevar una foto (el diseño por encargo): se sube al elegirla, ya en WebP.
	function modalLibre() {
		let tipo = "libre";
		let foto = null; // { file, local, url, id, estado: subiendo|ok|error, error, prom }
		modal("<h3>" + esc(__("Without a product", "dox-pos")) + '</h3><div class="chips" id="ml-tipo" style="margin-bottom:12px"></div><p class="mp" id="ml-hint"></p>' +
			'<div class="field"><label for="ml-nom">' + esc(__("Description", "dox-pos")) + '</label><input id="ml-nom" autocomplete="off"></div>' +
			'<div class="field mt"><label for="ml-val" id="ml-val-l"></label><input id="ml-val" inputmode="' + IM + '" placeholder="0" autocomplete="off"></div>' +
			'<div class="field mt" id="ml-foto-f"><label>' + esc(__("Photo (optional)", "dox-pos")) + '</label><div class="fotos ml-foto" id="ml-foto"></div><input type="file" id="ml-file" accept="image/*" hidden></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Add", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		const mlReq = modalReq;
		const pintarTipo = () => {
			chips($("#ml-tipo"), [["libre", __("Sold without a product", "dox-pos")], ["abono", __("Deposit to store credit", "dox-pos")]], tipo, (x) => { tipo = x; pintarTipo(); });
			$("#ml-hint").textContent = tipo === "abono"
				? __("Money the customer leaves now to use later, for example 50% of a made-to-order piece. It counts as a sale today and stays as store credit under the customer’s phone number. When the piece is handed over, it is paid with that credit and does not count again.", "dox-pos")
				: __("A made-to-order piece, a repair or anything that is not in the catalog. It does not touch the stock.", "dox-pos");
			$("#ml-nom").placeholder = tipo === "abono" ? __("Deposit for the custom design", "dox-pos") : __("Custom design", "dox-pos");
			$("#ml-val-l").textContent = tipo === "abono" ? __("Amount of the deposit", "dox-pos") : __("Price", "dox-pos");
			$("#ml-foto-f").hidden = tipo === "abono"; // Un abono es plata, no una pieza: no lleva foto.
		};
		const pintarFoto = () => {
			const box = $("#ml-foto");
			if (!box) return;
			box.innerHTML = "";
			if (!foto) {
				const add = document.createElement("button");
				add.type = "button";
				add.className = "foto foto-add";
				add.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/></svg><span>' + esc(__("Add a photo", "dox-pos")) + "</span>";
				add.onclick = () => $("#ml-file").click();
				box.appendChild(add);
				return;
			}
			const d = document.createElement("div");
			d.className = "foto" + (foto.estado === "subiendo" ? " subiendo" : "");
			const src = foto.url || foto.local;
			if (src) {
				const im = document.createElement("img");
				im.alt = "";
				im.src = src;
				im.onerror = () => { im.remove(); }; // HEIC en Chrome no se ve hasta que vuelve convertida
				d.appendChild(im);
			}
			const x = document.createElement("button");
			x.type = "button";
			x.className = "x";
			x.setAttribute("aria-label", __("Remove the photo", "dox-pos"));
			x.textContent = "×";
			x.onclick = (e) => { e.stopPropagation(); quitar(); };
			d.appendChild(x);
			if (foto.estado !== "ok") {
				const s = document.createElement("span");
				s.className = "st" + (foto.estado === "error" ? " err" : "");
				s.textContent = foto.estado === "error" ? (foto.error || __("Could not upload", "dox-pos")) + " · " + __("tap to try again", "dox-pos") : __("Converting\u2026", "dox-pos");
				d.appendChild(s);
				if (foto.estado === "error") d.onclick = () => subir(foto);
			}
			box.appendChild(d);
		};
		const soltarLocal = (f) => { if (f && f.local) { try { URL.revokeObjectURL(f.local); } catch (e) { /* nada */ } f.local = ""; } };
		const quitar = () => {
			if (foto) { soltarLocal(foto); soltarFotoLibre(foto.id); }
			foto = null;
			pintarFoto();
		};
		const subir = (f) => {
			f.estado = "subiendo";
			pintarFoto();
			f.prom = (async () => {
				try {
					const lista = (await reducirFoto(f.file, cfg.max_px)) || f.file;
					if (cfg.max_upload && lista.size > cfg.max_upload) throw new Error(sprintf(__("%s is larger than the server allows.", "dox-pos"), f.file.name || ""));
					const fd = new FormData();
					fd.append("file", lista, lista.name || "foto");
					fd.append("name", $("#ml-nom") ? $("#ml-nom").value.trim() : "");
					const d = await api("sale/image", { method: "POST", body: fd });
					if (foto !== f) { soltarFotoLibre(d.id); return; } // La quitaron mientras subía.
					f.id = d.id; f.url = d.url; f.estado = "ok";
					soltarLocal(f);
				} catch (e) {
					f.estado = "error";
					f.error = e.red ? __("No signal", "dox-pos") : (e.message === "sesion" ? __("Session expired", "dox-pos") : e.message);
				}
				if (foto === f) pintarFoto();
			})();
		};
		$("#ml-file").onchange = (e) => {
			const file = e.target.files && e.target.files[0];
			e.target.value = "";
			if (!file) return;
			if (file.size > 200 * 1024 * 1024) { toast(sprintf(__("%s is larger than the server allows.", "dox-pos"), file.name)); return; }
			quitar(); // Una sola foto por línea: la nueva reemplaza a la anterior.
			foto = { file: file, local: URL.createObjectURL(file), url: "", id: 0, estado: "subiendo" };
			subir(foto);
		};
		pintarTipo();
		pintarFoto();
		const val = $("#ml-val");
		val.addEventListener("input", () => formatearMiles(val, false, formatoDe(monActual())));
		let mlCerrado = false, mlGuardando = false;
		const mlObs = new MutationObserver(() => {
			if ($("#modal").hidden || !val.isConnected || modalReq !== mlReq) {
				mlObs.disconnect();
				if (!mlCerrado) { mlCerrado = true; quitar(); }
			}
		});
		mlObs.observe($("#modal"), { attributes: true, attributeFilter: ["hidden"] });
		mlObs.observe($("#modal-card"), { childList: true });
		$("#m-no").onclick = () => { mlCerrado = true; mlObs.disconnect(); quitar(); cerrarModal(false); };
		$("#m-ok").onclick = async () => {
			if (mlGuardando || mlCerrado) return;
			const nombre = $("#ml-nom").value.trim(), v = num(val.value);
			if (tipo === "libre" && !nombre) { toast(__("Write what you are selling.", "dox-pos")); $("#ml-nom").focus(); return; }
			if (v <= 0) { toast(__("Write the amount.", "dox-pos")); val.focus(); return; }
			mlGuardando = true;
			const ok = $("#m-ok");
			const finp = $("#ml-file");
			if (finp) finp.disabled = true;
			try {
				while (tipo === "libre" && foto && foto.estado === "subiendo") {
					if (ok) ok.disabled = true;
					try { await foto.prom; } finally { if (ok && ok.isConnected) ok.disabled = false; } // Se espera a que termine de subir, y luego se añade.
					if (mlCerrado || !ok || !ok.isConnected || modalReq !== mlReq) return;
				}
				if (mlCerrado || modalReq !== mlReq) return;
				if (tipo === "libre" && foto && foto.estado === "error") { toast(__("A photo could not be uploaded: tap it to try again, or remove it.", "dox-pos")); return; }
				mlCerrado = true;
				mlObs.disconnect();
				if (tipo === "abono") { quitar(); st.abono = { name: nombre, amount: v }; }
				else st.libres.push({ name: nombre, price: v, n: 1, image: foto ? foto.id : 0, url: foto ? foto.url : "" });
				cerrarModal(true);
				pintarTodo();
				if (tipo === "abono" && !$("#f-tel").value.trim()) toast(__("Write the customer’s phone: the store credit is kept under it.", "dox-pos"));
			} finally {
				if (finp && finp.isConnected) finp.disabled = false;
				mlGuardando = false;
			}
		};
		$("#ml-nom").focus();
	}
	// ---------- el saldo a favor y datos recurrentes del teléfono escrito ----------
	let saldoTimer = 0, saldoPedido = "", docAuto = "", nomAuto = "", mailAuto = "", dirAuto = null;
	function soltarDocAuto() {
		if (docAuto && $("#f-doc") && $("#f-doc").value.trim() === docAuto) $("#f-doc").value = "";
		docAuto = "";
	}
	function soltarMailAuto() {
		if (mailAuto && $("#f-mail") && $("#f-mail").value.trim() === mailAuto) $("#f-mail").value = "";
		mailAuto = "";
	}
	function soltarNomAuto() {
		if (nomAuto && $("#f-nom") && $("#f-nom").value.trim() === nomAuto) $("#f-nom").value = "";
		nomAuto = "";
	}
	// Si la dirección se rellenó con el botón de cliente recurrente y la vendedora cambia de teléfono, la soltamos para no mezclar clientes.
	function soltarDirAuto() {
		if (!dirAuto) return;
		let cambio = false;
		if (dirAuto.dep && $("#f-dep") && $("#f-dep").value === dirAuto.dep) { $("#f-dep").value = ""; pintarCiudades(); cambio = true; }
		if (dirAuto.ciu && $("#f-ciu") && plegar($("#f-ciu").value) === plegar(dirAuto.ciu)) { $("#f-ciu").value = ""; cambio = true; }
		if (dirAuto.dir && $("#f-dir") && plegar($("#f-dir").value) === plegar(dirAuto.dir)) { $("#f-dir").value = ""; cambio = true; }
		if (dirAuto.cp && $("#f-cp") && $("#f-cp").value.trim().toLowerCase() === dirAuto.cp.toLowerCase()) { $("#f-cp").value = ""; cambio = true; }
		dirAuto = null;
		if (cambio) {
			++envioSeq; // Descarta cualquier cálculo de envío en vuelo del cliente anterior.
			st.rates = [];
			st.rate = null;
			st.sinTarifa = false;
			envioRestaurado = null;
			if ($("#f-env")) $("#f-env").value = "0";
			pintarEnvio();
			pintarSum();
			clearTimeout(borrVentaTimer);
			guardarBorradorVenta();
			programarEnvio();
		}
	}
	function clienteAutoResumen(c) {
		if (!c) return "";
		return [c.address, c.city, c.state_label || c.state, c.postcode].filter(Boolean).join(", ");
	}
	function clienteAutoCoincide(c) {
		if (!c) return true;
		const dep = $("#f-dep") ? $("#f-dep").value : "";
		const ciu = $("#f-ciu") ? $("#f-ciu").value.trim() : "";
		const dir = $("#f-dir") ? $("#f-dir").value.trim() : "";
		const cp = $("#f-cp") ? $("#f-cp").value.trim() : "";
		if (c.state && $("#f-dep") && [...$("#f-dep").options].some((o) => o.value === c.state) && dep !== c.state) return false;
		if (c.city && plegar(ciu) !== plegar(c.city)) return false;
		if (c.address && plegar(dir) !== plegar(c.address)) return false;
		if (c.postcode && $("#f-cp") && cp.toLowerCase() !== c.postcode.toLowerCase()) return false;
		return true;
	}
	function aplicarClienteAuto() {
		const c = st.clienteAuto;
		if (!c) return;
		if (c.name && $("#f-nom") && !$("#f-nom").value.trim()) { $("#f-nom").value = c.name; nomAuto = c.name; }
		const lleno = { dep: "", ciu: "", dir: "", cp: "" };
		// Reemplaza el bloque de dirección completo para evitar mezclar datos previos con los del cliente recurrente.
		if ($("#f-dep")) {
			const hayDep = !!(c.state && [...$("#f-dep").options].some((o) => o.value === c.state));
			$("#f-dep").value = hayDep ? c.state : "";
			pintarCiudades();
			lleno.dep = $("#f-dep").value;
		}
		if ($("#f-ciu")) {
			$("#f-ciu").value = c.city || "";
			if (c.city) fijarCiudad();
			lleno.ciu = $("#f-ciu").value.trim();
		}
		if ($("#f-dir")) { $("#f-dir").value = c.address || ""; lleno.dir = $("#f-dir").value.trim(); }
		if ($("#f-cp")) { $("#f-cp").value = c.postcode || ""; lleno.cp = $("#f-cp").value.trim(); }
		dirAuto = lleno.dep || lleno.ciu || lleno.dir || lleno.cp ? lleno : null;
		if (c.tax_id && $("#f-doc") && !$("#f-doc").value.trim()) { $("#f-doc").value = c.tax_id; docAuto = c.tax_id; }
		if (c.email && $("#f-mail") && !$("#f-mail").value.trim()) { $("#f-mail").value = c.email; mailAuto = c.email; }
		pintarClienteAuto();
		programarEnvio();
		programarBorradorVenta();
	}
	function pintarClienteAuto() {
		const box = $("#f-cliente-auto");
		if (!box) return;
		const c = st.clienteAuto;
		if (!c || !(c.orders_count > 0)) { box.hidden = true; box.innerHTML = ""; return; }
		const pedidosTxt = sprintf(_n("%d previous order", "%d previous orders", c.orders_count, "dox-pos"), c.orders_count);
		const resumen = clienteAutoResumen(c);
		const falta = !!resumen && !clienteAutoCoincide(c);
		box.hidden = false;
		box.innerHTML = '<div class="ca-txt"><b>' + esc(__("Returning customer", "dox-pos")) + " · " + esc(pedidosTxt) + "</b>" +
			(resumen ? "<span>" + esc(resumen) + "</span>" : "") + "</div>" +
			(falta ? '<button type="button" class="mini" id="f-cli-fill">' + esc(__("Fill address", "dox-pos")) + "</button>" : "");
		const btn = $("#f-cli-fill");
		if (btn) btn.onclick = aplicarClienteAuto;
	}
	let saldoSeq = 0;
	function programarSaldo() {
		clearTimeout(saldoTimer);
		const tel = $("#f-tel") ? $("#f-tel").value.trim() : "";
		// Al cambiar el teléfono, soltamos al instante el saldo y datos del cliente anterior (evita carrera de 450 ms).
		if (tel !== saldoPedido) {
			saldoSeq++;
			saldoPedido = "";
			st.saldo = null;
			st.otras = [];
			st.usar = 0;
			st.usarTodo = false;
			st.clienteAuto = null;
			soltarDocAuto();
			soltarNomAuto();
			soltarMailAuto();
			soltarDirAuto();
			pintarClienteAuto();
			pintarSum();
		}
		saldoTimer = setTimeout(buscarSaldo, 450);
	}
	async function buscarSaldo() {
		const tel = $("#f-tel").value.trim();
		const digitos = tel.replace(/\D/g, "");
		if (digitos.length < 7) { saldoSeq++; saldoPedido = ""; soltarDocAuto(); soltarNomAuto(); soltarMailAuto(); soltarDirAuto(); st.saldo = null; st.otras = []; st.usar = 0; st.usarTodo = false; st.clienteAuto = null; pintarClienteAuto(); pintarSum(); return; }
		if (tel === saldoPedido) return;
		if (saldoPedido) { st.usar = 0; st.usarTodo = false; st.clienteAuto = null; pintarClienteAuto(); soltarDocAuto(); soltarNomAuto(); soltarMailAuto(); soltarDirAuto(); } // Otro teléfono, otro cliente: su saldo y datos precargados no se arrastran.
		const seq = ++saldoSeq;
		saldoPedido = tel;
		try {
			const d = await api("credit?phone=" + encodeURIComponent(tel));
			if (seq !== saldoSeq || $("#f-tel").value.trim() !== tel) return; // Ya escribieron otro.
			st.saldo = d.balance > 0 ? d : null;
			st.otras = Array.isArray(d.others) ? d.others : []; // Saldo en otras monedas (un añadido): solo se informa.
			st.clienteAuto = d.customer && d.customer.orders_count > 0 ? d.customer : null;
			if (!st.saldo) { st.usar = 0; st.usarTodo = false; }
			if ($("#f-nom")) {
				const curNom = $("#f-nom").value.trim();
				if (d.name && (!curNom || curNom === nomAuto)) { $("#f-nom").value = d.name; nomAuto = d.name; }
				else if (!d.name && curNom && curNom === nomAuto) { $("#f-nom").value = ""; nomAuto = ""; }
			}
			if ($("#f-doc")) {
				const cur = $("#f-doc").value.trim();
				if (d.tax_id && (!cur || cur === docAuto)) { $("#f-doc").value = d.tax_id; docAuto = d.tax_id; }
				else if (!d.tax_id && cur && cur === docAuto) { $("#f-doc").value = ""; docAuto = ""; }
			}
			if ($("#f-mail")) {
				// El correo de sus pedidos anteriores, solo si el campo está vacío (o es el que se puso solo).
				const cur = $("#f-mail").value.trim();
				const mail = d.customer && d.customer.email ? d.customer.email : "";
				if (mail && (!cur || cur === mailAuto)) { $("#f-mail").value = mail; mailAuto = mail; }
				else if (!mail && cur && cur === mailAuto) { $("#f-mail").value = ""; mailAuto = ""; }
			}
			pintarClienteAuto();
			pintarSum();
		} catch (e) { if (seq === saldoSeq) saldoPedido = ""; }
	}
	function pintarSaldo(t) {
		const box = $("#f-saldo");
		if (!box) return;
		const otras = (st.otras || []).map((o) => o.label).join(" · ");
		const otro = otras ? '<span class="sub" id="f-saldo-otro">' + esc(sprintf(__("Store credit in another currency: %s", "dox-pos"), otras)) + "</span>" : "";
		if (!st.saldo && !otras) { box.hidden = true; box.innerHTML = ""; return; }
		box.hidden = false;
		if (!st.saldo) { box.innerHTML = otro; return; } // Solo en otra moneda: no se puede usar aquí, se informa.
		const quien = st.saldo.name ? st.saldo.name.split(" ")[0] : "";
		if (!st.usar && !st.usarTodo) {
			box.innerHTML = "<span>" + esc(quien ? sprintf(__("%s has store credit", "dox-pos"), quien) : __("This customer has store credit", "dox-pos")) + " · <b>" + dinero(st.saldo.balance) + "</b>" + (otro ? "<br>" + otro : "") + '</span><button type="button" class="mini" id="f-saldo-usar">' + esc(__("Use it", "dox-pos")) + "</button>";
			$("#f-saldo-usar").onclick = async () => {
				if (cfg.tax_extra && (st.lineas.length || st.libres.length) && st.taxKey !== huellaImpuesto() && !sinRed()) await cargarImpuesto(true);
				if (!st.saldo) return;
				const tNow = totales();
				if (!tNow.base) { toast(__("Add something to the sale first.", "dox-pos")); return; }
				st.usarTodo = true;
				st.usar = Math.min(st.saldo.balance, tNow.base);
				pintarSum();
			};
			return;
		}
		box.innerHTML = '<label for="f-saldo-v">' + esc(sprintf(__("Paid with store credit (has %s)", "dox-pos"), dinero(st.saldo.balance))) + '</label><input id="f-saldo-v" inputmode="' + IM + '" value="' + esc(miles(t.cred)) + '"><button type="button" class="mini sec" id="f-saldo-no">' + esc(__("Do not use", "dox-pos")) + "</button>" + otro;
		const inp = $("#f-saldo-v");
		inp.addEventListener("input", () => { formatearMiles(inp, false, formatoDe(monActual())); st.usarTodo = false; st.usar = num(inp.value); pintarSum(true); });
		inp.addEventListener("change", () => pintarSum());
		$("#f-saldo-no").onclick = () => { st.usarTodo = false; st.usar = 0; pintarSum(); };
	}
	// ---------- impuesto en Vender (cuando los precios van sin impuesto: cfg.tax_extra) ----------
	let taxTimer = null;
	let taxSeq = 0;
	function payloadImpuesto() {
		const env = sinEnvio() ? 0 : num($("#f-env").value);
		return {
			lines: st.lineas.map((l) => ({ id: l.vid, qty: l.n })),
			free: st.libres.map((l) => ({ price: l.price, qty: l.n })),
			discount: num($("#f-desc").value),
			shipping: env > 0 ? { cost: env, instance_id: st.rate ? st.rate.instance_id : 0 } : null,
			customer: { state: $("#f-dep") ? $("#f-dep").value : "", city: ciudadDeLista(), postcode: codigoPostal() },
		};
	}
	function huellaImpuesto() {
		if (!cfg.tax_extra || (!st.lineas.length && !st.libres.length)) return "";
		return JSON.stringify(payloadImpuesto());
	}
	function programarImpuesto() {
		if (!cfg.tax_extra) return;
		const key = huellaImpuesto();
		if (!key) {
			clearTimeout(taxTimer);
			const habia = st.tax > 0 || st.taxPend;
			st.tax = 0;
			st.taxKey = "";
			st.taxReq = "";
			st.taxPend = false;
			if (habia) pintarSum();
			return;
		}
		if (key === st.taxKey || key === st.taxReq) return;
		st.taxReq = key;
		st.taxPend = true;
		clearTimeout(taxTimer);
		taxTimer = setTimeout(() => cargarImpuesto(false), 260);
	}
	async function cargarImpuesto(inmediato) {
		if (!cfg.tax_extra) return;
		clearTimeout(taxTimer);
		const key = huellaImpuesto();
		if (!key) { st.tax = 0; st.taxKey = ""; st.taxReq = ""; st.taxPend = false; return; }
		if (!inmediato && key === st.taxKey) { st.taxPend = false; return; }
		const seq = ++taxSeq;
		st.taxReq = key;
		st.taxPend = true;
		try {
			const q = await post("sale/quote", payloadImpuesto());
			if (seq !== taxSeq) return;
			st.tax = redondear(+(q && q.tax) || 0);
			st.taxKey = key;
			st.taxPend = false;
			if (st.usarTodo && st.saldo) {
				const sub = st.lineas.reduce((a, l) => a + l.n * (st.vars[l.vid] ? st.vars[l.vid].v.price : 0), 0) + st.libres.reduce((a, l) => a + l.n * l.price, 0);
				const base = Math.max(0, redondear(sub - num($("#f-desc").value) + (sinEnvio() ? 0 : num($("#f-env").value)) + st.tax));
				st.usar = Math.min(st.saldo.balance, base);
			}
			pintarSum();
		} catch (e) {
			if (seq === taxSeq) { st.taxPend = false; st.taxReq = ""; pintarSum(); }
		}
	}
	function totales() {
		const sub = st.lineas.reduce((a, l) => a + l.n * (st.vars[l.vid] ? st.vars[l.vid].v.price : 0), 0) + st.libres.reduce((a, l) => a + l.n * l.price, 0);
		const desc = num($("#f-desc").value);
		const env = sinEnvio() ? 0 : num($("#f-env").value);
		const tax = cfg.tax_extra && (st.lineas.length || st.libres.length) ? redondear(st.tax || 0) : 0;
		const base = Math.max(0, redondear(sub - desc + env + tax));          // Lo que cuesta la venta con impuesto (un abono no se paga con saldo).
		const abono = st.abono ? st.abono.amount : 0;
		const usa = st.usarTodo && st.saldo ? Math.min(st.saldo.balance, base) : (st.usar || 0);
		const cred = redondear(Math.max(0, Math.min(usa, base, st.saldo ? st.saldo.balance : 0)));
		return { sub: sub, desc: desc, env: env, tax: tax, base: base, abono: abono, cred: cred, tot: redondear(base + abono - cred) };
	}
	const hayVenta = () => !!(st.lineas.length || st.libres.length || st.abono);
	// escribiendo: el importe del saldo se está escribiendo, y su campo no se vuelve a pintar (se perdería el cursor).
	function pintarSum(escribiendo) {
		if (!st.entrada.length) st.refBaja = null; // Lista vacía: lo próximo que se dé de baja es otra cosa, aunque sea igual.
		if (cfg.tax_extra && !escribiendo) programarImpuesto();
		const t = totales();
		$("#sum").innerHTML =
			"<div><span>" + esc(__("Subtotal", "dox-pos")) + "</span><span>" + dinero(t.sub) + "</span></div>" +
			(t.desc ? "<div><span>" + esc(__("Discount", "dox-pos")) + "</span><span>−" + dinero(t.desc) + "</span></div>" : "") +
			(sinEnvio() ? "" : "<div><span>" + esc(__("Shipping", "dox-pos")) + "</span><span>" + dinero(t.env) + "</span></div>") +
			(cfg.tax_extra && (t.tax > 0 || st.taxPend) ? "<div><span>" + esc(__("Tax", "dox-pos")) + "</span><span>" + (st.taxPend && !t.tax ? esc(__("Calculating\u2026", "dox-pos")) : dinero(t.tax)) + "</span></div>" : "") +
			(t.abono ? "<div><span>" + esc(__("Deposit to store credit", "dox-pos")) + "</span><span>" + dinero(t.abono) + "</span></div>" : "") +
			(t.cred ? "<div><span>" + esc(__("Paid with store credit", "dox-pos")) + "</span><span>−" + dinero(t.cred) + "</span></div>" : "") +
			'<div class="tot"><span>' + esc(t.cred ? __("To pay", "dox-pos") : __("Total", "dox-pos")) + "</span><span>" + dinero(t.tot) + "</span></div>";
		if (!escribiendo) pintarSaldo(t);
		if (st.partes) pintarPartes();
		$("#reg").disabled = st.ocupado || st.preparando || !hayVenta();
		$("#apartar").disabled = st.ocupado || st.preparando || !(st.lineas.length || st.libres.length) || !!st.abono; // Un abono es plata que entra ya: no se aparta.
		const uds = st.entrada.reduce((a, l) => a + l.n, 0);
		const costo = cfg.costs ? st.entrada.reduce((a, l) => a + l.n * (l.c || 0), 0) : 0;
		const sinCosto = cfg.costs ? st.entrada.filter((l) => !l.c).length : 0;
		$("#sum2").innerHTML = (cfg.costs && st.entrada.length ? "<div><span>" + esc(__("Cost of the goods", "dox-pos")) + "</span><span>" + (costo ? dineroB(costo) : __("no cost", "dox-pos")) + (sinCosto && costo ? " · " + esc(sprintf(_n("%d line with no cost", "%d lines with no cost", sinCosto, "dox-pos"), sinCosto)) : "") + "</span></div>" : "") +
			'<div class="tot"><span>' + esc(__("Units coming in", "dox-pos")) + "</span><span>" + uds + "</span></div>";
		$("#reg2").disabled = st.ocupado || !st.entrada.length;
		if ($("#baja2")) $("#baja2").disabled = st.ocupado || !st.entrada.length;
	}
	// La prenda de cada línea se decide antes de pintar nada, para que los cuadros de tallas ya cuenten con
	// ella. En la venta, la más cercana que aún tenga prendas libres para esta línea.
	function fijarPieza(l, modo) {
		const d = st.vars[l.vid];
		const sp = d && d.v.split && d.v.split.state !== "unsplit" ? opcionesPieza(d.v, modo === "entrada") : [];
		if (!sp.length || sp.some((r) => r.id === l.real)) return;
		if (modo === "entrada") { l.real = d.v.split.entry; return; }
		l.real = 0;
		l.real = (sp.find((r) => piezasLibres(r) >= l.n) || sp[0]).id;
	}
	function pintarTodo() {
		st.lineas.forEach((l) => fijarPieza(l, "venta"));
		st.entrada.forEach((l) => fijarPieza(l, "entrada"));
		if (st.res.venta.length) pintarResultados("venta");
		if (st.res.entrada.length) pintarResultados("entrada");
		pintarLineas($("#lineas"), st.lineas, "venta");
		pintarLineas($("#lineas2"), st.entrada, "entrada");
		st.flash = null;
		const u = st.lineas.reduce((a, l) => a + l.n, 0) + st.libres.reduce((a, l) => a + l.n, 0);
		$("#n-lin").textContent = u ? sprintf(_n("%d unit", "%d units", u, "dox-pos"), u) : "";
		$("#npane").textContent = u ? "· " + u : "";
		const u2 = st.entrada.reduce((a, l) => a + l.n, 0);
		$("#n-lin2").textContent = u2 ? sprintf(_n("%d unit", "%d units", u2, "dox-pos"), u2) : "";
		$("#npane2").textContent = u2 ? "· " + u2 : "";
		pintarSum();
		pintarCestas();
		programarEnvio();
		programarBorradorVenta();
	}

	// ---------- envío: lo calcula la tienda con sus zonas ----------
	let envioTimer = null;
	function programarEnvio() {
		clearTimeout(envioTimer);
		envioTimer = setTimeout(cargarEnvio, 400);
	}
	const codigoPostal = () => ($("#f-cp") ? $("#f-cp").value.trim() : "");
	let envioSeq = 0;
	let envioRestaurado = null; // Evita que la primera respuesta de cargarEnvio() tras restaurar pise tarifa o costo manual.
	async function cargarEnvio() {
		const seq = ++envioSeq; // Si mientras tanto se pregunta otra vez, esta respuesta ya no vale.
		const state = $("#f-dep").value;
		const city = ciudadDeLista();
		const sinProductos = !(st.lineas.length || st.libres.length);
		if (sinEnvio() || sinProductos || (!state && !city && !codigoPostal())) {
			const sinDir = !state && !city && !codigoPostal();
			const teniaTarifa = !!(st.rate || (envioRestaurado && envioRestaurado.rate));
			st.rates = [];
			st.rate = null;
			st.sinTarifa = false;
			envioRestaurado = null;
			if ((teniaTarifa || ((sinDir || sinProductos) && $("#f-env") && num($("#f-env").value) > 0)) && $("#f-env")) {
				$("#f-env").value = "0";
				pintarSum();
				clearTimeout(borrVentaTimer);
				guardarBorradorVenta();
			}
			pintarEnvio();
			return;
		}
		try {
			const data = await post("shipping", {
				state: state,
				city: city,
				postcode: codigoPostal(),
				address: $("#f-dir").value.trim(),
				lines: st.lineas.map((l) => ({ id: l.vid, qty: l.n })),
				free: st.libres.map((f) => ({ name: f.name, price: f.price, qty: f.n }))
			});
			if (seq !== envioSeq) return;
			const rest = envioRestaurado;
			const previa = st.rate;
			envioRestaurado = null;
			st.rates = data.rates || [];
			st.sinTarifa = !st.rates.length; // Se preguntó y la tienda no cobra nada a ese destino: se dice, en vez de seguir pidiendo la ciudad.
			const matchRest = rest && rest.rate ? st.rates.find((r) => (rest.rate.id && r.id === rest.rate.id) || (rest.rate.method_id && r.method_id === rest.rate.method_id && String(r.instance_id || 0) === String(rest.rate.instance_id || 0))) : null;
			st.rate = matchRest || st.rates.find((r) => st.rate && r.id === st.rate.id) || st.rates[0] || null;
			if (st.rate && !(rest && rest.mantenerCosto)) $("#f-env").value = miles(redondear(st.rate.cost)) || "0";
			else if (!st.rate && previa && !(rest && rest.mantenerCosto) && $("#f-env")) $("#f-env").value = "0";
			pintarEnvio();
			pintarSum();
			programarBorradorVenta();
		} catch (e) {
			if (e.message !== "sesion" && seq === envioSeq) { st.rates = []; st.sinTarifa = false; envioRestaurado = null; pintarEnvio(); } // No se sabe si cobra o no: no se dice que no.
		}
	}
	function pintarEnvio() {
		$("#g-envio").hidden = sinEnvio();
		const box = $("#f-envio");
		box.innerHTML = "";
		if (!st.rates.length) {
			if (st.sinTarifa && st.lineas.length) {
				box.innerHTML = '<span class="hint">' + esc(cfg.shipping_setup ? __("The store has no shipping cost for this place yet. Type it below for this sale, or set it up once in Shipping costs.", "dox-pos") : __("The store has no shipping cost for this place. Type it below.", "dox-pos")) + "</span>";
				return;
			}
			box.innerHTML = '<span class="hint">' + (st.lineas.length ? esc(sprintf(__("Choose the %s and the city to see the store\u2019s shipping options.", "dox-pos"), (cfg.state_label || "state").toLowerCase())) : esc(__("Add products and set the city to see the shipping.", "dox-pos"))) + "</span>";
			return;
		}
		st.rates.forEach((r) => {
			const b = chip(r.label + " · " + dinero(r.cost), st.rate && st.rate.id === r.id, () => {
				st.rate = r;
				envioRestaurado = null;
				$("#f-env").value = miles(redondear(r.cost)) || "0";
				pintarEnvio();
				pintarSum();
				programarBorradorVenta();
			});
			box.appendChild(b);
		});
	}

	// ---------- la hoja: lo que se ajusta sin salir de la caja ----------
	// En el teléfono sube desde abajo y se baja arrastrándola por la cabecera (sigue al dedo, y al
	// soltarla decide por la velocidad: un empujón corto basta); en pantalla ancha es una tarjeta
	// centrada. Dentro lleva una pila de vistas que entran por la derecha y salen por donde vinieron.
	const hoja = { pila: [], foco: null, timer: 0 };
	const hojaAbierta = () => !!$("#sheet") && !$("#sheet").hidden;
	const hojaMovil = () => $("#app").clientWidth <= 760;
	function abrirHoja(vista) {
		const sh = $("#sheet");
		if (!sh) return;
		clearTimeout(hoja.timer);
		hoja.pila = [];
		// Al cerrar, el foco vuelve a quien la abrió; si fue una opción del menú del engranaje, que para entonces ya
		// está escondida, vuelve al engranaje.
		const act = document.activeElement;
		hoja.foco = act && act.closest && act.closest("#gearmenu") ? $("#gear") : act;
		$("#sheet-views").innerHTML = "";
		const card = $("#sheet-card");
		card.style.transform = "";
		sh.style.removeProperty("--drag");
		sh.classList.remove("out", "dragging");
		sh.hidden = false;
		empujar(vista);
		if (!card.contains(document.activeElement)) card.focus({ preventScroll: true }); // El foco entra en el diálogo: el lector de pantalla lo anuncia y Tab empieza dentro.
	}
	function cerrarHoja() {
		const sh = $("#sheet");
		if (!sh || sh.hidden || sh.classList.contains("out")) return;
		$("#sheet-card").style.transform = ""; // Si venía arrastrada, sale desde donde está: la transición parte de lo que hay en pantalla.
		sh.style.removeProperty("--drag");
		sh.classList.remove("dragging");
		sh.classList.add("out");
		hoja.timer = setTimeout(() => {
			sh.hidden = true;
			sh.classList.remove("out");
			$("#sheet-views").innerHTML = "";
			hoja.pila = [];
			const f = hoja.foco && hoja.foco.focus && document.contains(hoja.foco) && hoja.foco.getClientRects().length ? hoja.foco : $("#gear");
			if (f) f.focus({ preventScroll: true });
		}, 300);
	}
	function empujar(vista) {
		const actual = hoja.pila[hoja.pila.length - 1];
		if (actual) actual.scroll = ($("#sheet-views").lastElementChild || {}).scrollTop || 0;
		hoja.pila.push(vista);
		pintarVista(actual ? "der" : "");
	}
	// Vuelve una vista atrás (o varias). La que queda se pinta de nuevo, con lo que haya cambiado.
	function volver(n) {
		if (hoja.pila.length < 2) { cerrarHoja(); return; }
		for (let i = 0; i < (n || 1) && hoja.pila.length > 1; i++) hoja.pila.pop();
		pintarVista("izq");
	}
	function repintarVista() { pintarVista("igual"); }
	function pintarVista(desde) {
		const cont = $("#sheet-views");
		const vista = hoja.pila[hoja.pila.length - 1];
		if (!vista) return; // La hoja se cerró mientras llegaba una respuesta: no hay nada que pintar.
		const vieja = cont.lastElementChild;
		const el = document.createElement("div");
		el.className = "sheet-view";
		vista.pintar(el);
		const anim = desde === "der" || desde === "izq";
		if (anim) {
			el.classList.add(desde === "der" ? "from-right" : "from-left", "entering"); // Mientras entra no se puede pulsar: un doble toque en la fila anterior caía en la que llegaba.
			setTimeout(() => el.classList.remove("entering"), 340);
		}
		cont.appendChild(el);
		$("#sheet-title").textContent = vista.titulo;
		const atras = hoja.pila.length > 1;
		$("#sheet-back").hidden = !atras;
		$("#sheet-back-txt").textContent = atras ? (hoja.pila[hoja.pila.length - 2].corto || __("Back", "dox-pos")) : "";
		$("#sheet-done").hidden = atras;
		if (vieja) {
			if (anim) { vieja.classList.add(desde === "der" ? "to-left" : "to-right"); vieja.setAttribute("inert", ""); setTimeout(() => vieja.remove(), 340); }
			else vieja.remove();
		}
		if (anim) { void el.offsetWidth; el.classList.remove("from-right", "from-left"); } // Leer el ancho fija el punto de partida; al quitar la clase, entra.
		if (desde !== "der" && vista.scroll) el.scrollTop = vista.scroll;
		if (desde !== "igual") { const f = el.querySelector("[data-foco]"); if (f && !hojaMovil()) f.focus({ preventScroll: true }); } // En el teléfono no se abre el teclado sin que lo pidan. Sin desplazar: la vista todavía está entrando.
		// La fila que se pulsó se va con la vista vieja: si el foco se quedó en ella (o fuera), vuelve a la tarjeta, o el siguiente Tab caería en la página de detrás.
		const card = $("#sheet-card"), act = document.activeElement;
		if (!card.contains(act) || (vieja && vieja.contains(act))) card.focus({ preventScroll: true });
	}
	// Hacia dónde va un arrastre que se suelta con esa velocidad (px/s), como frena un desplazamiento.
	const proyectar = (v) => (v / 1000) * 0.998 / (1 - 0.998) * 0.12;
	// Más allá del tope sigue al dedo cada vez menos, en vez de pararse en seco.
	const gomita = (d, dim) => (d * dim * 0.55) / (dim + 0.55 * Math.abs(d));
	function armarHoja() {
		const sh = $("#sheet");
		if (!sh) return;
		const top = $("#sheet-top"), card = $("#sheet-card");
		let y0 = 0, dy = 0, activo = false, id = null, muestras = [];
		top.addEventListener("pointerdown", (e) => {
			if (activo || !hojaMovil() || e.target.closest("button")) return;
			activo = true; id = e.pointerId; y0 = e.clientY; dy = 0;
			muestras = [{ t: e.timeStamp, y: e.clientY }];
			try { top.setPointerCapture(id); } catch (err) { /* sin captura se sigue igual */ }
			sh.classList.add("dragging");
		});
		top.addEventListener("pointermove", (e) => {
			if (!activo || e.pointerId !== id) return; // Un segundo dedo no mueve la hoja.
			dy = e.clientY - y0;
			muestras.push({ t: e.timeStamp, y: e.clientY });
			if (muestras.length > 6) muestras.shift();
			const h = card.offsetHeight || 1;
			card.style.transform = "translateY(" + (dy >= 0 ? dy : -gomita(-dy, h) * 0.35) + "px)";
			sh.style.setProperty("--drag", String(Math.max(0, Math.min(1, dy / h))));
		});
		const soltar = (e) => {
			if (!activo || e.pointerId !== id) return;
			activo = false;
			const a = muestras[0], b = muestras[muestras.length - 1];
			const v = b.t > a.t && e.timeStamp - b.t < 100 ? ((b.y - a.y) / (b.t - a.t)) * 1000 : 0; // Si el dedo se paró antes de soltar, ya no lleva velocidad.
			sh.classList.remove("dragging");
			// Manda el sentido del gesto, no la posición: si al soltar iba hacia arriba, se queda.
			if (v >= 0 && dy + proyectar(v) > (card.offsetHeight || 1) * 0.4) cerrarHoja();
			else { card.style.transform = ""; sh.style.removeProperty("--drag"); }
		};
		top.addEventListener("pointerup", soltar);
		top.addEventListener("pointercancel", soltar);
		// El fondo cierra con un toque suyo, no con el final de un arrastre que empezó dentro: al soltar fuera una
		// selección de texto, el clic cae en el fondo y se llevaba lo escrito.
		let abajoEnFondo = false;
		sh.addEventListener("pointerdown", (e) => { abajoEnFondo = e.target === sh; });
		sh.addEventListener("click", (e) => { if (e.target === sh && abajoEnFondo) cerrarHoja(); });
		// Tab da la vuelta dentro de la hoja mientras está abierta.
		sh.addEventListener("keydown", (e) => {
			if (e.key !== "Tab") return;
			const f = Array.from(card.querySelectorAll('button, a[href], input, select, textarea')).filter((x) => !x.disabled && !x.closest("[inert]") && x.getClientRects().length);
			if (!f.length) { e.preventDefault(); return; }
			const act = document.activeElement;
			if (e.shiftKey && (act === f[0] || act === card)) { e.preventDefault(); f[f.length - 1].focus(); }
			else if (!e.shiftKey && act === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
		});
		$("#sheet-done").onclick = cerrarHoja;
		$("#sheet-back").onclick = () => volver();
	}

	// ---------- el engranaje ----------
	function armarEngranaje() {
		const g = $("#gear"), m = $("#gearmenu");
		if (!g || !m) return;
		let timer = 0;
		const cerrar = () => {
			if (m.hidden || m.classList.contains("out")) return;
			g.setAttribute("aria-expanded", "false");
			if (m.contains(document.activeElement)) g.focus({ preventScroll: true }); // El foco no se queda en una opción que se esconde.
			m.classList.add("out");
			timer = setTimeout(() => { m.hidden = true; m.classList.remove("out"); }, 130);
		};
		g.onclick = () => {
			if (!m.hidden && !m.classList.contains("out")) { cerrar(); return; }
			clearTimeout(timer);
			m.classList.remove("out");
			// Sale pegado al botón y crece desde él: hacia la izquierda si el botón está a la derecha (lo normal), o al revés.
			const a = $("#app").getBoundingClientRect(), r = g.getBoundingClientRect();
			const derecha = r.left + r.width / 2 - a.left >= a.width / 2;
			m.style.top = Math.round(r.bottom - a.top + 8) + "px";
			m.style.right = derecha ? Math.max(8, Math.round(a.right - r.right)) + "px" : "auto";
			m.style.left = derecha ? "auto" : Math.max(8, Math.round(r.left - a.left)) + "px";
			m.style.transformOrigin = derecha ? "top right" : "top left";
			m.hidden = false;
			g.setAttribute("aria-expanded", "true");
			const primera = m.querySelector("[role=menuitem]");
			if (primera) primera.focus({ preventScroll: true }); // El menú está al final de la página: sin esto, con el teclado no se llega.
		};
		m.addEventListener("keydown", (e) => {
			const its = Array.from(m.querySelectorAll("[role=menuitem]")), i = its.indexOf(document.activeElement), n = its.length;
			if (!n) return;
			if (e.key === "ArrowDown" || e.key === "ArrowUp") { e.preventDefault(); const baja = e.key === "ArrowDown"; its[i < 0 ? (baja ? 0 : n - 1) : (i + (baja ? 1 : n - 1)) % n].focus(); }
			else if (e.key === "Home") { e.preventDefault(); its[0].focus(); }
			else if (e.key === "End") { e.preventDefault(); its[n - 1].focus(); }
			else if (e.key === "Tab") cerrar();
		});
		document.addEventListener("pointerdown", (e) => { if (!m.hidden && !m.contains(e.target) && !g.contains(e.target)) cerrar(); });
		document.addEventListener("keydown", (e) => { if (e.key === "Escape" && !m.hidden) { cerrar(); g.focus(); } });
		m.addEventListener("click", (e) => { if (e.target.closest("[role=menuitem]")) cerrar(); });
		$("#gm-envios").onclick = abrirCostos;
	}

	// ---------- la barra de abajo del teléfono ----------
	// En pantalla estrecha las pestañas de arriba no caben y no se nota que se deslizan, así que bajan
	// a una barra como la de una app: las de todos los días a la vista y, si hay más de cinco, "Más"
	// abre una hoja con el resto. Cada botón solo pulsa su pestaña de #tabs, que sigue mandando
	// (la dirección, los enlaces del correo y las pestañas del Pro funcionan igual). El CSS decide
	// cuándo se ve: en el computador y la tableta se queda la fila de arriba.
	const ICONO = {
		panel: '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
		vender: '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
		entrada: '<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5"/><path d="M12 13v8"/>',
		pedidos: '<path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/>',
		producto: '<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L3 13V3h10l7.6 7.6a2 2 0 0 1 0 2.8z"/><circle cx="7.5" cy="7.5" r="1.3"/>',
		historial: '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
		asistente: '<path d="M12 3l1.9 5.6 5.6 1.9-5.6 1.9L12 18l-1.9-5.6L4.5 10.5l5.6-1.9z"/><path d="M19 2v4M17 4h4"/>',
		mostrador: '<rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V5a1 1 0 0 1 1-1h8a1 1 0 0 1 1 1v6"/><path d="M10 7h4M7 15h2M11 15h2M15 15h2"/>',
		mas: '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
		otra: '<circle cx="12" cy="12" r="8"/>',
	};
	const icono = (id) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONO[id] || ICONO.otra) + "</svg>";
	// Las pestañas de arriba con su icono (los mismos de la barra del teléfono), y los contadores
	// ("· 3", que escriben la caja y el Pro) como globito con el número solo.
	function vestirPestanas() {
		document.querySelectorAll("#tabs button").forEach((b) => {
			if (!b.querySelector("svg")) b.insertAdjacentHTML("afterbegin", icono(b.dataset.t));
			b.querySelectorAll("span").forEach((n) => {
				n.classList.add("tn");
				const limpiar = () => { const m = n.textContent.match(/^\s*·\s*(\d+)\s*$/); if (m) n.textContent = m[1]; };
				limpiar();
				new MutationObserver(limpiar).observe(n, { childList: true, characterData: true, subtree: true });
			});
		});
		// En una tableta no caben todas: la elegida se desliza a la vista.
		on("pestaña", (t) => { const b = document.querySelector('#tabs button[data-t="' + t + '"]'); if (b) b.scrollIntoView({ block: "nearest", inline: "nearest" }); });
	}
	// En el teléfono la barra de abajo se aparta mientras se escribe. Al tocar un botón, el campo soltaba el foco al
	// bajar el dedo, la barra volvía, el botón se corría y el toque caía en otro sitio. Aquí el campo lo suelta cuando el
	// toque ya es un clic de ese botón: antes de su acción (lo escrito queda anotado) y sin que nada se mueva a medias.
	function armarUnSoloToque() {
		const PULSABLE = "button,a[href],label,summary,[role=button],[role=option],tr[data-abre],input[type=checkbox],input[type=radio],input[type=file]";
		const CAMPO = "input:not([type=checkbox]):not([type=radio]):not([type=file]),textarea,select";
		let campo = null;
		document.addEventListener("mousedown", (e) => {
			campo = null;
			const a = document.activeElement;
			if (e.defaultPrevented || e.button !== 0 || $("#app").clientWidth > 620 || !a || !a.matches(CAMPO)) return;
			const b = e.target.closest(PULSABLE);
			if (!b || b.contains(a) || e.target.closest(CAMPO)) return;
			e.preventDefault();
			campo = a;
		});
		document.addEventListener("click", (e) => {
			const a = campo;
			campo = null;
			if (!a || document.activeElement !== a) return;
			const b = e.target.closest("button,a[href],summary,[tabindex],input");
			a.blur();
			if (b) b.focus({ preventScroll: true, focusVisible: false }); // Como al pulsarlo de siempre: el teclado y el lector siguen desde ahí, sin el aro.
		}, true);
	}
	function armarBarraMovil() {
		const nav = $("#tabbar"), tabs = Array.from(document.querySelectorAll("#tabs button")).filter((b) => !b.hidden); // Las escondidas (el cajero de mostrador) no bajan.
		if (!nav || tabs.length < 2) return; // Con una sola pestaña no hace falta barra.
		// Las de todos los días primero; las que traigan los añadidos, detrás.
		// Si la caja abre en el Panel (quien administra), el Panel va primero: el primer botón es el inicio.
		const ORDEN = cfg.open_tab === "panel" ? ["panel", "vender", "mostrador", "pedidos", "entrada", "historial", "producto"] : ["vender", "mostrador", "pedidos", "entrada", "panel", "historial", "producto"];
		const pos = (b) => { const i = ORDEN.indexOf(b.dataset.t); return i < 0 ? 99 : i; };
		const orden = tabs.slice().sort((a, b) => pos(a) - pos(b));
		const cabe = orden.length <= 5;
		const abajo = cabe ? orden : orden.slice(0, 4);
		const resto = cabe ? [] : tabs.filter((b) => !abajo.includes(b)); // En "Más", en el orden de arriba.
		// El nombre de la pestaña sin su contador (Pedidos · 3): el contador va aparte, como globito.
		const nombre = (b) => { const c = b.cloneNode(true); c.querySelectorAll("span").forEach((x) => x.remove()); return c.textContent.trim(); };
		const boton = (b) => '<button type="button" data-t="' + esc(b.dataset.t) + '" aria-pressed="false"><span class="tb-ic">' + icono(b.dataset.t) + '<span class="tb-n" hidden></span></span><span class="tb-l">' + esc(nombre(b)) + "</span></button>";
		nav.innerHTML = abajo.map(boton).join("") + (resto.length ? '<button type="button" data-t="mas" aria-pressed="false" aria-haspopup="dialog"><span class="tb-ic">' + icono("mas") + '<span class="tb-n" hidden></span></span><span class="tb-l">' + esc(nav.dataset.more || __("More", "dox-pos")) + "</span></button>" : "");
		nav.style.setProperty("--tb-cols", String(abajo.length + (resto.length ? 1 : 0)));
		document.body.classList.add("con-tabbar");

		// "Más": una hoja que sube desde abajo con las demás pestañas en grande.
		let mas = null;
		// El foco vuelve a "Más" solo si se cerró con el teclado: con el dedo no hace falta y se veía el anillo.
		const cerrarMas = (teclado) => {
			if (!mas || mas.hidden || mas.classList.contains("out")) return;
			mas.classList.add("out");
			setTimeout(() => { mas.hidden = true; mas.classList.remove("out"); mas.style.removeProperty("--y"); }, 260);
			const b = nav.querySelector('[data-t="mas"]');
			if (teclado === true && b) b.focus({ preventScroll: true });
			else if (mas.contains(document.activeElement)) document.activeElement.blur();
		};
		if (resto.length) {
			mas = document.createElement("div");
			mas.className = "masheet";
			mas.id = "masheet";
			mas.hidden = true;
			mas.innerHTML = '<div class="mas-card" role="dialog" aria-modal="true" aria-label="' + esc(nav.dataset.more || __("More", "dox-pos")) + '"><span class="sheet-grab" aria-hidden="true"></span><div class="mas-grid">' +
				resto.map((b) => '<button type="button" class="mas-it" data-t="' + esc(b.dataset.t) + '" aria-pressed="false"><span class="tb-ic">' + icono(b.dataset.t) + '<span class="tb-n" hidden></span></span>' + esc(nombre(b)) + "</button>").join("") + "</div></div>";
			$("#app").appendChild(mas);
			mas.addEventListener("click", (e) => {
				const it = e.target.closest(".mas-it");
				if (it) { const t = tabs.find((x) => x.dataset.t === it.dataset.t); if (t) t.click(); cerrarMas(); return; }
				if (e.target === mas) cerrarMas(); // Tocar fuera de la tarjeta.
			});
			// Bajarla arrastrando, como las hojas de iOS.
			const card = mas.firstElementChild;
			let y0 = null;
			card.addEventListener("touchstart", (e) => { y0 = e.touches[0].clientY; }, { passive: true });
			card.addEventListener("touchmove", (e) => { if (y0 === null) return; const dy = Math.max(0, e.touches[0].clientY - y0); mas.style.setProperty("--y", dy + "px"); }, { passive: true });
			card.addEventListener("touchend", (e) => { if (y0 === null) return; const dy = e.changedTouches[0].clientY - y0; y0 = null; if (dy > 70) cerrarMas(); else mas.style.removeProperty("--y"); });
			document.addEventListener("keydown", (e) => { if (e.key === "Escape" && mas && !mas.hidden) cerrarMas(true); });
		}
		nav.addEventListener("click", (e) => {
			const b = e.target.closest("button");
			if (!b) return;
			if (b.dataset.t === "mas") {
				if (!mas.hidden) { cerrarMas(); return; }
				mas.hidden = false;
				// Con el teclado (Enter o espacio: detail 0) el foco entra en la hoja; con el dedo, no.
				const p = mas.querySelector('.mas-it[aria-pressed="true"]') || mas.querySelector(".mas-it");
				if (p && e.detail === 0) p.focus({ preventScroll: true });
				return;
			}
			const t = tabs.find((x) => x.dataset.t === b.dataset.t);
			if (t) t.click();
			cerrarMas();
		});
		// Lo marcado sigue a la pestaña abierta, venga del toque, de un enlace o de "atrás".
		const marcar = (tab) => {
			const enMas = resto.some((b) => b.dataset.t === tab);
			nav.querySelectorAll("button").forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.t === tab || (enMas && b.dataset.t === "mas"))));
			if (mas) mas.querySelectorAll(".mas-it").forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.t === tab)));
		};
		on("pestaña", marcar);
		marcar(st.tab || "vender");
		// Los contadores (pedidos por atender, avisos del asistente) se copian de la pestaña de arriba.
		const contar = () => {
			let enMas = 0;
			tabs.forEach((b) => {
				const n = parseInt(Array.from(b.querySelectorAll("span")).map((x) => x.textContent).join("").replace(/\D/g, ""), 10) || 0;
				[nav, mas].forEach((root) => {
					const el = root && root.querySelector('[data-t="' + b.dataset.t + '"] .tb-n');
					if (el) { el.textContent = n > 99 ? "99+" : String(n); el.hidden = !n; }
				});
				if (resto.includes(b)) enMas += n;
			});
			const m = nav.querySelector('[data-t="mas"] .tb-n');
			if (m) { m.textContent = ""; m.hidden = !enMas; m.classList.toggle("dot", !!enMas); } // En "Más", un punto: el número está dentro.
		};
		new MutationObserver(contar).observe($("#tabs"), { subtree: true, childList: true, characterData: true });
		contar();
	}

	// ---------- los costos de envío, puestos desde la caja ----------
	// No hay tarifas propias: son las zonas y los métodos de envío de WooCommerce, con los cuatro casos
	// que usa casi cualquier tienda. Por eso cobra lo mismo el checkout de la web que la caja.
	const en = { data: null, ocupado: false };
	const IC = {
		flat: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.59 2.59A2 2 0 0 0 11.17 2H4a2 2 0 0 0-2 2v7.17a2 2 0 0 0 .59 1.42l8.7 8.7a2.43 2.43 0 0 0 3.42 0l6.58-6.58a2.43 2.43 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r=".6" fill="currentColor"/></svg>',
		weight: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="5" r="3"/><path d="M6.5 8a2 2 0 0 0-1.9 1.46L2.1 18.5A2 2 0 0 0 4 21h16a2 2 0 0 0 1.93-2.54L19.4 9.5A2 2 0 0 0 17.48 8z"/></svg>',
		free: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5C11 3 12 8 12 8s1-5 4.5-5a2.5 2.5 0 0 1 0 5"/></svg>',
		pickup: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m2 7 4.41-4.41A2 2 0 0 1 7.83 2h8.34a2 2 0 0 1 1.42.59L22 7"/><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M15 22v-4a2 2 0 0 0-2-2h-2a2 2 0 0 0-2 2v4"/><path d="M2 7h20"/><path d="M22 7v3a2 2 0 0 1-2 2a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 16 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 12 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 8 12a2.7 2.7 0 0 1-1.59-.63.7.7 0 0 0-.82 0A2.7 2.7 0 0 1 4 12a2 2 0 0 1-2-2V7"/></svg>',
		other: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/></svg>',
		go: '<svg class="chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>',
		plus: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
		check: '<span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>',
		minus: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14"/></svg>',
	};
	const tiposEnvio = () => [
		{ id: "flat", nombre: __("Fixed price", "dox-pos"), que: __("The same for every order.", "dox-pos"), titulo: __("Shipping", "dox-pos") },
		{ id: "weight", nombre: __("By weight", "dox-pos"), que: __("Heavier orders pay more.", "dox-pos"), titulo: __("Shipping", "dox-pos") },
		{ id: "free", nombre: __("Free shipping", "dox-pos"), que: __("Always, or from an amount.", "dox-pos"), titulo: __("Free shipping", "dox-pos") },
		{ id: "pickup", nombre: __("Store pickup", "dox-pos"), que: __("The customer collects it.", "dox-pos"), titulo: __("Store pickup", "dox-pos") }, // "Pickup" a secas ya es otra cosa en los ajustes (un canal que se entrega en mano).
	];
	const nombreTipo = (r) => { const t = tiposEnvio().find((x) => x.id === r.type); return t ? t.nombre : (r.label || ""); };
	const nombreZona = (z) => (z.scope === "rest" ? __("Everywhere else", "dox-pos") : (z.name || z.where));
	// Un importe en moneda base sin los decimales cuando son ceros ("$6", no "$6.00"): las tarifas de WooCommerce van en moneda base (MB).
	const dineroCorto = (n) => {
		const v = Number(n) || 0;
		const txt = MB.decimals > 0 && v === Math.round(v) ? dineroB(v).replace(MB.decimal + "0".repeat(MB.decimals), "") : dineroB(v);
		return cfg.base_currency && cfg.base_currency !== CAJA ? txt + " " + cfg.base_currency : txt;
	};
	// Lo que dice una fila a la derecha: "$6", "from $150", "$6 to $16"...
	function resumenCosto(r) {
		if (!r.editable) return r.why === "formula" ? __("Formula", "dox-pos") : (r.why === "coupon" ? __("With coupon", "dox-pos") : "");
		if (r.type === "flat") return dineroCorto(r.cost);
		if (r.type === "pickup") return r.cost ? dineroCorto(r.cost) : __("Free", "dox-pos");
		if (r.type === "free") return r.min ? sprintf(__("from %s", "dox-pos"), dineroCorto(r.min)) : __("Always", "dox-pos");
		const v = (r.tiers || []).map((t) => t.cost);
		if (r.over !== "" && r.over != null) v.push(r.over);
		if (!v.length) return "";
		const a = Math.min.apply(null, v), b = Math.max.apply(null, v);
		return a === b ? dineroCorto(a) : sprintf(__("%1$s to %2$s", "dox-pos"), dineroCorto(a), dineroCorto(b));
	}
	async function abrirCostos() {
		if (sinRed()) { toast(__("Setting the shipping costs needs a connection.", "dox-pos")); return; }
		// Siempre se pide de nuevo (pudo cambiar en WooCommerce o en otra pestaña), y mientras llega la lista dice que
		// está cargando: con los datos de la vez anterior a la vista, la respuesta repintaba la pantalla en la que ya se
		// estaba escribiendo y se llevaba lo escrito.
		en.data = null;
		en.ocupado = false; // Si una petición anterior se quedó colgada (mala señal), abrir de nuevo la hoja devuelve los botones.
		const vista = vistaCostos();
		abrirHoja(vista);
		try {
			const d = await api("shipping/setup");
			if (!hojaAbierta() || hoja.pila[0] !== vista) return; // Se cerró, o se volvió a abrir y esta respuesta es de la vez anterior.
			en.data = d;
			if (hoja.pila.length === 1) repintarVista();
		} catch (e) {
			if (e.message !== "sesion" && hoja.pila[0] === vista) { toast(e.message); cerrarHoja(); }
		}
	}
	// Guardar o borrar devuelve la pantalla entera ya con el cambio: se vuelve a la lista y la venta
	// que esté abierta pregunta otra vez cuánto cuesta su envío.
	async function mandarCostos(btn, texto, fn, atras) {
		if (en.ocupado) { toast(__("Saving\u2026", "dox-pos")); return; } // Uno cada vez (Guardar y Borrar son dos botones de la misma pantalla), y se dice: un botón que no hace nada parece roto.
		en.ocupado = true;
		const vista = hoja.pila[hoja.pila.length - 1];
		const soltar = ocupar(btn, texto);
		btn.disabled = true;
		try {
			en.data = await fn();
			st.rate = null;
			programarEnvio();
			// El aviso de "sin peso" del formulario de producto, al día sin recargar la página.
			if (pr.form) pr.form.weight_matters = (en.data.zones || []).some((z) => z.rates.some((r) => r.type === "weight" && r.enabled));
			// Se vuelve a la lista desde la pantalla que guardó. Si mientras tanto se pulsó Atrás, ya no es la de arriba:
			// no se retrocede otra vez (cerraba la hoja sola).
			if (hojaAbierta() && hoja.pila.length) { if (hoja.pila[hoja.pila.length - 1] === vista) volver(atras || 1); else if (hoja.pila.length === 1) repintarVista(); } // Otra pantalla abierta encima no se repinta: se llevaría lo que se esté escribiendo; la lista se pone al día al volver a ella.
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
		}
		en.ocupado = false;
		soltar();
		btn.disabled = false;
	}
	function vistaCostos() {
		return {
			titulo: __("Shipping costs", "dox-pos"),
			corto: __("Costs", "dox-pos"),
			pintar(el) {
				const d = en.data;
				if (!d) { el.innerHTML = '<div class="sh-load"><span class="spin" aria-hidden="true"></span>' + esc(__("Loading…", "dox-pos")) + "</div>"; return; }
				const zonas = d.zones || [];
				const resto = zonas.find((z) => z.scope === "rest");
				const vacio = zonas.length <= 1 && !(resto && resto.rates.length);
				let h = '<p class="sh-lead">' + esc(__("What shipping costs. The register and the web store checkout charge the same, because both read it from here.", "dox-pos")) + "</p>";
				if (vacio) {
					h += '<div class="sh-empty"><span class="sh-empty-ic">' + IC.other + "</span><h4>" + esc(__("No shipping costs yet", "dox-pos")) + "</h4><p>" + esc(sprintf(__("Start with all of %s: one price, by weight, or free from an amount. You can split it by region later.", "dox-pos"), d.country_name)) + '</p><button type="button" class="go" id="sh-start">' + esc(sprintf(__("Start with %s", "dox-pos"), d.country_name)) + "</button></div>";
				} else {
					zonas.forEach((z) => {
						h += '<section class="sh-zone"><div class="sh-zhead"><h4>' + esc(nombreZona(z)) + "</h4>" + (z.scope !== "rest" ? '<button type="button" class="undo" data-zona="' + z.id + '">' + esc(__("Edit", "dox-pos")) + "</button>" : "") + "</div>" +
							(z.scope !== "rest" && z.where && z.where !== z.name ? '<p class="sh-where">' + esc(z.where) + "</p>" : "") + '<div class="rows">';
						z.rates.forEach((r) => {
							h += '<button type="button" class="row' + (r.enabled ? "" : " off") + '" data-z="' + z.id + '" data-r="' + r.id + '"><span class="row-ic">' + (IC[r.type] || IC.other) + '</span><span class="row-main"><b>' + esc(r.title || nombreTipo(r)) + "</b>" + ((t2) => (t2 ? "<i>" + esc(t2) + "</i>" : ""))([r.title && r.title !== nombreTipo(r) ? nombreTipo(r) : "", r.enabled ? "" : __("Off", "dox-pos")].filter(Boolean).join(" · ")) + '</span><span class="row-val">' + esc(resumenCosto(r)) + "</span>" + IC.go + "</button>";
						});
						h += '<button type="button" class="row add" data-add="' + z.id + '"><span class="row-ic">' + IC.plus + '</span><span class="row-main"><b>' + esc(__("Add a cost", "dox-pos")) + "</b></span></button></div>" +
							(z.rates.some((r) => r.enabled) ? "" : '<p class="hint">' + esc(z.scope === "rest" ? __("Without a cost here, a place that no zone covers gets no shipping option.", "dox-pos") : __("Without a cost here, these places get no shipping option: the store does not fall back to another zone.", "dox-pos")) + "</p>") + "</section>";
					});
					if (Object.keys(d.states || {}).length || !zonas.some((z) => z.scope === "country")) h += '<button type="button" class="go alt" id="sh-zona">' + esc(__("Add a zone", "dox-pos")) + "</button>"; // En un país sin regiones y con su zona ya puesta no queda nada que añadir desde aquí.
				}
				h += '<p class="sh-note">' + esc(__("Formulas, coupons and zones for other countries are set in WooCommerce.", "dox-pos")) + ' <a href="' + esc(d.wc_url) + '" target="_blank" rel="noopener">' + esc(__("Open it", "dox-pos")) + "</a></p>";
				el.innerHTML = h;
				const zona = (id) => zonas.find((z) => String(z.id) === String(id));
				el.querySelectorAll("[data-r]").forEach((b) => { b.onclick = () => { const z = zona(b.dataset.z); empujar(vistaCosto(z, z.rates.find((r) => String(r.id) === b.dataset.r), null)); }; });
				el.querySelectorAll("[data-add]").forEach((b) => { b.onclick = () => empujar(vistaTipos(zona(b.dataset.add))); });
				el.querySelectorAll("[data-zona]").forEach((b) => { b.onclick = () => empujar(vistaZona(zona(b.dataset.zona))); });
				// Ojo: la vista se pinta antes de colgarse del documento, así que todo se busca dentro de ella (el), no con $().
				const masZona = el.querySelector("#sh-zona"), empezar = el.querySelector("#sh-start");
				if (masZona) masZona.onclick = () => empujar(vistaZona(null));
				if (empezar) empezar.onclick = async (e) => {
					const btn = e.currentTarget;
					const soltar = ocupar(btn, __("Saving…", "dox-pos"));
					btn.disabled = true;
					try {
						en.data = await post("shipping/zones", { scope: "country" });
						if (!hojaAbierta() || !hoja.pila.length) return; // La cerraron mientras guardaba.
						const z = en.data.zones.find((x) => x.scope === "country") || en.data.zones[0];
						repintarVista();
						empujar(vistaTipos(z));
					} catch (err) {
						if (err.message !== "sesion") toast(err.message);
						soltar();
						btn.disabled = false;
					}
				};
			},
		};
	}
	// Cómo se cobra: las cuatro maneras, cada una con lo que hace.
	function vistaTipos(z) {
		return {
			titulo: __("New cost", "dox-pos"),
			corto: __("Back", "dox-pos"),
			pintar(el) {
				el.innerHTML = '<p class="sh-lead">' + esc(sprintf(__("%s: how is shipping charged?", "dox-pos"), nombreZona(z))) + '</p><div class="rows">' +
					tiposEnvio().map((t) => '<button type="button" class="row tall" data-t="' + t.id + '"><span class="row-ic">' + IC[t.id] + '</span><span class="row-main"><b>' + esc(t.nombre) + "</b><i>" + esc(t.que) + "</i></span>" + IC.go + "</button>").join("") + "</div>";
				el.querySelectorAll("[data-t]").forEach((b) => { b.onclick = () => empujar(vistaCosto(z, null, b.dataset.t)); });
			},
		};
	}
	// Un campo de importe en la moneda base de la tienda (WooCommerce guarda las tarifas de envío en moneda base, MB).
	function campoImporte(id, valor, extra) {
		const izq = String(MB.pos).indexOf("left") === 0;
		return '<span class="uwrap' + (izq ? " pre" : "") + '"><input id="' + id + '" inputmode="' + IMB + '" autocomplete="off" placeholder="0" value="' + esc(valor === "" || valor == null ? "" : (milesB(redondearB(valor)) || "0")) + '"' + (extra || "") + "><i>" + esc(MB.symbol) + "</i></span>";
	}
	// Un costo: nuevo (r null, con su tipo) o uno que ya existe.
	function vistaCosto(z, r, tipo) {
		const nuevo = !r;
		const t = nuevo ? tipo : r.type;
		const def = tiposEnvio().find((x) => x.id === t);
		const u = (en.data && en.data.weight_unit) || (cfg.units || {}).weight || "kg";
		// Los tramos con que se empieza: los pesos ya puestos, para que solo falte el precio.
		const arranque = { g: [500, 2000], oz: [8, 32] }[u] || [1, 5];
		let tramos = nuevo ? arranque.map((x) => ({ up_to: x, cost: "" })) : (r.tiers || []).map((x) => ({ up_to: x.up_to, cost: x.cost }));
		return {
			titulo: nuevo ? def.nombre : (r.title || nombreTipo(r)),
			corto: __("Back", "dox-pos"),
			pintar(el) {
				let h = "";
				if (!nuevo && !r.editable) {
					const por = r.why === "formula" ? sprintf(__("Its price is a formula (%s), so it is changed in WooCommerce. Here you can turn it on or off.", "dox-pos"), r.formula) : (r.why === "coupon" ? __("It asks for a coupon, so it is changed in WooCommerce. Here you can turn it on or off.", "dox-pos") : sprintf(__("It comes from another plugin (%s) and is set up there. Here you can turn it on or off.", "dox-pos"), r.label));
					h += '<p class="fwarn">' + esc(por) + "</p>";
				} else {
					h += '<div class="grp"><div class="field"><label for="sh-nom">' + esc(__("Name", "dox-pos")) + '</label><input id="sh-nom" autocomplete="off" value="' + esc(nuevo ? def.titulo : r.title) + '"><p class="hint">' + esc(__("What the customer reads when choosing the shipping.", "dox-pos")) + "</p></div></div>";
					if (t === "flat" || t === "pickup") {
						h += '<div class="grp"><div class="field"><label for="sh-cost">' + esc(__("Price", "dox-pos")) + "</label>" + campoImporte("sh-cost", nuevo ? "" : r.cost, " data-foco") + (t === "pickup" ? '<p class="hint">' + esc(__("Most stores leave it at zero.", "dox-pos")) + "</p>" : "") + "</div></div>";
					} else if (t === "free") {
						h += '<div class="grp"><div class="field"><label for="sh-min">' + esc(__("Free from", "dox-pos")) + "</label>" + campoImporte("sh-min", nuevo || !r.min ? "" : r.min, " data-foco") + '<p class="hint">' + esc(__("The order has to reach this amount. Empty: shipping is always free.", "dox-pos")) + "</p></div></div>";
					} else {
						h += '<div class="grp"><h4>' + esc(__("Weight ranges", "dox-pos")) + '</h4><div id="sh-tramos"></div><p class="ferr" id="sh-terr" role="alert" hidden></p><button type="button" class="undo sh-mas" id="sh-mas">' + IC.plus + esc(__("Add a range", "dox-pos")) + "</button></div>" +
							'<div class="grp"><h4>' + esc(__("Heavier than that", "dox-pos")) + '</h4><div class="g2k"><div class="field"><label for="sh-over">' + esc(__("Price", "dox-pos")) + "</label>" + campoImporte("sh-over", nuevo ? "" : r.over) + '</div><div class="field"><label for="sh-extra">' + esc(sprintf(__("Plus, per extra %s", "dox-pos"), u)) + "</label>" + campoImporte("sh-extra", nuevo ? "" : r.extra) + '</div></div><p class="hint">' + esc(__("Empty: an order heavier than the last range pays what the last range says.", "dox-pos")) + "</p></div>";
					}
				}
				h += '<div class="grp"><label class="switch"><input type="checkbox" id="sh-on"' + (nuevo || r.enabled ? " checked" : "") + '><span class="switch-ui" aria-hidden="true"></span><span>' + esc(__("Offer it to customers", "dox-pos")) + "<i>" + esc(__("Off: it stays saved, but nobody sees it.", "dox-pos")) + "</i></span></label></div>" +
					'<div class="sh-foot"><button type="button" class="go" id="sh-ok">' + esc(nuevo ? __("Add this cost", "dox-pos") : __("Save", "dox-pos")) + "</button>" + (nuevo || !r.editable ? "" : '<button type="button" class="sh-del" id="sh-del">' + esc(__("Delete this cost", "dox-pos")) + "</button>") + "</div>"; // Lo que aquí no se sabe volver a armar (una fórmula, el método de otro plugin) no se borra desde aquí: se apaga, que tiene vuelta.
				el.innerHTML = h;
				el.querySelectorAll(".uwrap input").forEach((i) => i.addEventListener("input", () => formatearMiles(i, true, MB)));
				const caja = el.querySelector("#sh-tramos");
				const leer = () => Array.from(caja.querySelectorAll(".tramo")).map((f) => ({ up_to: f.querySelector(".tw").value, cost: f.querySelector(".tc").value }));
				// El precio de un tramo llega del servidor como número (6.5) y de los campos como texto en moneda base:
				// numB() usa los decimales de la moneda base (MB), evitando multiplicar ×100 cuando la caja está en zona sin decimales.
				const pintarTramos = (foco) => {
					caja.innerHTML = tramos.map((x, i) => '<div class="tramo"><span class="tl">' + esc(__("Up to", "dox-pos")) + '</span><span class="uwrap"><input class="tw" inputmode="decimal" autocomplete="off" aria-label="' + esc(sprintf(__("Weight of range %d", "dox-pos"), i + 1)) + '" value="' + esc(verMedida(medida(x.up_to))) + '"><i>' + esc(u) + "</i></span>" +
						campoImporte("sh-t" + i, x.cost === "" ? "" : (typeof x.cost === "number" ? x.cost : numB(x.cost)), ' class="tc" aria-label="' + esc(sprintf(__("Price of range %d", "dox-pos"), i + 1)) + '"') +
						'<button type="button" class="tx" data-i="' + i + '" aria-label="' + esc(sprintf(__("Remove range %d", "dox-pos"), i + 1)) + '">' + IC.minus + "</button></div>").join("");
					caja.querySelectorAll(".tc").forEach((i) => i.addEventListener("input", () => formatearMiles(i, true, MB))); // Un tramo puede costar cero.
					caja.querySelectorAll("input").forEach((i) => i.addEventListener("input", () => { i.closest(".tramo").classList.remove("bad"); el.querySelector("#sh-terr").hidden = true; }));
					caja.querySelectorAll(".tx").forEach((b) => { b.onclick = () => { tramos = leer(); tramos.splice(+b.dataset.i, 1); pintarTramos(); }; });
					if (foco) { const f = caja.querySelectorAll(".tw"); if (f.length) f[f.length - 1].focus(); }
				};
				if (caja) {
					pintarTramos();
					el.querySelector("#sh-mas").onclick = () => { tramos = leer(); tramos.push({ up_to: "", cost: "" }); pintarTramos(true); };
				}
				el.querySelector("#sh-ok").onclick = (e) => {
					const body = { enabled: el.querySelector("#sh-on").checked };
					if (nuevo) body.type = t;
					if (nuevo || r.editable) {
						body.title = el.querySelector("#sh-nom").value.trim() || def.titulo;
						if (t === "flat" || t === "pickup") body.cost = numB(el.querySelector("#sh-cost").value);
						else if (t === "free") body.min = numB(el.querySelector("#sh-min").value);
						else {
							const filas = leer().filter((f) => f.up_to.trim() || f.cost.trim());
							const over = el.querySelector("#sh-over").value.trim();
							// Lo que falta se dice junto a los tramos, y el tramo que falla se marca: un aviso flotante no dice cuál es.
							const avisar = (msg, malas) => {
								const pe = el.querySelector("#sh-terr");
								pe.textContent = msg;
								pe.hidden = false;
								(malas || []).forEach((f) => f.classList.add("bad"));
								const foco = malas && malas.length ? (malas[0].querySelector(".tw").value.trim() && medida(malas[0].querySelector(".tw").value) ? malas[0].querySelector(".tc") : malas[0].querySelector(".tw")) : caja.querySelector(".tw");
								if (foco) foco.focus(); else pe.scrollIntoView({ block: "center" });
							};
							const malas = Array.from(caja.querySelectorAll(".tramo")).filter((f) => { const w = f.querySelector(".tw").value.trim(), c = f.querySelector(".tc").value.trim(); return (w || c) && (!medida(w) || !c); });
							if (malas.length) { avisar(__("Every range needs its weight and its price.", "dox-pos"), malas); return; }
							if (!filas.length && !over) { avisar(__("Add at least one weight range with its price.", "dox-pos")); return; }
							body.tiers = filas.map((f) => [medida(f.up_to), numB(f.cost)]);
							body.over = over ? numB(over) : "";
							body.extra = el.querySelector("#sh-extra").value.trim() ? numB(el.querySelector("#sh-extra").value) : "";
						}
					}
					mandarCostos(e.currentTarget, __("Saving…", "dox-pos"), () => post("shipping/zones/" + z.id + "/rates" + (nuevo ? "" : "/" + r.id), body), nuevo ? 2 : 1);
				};
				const del = el.querySelector("#sh-del");
				if (del) del.onclick = async (e) => {
					const btn = e.currentTarget;
					if (!(await preguntar(sprintf(__("Delete %s? The web store stops offering it too.", "dox-pos"), r.title || nombreTipo(r)), __("Yes, delete it", "dox-pos"), __("No", "dox-pos")))) return;
					mandarCostos(btn, __("Deleting…", "dox-pos"), () => api("shipping/zones/" + z.id + "/rates/" + r.id, { method: "DELETE" }));
				};
			},
		};
	}
	// Una zona: todo el país de la tienda, o solo algunas de sus regiones.
	function vistaZona(z) {
		const d = en.data;
		const nueva = !z;
		const estados = Object.keys(d.states || {});
		const hayPais = d.zones.some((x) => x.scope === "country" && (nueva || x.id !== z.id));
		const fija = !nueva && z.scope === "custom"; // Otros países o códigos postales: sus lugares se cambian en WooCommerce.
		let scope = nueva ? (hayPais && estados.length ? "states" : "country") : z.scope;
		let elegidos = nueva ? [] : (z.states || []).slice();
		let busca = "";
		return {
			titulo: nueva ? __("New zone", "dox-pos") : nombreZona(z),
			corto: __("Back", "dox-pos"),
			pintar(el) {
				let h = "";
				if (fija) h += '<p class="fwarn">' + esc(sprintf(__("This zone covers %s. Its places are changed in WooCommerce; here you can rename it, and set its costs from the list.", "dox-pos"), z.where)) + "</p>";
				else {
					h += '<div class="grp"><h4>' + esc(__("Where", "dox-pos")) + '</h4><div class="rows" role="radiogroup">' +
						'<button type="button" class="row" role="radio" data-s="country"' + (hayPais ? " disabled" : "") + '><span class="row-main"><b>' + esc(sprintf(__("All of %s", "dox-pos"), d.country_name)) + "</b>" + (hayPais ? "<i>" + esc(__("It already has its zone.", "dox-pos")) + "</i>" : "") + "</span>" + IC.check + "</button>" +
						(estados.length ? '<button type="button" class="row" role="radio" data-s="states"><span class="row-main"><b>' + esc(sprintf(__("Only part of %s", "dox-pos"), d.country_name)) + "</b><i>" + esc(__("It goes before the zone of the whole country: those places pay what this one says.", "dox-pos")) + "</i></span>" + IC.check + "</button>" : "") + "</div></div>" +
						'<div class="grp" id="sh-estados" hidden><h4>' + esc(d.state_label) + ' <span class="cnt" id="sh-nsel"></span></h4>' + (estados.length > 12 ? '<input type="search" id="sh-busca" placeholder="' + esc(__("Search", "dox-pos")) + '" autocomplete="off" aria-label="' + esc(__("Search", "dox-pos")) + '">' : "") + '<div class="rows checks mt" id="sh-lista"></div><p class="ferr" id="sh-zerr" role="alert" hidden></p></div>';
				}
				h += '<div class="grp"><div class="field"><label for="sh-znom">' + esc(__("Name", "dox-pos")) + ' <span class="cnt">' + esc(fija ? "" : __("optional", "dox-pos")) + '</span></label><input id="sh-znom" autocomplete="off" value="' + esc(nueva ? "" : z.name) + '"><p class="hint">' + esc(__("Only you see it. Empty: it takes the name of its places.", "dox-pos")) + "</p></div></div>" +
					'<div class="sh-foot"><button type="button" class="go" id="sh-zok">' + esc(nueva ? __("Create the zone", "dox-pos") : __("Save", "dox-pos")) + "</button>" + (nueva ? "" : '<button type="button" class="sh-del" id="sh-zdel">' + esc(__("Delete this zone", "dox-pos")) + "</button>") + "</div>";
				el.innerHTML = h;
				const pintarLista = () => {
					const box = el.querySelector("#sh-lista");
					if (!box) return;
					const q = busca.trim().toLowerCase();
					const otras = {}; // Las regiones que ya tiene otra zona, con su nombre.
					d.zones.forEach((x) => { if (x.scope === "states" && (nueva || x.id !== z.id)) x.states.forEach((s) => { otras[s] = x.name; }); });
					box.innerHTML = estados.filter((k) => !q || d.states[k].toLowerCase().indexOf(q) >= 0).map((k) => '<button type="button" class="row" role="checkbox" aria-checked="' + (elegidos.includes(k) ? "true" : "false") + '" data-k="' + esc(k) + '"' + (otras[k] ? " disabled" : "") + '><span class="row-main"><b>' + esc(d.states[k]) + "</b>" + (otras[k] ? "<i>" + esc(sprintf(__("Already in %s", "dox-pos"), otras[k])) + "</i>" : "") + "</span>" + IC.check + "</button>").join("") || '<p class="hint">' + esc(__("Nothing matches.", "dox-pos")) + "</p>";
					box.querySelectorAll("[data-k]").forEach((b) => { b.onclick = () => { const k = b.dataset.k; if (elegidos.includes(k)) elegidos = elegidos.filter((x) => x !== k); else elegidos.push(k); b.setAttribute("aria-checked", elegidos.includes(k) ? "true" : "false"); el.querySelector("#sh-zerr").hidden = true; contar(); }; });
				};
				const contar = () => { const n = el.querySelector("#sh-nsel"); if (n) n.textContent = elegidos.length ? sprintf(_n("%d chosen", "%d chosen", elegidos.length, "dox-pos"), elegidos.length) : ""; };
				const pintarScope = () => {
					el.querySelectorAll("[data-s]").forEach((b) => b.setAttribute("aria-checked", b.dataset.s === scope ? "true" : "false"));
					const g = el.querySelector("#sh-estados");
					if (g) g.hidden = scope !== "states";
				};
				el.querySelectorAll("[data-s]").forEach((b) => { b.onclick = () => { scope = b.dataset.s; pintarScope(); }; });
				const bq = el.querySelector("#sh-busca");
				if (bq) bq.addEventListener("input", () => { busca = bq.value; pintarLista(); });
				if (bq) bq.addEventListener("keydown", (e) => { if (e.key === "Escape" && bq.value) { e.stopPropagation(); bq.value = ""; busca = ""; pintarLista(); } }); // Con algo escrito, Escape lo borra; sin nada, vuelve atrás como en el resto de la hoja.
				pintarScope();
				pintarLista();
				contar();
				el.querySelector("#sh-zok").onclick = (e) => {
					if (!fija && scope === "states" && !elegidos.length) { const pe = el.querySelector("#sh-zerr"); pe.textContent = sprintf(__("Choose at least one: %s.", "dox-pos"), d.state_label); pe.hidden = false; pe.scrollIntoView({ block: "center", behavior: "smooth" }); return; }
					mandarCostos(e.currentTarget, __("Saving…", "dox-pos"), () => post("shipping/zones" + (nueva ? "" : "/" + z.id), { name: el.querySelector("#sh-znom").value.trim(), scope: scope, states: elegidos }));
				};
				const del = el.querySelector("#sh-zdel");
				if (del) del.onclick = async (e) => {
					const btn = e.currentTarget;
					const n = z.rates.length;
					if (!(await preguntar(n ? sprintf(_n("Delete the zone %1$s with its %2$d cost? The web store stops offering it too.", "Delete the zone %1$s with its %2$d costs? The web store stops offering them too.", n, "dox-pos"), nombreZona(z), n) : sprintf(__("Delete the zone %s?", "dox-pos"), nombreZona(z)), __("Yes, delete it", "dox-pos"), __("No", "dox-pos")))) return;
					mandarCostos(btn, __("Deleting…", "dox-pos"), () => api("shipping/zones/" + z.id, { method: "DELETE" }));
				};
			},
		};
	}

	// Mientras se guarda, el botón lo dice y no se puede volver a tocar.
	function ocupar(btn, texto) {
		const antes = btn.textContent;
		btn.textContent = texto;
		btn.setAttribute("aria-busy", "true");
		return () => { btn.textContent = antes; btn.removeAttribute("aria-busy"); };
	}

	// ---------- registrar la venta o apartar ----------
	// "Venta de otro día" (solo quien administra): una fecha de los últimos 7 días y el motivo. El servidor lo vuelve a revisar todo.
	const otroDiaAbierto = () => !!$("#f-otrodia-box") && !$("#f-otrodia-box").hidden;
	// Los días que admite, con el reloj de la tienda (el de la página pudo abrirse hace días); el servidor decide de todos modos.
	function ventanaOtroDia() {
		const b = cfg.backdate, f = (t) => new Date(t).toISOString().slice(0, 10);
		const hoy = new Date(Date.now() + (+b.offset || 0) * 1000);
		const dia = Date.UTC(hoy.getUTCFullYear(), hoy.getUTCMonth(), hoy.getUTCDate());
		return { min: f(dia - 7 * 864e5), max: f(dia - 864e5) };
	}
	function ponerOtroDia(abrir) {
		if (!$("#f-otrodia-box")) return;
		if (abrir) {
			const w = ventanaOtroDia();
			$("#f-od-fecha").min = w.min;
			$("#f-od-fecha").max = w.max;
		}
		$("#f-otrodia-box").hidden = !abrir;
		$("#f-otrodia").setAttribute("aria-expanded", abrir ? "true" : "false");
		if (!abrir) { $("#f-od-fecha").value = ""; $("#f-od-motivo").value = ""; }
	}
	async function cerrar(hold, op) {
		if (st.ocupado || st.preparando || !hayVenta()) return;
		let otroDia = null;
		if (otroDiaAbierto()) {
			otroDia = { date: $("#f-od-fecha").value, reason: $("#f-od-motivo").value.trim() };
			if (hold) { toast(__("A layaway cannot be from another day. Close \u201cSale from another day\u201d first.", "dox-pos")); return; }
			if (!otroDia.date) { toast(__("Choose the day the sale was made.", "dox-pos")); $("#f-od-fecha").focus(); return; }
			if (!otroDia.reason) { toast(__("Write why the sale is recorded late.", "dox-pos")); $("#f-od-motivo").focus(); return; }
			if (sinRed()) { toast(__("A sale from another day needs a connection.", "dox-pos")); return; }
		}
		if (hold && !$("#f-tel").value.trim()) {
			toast(__("A layaway needs the customer\u2019s phone number.", "dox-pos"));
			$("#f-tel").focus();
			return;
		}
		if (cfg.tax_extra && (st.lineas.length || st.libres.length) && st.taxKey !== huellaImpuesto() && !sinRed()) {
			st.preparando = true;
			pintarSum();
			let cambio = false;
			try {
				for (let intento = 0; intento < 2 && (st.lineas.length || st.libres.length) && st.taxKey !== huellaImpuesto() && !sinRed(); intento++) {
					const k0 = huellaImpuesto();
					await cargarImpuesto(true);
					cambio = huellaImpuesto() !== k0;
					if (!cambio) break; // No cambió el carrito (cotizó bien o falló temporalmente el servidor): no culpar al carrito.
				}
			} finally {
				st.preparando = false;
				pintarSum();
			}
			if (st.ocupado || !hayVenta()) return;
			if (cambio && (st.lineas.length || st.libres.length) && st.taxKey !== huellaImpuesto() && !sinRed()) {
				toast(__("The order changed while calculating tax. Try again.", "dox-pos"));
				return;
			}
		}
		const tt = totales();
		const telActual = $("#f-tel").value.trim();
		if ((st.abono || tt.cred) && !telActual) {
			toast(__("Write the customer’s phone: the store credit is kept under it.", "dox-pos"));
			$("#f-tel").focus();
			return;
		}
		if (tt.cred && telActual !== saldoPedido) {
			st.usar = 0; st.usarTodo = false; st.saldo = null; pintarSum();
			toast(__("The phone number changed: check the customer’s store credit before charging.", "dox-pos"));
			return;
		}
		// El saldo se mira y se gasta en la tienda en ese momento: sin señal no se puede.
		if (tt.cred && sinRed()) {
			toast(__("Paying with store credit needs a connection.", "dox-pos"));
			return;
		}
		if (cfg.tax_id && cfg.tax_id.enabled && cfg.tax_id.required && !st.abono && !hold && $("#f-doc") && !$("#f-doc").value.trim()) {
			toast(sprintf(__("Write the customer’s %s.", "dox-pos"), cfg.tax_id.label || __("Tax ID", "dox-pos")));
			$("#f-doc").focus();
			return;
		}
		const correo = $("#f-mail") ? $("#f-mail").value.trim() : "";
		if (correo && !correoValido(correo)) {
			const cm = $("#f-mail");
			cm.closest(".field").classList.add("bad");
			toast(__("Write a valid email address, or leave it empty.", "dox-pos"));
			cm.focus();
			return;
		}
		const mal = hold ? null : problemaPartes(tt.tot);
		if (mal) {
			toast(mal[0]);
			if (mal[1]) mal[1].focus();
			return;
		}
		st.ocupado = true;
		pintarSum();
		const soltar = ocupar(hold ? $("#apartar") : $("#reg"), hold ? __("Putting on layaway\u2026", "dox-pos") : __("Recording\u2026", "dox-pos"));
		const conEnvio = !sinEnvio() && (st.lineas.length || st.libres.length) && (st.rate || num($("#f-env").value) > 0);
		const payload = {
			ref: "",
			hold: hold,
			hold_hours: hold && op ? op.hours : null,                              // El plazo de este apartado (0: sin vencer).
			hold_deposit: hold && op && op.deposit ? op.deposit : null,            // Lo que abona al apartar: {amount, payment}.
			lines: st.lineas.map((l) => ({ id: l.vid, qty: l.n, real: l.real || 0 })), // real: la prenda elegida (0: la más cercana).
			free: st.libres.map((l) => ({ name: l.name, price: l.price, qty: l.n, image: l.image || 0 })),
			deposit: st.abono ? { name: st.abono.name, amount: st.abono.amount } : null,
			credit: tt.cred,
			credit_all: !!(st.usarTodo && tt.cred > 0),
			channel: st.canal,
			payment: st.pago,
			discount: num($("#f-desc").value),
			note: $("#f-nota").value.trim(),
			customer: { name: $("#f-nom").value.trim(), phone: $("#f-tel").value.trim(), email: correo, tax_id: $("#f-doc") ? $("#f-doc").value.trim() : "", state: $("#f-dep").value, city: fijarCiudad(), address: $("#f-dir").value.trim(), postcode: codigoPostal() },
			shipping: conEnvio ? { label: st.rate ? st.rate.label : __("Shipping", "dox-pos"), method_id: st.rate ? st.rate.method_id : "dox_pos", instance_id: st.rate ? st.rate.instance_id : 0, cost: num($("#f-env").value) } : null,
			backdate: otroDia,                                                     // Venta de otro día: {date: AAAA-MM-DD, reason}, o null.
		};
		// El pago repartido solo viaja si lo hay: así la huella de una venta normal que quedó a medias no cambia.
		if (!hold && st.partes) {
			payload.payment = st.partes[0].key;
			if (st.partes.length > 1 && tt.tot > 0) payload.payments = st.partes.map((p) => ({ key: p.key, amount: p.v }));
		}
		// Misma huella = misma ref (evita duplicados en cortes de red o 504); si cambia el carrito o el tipo, rota la ref para no devolver un pedido anterior.
		const huella = JSON.stringify(payload);
		if (st.refVenta && st.refVenta[0] === huella && st.refVenta[1]) {
			payload.ref = st.refVenta[1];
		} else {
			payload.ref = uuid();
			st.refVenta = [huella, payload.ref];
		}
		if (IDIOMAS.length) payload.customer.lang = st.lang; // Fuera de la huella: un reintento tras actualizar la caja no puede salir como otra venta.
		// Guardamos st.refVenta en el borrador antes de enviar: si el celular recarga en medio de la petición,
		// un reintento del mismo pedido usa la misma referencia y el servidor devuelve el pedido ya creado sin duplicar.
		guardarBorradorVenta();
		const tipo = hold ? "apartado" : "venta";
		const resumen = [resumenLineas(st.lineas)].concat(st.libres.map((l) => l.name + (l.n > 1 ? " ×" + l.n : "")), st.abono ? [st.abono.name || __("Deposit", "dox-pos")] : []).filter(Boolean).join(" + ");
		// Siempre se intenta mandar de verdad; solo si la petición falla por la red se guarda en el teléfono.
		try {
			let data = null;
			try {
				data = await post("orders", payload);
			} catch (e) {
				if (e.red && tt.cred) {
					// Con saldo a favor no se encola: el saldo se gasta en la tienda en ese momento. Se queda en pantalla
					// con la misma referencia, así que si el corte llegó después de crearse, la tienda devuelve el mismo pedido.
					toast(__("Paying with store credit needs a connection.", "dox-pos"));
				} else if (e.red && payload.backdate) {
					// Una venta de otro día no se encola: al reenviarla más tarde el día puede haber salido del rango. Se queda en pantalla
					// con la misma referencia, así que si el corte llegó después de crearse, la tienda devuelve el mismo pedido.
					toast(__("The connection failed and the sale from another day was not sent. It stays on screen: check the connection and try again.", "dox-pos"));
				} else if (e.red) {
					if (encolar(tipo, "orders", payload, resumen)) limpiarPedido();
				} else if (e.message !== "sesion") {
					toast(e.message);
				}
			}
			if (data) {
				limpiarPedido();
				await Promise.allSettled([refrescarStock(), cargarPedidos()]);
				if (hold) {
					modalWhatsApp(data);
					if (data.deposit_error) toast(data.deposit_error); // El apartado quedó, pero su abono no entró.
				}
				else if (data.credit) modalSaldoVenta(data);
				else toast(sprintf(__("Sale recorded: order #%s. The stock has already gone down.", "dox-pos"), data.order.number));
			}
		} finally {
			st.ocupado = false;
			soltar();
			pintarSum();
		}
	}
	// Un correo en ASCII (algo@dominio.ext): lo que el servidor no reescribe. El servidor la vuelve a comprobar con is_email().
	function correoValido(v) { return !/\.\./.test(v) && /^[A-Za-z0-9._%+'-]+@([A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?\.)+[A-Za-z]{2,}$/.test(v); }
	// La venta con saldo: lo que abonó o gastó, lo que le queda, y el mensaje para avisarle.
	function modalSaldoVenta(data) {
		const c = data.credit;
		const que = c.deposit && c.used ? __("Deposit recorded and store credit used", "dox-pos") : c.deposit ? __("Deposit recorded", "dox-pos") : __("Paid with store credit", "dox-pos");
		modal("<h3>" + esc(que) + " · #" + esc(data.order.number) + '</h3><p class="mp">' + esc(sprintf(__("%1$s now has %2$s in store credit.", "dox-pos"), c.name || __("The customer", "dox-pos"), dinero(c.balance))) + '</p><div class="mbtn"><a class="go" href="' + esc(c.whatsapp) + '" target="_blank" rel="noopener">' + esc(MSG.tell) + '</a><button type="button" class="go alt" id="m-no">' + esc(__("Done", "dox-pos")) + "</button></div>");
		$("#m-no").onclick = cerrarModal;
	}
	function resumenLineas(arr) {
		return arr.map((l) => {
			const d = st.vars[l.vid];
			return d ? d.p.name + " · " + d.v.label + (l.n > 1 ? " ×" + l.n : "") : "";
		}).filter(Boolean).join(" + ");
	}
	function limpiarPedido() {
		st.refVenta = null;
		st.lineas = [];
		st.libres = [];
		st.abono = null;
		if (st.partes) { st.pago = st.partes[0].key; st.partes = null; pintarChips(); }
		st.saldo = null;
		st.otras = [];
		st.usar = 0;
		st.usarTodo = false;
		st.tax = 0;
		st.taxKey = "";
		st.taxReq = "";
		st.taxPend = false;
		st.clienteAuto = null;
		pintarClienteAuto();
		ponerIdioma("");
		saldoPedido = "";
		st.rate = null;
		st.rates = [];
		st.sinTarifa = false;
		envioRestaurado = null;
		["#f-nom", "#f-tel", "#f-mail", "#f-doc", "#f-dir", "#f-nota", "#f-ciu", "#f-cp"].forEach((s) => { if ($(s)) $(s).value = ""; });
		if ($("#f-mail")) $("#f-mail").closest(".field").classList.remove("bad");
		if ($("#f-dep")) { $("#f-dep").value = ""; pintarCiudades(); }
		docAuto = "";
		nomAuto = "";
		mailAuto = "";
		dirAuto = null;
		ponerOtroDia(false);
		$("#f-desc").value = "0";
		$("#f-env").value = "0";
		borrarBorradorVenta();
		pintarTodo();
		verPane("#paneseg", "buscar");
	}
	// Vuelve a preguntar por lo que está en pantalla, para que las existencias se vean al día.
	async function refrescarStock() {
		pa.at = 0; // El Panel se vuelve a pedir la próxima vez que se abra.
		if ($("#q").value.trim().length >= 2) await buscar("venta");
		else if (st.topOn) { st.topAt = 0; await mostrarTop(); }
		if ($("#q2").value.trim().length >= 2) await buscar("entrada");
		else if (st.catOn) { st.cat.at = 0; await mostrarCatalogo(); }
	}

	// ---------- pedidos ----------
	// Los de la caja y, si el ajuste lo dice, los de la página web (etiqueta "Página web" y de
	// dónde llegó el cliente) y los hechos a mano en WooCommerce ("Manual").
	// Con algo en la lupa, solo los que coinciden (de cualquier fecha); sin nada, los últimos.
	let pedTurno = 0;
	async function cargarPedidos() {
		const q = $("#ped-q") ? $("#ped-q").value.trim() : "";
		const est = q ? "" : (st.pedEstado || "");
		const turno = ++pedTurno;
		const qs = [];
		if (q) qs.push("q=" + encodeURIComponent(q));
		if (est) qs.push("status=" + encodeURIComponent(est));
		try {
			const d = await api("orders" + (qs.length ? "?" + qs.join("&") : ""));
			if (turno !== pedTurno) return; // Llegó tarde: ya se pidió otra búsqueda.
			st.pedidos = d.items || [];
			if (!q && d.counts) st.pedCounts = d.counts;
			st.pedQ = q;
			pintarPedidos();
		} catch (e) { /* se queda lo que había */ }
	}
	if ($("#ped-q")) {
		let pedEspera = 0;
		$("#ped-q").addEventListener("input", () => {
			if ($("#ped-q").value.trim() && st.pedEstado) { st.pedEstado = ""; fijarHash(); }
			clearTimeout(pedEspera);
			pedEspera = setTimeout(cargarPedidos, 350);
		});
	}
	const SIN_PAGAR = ["sin_pagar", "por_confirmar", "fallido"]; // Estados de un pedido web que aún no pagó.
	// Los botones de un pedido según su estado; los mismos en la lista y en el detalle (ahí cierran el detalle antes).
	// El color de cada estado de un pedido, en un solo sitio (lista, historial y detalle): fijos en todas
	// las tiendas, porque significan algo.
	const claseEstado = (st0) => ({ apartado: "s-vio", sin_pagar: "s-bad", fallido: "s-bad", por_confirmar: "s-info", por_enviar: "s-warn", enviado: "s-info", entregado: "s-ok", anulado: "d", reembolsado: "d" })[st0] || "e";
	// La persona con sus iniciales en un círculo de color (el mismo color para el mismo nombre).
	const avatar = (nom) => {
		const t = String(nom || "").trim();
		let h = 0;
		for (let i = 0; i < t.length; i++) h = (h * 31 + t.charCodeAt(i)) % 7;
		return '<span class="av c' + (h + 1) + '" aria-hidden="true">' + esc((t && iniciales(t)) || "?") + "</span>";
	};
	// El canal de una venta con su icono de color (el de Vender).
	const canalIc = (nom) => '<span class="chan" data-k="' + claseCanal(nom) + '"><span class="ic">' + iconoChip(claseCanal(nom)) + "</span>" + esc(nom) + "</span>";
	function botonesPedido(p, box, enModal) {
		const run = (fn) => () => { if (enModal) cerrarModal(); fn(); };
		const btn = (txt, sec, fn) => {
			const b = document.createElement("button");
			b.type = "button";
			b.className = "mini" + (sec ? " sec" : box.querySelector(".mini.main") ? "" : " main"); // La acción principal, en oscuro.
			b.textContent = txt;
			b.onclick = run(fn);
			box.appendChild(b);
		};
		const wa = () => {
			if (!p.whatsapp) return;
			const a = document.createElement("a");
			a.className = "mini sec";
			a.href = p.whatsapp;
			a.target = "_blank";
			a.rel = "noopener";
			a.textContent = MSG.name;
			box.appendChild(a);
		};
		// Un pedido web sin pagar (o con el pago rechazado) no ha descontado inventario; uno "por confirmar", sí.
		const sinStock = p.status === "sin_pagar" || p.status === "fallido";
		if (p.status === "apartado") {
			const l = p.layaway;
			btn(__("Charge the rest", "dox-pos"), false, () => modalCobrarResto(p));
			// En el detalle, además: otro abono y cambiar el plazo.
			if (enModal && l && l.open) {
				if (PAGOS_YA.length && l.remaining > 0) btn(__("Add deposit", "dox-pos"), true, () => modalAbono(p));
				btn(__("Change deadline", "dox-pos"), true, () => modalPlazo(p));
			}
			btn(__("Release", "dox-pos"), true, () => (l && l.deposited > 0 ? modalLiberar(p) : confirmar(sprintf(__("Release the layaway for %s? The product goes back to stock.", "dox-pos"), p.customer || __("this customer", "dox-pos")), () => accion(p, "release"))));
			wa();
		} else if (SIN_PAGAR.includes(p.status)) {
			btn(__("Paid", "dox-pos"), false, () => confirmar(sprintf(sinStock ? __("Confirm the payment of order #%s? It moves to ready to ship and the stock goes down.", "dox-pos") : __("Confirm the payment of order #%s? It moves to ready to ship.", "dox-pos"), p.number), () => accion(p, "paid")));
			btn(__("Cancel", "dox-pos"), true, () => confirmar(sprintf(sinStock ? __("Cancel order #%s?", "dox-pos") : __("Cancel order #%s? The stock goes back.", "dox-pos"), p.number), () => accion(p, "cancel")));
			wa();
		} else if (p.status === "por_enviar") {
			btn(__("Mark as shipped", "dox-pos"), false, () => modalEnvio(p));
			// Ya pagado: anularlo no devuelve el dinero; si tiene devolución al saldo o ya no quedan unidades, no se ofrece cancelar.
			if (!(p.credit_returned > 0) && !p.all_returned) btn(__("Cancel", "dox-pos"), true, () => confirmar(sprintf(p.paid && !p.cod ? __("Cancel order #%s? The stock goes back. What they paid is not refunded here: give it back yourself if needed.", "dox-pos") : __("Cancel order #%s? The stock goes back.", "dox-pos"), p.number), () => accion(p, "cancel")));
			wa();
		} else if (p.status === "enviado") {
			btn(__("Mark as delivered", "dox-pos"), false, () => confirmar(sprintf(__("Mark order #%s as delivered? The order is closed.", "dox-pos"), p.number), () => accion(p, "delivered")));
			// Anular algo ya enviado solo lo puede quien administra (el servidor lo exige igual); tampoco si tiene devolución al saldo o ya no quedan unidades.
			if (cfg.credit && cfg.credit.manage && !(p.credit_returned > 0) && !p.all_returned) btn(__("Cancel", "dox-pos"), true, () => confirmar(sprintf(p.paid && !p.cod ? __("Cancel order #%s? It was already shipped. The stock goes back. What they paid is not refunded here: give it back yourself if needed.", "dox-pos") : __("Cancel order #%s? It was already shipped. The stock goes back.", "dox-pos"), p.number), () => accion(p, "cancel")));
			wa();
		} else if (p.can_restore) {
			btn(__("Restore", "dox-pos"), true);
			const b = box.lastElementChild;
			b.onclick = () => restaurarPedido(p, b); // El detalle no se cierra hasta que haya respuesta.
		}
	}
	// Restaurar un pedido cancelado: antes de preguntar, el servidor dice a qué estado vuelve y qué se mueve, o por qué no se puede.
	async function restaurarPedido(p, b) {
		if (b.hasAttribute("aria-busy")) return;
		const soltar = ocupar(b, __("Loading\u2026", "dox-pos"));
		const req = modalReq;
		try {
			const r = (await api("orders/" + p.id)).restore;
			if (req !== modalReq) return; // Cerraron el detalle o abrieron otra cosa mientras cargaba.
			if (r && r.ok) return confirmar(r.text, () => accion(p, "restore"), __("Restore", "dox-pos"), __("Restore order", "dox-pos"));
			modal("<h3>" + esc(sprintf(__("Order #%s", "dox-pos"), p.number)) + '</h3><p class="mp">' + esc(r ? r.text : __("Only a cancelled order can be restored.", "dox-pos")) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
			$("#m-no").onclick = cerrarModal;
		} catch (e) {
			if (e.message !== "sesion") toast(e.red ? __("No signal: the order could not be loaded.", "dox-pos") : e.message);
		} finally {
			soltar();
		}
	}
	// ----- el detalle de un pedido: se abre tocando el número o los productos -----
	async function verPedido(id) {
		modal("<h3>" + esc(__("Order", "dox-pos")) + '</h3><p class="mp">' + esc(__("Loading\u2026", "dox-pos")) + "</p>", "wide");
		const req = modalReq;
		try {
			const d = await api("orders/" + id);
			if (req !== modalReq || $("#modal").hidden) return; // lo cerraron o abrieron otro mientras cargaba
			pintarDetalle(d);
		} catch (e) {
			if (e.message === "sesion" || req !== modalReq) return;
			modal("<h3>" + esc(__("Order", "dox-pos")) + '</h3><p class="mp">' + esc(e.red ? __("No signal: the order could not be loaded.", "dox-pos") : e.message) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>", "wide");
			$("#m-no").onclick = cerrarModal;
		}
	}
	// La ganancia en color según el margen: verde si llega al que la tienda quiere, ámbar si se queda
	// corta, rojo si es poca. Los umbrales vienen de los ajustes del asistente cuando está el Pro.
	function pildoraGanancia(profit, margin) {
		const good = +cfg.margin_good || 40, low = +cfg.margin_low || 20;
		const sin = margin === null || margin === undefined;
		const cls = sin ? "e" : (margin >= good ? "c" : (margin >= low ? "y" : "r"));
		return '<span class="tag ' + cls + '">' + dinero(profit) + (sin ? "" : " · " + margin + " %") + "</span>";
	}
	// El detalle (dox-design, 0.53.0): arriba las tres cifras que se buscan al abrir un pedido (cuánto, cómo
	// pagó y en qué va), debajo los productos a la izquierda y la clienta y la ganancia a la derecha, cada
	// bloque en su tarjeta, y el historial recogido. Un abono al saldo y un apartado abierto cambian las cifras.
	// Solo el margen, en su color (en el detalle la ganancia ya va al lado, en grande).
	function pildoraMargen(margin) {
		if (margin === null || margin === undefined) return "";
		const good = +cfg.margin_good || 40, low = +cfg.margin_low || 20;
		return '<span class="tag ' + (margin >= good ? "c" : margin >= low ? "y" : "r") + '">' + esc(sprintf(__("%d %% margin", "dox-pos"), margin)) + "</span>";
	}
	function pintarDetalle(d) { return enMoneda(d && d.currency, () => pintarDetalle0(d)); }
	function pintarDetalle0(d) {
		const cls = claseEstado(d.status);
		const web = d.origin !== "caja";
		const lw = d.layaway;
		const items = d.items_list || [];
		const abono = !items.length && (d.deposits || []).length > 0 && !lw;
		let pago = __("Pays on delivery", "dox-pos");
		if (d.paid && !d.cod) pago = d.paid_at ? sprintf(__("Paid on %s", "dox-pos"), esc(d.paid_at)) : __("Paid", "dox-pos");
		else if (d.status === "apartado" && lw && lw.deposited > 0) pago = __("Partly paid", "dox-pos");
		else if (d.status === "apartado" || d.status === "sin_pagar" || d.status === "fallido") pago = __("Unpaid", "dox-pos");
		else if (d.status === "por_confirmar") pago = __("In progress", "dox-pos");
		else if (d.status === "anulado" || d.status === "reembolsado") pago = "";
		const ico = (k) => '<span class="pd-ic" data-k="' + k + '">' + iconoChip(k) + "</span>";
		const cifra = (titulo, cuerpo, sub) => '<div class="pd-cifra"><small>' + esc(titulo) + "</small>" + cuerpo + (sub ? '<span class="pd-sub">' + sub + "</span>" : "") + "</div>";
		const fila = (k, v) => "<span>" + esc(k) + "</span><span>" + v + "</span>";
		const kPago = d.payment ? clasePago(d.payment) : d.cod ? "cod" : "otro";
		const partido = (d.payments || []).length > 1;
		const cifraPago = cifra(__("Payment", "dox-pos"), partido ? d.payments.map((x) => '<span class="pd-lin">' + ico(clasePago(x.title)) + esc(x.title) + " · " + dinero(x.amount) + "</span>").join("") : '<span class="pd-lin">' + ico(kPago) + esc(d.payment || (d.cod ? __("Pays on delivery", "dox-pos") : __("No payment method", "dox-pos"))) + "</span>", pago);

		// ----- la cabecera -----
		let h = '<div class="pd-cab"><div class="pd-top"><h3>' + esc(sprintf(abono ? __("Deposit #%s", "dox-pos") : __("Order #%s", "dox-pos"), d.number)) + '</h3><span class="tag ' + cls + '">' + esc(d.label) + '</span><button type="button" class="pd-x" id="m-no" aria-label="' + esc(__("Close", "dox-pos")) + '"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></div>';
		h += '<p class="pd-meta"><span>' + esc(d.created) + "</span>" + (web ? '<span class="tag w">' + esc(d.origin_label) + "</span>" + (d.source ? "<span>" + esc(sprintf(__("from %s", "dox-pos"), d.source)) + "</span>" : "") : canalIc(d.channel) + "<span>" + esc(__("POS", "dox-pos")) + (d.seller ? " · " + esc(d.seller) : "") + "</span>") + (d.demo ? "<span>" + esc(__("demo", "dox-pos")) + "</span>" : "") + (d.late ? '<span class="tag y">' + esc(__("Registered late", "dox-pos")) + "</span>" : "") + "</p>" +
			(d.late ? '<p class="pd-late">' + esc(sprintf(__("Recorded on %1$s. Reason: %2$s", "dox-pos"), d.late.entered, d.late.reason)) + "</p>" : "") + "</div>";

		// ----- las tres cifras -----
		h += '<div class="pd-res">';
		if (abono) {
			h += cifra(__("Deposited", "dox-pos"), "<b>" + dinero(d.total) + "</b>", esc(d.deposits.map((x) => x.name).join(" · ")));
			h += cifraPago;
			if (d.credit_balance !== null && d.credit_balance !== undefined) h += cifra(__("Store credit", "dox-pos"), '<span class="pd-lin">' + ico("credit") + dinero(d.credit_balance) + "</span>", esc(__("what is left today", "dox-pos")));
		} else if (lw && lw.open) {
			const pct = lw.value > 0 ? Math.max(0, Math.min(100, Math.round(lw.deposited / lw.value * 100))) : 0;
			h += cifra(__("Left to pay", "dox-pos"), "<b>" + dinero(lw.remaining) + '</b><span class="pd-barra"><span style="width:' + pct + '%"></span></span>', esc(sprintf(__("%1$s deposited of %2$s", "dox-pos"), dinero(lw.deposited), dinero(lw.value))));
			const ult = lw.deposits.length ? lw.deposits[lw.deposits.length - 1] : null;
			h += cifra(__("Deposits", "dox-pos"), '<span class="pd-lin">' + ico("cash") + esc(sprintf(_n("%d deposit", "%d deposits", lw.deposits.length, "dox-pos"), lw.deposits.length)) + "</span>", ult ? esc(sprintf(__("the last one on %s", "dox-pos"), ult.date)) : "");
			h += cifra(__("Deadline", "dox-pos"), '<span class="pd-lin' + (lw.expired ? " mal" : "") + '">' + ico("reloj") + esc(lw.never ? __("No deadline", "dox-pos") : lw.expired ? sprintf(__("Expired on %s", "dox-pos"), lw.due) : lw.due) + "</span>", "");
		} else {
			const n = items.reduce((a, it) => a + it.qty, 0);
			h += cifra(__("Total", "dox-pos"), "<b>" + dinero(d.total) + "</b>", esc([n ? sprintf(_n("%d piece", "%d pieces", n, "dox-pos"), n) : "", d.credit_used ? sprintf(__("+ %s store credit", "dox-pos"), dinero(d.credit_used)) : ""].filter(Boolean).join(" · ")));
			h += cifraPago;
			const entrega = d.completed_at ? esc(d.completed_at) : d.tracking ? (d.tracking_url ? '<a href="' + esc(d.tracking_url) + '" target="_blank" rel="noopener">' + esc(d.tracking) + "</a>" : esc(d.tracking)) : d.status === "apartado" && d.hold_until ? esc(sprintf(__("expires on %s", "dox-pos"), d.hold_until)) : esc([d.shipping_method, d.shipping_total ? dinero(d.shipping_total) : ""].filter(Boolean).join(" · "));
			h += cifra(__("Delivery", "dox-pos"), '<span class="pd-lin">' + ico("envio") + esc(d.label) + "</span>", entrega);
		}
		h += "</div>";

		// ----- izquierda: lo que se vendió (o el abono), el apartado y lo devuelto -----
		const venta = ["por_enviar", "enviado", "entregado"].includes(d.status);
		let izq = "";
		if (items.length) {
			izq += '<section class="pd-bl"><h4>' + esc(__("Products", "dox-pos")) + '</h4><ul class="pd-prods">' + items.map((it) => "<li>" +
				'<span class="thumb">' + (it.image ? '<img src="' + esc(it.image) + '" alt="" loading="lazy">' : esc(iniciales(it.name || ""))) + "</span>" +
				'<div class="pd-pi"><b>' + esc(it.name) + "</b>" +
				'<span class="sub">' + (it.sku ? '<span class="sku">' + esc(it.sku) + "</span> · " : "") + it.qty + " × " + dinero(it.price) + (it.stock !== null && it.stock !== undefined ? " · " + esc(it.shared && it.pool_name ? sprintf(__("%1$d left for all %2$s sizes", "dox-pos"), it.stock, it.pool_name) : sprintf(it.shared ? __("%d left for all sizes", "dox-pos") : __("%d left", "dox-pos"), it.stock)) : "") + (it.unit_cost !== null && it.unit_cost !== undefined ? " · " + esc(sprintf(__("cost %s", "dox-pos"), dineroBase(it.unit_cost))) : "") + "</span>" +
				(it.real_size ? '<span class="rs">' + esc(sprintf(__("Actual size: %s", "dox-pos"), it.real_size)) + "</span>" : "") +
				'<span class="odlinks">' + (it.url ? '<a href="' + esc(it.url) + '" target="_blank" rel="noopener">' + esc(__("View in the store", "dox-pos")) + "</a>" : '<span class="sub">' + (it.free ? __("Without a product", "dox-pos") : it.exists ? __("Hidden in the store", "dox-pos") : __("It no longer exists", "dox-pos")) + "</span>") + (it.editable && hayProducto() ? ' · <button type="button" class="lnk" data-edit="' + it.product_id + '">' + esc(__("Edit", "dox-pos")) + "</button>" : "") + (it.free && it.line ? ' · <button type="button" class="lnk" data-foto="' + it.line + '">' + esc(it.image ? __("Change the photo", "dox-pos") : __("Add a photo", "dox-pos")) + "</button>" : "") + "</span>" +
				'</div><span class="num">' + dinero(it.total) + "</span></li>").join("") + "</ul>";
			const filas = [[__("Subtotal", "dox-pos"), dinero(d.subtotal)]];
			if (d.discount) filas.push([__("Discount", "dox-pos"), "−" + dinero(d.discount)]);
			(d.deposits || []).forEach((x) => filas.push([x.layaway ? x.name : sprintf(__("Deposit: %s", "dox-pos"), x.name), dinero(x.total)]));
			if (d.credit_used) filas.push([lw ? __("Deposits", "dox-pos") : __("Paid with store credit", "dox-pos"), "−" + dinero(d.credit_used)]);
			if (d.shipping_total || d.shipping_method) filas.push([__("Shipping", "dox-pos") + (d.shipping_method && d.shipping_method !== __("Shipping", "dox-pos") ? " · " + d.shipping_method : ""), dinero(d.shipping_total)]);
			const neto = d.net !== undefined ? d.net : redondear(d.total - (d.refunded || 0));
			izq += '<div class="pd-tot">' + filas.map((f) => "<div><span>" + esc(f[0]) + "</span><span>" + f[1] + "</span></div>").join("") +
				'<div class="t"><span>' + esc(lw && lw.open ? __("Worth", "dox-pos") : __("Total", "dox-pos")) + "</span><span>" + dinero(lw && lw.open ? lw.value : d.total) + "</span></div>" +
				(venta && d.refunded > 0 && !(lw && lw.open) ? "<div><span>" + esc(__("Given back", "dox-pos")) + "</span><span>−" + dinero(d.refunded) + '</span></div><div class="t"><span>' + esc(__("Net sale", "dox-pos")) + "</span><span>" + dinero(neto) + "</span></div>" : "") +
				"</div></section>";
		} else if (abono) {
			izq += '<section class="pd-bl"><h4>' + esc(__("The deposit", "dox-pos")) + '</h4><div class="pd-kv">' + d.deposits.map((x) => fila(__("Concept", "dox-pos"), esc(x.name) + " · <b>" + dinero(x.total) + "</b>")).join("") + fila(__("Paid with", "dox-pos"), [esc(d.payment), pago].filter(Boolean).join(" · ")) + (d.note ? fila(__("Note", "dox-pos"), esc(d.note)) : "") + "</div></section>";
		} else {
			izq += '<section class="pd-bl"><h4>' + esc(__("Products", "dox-pos")) + '</h4><p class="sub">' + esc(__("No products.", "dox-pos")) + "</p></section>";
		}
		if (lw && lw.deposits.length) {
			izq += '<section class="pd-bl"><h4>' + esc(__("Deposits", "dox-pos")) + '</h4><ul class="pd-abonos">' + lw.deposits.map((x) => "<li><span>" + esc([x.date, x.method, x.user].filter(Boolean).join(" · ")) + (x.order ? ' <button type="button" class="lnk" data-ver="' + x.order + '">#' + esc(x.number) + "</button>" : "") + "</span><b>" + dinero(x.amount) + "</b></li>").join("") + "</ul>" +
				(!lw.open ? '<p class="sub">' + esc(sprintf(__("%1$s deposited of %2$s", "dox-pos"), dinero(lw.deposited), dinero(lw.value))) + "</p>" : "") + "</section>";
		}
		if (d.returns && d.returns.length) {
			izq += '<section class="pd-bl"><h4>' + esc(__("Returns", "dox-pos")) + '</h4><ul class="pd-abonos">' + d.returns.map((r) => {
				let txt;
				if (r.from_credit) {
					txt = sprintf(__("Store credit given back in money: %s", "dox-pos"), dinero(r.amount)) + (r.method_label ? " · " + r.method_label : "");
				} else if (r.credit !== null) {
					txt = sprintf(_n("%1$d piece to store credit: %2$s", "%1$d pieces to store credit: %2$s", r.units, "dox-pos"), r.units, dinero(r.credit)) +
						(r.fee ? " · " + sprintf(__("exchange fee %s", "dox-pos"), dinero(r.fee)) : "") +
						(r.moved_to ? " · " + __("given back in money", "dox-pos") : "");
				} else if (r.units > 0) {
					txt = sprintf(_n("%1$d piece, money back: %2$s", "%1$d pieces, money back: %2$s", r.units, "dox-pos"), r.units, dinero(r.amount));
				} else {
					txt = sprintf(__("Money back: %s", "dox-pos"), dinero(r.amount));
				}
				const btnMover = r.can_move ? '<button type="button" class="lnk" data-mover-saldo="' + (+r.id) + '">' + esc(__("Give back in money", "dox-pos")) + "</button>" : "";
				return "<li><span>" + esc(r.date) + " · " + esc(txt) + "</span>" + btnMover + "</li>";
			}).join("") + "</ul></section>";
		}

		// ----- derecha: la clienta y la ganancia -----
		const dir = [d.address, d.address2, d.city].filter(Boolean).join(", ");
		let der = '<section class="pd-bl"><div class="pd-quien">' + avatar(d.customer).replace('class="av', 'class="av pd-av') + '<div><b>' + esc(d.customer || __("No name", "dox-pos")) + "</b>" + (d.phone ? '<span class="sub">' + esc(d.phone) + "</span>" : "") + "</div>" + (d.whatsapp ? '<a class="pd-wa" href="' + esc(d.whatsapp) + '" target="_blank" rel="noopener">' + iconoChip("wa") + esc(MSG.name) + "</a>" : "") + "</div>";
		let kv = "";
		if (d.tax_id) kv += fila((cfg.tax_id && cfg.tax_id.label) || __("Tax ID", "dox-pos"), esc(d.tax_id));
		if (d.email) kv += fila(__("Email", "dox-pos"), '<a href="mailto:' + esc(d.email) + '">' + esc(d.email) + "</a>");
		if (dir) kv += fila(__("Address", "dox-pos"), esc(dir));
		if (d.note && !abono) kv += fila(__("Note", "dox-pos"), esc(d.note));
		if (d.credit_key && cfg.credit && cfg.history_full) kv += fila(__("Store credit", "dox-pos"), '<button type="button" class="lnk" id="pd-saldo">' + esc(__("See their movements", "dox-pos")) + "</button>");
		der += (kv ? '<div class="pd-kv">' + kv + "</div>" : "") + "</section>";
		if (!abono && (venta || d.loss) && (d.cost !== undefined || d.loss !== undefined)) { // En una venta hecha (o con una pérdida ya anotada): en un apartado o un pedido sin pagar no hay ganancia todavía.
			der += '<section class="pd-bl"><h4>' + esc(__("Profit", "dox-pos")) + (d.loss !== undefined && !d.loss ? '<button type="button" class="lnk" id="m-loss">' + esc(__("Note a loss", "dox-pos")) + "</button>" : "") + "</h4>";
			if (d.cost !== undefined && venta) {
				der += d.profit !== null
					? '<div class="pd-gan"><div><span class="pd-gan-n">' + dinero(d.profit) + '</span><span class="sub">' + esc(sprintf(__("cost %s", "dox-pos"), dinero(d.cost))) + "</span></div>" + pildoraMargen(d.margin) + "</div>"
					: '<p class="sub">' + esc(sprintf(_n("no cost on %d line", "no cost on %d lines", d.cost_missing, "dox-pos"), d.cost_missing)) + "</p>";
			}
			if (d.loss) der += '<p class="pd-perdida"><span class="tag r">' + esc(__("Loss", "dox-pos")) + " −" + dinero(d.loss) + "</span>" + (d.loss_note ? ' <span class="sub">' + esc(d.loss_note) + "</span>" : "") + ' <button type="button" class="lnk" id="m-loss">' + esc(__("Edit", "dox-pos")) + "</button></p>";
			der += "</section>";
		} else if (!abono && d.loss !== undefined) { // Un pedido que aún no es venta (apartado, sin pagar): la pérdida se puede anotar igual.
			der += '<section class="pd-bl"><h4>' + esc(__("Loss", "dox-pos")) + '<button type="button" class="lnk" id="m-loss">' + esc(__("Note a loss", "dox-pos")) + "</button></h4></section>";
		}

		h += '<div class="pd-cuerpo"><div class="pd-col">' + izq + '</div><div class="pd-col">' + der + "</div>";
		if (d.notes && d.notes.length) h += '<details class="pd-hist"><summary>' + esc(__("History", "dox-pos")) + "<em>" + esc(sprintf(_n("%d note", "%d notes", d.notes.length, "dox-pos"), d.notes.length)) + '</em></summary><ul class="pd-tl">' + d.notes.map((n) => "<li><span>" + esc(n.date) + "</span>" + esc(n.text) + "</li>").join("") + "</ul></details>";
		h += "</div>";
		// "Cerrar" abajo solo en el teléfono: ahí la ventana baja entera y la X de arriba se va con el scroll.
		h += '<div class="pd-pie"><div class="oda"></div><button type="button" class="mini sec pd-cerrar">' + esc(__("Close", "dox-pos")) + "</button>" + (d.edit_url ? '<a class="pd-woo" href="' + esc(d.edit_url) + '" target="_blank" rel="noopener">' + esc(__("Open in WooCommerce", "dox-pos")) + "</a>" : "") + "</div>";
		modal(h, "wide pd");
		botonesPedido(d, $("#modal-card .oda"), true);
		if (d.can_credit) {
			const b = document.createElement("button");
			b.type = "button";
			b.className = "mini sec";
			b.textContent = __("Return to store credit", "dox-pos");
			b.onclick = () => modalDevolverSaldo(d);
			$("#modal-card .oda").appendChild(b);
		}
		$("#m-no").onclick = cerrarModal;
		$("#modal-card .pd-cerrar").onclick = () => cerrarModal();
		if ($("#m-loss")) $("#m-loss").onclick = () => modalPerdida(d);
		if ($("#pd-saldo")) $("#pd-saldo").onclick = () => verClienta(d.credit_key);
		$("#modal-card").querySelectorAll("[data-edit]").forEach((b) => { b.onclick = () => { cerrarModal(); editarDesdeLista(+b.dataset.edit); }; });
		$("#modal-card").querySelectorAll("[data-foto]").forEach((b) => { b.onclick = () => fotoDeLinea(d, +b.dataset.foto, b); });
		$("#modal-card").querySelectorAll("[data-mover-saldo]").forEach((b) => {
			b.onclick = () => {
				const ret = (d.returns || []).find((x) => x.id === +b.dataset.moverSaldo);
				if (ret) modalSaldoADinero(d, ret);
			};
		});
	}
	// La foto de lo que se vendió sin producto (un personalizado), puesta o cambiada después de la venta:
	// se sube como en "Sin producto" y luego se le pega a la línea del pedido.
	function fotoDeLinea(d, line, boton) {
		const inp = document.createElement("input");
		inp.type = "file";
		inp.accept = "image/*";
		inp.onchange = async () => {
			const file = inp.files && inp.files[0];
			if (!file) return;
			const it = (d.items_list || []).find((x) => x.line === line) || {};
			const antes = boton.textContent;
			boton.disabled = true;
			boton.textContent = __("Uploading…", "dox-pos");
			let id = 0;
			try {
				const lista = (await reducirFoto(file, cfg.max_px)) || file;
				if (cfg.max_upload && lista.size > cfg.max_upload) throw new Error(sprintf(__("%s is larger than the server allows.", "dox-pos"), file.name || ""));
				const fd = new FormData();
				fd.append("file", lista, lista.name || "foto");
				fd.append("name", it.name || "");
				id = (await api("sale/image", { method: "POST", body: fd })).id;
				await post("orders/" + d.id + "/photo", { line: line, image: id });
				id = 0; // Ya es de la línea.
				toast(__("Photo saved.", "dox-pos"));
				cargarPedidos();
				verPedido(d.id); // El detalle otra vez, ya con la foto.
			} catch (e) {
				if (id) soltarFotoLibre(id); // Subió pero no se pegó: que no quede suelta.
				boton.disabled = false;
				boton.textContent = antes;
				if (e.message !== "sesion") toast(e.red ? __("No signal", "dox-pos") : e.message);
			}
		};
		inp.click();
	}
	// ----- la tarjeta de un producto: se abre tocando su nombre en el asistente, el historial o las entradas, sin salir de ahí -----
	async function verProducto(id) {
		modal("<h3>" + esc(__("Product", "dox-pos")) + '</h3><p class="mp">' + esc(__("Loading\u2026", "dox-pos")) + "</p>", "wide");
		const req = modalReq;
		try {
			const d = await api("products/" + id + "/card");
			if (req !== modalReq || $("#modal").hidden) return; // lo cerraron o abrieron otro mientras cargaba
			pintarProductoCard(d);
		} catch (e) {
			if (e.message === "sesion" || req !== modalReq) return;
			modal("<h3>" + esc(__("Product", "dox-pos")) + '</h3><p class="mp">' + esc(e.red ? __("No signal: the product could not be loaded.", "dox-pos") : e.message) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>", "wide");
			$("#m-no").onclick = cerrarModal;
		}
	}
	function pintarProductoCard(d) {
		const conTalla = d.variations.some((v) => v.talla);
		const rango = (a, b) => (a === b ? dinero(b) : sprintf(__("%1$s to %2$s", "dox-pos"), dinero(a), dinero(b)));
		let h = "<h3>" + esc(d.name) + ' <span class="tag ' + (d.status === "publish" ? "c" : "e") + '">' + esc(d.status_label) + "</span></h3>";
		h += '<div class="od"><div class="pc-top"><span class="thumb pc-img">' + (d.image_large || d.image ? '<img src="' + esc(d.image_large || d.image) + '" alt="">' : esc(iniciales(d.name))) + '</span><div class="kv">';
		if (d.sku) h += "<span>" + esc(__("Code", "dox-pos")) + '</span><span><span class="sku">' + esc(d.sku) + "</span></span>";
		h += "<span>" + esc(__("Price", "dox-pos")) + "</span><span>" + rango(d.price_min, d.price_max) + "</span>";
		if (d.cost !== undefined) { // El costo y lo que deja cada unidad: solo quien administra.
			const monCosto = d.cost_currency || cfg.base_currency || "";
			const mismaMon = !monCosto || !cfg.currency || monCosto.toUpperCase() === cfg.currency.toUpperCase();
			let costo = enMoneda(mismaMon ? "" : monCosto, () => (d.cost === null ? '<span class="sub">' + esc(__("no cost", "dox-pos")) + "</span>" : (d.cost === "" ? rango(d.cost_min, d.cost_max) : dinero(d.cost))));
			// Solo restamos precio - costo cuando ambos están en la misma moneda (en zonas con otra moneda nunca se restan monedas distintas).
			if (mismaMon && d.cost > 0 && d.price_max > 0 && d.price_min === d.price_max) costo += " · " + pildoraGanancia(d.price_max - d.cost, Math.round((d.price_max - d.cost) / d.price_max * 100));
			h += "<span>" + esc(__("Cost", "dox-pos")) + "</span><span>" + costo + "</span>";
		}
		if (d.categories && d.categories.length) h += "<span>" + esc(__("Category", "dox-pos")) + "</span><span>" + esc(d.categories.join(", ")) + "</span>";
		h += "<span>" + esc(__("Units", "dox-pos")) + "</span><span>" + (d.units === null ? '<span class="sub">' + esc(__("not tracked", "dox-pos")) + "</span>" : "<b>" + esc(sprintf(_n("%d unit", "%d units", d.units, "dox-pos"), d.units)) + "</b>" + (d.shared !== null ? ' <span class="sub">· ' + esc(__("shared by all sizes", "dox-pos")) + "</span>" : (d.pool_names && d.pool_names.length ? ' <span class="sub">· ' + esc(sprintf(__("%s: units shared among their sizes", "dox-pos"), d.pool_names.join(", "))) + "</span>" : ""))) + "</span>";
		// El paquete (peso y medidas), si lo tiene: es lo que usa el envío por peso.
		// Lo que todas las tallas comparten se enseña, y lo que no, se dice ("10 × 5 × 3 cm · varies by size").
		if (d.package && (d.package.mixed || !paqueteVacio(d.package))) h += "<span>" + esc(__("Package", "dox-pos")) + "</span><span>" + esc([paqueteVacio(d.package) ? "" : paqueteTexto(d.package), d.package.mixed ? __("varies by size", "dox-pos") : ""].filter(Boolean).join(" · ")) + "</span>";
		h += "</div></div>";
		if (d.variations.length > 1 || (d.variations.length === 1 && d.variations[0].talla)) {
			h += '<table class="tot pc-var"><thead><tr><th>' + esc(conTalla ? __("Size", "dox-pos") : __("Option", "dox-pos")) + "</th><th>" + esc(__("Code", "dox-pos")) + '</th><th class="num">' + esc(__("Units", "dox-pos")) + "</th></tr></thead><tbody>";
			d.variations.forEach((v) => {
				const st = v.far ? __("no piece with a tag close to this size", "dox-pos") : v.stock === null ? (v.status === "outofstock" ? __("out of stock", "dox-pos") : __("no limit", "dox-pos")) : (v.shared ? (v.pool_name ? sprintf(__("%1$d for all %2$s sizes", "dox-pos"), v.stock, v.pool_name) : sprintf(__("%d for all sizes", "dox-pos"), v.stock)) : String(v.stock));
				const cls = [v.stock === 0 || v.status === "outofstock" ? "off" : "", v.real ? "real" : v.real_of ? "alt" : ""].filter(Boolean).join(" ");
				h += "<tr" + (cls ? ' class="' + cls + '"' : "") + "><td>" + esc(v.label) + (v.real ? ' <span class="rt">' + esc(__("Actual size", "dox-pos")) + "</span>" : "") + (v.real_of && !v.far ? '<span class="sub">' + esc(sprintf(__("Also fits · it is the %s one", "dox-pos"), v.real_of)) + "</span>" : "") + "</td><td>" + (v.sku ? '<span class="sku">' + esc(v.sku) + "</span>" : "") + '</td><td class="num">' + esc(st) + "</td></tr>";
			});
			h += "</tbody></table>";
		}
		if (d.description) h += '<p class="sub pc-desc">' + esc(d.description) + "</p>";
		h += "</div>";
		h += '<div class="mbtn stick odb"><div class="oda">' + (d.editable && hayProducto() ? '<button type="button" class="mini" id="m-edit">' + esc(__("Edit", "dox-pos")) + '</button><button type="button" class="mini sec" id="m-dup">' + esc(__("Create similar", "dox-pos")) + "</button>" : "") + (d.url ? '<a class="mini sec" href="' + esc(d.url) + '" target="_blank" rel="noopener">' + esc(__("View in the store", "dox-pos")) + "</a>" : "") + '</div><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>";
		modal(h, "wide");
		$("#m-no").onclick = cerrarModal;
		if ($("#m-edit")) $("#m-edit").onclick = () => { cerrarModal(); editarDesdeLista(d.id); };
		if ($("#m-dup")) $("#m-dup").onclick = () => { cerrarModal(); duplicarDesdeLista(d.id); };
	}
	function pintarPedidos() {
		const tb = $("#tped");
		tb.innerHTML = "";
		const cSrv = st.pedCounts;
		const pend = cSrv
			? ((cSrv.apartado || 0) + (cSrv.por_enviar || 0) + (cSrv.por_confirmar || 0))
			: st.pedidos.filter((p) => p.status === "apartado" || p.status === "por_enviar" || p.status === "por_confirmar").length;
		if (!st.pedQ) $("#npend").textContent = pend ? "· " + pend : ""; // El número de la pestaña refleja todos los abiertos del servidor.
		// Barra de filtros por estado con conteo real del servidor (coincide con el Panel aunque haya más de 80 pedidos).
		const fbox = $("#ped-filtros");
		if (fbox) {
			const ESTADOS = [
				["", __("All", "dox-pos")],
				["por_enviar", __("To ship", "dox-pos")],
				["apartado", __("Layaways", "dox-pos")],
				["por_confirmar", __("To confirm", "dox-pos")],
				["enviado", __("On the way", "dox-pos")],
				["sin_pagar", __("Unpaid", "dox-pos")],
				["entregado", __("Delivered", "dox-pos")],
			];
			const cuenta = (k) => (cSrv && Object.prototype.hasOwnProperty.call(cSrv, k) ? +cSrv[k] : null);
			const visibles = ESTADOS.filter(([k]) => !k || k === "entregado" || st.pedEstado === k || (cuenta(k) || 0) > 0);
			const hayAbiertos = ESTADOS.some(([k]) => k && k !== "entregado" && (cuenta(k) || 0) > 0);
			if (!st.pedQ && (st.pedidos.length || hayAbiertos || st.pedEstado)) {
				fbox.hidden = false;
				chips(fbox, visibles.map(([k, lab]) => {
					const n = k ? cuenta(k) : null;
					return [k, n !== null ? lab + " (" + n + ")" : lab];
				}), st.pedEstado, (k) => {
					if (st.pedEstado === k) return;
					st.pedEstado = k;
					fijarHash();
					pintarPedidos(); // Marca el chip elegido al instante aunque la red vaya lenta.
					cargarPedidos();
				});
			} else {
				fbox.hidden = true;
				fbox.innerHTML = "";
			}
		}
		const lista = st.pedidos;
		const vacio = $("#ped-empty");
		if (!vacio.dataset.base) vacio.dataset.base = vacio.textContent;
		vacio.textContent = st.pedQ
			? sprintf(__("No order matches “%s”.", "dox-pos"), st.pedQ)
			: (st.pedEstado ? __("No orders in this status.", "dox-pos") : vacio.dataset.base);
		vacio.hidden = !!lista.length;
		lista.forEach((p) => {
			const tr = document.createElement("tr");
			if (p.status === "anulado" || p.status === "reembolsado") tr.className = "off";
			// Toda la fila (la tarjeta en el celular) abre el detalle, también la de un pedido anulado.
			if (p.id) { tr.dataset.abre = p.id; tr.classList.add("abre"); }
			const cls = claseEstado(p.status);
			const web = p.origin !== "caja";
			let pago = __("Pays on delivery", "dox-pos");
			if (p.paid && !p.cod) pago = __("Paid", "dox-pos");
			else if (p.status === "apartado" && p.layaway && p.layaway.deposited > 0) pago = __("Partly paid", "dox-pos");
			else if (p.status === "apartado" || p.status === "sin_pagar" || p.status === "fallido") pago = __("Unpaid", "dox-pos");
			else if (p.status === "por_confirmar") pago = __("In progress", "dox-pos");
			else if (p.status === "anulado" || p.status === "reembolsado") pago = "";
			// El canal: en la caja, por dónde entró la venta y quién la registró; en la web, la etiqueta y de dónde llegó el cliente.
			const canal = web
				? '<span class="tag w">' + esc(p.origin_label) + "</span>" + (p.source ? '<br><span class="sub">' + esc(sprintf(__("from %s", "dox-pos"), p.source)) + "</span>" : "")
				: canalIc(p.channel) + '<br><span class="sub">' + esc(__("POS", "dox-pos")) + (p.seller ? " · " + esc(p.seller) : "") + "</span>";
			_mon = p.currency || ""; // Esta fila, en la moneda de su pedido.
			tr.innerHTML =
				'<td class="num">' + (p.id ? '<button type="button" class="lnk" data-ver="' + p.id + '">#' + esc(p.number) + "</button>" : "#" + esc(p.number)) + '<br><span class="sub">' + esc(p.date) + "</span></td>" +
				'<td><div class="whoav">' + avatar(p.customer) + '<div><span class="who">' + esc(p.customer || __("No name", "dox-pos")) + '</span><br><span class="sub">' + [p.city, p.phone].filter(Boolean).map(esc).join(" · ") + "</span></div></div></td>" +
				'<td class="items"><button type="button" class="lnk items" data-ver="' + p.id + '">' + esc(p.items) + "</button>" + (p.note ? '<br><span class="sub">' + esc(p.note) + "</span>" : "") + "</td>" +
				"<td>" + canal + "</td>" +
				"<td>" + (p.payment ? esc(p.payment) + "<br>" : "") + '<span class="sub">' + pago + "</span></td>" + // Sin forma de pago (web), el estado del pago arriba.
				(p.layaway && p.layaway.open
					? '<td class="num">' + dinero(p.layaway.value) + (p.layaway.deposited ? '<br><span class="sub">' + esc(sprintf(__("deposited %1$s · left %2$s", "dox-pos"), dinero(p.layaway.deposited), dinero(p.layaway.remaining))) + "</span>" : "") + "</td>"
					: p.layaway && p.layaway.deposited > 0 && p.status !== "anulado" && p.status !== "reembolsado"
					? '<td class="num">' + dinero(p.layaway.value) + '<br><span class="sub">' + esc(sprintf(__("with %s in deposits", "dox-pos"), dinero(p.layaway.deposited))) + "</span></td>"
					: p.layaway && p.layaway.deposited > 0
					? '<td class="num">' + dinero(p.layaway.value) + "</td>" // Liberado: sus abonos ya están en su saldo o se le devolvieron.
					: '<td class="num">' + dinero(p.total) + (p.credit_used ? '<br><span class="sub">' + esc(sprintf(__("+ %s store credit", "dox-pos"), dinero(p.credit_used))) + "</span>" : "") + "</td>") +
				'<td><span class="tag ' + cls + '">' + esc(p.label) + "</span>" +
					(p.loss ? '<br><span class="tag r">' + esc(__("Loss", "dox-pos")) + " −" + dinero(p.loss) + "</span>" : "") +
					(p.late ? '<br><span class="tag y" title="' + esc(sprintf(__("Recorded on %1$s. Reason: %2$s", "dox-pos"), p.late.entered, p.late.reason)) + '">' + esc(__("Registered late", "dox-pos")) + "</span>" : "") +
					(p.status === "apartado" ? (p.layaway && p.layaway.expired ? '<br><span class="tag r">' + esc(__("Expired", "dox-pos")) + "</span>" : '<br><span class="sub">' + esc(p.layaway ? textoPlazo(p.layaway) : sprintf(__("expires in %d h", "dox-pos"), p.hours_left)) + "</span>") : "") +
					(p.tracking ? '<br><span class="sub">' + (p.tracking_url ? '<a href="' + esc(p.tracking_url) + '" target="_blank" rel="noopener">' + esc(p.tracking) + "</a>" : esc(p.tracking)) + "</span>" : "") + "</td>";
			_mon = null;
			const td = document.createElement("td");
			td.className = "acts";
			botonesPedido(p, td, false);
			tr.appendChild(td);
			tb.appendChild(tr);
		});
	}
	const accionesEnCurso = new Set();
	async function accion(p, act, extra) {
		const claveAcc = p && p.id ? p.id + ":" + act : "";
		if (claveAcc && accionesEnCurso.has(claveAcc)) return;
		if (claveAcc) accionesEnCurso.add(claveAcc);
		try {
			const r = await post("orders/" + p.id + "/" + act, extra || {});
			await Promise.all([cargarPedidos(), refrescarStock()]);
			emit("pedido", { id: p.id, act: act }); // Los añadidos se enteran (el asistente repinta sus pendientes).
			const s = r && ((r.order && r.order.ship) || r.ship); // La ruta devuelve {order}; el asistente, el pedido directo.
			if (act === "shipped" && s) {
				// Qué pasó con el aviso a la clienta, y el WhatsApp con la guía a un toque.
				let t = s.demo ? esc(__("This is a demo order: no emails are sent.", "dox-pos")) : (s.email ? esc(sprintf(s.sent ? __("An email with the tracking number and the tracking link reached %s.", "dox-pos") : __("The email to %s could not be sent.", "dox-pos"), s.email)) : esc(__("This order has no email address.", "dox-pos")));
				if (s.whatsapp) t += " " + esc(MSG.also);
				modal("<h3>" + esc(__("Marked as shipped", "dox-pos")) + '</h3><p class="mp">' + t + '</p><div class="mbtn">' + (s.whatsapp ? '<a class="go" href="' + esc(s.whatsapp) + '" target="_blank" rel="noopener">' + esc(MSG.tell) + "</a>" : "") + '<button type="button" class="go alt" id="m-no">' + esc(__("Done", "dox-pos")) + "</button></div>");
				$("#m-no").onclick = cerrarModal;
				return;
			}
			const msgs = { paid: __("Payment confirmed. It is now ready to ship.", "dox-pos"), release: __("Layaway released. The product goes back to stock.", "dox-pos"), shipped: __("Marked as shipped.", "dox-pos"), delivered: __("Delivered. The order is closed.", "dox-pos"), cancel: __("Order cancelled. The stock goes back.", "dox-pos"), restore: r && r.order ? sprintf(__("Order restored: %s.", "dox-pos"), r.order.label) : "" };
			let msg = msgs[act];
			const lo = r && r.order && r.order.layaway;
			if (act === "paid" && p.status === "apartado") msg = __("Layaway paid. It is now ready to ship.", "dox-pos");
			else if (act === "deposit") msg = lo && lo.open ? sprintf(__("Deposit recorded. Left to pay: %s.", "dox-pos"), dinero(lo.remaining, (r.order.currency || ""))) : __("Deposit recorded: the layaway is paid in full.", "dox-pos");
			else if (act === "deadline") msg = lo && lo.never ? __("Deadline changed: it has no deadline now.", "dox-pos") : sprintf(__("Deadline changed: it expires on %s.", "dox-pos"), lo ? lo.due : "");
			else if (act === "release" && extra && extra.refund) msg = __("Layaway released. The deposits were given back to the customer.", "dox-pos");
			else if (act === "release" && p.layaway && p.layaway.deposited > 0) msg = __("Layaway released. What was deposited is now the customer’s store credit.", "dox-pos");
			if (act === "cancel" && (p.status === "sin_pagar" || p.status === "fallido")) msg = __("Order cancelled.", "dox-pos");
			else if (act === "loss") msg = extra && extra.amount > 0 ? __("Loss noted.", "dox-pos") : __("Loss removed.", "dox-pos");
			if (r && r.order && r.order.warning) msg = r.order.warning; // Algún abono no se pudo devolver.
			toast(msg);
		} catch (e) {
			if (e.message !== "sesion") toast(e.message);
		} finally {
			if (claveAcc) accionesEnCurso.delete(claveAcc);
		}
	}

	// ---------- entradas ----------
	async function guardarEntrada() {
		if (st.ocupado || !st.entrada.length) return;
		st.ocupado = true;
		pintarSum();
		const soltar = ocupar($("#reg2"), __("Saving\u2026", "dox-pos"));
		const payload = { ref: uuid(), lines: st.entrada.map((l) => ({ id: l.vid, qty: l.n, cost: l.c || "", real: l.real || 0 })), supplier: $("#e-prov").value.trim(), invoice: $("#e-fac").value.trim(), date: $("#e-fec").value, note: $("#e-nota").value.trim() };
		const resumen = resumenLineas(st.entrada);
		const limpiar = () => {
			st.entrada = [];
			$("#e-nota").value = "";
			$("#e-fac").value = "";
			pintarTodo();
			verPane("#paneseg2", "buscar");
		};
		// Siempre se intenta mandar de verdad; solo si la petición falla por la red se guarda en el teléfono.
		{
			try {
				const d = await registrarEntrada(payload);
				if (d) {
					limpiar();
					await Promise.all([refrescarStock(), cargarEntradas()]);
					const ch = (d.entry.cost_changes || []).length;
					const msg = sprintf(_n("Entry saved. The stock went up by %d unit.", "Entry saved. The stock went up by %d units.", d.entry.units, "dox-pos"), d.entry.units) + (ch ? " " + sprintf(_n("The average cost changed on %d product.", "The average cost changed on %d products.", ch, "dox-pos"), ch) : "");
					toast(msg, typeof window.DoxPOSTicket === "function" && d.entry && d.entry.id ? { texto: __("Print labels", "dox-pos"), fn: () => imprimirEtiquetasEntrada(d.entry.id) } : null);
				}
			} catch (e) {
				if (e.red) {
					if (encolar("entrada", "entries", payload, resumen)) limpiar();
				} else if (e.message !== "sesion") {
					toast(e.message);
				}
			}
		}
		st.ocupado = false;
		soltar();
		pintarSum();
	}
	// Dar de baja lo dañado, perdido o regalado: las líneas del inventario restan en vez de sumar, con su motivo
	// y el valor de pérdida por unidad (al costo del producto si lo tiene, o escrito a mano). Pide conexión.
	function modalBaja() {
		if (st.ocupado || !st.entrada.length) return;
		if (sinRed()) { toast(__("You need a connection to write stock off.", "dox-pos")); return; }
		const motivos = cfg.writeoff || {};
		const lineas = st.entrada.map((l) => Object.assign({}, l)); // Copia congelada al abrir: un escaneo con el modal abierto no desalinea los campos.
		const uds = lineas.reduce((a, l) => a + l.n, 0);
		const curBase = cfg.base_currency && CAJA && String(cfg.base_currency).toUpperCase() !== CAJA ? " (" + String(cfg.base_currency).toUpperCase() + ")" : "";
		const filas = lineas.map((l, i) => {
			const d = st.vars[l.vid];
			const nom = d ? d.p.name : "#" + l.vid;
			const et = d && d.v && d.v.label ? d.v.label : "";
			const init = l.c > 0 ? redondearB(l.c) : (cfg.costs ? costoConocido(l.vid) : 0);
			const tit = nom + (et ? " · " + et : "") + " ×" + l.n;
			return '<div class="wo-line"><span title="' + esc(tit) + '"><b>' + esc(nom) + "</b>" + (et ? " · " + esc(et) : "") + " ×" + l.n + '</span><input inputmode="' + IMB + '" data-bcos="' + i + '" autocomplete="off" placeholder="0" value="' + esc(init ? milesB(init) : "") + '" aria-label="' + esc(sprintf(/* translators: %s: product name */ __("Loss per unit for %s", "dox-pos"), nom)) + '"></div>';
		}).join("");
		modal("<h3>" + esc(__("Write off stock", "dox-pos")) + '</h3><p class="mp">' + esc(sprintf(_n("%d unit will come out of the inventory. It is not a sale: it is noted as a loss in the reports.", "%d units will come out of the inventory. It is not a sale: it is noted as a loss in the reports.", uds, "dox-pos"), uds)) + "</p>" +
			'<fieldset class="field wo-fs"><legend>' + esc(__("Loss per unit", "dox-pos") + curBase) + '</legend><div class="wo-lines">' + filas + '</div></fieldset>' +
			'<p class="mp" id="m-btot" aria-live="polite"></p>' +
			'<div class="field mt"><label for="m-bmot">' + esc(__("Why", "dox-pos")) + '</label><select id="m-bmot">' + Object.keys(motivos).map((k) => '<option value="' + esc(k) + '">' + esc(motivos[k]) + "</option>").join("") + '</select></div><div class="field mt"><label for="m-bnota">' + esc(__("Note", "dox-pos")) + '</label><input id="m-bnota" autocomplete="off" placeholder="' + esc(__("Bought before the inventory, came out with a defect", "dox-pos")) + '"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Write off", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		const inps = Array.from(document.querySelectorAll("#modal-card [data-bcos]"));
		const pintarTotalBaja = () => {
			let val = 0, sin = 0;
			inps.forEach((inp, i) => {
				const v = numB(inp.value);
				if (v > 0) val += lineas[i].n * v;
				else sin++;
			});
			val = redondearB(val);
			$("#m-btot").innerHTML = val > 0
				? "<b>" + esc(sprintf(/* translators: %s: total loss amount */ __("Loss: %s", "dox-pos"), dineroB(val))) + "</b>" + (sin ? " · " + esc(sprintf(_n("%d line with no value", "%d lines with no value", sin, "dox-pos"), sin)) : "")
				: "<b>" + esc(__("No loss value yet", "dox-pos")) + "</b> · " + esc(__("You can type what each unit cost, or leave it blank and set it later.", "dox-pos"));
		};
		inps.forEach((inp) => {
			inp.addEventListener("focus", () => inp.select());
			inp.addEventListener("input", () => { formatearMiles(inp, false, MB); pintarTotalBaja(); });
		});
		pintarTotalBaja();
		$("#m-no").onclick = cerrarModal;
		$("#m-ok").onclick = async () => {
			// Si la etiqueta preseleccionada para entrada tiene 0 piezas, no la forzamos en la baja: elegimos una con piezas (> 0).
			const payload = {
				ref: uuid(),
				reason: $("#m-bmot").value,
				note: $("#m-bnota").value.trim(),
				lines: lineas.map((l, i) => {
					const d = st.vars[l.vid];
					let real = l.real || 0;
					if (d && d.v && d.v.split && Array.isArray(d.v.split.reals)) {
						const cur = d.v.split.reals.find((r) => r.id === real);
						if (!cur || !(cur.qty > 0)) {
							const con = d.v.split.reals.find((r) => r.qty > 0);
							real = con ? con.id : 0;
						}
					}
					const v = inps[i] ? numB(inps[i].value) : (l.c || 0);
					// Mandamos no_value:true y cost:0 cuando la persona dejó la casilla vacía para no caer al costo del producto.
					return { id: l.vid, qty: l.n, cost: v > 0 ? v : 0, no_value: !(v > 0), real: real };
				})
			};
			// Reintentar la misma baja tras un corte manda la misma referencia para nunca descontar dos veces.
			const huellaBaja = JSON.stringify(Object.assign({}, payload, { ref: "" }));
			// Pasado un rato ya no es un reintento, es otra baja igual: la tienda contestaría la de antes sin descontar.
			if (st.refBaja && st.refBaja[0] === huellaBaja && Date.now() - st.refBaja[2] < 36e5) payload.ref = st.refBaja[1];
			else st.refBaja = [huellaBaja, payload.ref, Date.now()];
			cerrarModal();
			st.ocupado = true;
			pintarSum();
			const soltar = ocupar($("#baja2"), __("Saving\u2026", "dox-pos"));
			try {
				const r = await post("writeoffs", payload);
				st.refBaja = null;
				st.entrada = [];
				pa.at = 0;
				$("#e-nota").value = "";
				pintarTodo();
				verPane("#paneseg2", "buscar");
				await refrescarStock();
				toast(sprintf(_n("%d unit written off.", "%d units written off.", r.units, "dox-pos"), r.units) + (r.value ? " " + sprintf(__("Loss: %s", "dox-pos"), dineroB(r.value)) + "." : ""));
			} catch (e) {
				if (e.code === "dox_pos_sin_confirmar") st.refBaja = null; // Ya se le dijo que revise: si la repite, es otra.
				if (e.message !== "sesion") toast(e.message);
			}
			st.ocupado = false;
			soltar();
			pintarSum();
		};
	}
	// Editar el valor de pérdida (y la nota) de una baja ya registrada, sin tocar existencias ni fecha.
	function modalEditarBaja(w) {
		if (!w || !w.id) return;
		if (sinRed()) { toast(__("You need a connection to edit a write-off.", "dox-pos")); return; }
		const uds = w.units || Math.abs(w.delta || 0) || 1;
		const curBase = cfg.base_currency && CAJA && String(cfg.base_currency).toUpperCase() !== CAJA ? " (" + String(cfg.base_currency).toUpperCase() + ")" : "";
		const tieneVal = w.unit_cost !== null && w.unit_cost !== undefined && Number(w.unit_cost) > 0;
		const notaLibre = w.note_body !== undefined ? w.note_body : (w.note || "");
		const motivoSub = [w.reason_label || "", w.piece_label || ""].filter(Boolean).join(" · ");
		modal("<h3>" + esc(__("Write-off loss", "dox-pos")) + '</h3><p class="mp"><b>' + esc(w.name) + "</b> · " + esc(sprintf(_n("%d unit", "%d units", uds, "dox-pos"), uds)) + (w.date ? " · " + esc(w.date) : "") + (motivoSub ? "<br>" + esc(motivoSub) : "") + "</p>" +
			'<div class="field"><label for="m-wcos">' + esc(__("Loss per unit", "dox-pos") + curBase) + '</label><input id="m-wcos" inputmode="' + IMB + '" autocomplete="off" placeholder="0" value="' + esc(tieneVal ? milesB(redondearB(w.unit_cost)) : "") + '"></div>' +
			'<p class="mp" id="m-wtot" aria-live="polite"></p>' +
			'<div class="field mt"><label for="m-wnota">' + esc(__("Note", "dox-pos")) + '</label><input id="m-wnota" autocomplete="off" value="' + esc(notaLibre) + '"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Save", "dox-pos")) + "</button>" + (tieneVal ? '<button type="button" class="go alt" id="m-wdel">' + esc(__("Remove value", "dox-pos")) + "</button>" : "") + '<button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		const inp = $("#m-wcos");
		const pintarTot = () => {
			const v = numB(inp.value);
			$("#m-wtot").innerHTML = v > 0
				? "<b>" + esc(sprintf(/* translators: %s: total loss amount */ __("Total loss: %s", "dox-pos"), dineroB(redondearB(v * uds)))) + "</b>"
				: "<b>" + esc(__("No value set", "dox-pos")) + "</b>";
		};
		inp.addEventListener("focus", () => inp.select());
		inp.addEventListener("input", () => { formatearMiles(inp, false, MB); pintarTot(); });
		pintarTot();
		let guardando = false;
		const botones = Array.from(document.querySelectorAll("#modal-card .mbtn button"));
		const guardar = async (costVal, btn) => {
			if (guardando) return;
			guardando = true;
			botones.forEach((b) => { b.disabled = true; });
			const soltar = ocupar(btn, __("Saving\u2026", "dox-pos"));
			try {
				await post("writeoffs/" + w.id, { cost: costVal, note: $("#m-wnota").value.trim() });
				pa.at = 0;
				cerrarModal();
				toast(__("Write-off updated.", "dox-pos"));
				cargarHistorial();
			} catch (e) {
				guardando = false;
				soltar();
				botones.forEach((b) => { b.disabled = false; });
				if (e.message !== "sesion") toast(e.message);
			}
		};
		$("#m-ok").onclick = (e) => { const v = numB(inp.value); guardar(v > 0 ? v : "", e.currentTarget); };
		if ($("#m-wdel")) $("#m-wdel").onclick = (e) => guardar("", e.currentTarget);
		$("#m-no").onclick = cerrarModal;
		inp.focus();
	}
	// Manda la entrada. Si esa factura ya estaba registrada (desde otro teléfono, por ejemplo),
	// la tienda lo dice y aquí se pregunta: con "sí" se vuelve a mandar insistiendo (force);
	// con "no" devuelve null y el formulario se queda como estaba.
	async function registrarEntrada(payload) {
		try {
			return await post("entries", payload);
		} catch (e) {
			if (e.code !== "dox_pos_factura_repetida") throw e;
			const otra = await preguntar(e.message + " " + __("Is this a different entry?", "dox-pos"), __("Yes, record it", "dox-pos"), __("No", "dox-pos"));
			if (!otra) return null;
			return post("entries", Object.assign({}, payload, { force: true }));
		}
	}
	async function cargarEntradas() {
		try {
			const d = await api("entries");
			st.entradas = d.items || [];
			pintarEntradas();
		} catch (e) { /* se queda lo que había */ }
	}
	function pintarEntradas() {
		const ul = $("#entradas");
		ul.innerHTML = st.entradas.length ? "" : '<li class="empty" style="padding:8px 2px">' + esc(__("No stock entries recorded yet.", "dox-pos")) + "</li>";
		st.entradas.forEach((e) => {
			const li = document.createElement("li");
			li.className = "lin" + (e.status !== "ok" ? " off" : "");
			// Cada prenda con su foto y su nombre, que abre la ficha; debajo, de dónde vino la entrada.
			// Quien no puede entrar a Productos las ve igual, pero sin abrir nada.
			const abre = !!cfg.products;
			const prendas = (e.lines && e.lines.length ? e.lines : []).map((l) => {
				const foto = '<span class="thumb sm">' + (l.image ? '<img src="' + esc(l.image) + '" alt="" loading="lazy">' : esc(iniciales(l.name || ""))) + "</span>";
				const txt = "<span>" + esc(l.name) + (l.qty > 1 ? ' <b>×' + l.qty + "</b>" : "") + "</span>";
				return abre
					? '<button type="button" class="epz" data-pid="' + (l.pid || l.id) + '">' + foto + txt + "</button>"
					: '<span class="epz">' + foto + txt + "</span>";
			}).join("");
			li.innerHTML =
				'<span class="n">' + (prendas ? '<span class="epl">' + prendas + "</span>" : esc(e.items)) + "<i>" + esc(e.date) + (e.supplier ? " · " + esc(e.supplier) : "") + (e.invoice ? " · " + esc(e.invoice) : "") + (e.user ? " · " + esc(e.user) : "") + (e.cost ? " · " + dineroBase(e.cost) : "") + (e.status !== "ok" ? " · " + esc(__("voided", "dox-pos")) : "") + "</i></span>" +
				'<span class="v">+' + e.units + "</span>";
			li.querySelectorAll("button.epz").forEach((b) => { b.onclick = () => verProducto(+b.dataset.pid); });
			if (e.status === "ok") {
				const acts = document.createElement("span");
				acts.className = "eacts";
				if (typeof window.DoxPOSTicket === "function") {
					const bEt = document.createElement("button");
					bEt.type = "button";
					bEt.className = "undo";
					bEt.textContent = __("Print labels", "dox-pos");
					bEt.onclick = () => imprimirEtiquetasEntrada(e.id, bEt);
					acts.appendChild(bEt);
				}
				const b = document.createElement("button");
				b.type = "button";
				b.className = "undo";
				b.textContent = __("Void", "dox-pos");
				b.onclick = () => confirmar(sprintf(_n("Void this entry? %d unit is taken back.", "Void this entry? %d units are taken back.", e.units, "dox-pos"), e.units), async () => {
					try {
						await post("entries/" + e.id + "/cancel", {});
						await Promise.all([cargarEntradas(), refrescarStock()]);
						toast(__("Entry voided.", "dox-pos"));
					} catch (err) {
						if (err.message !== "sesion") toast(err.message);
					}
				});
				acts.appendChild(b);
				li.appendChild(acts);
			}
			ul.appendChild(li);
		});
		pintarCestas();
	}

	// ---------- autoguardado de la venta en curso (sobrevive cambios a WhatsApp en celular) ----------
	// Prefijo dinámico por sitio y actor efectivo (PIN o sesión WP) para que en equipos compartidos no se mezclen borradores ni cola offline.
	const memScope = () => {
		const pinOn = !!(cfg.counter && cfg.counter.pro && cfg.counter.pro.pin_on);
		if (pinOn) {
			if (!cfg.user_id) return ""; // Pantalla bloqueada por PIN: no leer ni pisar borradores ni colas de otro cajero.
			// Si el navegador mandó una cookie PIN vieja en una pestaña nueva sin sessionStorage vigente, tampoco leemos borradores ni cola.
			try {
				const raw = sessionStorage.getItem("dox_pos_cashier");
				const c = raw ? JSON.parse(raw) : null;
				if (!c || !c.token || !(c.exp * 1000 > Date.now())) return "";
			} catch (e) { return ""; }
		}
		return (cfg.memory || cfg.url || "") + ":" + (cfg.user_id || cfg.user || "");
	};
	const borrVentaKey = () => { const sc = memScope(); return sc ? "dox_pos_borrador_venta:" + sc : ""; };
	const colaKey = () => { const sc = memScope(); return sc ? "dox_pos_cola:" + sc : ""; };
	const borradorKey = () => { const sc = memScope(); return sc ? "dox_pos_borrador:" + sc : ""; };
	let borrVentaTimer = 0;
	let restaurandoVenta = false;
	function snapshotVars(lineas) {
		const out = {};
		(lineas || []).forEach((l) => { if (l && l.vid && st.vars[l.vid]) out[l.vid] = st.vars[l.vid]; });
		return out;
	}
	function borrarBorradorVenta() {
		clearTimeout(borrVentaTimer);
		const k = borrVentaKey();
		if (!k) return;
		try { localStorage.removeItem(k); } catch (e) { /* sin memoria */ }
	}
	function guardarBorradorVenta() {
		if (restaurandoVenta || cfg.counter_only || !$("#f-nom")) return;
		const k = borrVentaKey();
		if (!k) return;
		const nom = $("#f-nom").value;
		const tel = $("#f-tel") ? $("#f-tel").value : "";
		const mail = $("#f-mail") ? $("#f-mail").value : "";
		const doc = $("#f-doc") ? $("#f-doc").value : "";
		const dep = $("#f-dep") ? $("#f-dep").value : "";
		const ciu = $("#f-ciu") ? $("#f-ciu").value : "";
		const dir = $("#f-dir") ? $("#f-dir").value : "";
		const cp = $("#f-cp") ? $("#f-cp").value : "";
		const nota = $("#f-nota") ? $("#f-nota").value : "";
		const desc = $("#f-desc") ? $("#f-desc").value : "0";
		const env = $("#f-env") ? $("#f-env").value : "0";
		const tiene = st.lineas.length || st.libres.length || st.abono || nom.trim() || tel.trim() || mail.trim() || doc.trim() || dir.trim() || nota.trim();
		if (!tiene) { borrarBorradorVenta(); return; }
		try {
			localStorage.setItem(k, JSON.stringify({
				at: Date.now(),
				lineas: st.lineas,
				libres: st.libres,
				abono: st.abono,
				vars: snapshotVars(st.lineas),
				canal: st.canal,
				lang: st.lang,
				pago: st.pago,
				partes: st.partes,
				rate: st.rate ? { id: st.rate.id, method_id: st.rate.method_id, instance_id: st.rate.instance_id } : null,
				refVenta: st.refVenta || null,
				nomAuto: nomAuto || "",
				docAuto: docAuto || "",
				mailAuto: mailAuto || "",
				dirAuto: dirAuto || null,
				nom, tel, mail, doc, dep, ciu, dir, cp, nota, desc, env,
			}));
		} catch (e) { /* sin memoria */ }
	}
	function programarBorradorVenta() {
		if (restaurandoVenta) return;
		clearTimeout(borrVentaTimer);
		borrVentaTimer = setTimeout(guardarBorradorVenta, 350);
	}
	function restaurarBorradorVenta() {
		if (cfg.counter_only || !$("#f-nom")) return;
		let b = null;
		const k = borrVentaKey();
		if (!k) return;
		try { b = JSON.parse(localStorage.getItem(k) || "null"); } catch (e) { b = null; }
		if (!b || !b.at || Date.now() - b.at > 86400000) { borrarBorradorVenta(); return; }
		restaurandoVenta = true;
		try {
			Object.keys(b.vars || {}).forEach((k) => { if (b.vars[k]) st.vars[k] = b.vars[k]; });
			st.lineas = (b.lineas || []).filter((l) => l && st.vars[l.vid]);
			st.libres = Array.isArray(b.libres) ? b.libres : [];
			st.abono = b.abono || null;
			if (Array.isArray(b.refVenta) && b.refVenta.length === 2) st.refVenta = b.refVenta;
			if (b.canal && CANALES.some((c) => c.name === b.canal)) st.canal = b.canal;
			ponerIdioma(b.lang);
			if (b.pago && PAGOS.some((x) => x[0] === b.pago)) st.pago = b.pago;
			st.partes = partesGuardadas(b.partes);
			pintarChips();
			if ($("#f-nom")) $("#f-nom").value = b.nom || "";
			if ($("#f-tel")) $("#f-tel").value = b.tel || "";
			if ($("#f-mail")) $("#f-mail").value = b.mail || "";
			if ($("#f-doc")) $("#f-doc").value = b.doc || "";
			if ($("#f-dep") && b.dep) { $("#f-dep").value = b.dep; pintarCiudades(); }
			if ($("#f-ciu")) $("#f-ciu").value = b.ciu || "";
			if ($("#f-dir")) $("#f-dir").value = b.dir || "";
			if ($("#f-cp")) $("#f-cp").value = b.cp || "";
			if ($("#f-nota")) $("#f-nota").value = b.nota || "";
			if ($("#f-desc") && b.desc !== undefined) $("#f-desc").value = b.desc;
			if ($("#f-env") && b.env !== undefined) $("#f-env").value = b.env;
			nomAuto = typeof b.nomAuto === "string" ? b.nomAuto : "";
			docAuto = typeof b.docAuto === "string" ? b.docAuto : "";
			mailAuto = typeof b.mailAuto === "string" ? b.mailAuto : "";
			dirAuto = b.dirAuto && typeof b.dirAuto === "object" ? b.dirAuto : null;
			if (b.rate || (b.env !== undefined && String(b.env).trim() !== "")) envioRestaurado = { rate: b.rate || null, mantenerCosto: true };
			if (b.tel && b.tel.trim()) programarSaldo();
			if (st.lineas.length || st.libres.length || st.abono) toast(__("Restored the sale in progress.", "dox-pos"));
		} finally {
			restaurandoVenta = false;
		}
	}

	// ---------- cola sin señal: lo que no pudo salir se guarda en el teléfono y se reintenta ----------
	function leerCola() {
		const k = colaKey();
		if (!k) return [];
		try { return JSON.parse(localStorage.getItem(k) || "[]"); } catch (e) { return []; }
	}
	function guardarCola(c) {
		const k = colaKey();
		if (!k) return false;
		try {
			localStorage.setItem(k, JSON.stringify(c));
			pintarCola();
			return true;
		} catch (e) {
			pintarCola();
			return false;
		}
	}
	function encolar(tipo, path, payload, resumen) {
		const c = leerCola();
		const vars = tipo === "venta" || tipo === "apartado" ? snapshotVars(st.lineas) : undefined;
		c.push({ id: payload.ref, tipo: tipo, path: path, payload: payload, resumen: resumen, vars: vars, creado: Date.now(), error: "" });
		if (!guardarCola(c)) {
			toast(__("No signal and this browser would not save the record locally. Keep this screen open and try again when the connection is back.", "dox-pos"));
			return false;
		}
		toast(tipo === "entrada" ? __("No signal. The entry is kept on this phone and goes in on its own when the connection is back.", "dox-pos")
			: tipo === "apartado" ? __("No signal. The layaway is kept on this phone and goes in on its own when the connection is back.", "dox-pos")
			: __("No signal. The sale is kept on this phone and goes in on its own when the connection is back.", "dox-pos"));
		return true;
	}
	function quitarDeCola(id) {
		guardarCola(leerCola().filter((x) => x.id !== id));
	}
	function marcarErrorCola(id, msg) {
		const c = leerCola();
		const it = c.find((x) => x.id === id);
		if (!it) return;
		it.error = String(msg || __("Could not be recorded.", "dox-pos"));
		guardarCola(c);
	}
	function limpiarErrorCola(id) {
		const c = leerCola();
		const it = c.find((x) => x.id === id);
		if (!it) return;
		it.error = "";
		guardarCola(c);
	}
	async function cargarDesdeCola(item) {
		const p = item.payload || {};
		const varsSnap = item.vars || {};
		const lineasPrev = (p.lines || []).map((l) => ({ vid: l.id, n: l.qty || 1, real: l.real || 0 })).filter((l) => l.vid && (varsSnap[l.vid] || st.vars[l.vid]));
		if (lineasPrev.length !== (p.lines || []).length) {
			toast(__("This older record cannot be edited in Sell; use Retry or Discard.", "dox-pos"));
			return;
		}
		if (st.lineas.length || st.libres.length || st.abono) {
			if (!(await preguntar(__("There is already a sale in Sell. Replace it with this one from the queue?", "dox-pos"), __("Yes, replace it", "dox-pos"), __("Keep current", "dox-pos")))) {
				modalCola();
				return;
			}
		}
		restaurandoVenta = true;
		try {
			limpiarPedido();
			Object.keys(varsSnap).forEach((k) => { if (varsSnap[k]) st.vars[k] = varsSnap[k]; });
			st.lineas = lineasPrev;
			st.libres = (p.free || []).map((f) => ({ name: f.name || "", price: +f.price || 0, n: f.qty || 1, image: f.image || 0, url: f.url || "" }));
			st.abono = p.deposit && +p.deposit.amount > 0 ? { name: p.deposit.name || "", amount: +p.deposit.amount } : null;
			if (p.channel && CANALES.some((c) => c.name === p.channel)) st.canal = p.channel;
			ponerIdioma(p.customer && p.customer.lang);
			if (p.payment && PAGOS.some((x) => x[0] === p.payment)) st.pago = p.payment;
			st.partes = partesGuardadas((p.payments || []).map((x) => ({ key: x.key, v: +x.amount || 0, m: true })));
			const cu = p.customer || {};
			if ($("#f-nom")) $("#f-nom").value = cu.name || "";
			if ($("#f-tel")) $("#f-tel").value = cu.phone || "";
			if ($("#f-mail")) $("#f-mail").value = cu.email || "";
			if ($("#f-doc")) $("#f-doc").value = cu.tax_id || "";
			if ($("#f-dep")) { $("#f-dep").value = cu.state || ""; pintarCiudades(); }
			if ($("#f-ciu")) $("#f-ciu").value = cu.city || "";
			if ($("#f-dir")) $("#f-dir").value = cu.address || "";
			if ($("#f-cp")) $("#f-cp").value = cu.postcode || "";
			if ($("#f-nota")) $("#f-nota").value = p.note || "";
			if ($("#f-desc")) $("#f-desc").value = p.discount ? (miles(redondear(p.discount)) || "0") : "0";
			if ($("#f-env")) $("#f-env").value = p.shipping && p.shipping.cost ? (miles(redondear(p.shipping.cost)) || "0") : "0";
			envioRestaurado = { rate: p.shipping ? { method_id: p.shipping.method_id, instance_id: p.shipping.instance_id } : null, mantenerCosto: true };
		} finally {
			restaurandoVenta = false;
		}
		quitarDeCola(item.id);
		pintarChips();
		pintarEnvio();
		pintarTodo();
		if (p.customer && p.customer.phone) programarSaldo();
		cerrarModal();
		ir("vender");
		verPane("#paneseg", "pedido");
		toast(__("Loaded in Sell so you can fix and record it again.", "dox-pos"));
	}
	function modalCola() {
		const c = leerCola();
		if (!c.length) { cerrarModal(); return; }
		const hora = (t) => (t ? new Date(t).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" }) : "");
		let h = "<h3>" + esc(__("Records saved on this phone", "dox-pos")) + '</h3><ul class="cola-lista">';
		c.forEach((it) => {
			const esVenta = !cfg.counter_only && it.tipo === "venta";
			h += '<li class="cola-it' + (it.error ? " err" : "") + '"><div class="cola-cab"><b>' + esc(it.resumen || it.tipo) + "</b><small>" + esc(hora(it.creado)) + "</small></div>" +
				(it.error ? '<div class="cola-err">' + esc(it.error) + "</div>" : '<div class="sub">' + esc(__("Waiting for connection to be sent.", "dox-pos")) + "</div>") +
				'<div class="cola-acc"><button type="button" class="mini main" data-cq-retry="' + esc(it.id) + '">' + esc(__("Retry", "dox-pos")) + "</button>" +
				(esVenta ? '<button type="button" class="mini" data-cq-edit="' + esc(it.id) + '">' + esc(__("Edit in Sell", "dox-pos")) + "</button>" : "") +
				'<button type="button" class="mini sec" data-cq-del="' + esc(it.id) + '">' + esc(__("Discard", "dox-pos")) + "</button></div></li>";
		});
		h += '</ul><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>";
		modal(h, "wide");
		$("#m-no").onclick = cerrarModal;
		$("#modal-card").querySelectorAll("[data-cq-retry]").forEach((b) => {
			b.onclick = async () => {
				const id = b.dataset.cqRetry;
				limpiarErrorCola(id);
				b.disabled = true;
				await vaciarCola(id);
				if (!$("#modal").hidden) {
					if (leerCola().length) modalCola(); else cerrarModal();
				}
			};
		});
		$("#modal-card").querySelectorAll("[data-cq-edit]").forEach((b) => {
			b.onclick = () => {
				const it = leerCola().find((x) => x.id === b.dataset.cqEdit);
				if (it) cargarDesdeCola(it);
			};
		});
		$("#modal-card").querySelectorAll("[data-cq-del]").forEach((b) => {
			b.onclick = async () => {
				const id = b.dataset.cqDel;
				const it = leerCola().find((x) => x.id === id);
				if (!it) return;
				if (!(await preguntar(sprintf(__("Discard “%s”? It was not recorded in the store.", "dox-pos"), it.resumen || it.tipo), __("Yes, discard", "dox-pos"), __("Keep", "dox-pos")))) {
					modalCola();
					return;
				}
				quitarDeCola(id);
				if (leerCola().length) modalCola();
			};
		});
	}
	function pintarCola() {
		const c = leerCola();
		const bar = $("#cola");
		if (!bar) return;
		if (!c.length && conectado) { bar.hidden = true; bar.classList.remove("con-err"); return; }
		bar.hidden = false;
		const n = c.length;
		const conErr = c.filter((x) => x.error).length;
		const pend = n - conErr;
		bar.classList.toggle("con-err", conErr > 0);
		let txt = "<b>" + esc(conErr > 0 ? __("Needs review.", "dox-pos") : (conectado ? __("Waiting to be sent.", "dox-pos") : __("No signal.", "dox-pos"))) + "</b> ";
		if (n) {
			if (conErr > 0) {
				txt += esc(sprintf(_n("%d record could not be sent and is still saved on this phone.", "%d records could not be sent and are still saved on this phone.", conErr, "dox-pos"), conErr));
				if (pend > 0) txt += " " + esc(sprintf(_n("%d more waiting.", "%d more waiting.", pend, "dox-pos"), pend));
			} else if (st.pinPausa) {
				txt += esc(sprintf(_n("%d record kept on this phone", "%d records kept on this phone", n, "dox-pos"), n)) + " · " + esc(__("Enter your PIN to send queued records.", "dox-pos"));
			} else {
				txt += esc(sprintf(_n("%d record kept on this phone", "%d records kept on this phone", n, "dox-pos"), n)) + esc(conectado ? __(", sending\u2026", "dox-pos") : __("; they go in on their own when the connection is back.", "dox-pos"));
			}
			txt += ' <button type="button" class="mini" id="cola-ver">' + esc(__("View queue", "dox-pos")) + "</button>";
			if (conectado && pend > 0) txt += ' <button type="button" class="mini" id="cola-reintentar">' + esc(__("Send now", "dox-pos")) + "</button>";
		} else {
			txt += esc(__("Whatever you record is kept on this phone and goes in on its own when the connection is back.", "dox-pos"));
		}
		bar.innerHTML = txt;
		const bv = $("#cola-ver");
		if (bv) bv.onclick = modalCola;
		const b = $("#cola-reintentar");
		if (b) b.onclick = () => vaciarCola(null, true);
	}
	async function vaciarCola(soloId, manual) {
		if (st.sincronizando) { pintarCola(); return; }
		const ini = leerCola();
		const listaIni = soloId ? ini.filter((x) => x.id === soloId) : ini.filter((x) => !x.error);
		if (!listaIni.length) { pintarCola(); return; }
		st.sincronizando = true;
		// Se manda cuando la red responde de verdad, no cuando navigator.onLine lo dice.
		if (!(await ping())) { st.sincronizando = false; pintarCola(); return; }
		const actual = leerCola(); // Se vuelve a leer: mientras se comprobaba la red pudo cambiar.
		const c = soloId ? actual.filter((x) => x.id === soloId) : actual.filter((x) => !x.error);
		let hechos = 0;
		for (const item of c) {
			try {
				let d;
				try {
					d = await post(item.path, item.payload);
				} catch (e) {
					// La factura ya estaba registrada cuando llegó la conexión: se pregunta antes de descartar.
					if (e.code !== "dox_pos_factura_repetida") throw e;
					if (!(await preguntar(e.message + " " + __("Is this a different entry?", "dox-pos"), __("Yes, record it", "dox-pos"), __("No, discard it", "dox-pos")))) {
						quitarDeCola(item.id);
						toast(sprintf(__("Entry discarded: %s.", "dox-pos"), item.resumen));
						continue;
					}
					item.payload.force = true;
					d = await post(item.path, item.payload);
				}
				quitarDeCola(item.id);
				hechos++;
				if (item.tipo === "entrada") toast(sprintf(__("Entry saved: %s.", "dox-pos"), item.resumen));
				else if (item.tipo === "apartado" && d.deposit_error) toast(sprintf(__("Layaway #%1$s recorded, but its deposit did not go in: %2$s Charge the money again from the order.", "dox-pos"), d.order.number, d.deposit_error)); // Sin esto, el abono cobrado sin señal se perdería sin aviso.
				else if (item.tipo === "apartado") toast(sprintf(MSG.recorded, d.order.number));
				else toast(sprintf(__("Sale recorded: order #%s.", "dox-pos"), d.order.number));
			} catch (e) {
				if (e.red || e.message === "sesion") break; // sigue sin señal: se espera
				// Pantalla bloqueada por PIN (423): se pausa la cola sin marcar los registros como error permanente.
				if (e.status === 423 || e.code === "dox_pos_pin") {
					st.pinPausa = true;
					if ((soloId || manual) && e.message) toast(e.message);
					break;
				}
				// Un fallo del servidor o de lo que hay en medio (5xx, 429, HTML de Cloudflare, un error sin código HTTP):
				// no es que la tienda lo rechazara, así que se conserva y se reintenta (la ref evita duplicados).
				if (e.sinJson || e.status === undefined || e.status >= 500 || e.status === 429) break;
				// La tienda lo rechazó (4xx, por ejemplo sin stock): se conserva marcado con el error para corregirlo o descartarlo.
				marcarErrorCola(item.id, e.message);
				toast(sprintf(__("%1$s needs review: %2$s", "dox-pos"), item.resumen, e.message));
			}
		}
		st.sincronizando = false;
		pintarCola();
		if (hechos) { refrescarStock(); cargarPedidos(); cargarEntradas(); }
	}

	// ---------- chips, departamento y ciudad ----------
	function chip(label, pressed, fn) {
		const b = document.createElement("button");
		b.type = "button";
		b.className = "chip";
		b.textContent = label;
		b.setAttribute("aria-pressed", !!pressed);
		b.onclick = fn;
		return b;
	}
	function chips(el, lista, sel, cb) {
		el.innerHTML = "";
		const tipo = CHIP_TIPO[el.id]; // Canales y formas de pago: cada uno con su color y su icono.
		lista.forEach((x) => {
			const par = Array.isArray(x) ? x : [x, x];
			const b = chip(par[1], Array.isArray(sel) ? sel.includes(par[0]) : sel === par[0], () => cb(par[0]));
			if (tipo) {
				b.dataset.k = tipo === "canal" ? claseCanal(par[1]) : clasePago(par[0]) !== "otro" ? clasePago(par[0]) : clasePago(par[1]); // Las formas de pago propias (p_…) se reconocen por el nombre.
				b.insertAdjacentHTML("afterbegin", '<span class="ic">' + iconoChip(b.dataset.k) + "</span>");
			}
			el.appendChild(b);
		});
	}
	// De qué tipo es un canal o una forma de pago, por su nombre o su clave (las de cada tienda son libres:
	// lo que no se reconoce va en neutro).
	const CHIP_TIPO = { "f-canal": "canal", "f-pago": "pago", "ab-pago": "pago", "cr-pago": "pago", "lb-pago": "pago" };
	const claseCanal = (n) => {
		const t = String(n).toLowerCase();
		return /whats/.test(t) ? "wa" : /insta/.test(t) ? "ig" : /face|messenger/.test(t) ? "fb" : /tik/.test(t) ? "tt" : /web|p[aá]gina|site|online|tienda en l/.test(t) ? "web" : /person|tienda|local|store|mostrador|counter/.test(t) ? "per" : "otro";
	};
	const clasePago = (k) => {
		const t = String(k).toLowerCase();
		return /efectivo|cash/.test(t) ? "cash" : /tarjeta|card|dat[aá]fono|cr[eé]dito|d[eé]bito/.test(t) ? "card" : /contra|cod|delivery/.test(t) ? "cod" : /saldo|credit/.test(t) ? "credit" : /transf|bank|nequi|davi|zelle|venmo|pse|yape|plin|pix|mercado|paypal|bizum|sinpe/.test(t) ? "transfer" : "otro";
	};
	const ICONO_CHIP = {
		wa: '<path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.4 8.4 0 1 1 21 11.5z"/>',
		ig: '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r=".8" fill="currentColor"/>',
		fb: '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>',
		tt: '<path d="M9 12a4 4 0 1 0 4 4V2a5 5 0 0 0 5 5"/>',
		web: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
		per: '<path d="m2 7 4.4-4.4A2 2 0 0 1 7.8 2h8.4a2 2 0 0 1 1.4.6L22 7"/><path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M2 7h20v3a2 2 0 0 1-4 0 2 2 0 0 1-4 0 2 2 0 0 1-4 0 2 2 0 0 1-4 0 2 2 0 0 1-4 0z"/>',
		cash: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/>',
		card: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/>',
		transfer: '<path d="M17 3l4 4-4 4"/><path d="M3 7h18"/><path d="M7 21l-4-4 4-4"/><path d="M21 17H3"/>',
		cod: '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.6a1 1 0 0 0-.2-.6l-3.5-4.4A1 1 0 0 0 17.5 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
		credit: '<path d="M20 12v8H4v-8"/><path d="M2 7h20v5H2z"/><path d="M12 22V7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/>',
		otro: '<circle cx="12" cy="12" r="3"/>',
		reloj: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', // El vencimiento de un apartado (detalle del pedido).
		envio: '<path d="M1 6h13v10H1zM14 10h4l3 3v3h-7z"/><circle cx="5.5" cy="18" r="1.8"/><circle cx="17.5" cy="18" r="1.8"/>', // En qué va la entrega.
	};
	const iconoChip = (k) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONO_CHIP[k] || ICONO_CHIP.otro) + "</svg>";
	function pintarChips() {
		pintarIdioma();
		chips($("#f-canal"), CANALES.map((c) => c.name), st.canal, (x) => { st.canal = x; pintarChips(); pintarSum(); pintarEnvio(); programarEnvio(); programarBorradorVenta(); });
		if (st.partes) chips($("#f-pago"), PAGOS_YA, st.partes.map((p) => p.key), alternarParte);
		else chips($("#f-pago"), PAGOS, st.pago, (x) => { st.pago = x; pintarChips(); programarBorradorVenta(); });
		const b = $("#f-dividir");
		b.hidden = PAGOS_YA.length < 2;
		b.textContent = st.partes ? __("Only one method", "dox-pos") : __("Split the payment", "dox-pos");
		b.onclick = () => {
			if (st.partes) { st.pago = st.partes[0].key; st.partes = null; } else st.partes = [{ key: pagoYa(), v: 0, m: false }];
			pintarChips();
			programarBorradorVenta();
		};
		pintarPartes();
	}
	// El idioma de la clienta: uno de los de la tienda, o el principal.
	function ponerIdioma(x) {
		if (!IDIOMAS.length) return;
		st.lang = IDIOMAS.some((i) => i.locale === x) ? x : IDIOMAS[0].locale;
		pintarIdioma();
	}
	function pintarIdioma() {
		if ($("#f-lang")) chips($("#f-lang"), IDIOMAS.map((x) => [x.locale, x.name]), st.lang, (x) => { ponerIdioma(x); programarBorradorVenta(); });
	}
	// ---------- el pago repartido (parte en Nequi y parte en Daviplata) ----------
	function alternarParte(k) {
		if (!st.partes.some((p) => p.key === k)) st.partes.push({ key: k, v: 0, m: false });
		else if (st.partes.length > 1) st.partes = st.partes.filter((p) => p.key !== k);
		if (st.partes.length === 1) st.partes[0].m = false; // Una sola paga todo.
		pintarChips();
		programarBorradorVenta();
	}
	// Lo que falta por repartir (negativo si sobra). La primera que no se ha escrito a mano se lleva el resto.
	function repartir(total) {
		const auto = st.partes.filter((p) => !p.m);
		auto.forEach((p) => { p.v = 0; });
		const falta = () => redondear(total - st.partes.reduce((a, p) => a + p.v, 0));
		if (auto.length) auto[0].v = Math.max(0, falta());
		return falta();
	}
	function pintarPartes() {
		const box = $("#f-partes");
		if (!box) return;
		box.hidden = !st.partes;
		if (!st.partes) { box.innerHTML = ""; return; }
		const total = totales().tot, falta = repartir(total);
		const llaves = st.partes.map((p) => p.key).join("|");
		if (box.dataset.llaves !== llaves || !box.firstChild) {
			box.dataset.llaves = llaves;
			box.innerHTML = st.partes.map((p, i) => '<div class="parte"><label for="f-parte-' + i + '">' + esc((PAGOS_YA.find((x) => x[0] === p.key) || ["", p.key])[1]) + '</label><input id="f-parte-' + i + '" inputmode="' + IM + '" autocomplete="off" placeholder="0"></div>').join("") + '<div class="repar-est" aria-live="polite"></div>';
			[...box.querySelectorAll("input")].forEach((inp, i) => {
				inp.addEventListener("focus", () => inp.select());
				inp.addEventListener("input", () => {
					formatearMiles(inp, false, formatoDe(monActual()));
					st.partes[i].v = num(inp.value);
					st.partes[i].m = true;
					if (st.partes.length === 2) st.partes[1 - i].m = false; // Con dos, la otra siempre se completa sola.
					pintarPartes();
					programarBorradorVenta();
				});
			});
		}
		[...box.querySelectorAll("input")].forEach((inp, i) => { if (inp !== document.activeElement || !st.partes[i].m) inp.value = st.partes[i].v ? miles(st.partes[i].v) : ""; });
		// Suma el total pero alguna quedó en cero: todavía no está completo, falta decir cuánto entró con cada una.
		const est = box.querySelector(".repar-est"), solo = st.partes.length < 2, vacia = !falta && st.partes.some((p) => !(p.v > 0));
		est.classList.toggle("mal", solo || vacia || falta !== 0);
		est.innerHTML = solo || vacia ? "<span>" + esc(solo ? __("Choose another method above.", "dox-pos") : __("Write how much was paid with each one.", "dox-pos")) + "</span>" : "<span>" + esc(falta > 0 ? __("Missing", "dox-pos") : falta < 0 ? __("Too much", "dox-pos") : __("Complete", "dox-pos")) + "</span><span>" + dinero(falta ? Math.abs(falta) : total) + "</span>";
	}
	// Las que siguen en la tienda, de lo guardado en el teléfono.
	function partesGuardadas(arr) {
		const out = (Array.isArray(arr) ? arr : []).filter((p) => p && PAGOS_YA.some((x) => x[0] === p.key)).map((p) => ({ key: p.key, v: +p.v || 0, m: !!p.m }));
		if (out.length && out.length < arr.length) out.forEach((p) => { p.m = true; }); // Falta una que ya no está: lo suyo no se le carga a otra, queda por repartir.
		return out.length ? out : null;
	}
	// Lo que impide cobrar con el pago repartido, y el campo por corregir. Null si está bien.
	function problemaPartes(total) {
		if (!st.partes || (st.partes.length < 2 && !st.partes[0].m) || total <= 0) return null;
		const falta = repartir(total);
		const i = st.partes.findIndex((p) => !(p.v > 0));
		const campo = (n) => $("#f-parte-" + n);
		if (falta) return [sprintf(__("The payments do not add up to the total (%s). Check the amounts.", "dox-pos"), dinero(total)), campo(0)];
		return i < 0 ? null : [sprintf(__("Write how much was paid with %s, or take it off.", "dox-pos"), (PAGOS_YA.find((x) => x[0] === st.partes[i].key) || ["", ""])[1]), campo(i)];
	}
	function pintarDepartamentos() {
		const sel = $("#f-dep");
		const states = cfg.states || {};
		sel.innerHTML = '<option value="">' + esc(cfg.state_label || __("State", "dox-pos")) + "</option>" +
			Object.keys(states).map((k) => '<option value="' + esc(k) + '">' + esc(states[k]) + "</option>").join("");
		sel.onchange = () => { pintarCiudades(); fijarCiudad(); programarEnvio(); programarImpuesto(); };
	}
	// Las ciudades del departamento elegido, si el sitio tiene Colciudades.
	function pintarCiudades() {
		const lista = (cfg.cities || {})[$("#f-dep").value] || [];
		$("#ciudades").innerHTML = lista.map((c) => '<option value="' + esc(c) + '"></option>').join("");
	}
	// La ciudad escrita a mano pasa al nombre de la lista si es la misma sin contar tildes, mayúsculas ni
	// espacios de más ("medellin" -> "Medellín"). Si no está (veredas, corregimientos), se deja como se escribió.
	function ciudadDeLista() {
		const v = $("#f-ciu").value.trim();
		const lista = (cfg.cities || {})[$("#f-dep").value] || [];
		if (!v || !lista.length) return v;
		const p = plegar(v);
		return lista.find((c) => plegar(c) === p) || v;
	}
	// Solo al salir del campo, al cambiar el departamento y al guardar: mientras se escribe no se toca.
	function fijarCiudad() {
		const el = $("#f-ciu");
		const c = ciudadDeLista();
		if (c && c !== el.value) el.value = c;
		return c;
	}

	// ---------- avisos y ventanas ----------
	// Los avisos se apilan abajo (aria-live los lee el lector de pantalla), duran 3,6 s y tocarlos los cierra.
	// Con una acción ({texto, fn}, por ejemplo "Deshacer") llevan un botón y duran 9 s: da tiempo a tocarlo.
	function toast(txt, accion) {
		const box = $("#toasts");
		while (box.children.length >= 3) box.firstChild.remove();
		const t = document.createElement("div");
		t.className = "toast" + (accion ? " conacc" : "");
		t.textContent = txt;
		box.appendChild(t);
		let ido = false;
		const irse = () => {
			if (ido) return;
			ido = true;
			t.classList.add("out");
			setTimeout(() => t.remove(), 170);
		};
		if (accion) {
			const b = document.createElement("button");
			b.type = "button";
			b.textContent = accion.texto;
			b.onclick = (e) => { e.stopPropagation(); irse(); accion.fn(); };
			t.textContent = "";
			const sp = document.createElement("span");
			sp.textContent = txt;
			t.append(sp, b);
		}
		t.onclick = irse;
		setTimeout(irse, accion ? 9000 : 3600);
	}
	// La ventana entra desde el centro (CSS, @starting-style) y sale más rápido; Escape la cierra
	// y al cerrar el foco vuelve a donde estaba.
	let focoAntes = null;
	let pendiente = null; // la respuesta que espera "preguntar"
	let modalReq = 0; // secuencia de carga para modales asíncronos (verPedido, verProducto, verClienta)
	function modal(html, cls) {
		modalReq++;
		const m = $("#modal"), card = $("#modal-card");
		if (m.hidden || (m.classList.contains("out") && !m.contains(document.activeElement))) focoAntes = document.activeElement; // si una ventana lleva a otra, el foco vuelve a donde estaba antes de la primera
		clearTimeout(modalTimer); // si uno se estaba cerrando, el nuevo no se lleva su escondida
		responder(false); // si había una pregunta abierta, queda en "no"
		card.removeAttribute("aria-label");
		card.className = "card" + (cls ? " " + cls : "");
		_monModal = monActual(); // Abierto desde un pedido de otra moneda (enMoneda): sus importes siguen en ella.
		card.innerHTML = html;
		m.classList.remove("out");
		m.hidden = false;
		const f = card.querySelector("input") || card.querySelector("#m-no") || card.querySelector("button, a");
		if (f) f.focus();
	}
	function responder(ok) {
		if (!pendiente) return;
		const r = pendiente;
		pendiente = null; r(!!ok);
	}
	let modalTimer = 0;
	function cerrarModal(ok) {
		if ($("#dp-catalog")?.dispatchEvent(new Event("doxpos:close", { cancelable: true })) === false) return;
		const m = $("#modal");
		if (m.hidden || m.classList.contains("out")) return;
		modalReq++;
		_monModal = "";
		responder(ok);
		m.classList.add("out");
		modalTimer = setTimeout(() => {
			m.hidden = true;
			m.classList.remove("out");
			if (focoAntes && focoAntes.focus && document.contains(focoAntes)) focoAntes.focus();
		}, 150);
	}
	// Una pregunta de sí o no. Devuelve una promesa con la respuesta; cerrar la ventana
	// (Escape, tocar fuera) cuenta como "no".
	function preguntar(texto, si, no, titulo) {
		return new Promise((resolve) => {
			modal("<h3>" + esc(titulo || __("One moment", "dox-pos")) + '</h3><p class="mp">' + esc(texto) + '</p><div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(si || __("Yes, go on", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(no || __("No", "dox-pos")) + "</button></div>");
			pendiente = resolve;
			$("#m-ok").onclick = () => cerrarModal(true);
			$("#m-no").onclick = () => cerrarModal(false);
		});
	}
	function elegir(titulo, texto, opciones) {
		return new Promise((resolve) => {
			modal("<h3>" + esc(titulo) + '</h3><p class="mp">' + esc(texto) + '</p><div class="mbtn col3">' +
				opciones.map((o, i) => '<button type="button" class="go ' + esc(o[1] || "") + '" data-i="' + i + '">' + esc(o[0]) + "</button>").join("") + "</div>");
			let r = -1;
			pendiente = () => resolve(r);
			$("#modal-card").querySelectorAll("[data-i]").forEach((b) => { b.onclick = () => { r = +b.dataset.i; cerrarModal(true); }; });
		});
	}
	function confirmar(texto, fn, si, titulo) {
		preguntar(texto, si, "", titulo).then((ok) => { if (ok) fn(); });
	}
	function modalWhatsApp(d) {
		const l = d.order.layaway || {};
		const extra = [l.never ? __("It has no deadline.", "dox-pos") : (l.due ? sprintf(__("It expires on %s.", "dox-pos"), l.due) : ""), l.deposited ? sprintf(__("Deposited: %1$s. Left to pay: %2$s.", "dox-pos"), dinero(l.deposited), dinero(l.remaining)) : ""].filter(Boolean).join(" ");
		modal("<h3>" + esc(sprintf(__("Layaway #%s", "dox-pos"), d.order.number)) + '</h3><p class="mp">' + esc(MSG.hold + (extra ? " " + extra : "")) + '</p><div class="burb">' + esc(d.message) + '</div><div class="mbtn"><a class="go" href="' + esc(d.whatsapp) + '" target="_blank" rel="noopener">' + esc(MSG.open) + '</a><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
		$("#m-no").onclick = cerrarModal;
	}
	// ---------- apartados: el plazo y los abonos ----------
	const PAGOS_YA = (cfg.payments || []).filter((p) => p.paid).map((p) => [p.key, p.title]); // Las que entran ya: sirven para un abono.
	const pagoYa = () => (PAGOS_YA.some((x) => x[0] === st.pago) ? st.pago : (PAGOS_YA[0] || [""])[0]);
	const PLAZOS = [[24, __("24 h", "dox-pos")], [48, __("2 days", "dox-pos")], [168, __("7 days", "dox-pos")], [720, __("30 days", "dox-pos")], [0, __("No deadline", "dox-pos")]];
	// El plazo de un apartado en pocas palabras: vencido, sin vencer, en horas si falta poco, si no la fecha.
	function textoPlazo(l) {
		if (!l) return "";
		if (l.expired) return __("Expired", "dox-pos");
		if (l.never) return __("No deadline", "dox-pos");
		if (!l.until) return "";
		return l.hours_left <= 48 ? sprintf(__("expires in %d h", "dox-pos"), l.hours_left) : sprintf(__("expires on %s", "dox-pos"), l.due);
	}
	// El plazo: los atajos y "Otro" en horas o días. Devuelve con qué leerlo: horas, 0 sin vencer, null si falta el número.
	function campoPlazo(box, inicial) {
		const hit = PLAZOS.some((x) => x[0] === inicial);
		const enDias = !hit && inicial > 0 && inicial % 24 === 0;
		let sel = hit ? inicial : "otro";
		box.innerHTML = '<div class="chips" id="pz-chips"></div><div class="g2 mt" id="pz-otro"><div class="field"><label for="pz-n">' + esc(__("How long", "dox-pos")) + '</label><input id="pz-n" inputmode="numeric" value="' + (hit ? "" : (enDias ? inicial / 24 : inicial)) + '"></div><div class="field"><label for="pz-u">' + esc(__("In", "dox-pos")) + '</label><select id="pz-u"><option value="h">' + esc(__("hours", "dox-pos")) + '</option><option value="d"' + (enDias ? " selected" : "") + ">" + esc(__("days", "dox-pos")) + "</option></select></div></div>";
		const pintar = () => {
			chips($("#pz-chips"), PLAZOS.concat([["otro", __("Other", "dox-pos")]]), sel, (x) => { sel = x; pintar(); if (x === "otro") $("#pz-n").focus(); });
			$("#pz-otro").hidden = sel !== "otro";
		};
		pintar();
		return () => {
			if (sel !== "otro") return sel;
			const n = uds($("#pz-n").value);
			return n > 0 ? ($("#pz-u").value === "d" ? n * 24 : n) : null;
		};
	}
	// Un abono: cuánto y con qué entró (solo las formas de pago que entran ya). Devuelve con qué leerlo.
	function campoAbono(box, rotulo) {
		let pago = pagoYa();
		const fmt = formatoDe(monActual());
		const nm = numF(fmt);
		box.innerHTML = '<div class="field"><label for="ab-v">' + esc(rotulo) + '</label><input id="ab-v" inputmode="' + imDe(fmt) + '" placeholder="0" autocomplete="off"></div><p class="lbl mt">' + esc(__("How it came in", "dox-pos")) + '</p><div class="chips" id="ab-pago"></div>';
		const pintar = () => chips($("#ab-pago"), PAGOS_YA, pago, (x) => { pago = x; pintar(); });
		pintar();
		const v = $("#ab-v");
		v.addEventListener("input", () => formatearMiles(v, false, fmt));
		return () => ({ amount: nm(v.value), payment: pago });
	}
	// Apartar: el plazo de este apartado y, si quiere, un abono ya.
	function modalApartar() {
		const tt = totales();
		const falta0 = redondear(tt.base - tt.cred);
		modal("<h3>" + esc(__("Put on layaway", "dox-pos")) + '</h3><p class="mp">' + esc(resumenLineas(st.lineas) || "") + "</p>" +
			'<p class="lbl mt">' + esc(__("Deadline", "dox-pos")) + '</p><div id="ap-plazo"></div>' +
			(PAGOS_YA.length ? '<p class="lbl mt">' + esc(__("Deposit now (optional)", "dox-pos")) + '</p><div id="ap-abono"></div>' : "") +
			'<div class="sum mt" id="ap-sum"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Put on layaway", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>", "wide");
		const plazo = campoPlazo($("#ap-plazo"), +cfg.hold_hours || 0);
		const abono = PAGOS_YA.length ? campoAbono($("#ap-abono"), __("Amount", "dox-pos")) : () => null;
		const fila = (k, v) => "<div><span>" + esc(k) + "</span><span>" + v + "</span></div>";
		const sum = () => {
			const a = abono(), dep = a ? a.amount : 0;
			$("#ap-sum").innerHTML = fila(__("Worth", "dox-pos"), dinero(tt.base)) +
				(tt.cred ? fila(__("Paid with store credit", "dox-pos"), "−" + dinero(tt.cred)) : "") +
				(dep ? fila(__("Deposit now", "dox-pos"), "−" + dinero(dep)) : "") +
				'<div class="tot"><span>' + esc(__("Left to pay", "dox-pos")) + "</span><span>" + dinero(Math.max(0, falta0 - dep)) + "</span></div>" +
				(cfg.tax_extra && st.taxKey !== huellaImpuesto() ? '<p class="sub">' + esc(__("Plus tax: the exact amount is calculated when the layaway is saved.", "dox-pos")) + "</p>" : "");
		};
		// La tarjeta de la ventana es la misma para todas: al cerrarse esta, el oyente se quita solo
		// (seguía vivo: fallaba en cada tecla de las ventanas siguientes, como la de etiquetas, y en un
		// apartado nuevo pintaba encima el resumen del anterior).
		const suya = $("#ap-sum");
		const alEscribir = () => { if (!suya.isConnected) { $("#modal-card").removeEventListener("input", alEscribir); return; } sum(); };
		$("#modal-card").addEventListener("input", alEscribir);
		sum();
		$("#m-ok").onclick = () => {
			const h = plazo();
			if (h === null) { toast(__("Write how long the layaway lasts.", "dox-pos")); $("#pz-n").focus(); return; }
			const a = abono();
			// Con impuesto aparte sin cotizar todavía, el tope lo pone la tienda al guardar.
			if (a && (!cfg.tax_extra || st.taxKey === huellaImpuesto()) && a.amount > falta0 + 0.00001) { toast(sprintf(__("The deposit cannot be more than what is left to pay (%s).", "dox-pos"), dinero(falta0))); return; }
			cerrarModal();
			cerrar(true, { hours: h, deposit: a && a.amount > 0 ? a : null });
		};
		$("#m-no").onclick = cerrarModal;
	}
	// Cobrar el resto: lo que falta y con qué entró.
	function modalCobrarResto(p) { return enMoneda(p && p.currency, () => modalCobrarResto0(p)); }
	function modalCobrarResto0(p) {
		const l = p.layaway || {};
		const falta = l.remaining !== undefined ? l.remaining : p.total;
		if (!(falta > 0)) {
			confirmar(sprintf(__("Layaway #%s is paid in full with its deposits. Mark it as paid?", "dox-pos"), p.number), () => accion(p, "paid"));
			return;
		}
		let pago = pagoYa();
		modal("<h3>" + esc(sprintf(__("Charge the rest of layaway #%s", "dox-pos"), p.number)) + '</h3><p class="mp">' + esc((l.deposited ? sprintf(__("It is worth %1$s and %2$s has been deposited.", "dox-pos"), dinero(l.value), dinero(l.deposited)) + " " : "") + sprintf(__("Left to pay: %s.", "dox-pos"), dinero(falta))) + "</p>" +
			(PAGOS_YA.length ? '<p class="lbl">' + esc(__("How it came in", "dox-pos")) + '</p><div class="chips" id="cr-pago"></div>' : "") +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(sprintf(__("Paid %s", "dox-pos"), dinero(falta))) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>");
		const pintar = () => { if (PAGOS_YA.length) chips($("#cr-pago"), PAGOS_YA, pago, (x) => { pago = x; pintar(); }); };
		pintar();
		$("#m-ok").onclick = () => { cerrarModal(); accion(p, "paid", pago ? { payment: pago } : {}); };
		$("#m-no").onclick = cerrarModal;
	}
	// Otro abono al mismo apartado, cada uno en su día.
	function modalAbono(p) { return enMoneda(p && p.currency, () => modalAbono0(p)); }
	function modalAbono0(p) {
		const l = p.layaway || {};
		if (!PAGOS_YA.length) return;
		modal("<h3>" + esc(sprintf(__("Deposit on layaway #%s", "dox-pos"), p.number)) + '</h3><p class="mp">' + esc(sprintf(__("Left to pay: %s.", "dox-pos"), dinero(l.remaining))) + '</p><div id="ab-box"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Record the deposit", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>");
		const abono = campoAbono($("#ab-box"), __("Amount", "dox-pos"));
		$("#ab-v").focus();
		$("#m-ok").onclick = () => {
			const a = abono();
			if (!(a.amount > 0)) { toast(__("Write how much the deposit is.", "dox-pos")); return; }
			if (a.amount > l.remaining + 0.00001) { toast(sprintf(__("The deposit cannot be more than what is left to pay (%s).", "dox-pos"), dinero(l.remaining))); return; }
			cerrarModal();
			accion(p, "deposit", { amount: a.amount, payment: a.payment, ref: uuid() });
		};
		$("#m-no").onclick = cerrarModal;
	}
	// Cambiar el plazo: alargarlo, acortarlo o dejarlo sin vencer.
	function modalPlazo(p) {
		const l = p.layaway || {};
		modal("<h3>" + esc(sprintf(__("Deadline of layaway #%s", "dox-pos"), p.number)) + '</h3><p class="mp">' + esc(l.never ? __("Now it has no deadline.", "dox-pos") : (l.due ? sprintf(l.expired ? __("It expired on %s.", "dox-pos") : __("Now it expires on %s.", "dox-pos"), l.due) : "")) + " " + esc(__("The new deadline counts from now.", "dox-pos")) + '</p><div id="pz-box"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Change the deadline", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>");
		const plazo = campoPlazo($("#pz-box"), +cfg.hold_hours || 0);
		$("#m-ok").onclick = () => {
			const h = plazo();
			if (h === null) { toast(__("Write how long the layaway lasts.", "dox-pos")); $("#pz-n").focus(); return; }
			cerrarModal();
			accion(p, "deadline", { hours: h });
		};
		$("#m-no").onclick = cerrarModal;
	}
	// Liberar un apartado con abonos: lo abonado queda en su saldo a favor (de fábrica) o se le devuelve el dinero.
	function modalLiberar(p) { return enMoneda(p && p.currency, () => modalLiberar0(p)); }
	function modalLiberar0(p) {
		const l = p.layaway || {};
		let modo = "saldo", pago = pagoYa();
		modal("<h3>" + esc(sprintf(__("Release layaway #%s", "dox-pos"), p.number)) + '</h3><p class="mp">' + esc(sprintf(__("The product goes back to stock. %1$s had deposited %2$s: what happens with that money?", "dox-pos"), p.customer || __("The customer", "dox-pos"), dinero(l.deposited))) + "</p>" +
			'<div class="chips" id="lb-modo"></div><div id="lb-pago-box" class="mt" hidden><p class="lbl">' + esc(__("Given back by", "dox-pos")) + '</p><div class="chips" id="lb-pago"></div><p class="sub mt">' + esc(__("The deposits made on this layaway are given back. Any store credit the customer already had goes back to their store credit.", "dox-pos")) + "</p></div>" +
			'<div class="mbtn"><button type="button" class="go peligro" id="m-ok">' + esc(__("Release", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>");
		const pintar = () => {
			chips($("#lb-modo"), [["saldo", __("Leave it as store credit", "dox-pos")], ["dinero", __("Give the money back", "dox-pos")]], modo, (x) => { modo = x; pintar(); });
			$("#lb-pago-box").hidden = modo !== "dinero";
			if (PAGOS_YA.length) chips($("#lb-pago"), PAGOS_YA, pago, (x) => { pago = x; pintar(); });
		};
		pintar();
		// Devolver el dinero es de quien administra (como las devoluciones del Mostrador); la caja lo deja en su saldo.
		if (!(cfg.credit && cfg.credit.manage)) {
			$("#lb-modo").innerHTML = '<p class="sub">' + esc(__("What was deposited stays as the customer’s store credit. Only administrators and shop managers can give the money back.", "dox-pos")) + "</p>";
		}
		$("#m-ok").onclick = () => { cerrarModal(); accion(p, "release", modo === "dinero" ? { refund: true, refund_payment: pago } : {}); };
		$("#m-no").onclick = cerrarModal;
	}
	function modalEnvio(p) {
		const carriers = (cfg.carriers || []).map((c) => (typeof c === "string" ? c : c.name));
		const lista = carriers.length ? '<datalist id="transportadoras">' + carriers.map((c) => '<option value="' + esc(c) + '"></option>').join("") + "</datalist>" : "";
		const pista = carriers.length ? carriers.slice(0, 2).join(", ") + "…" : __("DHL, UPS\u2026", "dox-pos");
		// Qué le va a llegar a la clienta: el correo con la guía si tiene correo; si no, el WhatsApp listo.
		const aviso = p.email && cfg.ship_email ? '<p class="mp">' + esc(sprintf(__("When you mark it as shipped, %s gets an email with the carrier, the tracking number and the tracking link.", "dox-pos"), p.email)) + "</p>" : (p.phone ? '<p class="mp">' + esc(MSG.noEmail) + "</p>" : "");
		modal("<h3>" + esc(sprintf(__("Ship order #%s", "dox-pos"), p.number)) + '</h3><p class="mp">' + esc(p.customer || "") + (p.city ? " · " + esc(p.city) : "") + "</p>" + aviso + '<div class="field"><label for="m-car">' + esc(__("Carrier", "dox-pos")) + '</label><input id="m-car" list="transportadoras" placeholder="' + esc(pista) + '" autocomplete="off">' + lista + '</div><div class="field mt"><label for="m-gui">' + esc(__("Tracking number", "dox-pos")) + '</label><input id="m-gui" placeholder="' + esc(__("Optional", "dox-pos")) + '"></div><div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Mark as shipped", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		$("#m-ok").onclick = () => {
			const extra = { carrier: $("#m-car").value.trim(), tracking: $("#m-gui").value.trim() };
			cerrarModal();
			accion(p, "shipped", extra);
		};
		$("#m-no").onclick = cerrarModal;
	}
	// Un cambio o una devolución sin dinero: las prendas vuelven (al inventario, si se marca) y lo que
	// valen, menos el cargo por cambio de la tienda, queda como saldo a favor de la clienta.
	function modalDevolverSaldo(d) { return enMoneda(d && d.currency, () => modalDevolverSaldo0(d)); }
	function modalDevolverSaldo0(d) {
		const lineas = (d.items_list || []).filter((it) => it.refundable > 0);
		const sel = {};
		const sinTel = !d.phone;
		const fee0 = cfg.credit && cfg.credit.fee ? cfg.credit.fee : 0;
		modal("<h3>" + esc(sprintf(__("Return from order #%s to store credit", "dox-pos"), d.number)) + '</h3><p class="mp">' + esc(__("No money goes out: what the pieces are worth stays as the customer’s store credit, for a later purchase.", "dox-pos")) + "</p>" +
			'<ul class="res devol">' + lineas.map((l) => '<li class="lin"><span class="n">' + esc(l.name) + "<i>" + esc(sprintf(__("%1$d of %2$d can be returned", "dox-pos"), l.refundable, l.qty)) + " · " + dinero(l.unit_value) + '</i></span><span class="qty"><button type="button" data-id="' + l.line + '" data-d="-1">−</button><span id="ms-n' + l.line + '">0</span><button type="button" data-id="' + l.line + '" data-d="1">+</button></span><span class="v" id="ms-v' + l.line + '">' + dinero(0) + "</span></li>").join("") + "</ul>" +
			'<label class="chk mt"><input type="checkbox" id="ms-stock" checked> ' + esc(__("The pieces go back to stock", "dox-pos")) + "</label>" +
			'<div class="g2 mt"><div class="field"><label for="ms-fee">' + esc(__("Exchange fee (%)", "dox-pos")) + '</label><input id="ms-fee" inputmode="decimal" value="' + esc(String(fee0)) + '"></div>' +
			(sinTel ? '<div class="field"><label for="ms-tel">' + esc(__("Customer phone", "dox-pos")) + '</label><input id="ms-tel" inputmode="tel" autocomplete="off"></div>' : "") + "</div>" +
			'<div class="field mt"><label for="ms-nota">' + esc(__("Why", "dox-pos")) + '</label><input id="ms-nota" placeholder="' + esc(__("Exchange: it did not fit", "dox-pos")) + '"></div>' +
			'<div class="sum mt" id="ms-sum"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok" disabled>' + esc(__("Leave it as store credit", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>", "wide");
		const pct = () => Math.max(0, Math.min(100, parseFloat(String($("#ms-fee").value).replace(",", ".")) || 0));
		const valor = () => redondear(lineas.reduce((a, l) => a + (sel[l.line] || 0) * l.unit_value, 0));
		let guardando = false; // Mientras se guarda, tocar + o − no vuelve a encender el botón (sería otra devolución).
		const repintar = () => {
			lineas.forEach((l) => { $("#ms-n" + l.line).textContent = sel[l.line] || 0; $("#ms-v" + l.line).textContent = dinero((sel[l.line] || 0) * l.unit_value); });
			const v = valor(), f = redondear(v * pct() / 100);
			$("#ms-sum").innerHTML = "<div><span>" + esc(__("What they are worth", "dox-pos")) + "</span><span>" + dinero(v) + "</span></div>" + (f ? "<div><span>" + esc(sprintf(__("Exchange fee (%s%%)", "dox-pos"), pct())) + "</span><span>−" + dinero(f) + "</span></div>" : "") + '<div class="tot"><span>' + esc(__("Store credit", "dox-pos")) + "</span><span>" + dinero(v - f) + "</span></div>";
			$("#m-ok").disabled = guardando || !v;
		};
		$("#modal-card").querySelectorAll(".devol .qty button").forEach((b) => {
			b.onclick = () => {
				const l = lineas.find((x) => String(x.line) === b.dataset.id);
				sel[l.line] = Math.max(0, Math.min(l.refundable, (sel[l.line] || 0) + +b.dataset.d));
				repintar();
			};
		});
		$("#ms-fee").addEventListener("input", repintar);
		$("#m-no").onclick = () => { cerrarModal(); verPedido(d.id); };
		$("#m-ok").onclick = async () => {
			const tel = sinTel ? $("#ms-tel").value.trim() : "";
			if (sinTel && tel.replace(/\D/g, "").length < 7) { toast(__("Write the customer’s phone: the store credit is kept under it.", "dox-pos")); $("#ms-tel").focus(); return; }
			if (guardando) return;
			guardando = true;
			$("#m-ok").disabled = true;
			try {
				const r = await post("orders/" + d.id + "/credit", { lines: lineas.filter((l) => sel[l.line]).map((l) => ({ id: l.line, qty: sel[l.line] })), restock: $("#ms-stock").checked, fee: pct(), note: $("#ms-nota").value.trim(), phone: tel });
				modal("<h3>" + esc(__("Store credit saved", "dox-pos")) + '</h3><p class="mp">' + esc(sprintf(__("%1$s gets %2$s in store credit. Their balance is now %3$s.", "dox-pos"), r.name || __("The customer", "dox-pos"), dinero(r.credit), dinero(r.balance))) + (r.fee ? " " + esc(sprintf(__("The shop keeps %s as the exchange fee.", "dox-pos"), dinero(r.fee))) : "") + '</p><div class="mbtn"><a class="go" href="' + esc(r.message) + '" target="_blank" rel="noopener">' + esc(MSG.tell) + '</a><button type="button" class="go alt" id="m-no">' + esc(__("Done", "dox-pos")) + "</button></div>");
				$("#m-no").onclick = cerrarModal;
				await Promise.all([cargarPedidos(), refrescarStock()]);
				emit("pedido", { id: d.id, act: "credit" });
			} catch (e) {
				guardando = false;
				if ($("#ms-sum")) repintar(); // Si la ventana sigue abierta, el botón vuelve según lo elegido.
				if (e.message !== "sesion") toast(e.message);
			}
		};
		repintar();
	}
	// Pasar a dinero una devolución que había quedado en saldo a favor: baja el saldo de la clienta y la venta,
	// sin volver a tocar el inventario (las prendas ya volvieron al hacerse la devolución).
	function modalSaldoADinero(d, r) { return enMoneda(d && d.currency, () => modalSaldoADinero0(d, r)); }
	function modalSaldoADinero0(d, r) {
		const original = d.payment || __("original method", "dox-pos");
		let metodo = clasePago(d.payment) === "cash" ? "efectivo" : "original";
		const opciones = [
			["efectivo", __("Cash from the drawer", "dox-pos")],
			["original", sprintf(__("Same method (%s)", "dox-pos"), original)],
			["none", __("No money went out (it was never charged)", "dox-pos")],
		];
		modal("<h3>" + esc(sprintf(__("Give back in money · Order #%s", "dox-pos"), d.number)) + '</h3><p class="mp">' +
			esc(sprintf(__("The customer’s store credit goes down by %1$s and this sale goes down by %1$s. Stock is not touched again (it already came back with the return).", "dox-pos"), dinero(r.credit))) + "</p>" +
			'<p class="lbl">' + esc(__("How the money went out", "dox-pos")) + '</p><div class="chips" id="msd-met"></div>' +
			'<p class="mp mt" id="msd-aviso" hidden></p>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(sprintf(__("Give back %s in money", "dox-pos"), dinero(r.credit))) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button></div>");
		const pintarMet = () => {
			chips($("#msd-met"), opciones, metodo, (x) => { metodo = x; pintarMet(); });
			const av = $("#msd-aviso");
			if (av) {
				const mostrar = metodo === "efectivo" || metodo === "original";
				av.hidden = !mostrar;
				av.textContent = mostrar ? __("Hand the money back to the customer yourself; this only records it.", "dox-pos") : "";
			}
		};
		pintarMet();
		let guardando = false;
		$("#m-no").onclick = () => { cerrarModal(); verPedido(d.id); };
		$("#m-ok").onclick = async () => {
			if (guardando) return;
			guardando = true;
			$("#m-ok").disabled = true;
			try {
				await post("orders/" + d.id + "/credit-to-money", { refund: r.id, method: metodo });
				toast(__("Store credit given back in money.", "dox-pos"));
				emit("pedido", { id: d.id, act: "credit_to_money" });
				cargarPedidos();
				const th = $("#t-historial");
				if (th && !th.hidden) cargarHistorial();
				verPedido(d.id);
			} catch (e) {
				guardando = false;
				if ($("#m-ok")) $("#m-ok").disabled = false;
				if (e.message !== "sesion") toast(e.red ? __("No signal", "dox-pos") : e.message);
			}
		};
	}
	// La pérdida de un pedido: se anota desde su detalle con el motivo, y se puede cambiar o quitar.
	function modalPerdida(d) { return enMoneda((d && d.currency) || "", () => modalPerdida0(d)); }
	function modalPerdida0(d) {
		const fmt = formatoDe(monActual());
		const nm = numF(fmt);
		modal("<h3>" + esc(sprintf(__("Loss on order #%s", "dox-pos"), d.number)) + '</h3><p class="mp">' + esc(__("What this order cost you beyond the goods: a shipment that cost more than what was charged, a freight you refunded, a repair. It comes off the profit of this sale.", "dox-pos")) + '</p><div class="field"><label for="m-lamt">' + esc(__("How much", "dox-pos")) + '</label><input id="m-lamt" inputmode="' + imDe(fmt) + '" placeholder="0" value="' + (d.loss ? esc(miles(redondear(d.loss))) : "") + '"></div><div class="field mt"><label for="m-lnote">' + esc(__("Why", "dox-pos")) + '</label><input id="m-lnote" value="' + esc(d.loss_note || "") + '" placeholder="' + esc(__("The shipping cost more than what was charged", "dox-pos")) + '"></div><div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Save", "dox-pos")) + "</button>" + (d.loss ? '<button type="button" class="go alt" id="m-del">' + esc(__("Remove the loss", "dox-pos")) + "</button>" : "") + '<button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		const amt = $("#m-lamt");
		amt.addEventListener("input", () => formatearMiles(amt, false, fmt));
		const guardar = async (amount, note) => {
			cerrarModal();
			await accion(d, "loss", { amount: amount, note: note });
			verPedido(d.id); // De vuelta al detalle, ya con la pérdida.
		};
		$("#m-ok").onclick = () => {
			const n = nm(amt.value);
			if (n <= 0) { toast(__("Write the amount.", "dox-pos")); amt.focus(); return; }
			guardar(n, $("#m-lnote").value.trim());
		};
		if ($("#m-del")) $("#m-del").onclick = () => guardar(0, "");
		$("#m-no").onclick = () => { cerrarModal(); verPedido(d.id); };
		amt.focus();
	}
	function uuid() {
		return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : "r" + Date.now().toString(16) + Math.random().toString(16).slice(2);
	}

	// ---------- nuevo producto: fotos a WebP, tallas y colores, y el código como lo arma la tienda ----------
	// Solo lo ven administradores y gerentes (la pestaña no existe para el rol Caja). El formulario
	// (categorías, tallas, colores) se pide a la tienda la primera vez que se abre la pestaña.
	// A prueba de errores: el aviso se queda en el campo que falla; las categorías van por grupos y
	// cada una enseña solo sus tallas; los colores, los más usados; las unidades empiezan vacías;
	// antes de crear hay un repaso con lo que se va a crear; y lo escrito se guarda en el teléfono
	// por si la página se recarga o se cae la sesión.
	const pr = {
		cargado: false, abriendo: null, form: null,
		grupos: {}, totales: {}, real: new Set(), realQty: {}, legacy: false, legacyTotal: 0, // Qué tallas comparten unidades (clave color|talla => grupo 1, 2...) y las unidades de cada bolsa.
		fotos: [],          // [{uid, file, estado: cola|subiendo|ok|error, id, url, color, kb, error}]
		cats: [],           // ids de categoría elegidos
		colores: [],        // [{key, id, name, hex}]; id 0 = color nuevo (key "n:nombre")
		tallas: [],         // ids de talla elegidos
		qty: {},            // "colorKey|tallaId" -> unidades (sin valor = 0)
		manual: false,      // el código lo escribió la persona: no se vuelve a sugerir
		tallasTocadas: false, // las tallas las eligió la persona: la categoría ya no las cambia
		skuOk: undefined,   // lo que dijo la tienda del código escrito
		subiendo: false, creando: false,
		modo: "editar",     // editar (la lista, o la ficha de uno) | nuevo
		desde: null,        // la pestaña desde la que se abrió la ficha ("Editar este producto"): la flecha vuelve ahí
		huella: "",         // cómo estaba la ficha al abrirla, para saber si hay cambios sin guardar
		edit: null,         // el producto cargado para editar (lo que dio products/{id})
		ppage: 1,           // página de la lista de productos en "Editar uno"
		grupo: null,        // el grupo de categorías desplegado
		masColores: false,  // enseñar todos los colores, no solo los más usados
		masTallas: false,   // enseñar todas las tallas, no solo las de la categoría
		masCats: false,     // enseñar también las categorías que todavía no tienen productos
		catsNuevas: [],     // las categorías creadas en esta sesión: salen siempre, aunque estén vacías
		dup: null,          // un producto que ya se llama así: {id, sku, name}
		restaurando: false, // mientras se vuelve a cargar el borrador no se guarda otra vez
		paquete0: null,     // el peso y las medidas con que llegó el producto que se edita: si no cambian, no se mandan
		tallaOcupada: false, // mientras se cambia o se quita una talla del producto abierto
		papelera: false,    // la lista de lo que se mandó a la papelera (0.64.0) está a la vista, en lugar de la de productos
		adopt: { size: 0, color: "" }, // al editar, el primer valor de la opción que el producto no tenía: sus unidades de hoy pasan ahí
	};
	const hayProducto = () => !!$("#t-producto");
	let uidN = 0;

	// Se guarda la promesa: si la pestaña y un enlace a una ficha piden el formulario a la vez
	// (pasa al llegar desde el correo), se pide una sola vez y los dos esperan lo mismo.
	async function abrirProducto() {
		if (pr.cargado) return;
		if (!pr.abriendo) {
			pr.abriendo = (async () => {
				try {
					pr.form = await api("products/form");
					pr.cargado = true;
					pintarProducto();
					ofrecerBorrador();
				} catch (e) {
					if (e.message !== "sesion") toast(sprintf(__("The form could not be loaded: %s", "dox-pos"), e.message));
				} finally {
					pr.abriendo = null;
				}
			})();
		}
		return pr.abriendo;
	}
	function pintarProducto() {
		pintarFotos();
		pintarCategorias();
		pintarConvertir();
		pintarColores();
		pintarTallas();
		pintarCantidades();
		pintarPaquetes();
		pintarResumenProducto();
	}

	// Fotos: se suben de una en una nada más elegirlas (la tienda las convierte a WebP) mientras se
	// sigue rellenando el resto. La primera es la principal; tocar otra la pone de primera.
	function pintarFotos() {
		const box = $("#p-fotos");
		box.innerHTML = "";
		pr.fotos.forEach((f, i) => {
			const d = document.createElement("div");
			d.className = "foto" + (f.estado === "subiendo" ? " subiendo" : "");
			const ph = () => {
				const s = document.createElement("span");
				s.className = "ph";
				s.textContent = f.ext || __("PHOTO", "dox-pos");
				d.prepend(s);
			};
			if (f.url) {
				const im = document.createElement("img");
				im.alt = "";
				im.src = f.url;
				im.onerror = () => { im.remove(); ph(); }; // HEIC en Chrome no se ve hasta que vuelve convertida
				d.appendChild(im);
			} else ph();
			if (i === 0) {
				const b = document.createElement("span");
				b.className = "badge";
				b.textContent = __("Main", "dox-pos");
				d.appendChild(b);
			}
			const x = document.createElement("button");
			x.type = "button";
			x.className = "x";
			x.setAttribute("aria-label", __("Remove the photo", "dox-pos"));
			x.textContent = "×";
			x.onclick = (e) => { e.stopPropagation(); quitarFoto(f); };
			d.appendChild(x);
			if (f.estado !== "ok") {
				const s = document.createElement("span");
				s.className = "st" + (f.estado === "error" ? " err" : "");
				s.textContent = f.estado === "error" ? (f.error || __("Could not upload", "dox-pos")) + " · " + __("tap to try again", "dox-pos") : (f.estado === "subiendo" ? __("Converting\u2026", "dox-pos") : __("Queued", "dox-pos"));
				d.appendChild(s);
			} else if (pr.colores.length) {
				const sel = document.createElement("select");
				sel.setAttribute("aria-label", __("Which color the photo is for", "dox-pos"));
				sel.innerHTML = '<option value="">' + esc(__("All colors", "dox-pos")) + "</option>" + pr.colores.map((c) => '<option value="' + esc(c.key) + '"' + (f.color === c.key ? " selected" : "") + ">" + esc(c.name) + "</option>").join("");
				sel.onclick = (e) => e.stopPropagation();
				sel.onchange = () => { f.color = sel.value; programarBorrador(); };
				d.appendChild(sel);
			} else if (f.kb) {
				const s = document.createElement("span");
				s.className = "st ok";
				s.textContent = "WebP · " + f.kb + " KB";
				d.appendChild(s);
			}
			d.onclick = () => {
				if (f.estado === "error") { f.estado = "cola"; pintarFotos(); procesarFotos(); return; }
				if (i > 0) { pr.fotos.splice(i, 1); pr.fotos.unshift(f); pintarFotos(); programarBorrador(); }
			};
			box.appendChild(d);
		});
		const add = document.createElement("button");
		add.type = "button";
		add.className = "foto foto-add";
		add.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/></svg><span>' + (pr.fotos.length ? esc(__("Another photo", "dox-pos")) : esc(__("Add photos", "dox-pos"))) + "</span>";
		add.onclick = () => $("#p-file").click();
		box.appendChild(add);
		const n = pr.fotos.length;
		$("#p-nfotos").textContent = n ? sprintf(_n("%d photo", "%d photos", n, "dox-pos"), n) : "";
	}
	function agregarArchivos(files) {
		Array.from(files || []).forEach((file) => {
			if (file.size > 200 * 1024 * 1024) { toast(sprintf(__("%s is larger than the server allows.", "dox-pos"), file.name)); return; } // El del servidor se mira al subir, ya reducida.
			const ext = (file.name.split(".").pop() || "").toUpperCase();
			const f = { uid: ++uidN, file: file, ext: ext.length <= 4 ? ext : __("PHOTO", "dox-pos"), estado: "cola", url: "", local: "", id: 0, color: "", kb: 0, error: "" };
			try { f.url = URL.createObjectURL(file); f.local = f.url; } catch (e) { /* sin vista previa */ }
			pr.fotos.push(f);
		});
		pintarFotos();
		pintarResumenProducto();
		procesarFotos();
	}
	// Reduce la foto en el propio teléfono antes de mandarla. Un teléfono nuevo saca fotos de 24 o
	// 48 megapíxeles: son varios megas por foto y el servidor tarda segundos en descifrarlas. A la
	// medida con la que la tienda las va a guardar pesan unos cientos de kilobytes, así que suben
	// al instante aunque haya poca señal. Si el navegador no sabe leer el formato (un HEIC en
	// Android, por ejemplo) devuelve null y se manda la original: el servidor la reduce igual.
	async function reducirFoto(file, maxPx) {
		if (!maxPx || !file || !window.createImageBitmap || !HTMLCanvasElement.prototype.toBlob) return null;
		if (file.size <= 500 * 1024) return null; // Ya es pequeña: no hay nada que ganar.
		let bmp = null;
		try {
			bmp = await createImageBitmap(file, { imageOrientation: "from-image" }); // ya derecha, sin depender del EXIF
		} catch (e) {
			return null; // El navegador no lee ese formato.
		}
		try {
			const lado = Math.max(bmp.width, bmp.height);
			if (!lado || lado <= maxPx) return null;
			let cv = document.createElement("canvas");
			let w = bmp.width, h = bmp.height, src = bmp;
			// En dos pasos cuando la reducción es grande: de una sola pasada el navegador deja
			// dientes de sierra en los bordes finos.
			if (lado > maxPx * 3) {
				const e1 = (maxPx * 2) / lado;
				cv.width = w = Math.max(1, Math.round(bmp.width * e1));
				cv.height = h = Math.max(1, Math.round(bmp.height * e1));
				const c1 = cv.getContext("2d");
				if (!c1) return null;
				c1.imageSmoothingEnabled = true;
				c1.imageSmoothingQuality = "high";
				c1.drawImage(bmp, 0, 0, w, h);
				src = cv;
				cv = document.createElement("canvas");
			}
			const e2 = maxPx / Math.max(w, h);
			cv.width = Math.max(1, Math.round(w * e2));
			cv.height = Math.max(1, Math.round(h * e2));
			const ctx = cv.getContext("2d");
			if (!ctx) return null;
			ctx.imageSmoothingEnabled = true;
			ctx.imageSmoothingQuality = "high";
			ctx.drawImage(src, 0, 0, cv.width, cv.height);
			const aBlob = (tipo) => new Promise((res) => { try { cv.toBlob(res, tipo, 0.95); } catch (e) { res(null); } });
			let blob = await aBlob("image/webp");
			if (!blob || blob.type !== "image/webp") blob = await aBlob("image/jpeg"); // Safari viejo no escribe WebP.
			if (!blob || !blob.size || blob.size >= file.size) return null; // No mejoró: se manda la original.
			return new File([blob], (file.name || "foto").replace(/\.[^.]+$/, "") + (blob.type === "image/webp" ? ".webp" : ".jpg"), { type: blob.type });
		} catch (e) {
			return null;
		} finally {
			if (bmp && bmp.close) bmp.close();
		}
	}
	async function procesarFotos() {
		if (pr.subiendo) return;
		const f = pr.fotos.find((x) => x.estado === "cola");
		if (!f) { pintarResumenProducto(); return; }
		pr.subiendo = true;
		f.estado = "subiendo";
		pintarFotos();
		pintarResumenProducto();
		try {
			if (!f.lista) { f.lista = (await reducirFoto(f.file, cfg.max_px)) || f.file; }
			if (cfg.max_upload && f.lista.size > cfg.max_upload) { throw new Error(sprintf(__("%s is larger than the server allows.", "dox-pos"), f.file.name || "")); }
			const fd = new FormData();
			fd.append("file", f.lista, f.lista.name || "foto");
			fd.append("name", $("#p-nom").value.trim());
			const d = await api("products/image", { method: "POST", body: fd });
			if (pr.fotos.includes(f)) { // si la quitaron mientras subía, se borra del servidor
				f.id = d.id; f.kb = d.kb; f.estado = "ok";
				if (f.local) { try { URL.revokeObjectURL(f.local); } catch (e) { /* nada */ } f.local = ""; }
				f.url = d.url;
			} else {
				api("products/image/" + d.id, { method: "DELETE" }).catch(() => {});
			}
		} catch (e) {
			f.estado = "error";
			f.error = e.red ? __("No signal", "dox-pos") : (e.message === "sesion" ? __("Session expired", "dox-pos") : e.message);
		}
		pr.subiendo = false;
		pintarFotos();
		procesarFotos();
	}
	function quitarFoto(f) {
		pr.fotos = pr.fotos.filter((x) => x !== f);
		if (f.local) { try { URL.revokeObjectURL(f.local); } catch (e) { /* nada */ } }
		if (f.id && !f.existing) api("products/image/" + f.id, { method: "DELETE" }).catch(() => {}); // Una foto que ya era del producto se suelta al guardar.
		pintarFotos();
		pintarResumenProducto();
	}

	// Categorías: por grupos (la de arriba y las suyas), para no enseñar treinta y seis botones de golpe.
	// Se toca el grupo y salen las suyas; lo elegido queda en una línea aparte con su ×. La primera que se
	// elige sugiere las tallas que usan sus productos y el siguiente código libre de su prefijo.
	// Las categorías que se enseñan: las que ya tienen productos, las elegidas y las recién creadas. Las vacías
	// quedan detrás de "Más categorías…", para no llenar la pantalla de una tienda con muchas sin usar; si
	// ninguna tiene productos (una tienda que empieza), salen todas.
	function categoriasVisibles() {
		const cats = (pr.form && pr.form.categories) || [];
		if (pr.masCats || !cats.some((c) => c.count > 0)) return cats;
		return cats.filter((c) => c.count > 0 || pr.cats.includes(c.id) || pr.catsNuevas.includes(c.id));
	}
	function gruposDeCategorias() {
		const grupos = [];
		categoriasVisibles().forEach((c) => {
			let g = grupos.find((x) => x.id === c.group_id);
			if (!g) { g = { id: c.group_id, name: c.group, cats: [] }; grupos.push(g); }
			g.cats.push(c);
		});
		return grupos;
	}
	function pintarCategorias() {
		const box = $("#p-cats");
		box.innerHTML = "";
		const cats = (pr.form && pr.form.categories) || [];
		if (!cats.length) { // Una tienda sin categorías: se crea la primera aquí mismo.
			box.innerHTML = '<span class="hint">' + esc(__("The store has no categories yet. Create the first one here.", "dox-pos")) + "</span>";
			abrirNuevaCategoria(false);
			return;
		}
		const grupos = gruposDeCategorias();
		if (pr.grupo === null && pr.cats.length) { // Con una elegida y ningún grupo abierto, se abre el suyo.
			const c = cats.find((x) => x.id === pr.cats[0]);
			if (c) pr.grupo = c.group_id;
		}
		const heads = document.createElement("div");
		heads.className = "catheads";
		grupos.forEach((g) => {
			const dentro = g.cats.filter((c) => pr.cats.includes(c.id)).length;
			const ch = chip(g.name, false, () => { pr.grupo = pr.grupo === g.id ? null : g.id; pintarCategorias(); });
			ch.classList.add("grp");
			ch.setAttribute("aria-expanded", pr.grupo === g.id);
			if (dentro) ch.classList.add("has");
			if (pr.grupo === g.id) ch.classList.add("open");
			heads.appendChild(ch);
		});
		const ocultas = cats.length - categoriasVisibles().length;
		if (ocultas > 0) {
			const mas = chip(sprintf(__("More categories (%d)\u2026", "dox-pos"), ocultas), false, () => { pr.masCats = true; pintarCategorias(); });
			mas.classList.add("plus");
			heads.appendChild(mas);
		}
		const nueva = chip(__("New category\u2026", "dox-pos"), false, () => { if ($("#p-nuevacat").hidden) abrirNuevaCategoria(true); else $("#p-nuevacat").hidden = true; });
		nueva.classList.add("plus");
		heads.appendChild(nueva);
		box.appendChild(heads);
		const g = grupos.find((x) => x.id === pr.grupo);
		if (g) {
			const row = document.createElement("div");
			row.className = "catg open";
			g.cats.forEach((c) => {
				const dentro = c.path && c.path !== c.group ? c.path.replace(c.group + " › ", "") + " › " : "";
				const label = c.id === c.group_id ? (g.cats.length > 1 ? sprintf(__("%s in general", "dox-pos"), c.name) : c.name) : dentro + c.name;
				const ch = chip(label, pr.cats.includes(c.id), () => toggleCat(c));
				ch.title = sprintf(_n("%d product", "%d products", c.count, "dox-pos"), c.count);
				row.appendChild(ch);
			});
			box.appendChild(row);
		}
		const sel = document.createElement("div");
		sel.className = "catsel";
		if (pr.cats.length) {
			const s = document.createElement("span");
			s.textContent = _n("Chosen:", "Chosen:", pr.cats.length, "dox-pos");
			sel.appendChild(s);
			pr.cats.forEach((id) => {
				const c = cats.find((x) => x.id === id);
				if (!c) return;
				const b = document.createElement("button");
				b.type = "button";
				b.className = "chip on";
				b.setAttribute("aria-pressed", "true");
				b.innerHTML = esc(c.name) + " <b>×</b>";
				b.setAttribute("aria-label", sprintf(__("Remove %s", "dox-pos"), c.name));
				b.onclick = () => toggleCat(c);
				sel.appendChild(b);
			});
		} else {
			sel.innerHTML = '<span class="hint">' + esc(__("Tap a group and choose the category. You can pick more than one.", "dox-pos")) + "</span>";
		}
		box.appendChild(sel);
	}
	// La fila de la categoría nueva: el nombre y dentro de cuál va (por defecto, de ninguna: es la que menos sorpresas da en la tienda).
	function abrirNuevaCategoria(foco) {
		const cats = (pr.form && pr.form.categories) || [];
		const sel = $("#p-cat-padre");
		sel.innerHTML = '<option value="0">' + esc(__("Not inside another one", "dox-pos")) + "</option>" +
			cats.map((c) => '<option value="' + c.id + '">' + esc(sprintf(__("Inside %s", "dox-pos"), (c.path ? c.path + " \u203a " : "") + c.name)) + "</option>").join("");
		sel.hidden = !cats.length;
		$("#p-nuevacat").hidden = false;
		if (foco) $("#p-cat-nom").focus();
	}
	async function añadirCategoriaNueva() {
		const name = $("#p-cat-nom").value.trim();
		if (!name) { $("#p-cat-nom").focus(); return; }
		const parent = parseInt($("#p-cat-padre").value, 10) || 0;
		if (sinRed()) { toast(__("Creating a category needs a connection.", "dox-pos")); return; }
		const btn = $("#p-cat-add");
		if (btn.getAttribute("aria-busy") === "true") return;
		const soltar = ocupar(btn, __("Creating\u2026", "dox-pos"));
		try {
			const d = await post("products/categories", { name: name, parent: parent });
			const c = d.category;
			if (!pr.form) pr.form = {};
			if (!pr.form.categories) pr.form.categories = [];
			const i = pr.form.categories.findIndex((x) => x.id === c.id);
			if (i >= 0) pr.form.categories[i] = c; else pr.form.categories.push(c);
			if (!pr.catsNuevas.includes(c.id)) pr.catsNuevas.push(c.id);
			$("#p-cat-nom").value = "";
			$("#p-nuevacat").hidden = true;
			pr.grupo = c.group_id;
			if (pr.cats.includes(c.id)) pintarCategorias(); else toggleCat(c); // Queda elegida: para eso se creó.
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
		}
		soltar();
	}
	function toggleCat(c) {
		const i = pr.cats.indexOf(c.id);
		if (i >= 0) pr.cats.splice(i, 1); else pr.cats.push(c.id);
		if (i < 0 && pr.cats.length === 1) {
			if (!pr.tallasTocadas && c.sizes && c.sizes.length) pr.tallas = c.sizes.slice();
			if (!pr.manual && c.prefix) sugerirCodigo(c.prefix);
		}
		if (!pr.cats.length && !pr.tallasTocadas) pr.tallas = []; // Sin categoría, las tallas sugeridas se van con ella.
		ajustarAEjes(); // Pasar de Ropa a Termos cambia de opciones: lo marcado de la otra se va.
		pintarCategorias();
		pintarColores();
		pintarFotos();
		pintarTallas();
		pintarCantidades();
		pintarResumenProducto();
	}

	// El código: la tienda propone el siguiente libre del prefijo de la categoría (VE82 -> VE83) y,
	// si se escribe otro, comprueba que esté libre mientras se escribe.
	let skuTimer = null, skuReq = 0;
	async function sugerirCodigo(prefix) {
		const n = ++skuReq;
		try {
			const d = await api("products/sku?prefix=" + encodeURIComponent(prefix));
			if (n !== skuReq || pr.manual) return;
			if (d.sku) { $("#p-sku").value = d.sku; pr.skuOk = true; estadoSku(sprintf(__("Free: the next one after %s.", "dox-pos"), prefix), "ok"); }
		} catch (e) { /* se escribe a mano */ }
		pintarResumenProducto();
	}
	function comprobarCodigo() {
		clearTimeout(skuTimer);
		const el = $("#p-sku");
		const v = el.value.trim().toUpperCase();
		if (el.value !== v) el.value = v;
		pr.manual = v !== "";
		pr.skuOk = undefined;
		if (!v) { estadoSku("", ""); pintarResumenProducto(); return; }
		estadoSku(__("Checking\u2026", "dox-pos"), "");
		skuTimer = setTimeout(async () => {
			const n = ++skuReq;
			try {
				const d = await api("products/sku?sku=" + encodeURIComponent(v));
				if (n !== skuReq) return;
				pr.skuOk = d.ok;
				estadoSku(d.ok ? __("Free.", "dox-pos") : d.message, d.ok ? "ok" : "bad");
			} catch (e) { estadoSku("", ""); }
			pintarResumenProducto();
		}, 350);
	}
	function estadoSku(t, cls) {
		const s = $("#p-sku-st");
		s.textContent = t;
		s.className = "pstatus " + cls;
	}

	// El nombre: si ya hay un producto que se llama igual, se avisa debajo (con el enlace para editarlo).
	let nomTimer = null, nomReq = 0;
	const plegar = (s) => String(s || "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\s+/g, " ").trim();
	function programarNombre() {
		clearTimeout(nomTimer);
		nomTimer = setTimeout(comprobarNombre, 500);
	}
	// ---------- etiquetas para pegar en los productos (Productos > Etiquetas) ----------
	// Una por producto: nombre, referencia, precio, las tallas que hay al imprimir y el código de barras de
	// la referencia (se escanea en el Mostrador y salen sus tallas). En las hojas de rótulos que se venden en
	// papelerías: las de carta (Estados Unidos y casi toda Latinoamérica; en Colombia la de 30 es la que más
	// hay) y las de A4. Medidas en mm de las plantillas de Avery; cualquier marca compatible las usa iguales.
	// O en una hoja adhesiva entera, con líneas para recortar.
	const HOJAS = {
		l30: { page: "letter", cols: 3, rows: 10, w: 66.675, h: 25.4, top: 12.7, side: 4.7625, gap: 3.175, txt: () => __("30 per sheet, 2⅝ × 1 in (Avery 5160)", "dox-pos") },
		l20: { page: "letter", cols: 2, rows: 10, w: 101.6, h: 25.4, top: 12.7, side: 3.96875, gap: 4.7625, txt: () => __("20 per sheet, 4 × 1 in (Avery 5161)", "dox-pos") },
		l14: { page: "letter", cols: 2, rows: 7, w: 101.6, h: 33.867, top: 21.167, side: 3.96875, gap: 4.7625, txt: () => __("14 per sheet, 4 × 1⅓ in (Avery 5162)", "dox-pos") },
		l10: { page: "letter", cols: 2, rows: 5, w: 101.6, h: 50.8, top: 12.7, side: 3.96875, gap: 4.7625, txt: () => __("10 per sheet, 4 × 2 in (Avery 5163)", "dox-pos") },
		a24: { page: "A4", cols: 3, rows: 8, w: 63.5, h: 33.9, top: 12.9, side: 7.21, gap: 2.54, txt: () => __("24 per sheet, 63.5 × 33.9 mm (Avery L7159)", "dox-pos") },
		a21: { page: "A4", cols: 3, rows: 7, w: 63.5, h: 38.1, top: 15.15, side: 7.21, gap: 2.54, txt: () => __("21 per sheet, 63.5 × 38.1 mm (Avery L7160)", "dox-pos") },
		a14: { page: "A4", cols: 2, rows: 7, w: 99.1, h: 38.1, top: 15.15, side: 4.65, gap: 2.5, txt: () => __("14 per sheet, 99.1 × 38.1 mm (Avery L7163)", "dox-pos") },
	};
	const MEM_HOJA = "dox_pos_label_sheet"; // La hoja que usa este equipo: la próxima vez sale la misma.
	const MEM_ET_MODO = "dox_pos_label_mode"; // Por variación (talla/color) o por producto.
	const hojaInicial = () => {
		let h = "";
		try { h = localStorage.getItem(MEM_HOJA) || ""; } catch (e) { /* sin memoria */ }
		return HOJAS[h] ? h : cfg.paper === "a4" ? "a21" : "l30";
	};
	const modoEtInicial = () => {
		let m = "";
		try { m = localStorage.getItem(MEM_ET_MODO) || ""; } catch (e) { /* sin memoria */ }
		return m === "prod" ? "prod" : "var";
	};
	const hayDe = (v) => (v.stock === null || v.stock === undefined ? v.status !== "outofstock" : v.stock > 0);
	// Las tallas que hay, agrupadas por color si tiene colores: "Negro: 36, 37 · Café: 38".
	function tallasEtiqueta(p) {
		if (p.type !== "variable") return null;
		// Sin nada en existencia salen todas: la etiqueta se queda pegada y "Agotado" dejaría de ser verdad al llegar más.
		const todas = p.variations || [];
		const vs = todas.some(hayDe) ? todas.filter(hayDe) : todas;
		if (!vs.length) return null;
		const nombre = (v) => v.talla || v.fila || v.label; // La talla, o la primera opción (la capacidad de un termo).
		if (!vs.some((v) => v.color)) return [...new Set(vs.map(nombre))].join(" · ");
		const grupos = {};
		vs.forEach((v) => { (grupos[v.color || ""] = grupos[v.color || ""] || []).push(v.talla || v.fila || ""); });
		return Object.keys(grupos).map((c) => { const t = [...new Set(grupos[c].filter(Boolean))].join(", "); return c ? c + (t ? ": " + t : "") : t; }).join(" · ");
	}
	function precioEtiqueta(p) {
		const vs = (p.variations || []).some(hayDe) ? p.variations.filter(hayDe) : p.variations || []; // "Desde" lo que se puede comprar.
		const ps = vs.map((v) => v.price).filter((x) => x > 0);
		if (!ps.length) return p.price ? dinero(p.price) : "";
		const min = Math.min(...ps), max = Math.max(...ps);
		return min === max ? dinero(min) : sprintf(__("from %s", "dox-pos"), dinero(min));
	}
	// La referencia que va en el código de barras: la de la variación (en modo por variación) o la del producto.
	const skuEtiqueta = (p) => String(p.sku || (p.type !== "variable" && p.variations && p.variations[0] ? p.variations[0].sku : "") || "");
	const skuItemEtiqueta = (x) => (x.kind === "var" ? String(x.sku || x.parent_sku || "") : skuEtiqueta(x.p));
	// Tres tamaños de letra según el alto de la etiqueta: en las de 1 pulgada la referencia y las tallas van en una línea.
	const tallaDe = (H) => (H.h < 30 ? "s" : H.h >= 45 ? "l" : "m");
	const PAD = { s: [1.3, 2.2], m: [2.4, 3.2], l: [3.5, 4.5] }; // mm: arriba y abajo, a los lados.
	function etiquetaHtml(item, T, H) {
		const t0 = tallaDe(H);
		const esVar = item && item.kind === "var";
		const p = esVar ? item : (item && item.p ? item.p : item);
		const sku = esVar ? String(item.sku || item.parent_sku || "") : skuEtiqueta(p);
		let bc = "";
		if (sku && /^[\x20-\x7E]+$/.test(sku)) { // El código de barras (Code 128) solo lleva letras, números y signos básicos.
			const svg = T.codigo(sku), m = svg.match(/viewBox="0 0 (\d+)/);
			const ancho = Math.min(H.w - 2 * PAD[t0][1], (m ? +m[1] : 120) * 0.33); // 0,33 mm por barra fina: la cámara del celular lo lee bien.
			bc = '<div class="bc" style="width:' + ancho.toFixed(1) + 'mm">' + svg + "</div>";
		}
		const ref = sku ? sprintf(__("Ref. %s", "dox-pos"), sku) : "";
		if (esVar) {
			const precio = item.price > 0 ? dinero(item.price) : "";
			const vtxt = item.variant || "";
			let medio = "";
			if (t0 === "s") {
				const partes = [];
				if (vtxt) partes.push("<b>" + esc(vtxt) + "</b>");
				if (ref) partes.push(esc(ref));
				if (partes.length) medio = '<div class="ref">' + partes.join(" · ") + "</div>";
			} else {
				if (vtxt) medio += '<div class="var">' + esc(vtxt) + "</div>";
				if (ref) medio += '<div class="ref">' + esc(ref) + "</div>";
			}
			return '<div class="et"><div class="a"><span class="nom">' + esc(item.name) + '</span><span class="pre">' + esc(precio) + "</span></div>" + medio + bc + "</div>";
		}
		const t = tallasEtiqueta(p);
		const vs = p.variations || [];
		const soloColor = p.type === "variable" && !vs.some((v) => v.talla || v.fila); // Varía solo por color: no son tallas.
		const otra = p.type === "variable" && !vs.some((v) => v.talla) && vs.some((v) => v.fila); // Varía por otra cosa (capacidad): sin título.
		const tal = !t ? "" : otra ? t : sprintf(soloColor ? __("Colors: %s", "dox-pos") : __("Sizes: %s", "dox-pos"), t);
		const medio = t0 === "s" ? (ref || tal ? '<div class="ref">' + esc([ref, tal].filter(Boolean).join(" · ")) + "</div>" : "")
			: (ref ? '<div class="ref">' + esc(ref) + "</div>" : "") + (tal ? '<div class="tal">' + esc(tal) + "</div>" : "");
		return '<div class="et"><div class="a"><span class="nom">' + esc(p.name) + '</span><span class="pre">' + esc(precioEtiqueta(p)) + "</span></div>" + medio + bc + "</div>";
	}
	function hojasEtiquetas(lista, formato, desde, corte) {
		const T = window.DoxPOSTicket({ dinero: dinero });
		const H = HOJAS[formato] || HOJAS.l30, n = H.cols * H.rows, t0 = tallaDe(H);
		const celdas = [];
		for (let i = 1; i < desde; i++) celdas.push('<div class="c"></div>'); // Las que ya se usaron de una hoja empezada.
		lista.forEach((x) => { const h = etiquetaHtml(x.kind ? x : x.p, T, H); for (let i = 0; i < x.n; i++) celdas.push('<div class="c">' + h + "</div>"); });
		let paginas = "";
		for (let i = 0; i < celdas.length; i += n) paginas += '<div class="hoja">' + celdas.slice(i, i + n).join("") + "</div>";
		const F = { s: [7.5, 8.5, 6, 7.5, 6.5], m: [10, 12, 7.5, 8, 8.5], l: [12, 15, 9, 10, 10.5] }[t0]; // pt: nombre, precio, referencia, tallas, variación.
		const mm = (x) => x + "mm";
		const css = "@page{size:" + H.page + ";margin:0}html,body{margin:0;padding:0}*{box-sizing:border-box}" +
			".hoja{display:grid;grid-template-columns:repeat(" + H.cols + "," + mm(H.w) + ");grid-auto-rows:" + mm(H.h) + ";column-gap:" + mm(H.gap) + ";padding:" + mm(H.top) + " " + mm(H.side) + " 0;break-after:page;page-break-after:always}" +
			".hoja:last-child{break-after:auto;page-break-after:auto}" +
			".c{overflow:hidden" + (corte ? ";outline:.2mm dashed #999;outline-offset:-.1mm" : "") + "}.c:empty{outline:0}" +
			".et{height:100%;padding:" + mm(PAD[t0][0]) + " " + mm(PAD[t0][1]) + ";display:flex;flex-direction:column;font-family:Arial,Helvetica,sans-serif;color:#000;-webkit-print-color-adjust:exact;print-color-adjust:exact}" +
			".a{display:flex;justify-content:space-between;align-items:baseline;gap:2mm}.nom{font-weight:700;font-size:" + F[0] + "pt;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}" +
			".pre{font-weight:700;font-size:" + F[1] + "pt;white-space:nowrap}.ref{font-size:" + F[2] + "pt;margin-top:.3mm;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}" +
			".var{font-weight:700;font-size:" + F[4] + "pt;margin-top:.4mm;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}" +
			".tal{font-size:" + F[3] + "pt;line-height:1.25;max-height:" + (t0 === "l" ? "3.75em" : "2.5em") + ";overflow:hidden;margin-top:.6mm}" +
			".bc{margin-top:auto;height:" + (t0 === "s" ? "7.5mm" : t0 === "l" ? "12mm" : "8mm") + ";max-width:100%}.bc svg{display:block;width:100%;height:100%}";
		return '<!doctype html><html><head><meta charset="utf-8"><title>' + esc(__("Labels", "dox-pos")) + "</title><style>" + css + "</style></head><body>" + paginas + "</body></html>";
	}
	// Imprime en un marco escondido: el navegador abre su ventana de imprimir.
	function imprimirDocumento(html) {
		// El marco de la impresión anterior se quita al empezar otra, no con un reloj: en Firefox print() no
		// espera y, con la vista previa abierta más de un minuto, quitarlo dejaba la hoja en blanco.
		document.querySelectorAll("iframe.dp-imprimir").forEach((x) => x.remove());
		const f = document.createElement("iframe");
		f.className = "dp-imprimir";
		f.setAttribute("aria-hidden", "true");
		f.style.cssText = "position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0;pointer-events:none";
		document.body.appendChild(f);
		f.contentDocument.open();
		f.contentDocument.write(html);
		f.contentDocument.close();
		setTimeout(() => {
			if (!f.isConnected) return;
			if (!f.contentWindow) { f.remove(); return; }
			f.contentWindow.addEventListener("afterprint", () => setTimeout(() => f.remove(), 1000)); // Antes de print(): en Chrome print() espera y el aviso llega dentro.
			try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { toast(__("The browser did not let the labels print.", "dox-pos")); }
			window.focus();
		}, 120);
	}
	// Las unidades que hay de un producto. Las tallas que comparten unidades (todas, o las de un color) traen
	// cada una el total del grupo: se cuenta una vez por grupo.
	function unidadesDe(p) {
		const vistos = {};
		return (p.variations || []).reduce((a, v) => {
			if (!(v.stock > 0)) return a;
			const b = bolsa(v); // Cubre tanto bolsas por color como el total compartido del producto ("*").
			if (b) { if (vistos[b]) return a; vistos[b] = 1; }
			return a + v.stock;
		}, 0);
	}
	const MAX_ET = 500; // De un producto, y en total como mucho el doble: más es un error de dedo, y el navegador se atasca al imprimirlo.
	async function imprimirEtiquetasEntrada(entryId, btn) {
		if (typeof window.DoxPOSTicket !== "function") { toast(__("The labels could not be loaded. Reload the page.", "dox-pos")); return; }
		if (sinRed()) { toast(__("Loading the entry labels needs a connection.", "dox-pos")); return; }
		const soltar = btn ? ocupar(btn, __("Loading…", "dox-pos")) : null;
		try {
			const d = await api("entries/" + entryId + "/labels");
			const items = (d && d.items) || [];
			if (!items.length) { toast(__("None of the products from this entry are available for labels.", "dox-pos")); return; }
			modalEtiquetas({
				items: items,
				title: sprintf(__("Labels for entry #%d", "dox-pos"), entryId),
				subtitle: __("Pre-filled with the units from this stock entry. Each variation carries its own barcode so scanning it at the Counter adds it straight to the cart.", "dox-pos"),
			});
		} catch (e) {
			if (e.message !== "sesion") toast(e.red ? __("No signal. Try again when the connection is back.", "dox-pos") : e.message);
		} finally {
			if (soltar) soltar();
		}
	}
	function modalEtiquetas(opts) {
		if (typeof window.DoxPOSTicket !== "function") { toast(__("The labels could not be loaded. Reload the page.", "dox-pos")); return; }
		const pre = opts && Array.isArray(opts.items) ? opts : null; // Ignora un MouseEvent si se usa como onclick directo.
		const sel = []; // [{key, kind: "var"|"prod", ... , n}]
		let modo = pre ? "var" : modoEtInicial();
		let formato = hojaInicial();
		let ultRes = [];
		let abierto = -1; // Índice del producto variable expandido en los resultados de búsqueda.
		if (pre) {
			pre.items.forEach((it) => {
				sel.push({
					key: "v:" + it.id, kind: "var", id: it.id, pid: it.pid || it.id,
					name: it.name || "", variant: it.variant || "", sku: it.sku || "", parent_sku: it.parent_sku || "",
					price: Number(it.price) || 0, stock: Math.max(0, parseInt(it.stock, 10) || 0),
					n: Math.max(1, Math.min(MAX_ET, parseInt(it.qty, 10) || 1)),
				});
			});
		}
		const opciones = (pag, grupo) => '<optgroup label="' + esc(grupo) + '">' + Object.keys(HOJAS).filter((k) => HOJAS[k].page === pag).map((k) => '<option value="' + k + '">' + esc(HOJAS[k].txt()) + "</option>").join("") + "</optgroup>";
		modal("<h3>" + esc((pre && pre.title) || __("Labels for your products", "dox-pos")) + '</h3>' +
			'<p class="mp" id="et-desc"></p>' +
			'<div class="seg et-mode" id="et-mode" role="group" aria-label="' + esc(__("Label type", "dox-pos")) + '"' + (pre ? " hidden" : "") + '>' +
				'<button type="button" data-m="var" aria-pressed="' + (modo === "var") + '">' + esc(__("By variation (size/color)", "dox-pos")) + "</button>" +
				'<button type="button" data-m="prod" aria-pressed="' + (modo === "prod") + '">' + esc(__("By product", "dox-pos")) + "</button>" +
			"</div>" +
			'<input type="search" id="et-q" placeholder="' + esc(__("Search by name or SKU", "dox-pos")) + '" autocomplete="off"><ul class="res et-res" id="et-res"></ul>' +
			'<ul class="et-lista" id="et-sel" hidden></ul>' +
			'<div class="g2"><div class="field"><label for="et-hoja">' + esc(__("Sheet", "dox-pos")) + '</label><select id="et-hoja">' + opciones("letter", __("Letter", "dox-pos")) + opciones("A4", "A4") + '</select></div><div class="field"><label for="et-desde">' + esc(__("Start at label no.", "dox-pos")) + '</label><input id="et-desde" inputmode="numeric" value="1"></div></div>' +
			'<label class="chk mt"><input type="checkbox" id="et-corte"> ' + esc(__("With cutting lines (a whole adhesive sheet, cut with scissors)", "dox-pos")) + "</label>" +
			'<p class="et-total mt" id="et-total"></p><p class="mp">' + esc(__("In the print window, leave the scale at 100% (actual size) and the margins at none, so each label falls in its place.", "dox-pos")) + "</p>" +
			'<div class="mbtn stick"><button type="button" class="go" id="m-ok" disabled>' + esc(__("Print labels", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>", "wide");
		$("#et-hoja").value = formato;
		const pintarDesc = () => {
			$("#et-desc").textContent = pre && pre.subtitle && modo === "var"
				? pre.subtitle
				: modo === "var"
					? __("One barcode per size or color: scan it at the Counter to add that exact item straight to the cart. Prints on standard label sheets or on a full adhesive sheet.", "dox-pos")
					: __("One barcode for the product with its available sizes: scan it at the Counter and its sizes show up. Prints on standard label sheets or on a full adhesive sheet.", "dox-pos");
		};
		const porHoja = () => HOJAS[formato].cols * HOJAS[formato].rows;
		const desde = () => Math.max(1, Math.min(porHoja(), parseInt($("#et-desde").value, 10) || 1));
		const agregarVar = (p, v, sumar) => {
			const vid = v ? v.id : p.id;
			const key = "v:" + vid;
			const ya = sel.find((x) => x.key === key);
			const inc = Math.max(1, sumar || 1);
			if (ya) { ya.n = Math.min(MAX_ET, ya.n + inc); return; }
			const esSimple = p.type !== "variable";
			const vsku = v ? String(v.sku || "") : String(p.sku || "");
			sel.push({
				key: key, kind: "var", id: vid, pid: p.id,
				name: p.name || "", variant: esSimple ? "" : (v && v.label ? v.label : ""),
				sku: vsku, parent_sku: String(p.sku || ""),
				price: Number(v && v.price > 0 ? v.price : p.price) || 0,
				stock: v && v.stock > 0 ? Math.min(MAX_ET, v.stock) : (esSimple ? Math.min(MAX_ET, unidadesDe(p)) : 0),
				n: Math.min(MAX_ET, inc),
			});
		};
		const agregarProd = (p) => {
			const key = "p:" + p.id;
			const ya = sel.find((x) => x.key === key);
			if (ya) ya.n = Math.min(MAX_ET, ya.n + 1);
			else sel.push({ key: key, kind: "prod", p: p, n: 1 });
		};
		const pintarSel = () => {
			const ul = $("#et-sel");
			ul.hidden = !sel.length;
			ul.innerHTML = sel.map((x, i) => {
				const sku = skuItemEtiqueta(x);
				const sinCodigo = !sku || !/^[\x20-\x7E]+$/.test(sku);
				if (x.kind === "var") {
					const unidades = Math.min(MAX_ET, x.stock || 0);
					const usaPadre = !!(x.variant && !x.sku && x.parent_sku);
					const sub = [sku, x.price > 0 ? dinero(x.price) : ""].filter(Boolean).join(" · ");
					return '<li><span class="n">' + esc(x.name) + (x.variant ? '<span class="et-vtag">' + esc(x.variant) + "</span>" : "") +
						(sub ? "<i>" + esc(sub) + "</i>" : "") +
						(usaPadre ? '<i class="wrap">' + esc(__("Uses the product SKU (variation has no own SKU; scanning opens sizes).", "dox-pos")) + "</i>" : "") +
						(sinCodigo ? '<i class="warn">' + esc(__("No barcode: it has no SKU, or its SKU has letters a barcode cannot carry (ñ, accents).", "dox-pos")) + "</i>" : "") +
						'</span><span class="qty"><button type="button" data-i="' + i + '" data-d="-1" aria-label="' + esc(__("One less", "dox-pos")) + '">−</button><span>' + x.n + '</span><button type="button" data-i="' + i + '" data-d="1" aria-label="' + esc(__("One more", "dox-pos")) + '">+</button></span>' +
						(unidades > 1 ? '<button type="button" class="undo" data-i="' + i + '" data-todas="' + unidades + '">' + esc(sprintf(__("One per unit (%d)", "dox-pos"), unidades)) + "</button>" : "") + "</li>";
				}
				const unidades = Math.min(MAX_ET, unidadesDe(x.p));
				return '<li><span class="n">' + esc(x.p.name) + "<i>" + esc([x.p.sku, tallasEtiqueta(x.p)].filter(Boolean).join(" · ")) + "</i>" + (sinCodigo ? '<i class="warn">' + esc(__("No barcode: it has no SKU, or its SKU has letters a barcode cannot carry (ñ, accents).", "dox-pos")) + "</i>" : "") + '</span><span class="qty"><button type="button" data-i="' + i + '" data-d="-1" aria-label="' + esc(__("One less", "dox-pos")) + '">−</button><span>' + x.n + '</span><button type="button" data-i="' + i + '" data-d="1" aria-label="' + esc(__("One more", "dox-pos")) + '">+</button></span>' +
					(unidades > 1 ? '<button type="button" class="undo" data-i="' + i + '" data-todas="' + unidades + '">' + esc(sprintf(__("One per unit (%d)", "dox-pos"), unidades)) + "</button>" : "") + "</li>";
			}).join("");
			const n = sel.reduce((a, x) => a + x.n, 0);
			const hojas = n ? Math.ceil((n + desde() - 1) / porHoja()) : 0;
			const demas = n > 2 * MAX_ET;
			$("#et-total").textContent = demas ? sprintf(__("%d labels are too many at once: print them in parts of up to %d.", "dox-pos"), n, 2 * MAX_ET)
				: n ? sprintf(_n("%d label", "%d labels", n, "dox-pos"), n) + " · " + sprintf(_n("%d sheet", "%d sheets", hojas, "dox-pos"), hojas) : __("Search for a product and add it.", "dox-pos");
			$("#m-ok").disabled = !n || demas;
		};
		$("#et-sel").addEventListener("click", (e) => {
			const b = e.target.closest("button[data-i]");
			if (!b) return;
			const x = sel[+b.dataset.i];
			if (b.dataset.todas) x.n = +b.dataset.todas;
			else x.n = Math.max(0, Math.min(MAX_ET, x.n + +b.dataset.d));
			if (!x.n) sel.splice(+b.dataset.i, 1);
			pintarSel();
			if (abierto >= 0) pintarResEt();
		});
		let timer = 0, pedido = 0;
		const ul = $("#et-res"), campo = $("#et-q"); // Los de esta ventana: si se cierra y se abre otra, una respuesta tardía no toca la nueva.
		const pintarResEt = () => {
			if (!ul.isConnected) return;
			if (!ultRes.length) { ul.innerHTML = campo.value.trim().length >= 2 ? '<li class="empty">' + esc(__("No product matches that search.", "dox-pos")) + "</li>" : ""; return; }
			ul.innerHTML = ultRes.map((p, i) => {
				const esVar = modo === "var" && p.type === "variable" && (p.variations || []).length > 0;
				const acc = esVar ? (abierto === i ? __("Hide", "dox-pos") : __("Choose", "dox-pos")) : __("Add", "dox-pos");
				let subHtml = "";
				if (esVar && abierto === i) {
					const vs = p.variations || [];
					const conStock = vs.filter(hayDe);
					subHtml = '<div class="et-vars"><div class="et-vbulk">' +
						(conStock.length ? '<button type="button" class="mini" data-all-stock="' + i + '">' + esc(sprintf(__("Add all in stock (%d)", "dox-pos"), conStock.length)) + "</button>" : "") +
						(conStock.length !== vs.length ? '<button type="button" class="mini sec" data-all-vars="' + i + '">' + esc(sprintf(__("Add all (%d)", "dox-pos"), vs.length)) + "</button>" : "") +
						'</div><div class="et-vchips">' + vs.map((v, j) => {
							const ya = sel.find((x) => x.key === "v:" + v.id);
							const stTxt = v.stock !== null && v.stock !== undefined ? " (" + v.stock + ")" : "";
							return '<button type="button" class="chip" aria-pressed="' + (ya ? "true" : "false") + '" data-pi="' + i + '" data-vi="' + j + '">' + esc(v.label) + (stTxt ? '<span class="et-vc">' + esc(stTxt) + "</span>" : "") + (ya ? ' <span class="et-vc">×' + ya.n + "</span>" : "") + "</button>";
						}).join("") + "</div></div>";
				}
				return '<li><button type="button" class="prod" data-k="' + i + '"><span class="n">' + esc(p.name) + "<i>" + esc([p.sku, precioEtiqueta(p)].filter(Boolean).join(" · ")) + '</i></span><span class="v">' + esc(acc) + "</span></button>" + subHtml + "</li>";
			}).join("");
			ul.querySelectorAll("[data-k]").forEach((b) => {
				b.onclick = () => {
					const i = +b.dataset.k, p = ultRes[i];
					if (modo === "var" && p.type === "variable" && (p.variations || []).length > 0) {
						abierto = abierto === i ? -1 : i;
						pintarResEt();
						return;
					}
					if (modo === "var") agregarVar(p, (p.variations || [])[0] || null, 1);
					else agregarProd(p);
					pintarSel();
				};
			});
			ul.querySelectorAll("[data-pi]").forEach((b) => {
				b.onclick = () => {
					const p = ultRes[+b.dataset.pi], v = (p.variations || [])[+b.dataset.vi];
					if (!v) return;
					agregarVar(p, v, 1);
					pintarSel();
					pintarResEt();
				};
			});
			ul.querySelectorAll("[data-all-stock]").forEach((b) => {
				b.onclick = () => {
					const p = ultRes[+b.dataset.allStock];
					(p.variations || []).filter(hayDe).forEach((v) => agregarVar(p, v, 1));
					pintarSel();
					pintarResEt();
				};
			});
			ul.querySelectorAll("[data-all-vars]").forEach((b) => {
				b.onclick = () => {
					const p = ultRes[+b.dataset.allVars];
					(p.variations || []).forEach((v) => agregarVar(p, v, 1));
					pintarSel();
					pintarResEt();
				};
			});
		};
		const buscarEt = async () => {
			if (!ul.isConnected) return;
			const q = campo.value.trim();
			const n = ++pedido;
			if (q.length < 2) { ultRes = []; abierto = -1; ul.innerHTML = ""; return; }
			try {
				const d = await api("search?q=" + encodeURIComponent(q));
				if (n !== pedido || !ul.isConnected) return;
				ultRes = d.items || [];
				abierto = ultRes.length === 1 && modo === "var" && ultRes[0].type === "variable" ? 0 : -1;
				pintarResEt();
			} catch (e) { if (e.message !== "sesion") toast(e.message); }
		};
		$("#et-mode").querySelectorAll("button").forEach((b) => {
			b.onclick = () => {
				modo = b.dataset.m === "prod" ? "prod" : "var";
				$("#et-mode").querySelectorAll("button").forEach((x) => x.setAttribute("aria-pressed", x.dataset.m === modo));
				try { localStorage.setItem(MEM_ET_MODO, modo); } catch (e) { /* sin memoria */ }
				abierto = -1;
				pintarDesc();
				pintarResEt();
			};
		});
		$("#et-q").addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(buscarEt, 300); });
		$("#et-q").addEventListener("keydown", (e) => { if (e.key === "Enter") { e.preventDefault(); e.stopPropagation(); } }); // Enter aquí no imprime: está buscando.
		$("#et-desde").addEventListener("input", pintarSel);
		$("#et-desde").addEventListener("change", () => { $("#et-desde").value = desde(); }); // Lo que se va a usar, a la vista (45 en una hoja de 30 queda en 30).
		$("#et-hoja").onchange = () => {
			formato = $("#et-hoja").value;
			try { localStorage.setItem(MEM_HOJA, formato); } catch (e) { /* sin memoria */ }
			$("#et-desde").value = desde();
			pintarSel();
		};
		$("#m-no").onclick = cerrarModal;
		$("#m-ok").onclick = () => {
			const lista = sel.filter((x) => x.n > 0);
			if (!lista.length || lista.reduce((a, x) => a + x.n, 0) > 2 * MAX_ET) return;
			imprimirDocumento(hojasEtiquetas(lista, formato, desde(), $("#et-corte").checked));
		};
		pintarDesc();
		pintarSel();
		if (!pre) $("#et-q").focus();
	}
	async function comprobarNombre() {
		const box = $("#p-nom-dup");
		const v = $("#p-nom").value.trim();
		pr.dup = null;
		box.hidden = true;
		box.innerHTML = "";
		if (pr.edit || v.length < 3) return;
		const n = ++nomReq;
		try {
			const d = await api("products/find?q=" + encodeURIComponent(v) + "&page=1");
			if (n !== nomReq || pr.edit) return;
			const igual = (d.items || []).find((p) => plegar(p.name) === plegar(v));
			if (!igual) return;
			pr.dup = { id: igual.id, sku: igual.sku || "", name: igual.name };
			box.innerHTML = esc(__("There is already a product called", "dox-pos")) + " <b>" + esc(igual.name) + "</b>" + (igual.sku ? " (" + esc(igual.sku) + ")" : "") + (igual.status !== "publish" ? ", " + esc(__("hidden", "dox-pos")) : "") + ". " + esc(__("If it is the same one, better ", "dox-pos"));
			const b = document.createElement("button");
			b.type = "button";
			b.className = "undo";
			b.textContent = __("edit it", "dox-pos");
			b.onclick = () => editarDesdeLista(igual.id);
			box.appendChild(b);
			box.appendChild(document.createTextNode("."));
			box.hidden = false;
		} catch (e) { /* sin aviso */ }
	}

	// El importe con el separador de miles mientras se escribe (miles(), arriba).
	// Con ceroVale un cero escrito se queda (el precio de un tramo de envío gratis); sin él se vacía, como siempre en el precio de un producto.
	function formatearMiles(el, ceroVale, fmt) {
		if (!el) return;
		const raw = el.value;
		// fmt: objeto de formato explícito (MB para moneda base, formatoDe(monActual()) para caja/pedido). Se acepta boolean true por compatibilidad.
		const m = fmt === true ? MB : (fmt && typeof fmt === "object" ? fmt : formatoDe(monActual()));
		const nm = numF(m), ml = milesF(m);
		// Con decimales, mientras se escribe la parte decimal ("12," o "12,5") se deja como está: si no, la coma se iría al teclearla.
		if (m.decimals > 0 && m.decimal && raw.indexOf(m.decimal) >= 0) {
			const i = raw.indexOf(m.decimal);
			const dec = raw.slice(i + 1).replace(/\D/g, "").slice(0, m.decimals);
			const s = (ml(nm(raw.slice(0, i))) || "0") + m.decimal + dec;
			if (raw !== s) el.value = s;
			return;
		}
		// Con decimales, conservar un "0" escrito permite teclear importes menores a 1 como "0.50".
		const s = ml(nm(raw)) || ((ceroVale || m.decimals > 0) && /\d/.test(raw) ? "0" : "");
		if (raw !== s) el.value = s;
	}
	function formatearPrecio() { formatearMiles($("#p-precio"), false, MB); formatearMiles($("#p-oferta"), !!(pr.edit && pr.edit.sale_mixed), MB); formatearMiles($("#p-costo"), false, MB); }
	// El costo escrito en el formulario (0 si no hay campo o está vacío).
	const costoForm = () => ($("#p-costo") ? numB($("#p-costo").value) : 0); // El costo es de la moneda base.
	const ofertaForm = () => ($("#p-oferta") ? numB($("#p-oferta").value) : 0); // El precio rebajado en la moneda base.
	// Qué oferta se manda: '' = no tocar; 0 = quitar oferta existente; >0 = aplicar oferta.
	function ofertaPayload() {
		if (!$("#p-oferta")) return "";
		const v = ofertaForm();
		if (!pr.edit) return v > 0 ? v : "";
		if (pr.edit.sale_mixed && !v) {
			// Con ofertas distintas por talla: vacío las conserva; escribir 0 las quita todas.
			return $("#p-oferta").value.trim() === "0" ? 0 : "";
		}
		const was = pr.edit.sale_price === null || pr.edit.sale_price === undefined || pr.edit.sale_price === "" ? 0 : redondearB(pr.edit.sale_price);
		if (v === was) return "";
		return v > 0 ? v : 0;
	}
	// Qué costo se manda: al crear, el escrito; al editar, solo si cambió ('' = no tocar; 0 = quitarlo).
	function costoPayload() {
		if (!cfg.costs || !$("#p-costo")) return "";
		const v = costoForm();
		if (!pr.edit) return v || "";
		if (pr.edit.cost === "" && !v) return ""; // Las tallas cuestan distinto y no se escribió nada: se quedan como están.
		const was = pr.edit.cost === null || pr.edit.cost === undefined || pr.edit.cost === "" ? 0 : redondearB(pr.edit.cost);
		return v === was ? "" : v;
	}
	// Qué precio se manda: al editar un producto con precios distintos por talla, el campo vacío va como '' (no tocarlos), no como 0.
	function precioPayload() {
		const v = numB($("#p-precio").value);
		return pr.edit && pr.edit.price === "" && !v ? "" : v;
	}
	// Lo que deja cada unidad con el precio (o el precio rebajado, si hay oferta válida) y el costo escritos.
	function pintarMargen() {
		const el = $("#p-margen");
		if (!el) return;
		const regular = numB($("#p-precio").value), oferta = ofertaForm(), costo = costoForm();
		const regMin = pr.edit && pr.edit.price === "" ? Number(pr.edit.price_min) || 0 : 0;
		const ofertaOk = oferta > 0 && ((regular > 0 && oferta < regular) || (regular <= 0 && regMin > 0 && oferta < regMin));
		const precio = ofertaOk ? oferta : regular;
		el.className = "margen";
		if (!precio && pr.edit && pr.edit.price === "") { el.textContent = sprintf(__("The sizes have different prices: from %1$s to %2$s.", "dox-pos"), dineroB(pr.edit.price_min), dineroB(pr.edit.price_max)); return; } // Vacío es no tocarlos: no falta nada.
		if (!precio && !costo) { el.textContent = __("Enter a price and a cost.", "dox-pos"); return; }
		if (!costo) { el.textContent = pr.edit && pr.edit.cost === "" ? sprintf(__("The sizes cost different amounts: from %1$s to %2$s.", "dox-pos"), dineroB(pr.edit.cost_min), dineroB(pr.edit.cost_max)) : __("No cost: its sales do not count towards the profit.", "dox-pos"); return; }
		if (!precio) { el.textContent = __("The price is missing.", "dox-pos"); return; }
		const g = precio - costo;
		el.textContent = sprintf(__("%1$s per unit (%2$d %%)", "dox-pos"), dineroB(g), Math.round(g / precio * 100)) + (g < 0 ? __(": sold at a loss", "dox-pos") : "");
		if (g < 0) el.className = "margen bad";
	}

	// ---------- el paquete: lo que pesa y mide el producto ya empacado ----------
	// Una medida escrita ("0,8", "12.5") como la guarda la tienda: con punto, sin ceros de sobra. Vacío si no es un número mayor que cero.
	const medida = (v) => {
		const n = parseFloat(String(v == null ? "" : v).replace(",", ".").replace(/[^\d.]/g, ""));
		const r = Math.round(n * 1000) / 1000; // 0,0004 redondea a cero: tampoco es una medida (el servidor dice lo mismo).
		return r > 0 ? String(r) : "";
	};
	// Y como se enseña: con el separador decimal de la tienda.
	const verMedida = (v) => (v === "" || v == null ? "" : String(v).replace(".", M.decimal === "," ? "," : "."));
	const PAQ = [["weight", "#p-peso"], ["length", "#p-largo"], ["width", "#p-ancho"], ["height", "#p-alto"]];
	function paqueteForm() {
		const o = {};
		PAQ.forEach((c) => { const el = $(c[1]); o[c[0]] = el ? medida(el.value) : ""; });
		return o;
	}
	const paqueteClave = (p) => (p ? PAQ.map((c) => p[c[0]] || "").join("|") : "|||");
	const paqueteVacio = (p) => paqueteClave(p) === "|||";
	// "0.8 lb · 6 × 4 × 3 in": lo que haya.
	function paqueteTexto(p) {
		const u = cfg.units || { weight: "kg", dimension: "cm" };
		const partes = [];
		if (p.weight) partes.push(verMedida(p.weight) + " " + u.weight);
		if (p.length || p.width || p.height) partes.push([p.length, p.width, p.height].map((x) => verMedida(x) || "–").join(" × ") + " " + u.dimension);
		return partes.join(" · ");
	}
	function ponerPaquete(p) {
		PAQ.forEach((c) => { const el = $(c[1]); if (el) el.value = verMedida((p || {})[c[0]] || ""); });
	}
	// Los paquetes que más se repiten en la tienda, de un toque. El que coincide con lo escrito sale marcado.
	function pintarPaquetes() {
		const box = $("#p-paquetes");
		if (!box) return;
		const lista = (pr.form && pr.form.packages) || [];
		const ahora = paqueteClave(paqueteForm());
		box.innerHTML = "";
		box.hidden = !lista.length;
		lista.forEach((p) => {
			box.appendChild(chip(paqueteTexto(p), paqueteClave(p) === ahora, () => {
				ponerPaquete(paqueteClave(p) === paqueteClave(paqueteForm()) ? null : p); // Tocar el que ya está lo quita.
				pintarPaquetes();
				pintarResumenProducto();
			}));
		});
		const hint = $("#p-paquete-hint");
		if (hint) hint.textContent = pr.edit && pr.edit.package && pr.edit.package.mixed
			? __("The sizes of this product do not all weigh or measure the same. Leave it empty to keep them as they are; what you type here goes to all of them.", "dox-pos")
			: __("The product already packed, ready to ship. It is what the shipping by weight and the carriers\u2019 labels use.", "dox-pos");
	}
	// Las medidas que cambiaron respecto a como llegó el producto que se edita (al crear, todas las escritas).
	function paqueteCambios() {
		const p = paqueteForm(), o = {};
		PAQ.forEach((c) => { const k = c[0]; if ((p[k] || "") !== String((pr.paquete0 || {})[k] || "")) o[k] = p[k]; });
		return o;
	}
	// Qué paquete se manda: al crear, el escrito (si hay algo); al editar, solo las medidas que cambiaron. Así escribir el
	// peso de un producto cuyas tallas pesan distinto no borra el largo, el ancho y el alto, que no se tocaron.
	function paquetePayload() {
		const p = paqueteForm();
		if (!pr.edit) return paqueteVacio(p) ? undefined : p;
		const o = paqueteCambios();
		return Object.keys(o).length ? o : undefined;
	}

	// ---------- Varía por: las dos opciones del producto ----------
	// Cada categoría dice por qué varían sus productos (hasta dos atributos de la tienda): la primera opción va en
	// las filas (las tallas de siempre, o la capacidad de un termo) y la segunda en las columnas (los colores, o el
	// material). Por dentro se siguen llamando tallas y colores: pr.tallas son los valores de las filas y pr.colores
	// los de las columnas. Al editar manda lo que ya usa el producto.
	const attrsForm = () => (pr.form && pr.form.attrs) || {};
	const attrInfo = (tax) => (tax && attrsForm()[tax]) || null;
	// Con dos opciones, la primera en filas y la segunda en columnas; con una, un color va en columnas y lo demás en filas.
	const esColor = (tax) => { const a = attrInfo(tax); return !!(a && a.color); };
	// Un color va siempre en las columnas (sus fotos y sus unidades compartidas van por columna), como en el servidor.
	const colorAlFinal = (s) => (s.length >= 2 && esColor(s[0]) && !esColor(s[1]) ? [s[1], s[0]].concat(s.slice(2)) : s);
	function ejesDe(set) {
		const s = colorAlFinal((set || []).filter(Boolean));
		if (s.length >= 2) return { row: s[0], col: s[1] };
		if (!s.length) return { row: "", col: "" };
		const a = attrInfo(s[0]);
		return a && a.color ? { row: "", col: s[0] } : { row: s[0], col: "" };
	}
	const catElegida = () => (pr.cats.length ? ((pr.form && pr.form.categories) || []).find((x) => x.id === pr.cats[0]) || null : null);
	function ejes() {
		const f = pr.form || {};
		if (pr.edit) return { row: pr.edit.size_attr || pr.edit.add_size_attr || "", col: pr.edit.color_attr || pr.edit.add_color_attr || "" };
		if (pr.dupAxes) return pr.dupAxes;
		const c = catElegida();
		if (c && c.vary) return ejesDe(c.vary);
		if (!f.attrs) return { row: f.size_attr || "", col: f.has_color ? f.color_attr || "" : "" }; // Un formulario de antes de la 0.57.
		return ejesDe([f.size_attr, f.color_attr]); // Sin categoría todavía: la talla y el color de siempre.
	}
	// Las filas son tallas (y entonces caben las unidades compartidas y la talla real) o son otra cosa.
	const filaEsTalla = () => { const a = attrInfo(ejes().row); return !a || a.size; };
	const colEsColor = () => { const a = attrInfo(ejes().col); return !a || a.color; };
	const nombreAttr = (tax) => (attrInfo(tax) ? attrInfo(tax).label : "");
	// Los títulos: "Tallas" y "Colores" como siempre; con otras opciones, su nombre ("Capacidad", "Material").
	const titFila = () => (filaEsTalla() ? __("Sizes", "dox-pos") : nombreAttr(ejes().row));
	const titCol = () => (colEsColor() ? __("Colors", "dox-pos") : nombreAttr(ejes().col));
	// "Talla y Color", "Capacidad", o "nada (talla única)".
	function nombresVaria(set) {
		const n = (set || []).filter(Boolean).map((t) => nombreAttr(t) || t);
		if (!n.length) return __("nothing (one size)", "dox-pos");
		return n.length > 1 ? sprintf(__("%1$s and %2$s", "dox-pos"), n[0], n[1]) : n[0];
	}
	// Al cambiar de categoría (o su "Varía por") cambian las opciones: lo marcado que ya no es de ellas se va.
	function ajustarAEjes() {
		const e = ejes();
		const validas = new Set(tallasDisponibles().map((t) => t.id));
		pr.tallas = pr.tallas.filter((id) => validas.has(id));
		const vc = new Set(coloresDisponibles().map((c) => String(c.id)));
		const fuera = pr.colores.filter((c) => (c.id ? !vc.has(String(c.id)) : (c.attr || (pr.form && pr.form.color_attr) || "") !== e.col));
		if (fuera.length) {
			pr.colores = pr.colores.filter((c) => !fuera.includes(c));
			pr.fotos.forEach((f) => { if (fuera.some((c) => c.key === f.color)) f.color = ""; });
		}
	}

	// La línea "Termos varía por Capacidad y Color · Cambiar", al crear y con una categoría elegida. Cambiarlo es lo
	// mismo que en Ajustes > Productos > Varía por: queda para la categoría (y sus subcategorías sin uno propio).
	function pintarVaria() {
		const p = $("#p-varia");
		const c = !pr.edit && pr.form && pr.form.attrs ? catElegida() : null;
		if (!c) { p.hidden = true; $("#p-variabox").hidden = true; return; }
		p.hidden = false;
		const nada = !(c.vary || []).filter(Boolean).length; // "Jeans no varía (talla única)" y no "varía por nada".
		p.innerHTML = (nada ? esc(sprintf(__("%s does not vary (one size)", "dox-pos"), c.name)) : esc(sprintf(__("%s varies by", "dox-pos"), c.name)) + " <b>" + esc(nombresVaria(c.vary)) + "</b>") + ' · <button type="button" class="linkp" id="p-varia-cambiar">' + esc(__("Change it", "dox-pos")) + "</button>";
		$("#p-varia-cambiar").onclick = () => { if ($("#p-variabox").hidden) abrirVaria(c); else $("#p-variabox").hidden = true; };
		if ($("#p-variabox").dataset.cat !== String(c.id)) $("#p-variabox").hidden = true; // Se abrió para otra categoría.
	}
	// tonos: los valores recién creados de un atributo de color ({tax, names}), para elegirles el tono aquí mismo.
	function abrirVaria(c, elegir, tonos) {
		const box = $("#p-variabox");
		box.dataset.cat = String(c.id);
		const attrs = attrsForm();
		const set = (c.vary || []).slice();
		const opts = (sel, vacio) => (vacio ? '<option value="' + vacio[0] + '">' + esc(vacio[1]) + "</option>" : "") +
			Object.keys(attrs).map((t) => '<option value="' + esc(t) + '"' + (t === sel ? " selected" : "") + ">" + esc(attrs[t].label) + "</option>").join("");
		const v1 = elegir ? elegir[0] : set[0] || "-", v2 = elegir ? elegir[1] : set[1] || "";
		box.innerHTML = '<div class="variarow"><label><span>' + esc(__("First option (rows)", "dox-pos")) + '</span><select id="p-v1">' + opts(v1) + '<option value="-"' + (v1 === "-" ? " selected" : "") + ">" + esc(__("Nothing (one size)", "dox-pos")) + "</option></select></label>" +
			"<label><span>" + esc(__("Second option (columns)", "dox-pos")) + '</span><select id="p-v2">' + opts(v2, ["", __("No second option", "dox-pos")]) + "</select></label></div>" +
			'<button type="button" class="linkp" id="p-v-nuevo">' + esc(__("New attribute…", "dox-pos")) + "</button>" +
			'<div class="nuevacat variaattr" id="p-v-attr" hidden><input id="p-v-nom" autocomplete="off" placeholder="' + esc(__("Name, for example Capacity", "dox-pos")) + '" aria-label="' + esc(__("Name of the new attribute", "dox-pos")) + '">' +
			'<input id="p-v-vals" autocomplete="off" placeholder="' + esc(__("Values: 350 ml, 500 ml", "dox-pos")) + '" aria-label="' + esc(__("Values of the new attribute", "dox-pos")) + '">' +
			'<button type="button" class="mini" id="p-v-crear">' + esc(__("Create", "dox-pos")) + "</button></div>" +
			'<div class="tonos" id="p-v-tonos" hidden></div>' + avisoVaria(c) +
			'<div class="variabtn"><button type="button" class="mini main" id="p-v-ok">' + esc(__("Save", "dox-pos")) + '</button><button type="button" class="mini sec" id="p-v-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>";
		box.hidden = false;
		const s1 = $("#p-v1"), s2 = $("#p-v2");
		let antes = s1.value;
		const cuadrar = () => { // La segunda solo con una primera, y nunca la misma: si se elige arriba la de abajo, se cambian de sitio.
			s2.disabled = s1.value === "-";
			if (s2.value === s1.value) s2.value = antes !== "-" && antes !== s1.value ? antes : "";
			[...s2.options].forEach((o) => { o.disabled = o.value !== "" && o.value === s1.value; });
			antes = s1.value;
		};
		const prop = $("#p-v-prop");
		s1.onchange = () => { cuadrar(); if (prop) prop.hidden = s1.value === "-"; };
		cuadrar();
		if (prop) {
			prop.hidden = s1.value === "-";
			$("#p-v-nada").onclick = () => { s1.value = "-"; s1.onchange(); $("#p-v-ok").focus(); };
		}
		const ta = tonos && attrInfo(tonos.tax);
		if (ta && ta.color) { // Rojo, Negro y Azul de un "Color tapa" recién creado: sin esto quedaban sin su punto.
			const nombres = tonos.names.map((n) => n.toLowerCase());
			const lista = (ta.values || []).filter((v) => nombres.includes(String(v.name).toLowerCase()));
			const tb = $("#p-v-tonos");
			const fin = () => pintarTonos(tb, tonos.tax, lista, fin);
			fin();
		}
		$("#p-v-nuevo").onclick = () => { const r = $("#p-v-attr"); r.hidden = !r.hidden; if (!r.hidden) $("#p-v-nom").focus(); };
		$("#p-v-crear").onclick = () => crearAtributo(c);
		$("#p-v-vals").addEventListener("keydown", (e) => { if (e.key === "Enter") { e.preventDefault(); crearAtributo(c); } });
		$("#p-v-no").onclick = () => { box.hidden = true; };
		$("#p-v-ok").onclick = () => guardarVaria(c, s1.value === "-" ? [] : colorAlFinal([s1.value, s2.disabled ? "" : s2.value].filter(Boolean)));
	}
	// Cambiarlo vale para toda la categoría, no solo para este producto: se dice en grande, con cuántos productos tiene
	// hoy (que no cambian). Si ninguno de ellos varía, se propone "no varía".
	function avisoVaria(c) {
		const n = c.count || 0;
		const hijas = ((pr.form && pr.form.categories) || []).some((x) => x.parent === c.id);
		let h = '<div class="variaaviso"><b>' + esc(sprintf(__("Affects the next products of %s", "dox-pos"), c.name)) + "</b><span>" +
			esc(n ? sprintf(_n("Today it has %d product: it stays as it is.", "Today it has %d products: they stay as they are.", n, "dox-pos"), n) : __("It has no products yet.", "dox-pos")) +
			(hijas ? " " + esc(__("It also applies to its subcategories that do not have their own.", "dox-pos")) : "") + "</span></div>";
		if (n && c.varied === 0 && (c.vary || []).filter(Boolean).length) {
			h += '<p class="variaprop" id="p-v-prop">' + esc(sprintf(_n("Its only product does not vary.", "None of its %d products vary.", n, "dox-pos"), n)) + ' <button type="button" class="linkp" id="p-v-nada">' + esc(__("Make it not vary", "dox-pos")) + "</button></p>";
		}
		return h;
	}
	async function guardarVaria(c, set) {
		if (sinRed()) { toast(__("Changing it needs a connection.", "dox-pos")); return; }
		const btn = $("#p-v-ok");
		if (btn.getAttribute("aria-busy") === "true") return;
		const soltar = ocupar(btn, __("Saving…", "dox-pos"));
		try {
			const filaAntes = ejes().row;
			const d = await post("products/category-vary", { category: c.id, attrs: set });
			const antes = {};
			(pr.form.categories || []).forEach((x) => { antes[x.id] = JSON.stringify(x.vary || []); });
			pr.form.categories = d.categories || pr.form.categories; // Sus subcategorías sin uno propio también cambian.
			const hijas = pr.form.categories.filter((x) => x.id !== c.id && x.id in antes && antes[x.id] !== JSON.stringify(x.vary || [])).length;
			const nueva = catElegida();
			// Si cambiaron las filas, lo marcado era de las de antes: se ponen los valores que sugiere la categoría.
			if (ejes().row !== filaAntes) {
				pr.tallas = nueva && nueva.sizes ? nueva.sizes.slice() : [];
				pr.tallasTocadas = false;
			}
			ajustarAEjes();
			pr.masTallas = !pr.tallas.length; // Sin valores sugeridos todavía: salen todos para marcarlos.
			$("#p-variabox").hidden = true;
			$("#p-nuevatalla").hidden = true;
			$("#p-nuevocolor").hidden = true;
			toast(hijas ? sprintf(_n("Saved: the next products of %1$s and of %2$d subcategory come out like this.", "Saved: the next products of %1$s and of %2$d subcategories come out like this.", hijas, "dox-pos"), c.name, hijas) : sprintf(__("Saved: the next products of %s come out like this.", "dox-pos"), c.name));
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
		}
		soltar();
		pintarProducto();
	}
	// Un atributo nuevo ("Capacidad" con 350 ml y 500 ml): se crea en la tienda y queda elegido en el menú libre. Si
	// se parece a uno que ya hay ("Tallas" y "Talla"), se pregunta antes: casi siempre es ese.
	async function crearAtributo(c, forzar) {
		const name = $("#p-v-nom").value.trim();
		if (!name) { $("#p-v-nom").focus(); return; }
		if (sinRed()) { toast(__("Creating an attribute needs a connection.", "dox-pos")); return; }
		const btn = $("#p-v-crear");
		if (btn.getAttribute("aria-busy") === "true") return;
		const elegido = [$("#p-v1").value, $("#p-v2").disabled ? "" : $("#p-v2").value];
		let d = null;
		const soltar = ocupar(btn, __("Creating…", "dox-pos"));
		try {
			d = await post("products/attributes", { name: name, values: $("#p-v-vals").value, force: !!forzar });
		} catch (e) {
			soltar();
			if (e.code === "dox_pos_parecido" && e.data && e.data.similar) {
				const r = await elegir(__("One moment", "dox-pos"), sprintf(__("The store already has %s, which looks like the same thing. Use that one?", "dox-pos"), e.data.label),
					[[sprintf(__("Use %s", "dox-pos"), e.data.label), ""], [sprintf(__("Create %s anyway", "dox-pos"), name), "alt"], [__("Cancel", "dox-pos"), "alt"]]);
				if (r === 0) { $("#p-v-nom").value = e.data.label; return crearAtributo(c, false); } // Con su nombre exacto: se usa ese y se le añaden los valores escritos.
				if (r === 1) return crearAtributo(c, true);
				return; // Cancelar, o cerrar el aviso: no se crea nada.
			}
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
			return;
		}
		soltar();
		const a = d.attr;
		pr.form.attrs = Object.assign({}, pr.form.attrs || {}, { [a.tax]: a });
		if (elegido[0] === "-" || elegido[0] === a.tax) elegido[0] = a.tax; // Va en el primer hueco libre.
		else if (elegido[1] !== a.tax) elegido[1] = a.tax;
		abrirVaria(c, elegido, a.color ? { tax: a.tax, names: d.added || [] } : null);
		const mas = (d.added || []).join(", "); // Al usar uno que ya existía, se dice qué valores se le añadieron.
		toast(d.created ? sprintf(__("%s created. Save to use it in this category.", "dox-pos"), a.label) : mas ? sprintf(__("Added %1$s to %2$s. Save to use it in this category.", "dox-pos"), mas, a.label) : sprintf(__("%s is ready. Save to use it in this category.", "dox-pos"), a.label));
	}

	// Las columnas (la segunda opción): los más usados (doce) y "Más…" para el resto; "Otro color…" crea uno nuevo,
	// con su tono si es un color. Al editar, a un producto que no tiene esta opción se le puede añadir: sus unidades
	// de hoy pasan al primer valor que se elija (pr.adopt), que se puede soltar mientras sea el único elegido.
	function coloresDisponibles() {
		const f = pr.form || {};
		const a = attrInfo(ejes().col);
		const lista = a ? a.values || [] : (!f.attrs && ejes().col ? f.colors || [] : []);
		// Al editar, los del producto siempre salen (uno creado hace un momento aún no está en la lista que se cargó).
		const suyos = pr.edit ? (pr.edit.colors || []).filter((c) => !lista.some((x) => String(x.id) === String(c.id))) : [];
		return suyos.length ? lista.concat(suyos) : lista;
	}
	const sinColumnas = () => pr.edit && pr.edit.type === "variable" && !pr.edit.color_attr; // Un producto que hoy no tiene esta opción.
	const convirtiendo = () => !!(pr.edit && pr.edit.type === "simple" && pr.convertir); // Un producto simple que se está pasando a variable.
	function pintarConvertir() {
		const box = $("#g-convertir"), btn = $("#p-convertir-btn"), hint = $("#p-convertir-hint");
		if (!box || !btn) return;
		const puede = !!(pr.edit && pr.edit.type === "simple" && (pr.edit.add_size_attr || pr.edit.add_color_attr));
		box.hidden = !puede;
		if (!puede) return;
		btn.textContent = pr.convertir ? __("Keep as one-size product", "dox-pos") : __("Make variable (add sizes or colors)", "dox-pos");
		btn.className = pr.convertir ? "mini sec" : "mini";
		if (hint) {
			const u = uds(pr.edit.units);
			hint.textContent = pr.convertir
				? (u > 0 ? sprintf(_n("This product has %d unit now: distribute it across the sizes or colors below (otherwise it starts at 0). Keeps photos, SKU, price and sales history.", "This product has %d units now: distribute them across the sizes or colors below (otherwise they start at 0). Keeps photos, SKU, price and sales history.", u, "dox-pos"), u)
					: __("Choose the sizes or colors below and tap Save. Keeps the photos, SKU, price and sales history.", "dox-pos"))
				: __("Keeps the photos, SKU, price and sales history.", "dox-pos");
		}
	}
	function pintarColores() {
		const box = $("#p-colores");
		box.innerHTML = "";
		$("#p-tonos").hidden = true;
		const e = ejes();
		$("#p-col-tit").textContent = titCol();
		$("#g-colores").hidden = (!e.col && !(sinColumnas() && pr.form && pr.form.has_color)) || !!(pr.edit && pr.edit.type !== "variable" && !convirtiendo());
		if ($("#g-colores").hidden) return;
		if (sinColumnas() && !pr.edit.add_color_attr) { // No tiene la opción y su categoría no da otra que añadirle.
			box.innerHTML = '<span class="hint">' + esc(__("This product has no colors. If it needs them, they have to be created in WooCommerce.", "dox-pos")) + "</span>";
			$("#p-ncol").textContent = "";
			if ($("#p-colores-hint")) $("#p-colores-hint").hidden = true;
			$("#p-nuevocolor").hidden = true;
			return;
		}
		const esColor = colEsColor();
		const hint = $("#p-colores-hint");
		if (hint) {
			const conEdit = !!(pr.edit && !sinColumnas() && pr.edit.colors.length);
			hint.hidden = pr.colores.length > 0 && !sinColumnas() && !conEdit; // "Sin colores..." solo cuando no hay ninguno, o el aviso de editar los que ya tiene.
			if (sinColumnas()) hint.textContent = pr.colores.length ? sprintf(__("The units it already has are now %s.", "dox-pos"), pr.colores[0].name) : __("It has none today. The first one you choose takes the units it already has.", "dox-pos");
			else if (conEdit) hint.textContent = esColor ? __("Tap a color the product has to change it to another or to remove it.", "dox-pos") : __("Tap a value the product has to change it to another or to remove it.", "dox-pos");
			else if (esColor) hint.textContent = !ejes().row ? __("No colors: it is one size.", "dox-pos") : filaEsTalla() ? __("No colors: the product only varies by size.", "dox-pos") : sprintf(__("No colors: the product only varies by %s.", "dox-pos"), titFila());
			else hint.textContent = sprintf(__("None marked: it does not vary by %s.", "dox-pos"), titCol());
		}
		$("#p-color-swatch").hidden = !esColor;
		$("#p-color-nom").placeholder = esColor ? __("Color name", "dox-pos") : titCol();
		const dot = (hex) => { const i = document.createElement("i"); i.className = "dot"; i.style.background = hex; return i; };
		const all = coloresDisponibles();
		const TOP = 12;
		const ver = pr.masColores || pr.edit || all.length <= TOP + 3 ? all : all.filter((c, i) => i < TOP || pr.colores.some((x) => x.key === String(c.id)));
		ver.forEach((c) => {
			const yaLo = !!(pr.edit && pr.edit.colors.some((x) => String(x.key) === String(c.id))); // Uno que el producto ya tiene: se cambia por otro o se quita (menuColor).
			const ch = chip(c.label || c.name, pr.colores.some((x) => x.key === String(c.id)), () => {
				if (yaLo) { menuColor(c); return; }
				toggleColor({ key: String(c.id), id: c.id, name: c.name, hex: c.hex || "", img: !!c.img });
			});
			ch.title = c.name;
			if (c.hex) ch.prepend(dot(c.hex));
			if (yaLo) { ch.classList.add("ya"); ch.title = c.name + " · " + __("Tap to change or remove", "dox-pos"); }
			else if (pr.edit && pr.adopt.color === String(c.id) && pr.colores.length > 1) ch.disabled = true; // El que toma sus unidades al añadir la opción no se suelta mientras haya otros.
			box.appendChild(ch);
		});
		pr.colores.filter((c) => !c.id).forEach((c) => {
			const ch = chip(c.name, true, () => toggleColor(c));
			if (c.hex) ch.prepend(dot(c.hex));
			box.appendChild(ch);
		});
		if (ver.length < all.length) {
			const n = all.length - ver.length;
			const mas = chip(esColor ? sprintf(__("More colors (%d)…", "dox-pos"), n) : sprintf(__("More (%d)…", "dox-pos"), n), false, () => { pr.masColores = true; pintarColores(); });
			mas.classList.add("plus");
			box.appendChild(mas);
		}
		const nuevo = chip(esColor ? __("Another color…", "dox-pos") : sprintf(__("Add to %s…", "dox-pos"), titCol()), false, () => {
			const row = $("#p-nuevocolor");
			row.hidden = !row.hidden;
			if (!row.hidden) $("#p-color-nom").focus();
		});
		nuevo.classList.add("plus");
		box.appendChild(nuevo);
		$("#p-ncol").textContent = pr.colores.length ? pr.colores.map((c) => c.name).join(", ") : "";
		if (esColor && !pr.sinTonos) pintarTonos($("#p-tonos"), e.col, pr.colores, () => { pintarColores(); pintarCantidades(); }, () => { pr.sinTonos = true; $("#p-tonos").hidden = true; });
	}
	// Los colores sin tono (creados con "Atributo nuevo…", o de una tienda sin muestras) salían sin su punto, mezclados
	// con los que sí lo tienen: aquí se les elige. Solo se guarda en los que no tienen; uno con muestra se queda con la suya.
	function pintarTonos(box, tax, lista, fin, ahoraNo) {
		const faltan = lista.filter((c) => c.id && !c.hex && !c.img); // Los de muestra de foto no llevan tono.
		box.innerHTML = "";
		box.hidden = !faltan.length;
		if (!faltan.length) return;
		const p = document.createElement("p");
		p.textContent = faltan.length === 1 ? sprintf(__("%s has no shade. Pick it so it shows in the register and in the store.", "dox-pos"), faltan[0].name) : __("These colors have no shade. Pick each one so it shows in the register and in the store.", "dox-pos");
		box.appendChild(p);
		const fila = document.createElement("div");
		fila.className = "tonolist";
		faltan.forEach((c) => {
			const l = document.createElement("label");
			l.className = "tono";
			l.innerHTML = '<span class="swatchpick vacio"><input type="color" value="#cccccc" aria-label="' + esc(sprintf(__("Shade of %s", "dox-pos"), c.name)) + '"></span><span>' + esc(c.name) + "</span>";
			const inp = l.querySelector("input");
			inp.onchange = () => guardarTono(tax, c, inp.value, fin);
			fila.appendChild(l);
		});
		box.appendChild(fila);
		if (ahoraNo) {
			const b = document.createElement("button");
			b.type = "button";
			b.className = "linkp";
			b.textContent = __("Not now", "dox-pos");
			b.onclick = ahoraNo;
			box.appendChild(b);
		}
	}
	async function guardarTono(tax, c, hex, fin) {
		if (sinRed()) { toast(__("Saving the shade needs a connection.", "dox-pos")); return; }
		try {
			const d = await post("products/swatch", { attr: tax, id: c.id, hex: hex });
			ponerTono(tax, d.value.id, d.value.hex);
			toast(d.kept ? sprintf(__("%s already had a shade: it keeps it.", "dox-pos"), d.value.name) : sprintf(__("Shade of %s saved.", "dox-pos"), d.value.name));
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
			return;
		}
		fin();
	}
	// El tono nuevo en todas las listas que lo enseñan: los valores del atributo, lo elegido y lo que ya tenía el producto.
	function ponerTono(tax, id, hex) {
		const a = attrInfo(tax);
		const listas = [(a && a.values) || [], pr.colores, (pr.edit && pr.edit.colors) || []];
		if (pr.form && pr.form.color_attr === tax) listas.push(pr.form.colors || []);
		listas.forEach((l) => l.forEach((x) => { if (String(x.id) === String(id) || String(x.key) === String(id)) x.hex = hex; }));
	}
	// Cambia las claves de las casillas (cantidades, grupos, tallas reales) al añadirle a un producto la opción que no
	// tenía: lo que estaba en la columna sin nombre ("") pasa a la del primer valor, y lo de la fila 0 a la del primero.
	function moverClaves(fn, fnPool) {
		// Primero las que no se mueven y luego las movidas, que ganan: un valor que se marcó, se le escribieron unidades
		// y se soltó deja sus claves, y no deben pisar las unidades que el producto ya tenía.
		const m = (o, f) => { const n = {}; const ks = Object.keys(o); ks.forEach((k) => { if (f(k) === k) n[k] = o[k]; }); ks.forEach((k) => { if (f(k) !== k) n[f(k)] = o[k]; }); return n; };
		pr.qty = m(pr.qty, fn); pr.grupos = m(pr.grupos, fn); pr.realQty = m(pr.realQty, fn);
		if (pr.qty0) pr.qty0 = m(pr.qty0, fn);
		if (pr.grupos0) pr.grupos0 = m(pr.grupos0, fn);
		if (pr.realQty0) pr.realQty0 = m(pr.realQty0, fn);
		pr.real = new Set([...pr.real].map(fn));
		if (pr.real0) pr.real0 = new Set([...pr.real0].map(fn));
		if (fnPool) {
			pr.totales = m(pr.totales, fnPool);
			if (pr.totales0) pr.totales0 = m(pr.totales0, fnPool);
		}
	}
	function adoptarColumna(key) {
		pr.adopt.color = key;
		moverClaves((k) => (k.startsWith("|") ? key + k : k), (k) => (k === "" || k.startsWith("#") ? key + k : k));
	}
	function adoptarFila(id) {
		pr.adopt.size = id;
		moverClaves((k) => (k.endsWith("|0") ? k.slice(0, -1) + id : k));
	}
	// Mientras no se guarde, el primero elegido se puede quitar (se tocó otro sin querer): lo suyo vuelve a donde estaba.
	function soltarColumna(key) {
		pr.adopt.color = "";
		moverClaves((k) => (k.startsWith(key + "|") ? k.slice(key.length) : k), (k) => (k === key || k.startsWith(key + "#") ? k.slice(key.length) : k));
	}
	function soltarFila(id) {
		pr.adopt.size = 0;
		moverClaves((k) => (k.endsWith("|" + id) ? k.slice(0, -String(id).length) + "0" : k));
	}
	function toggleColor(c) {
		const i = pr.colores.findIndex((x) => x.key === c.key);
		if (i >= 0) {
			if (pr.adopt.color === c.key) soltarColumna(c.key);
			pr.colores.splice(i, 1);
			pr.fotos.forEach((f) => { if (f.color === c.key) f.color = ""; });
		} else {
			if (sinColumnas() && !pr.colores.length) adoptarColumna(c.key);
			pr.colores.push(c);
		}
		pintarColores();
		pintarFotos();
		pintarCantidades();
		pintarResumenProducto();
	}
	let añadiendoColor = false; // Un Enter doble mientras se crea no crea dos.
	async function añadirColorNuevo() {
		if (añadiendoColor) return;
		añadiendoColor = true;
		try { await añadirColorNuevoYa(); } finally { añadiendoColor = false; }
	}
	async function añadirColorNuevoYa() {
		const name = $("#p-color-nom").value.trim();
		if (!name) { $("#p-color-nom").focus(); return; }
		const tax = ejes().col;
		const ya = coloresDisponibles().find((c) => c.name.toLowerCase() === name.toLowerCase());
		let c = ya ? { key: String(ya.id), id: ya.id, name: ya.name, hex: ya.hex || "", img: !!ya.img } : { key: "n:" + name.toLowerCase(), id: 0, name: name, hex: colEsColor() ? $("#p-color-hex").value : "", attr: tax };
		if (!ya && sinColumnas() && !pr.colores.length) {
			// El primero que se le añade a un producto que no tenía la opción se crea ya: sus variaciones de hoy lo toman.
			if (sinRed()) { toast(__("Creating it needs a connection.", "dox-pos")); return; }
			try {
				const d = await post("products/sizes", { name: name, attr: tax, hex: c.hex });
				const a = attrInfo(d.attr);
				if (a && !a.values.some((x) => x.id === d.size.id)) a.values.push(d.size);
				c = { key: String(d.size.id), id: d.size.id, name: d.size.name, hex: d.size.hex || "" };
			} catch (e) {
				if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
				else if (e.message !== "sesion") toast(e.message);
				return;
			}
		}
		if (!pr.colores.some((x) => x.key === c.key)) {
			if (sinColumnas() && !pr.colores.length) adoptarColumna(c.key);
			pr.colores.push(c);
		}
		$("#p-color-nom").value = "";
		$("#p-nuevocolor").hidden = true;
		pintarColores();
		pintarFotos();
		pintarCantidades();
		pintarResumenProducto();
	}

	// Las filas (la primera opción): solo los valores que usa la categoría elegida (y "Otras…" para el resto), en orden
	// de tallas, con su etiqueta corta si el tema la tiene. Los que marca la categoría se quitan con un toque.
	function atributoTalla() {
		return ejes().row;
	}
	function tallasDisponibles() {
		const f = pr.form || {};
		const tax = atributoTalla();
		const a = attrInfo(tax);
		if (a) return a.values || [];
		if (f.attrs) return [];
		if (f.size_attrs && f.size_attrs[tax]) return f.size_attrs[tax].sizes || []; // Un formulario de antes de la 0.57.
		return !f.size_attrs || tax === f.size_attr ? (f.sizes || []) : [];
	}
	function tallasDeCategoria() {
		const cats = (pr.form && pr.form.categories) || [];
		const ids = [];
		pr.cats.forEach((cid) => {
			const c = cats.find((x) => x.id === cid);
			((c && c.sizes) || []).forEach((s) => { if (!ids.includes(s)) ids.push(s); });
		});
		return ids;
	}
	const sinFilas = () => pr.edit && pr.edit.type === "variable" && !pr.edit.size_attr; // Un producto que hoy no tiene esta opción.
	function marcarFila(id) {
		if (pr.tallas.includes(id)) return;
		if (sinFilas() && !pr.tallas.length) adoptarFila(id);
		pr.tallas.push(id);
	}
	function pintarTallas() {
		const box = $("#p-tallas");
		const hint = $("#p-tallas-hint");
		box.innerHTML = "";
		const all = tallasDisponibles();
		const talla = filaEsTalla();
		const tit = titFila();
		$("#p-fila-tit").textContent = tit;
		$("#g-tallas").hidden = (!atributoTalla() && !(sinFilas() && pr.form && pr.form.has_size)) || !!(pr.edit && pr.edit.type !== "variable" && !convirtiendo());
		pintarVaria();
		if ($("#g-tallas").hidden) { $("#p-nuevatalla").hidden = true; return; }
		if (sinFilas() && !pr.edit.add_size_attr) { // No tiene la opción y su categoría no da otra que añadirle.
			box.innerHTML = '<span class="hint">' + esc(__("This product has no sizes. If it needs them, they have to be created in WooCommerce.", "dox-pos")) + "</span>";
			$("#p-ntal").textContent = "";
			hint.textContent = "";
			return;
		}
		$("#p-talla-nom").placeholder = talla ? __("Size, for example 42", "dox-pos") : tit;
		const deCat = tallasDeCategoria();
		const ver = pr.masTallas || (pr.edit && !deCat.length) ? all : all.filter((t) => deCat.includes(t.id) || pr.tallas.includes(t.id));
		ver.forEach((t) => {
			const yaLa = !!(pr.edit && pr.edit.sizes.includes(t.id)); // Una que el producto ya tiene: se cambia por otra o se quita (menuTalla).
			const ch = chip(t.label || t.name, pr.tallas.includes(t.id), () => {
				if (yaLa) { menuTalla(t); return; }
				pr.tallasTocadas = true;
				const i = pr.tallas.indexOf(t.id);
				if (i >= 0 && pr.adopt.size === t.id) soltarFila(t.id);
				if (i >= 0) pr.tallas.splice(i, 1); else marcarFila(t.id);
				pintarTallas();
				pintarCantidades();
				pintarResumenProducto();
			});
			ch.title = t.name;
			if (t.hex) { const i = document.createElement("i"); i.className = "dot"; i.style.background = t.hex; ch.prepend(i); }
			if (yaLa) { ch.classList.add("ya"); ch.title = t.name + " · " + __("Tap to change or remove", "dox-pos"); }
			else if (pr.edit && pr.adopt.size === t.id && pr.tallas.length > 1) ch.disabled = true; // La que se estrena al añadirle esta opción no se suelta mientras haya otras.
			box.appendChild(ch);
		});
		if (ver.length < all.length) {
			const mas = chip(talla ? (ver.length ? __("Other sizes…", "dox-pos") : __("Choose sizes…", "dox-pos")) : (ver.length ? __("More values…", "dox-pos") : __("Choose values…", "dox-pos")), false, () => { pr.masTallas = true; pintarTallas(); });
			mas.classList.add("plus");
			box.appendChild(mas);
		}
		if (atributoTalla()) { // Un valor que la tienda aún no tiene ("42", "750 ml"): se crea en el atributo de las filas.
			const nueva = chip(talla ? __("New size…", "dox-pos") : sprintf(__("Add to %s…", "dox-pos"), tit), false, () => {
				const row = $("#p-nuevatalla");
				row.hidden = !row.hidden;
				if (!row.hidden) $("#p-talla-nom").focus();
			});
			nueva.classList.add("plus");
			box.appendChild(nueva);
		} else $("#p-nuevatalla").hidden = true;
		const n = pr.tallas.length;
		$("#p-ntal").textContent = talla ? (n ? sprintf(_n("%d size", "%d sizes", n, "dox-pos"), n) : __("one size", "dox-pos")) : (n ? sprintf(_n("%d value", "%d values", n, "dox-pos"), n) : "");
		if (sinFilas()) hint.textContent = n ? sprintf(__("The units it already has are now %s.", "dox-pos"), (all.find((t) => t.id === pr.tallas[0]) || {}).name || "") : __("It has none today. The first one you choose takes the units it already has.", "dox-pos");
		else if (pr.edit) hint.textContent = pr.edit.sizes.length ? (talla ? __("Tap a size the product has to change it to another or to remove it.", "dox-pos") : __("Tap a value the product has to change it to another or to remove it.", "dox-pos")) : "";
		else if (!pr.cats.length && !n && !pr.masTallas) hint.textContent = talla ? __("Choose the category and its sizes appear.", "dox-pos") : __("Choose the category and its options appear.", "dox-pos");
		else if (!n) hint.textContent = talla ? __("No sizes: one size.", "dox-pos") : sprintf(__("None marked: it does not vary by %s.", "dox-pos"), tit);
		else if (!pr.tallasTocadas) hint.textContent = __("Marked by the category. If the product does not come in all of them, tap the extra ones to remove them.", "dox-pos");
		else hint.textContent = "";
	}
	// Crea el valor en la tienda (products/sizes) y lo mete en las listas del formulario, para que salga ya en las fichas.
	async function crearValorTalla(name, tax) {
		const d = await post("products/sizes", { name: name, attr: tax });
		const meter = (lista) => {
			if (!lista || lista.some((t) => t.id === d.size.id)) return;
			lista.push(d.size);
			if (d.size.key !== undefined) lista.sort((a, b) => (a.key - b.key) || a.name.localeCompare(b.name, undefined, { numeric: true }));
		};
		if (attrInfo(d.attr)) meter(attrInfo(d.attr).values);
		if (pr.form.size_attrs && pr.form.size_attrs[d.attr]) meter(pr.form.size_attrs[d.attr].sizes);
		if (d.attr === pr.form.size_attr) meter(pr.form.sizes);
		return d;
	}
	async function añadirTallaNueva() {
		const name = $("#p-talla-nom").value.trim();
		if (!name) { $("#p-talla-nom").focus(); return; }
		const tax = atributoTalla();
		if (!tax) return;
		const listo = (id) => {
			marcarFila(id);
			pr.tallasTocadas = true;
			$("#p-talla-nom").value = "";
			$("#p-nuevatalla").hidden = true;
			pintarTallas();
			pintarCantidades();
			pintarResumenProducto();
		};
		const ya = tallasDisponibles().find((t) => t.name.toLowerCase() === name.toLowerCase());
		if (ya) { listo(ya.id); return; } // Ya existía: se marca y no se repite.
		if (sinRed()) { toast(__("Creating a size needs a connection.", "dox-pos")); return; }
		const btn = $("#p-talla-add");
		if (btn.getAttribute("aria-busy") === "true") return;
		const soltar = ocupar(btn, __("Creating…", "dox-pos"));
		try {
			const d = await crearValorTalla(name, tax);
			listo(d.size.id);
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
		}
		soltar();
	}
	const tallasOrdenadas = () => tallasDisponibles().filter((t) => pr.tallas.includes(t.id));

	// Una talla que el producto ya tiene (toque en su chip): cambiarla por otra o quitarla. El servidor mueve o borra
	// las variaciones al momento (products/{id}/size) y después se vuelve a cargar la ficha con lo que quedó. Por eso no
	// se hace con cambios sin guardar: se perderían al recargar.
	async function menuTalla(t) {
		if (!pr.edit || pr.tallaOcupada) return;
		const talla = filaEsTalla();
		if (sinRed()) { toast(talla ? __("Changing a size needs a connection.", "dox-pos") : __("Changing a value needs a connection.", "dox-pos")); return; }
		if (fichaConCambios()) { toast(talla ? __("Save the changes you made first. Then you can change or remove a size.", "dox-pos") : __("Save the changes you made first. Then you can change or remove a value.", "dox-pos")); return; }
		pr.tallaOcupada = true; // Un segundo toque mientras se elige no abre otro menú.
		let r = -1;
		try {
			r = await elegir(t.name, talla ? __("What do you want to do with this size?", "dox-pos") : __("What do you want to do with this value?", "dox-pos"), [
				[talla ? __("Change to another size", "dox-pos") : __("Change to another value", "dox-pos"), ""],
				[talla ? __("Remove this size", "dox-pos") : __("Remove this value", "dox-pos"), "alt peligro"],
				[__("Cancel", "dox-pos"), "alt"],
			]);
		} finally { pr.tallaOcupada = false; }
		if (r === 0) modalCambiarTalla(t);
		else if (r === 1) quitarTalla(t);
	}
	// Vuelve a cargar la ficha después de cambiar o quitar una talla, y Inventario y Vender con lo nuevo. Si no se pudo,
	// se dice: la ficha que queda en pantalla es la de antes, y guardarla encima desharía el cambio.
	async function recargarTrasTalla(id) {
		try { pr.form = await api("products/form"); } catch (e) { /* los valores nuevos salen en la próxima apertura */ }
		const ok = await cargarProducto(id);
		refrescarStock().catch(() => {});
		if (ok === false) {
			modal("<h3>" + esc(__("Done, but reopen the product", "dox-pos")) + '</h3><p class="mp">' + esc(__("The change was saved in the store, but the product could not be loaded again. Go back to the list and open it again before you save anything here.", "dox-pos")) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
			$("#m-no").onclick = () => cerrarModal(false);
		}
	}
	function modalCambiarTalla(t) {
		const talla = filaEsTalla();
		const id = pr.edit.id;
		const libres = tallasDisponibles().filter((x) => !pr.edit.sizes.includes(x.id)); // Las que el producto ya tiene darían dos variaciones iguales.
		let sel = 0;
		modal("<h3>" + esc(sprintf(__("Change %s to", "dox-pos"), t.name)) + '</h3><p class="mp">' + esc(talla ? __("Every color of it moves to the size you choose. Units, price, SKU and sales history stay as they are.", "dox-pos") : __("Every variation of it moves to the value you choose. Units, price, SKU and sales history stay as they are.", "dox-pos")) + "</p>" +
			'<div class="chips" id="m-tchips"></div>' +
			'<div class="nuevacat" id="m-tnueva"><input id="m-tnom" placeholder="' + esc(talla ? __("Or write a new size", "dox-pos") : __("Or write a new value", "dox-pos")) + '" autocomplete="off" aria-label="' + esc(talla ? __("Name of the new size", "dox-pos") : __("Name of the new value", "dox-pos")) + '"></div>' +
			'<p class="ferr" id="m-terr" role="alert" hidden></p>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok" disabled>' + esc(__("Change", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		const box = $("#m-tchips"), nom = $("#m-tnom"), ok = $("#m-ok"), no = $("#m-no"), err = $("#m-terr");
		const listo = () => { ok.disabled = !sel && !nom.value.trim(); };
		const pintar = () => {
			box.innerHTML = "";
			libres.forEach((x) => {
				const c = chip(x.label || x.name, sel === x.id, () => { if (pr.tallaOcupada) return; sel = sel === x.id ? 0 : x.id; nom.value = ""; err.hidden = true; pintar(); listo(); });
				c.title = x.name;
				c.disabled = !!pr.tallaOcupada;
				box.appendChild(c);
			});
		};
		const bloquear = (si) => { pr.tallaOcupada = si; nom.disabled = si; no.disabled = si; pintar(); if (!si) listo(); };
		pintar();
		nom.addEventListener("input", () => { sel = 0; err.hidden = true; pintar(); listo(); });
		nom.addEventListener("keydown", (e) => { if (e.key === "Enter" && !ok.disabled) { e.preventDefault(); ok.click(); } });
		no.onclick = () => { if (!pr.tallaOcupada) cerrarModal(false); };
		ok.onclick = async () => {
			if (pr.tallaOcupada || ok.disabled) return;
			const nombre = nom.value.trim();
			const nuevo = !sel && nombre ? tallasDisponibles().find((x) => x.name.toLowerCase() === nombre.toLowerCase()) : null; // Si ya existía, se manda el suyo.
			const a = sel ? libres.find((x) => x.id === sel) : nuevo;
			const soltar = ocupar(ok, __("Changing…", "dox-pos"));
			bloquear(true);
			ok.disabled = true;
			try {
				// Un valor que no existe lo crea el servidor al cambiar, ya validado todo: un choque no deja valores sueltos en la tienda.
				await post("products/" + id + "/size", a ? { action: "change", from: t.id, to: a.id } : { action: "change", from: t.id, to_name: nombre });
				cerrarModal(false);
				toast(sprintf(__("%1$s changed to %2$s.", "dox-pos"), t.name, a ? a.name : nombre));
				bloquear(false);
				soltar();
				pr.tallaOcupada = true;
				try { await recargarTrasTalla(id); } finally { pr.tallaOcupada = false; }
				return;
			} catch (e) {
				if (e.red) err.textContent = __("No signal. Try again when the connection is back.", "dox-pos");
				else if (e.message !== "sesion") err.textContent = e.message;
				err.hidden = false;
			}
			bloquear(false);
			soltar();
		};
		nom.focus();
	}
	async function quitarTalla(t) {
		if (pr.tallaOcupada) return;
		const id = pr.edit.id;
		pr.tallaOcupada = true;
		try {
			const d = await post("products/" + id + "/size", { action: "preview", from: t.id }); // No toca nada: cuenta lo que saldría del inventario y las ventas que tuvo.
			const ventas = d.sales > 0 ? " " + sprintf(_n("This size has %d past sale; it stays in the orders, but won't be linked to the product anymore.", "This size has %d past sales; they stay in the orders, but won't be linked to the product anymore.", d.sales, "dox-pos"), d.sales) : "";
			const real = d.real ? " " + __("It is marked as the actual size of a group of shared sizes: check the actual size of that group afterwards.", "dox-pos") : "";
			const base = d.units > 0
				? sprintf(_n("Removing %2$s takes %1$d unit out of the stock; the movement is logged. It cannot be undone from here.", "Removing %2$s takes %1$d units out of the stock; the movement is logged. It cannot be undone from here.", d.units, "dox-pos"), d.units, t.name)
				: sprintf(__("Remove %s from this product? It has no units, so the stock does not change.", "dox-pos"), t.name);
			const texto = base + ventas + real + (d.units > 0 ? " " + __("Do you want to continue?", "dox-pos") : "");
			if (!(await preguntar(texto, d.units > 0 ? sprintf(_n("Yes, remove it and its %d unit", "Yes, remove it and its %d units", d.units, "dox-pos"), d.units) : __("Yes, remove it", "dox-pos"), __("No", "dox-pos")))) { pr.tallaOcupada = false; return; }
			await post("products/" + id + "/size", { action: "remove", from: t.id, confirm: d.fingerprint });
			toast(sprintf(__("%s removed.", "dox-pos"), t.name));
			await recargarTrasTalla(id);
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") { // El motivo es largo (un apartado abierto, la última talla): se lee mejor en una ventana que en un aviso que se va.
				modal("<h3>" + esc(__("It could not be removed", "dox-pos")) + '</h3><p class="mp">' + esc(e.message) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
				$("#m-no").onclick = () => cerrarModal(false);
			}
		}
		pr.tallaOcupada = false;
	}

	// Un color que el producto ya tiene (toque en su chip): cambiarlo por otro o quitarlo. El servidor mueve o borra
	// las variaciones al momento (products/{id}/color) y después se vuelve a cargar la ficha con lo que quedó.
	async function menuColor(c) {
		if (!pr.edit || pr.tallaOcupada) return;
		const esColor = colEsColor();
		if (sinRed()) { toast(esColor ? __("Changing a color needs a connection.", "dox-pos") : __("Changing a value needs a connection.", "dox-pos")); return; }
		if (fichaConCambios()) { toast(esColor ? __("Save the changes you made first. Then you can change or remove a color.", "dox-pos") : __("Save the changes you made first. Then you can change or remove a value.", "dox-pos")); return; }
		pr.tallaOcupada = true;
		let r = -1;
		try {
			r = await elegir(c.name, esColor ? __("What do you want to do with this color?", "dox-pos") : __("What do you want to do with this value?", "dox-pos"), [
				[esColor ? __("Change to another color", "dox-pos") : __("Change to another value", "dox-pos"), ""],
				[esColor ? __("Remove this color", "dox-pos") : __("Remove this value", "dox-pos"), "alt peligro"],
				[__("Cancel", "dox-pos"), "alt"],
			]);
		} finally { pr.tallaOcupada = false; }
		if (r === 0) modalCambiarColor(c);
		else if (r === 1) quitarColor(c);
	}
	function modalCambiarColor(c) {
		const esColor = colEsColor();
		const id = pr.edit.id;
		const libres = coloresDisponibles().filter((x) => !pr.edit.colors.some((y) => String(y.key) === String(x.id)));
		let sel = 0;
		const sw = esColor ? '<span class="swatchpick"><input type="color" id="m-chex" value="#111111" aria-label="' + esc(__("Color shade", "dox-pos")) + '"></span>' : "";
		modal("<h3>" + esc(sprintf(__("Change %s to", "dox-pos"), c.name)) + '</h3><p class="mp">' + esc(esColor ? __("Every size of it moves to the color you choose. Units, price, SKU, photos and sales history stay as they are.", "dox-pos") : __("Every variation of it moves to the value you choose. Units, price, SKU and sales history stay as they are.", "dox-pos")) + "</p>" +
			'<div class="chips" id="m-tchips"></div>' +
			'<div class="nuevacat" id="m-tnueva">' + sw + '<input id="m-tnom" placeholder="' + esc(esColor ? __("Or write a new color", "dox-pos") : __("Or write a new value", "dox-pos")) + '" autocomplete="off" aria-label="' + esc(esColor ? __("Name of the new color", "dox-pos") : __("Name of the new value", "dox-pos")) + '"></div>' +
			'<p class="ferr" id="m-terr" role="alert" hidden></p>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok" disabled>' + esc(__("Change", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		const box = $("#m-tchips"), nom = $("#m-tnom"), hex = $("#m-chex"), ok = $("#m-ok"), no = $("#m-no"), err = $("#m-terr");
		const listo = () => { ok.disabled = !sel && !nom.value.trim(); };
		const pintar = () => {
			box.innerHTML = "";
			libres.forEach((x) => {
				const ch = chip(x.label || x.name, sel === x.id, () => { if (pr.tallaOcupada) return; sel = sel === x.id ? 0 : x.id; nom.value = ""; err.hidden = true; pintar(); listo(); });
				ch.title = x.name;
				if (x.hex) { const i = document.createElement("i"); i.className = "dot"; i.style.background = x.hex; ch.prepend(i); }
				ch.disabled = !!pr.tallaOcupada;
				box.appendChild(ch);
			});
		};
		const bloquear = (si) => { pr.tallaOcupada = si; nom.disabled = si; if (hex) hex.disabled = si; no.disabled = si; pintar(); if (!si) listo(); };
		pintar();
		nom.addEventListener("input", () => { sel = 0; err.hidden = true; pintar(); listo(); });
		nom.addEventListener("keydown", (e) => { if (e.key === "Enter" && !ok.disabled) { e.preventDefault(); ok.click(); } });
		no.onclick = () => { if (!pr.tallaOcupada) cerrarModal(false); };
		ok.onclick = async () => {
			if (pr.tallaOcupada || ok.disabled) return;
			const nombre = nom.value.trim();
			const nuevo = !sel && nombre ? coloresDisponibles().find((x) => x.name.toLowerCase() === nombre.toLowerCase()) : null;
			const a = sel ? libres.find((x) => x.id === sel) : nuevo;
			const soltar = ocupar(ok, __("Changing…", "dox-pos"));
			bloquear(true);
			ok.disabled = true;
			try {
				const body = a ? { action: "change", from: c.id, to: a.id } : { action: "change", from: c.id, to_name: nombre, to_hex: hex ? hex.value : "" };
				await post("products/" + id + "/color", body);
				cerrarModal(false);
				toast(sprintf(__("%1$s changed to %2$s.", "dox-pos"), c.name, a ? a.name : nombre));
				bloquear(false);
				soltar();
				pr.tallaOcupada = true;
				try { await recargarTrasTalla(id); } finally { pr.tallaOcupada = false; }
				return;
			} catch (e) {
				if (e.red) err.textContent = __("No signal. Try again when the connection is back.", "dox-pos");
				else if (e.message !== "sesion") err.textContent = e.message;
				err.hidden = false;
			}
			bloquear(false);
			soltar();
		};
		nom.focus();
	}
	async function quitarColor(c) {
		if (pr.tallaOcupada) return;
		const id = pr.edit.id;
		const esColor = colEsColor();
		pr.tallaOcupada = true;
		try {
			const d = await post("products/" + id + "/color", { action: "preview", from: c.id });
			const ventas = d.sales > 0 ? " " + (esColor
				? sprintf(_n("This color has %d past sale; it stays in the orders, but won't be linked to the product anymore.", "This color has %d past sales; they stay in the orders, but won't be linked to the product anymore.", d.sales, "dox-pos"), d.sales)
				: sprintf(_n("This value has %d past sale; it stays in the orders, but won't be linked to the product anymore.", "This value has %d past sales; they stay in the orders, but won't be linked to the product anymore.", d.sales, "dox-pos"), d.sales)) : "";
			const base = d.units > 0
				? sprintf(_n("Removing %2$s takes %1$d unit out of the stock; the movement is logged. It cannot be undone from here.", "Removing %2$s takes %1$d units out of the stock; the movement is logged. It cannot be undone from here.", d.units, "dox-pos"), d.units, c.name)
				: sprintf(__("Remove %s from this product? It has no units, so the stock does not change.", "dox-pos"), c.name);
			const texto = base + ventas + (d.units > 0 ? " " + __("Do you want to continue?", "dox-pos") : "");
			if (!(await preguntar(texto, d.units > 0 ? sprintf(_n("Yes, remove it and its %d unit", "Yes, remove it and its %d units", d.units, "dox-pos"), d.units) : __("Yes, remove it", "dox-pos"), __("No", "dox-pos")))) { pr.tallaOcupada = false; return; }
			await post("products/" + id + "/color", { action: "remove", from: c.id, confirm: d.fingerprint });
			toast(sprintf(__("%s removed.", "dox-pos"), c.name));
			await recargarTrasTalla(id);
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") {
				modal("<h3>" + esc(__("It could not be removed", "dox-pos")) + '</h3><p class="mp">' + esc(e.message) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
				$("#m-no").onclick = () => cerrarModal(false);
			}
		}
		pr.tallaOcupada = false;
	}

	// ---------- la papelera (0.64.0) ----------
	// Un producto viejo se manda a la papelera de WordPress (nunca se borra): sigue allí EMPTY_TRASH_DAYS días (30) y se
	// puede traer de vuelta, desde "Papelera (n)" en la lista de Productos o con "Deshacer" en el aviso. El servidor
	// dice qué pasaría (products/{id}/trash, preview) y solo lo hace con esa huella. Como con las tallas, no se hace con
	// cambios sin guardar en la ficha.
	function pintarEnlacePapelera(n) {
		const b = $("#p-trashlink");
		if (!b) return;
		b.hidden = !(n > 0);
		b.textContent = sprintf(__("Trash (%d)", "dox-pos"), n);
	}
	async function papeleraProducto() {
		if (!pr.edit || pr.tallaOcupada || !cfg.can_trash) return;
		if (sinRed()) { toast(__("Moving a product to the trash needs a connection.", "dox-pos")); return; }
		if (fichaConCambios()) { toast(__("Save the changes you made first. Then you can move the product to the trash.", "dox-pos")); return; }
		const id = pr.edit.id, nombre = pr.edit.name;
		pr.tallaOcupada = true;
		try {
			const d = await post("products/" + id + "/trash", { action: "preview" }); // No toca nada: cuenta unidades y ventas.
			let texto = sprintf(__("%s will disappear from the store and from the register.", "dox-pos"), nombre) + " ";
			texto += d.units > 0 ? sprintf(_n("Its %d unit stops counting in the stock, but it stays with the product.", "Its %d units stop counting in the stock, but they stay with the product.", d.units, "dox-pos"), d.units) + " " : "";
			texto += d.sales > 0 ? sprintf(_n("It has %d past sale: that order stays as it is.", "It has %d past sales: those orders stay as they are.", d.sales, "dox-pos"), d.sales) + " " : __("Past orders stay as they are.", "dox-pos") + " ";
			texto += d.translations > 0 ? sprintf(_n("Its %d translation goes to the trash too.", "Its %d translations go to the trash too.", d.translations, "dox-pos"), d.translations) + " " : "";
			texto += sprintf(_n("You can bring it back for %d day, from Trash in Products.", "You can bring it back for %d days, from Trash in Products.", d.days, "dox-pos"), d.days);
			if (!(await preguntar(texto, __("Yes, move to trash", "dox-pos"), __("No", "dox-pos")))) { pr.tallaOcupada = false; return; }
			await post("products/" + id + "/trash", { action: "trash", confirm: d.fingerprint });
			pr.tallaOcupada = false;
			volverDeFicha(false); // La ficha se cierra y vuelve a la lista (o a la pestaña desde la que se abrió).
			refrescarStock().catch(() => {});
			toast(sprintf(__("%s moved to the trash.", "dox-pos"), nombre), { texto: __("Undo", "dox-pos"), fn: () => restaurarProducto(id, nombre) });
			return;
		} catch (e) {
			if (e.code === "dox_pos_papelera_ya") { // Se mandó pero la respuesta se perdió: ya está hecho, se cierra como si hubiera llegado.
				pr.tallaOcupada = false;
				volverDeFicha(false);
				refrescarStock().catch(() => {});
				toast(sprintf(__("%s moved to the trash.", "dox-pos"), nombre), { texto: __("Undo", "dox-pos"), fn: () => restaurarProducto(id, nombre) });
				return;
			}
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") { // El motivo es largo (un apartado abierto, algo cambió): se lee mejor en una ventana.
				modal("<h3>" + esc(__("It could not be moved to the trash", "dox-pos")) + '</h3><p class="mp">' + esc(e.message) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
				$("#m-no").onclick = () => cerrarModal(false);
			}
		}
		pr.tallaOcupada = false;
	}
	// Trae de vuelta un producto de la papelera con el estado que tenía. Sirve para el botón de la lista y para "Deshacer".
	async function restaurarProducto(id, nombre, conTeclado) {
		if (sinRed()) { toast(__("Restoring a product needs a connection.", "dox-pos")); return false; }
		try {
			await post("products/" + id + "/restore");
			toast(sprintf(__("%s restored.", "dox-pos"), nombre));
			refrescarStock().catch(() => {});
			if (pr.modo === "editar" && !pr.edit) {
				if (!pr.papelera) buscarProductos(pr.ppage || 1);
			}
			if (pr.papelera) quitarDePapelera(id, conTeclado);
			return true;
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back.", "dox-pos"));
			else if (e.message !== "sesion") {
				modal("<h3>" + esc(__("It could not be restored", "dox-pos")) + '</h3><p class="mp">' + esc(e.message) + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>");
				$("#m-no").onclick = () => cerrarModal(false);
			}
			return false;
		}
	}
	// La lista llega de 50 en 50 (el más reciente primero). Se busca en el servidor, en toda la papelera, y "Ver más"
	// sigue desde un cursor. seq: la respuesta de una petición vieja no pisa lo que se pidió después.
	const tr = { q: "", items: [], next: "", total: 0, found: 0, days: 0, seq: 0, cargando: "", restaurando: new Set() };
	let trTimer = null;
	const rutaPapelera = (q, after) => {
		const args = [q ? "q=" + encodeURIComponent(q) : "", after ? "after=" + encodeURIComponent(after) : ""].filter(Boolean).join("&");
		return "products/trash" + (args ? "?" + args : "");
	};
	async function abrirPapelera() {
		pr.papelera = true;
		pintarModo();
		clearTimeout(trTimer);
		$("#p-trash-q").value = "";
		$("#p-trash-search").hidden = true; // Hasta saber que hay algo dentro.
		await cargarPapelera();
	}
	function programarBusquedaPapelera() {
		clearTimeout(trTimer);
		tr.seq++; // Lo que venía en camino era de lo escrito antes.
		tr.cargando = "nueva";
		pintarMasPapelera();
		trTimer = setTimeout(cargarPapelera, 300);
	}
	// La primera tanda de lo que diga el buscador.
	async function cargarPapelera() {
		clearTimeout(trTimer);
		const q = $("#p-trash-q").value.trim();
		const n = ++tr.seq;
		tr.cargando = "nueva";
		pintarMasPapelera();
		const ul = $("#p-trashlist");
		ul.innerHTML = vacio(q ? __("Searching\u2026", "dox-pos") : __("Loading\u2026", "dox-pos"));
		try {
			const d = await api(rutaPapelera(q, ""));
			if (n !== tr.seq) return;
			Object.assign(tr, { q: q, items: d.items || [], next: d.next || "", total: d.total, found: d.found, days: d.days, cargando: "" });
			pintarEnlacePapelera(d.total);
			$("#p-trash-search").hidden = !(d.total > 0) && !q;
			pintarPapelera();
		} catch (e) {
			if (n !== tr.seq || e.message === "sesion") return;
			Object.assign(tr, { items: [], next: "", cargando: "" });
			ul.innerHTML = vacio(e.red ? __("No signal. Try again when the connection is back.", "dox-pos") : e.message);
			const b = document.createElement("button");
			b.type = "button";
			b.className = "mini";
			b.textContent = __("Retry", "dox-pos");
			b.onclick = () => cargarPapelera().then(enfocarPapelera);
			ul.firstChild.appendChild(b);
		}
	}
	// El botón que tenía el foco ya no está: sigue en "Reintentar", en el buscador o, sin buscador, en la flecha de volver.
	function enfocarPapelera() {
		if (!pr.papelera || (document.activeElement && document.activeElement !== document.body)) return;
		const b = $("#p-trashlist li.empty button") || ($("#p-trash-search").hidden ? $("#p-trash-back") : $("#p-trash-q"));
		b.focus({ preventScroll: true });
	}
	async function masPapelera(ev) {
		if (tr.cargando || !tr.next) return;
		const n = ++tr.seq;
		tr.cargando = "mas";
		pintarMasPapelera();
		try {
			const d = await api(rutaPapelera(tr.q, tr.next));
			if (n !== tr.seq) return;
			const nuevos = (d.items || []).filter((p) => !tr.items.some((x) => x.id === p.id));
			const conFoco = ev && ev.detail === 0 && document.activeElement === $("#p-trash-more"); // Solo con teclado (detail 0).
			const filas = nuevos.map(filaPapelera);
			filas.forEach((li) => $("#p-trashlist").appendChild(li));
			Object.assign(tr, { items: tr.items.concat(nuevos), next: d.next || "", total: d.total, found: d.found, cargando: "" });
			pintarEnlacePapelera(d.total);
			pintarMasPapelera();
			// Si el botón se va (no hay más), el foco del teclado sigue en el primero de los que llegaron.
			if (conFoco && !tr.next && filas.length) filas[0].querySelector("button").focus();
		} catch (e) {
			if (n !== tr.seq) return;
			tr.cargando = "";
			pintarMasPapelera();
			if (e.message !== "sesion") toast(e.red ? __("No signal. Try again when the connection is back.", "dox-pos") : e.message);
		}
	}
	function pintarMasPapelera() {
		const wrap = $("#p-trash-more-wrap"), b = $("#p-trash-more");
		wrap.hidden = tr.cargando === "nueva" || !tr.next;
		b.setAttribute("aria-busy", tr.cargando === "mas" ? "true" : "false"); // Sin disabled, para no perder el foco.
		b.querySelector("span").textContent = tr.cargando === "mas" ? __("Loading more\u2026", "dox-pos") : __("See more", "dox-pos");
		const faltan = tr.found - tr.items.length;
		b.querySelector("b").hidden = faltan <= 0;
		b.querySelector("b").textContent = faltan;
		// Para el lector de pantalla, el número solo no dice nada: "Ver más, quedan 70".
		if (tr.cargando !== "mas" && faltan > 0) b.setAttribute("aria-label", __("See more", "dox-pos") + ", " + sprintf(__("%d left", "dox-pos"), faltan));
		else b.removeAttribute("aria-label");
	}
	function pintarPapelera() {
		const ul = $("#p-trashlist");
		ul.innerHTML = "";
		$("#p-trash-hint").textContent = sprintf(_n("What was removed in the last %d day, from the register or from WordPress. Restoring brings the product back as it was.", "What was removed in the last %d days, from the register or from WordPress. Restoring brings the product back as it was.", tr.days, "dox-pos"), tr.days);
		if (!tr.items.length) ul.innerHTML = vacio(tr.q && tr.total ? __("Nothing matches. Try one word or the SKU.", "dox-pos") : __("The trash is empty.", "dox-pos"));
		tr.items.forEach((p) => ul.appendChild(filaPapelera(p)));
		pintarMasPapelera();
	}
	function filaPapelera(p) {
		const li = document.createElement("li");
		li.dataset.id = p.id;
		const row = document.createElement("div");
		row.className = "prod trashrow";
		const quien = p.by ? sprintf(__("Removed by %1$s on %2$s", "dox-pos"), p.by, p.date) : (p.date ? sprintf(__("Removed on %s", "dox-pos"), p.date) : "");
		const uds = p.units > 0 ? " · " + sprintf(_n("%d unit", "%d units", p.units, "dox-pos"), p.units) : "";
		const estado = p.was && p.was !== "publish" ? '<i class="oculto">' + esc(p.hidden ? __("Hidden", "dox-pos") : (p.was === "future" ? __("Scheduled", "dox-pos") : __("Draft", "dox-pos"))) + "</i>" : "";
		const dias = p.days_left !== null ? "<i>" + esc(sprintf(_n("%d day left", "%d days left", p.days_left, "dox-pos"), p.days_left)) + "</i>" : "";
		row.innerHTML = '<span class="n">' + esc(p.name) + "<i>" + esc(p.sku || __("no SKU", "dox-pos")) + esc(uds) + "</i>" + (quien ? "<i>" + esc(quien) + "</i>" : "") + dias + estado + "</span>";
		row.prepend(miniatura(p));
		const b = document.createElement("button");
		b.type = "button";
		b.className = "mini main";
		b.textContent = __("Restore", "dox-pos");
		const esperar = () => { b.disabled = true; return ocupar(b, __("Restoring…", "dox-pos")); };
		if (tr.restaurando.has(p.id)) esperar(); // Se repintó mientras se restauraba.
		b.onclick = async (ev) => {
			if (b.disabled) return;
			esperar();
			tr.restaurando.add(p.id);
			const ok = await restaurarProducto(p.id, p.name, ev.detail === 0);
			tr.restaurando.delete(p.id);
			if (ok) return;
			// La lista se pudo repintar mientras tanto: se suelta el botón que está a la vista.
			const vivo = $('#p-trashlist li[data-id="' + p.id + '"] button');
			if (!vivo) return;
			vivo.textContent = __("Restore", "dox-pos");
			vivo.removeAttribute("aria-busy");
			vivo.disabled = false;
		};
		row.appendChild(b);
		li.appendChild(row);
		return li;
	}
	// Uno que volvió (con su botón o con "Deshacer"): sale de la lista sin recargarla, con lo ya cargado y el cursor.
	function quitarDePapelera(id, conTeclado) {
		const i = tr.items.findIndex((p) => p.id === id);
		if (tr.cargando === "nueva" || i < 0) { cargarPapelera(); return; }
		tr.seq++; // Un "Ver más" en camino se pidió antes de restaurar: sus cuentas ya no valen.
		tr.cargando = "";
		tr.items.splice(i, 1);
		tr.found--;
		const li = $('#p-trashlist li[data-id="' + id + '"]');
		if (li) {
			const vecina = li.nextElementSibling || li.previousElementSibling;
			// Solo con teclado: con ratón o con "Deshacer", un Espacio o Enter después restauraría otro sin querer.
			const conFoco = conTeclado && (li.contains(document.activeElement) || document.activeElement === document.body);
			li.remove();
			if (conFoco && vecina) vecina.querySelector("button").focus({ preventScroll: true });
		}
		pintarEnlacePapelera(--tr.total);
		if (tr.items.length) { pintarMasPapelera(); return; }
		// Se vació lo cargado: se pide otra vez desde el principio. Si era lo último de una búsqueda, se quita lo escrito.
		if (!tr.next) $("#p-trash-q").value = "";
		const carga = cargarPapelera();
		if (conTeclado) carga.then(enfocarPapelera);
	}

	// Unidades: una casilla por talla y color. Empiezan vacías (0): lo que no se escribe no existe.
	const qKey = (ckey, sid) => ckey + "|" + sid;
	const cantidad = (ckey, sid) => { const v = pr.qty[qKey(ckey, sid)]; return v === undefined ? 0 : v; };
	const columnas = () => (pr.colores.length ? pr.colores : [{ key: "", name: __("Units", "dox-pos"), hex: "" }]);
	const filas = () => { const r = tallasOrdenadas(); return r.length ? r : [{ id: 0, name: __("One size", "dox-pos"), label: "" }]; };
	// Todas las casillas talla × color que hay ahora mismo en el formulario.
	const celdas = () => { const out = []; filas().forEach((r) => columnas().forEach((c) => out.push(qKey(c.key, r.id)))); return out; };
	// Las que salen del total del producto, sin las de tallas o colores que ya se quitaron.
	// Los grupos de tallas que comparten unidades: clave color|talla => grupo (1, 2...). Con un color y un grupo es el
	// total del producto; con varios colores o varios grupos, una bolsa por grupo (includes/pools.php).
	const grupoDe = (k) => pr.grupos[k] || 0;
	const compartidasVivas = () => { const keys = celdas(); return Object.keys(pr.grupos).filter((k) => keys.includes(k) && pr.grupos[k] > 0); };
	const gruposVivos = () => { const out = {}; compartidasVivas().forEach((k) => { out[k] = pr.grupos[k]; }); return out; };
	const pk = (ckey, g) => (g > 1 ? ckey + "#" + g : ckey); // La clave de la bolsa: la columna de color y, del segundo grupo en adelante, "#2"...
	const gruposDe = (ckey, rows) => [...new Set(rows.map((r) => grupoDe(qKey(ckey, r.id))).filter(Boolean))].sort((a, b) => a - b);
	// La talla real de un grupo (la etiqueta de la pieza física): la celda marcada que sigue en ese grupo, o "".
	// Las que se mandan al guardar: todas las marcadas que siguen compartiendo. Un grupo puede traer varias (marcadas
	// antes de la 0.49 por la carga del inventario): se conservan hasta que se elija una en su menú.
	const realesVivas = () => { const keys = celdas(); return [...pr.real].filter((k) => keys.includes(k) && grupoDe(k) > 0); };
	// Una talla que no comparte: si tiene unidades propias las lleva; con 0, no se ofrece.
	const sinCompartir = (ckey, sid) => (cantidad(ckey, sid) > 0 ? __("Own units", "dox-pos") : __("Not offered", "dox-pos"));
	// Las unidades compartidas de cada bolsa viva: {clave: n}.
	const totalesVivos = () => { const out = {}; const rows = filas(); columnas().forEach((c) => gruposDe(c.key, rows).forEach((g) => { out[pk(c.key, g)] = pr.totales[pk(c.key, g)] || 0; })); return out; };
	// Los grupos de una columna van seguidos (1, 2...): si uno se queda vacío, los demás se corren y sus unidades con ellos.
	function ordenarGrupos(ckey) {
		const rows = filas();
		const viejos = gruposDe(ckey, rows);
		if (viejos.every((g, i) => g === i + 1)) return;
		const mapa = {};
		viejos.forEach((g, i) => { mapa[g] = i + 1; });
		const totales = {};
		viejos.forEach((g) => { totales[pk(ckey, mapa[g])] = pr.totales[pk(ckey, g)] || 0; delete pr.totales[pk(ckey, g)]; });
		Object.assign(pr.totales, totales);
		rows.forEach((r) => { const k = qKey(ckey, r.id); if (pr.grupos[k]) pr.grupos[k] = mapa[pr.grupos[k]]; });
	}
	// Cada talla sale del total del producto o lleva las suyas, y se cambia con un toque. Vale al crear y al
	// editar: es como están la mayoría de los productos de una tienda que creció con el tiempo (unas tallas
	// del total, otras con las suyas), y WooCommerce lo permite talla por talla.
	function pintarCantidades() {
		const box = $("#p-qty");
		const keys = celdas();
		Object.keys(pr.grupos).forEach((k) => { if (!keys.includes(k)) delete pr.grupos[k]; });
		const variable = pr.edit ? (pr.edit.type === "variable" || (convirtiendo() && (pr.tallas.length > 0 || pr.colores.length > 0))) : (pr.tallas.length > 0 || pr.colores.length > 0);
		const cols = columnas();
		const rows = filas();
		const multi = cols.length > 1; // Con varios colores, cada color lleva sus propias unidades compartidas (una bolsa por color).
		// Compartir unidades entre tallas (y la talla real) es cosa de tallas: con otras filas (capacidades) no se ofrece,
		// salvo que el producto ya tenga alguna así (se respeta y se puede deshacer).
		const comparte = filaEsTalla() || Object.keys(pr.grupos).some((k) => keys.includes(k) && pr.grupos[k] > 0);
		const pool = (key) => (pr.totales[key] ? miles(pr.totales[key]) : "\u2013");
		let algunas = 0, conGrupos = false;
		// Una tarjeta por color (una sola si el producto no tiene colores): sus tallas en filas, y debajo las unidades que
		// comparten, una caja por grupo. En el teléfono se apilan; en pantalla grande van en rejilla. Nada se desplaza a lo ancho.
		box.innerHTML = cols.map((c) => {
			ordenarGrupos(c.key);
			const gs = gruposDe(c.key, rows);
			const varios = gs.length > 1;
			if (varios) conGrupos = true;
			const comparten = rows.filter((r) => grupoDe(qKey(c.key, r.id)) > 0);
			algunas += comparten.length;
			let h = '<div class="qcard">';
			if (pr.colores.length) h += '<div class="qcard-h"><span class="qcard-n">' + (c.hex ? '<i class="dot" style="background:' + esc(c.hex) + '"></i>' : "") + esc(c.name) + "</span>" + (variable && comparte && rows.length > 1 ? '<label class="qshare qall"><input type="checkbox" data-all="' + esc(c.key) + '"' + (comparten.length === rows.length && !varios ? " checked" : "") + ">" + esc(__("All sizes share", "dox-pos")) + "</label>" : "") + "</div>";
			rows.forEach((r) => {
				const k = qKey(c.key, r.id);
				const g = grupoDe(k);
				let ctrl = "";
				if (variable && comparte) {
					// El menú de cada talla: lleva las suyas, comparte (en el grupo 1, 2...), o abre otro grupo que comparte aparte.
					const lista = gs.length ? gs : [1];
					let opts = '<option value="0"' + (g === 0 ? " selected" : "") + ">" + esc(sinCompartir(c.key, r.id)) + "</option>";
					lista.forEach((x) => { opts += '<option value="' + x + '"' + (g === x ? " selected" : "") + ">" + esc(varios ? sprintf(__("Shares (group %d)", "dox-pos"), x) : __("Shares", "dox-pos")) + "</option>"; });
					if (gs.length) opts += '<option value="new">' + esc(__("Shares, another group", "dox-pos")) + "</option>";
					ctrl = '<select class="qsel" data-k="' + esc(k) + '" aria-label="' + esc(r.name + ", " + c.name) + '">' + opts + "</select>";
				}
				const v = pr.qty[k];
				const esReal = g > 0 && pr.real.has(k) && rows.filter((x) => grupoDe(qKey(c.key, x.id)) === g).length > 1;
				h += '<div class="qrow' + (esReal ? " real" : "") + '"><span class="qsz" title="' + esc(r.name) + '">' + (r.hex ? '<i class="dot" style="background:' + esc(r.hex) + '"></i>' : "") + esc(r.label || r.name) + (esReal ? '<span class="rt">' + esc(__("Actual size", "dox-pos")) + "</span>" : "") + '</span><span class="qcell">' +
					(g ? '<span class="qpool" data-pool="' + esc(pk(c.key, g)) + '" title="' + esc(__("Shared units", "dox-pos")) + '">' + pool(pk(c.key, g)) + "</span>" : '<input inputmode="numeric" placeholder="0" data-c="' + esc(c.key) + '" data-s="' + r.id + '" value="' + (v === undefined ? "" : v) + '" aria-label="' + esc(r.name + ", " + c.name) + '">') +
					ctrl + "</span></div>";
			});
			gs.forEach((x) => {
				const key = pk(c.key, x);
				const n = rows.filter((r) => grupoDe(qKey(c.key, r.id)) === x).length;
				h += '<div class="qpoolbox"><label for="p-junto-' + esc(key) + '">' + esc(varios ? sprintf(__("Shared units · group %d", "dox-pos"), x) : __("Shared units", "dox-pos")) + '</label><input id="p-junto-' + esc(key) + '" data-pool="' + esc(key) + '" inputmode="numeric" placeholder="0" value="' + (pr.totales[key] ? miles(pr.totales[key]) : "") + '"></div>';
				if (n > 1) { // Con dos tallas o más: cuántas prendas llevan la etiqueta de cada talla (las que llevan número son tallas reales).
					h += '<div class="qrealbox' + (rows.some((r) => grupoDe(qKey(c.key, r.id)) === x && pr.real.has(qKey(c.key, r.id))) ? " on" : "") + '" data-c="' + esc(c.key) + '" data-g="' + x + '"><b>' + esc(__("Pieces by actual size", "dox-pos")) + "</b>" +
						rows.filter((r) => grupoDe(qKey(c.key, r.id)) === x).map((r) => {
							const k = qKey(c.key, r.id);
							const val = pr.realQty[k] !== undefined ? pr.realQty[k] : "";
							return '<label class="qrq"><span>' + esc(r.label || r.name) + '</span><input inputmode="numeric" data-rk="' + esc(k) + '" value="' + val + '" placeholder="' + (pr.real.has(k) ? "?" : "0") + '" aria-label="' + esc(sprintf(__("Pieces with the %s tag", "dox-pos"), r.label || r.name)) + '"></label>';
						}).join("") +
						'<p class="qrqmsg" data-msg="' + esc(key) + '"></p></div>';
				}
				h += '<p class="qhint">' + esc(sprintf(_n("%s takes these units.", "%s share these units: when one of them sells, they all go down.", n, "dox-pos"), nombresCompartidas(rows, [c], x))) + "</p>";
			});
			return h + "</div>";
		}).join("");
		// Debajo de las tarjetas: cómo hacer que compartan, o que cada color (y cada grupo) va por su cuenta.
		const hint = $("#p-qty-shared");
		const partes = [];
		if (variable && comparte && keys.length > 1 && !algunas) partes.push(__("Do several sizes sell from the same units? Choose \u201cShares\u201d on each one and write how many there are for all of them.", "dox-pos"));
		if (multi && algunas) partes.push(__("Each colour keeps its own shared units: selling a size only lowers the units of its colour.", "dox-pos"));
		if (conGrupos) partes.push(__("Each group keeps its own units too: selling a size only lowers the units of its group.", "dox-pos"));
		if (multi && algunas && pr.legacy) partes.push(sprintf(__("These sizes used to share one total for every colour (%d). From now on each colour keeps its own: check the numbers before saving.", "dox-pos"), pr.legacyTotal));
		hint.hidden = !partes.length;
		hint.textContent = partes.join(" ");
		box.querySelectorAll("input[data-c][data-s]").forEach((inp) => {
			inp.addEventListener("input", () => {
				pr.qty[qKey(inp.dataset.c, inp.dataset.s)] = uds(inp.value);
				const o = inp.parentNode.querySelector('.qsel option[value="0"]');
				if (o) o.textContent = sinCompartir(inp.dataset.c, inp.dataset.s);
				pintarResumenProducto();
			});
			inp.addEventListener("focus", () => inp.select());
		});
		box.querySelectorAll("input[data-pool]").forEach((inp) => {
			inp.oninput = () => { pr.totales[inp.dataset.pool] = uds(inp.value); box.querySelectorAll('.qpool[data-pool="' + cssEsc(inp.dataset.pool) + '"]').forEach((x) => { x.textContent = pool(inp.dataset.pool); }); box.querySelectorAll(".qrealbox").forEach(avisoReparto); pintarResumenProducto(); };
			inp.onfocus = () => inp.select();
		});
		box.querySelectorAll(".qsel").forEach((sel) => {
			sel.onchange = () => { // Lleva las suyas, comparte en un grupo, o abre otro grupo nuevo.
				const k = sel.dataset.k, ckey = k.slice(0, k.lastIndexOf("|"));
				pr.real.delete(k); // La talla que cambia de sitio deja de ser la real de su grupo.
				if (sel.value === "new") pr.grupos[k] = Math.max(0, ...gruposDe(ckey, rows)) + 1;
				else if (sel.value === "0") delete pr.grupos[k];
				else pr.grupos[k] = +sel.value;
				pintarCantidades();
				pintarResumenProducto();
			};
		});
		// Las prendas por talla real: una talla con número es real; vaciarla o poner 0 le quita la marca.
		box.querySelectorAll(".qrq input").forEach((inp) => {
			inp.onfocus = () => inp.select();
			inp.oninput = () => {
				const k = inp.dataset.rk, raw = inp.value.trim();
				if (raw === "" || uds(raw) < 1) { pr.real.delete(k); delete pr.realQty[k]; } else { pr.real.add(k); pr.realQty[k] = uds(raw); }
				const qb = inp.closest(".qrealbox");
				qb.classList.toggle("on", !!qb.querySelector("input[data-rk]") && [...qb.querySelectorAll("input[data-rk]")].some((x) => pr.real.has(x.dataset.rk)));
				avisoReparto(qb);
			};
		});
		box.querySelectorAll(".qrealbox").forEach(avisoReparto);
		box.querySelectorAll(".qshare input[data-all]").forEach((cb) => {
			const cnt = rows.filter((r) => grupoDe(qKey(cb.dataset.all, r.id)) > 0).length;
			cb.indeterminate = cnt > 0 && (cnt < rows.length || gruposDe(cb.dataset.all, rows).length > 1); // Unas sí y otras no, o varios grupos: a medias.
			cb.onchange = () => { // Todas las tallas de ese color comparten en un solo grupo, o ninguna.
				rows.forEach((r) => { const k = qKey(cb.dataset.all, r.id); if (cb.checked) pr.grupos[k] = 1; else delete pr.grupos[k]; });
				pintarCantidades();
				pintarResumenProducto();
			};
		});
	}
	// Cuántos grupos con dos tallas reales o más están sin repartir o no cuadran.
	function repartoPendiente() {
		let n = 0;
		const rows = filas();
		columnas().forEach((c) => gruposDe(c.key, rows).forEach((g) => {
			const reales = rows.map((r) => qKey(c.key, r.id)).filter((k) => grupoDe(k) === g && pr.real.has(k));
			if (reales.length < 2) return;
			const suma = reales.reduce((a, k) => a + (pr.realQty[k] || 0), 0);
			if (reales.some((k) => pr.realQty[k] === undefined) || suma !== (pr.totales[pk(c.key, g)] || 0)) n++;
		}));
		return n;
	}
	// Debajo de las prendas por talla real: si suman lo que tiene el grupo, si no cuadra o si falta repartir.
	function avisoReparto(qb) {
		const p = qb.querySelector(".qrqmsg");
		const ins = [...qb.querySelectorAll("input[data-rk]")];
		const reales = ins.filter((x) => pr.real.has(x.dataset.rk));
		const total = pr.totales[pk(qb.dataset.c, +qb.dataset.g)] || 0;
		// Con una sola talla real, sus prendas son las del grupo: la casilla vacía enseña ese total en vez de "?".
		ins.forEach((x) => { x.placeholder = !pr.real.has(x.dataset.rk) ? "0" : reales.length === 1 ? miles(total) || "0" : "?"; });
		p.className = "qrqmsg";
		if (reales.length < 2) { p.textContent = reales.length ? __("A single actual size: all the units are of that size.", "dox-pos") : __("Write how many pieces carry each size on their tag.", "dox-pos"); return; }
		if (reales.some((x) => pr.realQty[x.dataset.rk] === undefined)) { p.classList.add("bad"); p.textContent = __("Not split yet: write how many pieces carry each size on their tag.", "dox-pos"); return; }
		const suma = reales.reduce((a, x) => a + (pr.realQty[x.dataset.rk] || 0), 0);
		if (suma !== total) { p.classList.add("bad"); p.textContent = sprintf(__("They add up to %1$d and the group has %2$d. Check the numbers.", "dox-pos"), suma, total); return; }
		p.classList.add("ok");
		p.textContent = sprintf(__("They add up to %d, the units of the group.", "dox-pos"), suma);
	}
	// Las tallas (y el color, si hay más de uno) que comparten unidades, con nombre: "2-3 años, 3-4 años y 4-5 años".
	function nombresCompartidas(rows, cols, g) {
		const names = [];
		rows.forEach((r) => cols.forEach((c) => { const x = grupoDe(qKey(c.key, r.id)); if (x > 0 && (!g || x === g)) names.push((r.label || r.name) + (cols.length > 1 ? " " + c.name : "")); }));
		const first = names.slice(0, 4);
		const rest = names.length - first.length;
		if (rest > 0) return first.join(", ") + " " + sprintf(__("and %d more", "dox-pos"), rest);
		if (first.length < 2) return first.join("");
		return sprintf(__("%1$s and %2$s", "dox-pos"), first.slice(0, -1).join(", "), first[first.length - 1]);
	}
	function unidadesTotales() {
		// Las unidades de cada bolsa (por color y grupo), una vez; más lo que lleve cada talla suya.
		let u = 0;
		const rows = filas();
		columnas().forEach((c) => {
			rows.forEach((r) => { if (!grupoDe(qKey(c.key, r.id))) u += cantidad(c.key, r.id); });
			gruposDe(c.key, rows).forEach((g) => { u += pr.totales[pk(c.key, g)] || 0; });
		});
		return u;
	}

	// Qué falta, y en qué campo. El aviso se queda debajo del campo hasta que se arregla.
	function problemaProducto() {
		if (!$("#p-nom").value.trim()) return { msg: __("Give the product a name.", "dox-pos"), sel: "#p-nom" };
		if (!pr.cats.length) return { msg: __("Choose a category.", "dox-pos"), sel: "#p-cats" };
		if (numB($("#p-precio").value) <= 0 && !(pr.edit && pr.edit.price === "")) return { msg: __("Set a price.", "dox-pos"), sel: "#p-precio" }; // Editando un producto con precios distintos por talla, vacío = no tocarlos.
		const oferta = ofertaForm();
		if (oferta > 0) {
			const regRef = numB($("#p-precio").value) || (pr.edit && pr.edit.price === "" ? Number(pr.edit.price_min) || 0 : 0);
			if (!(regRef > 0) || oferta >= regRef) return { msg: __("The sale price must be lower than the regular price.", "dox-pos"), sel: "#p-oferta" };
		}
		if (!pr.edit && pr.form && pr.form.sku_format !== "none" && !$("#p-sku").value.trim()) return { msg: __("The SKU is missing.", "dox-pos"), sel: "#p-sku" };
		if (!pr.edit && pr.skuOk === false) return { msg: __("That SKU is already taken.", "dox-pos"), sel: "#p-sku" };
		// Las tres medidas o ninguna. Al editar solo se exige si se tocó alguna (un producto que llegó de WooCommerce con dos
		// medidas deja cambiar el nombre), y una medida que varía entre las tallas cuenta como puesta aunque salga vacía.
		const paq = paqueteForm(), varian = (pr.edit && pr.edit.package && pr.edit.package.mixed_fields) || [];
		const DIM = [["length", "#p-largo"], ["width", "#p-ancho"], ["height", "#p-alto"]];
		const escritas = DIM.filter((c) => paq[c[0]]).length; // Sin ninguna escrita no hay nada que pedir (también si se vaciaron para dejarlo sin medidas).
		const faltan = DIM.filter((c) => !paq[c[0]] && !varian.includes(c[0])).map((c) => c[1]); // La que varía entre las tallas no falta: vacía se queda como está.
		const medidasTocadas = !pr.edit || DIM.some((c) => c[0] in paqueteCambios());
		if (medidasTocadas && escritas > 0 && faltan.length) {
			// Faltan medidas: se marcan las que faltan y el aviso va debajo de las cuatro casillas, a todo el ancho.
			return { msg: __("Enter the three measures (length, width and height), or leave them empty.", "dox-pos"), sel: faltan[0], malos: faltan, bajo: "#g-paquete .pack" };
		}
		if (pr.fotos.some((f) => f.estado === "error")) return { msg: __("A photo could not be uploaded: tap it to try again, or remove it.", "dox-pos"), sel: "#p-fotos" };
		if (pr.fotos.some((f) => f.estado !== "ok")) return { msg: __("Wait for the photos to finish uploading.", "dox-pos"), sel: "#p-fotos" };
		return null;
	}
	function señalar(p) {
		limpiarSeñales();
		const el = $(p.sel);
		const cont = el.closest(".field") || el.closest(".grp") || el;
		cont.classList.add("bad");
		(p.malos || []).forEach((q) => { const f = $(q) && $(q).closest(".field"); if (f) f.classList.add("bad"); }); // Varios campos a la vez (las medidas que faltan).
		const e = document.createElement("p");
		e.className = "ferr";
		e.setAttribute("role", "alert");
		e.textContent = p.msg;
		if (p.bajo && $(p.bajo)) $(p.bajo).insertAdjacentElement("afterend", e); // El aviso es de varios campos: va debajo del bloque, no dentro de uno.
		else if (cont.classList.contains("field")) cont.appendChild(e);
		else { const h = cont.querySelector("h4"); if (h) h.insertAdjacentElement("afterend", e); else cont.prepend(e); }
		cont.scrollIntoView({ block: "center", behavior: "smooth" });
		if (el.matches("input, textarea")) setTimeout(() => el.focus({ preventScroll: true }), 250);
	}
	function limpiarSeñales() {
		document.querySelectorAll("#p-form .bad").forEach((x) => x.classList.remove("bad"));
		document.querySelectorAll("#p-form .ferr").forEach((x) => x.remove());
	}
	// Los añadidos dicen si el formulario tiene algo suyo escrito: productoTocado, con x.tocado en true.
	const formularioTocado = () => { const x = { tocado: false }; emit("productoTocado", x); return x.tocado || formularioNucleoTocado(); };
	const formularioNucleoTocado = () => !!($("#p-nom").value.trim() || pr.cats.length || pr.fotos.length || $("#p-desc").value.trim() || ($("#p-corta") && $("#p-corta").value.trim()) || numB($("#p-precio").value) || ofertaForm() || costoForm() || !paqueteVacio(paqueteForm()));
	function pintarResumenProducto() {
		const nt = pr.tallas.length, nc = pr.colores.length, u = unidadesTotales();
		const vars = (nt || 1) * (nc || 1);
		// Tallas y colores: "(3 tallas × 2 colores)"; otras opciones con su nombre: "(Capacidad: 3 × 2 colores)".
		const parteFila = filaEsTalla() ? sprintf(_n("%d size", "%d sizes", nt, "dox-pos"), nt) : titFila() + ": " + nt;
		const parteCol = colEsColor() ? sprintf(_n("%d color", "%d colors", nc, "dox-pos"), nc) : titCol() + ": " + nc;
		const detalle = parteFila + " × " + parteCol;
		let que = (nt || nc)
			? sprintf(_n("%d variation", "%d variations", vars, "dox-pos"), vars) + (nt && nc ? " (" + detalle + ")" : "")
			: __("One-size product", "dox-pos");
		if (pr.edit && pr.edit.type !== "variable" && !(convirtiendo() && (pr.tallas.length > 0 || pr.colores.length > 0))) que = __("One-size product", "dox-pos");
		const precio = numB($("#p-precio").value), oferta = ofertaForm();
		const regMin = pr.edit && pr.edit.price === "" ? Number(pr.edit.price_min) || 0 : 0;
		const ofertaOk = oferta > 0 && ((precio > 0 && oferta < precio) || (precio <= 0 && regMin > 0 && oferta < regMin));
		const efectivo = ofertaOk ? oferta : precio;
		const txtPrecio = ofertaOk && precio > 0
			? '<s style="opacity:.6;font-weight:400">' + esc(dineroB(precio)) + "</s> " + esc(dineroB(oferta))
			: (ofertaOk && regMin > 0
				? esc(dineroB(oferta))
				: (precio > 0 ? esc(dineroB(precio)) : (pr.edit && pr.edit.price === "" ? esc(sprintf(__("from %1$s to %2$s", "dox-pos"), dineroB(pr.edit.price_min), dineroB(pr.edit.price_max))) : esc(dineroB(0)))));
		const costo = costoForm();
		const txtCosto = costo > 0 ? dineroB(costo) + (efectivo > 0 ? " · " + sprintf(__("leaves %1$s (%2$d %%)", "dox-pos"), dineroB(efectivo - costo), Math.round((efectivo - costo) / efectivo * 100)) : "") : (pr.edit && pr.edit.cost === "" ? sprintf(__("from %1$s to %2$s", "dox-pos"), dineroB(pr.edit.cost_min), dineroB(pr.edit.cost_max)) : "");
		$("#p-sum").innerHTML = "<div><span>" + esc(que) + "</span><span>" + esc(sprintf(_n("%d unit", "%d units", u, "dox-pos"), u)) + "</span></div>" +
			(cfg.costs && txtCosto ? "<div><span>" + esc(__("Cost", "dox-pos")) + "</span><span>" + esc(txtCosto) + "</span></div>" : "") +
			'<div class="tot"><span>' + esc(__("Price", "dox-pos")) + "</span><span>" + txtPrecio + "</span></div>";
		pintarMargen();
		$("#p-crear").textContent = pr.edit ? __("Save changes", "dox-pos") : __("Review and create", "dox-pos");
		$("#p-crear").disabled = pr.creando;
		$("#p-vaciar").hidden = !!pr.edit || !formularioTocado();
		limpiarSeñales();
		programarBorrador();
	}

	// El repaso: todo lo que se va a crear, en una ventana, con sus avisos (sin foto, sin unidades, un
	// precio raro, un nombre que ya existe, tallas que marcó la categoría). Se crea desde ahí.
	function modalRevisar() {
		return new Promise((resolve) => {
			const form = pr.form || {};
			const cats = (form.categories || []).filter((c) => pr.cats.includes(c.id)).map((c) => c.name);
			const rows = filas(), cols = columnas();
			const u = unidadesTotales();
			const precio = numB($("#p-precio").value), oferta = ofertaForm();
			const precioEf = oferta > 0 && oferta < precio ? oferta : precio;
			const fotosOk = pr.fotos.filter((f) => f.estado === "ok");
			const avisos = [];
			if (!fotosOk.length) avisos.push(__("No photo: it will show a gray box in the store.", "dox-pos"));
			if (!u) avisos.push(__("No units: it will show as out of stock.", "dox-pos"));
			const pr0 = form.price_range || [0, 0];
			if (pr0[0] > 0 && (precio < pr0[0] / 2 || precio > pr0[1] * 2)) avisos.push(sprintf(__("The price is outside what is usual: in the store it goes from %1$s to %2$s. Check the zeros.", "dox-pos"), dineroBase(pr0[0]), dineroBase(pr0[1])));
			if (pr.dup) avisos.push(sprintf(__("There is already a product called %s.", "dox-pos"), pr.dup.name + (pr.dup.sku ? " (" + pr.dup.sku + ")" : "")));
			if (cfg.costs && costoForm() > precioEf) avisos.push(__("The cost is higher than the price: it would sell at a loss.", "dox-pos"));
			const paq = paqueteForm();
			if (form.weight_matters && !paq.weight) avisos.push(__("No weight: the shipping by weight will charge it as if it weighed nothing.", "dox-pos"));
			const rp = repartoPendiente(); // Avisa, no frena: se puede guardar y repartir después.
			if (rp) avisos.push(sprintf(_n("%d group of shared sizes is not split by actual size, or does not add up: the register will not know which piece leaves.", "%d groups of shared sizes are not split by actual size, or do not add up: the register will not know which piece leaves.", rp, "dox-pos"), rp));
			if (pr.tallas.length > 1 && !pr.tallasTocadas) avisos.push(filaEsTalla() ? sprintf(__("The category marked all %d sizes. If the product does not come in all of them, go back and remove the extra ones.", "dox-pos"), pr.tallas.length) : sprintf(__("The category marked %1$d values of %2$s. If the product does not come in all of them, go back and remove the extra ones.", "dox-pos"), pr.tallas.length, titFila()));
			let tabla = "";
			const vivas = new Set(compartidasVivas());
			if (pr.tallas.length || pr.colores.length) {
				// Cada bolsa: "Coral (grupo 2): 3 unidades compartidas entre 2 tallas".
				const bolsas = [];
				cols.forEach((c) => { const gs = gruposDe(c.key, rows); gs.forEach((g) => { const n = rows.filter((r) => grupoDe(qKey(c.key, r.id)) === g).length, tot = pr.totales[pk(c.key, g)] || 0; const quien = (cols.length > 1 ? c.name : "") + (gs.length > 1 ? (cols.length > 1 ? " " : "") + sprintf(__("(group %d)", "dox-pos"), g) : ""); bolsas.push(esc((quien ? quien + ": " : "") + sprintf(_n("%1$d shared unit between %2$d sizes", "%1$d shared units between %2$d sizes", tot, "dox-pos"), tot, n))); }); });
				if (bolsas.length) tabla = ' <span class="sub">' + bolsas.join(" · ") + "</span>";
				tabla += '<table class="revt"><thead><tr><th></th>' + cols.map((c) => "<th>" + esc(c.name) + "</th>").join("") + "</tr></thead><tbody>" +
					rows.map((r) => "<tr><th>" + esc(r.label || r.name) + "</th>" + cols.map((c) => { const k = qKey(c.key, r.id); return vivas.has(k) ? '<td class="zero">' + esc(gruposDe(c.key, rows).length > 1 ? sprintf(__("shared (group %d)", "dox-pos"), grupoDe(k)) : __("shared", "dox-pos")) + "</td>" : '<td class="' + (cantidad(c.key, r.id) ? "" : "zero") + '">' + cantidad(c.key, r.id) + "</td>"; }).join("") + "</tr>").join("") + "</tbody></table>";
			}
			const li = (k, v) => "<div><dt>" + k + "</dt><dd>" + v + "</dd></div>";
			modal("<h3>" + esc(__("Check before creating", "dox-pos")) + '</h3><dl class="rev">' +
				li(esc(__("Name", "dox-pos")), esc($("#p-nom").value.trim())) +
				li(esc(__("SKU", "dox-pos")), esc($("#p-sku").value.trim() || __("no SKU", "dox-pos"))) +
				li(esc(__("Price", "dox-pos")), dineroB(precio)) +
				(oferta > 0 ? li(esc(__("Sale price", "dox-pos")), dineroB(oferta)) : "") +
				(cfg.costs ? li(esc(__("Cost", "dox-pos")), costoForm() ? dineroB(costoForm()) + " · " + esc(sprintf(__("leaves %s per unit", "dox-pos"), dineroB(precioEf - costoForm()))) : esc(__("No cost", "dox-pos"))) : "") +
				li(esc(__("Category", "dox-pos")), esc(cats.join(", "))) +
				(pr.colores.length ? li(esc(titCol()), esc(pr.colores.map((c) => c.name).join(", "))) : "") +
				li(esc(__("Units", "dox-pos")), esc(sprintf(_n("%d unit", "%d units", u, "dox-pos"), u)) + tabla) +
				li(esc(__("Package", "dox-pos")), esc(paqueteVacio(paq) ? __("No weight or size", "dox-pos") : paqueteTexto(paq))) +
				li(esc(__("Photos", "dox-pos")), fotosOk.length ? esc(sprintf(_n("%d photo", "%d photos", fotosOk.length, "dox-pos"), fotosOk.length)) : esc(__("No photo", "dox-pos"))) +
				li(esc(__("Store", "dox-pos")), esc($("#p-pub").checked ? __("It is published now", "dox-pos") : __("It stays hidden", "dox-pos"))) +
				"</dl>" +
				(avisos.length ? '<ul class="revwarn">' + avisos.map((a) => "<li>" + esc(a) + "</li>").join("") + "</ul>" : "") +
				'<div class="mbtn stick">' + (fotosOk.length
					? '<button type="button" class="go" id="m-ok">' + esc(__("Create product", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back to review", "dox-pos")) + "</button>"
					: '<button type="button" class="go" id="m-foto">' + esc(__("Add a photo", "dox-pos")) + '</button><button type="button" class="go alt" id="m-ok">' + esc(__("Create without a photo", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Back", "dox-pos")) + "</button>") + "</div>");
			pendiente = resolve;
			$("#m-ok").onclick = () => cerrarModal(true);
			$("#m-no").onclick = () => cerrarModal(false);
			const f = $("#m-foto");
			if (f) f.onclick = () => { cerrarModal(false); $("#p-file").click(); };
		});
	}
	async function crearProducto() {
		if (pr.creando) return;
		const p = problemaProducto();
		if (p) { señalar(p); return; } // El aviso va en el campo; un aviso flotante encima del botón solo estorbaría el siguiente toque.
		if (sinRed()) { toast(__("Creating a product needs a connection.", "dox-pos")); return; }
		if (!pr.edit) {
			if (!(await modalRevisar())) return;
		} else {
			// Añadirle la opción que no tenía reescribe sus variaciones de hoy: se dice a cuál pasan sus unidades antes de guardar.
			const toma = pr.adopt.color ? (pr.colores.find((c) => c.key === pr.adopt.color) || {}).name : pr.adopt.size ? (tallasDisponibles().find((t) => t.id === pr.adopt.size) || {}).name : "";
			if (toma && !(await preguntar(sprintf(__("The units it already has go to %s. Adding this option can only be undone in WooCommerce. Save the changes?", "dox-pos"), toma), __("Yes, save it", "dox-pos"), __("No", "dox-pos")))) return;
			const convierte = convirtiendo() && (pr.tallas.length > 0 || pr.colores.length > 0);
			if (convierte) {
				let totalNuevo = 0;
				const gVivos = gruposVivos();
				const tVivos = totalesVivos();
				Object.values(tVivos).forEach((n) => { totalNuevo += uds(n); });
				columnas().forEach((c) => { filas().forEach((r) => { if (!gVivos[qKey(c.key, r.id)]) totalNuevo += cantidad(c.key, r.id); }); });
				const antes = Math.max(0, uds0(pr.edit.units));
				const msgConv = antes > 0 && totalNuevo === 0
					? sprintf(_n("This product had %d unit and the new sizes or colors are all at 0. Convert it to variable with 0 units?", "This product had %d units and the new sizes or colors are all at 0. Convert it to variable with 0 units?", antes, "dox-pos"), antes)
					: antes > 0 && totalNuevo < antes
						? sprintf(__("This product had %1$d units and you placed %2$d (%3$d will leave inventory). Convert it to variable?", "dox-pos"), antes, totalNuevo, antes - totalNuevo)
						: sprintf(_n("This product will change from one-size to variable (%d unit total). It keeps its photos, SKU, price and sales history. Save the changes?", "This product will change from one-size to variable (%d units total). It keeps its photos, SKU, price and sales history. Save the changes?", totalNuevo, "dox-pos"), totalNuevo);
				if (!(await preguntar(msgConv, __("Yes, convert and save", "dox-pos"), __("No", "dox-pos")))) return;
			}
			if (!pr.fotos.length && !(await preguntar(__("The product will have no photo. Save it like that?", "dox-pos"), __("Yes, save it", "dox-pos"), __("No", "dox-pos")))) return;
		}
		pr.creando = true;
		pintarResumenProducto();
		const soltar = ocupar($("#p-crear"), pr.edit ? __("Saving\u2026", "dox-pos") : __("Creating\u2026", "dox-pos"));
		const rows = tallasOrdenadas();
		const esEdicion = !!(pr.edit && !convirtiendo());
		const gVivos = gruposVivos();
		const tVivos = totalesVivos();
		const qty = {};
		const qtyBase = {};
		columnas().forEach((c) => {
			filas().forEach((r) => {
				const k = qKey(c.key, r.id);
				const v = cantidad(c.key, r.id);
				if (!esEdicion) {
					if (!qty[c.key]) qty[c.key] = {};
					qty[c.key][r.id] = v;
					return;
				}
				const existia = pr.qty0 && Object.prototype.hasOwnProperty.call(pr.qty0, k);
				const eraComp = !!(pr.grupos0 && pr.grupos0[k]);
				const esComp = !!gVivos[k];
				const disp0 = existia ? Math.max(0, pr.qty0[k]) : 0;
				const cambio = !existia || (eraComp && !esComp) || v !== disp0;
				if (cambio) {
					if (!qty[c.key]) qty[c.key] = {};
					qty[c.key][r.id] = v;
					if (existia && !eraComp && !esComp) {
						if (!qtyBase[c.key]) qtyBase[c.key] = {};
						qtyBase[c.key][r.id] = pr.qty0[k];
					}
				}
			});
		});
		const poolStock = {};
		const poolStockBase = {};
		Object.keys(tVivos).forEach((pk) => {
			const v0 = uds0(tVivos[pk]);
			const v = Math.max(0, v0);
			if (!esEdicion || pr.legacy) {
				poolStock[pk] = v;
				// Un solo total para todos los colores: con lo que se vio al abrir, la tienda sabe si alguien lo cambió.
				if (esEdicion && pr.totales0 && Object.prototype.hasOwnProperty.call(pr.totales0, pk)) poolStockBase[pk] = uds0(pr.totales0[pk]);
				return;
			}
			const existia = pr.totales0 && Object.prototype.hasOwnProperty.call(pr.totales0, pk);
			const base0 = existia ? uds0(pr.totales0[pk]) : 0;
			if (!existia || v0 !== base0) {
				poolStock[pk] = v;
				if (existia) poolStockBase[pk] = base0;
			}
		});
		const rVivas = realesVivas();
		const realQtyPayload = {};
		rVivas.forEach((k) => {
			if (pr.realQty[k] === undefined) return;
			if (!esEdicion || !pr.realQty0 || pr.realQty[k] !== pr.realQty0[k] || !(pr.real0 && pr.real0.has(k))) {
				realQtyPayload[k] = pr.realQty[k];
			}
		});
		const payload = {
			ref: uuid(),
			name: $("#p-nom").value.trim(),
			price: precioPayload(),
			sale_price: ofertaPayload(),
			cost: costoPayload(),
			package: paquetePayload(),
			sku: $("#p-sku").value.trim(),
			categories: pr.cats.slice(),
			description: $("#p-desc").value.trim(),
			short: $("#p-corta") ? $("#p-corta").value.trim() : undefined,
			publish: $("#p-pub").checked,
			sizes: rows.map((t) => t.id),
			size_attr: ejes().row,  // El atributo de las filas (pa_talla-calzado en un zapato, pa_capacidad en un termo)...
			color_attr: ejes().col, // ...y el de las columnas (pa_color, pa_material).
			colors: pr.colores.map((c) => ({ key: c.key, id: c.id, name: c.name, hex: c.hex })),
			adopt_size: pr.edit && pr.adopt.size ? pr.adopt.size : undefined,   // Al editar: la opción que se le añade y el valor que
			adopt_color: pr.edit && pr.adopt.color ? pr.adopt.color : undefined, // toman sus variaciones de hoy.
			convert_to_variable: convirtiendo() && (pr.tallas.length > 0 || pr.colores.length > 0) ? true : undefined,
			qty: qty,
			// Al convertir uno simple, el número que tenía: si se vendió mientras se repartía, la tienda avisa.
			qty_base: convirtiendo() && pr.edit.qty && pr.edit.qty[""] && pr.edit.qty[""][0] !== undefined ? uds0(pr.edit.qty[""][0]) : Object.keys(qtyBase).length ? qtyBase : undefined,
			shared_cells: compartidasVivas(), // Las tallas que comparten unidades (clave color|talla)...
			shared_groups: gVivos,            // ...en qué grupo está cada una (1, 2...)...
			pool_stock: poolStock,            // ...y las unidades de cada bolsa editada o nueva...
			pool_stock_base: Object.keys(poolStockBase).length ? poolStockBase : undefined,
			real_cells: rVivas,               // ...y la talla real de cada grupo (la etiqueta de la pieza).
			real_qty: Object.keys(realQtyPayload).length ? realQtyPayload : undefined, // Solo prendas reales modificadas o nuevas.
			images: pr.fotos.filter((f) => f.id).map((f) => ({ id: f.id, color: f.color || "" })),
		};
		const evp = { payload, edicion: !!pr.edit, cancelar: "" };
		emit("productoPayload", evp); // Los añadidos mandan lo suyo (el Pro: i18n, precios por zona). Con evp.cancelar = "texto" no se guarda y se avisa.
		if (evp.cancelar) { toast(evp.cancelar); pr.creando = false; soltar(); pintarResumenProducto(); return; }
		try {
			const eid = pr.edit ? pr.edit.id : 0;
			const espera = { promesas: [], cancelar: "" }; // Los añadidos pueden pedir esperar a algo antes de guardar (el Pro: que "Crear ahora" termine), o cancelar con un aviso.
			emit("productoAntesDeGuardar", espera);
			if (espera.promesas.length) await Promise.all(espera.promesas);
			if (espera.cancelar) { toast(espera.cancelar); pr.creando = false; soltar(); pintarResumenProducto(); return; }
			if ((pr.edit ? pr.edit.id : 0) !== eid) { pr.creando = false; soltar(); pintarResumenProducto(); return; } // Mientras tanto se abrió otro producto: esto no es suyo.
			const d = await post(eid ? "products/" + eid : "products", payload);
			const rp = repartoPendiente(); // Se guarda igual; se avisa.
			// Al editar, "Guardado" con "Listo"; al crear, el de "Crear otro". El aviso del reparto va aparte: antes se
			// comía el else y al editar salían los dos modales (el segundo, con "Crear otro", tapaba al primero).
			if (pr.edit) modalProductoGuardado(d.product, d);
			else { borrarBorrador(); modalProductoCreado(d.product, d); }
			if (rp) toast(sprintf(_n("Saved. %d group of shared sizes is not split by actual size, or does not add up.", "Saved. %d groups of shared sizes are not split by actual size, or do not add up.", rp, "dox-pos"), rp));
			volverDeFicha(false);
			refrescarStock().catch(() => {}); // Inventario y Vender vuelven a pedir lo que enseñan: si no, la fila sigue como antes de guardar.
			api("products/form").then((f) => { pr.form = f; }).catch(() => {}); // Los valores creados con este (Verde menta) salen ya en el siguiente.
		} catch (e) {
			if (e.red) toast(__("No signal. Try again when the connection is back: the photos are already uploaded.", "dox-pos"));
			else if (e.message !== "sesion") toast(e.message);
		}
		pr.creando = false;
		soltar();
		pintarResumenProducto();
	}
	// Lo que los añadidos quieren decir en el aviso de guardado (el Pro: en qué idiomas quedó): productoGuardado, con x.html.
	function avisosGuardado(resp, creado) {
		const x = { respuesta: resp || {}, creado, html: "" };
		emit("productoGuardado", x);
		return x.html;
	}
	function modalProductoCreado(p, resp) {
		const que = p.variations ? sprintf(_n("%d variation", "%d variations", p.variations, "dox-pos"), p.variations) : __("one size", "dox-pos");
		modal("<h3>" + esc(p.name) + '</h3><p class="mp">' + esc(p.status === "publish" ? __("It is already in the store", "dox-pos") : __("Saved hidden, not published", "dox-pos")) + " · " + esc(p.sku || __("no SKU", "dox-pos")) + " · " + esc(que) + " · " + esc(sprintf(_n("%d unit", "%d units", p.units, "dox-pos"), p.units)) + ".</p>" + avisosGuardado(resp, !pr.edit) + '<div class="mbtn"><a class="go" href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(__("View in the store", "dox-pos")) + '</a><button type="button" class="go alt" id="m-dup">' + esc(__("Create similar", "dox-pos")) + '</button><button type="button" class="go alt" id="m-fix">' + esc(__("Fix something", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Create another", "dox-pos")) + "</button></div>");
		$("#m-no").onclick = () => { cerrarModal(); nuevoProducto(); };
		$("#m-fix").onclick = () => { cerrarModal(); editarDesdeLista(p.id); };
		$("#m-dup").onclick = () => { cerrarModal(); duplicarDesdeLista(p.id); };
	}
	function limpiarProducto() {
		pr.fotos.forEach((f) => { if (f.local) { try { URL.revokeObjectURL(f.local); } catch (e) { /* nada */ } } });
		pr.fotos = []; pr.cats = []; pr.colores = []; pr.tallas = []; pr.qty = {};
		pr.manual = false; pr.tallasTocadas = false; pr.skuOk = undefined; pr.grupos = {}; pr.totales = {}; pr.real = new Set(); pr.realQty = {}; pr.legacy = false; pr.legacyTotal = 0;
		pr.qty0 = null; pr.grupos0 = null; pr.totales0 = null; pr.realQty0 = null; pr.real0 = null;
		pr.grupo = null; pr.masColores = false; pr.masTallas = false; pr.dup = null; pr.dupAxes = null; pr.sinTonos = false; // "Ahora no" vale para un producto.
		["#p-nom", "#p-precio", "#p-oferta", "#p-costo", "#p-sku", "#p-desc", "#p-corta", "#p-color-nom", "#p-peso", "#p-largo", "#p-ancho", "#p-alto"].forEach((s) => { const el = $(s); if (el) el.value = ""; });
		if ($("#p-oferta")) $("#p-oferta").placeholder = "0";
		if ($("#p-oferta-hint")) { $("#p-oferta-hint").hidden = true; $("#p-oferta-hint").textContent = ""; }
		pr.paquete0 = null;
		$("#p-pub").checked = true;
		$("#p-nuevocolor").hidden = true;
		$("#p-nuevacat").hidden = true;
		$("#p-nuevatalla").hidden = true;
		$("#p-variabox").hidden = true;
		pr.adopt = { size: 0, color: "" };
		pr.convertir = false;
		$("#p-cat-nom").value = "";
		$("#p-nom-dup").hidden = true;
		estadoSku("", "");
		pr.edit = null;
		$("#p-sku").disabled = false;
		$("#p-editbar").hidden = true;
		$("#p-pub-text").textContent = __("Publish in the store now", "dox-pos");
		$("#p-pub-hint").textContent = __("Off: it is saved but hidden; you publish it later from Products.", "dox-pos");
		emit("productoVaciado", {}); // Los añadidos limpian lo suyo (el Pro: las pestañas de idioma, los precios por zona).
		pintarProducto();
		pintarModo();
		if (pr.modo === "editar") buscarProductos(pr.ppage || 1);
	}

	// El borrador: lo escrito se guarda en el teléfono mientras se rellena y, si la página se recarga
	// (o cae la sesión, o el iPhone descarga la pestaña al ir a buscar una foto), al volver se ofrece
	// seguir con él. Las fotos ya subidas se conservan un día: después la tienda las borra.
	let borradorTimer = null;
	function programarBorrador() {
		if (!hayProducto() || pr.edit || pr.restaurando || !pr.cargado) return;
		clearTimeout(borradorTimer);
		borradorTimer = setTimeout(guardarBorrador, 400);
	}
	function guardarBorrador() {
		if (pr.edit || pr.restaurando) return;
		const bk = borradorKey();
		if (!bk) return;
		const b = {
			ts: Date.now(), nombre: $("#p-nom").value, precio: $("#p-precio").value, oferta: $("#p-oferta") ? $("#p-oferta").value : "", costo: $("#p-costo") ? $("#p-costo").value : "", sku: $("#p-sku").value, manual: pr.manual,
			cats: pr.cats, colores: pr.colores, tallas: pr.tallas, tocadas: pr.tallasTocadas, qty: pr.qty,
			grupos: pr.grupos, totales: pr.totales, real: [...pr.real], realQty: pr.realQty,
			desc: $("#p-desc").value, corta: $("#p-corta") ? $("#p-corta").value : "", pub: $("#p-pub").checked, paquete: paqueteForm(),
			fotos: pr.fotos.filter((f) => f.estado === "ok" && f.id).map((f) => ({ id: f.id, url: f.url, color: f.color, kb: f.kb })),
		};
		emit("productoBorrador", { borrador: b }); // Los añadidos suman lo suyo al borrador.
		try {
			if (!formularioTocado()) { if (!pendiente) localStorage.removeItem(bk); return; }
			localStorage.setItem(bk, JSON.stringify(b));
		} catch (e) { /* sin espacio: se sigue sin borrador */ }
	}
	function leerBorrador() {
		const bk = borradorKey();
		if (!bk) return null;
		try { const b = JSON.parse(localStorage.getItem(bk) || "null"); return b && typeof b === "object" ? b : null; } catch (e) { return null; }
	}
	function borrarBorrador() {
		const bk = borradorKey();
		if (!bk) return;
		try { localStorage.removeItem(bk); } catch (e) { /* nada */ }
	}
	async function ofrecerBorrador() {
		const b = leerBorrador();
		if (!b || pr.edit || pr.modo !== "nuevo" || formularioTocado()) return;
		const que = (b.nombre || "").trim() || __("one with no name yet", "dox-pos");
		const viejo = Date.now() - (b.ts || 0) > 20 * 3600 * 1000;
		if (await preguntar(sprintf(__("You have a product half done: %s. Carry on with it?", "dox-pos"), que), __("Carry on", "dox-pos"), __("Start over", "dox-pos"))) restaurarBorrador(b, viejo);
		else borrarBorrador();
	}
	function restaurarBorrador(b, sinFotos) {
		pr.restaurando = true;
		$("#p-nom").value = b.nombre || "";
		$("#p-precio").value = b.precio || "";
		if ($("#p-oferta")) $("#p-oferta").value = b.oferta || "";
		if ($("#p-costo")) $("#p-costo").value = b.costo || "";
		$("#p-sku").value = b.sku || "";
		$("#p-desc").value = b.desc || "";
		if ($("#p-corta")) $("#p-corta").value = b.corta || "";
		emit("productoBorradorRestaurado", { borrador: b });
		$("#p-pub").checked = b.pub !== false;
		ponerPaquete(b.paquete || null);
		pr.manual = !!b.manual;
		pr.cats = (b.cats || []).slice();
		pr.colores = (b.colores || []).slice();
		pr.tallas = (b.tallas || []).slice();
		pr.tallasTocadas = !!b.tocadas;
		pr.qty = Object.assign({}, b.qty || {});
		pr.grupos = Object.assign({}, b.grupos || {});
		pr.totales = Object.assign({}, b.totales || {});
		pr.real = new Set(Array.isArray(b.real) ? b.real : []);
		pr.realQty = Object.assign({}, b.realQty || {});
		pr.fotos = sinFotos ? [] : (b.fotos || []).map((f) => ({ uid: ++uidN, file: null, ext: "", estado: "ok", url: f.url, local: "", id: f.id, color: f.color || "", kb: f.kb || 0, error: "" }));
		pr.grupo = null;
		if (pr.form) ajustarAEjes(); // La categoría pudo cambiar de opciones desde que se guardó el borrador.
		formatearPrecio();
		if ($("#p-sku").value) { pr.skuOk = undefined; comprobarCodigo(); } // Se vuelve a comprobar por si alguien usó ese código.
		pintarProducto();
		comprobarNombre();
		pr.restaurando = false;
		if (sinFotos && b.fotos && b.fotos.length) toast(__("The photos of that draft were already deleted because of the time passed: upload them again.", "dox-pos"));
	}
	function vaciarProducto() {
		confirmar(__("Start over? What you typed is erased.", "dox-pos"), () => {
			const fotos = pr.fotos.filter((f) => f.id && !f.existing);
			fotos.forEach((f) => api("products/image/" + f.id, { method: "DELETE" }).catch(() => {}));
			borrarBorrador();
			limpiarProducto();
		});
	}

	// ---------- editar un producto que ya existe ----------
	// El mismo formulario: se busca el producto, se carga y el botón pasa a "Guardar cambios". El código
	// y las tallas y colores que ya tiene quedan fijos (quitarlos sería borrar variaciones con historial).
	// Productos es una lista: arriba "Nuevo producto", y cada producto se abre en su ficha con una flecha
	// para volver (a la lista, o a la pestaña desde la que se abrió).
	function pintarModo() {
		const lista = pr.modo === "editar" && !pr.edit;
		$("#p-cab").hidden = !lista;
		$("#p-fcab").hidden = lista;
		if (!lista) pr.papelera = false;
		$("#p-buscar").hidden = !lista;
		if ($("#p-listgrp")) $("#p-listgrp").hidden = pr.papelera; // La lista de productos o la de la papelera, no las dos.
		if ($("#p-trashview")) $("#p-trashview").hidden = !pr.papelera;
		if ($("#p-trashbox")) $("#p-trashbox").hidden = !pr.edit; // "Mover a la papelera": solo en la ficha de uno que ya existe.
		$("#p-form").hidden = lista;
		$("#p-foot").hidden = lista;
		$("#p-newbar").hidden = pr.modo === "editar";
		const t = pr.desde && document.querySelector('#tabs button[data-t="' + pr.desde + '"]');
		$("#p-atras-txt").textContent = t ? nombrePestaña(t) : __("Products", "dox-pos");
		$("#p-ftit").textContent = pr.edit ? pr.edit.name : (lista ? "" : __("New product", "dox-pos"));
	}
	// El nombre de una pestaña sin su contador (Pedidos · 3).
	function nombrePestaña(b) {
		const c = b.cloneNode(true);
		c.querySelectorAll("span").forEach((x) => x.remove());
		return c.textContent.trim();
	}
	function nuevoProducto() {
		pr.modo = "nuevo";
		pr.desde = null;
		if (pr.edit) limpiarProducto(); else pintarModo();
		$("#t-producto .scroll").scrollTop = 0;
		ofrecerBorrador();
	}
	// Cómo está la ficha ahora: si al salir no es igual que al abrirla, hay cambios sin guardar.
	// Lo que los añadidos meten en la huella del formulario (el Pro: los textos de cada idioma), para saber si hay cambios sin guardar.
	function huellaExtra() { const x = { extra: [] }; emit("productoHuella", x); return x.extra; }
	function huellaProducto() {
		return JSON.stringify([$("#p-nom").value, $("#p-precio").value, $("#p-oferta") ? $("#p-oferta").value : "", $("#p-costo") ? $("#p-costo").value : "", $("#p-desc").value, $("#p-corta") ? $("#p-corta").value : "", huellaExtra(), $("#p-pub").checked,
			pr.cats, pr.tallas, pr.colores, pr.qty, pr.grupos, pr.totales, [...pr.real].sort(), pr.realQty, paqueteForm(), pr.fotos.map((f) => [f.id, f.color, f.estado])]);
	}
	const fichaConCambios = () => (pr.edit ? huellaProducto() !== pr.huella : pr.modo === "nuevo" && formularioTocado());
	// Volver a la lista (o a donde se vino). Si quedan cambios, se pregunta antes de perderlos.
	async function salirDeFicha() {
		if (fichaConCambios()) {
			const r = await elegir(pr.edit ? __("You have unsaved changes", "dox-pos") : __("Leave the new product?", "dox-pos"),
				pr.edit ? __("If you leave now, the changes you made to this product are lost.", "dox-pos") : __("What you typed stays on this phone: when you tap New product again you can carry on with it.", "dox-pos"),
				pr.edit ? [[__("Save changes", "dox-pos"), ""], [__("Discard changes", "dox-pos"), "alt peligro"], [__("Keep editing", "dox-pos"), "alt"]]
					: [[__("Keep it for later", "dox-pos"), ""], [__("Discard it", "dox-pos"), "alt peligro"], [__("Keep editing", "dox-pos"), "alt"]]);
			if (r === 2 || r < 0) return;
			if (r === 0 && pr.edit) { await crearProducto(); return; } // Al guardarse, la ficha ya vuelve sola.
			if (r === 1 && !pr.edit) {
				pr.fotos.filter((f) => f.id && !f.existing).forEach((f) => api("products/image/" + f.id, { method: "DELETE" }).catch(() => {}));
				borrarBorrador();
			}
			if (r === 0 && !pr.edit) guardarBorrador(); // Se queda en el teléfono para la próxima vez.
		}
		volverDeFicha(!pr.edit && pr.modo === "nuevo");
	}
	function volverDeFicha(guardarlo) {
		const d = pr.desde;
		pr.desde = null;
		pr.modo = "editar";
		limpiarProducto();
		if (guardarlo) clearTimeout(borradorTimer); // Que limpiar el formulario no borre el borrador que se quiso guardar.
		if (d) { const t = document.querySelector('#tabs button[data-t="' + d + '"]'); if (t) t.click(); }
	}
	// La lista sale sola, por orden alfabético y en páginas de 20; con algo escrito, se filtra.
	let pqTimer = null, pqReq = 0;
	function programarBusquedaProducto() {
		clearTimeout(pqTimer);
		pqTimer = setTimeout(() => buscarProductos(1), 300);
	}
	async function buscarProductos(page) {
		const q = $("#p-q").value.trim();
		const n = ++pqReq;
		pr.ppage = page;
		if (!$("#p-res").children.length) $("#p-res").innerHTML = vacio(__("Searching\u2026", "dox-pos"));
		try {
			const d = await api("products/find?q=" + encodeURIComponent(q) + "&page=" + page);
			if (n !== pqReq) return;
			pintarBusquedaProductos(d.items || [], d);
		} catch (e) { if (e.message !== "sesion") toast(e.message); }
	}
	function pintarBusquedaProductos(items, d) {
		const ul = $("#p-res");
		ul.innerHTML = "";
		const pager = $("#p-pager");
		const total = d ? d.total : items.length, page = d ? d.page : 1, pages = d ? d.pages : 1;
		if (d && d.trashed !== undefined) pintarEnlacePapelera(d.trashed);
		pager.hidden = !total || pages <= 1;
		if (!pager.hidden) {
			const desde = (page - 1) * 20 + 1, hasta = Math.min(total, page * 20);
			$("#p-pager-txt").textContent = sprintf(__("%1$s-%2$s of %3$s", "dox-pos"), desde, hasta, total);
			$("#p-prev").disabled = page <= 1;
			$("#p-next").disabled = page >= pages;
			$("#p-prev").onclick = () => { buscarProductos(page - 1); $("#t-producto .scroll").scrollTop = 0; };
			$("#p-next").onclick = () => { buscarProductos(page + 1); $("#t-producto .scroll").scrollTop = 0; };
		}
		if (!items.length) { ul.innerHTML = vacio($("#p-q").value.trim() ? __("Nothing matches. Try one word or the SKU.", "dox-pos") : __("The store has no products.", "dox-pos")); return; }
		items.forEach((p) => {
			const li = document.createElement("li");
			const b = document.createElement("button");
			b.type = "button";
			b.className = "prod";
			const estado = p.status === "publish" ? "" : '<i class="oculto">' + (p.hidden ? __("Hidden", "dox-pos") : __("Draft", "dox-pos")) + "</i>";
			const que = p.type === "variable" ? sprintf(_n("%d variation", "%d variations", p.variations, "dox-pos"), p.variations) : __("one size", "dox-pos");
			b.innerHTML = '<span class="n">' + esc(p.name) + "<i>" + esc(p.sku || __("no SKU", "dox-pos")) + " · " + esc(que) + "</i>" + estado + marcaIdioma(p) + "</span>" + '<span class="p">' + dinero(p.price) + "</span>";
			b.prepend(miniatura(p));
			b.onclick = () => cargarProducto(p.id);
			li.appendChild(b);
			ul.appendChild(li);
		});
	}
	// Lee un producto para editarlo o duplicarlo; si tiene atributo local convertible, ofrece pasarlo a global.
	async function leerProductoParaFormulario(id) {
		try {
			return await api("products/" + id);
		} catch (e) {
			if (e.code === "dox_pos_local_attr" && e.data && e.data.fixable) {
				const ok = await preguntar(
					e.message + " " + __("Do you want to convert it to the store’s global attribute now so you can edit it here? Photos, SKU and sales history are kept.", "dox-pos"),
					__("Convert and open", "dox-pos"),
					__("Cancel", "dox-pos")
				);
				if (!ok) return null;
				try {
					const d = await post("products/" + id + "/normalize-attributes", {});
					toast(__("Attribute converted. You can edit this product now.", "dox-pos"));
					return d;
				} catch (e2) {
					if (e2.message !== "sesion") toast(e2.message);
					return null;
				}
			}
			if (e.message !== "sesion") toast(e.red ? __("No signal: the product could not be loaded.", "dox-pos") : e.message);
			return null;
		}
	}
	let prodLoadSeq = 0;
	async function cargarProducto(id) {
		const seq = ++prodLoadSeq;
		await abrirProducto();
		if (seq !== prodLoadSeq) return null;
		const d = await leerProductoParaFormulario(id);
		if (seq !== prodLoadSeq) return null;
		if (!d) return false;
		if (pr.edit || pr.fotos.length) limpiarProducto();
		pr.modo = "editar";
		pr.edit = d;
		pr.sinTonos = false;
		pr.adopt = { size: 0, color: "" };
		pr.convertir = false;
		pr.grupos = Object.assign({}, d.shared_groups || {}); // Las tallas que hoy comparten unidades, con su grupo.
		if (!Object.keys(pr.grupos).length) (d.shared_cells || []).forEach((k) => { pr.grupos[k] = 1; });
		pr.totales = Object.assign({}, d.pool_stock || {}); // Las unidades compartidas por columna de color.
		pr.real = new Set((d.real_cells || []).map(String)); // La talla real de cada grupo.
		pr.realQty = {}; // Cuántas prendas hay de cada talla real (0.52.0); las que no vienen están sin repartir.
		Object.entries(d.real_qty || {}).forEach(([k, n]) => { if (n !== null && n !== undefined) pr.realQty[k] = +n; });
		pr.legacy = !!d.legacy_pool; // Varios colores con un solo total: al guardar, cada color lleva el suyo.
		pr.legacyTotal = d.shared === null || d.shared === undefined ? 0 : uds(d.shared);
		pr.cats = (d.categories || []).slice();
		pr.tallas = (d.sizes || []).slice();
		pr.colores = (d.colors || []).map((c) => ({ key: String(c.key), id: c.id, name: c.name, hex: c.hex, img: !!c.img }));
		pr.qty = {};
		pr.qty0 = {};
		Object.keys(d.qty || {}).forEach((ck) => {
			Object.keys(d.qty[ck] || {}).forEach((sid) => {
				const k = qKey(ck, sid);
				const realN = uds0(d.qty[ck][sid]);
				pr.qty[k] = Math.max(0, realN);
				// Instantánea inicial con signo (para no bloquear la edición si una variación estaba en stock negativo por backorder).
				pr.qty0[k] = realN;
			});
		});
		// Instantánea inicial al abrir la ficha: al guardar solo mandamos las cantidades tocadas para no pisar ventas concurrentes.
		pr.grupos0 = Object.assign({}, pr.grupos);
		pr.totales0 = Object.assign({}, pr.totales);
		pr.realQty0 = Object.assign({}, pr.realQty);
		pr.real0 = new Set(pr.real);
		pr.fotos = (d.images || []).map((im) => ({ uid: ++uidN, file: null, ext: "", estado: "ok", url: im.url || "", local: "", id: im.id, color: im.color || "", kb: 0, error: "", existing: true }));
		pr.manual = true; pr.tallasTocadas = true; pr.skuOk = undefined;
		pr.masColores = true; pr.masTallas = true; pr.grupo = null; pr.dup = null;
		$("#p-nom-dup").hidden = true;
		$("#p-nom").value = d.name || "";
		$("#p-precio").value = d.price === "" || d.price === null ? "" : milesB(redondearB(d.price));
		if ($("#p-oferta")) {
			$("#p-oferta").value = d.sale_price === "" || d.sale_price === null || d.sale_price === undefined ? "" : milesB(redondearB(d.sale_price));
			$("#p-oferta").placeholder = d.sale_mixed ? __("Different by size", "dox-pos") : "0";
		}
		if ($("#p-oferta-hint")) {
			const oh = $("#p-oferta-hint");
			if (d.sale_scheduled) {
				oh.textContent = __("This sale price has scheduled dates in WooCommerce: changing the amount keeps those dates; clearing it removes them.", "dox-pos");
				oh.hidden = false;
			} else if (d.sale_mixed) {
				oh.textContent = __("Different sale prices by size. Leave empty to keep them, enter a price for all, or enter 0 to clear them.", "dox-pos");
				oh.hidden = false;
			} else {
				oh.textContent = "";
				oh.hidden = true;
			}
		}
		if ($("#p-costo")) $("#p-costo").value = d.cost === "" || d.cost === null || d.cost === undefined ? "" : milesB(redondearB(d.cost));
		formatearPrecio();
		$("#p-sku").value = d.sku || "";
		$("#p-sku").disabled = true;
		estadoSku(d.sku ? __("The SKU is only changed in WooCommerce.", "dox-pos") : __("No SKU.", "dox-pos"), "");
		$("#p-desc").value = d.description || "";
		if ($("#p-corta")) $("#p-corta").value = d.short || "";
		emit("productoCargado", { datos: d }); // Los añadidos ponen lo suyo antes de tomar la huella (el Pro: i18n).
		pr.paquete0 = d.package || null; // Lo que varía entre las tallas llega vacío (mixed_fields): si se deja así, no se manda y no se toca.
		ponerPaquete(pr.paquete0);
		$("#p-pub").checked = d.status === "publish";
		$("#p-pub-text").textContent = __("Published in the store", "dox-pos");
		$("#p-pub-hint").textContent = __("Off: it stays hidden, not shown and not sold.", "dox-pos");
		const que = d.type === "variable" ? sprintf(_n("%d variation", "%d variations", d.variations, "dox-pos"), d.variations) : __("one size", "dox-pos");
		$("#p-edit-title").textContent = sprintf(__("Editing %1$s%2$s (%3$s)", "dox-pos"), d.sku ? d.sku + " · " : "", d.name, que);
		$("#p-edit-hint").textContent = d.price === "" ? sprintf(__("The sizes have different prices (from %1$s to %2$s): if you type a price, it goes to all of them.", "dox-pos"), dineroB(d.price_min), dineroB(d.price_max)) : __("Changes are saved with the button below.", "dox-pos");
		$("#p-edit-view").href = d.url || "#";
		$("#p-edit-view").title = d.status === "publish" ? __("It opens in another tab", "dox-pos") : __("It is hidden: you see it because you are signed in, the customer does not", "dox-pos");
		$("#p-editbar").hidden = false;
		pintarProducto();
		pintarModo();
		pr.huella = huellaProducto();
		$("#t-producto .scroll").scrollTop = 0;
		emit("productoAbierto", { datos: d }); // Ya con la huella tomada (el Pro: crea la traducción que falte o la ofrece).
		return true;
	}
	function modalProductoGuardado(p, resp) {
		const que = p.variations ? sprintf(_n("%d variation", "%d variations", p.variations, "dox-pos"), p.variations) : __("one size", "dox-pos");
		modal("<h3>" + esc(__("Saved", "dox-pos")) + '</h3><p class="mp">' + esc(p.name) + " · " + esc(p.status === "publish" ? __("published", "dox-pos") : __("hidden", "dox-pos")) + " · " + esc(p.sku || __("no SKU", "dox-pos")) + " · " + esc(que) + " · " + esc(sprintf(_n("%d unit", "%d units", p.units, "dox-pos"), p.units)) + ".</p>" + avisosGuardado(resp, !pr.edit) + '<div class="mbtn"><a class="go" href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(__("View in the store", "dox-pos")) + '</a><button type="button" class="go alt" id="m-no">' + esc(__("Done", "dox-pos")) + "</button></div>");
		$("#m-no").onclick = cerrarModal;
	}

	// Duplicar un producto ("Crear parecido"): abre el formulario en modo Nuevo con categoría, precio,
	// oferta, costo, empaque, descripción, tallas y colores precargados; SKU, fotos y unidades en blanco.
	function duplicarProducto(d) {
		if (!d) return;
		const origen = d.name || "";
		pr.modo = "nuevo"; // Antes de limpiarProducto(), para que no lance un GET products/find innecesario.
		pr.desde = null;
		limpiarProducto();
		pr.cats = (d.categories || []).slice();
		// Conserva los ejes del producto origen si tenía atributos propios (evita perder tallas o colores al duplicar).
		pr.dupAxes = (d.size_attr || d.color_attr) ? { row: d.size_attr || "", col: d.color_attr || "" } : null;
		pr.tallas = (d.sizes || []).slice();
		pr.colores = (d.colors || []).map((c) => ({ key: String(c.key), id: c.id, name: c.name, hex: c.hex, img: !!c.img }));
		pr.grupos = Object.assign({}, d.shared_groups || {});
		if (!Object.keys(pr.grupos).length) (d.shared_cells || []).forEach((k) => { pr.grupos[k] = 1; });
		pr.real = new Set((d.real_cells || []).map(String));
		pr.tallasTocadas = true;
		pr.masColores = true;
		pr.masTallas = true;
		if (pr.form) ajustarAEjes();
		$("#p-nom").value = origen;
		$("#p-precio").value = d.price === "" || d.price === null ? "" : milesB(redondearB(d.price));
		// Si la oferta del origen tenía fechas programadas, no la dejamos activa de inmediato en el nuevo producto.
		if ($("#p-oferta")) $("#p-oferta").value = d.sale_scheduled || d.sale_price === "" || d.sale_price === null || d.sale_price === undefined ? "" : milesB(redondearB(d.sale_price));
		if ($("#p-costo")) $("#p-costo").value = d.cost === "" || d.cost === null || d.cost === undefined ? "" : milesB(redondearB(d.cost));
		formatearPrecio();
		$("#p-desc").value = d.description || "";
		if ($("#p-corta")) $("#p-corta").value = d.short || "";
		if (d.package) {
			const cleanPkg = {};
			const mixed = d.package.mixed_fields || [];
			["weight", "length", "width", "height"].forEach((k) => { if (!mixed.includes(k) && d.package[k]) cleanPkg[k] = d.package[k]; });
			ponerPaquete(cleanPkg);
		}
		$("#p-pub").checked = d.status === "publish";
		emit("productoDuplicado", { datos: d }); // El Pro copia precios manuales por zona si los había.
		pintarProducto();
		pintarModo();
		const cat = catElegida();
		if (cat && cat.prefix) sugerirCodigo(cat.prefix);
		comprobarNombre();
		$("#t-producto .scroll").scrollTop = 0;
		toast(sprintf(__("Pre-filled from %s. SKU, photos and units start blank.", "dox-pos"), origen));
		setTimeout(() => { const inp = $("#p-nom"); if (inp) { inp.focus(); inp.select(); } }, 60);
	}
	async function duplicarDesdeLista(id) {
		let descartarNuevo = false;
		if (fichaConCambios()) {
			const tab0 = document.querySelector('#tabs button[data-t="producto"]');
			if (tab0) tab0.click();
			if (!(await preguntar(pr.edit ? __("You have unsaved changes in the product that is open. Discard them and create a similar product?", "dox-pos") : __("You have a new product half done. Discard it and create a similar product?", "dox-pos"), __("Yes, continue", "dox-pos"), __("No", "dox-pos")))) return;
			descartarNuevo = !pr.edit;
		}
		const d = await leerProductoParaFormulario(id);
		if (!d) return;
		if (descartarNuevo) {
			pr.fotos.filter((f) => f.id && !f.existing).forEach((f) => api("products/image/" + f.id, { method: "DELETE" }).catch(() => {}));
			borrarBorrador();
		}
		const tab = document.querySelector('#tabs button[data-t="producto"]');
		if (tab) tab.click();
		await abrirProducto();
		duplicarProducto(d);
	}

	// Desde la lista de Vender o de Entró mercancía: "Editar este producto".
	async function editarDesdeLista(id) {
		if (pr.edit && pr.edit.id === id && st.tab === "producto") return;
		if (fichaConCambios()) {
			const tab0 = document.querySelector('#tabs button[data-t="producto"]');
			if (tab0) tab0.click();
			if (!(await preguntar(pr.edit ? __("You have unsaved changes in the product that is open. Discard them and open the other one?", "dox-pos") : __("You have a new product half done. It stays on this phone; open the other one?", "dox-pos"), __("Yes, open it", "dox-pos"), __("No", "dox-pos")))) return;
			if (!pr.edit) guardarBorrador();
		}
		const desde = st.tab !== "producto" ? st.tab : null;
		const tab = document.querySelector('#tabs button[data-t="producto"]');
		if (tab) tab.click();
		pr.modo = "editar";
		await cargarProducto(id);
		pr.desde = desde;
		pintarModo();
	}

	// ---------- historial: las ventas, la caja del día y los movimientos (kardex) ----------
	// Administradores y gerentes ven todo con su periodo (hoy, la semana, el mes o dos fechas);
	// el rol Caja ve solo sus ventas de hoy, sin periodo ni totales del negocio.
	const hi = { periodo: "hoy", desde: "", hasta: "", vista: "ventas", q: "", tipo: "", producto: 0, productoNombre: "", page: 1, req: 0 };
	const hayHistorial = () => !!$("#t-historial");
	const fechaISO = (d) => d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
	const hoyTienda = () => (cfg.today ? new Date(cfg.today + "T12:00:00") : new Date());
	function rangoHistorial() {
		const hoy = hoyTienda();
		if (hi.periodo === "semana") { const d = new Date(hoy); d.setDate(d.getDate() - ((d.getDay() + 6) % 7)); return [fechaISO(d), fechaISO(hoy)]; } // desde el lunes
		if (hi.periodo === "mes") return [fechaISO(new Date(hoy.getFullYear(), hoy.getMonth(), 1)), fechaISO(hoy)];
		if (hi.periodo === "fechas") return [hi.desde || fechaISO(hoy), hi.hasta || fechaISO(hoy)];
		return [fechaISO(hoy), fechaISO(hoy)];
	}
	const DIAS = () => [__("Sun", "dox-pos"), __("Mon", "dox-pos"), __("Tue", "dox-pos"), __("Wed", "dox-pos"), __("Thu", "dox-pos"), __("Fri", "dox-pos"), __("Sat", "dox-pos")];
	function diaBonito(iso) {
		const d = new Date(iso + "T12:00:00");
		return isNaN(d) ? iso : DIAS()[d.getDay()] + " " + d.getDate() + "/" + String(d.getMonth() + 1).padStart(2, "0");
	}
	function textoPeriodo() {
		const [a, b] = rangoHistorial();
		if (a === b) return hi.periodo === "hoy" ? sprintf(__("for today, %s", "dox-pos"), diaBonito(a)) : sprintf(__("for %s", "dox-pos"), diaBonito(a));
		return sprintf(__("from %1$s to %2$s", "dox-pos"), diaBonito(a), diaBonito(b));
	}
	function excelHistorial(que) {
		const [a, b] = rangoHistorial();
		let u = addQuery(cfg.url || "/caja/", "?descargar=" + que) + "&desde=" + a + "&hasta=" + b + (que === "movimientos" ? "" : consultaHistorial());
		if (que === "movimientos") {
			if (hi.q) u += "&q=" + encodeURIComponent(hi.q);
			if (hi.producto) u += "&producto=" + encodeURIComponent(String(hi.producto));
			if (hi.tipo) u += "&tipo=" + encodeURIComponent(String(hi.tipo));
		}
		return u;
	}
	const excelLink = (que) => '<a class="undo dl" href="' + esc(excelHistorial(que)) + '" download>' + esc(__("Download as Excel", "dox-pos")) + "</a>";
	// Las vistas del historial: las tres del núcleo y las que registren los añadidos con DoxPOS.vistaHistorial({id, cargar, pintar}).
	// Cada una dice cómo se carga con el periodo (desde, hasta) y cómo se pinta; su panel es el div #h-<id> de la plantilla.
	const vistasHist = {};
	function vistaHistorial(def) { vistasHist[def.id] = def; }
	// Lo que los añadidos suman a la consulta de ventas y caja (el Pro: la moneda que se está viendo), como "&moneda=COP".
	function consultaHistorial() { const x = { query: "" }; emit("historialConsulta", x); return x.query; }
	async function cargarHistorial() {
		if (!hayHistorial()) return;
		const def = vistasHist[hi.vista];
		const box = $("#h-" + hi.vista);
		if (!def || !box) return;
		const [a, b] = rangoHistorial();
		const n = ++hi.req;
		Object.keys(vistasHist).forEach((k) => { const el = $("#h-" + k); if (el) el.hidden = k !== hi.vista; });
		$("#h-fil").hidden = hi.vista !== "mov";
		// El saldo a favor no depende del periodo: sus botones no se ven (sin moverse lo demás en desktop; en móvil se colapsan para no dejar hueco).
		["#h-periodo", "#h-fechas"].forEach((sel) => { const el = $(sel); if (el) el.style.visibility = hi.vista === "saldo" ? "hidden" : ""; });
		const hb = document.querySelector(".histbar");
		if (hb) hb.classList.toggle("sin-per", hi.vista === "saldo");
		if (!box.dataset.listo) box.innerHTML = '<p class="empty">' + esc(__("Loading\u2026", "dox-pos")) + "</p>";
		box.style.opacity = ".55";
		try {
			const d = await def.cargar(a, b);
			if (n !== hi.req) return;
			box.dataset.listo = "1";
			enMoneda(d && d.currency, () => def.pintar(d)); // Con d.currency (el Pro: la moneda del informe) los importes salen en ella.
			emit("historialPintado", { vista: hi.vista, datos: d, caja: box }); // Los añadidos suman lo suyo (el Pro: el selector de moneda).
		} catch (e) {
			if (n === hi.req && e.message !== "sesion") box.innerHTML = '<p class="empty">' + esc(e.red ? __("No signal: the history is read from the store.", "dox-pos") : e.message) + "</p>";
		}
		if (n === hi.req) box.style.opacity = "";
	}
	// Una tarjeta de cifra y una casilla de la franja, que usan también los añadidos: la cifra y la
	// diferencia entran tal cual (ya vienen con formato); el rótulo y la línea de abajo se escapan aquí.
	// Con "go", tocarla abre esa pestaña (se escribe como en el #).
	const abre = (go) => (go ? ' data-go="' + esc(go) + '" role="link" tabindex="0"' : "");
	// k: de qué es la cifra (ok dinero que entró, vio ganancia, warn por cobrar, bad pérdida, info cuentas): un punto de su color.
	const kpi = (v, l, sub, go, k) => '<div class="kpi"' + (k ? ' data-k="' + k + '"' : "") + abre(go) + "><b>" + v + "</b><span>" + esc(l) + "</span>" + (sub ? "<i>" + esc(sub) + "</i>" : "") + "</div>";
	const ks = (v, l, dif, sub, go) => '<div class="ks"' + abre(go) + "><span>" + esc(l) + "</span><b>" + v + (dif || "") + "</b>" + (sub ? "<i>" + esc(sub) + "</i>" : "") + "</div>";
	// pago: las filas son formas de pago (true) o canales ("canal") y llevan su icono de color, como en Vender.
	function listaHist(titulo, arr, conUnidades, pago, clase) {
		if (!arr || !arr.length) return "";
		const cls = clase ? String(clase).replace(/[^\w -]/g, "").trim() : "";
		return '<div class="grp"><h4>' + esc(titulo) + '</h4><ul class="bl' + (cls ? " " + cls : "") + '" role="list">' + arr.map((x) =>
			"<li><span>" + (pago === "canal" ? canalIc(x.label || x.name) : pago ? '<span class="chan pago" data-k="' + clasePago(x.name) + '"><span class="ic">' + iconoChip(clasePago(x.name)) + "</span>" + esc(x.label || x.name) + "</span>" : esc(x.label || x.name)) + "</span><span>" + esc(sprintf(_n("%d sale", "%d sales", x.n, "dox-pos"), x.n)) + (conUnidades && x.units !== undefined ? " · " + esc(sprintf(_n("%d unit", "%d units", x.units, "dox-pos"), x.units)) : "") + " · <b>" + dinero(x.total) + "</b></span></li>"
		).join("") + "</ul></div>";
	}
	function filaPedidoHist(p, conCosto) { return enMoneda(p && p.currency, () => filaPedidoHist0(p, conCosto)); }
	function filaPedidoHist0(p, conCosto) {
		const vendido = ["por_enviar", "enviado", "entregado"].includes(p.status);
		const cls = claseEstado(p.status);
		const web = p.origin !== "caja";
		const canal = web ? '<span class="tag w">' + esc(p.origin_label) + "</span>" : canalIc(p.channel) + (p.seller ? '<br><span class="sub">' + esc(p.seller) + "</span>" : "");
		return '<tr class="' + (p.status === "anulado" || p.status === "reembolsado" ? "off" : "") + '"><td class="num">' + (p.id ? '<button type="button" class="lnk" data-ver="' + p.id + '">#' + esc(p.number) + "</button>" : "#" + esc(p.number)) + '<br><span class="sub">' + esc(p.date) + "</span></td>" +
			'<td><div class="whoav">' + avatar(p.customer) + '<div><span class="who">' + esc(p.customer || __("No name", "dox-pos")) + '</span><br><span class="sub">' + esc(p.city) + "</span></div></div></td>" +
			'<td class="items">' + esc(p.items) + "</td><td>" + canal + "</td>" +
			"<td>" + esc(p.payment) + (p.cod && p.status !== "entregado" && p.status !== "anulado" ? '<br><span class="sub">' + esc(__("pays on delivery", "dox-pos")) + "</span>" : "") + "</td>" +
			'<td class="num">' + dinero(vendido && p.net !== undefined ? p.net : p.total) + (vendido && p.refunded > 0 ? '<br><span class="sub">−' + dinero(p.refunded) + "</span>" : "") + (vendido && p.shipping > 0 ? '<br><span class="sub">' + esc(sprintf(/* translators: %s: shipping amount included in the order total */ __("incl. shipping %s", "dox-pos"), dinero(p.shipping))) + "</span>" : "") + (p.loss ? '<br><span class="tag r">' + esc(__("Loss", "dox-pos")) + " −" + dinero(p.loss) + "</span>" : "") + "</td>" +
			(conCosto ? '<td class="num">' + (vendido ? (p.profit !== null && p.profit !== undefined ? pildoraGanancia(p.profit, p.margin) : '<span class="sub">' + esc(__("no cost", "dox-pos")) + "</span>") : "") + "</td>" : "") +
			'<td><span class="tag ' + cls + '">' + esc(p.label) + "</span></td></tr>";
	}
	// Tarjeta única de pérdidas (pedidos + bajas de inventario): siempre visible si hubo bajas, incluso cuando aún están en $0.
	function kpiPerdidas(t, esCaja) {
		const ped = t.loss || 0, pedN = t.loss_n || 0;
		const baja = t.writeoff || 0, bajaN = t.writeoff_n || 0, bajaU = t.writeoff_units || 0, sinVal = t.writeoff_unknown || 0;
		const tot = t.losses_total !== undefined ? t.losses_total : redondear(ped + baja);
		if (tot <= 0 && !bajaN && !bajaU) return "";
		const val = tot > 0 ? "−" + dinero(tot) : dinero(0);
		if (ped > 0 && !bajaN && !bajaU) {
			return kpi(val, esCaja ? __("Losses", "dox-pos") : sprintf(_n("Loss on %d sale", "Losses on %d sales", pedN, "dox-pos"), pedN), "", "", "bad");
		}
		if (!ped && (bajaN > 0 || bajaU > 0)) {
			const sub = sinVal ? sprintf(_n("%d write-off with no value", "%d write-offs with no value", sinVal, "dox-pos"), sinVal) : "";
			return kpi(val, sprintf(_n("Loss · %d unit written off", "Losses · %d units written off", bajaU, "dox-pos"), bajaU), sub, "", "bad");
		}
		const sub = sprintf(/* translators: 1: order losses amount, 2: write-off losses amount */ __("Sales: %1$s · Write-offs: %2$s", "dox-pos"), dinero(ped), dinero(baja)) +
			(sinVal ? " · " + sprintf(/* translators: %d: count of write-offs without value */ __("%d with no value", "dox-pos"), sinVal) : "");
		return kpi(val, __("Total losses", "dox-pos"), sub, "", "bad");
	}
	// Bloque visible de bajas de inventario para Ventas y Caja del día, con edición directa del valor de pérdida.
	function bloqueBajas(bajas, sinVal) {
		if (!bajas || !bajas.length) return "";
		const uds = bajas.reduce((a, w) => a + (w.units || 0), 0);
		let h = '<div class="grp bajas"><h4>' + esc(__("Inventory write-offs", "dox-pos")) + ' <span class="cnt">' + esc(sprintf(_n("%d unit", "%d units", uds, "dox-pos"), uds)) + "</span></h4>";
		if (sinVal > 0) h += '<p class="hint">' + esc(__("Some write-offs have no loss value yet. Tap Set value so they add up to total losses.", "dox-pos")) + "</p>";
		h += '<div class="wrapx2"><table class="ped hped hbajas"><thead><tr><th>' + esc(__("Date", "dox-pos")) + '</th><th>' + esc(__("Product", "dox-pos")) + '</th><th class="num">' + esc(__("Units", "dox-pos")) + '</th><th class="num">' + esc(__("Loss", "dox-pos")) + '</th><th>' + esc(__("Note", "dox-pos")) + '</th><th>' + esc(__("Who", "dox-pos")) + '</th><th></th></tr></thead><tbody>';
		bajas.forEach((w) => {
			const prod = w.product_id && cfg.products ? '<button type="button" class="linkp" data-prod="' + (+w.product_id) + '">' + esc(w.name) + "</button>" : esc(w.name);
			const tieneVal = w.value !== null && w.value !== undefined;
			const perd = tieneVal
				? '<span class="tag r">−' + dineroB(w.value) + "</span>" + (w.units > 1 && w.unit_cost ? '<br><span class="sub">' + esc(sprintf(/* translators: %s: loss per unit */ __("%s each", "dox-pos"), dineroB(w.unit_cost))) + "</span>" : "")
				: '<span class="sub">' + esc(__("no value", "dox-pos")) + "</span>";
			const btnLbl = tieneVal ? sprintf(/* translators: %s: product name */ __("Edit loss for %s", "dox-pos"), w.name) : sprintf(/* translators: %s: product name */ __("Set loss for %s", "dox-pos"), w.name);
			h += '<tr><td class="num"><span class="sub">' + esc(w.date) + "</span></td><td>" + prod + (w.sku ? '<br><span class="sub">' + esc(w.sku) + "</span>" : "") + '</td><td class="num">' + (+w.units || 0) + '</td><td class="num">' + perd + "</td><td>" + esc(w.note || "") + "</td><td>" + esc(w.user || "") + '</td><td class="num"><button type="button" class="mini" data-wo-edit="' + (+w.id) + '" aria-label="' + esc(btnLbl) + '">' + esc(tieneVal ? __("Edit", "dox-pos") : __("Set value", "dox-pos")) + "</button></td></tr>";
		});
		h += "</tbody></table></div></div>";
		return h;
	}
	function enlazarEditarBajas(box, lista) {
		if (!box || !lista || !lista.length) return;
		const porId = new Map(lista.map((w) => [String(w.id), w]));
		box.querySelectorAll("[data-wo-edit]").forEach((b) => {
			b.onclick = () => { const w = porId.get(b.dataset.woEdit); if (w) modalEditarBaja(w); };
		});
	}
	function pintarVentas(d) {
		const t = d.totals;
		const full = !!cfg.history_full;
		let h = '<p class="hsub">' + esc(full ? __("Sales", "dox-pos") : __("Your sales", "dox-pos")) + " " + esc(textoPeriodo()) + "</p>";
		const conCosto = !!d.costs; // Solo quien administra, con los costos encendidos.
		const conEnvio = t.shipping > 0;
		const sinEnvio = t.net_sales !== undefined ? t.net_sales : redondear(t.sold - (t.shipping || 0));
		const bajas = d.losses && Array.isArray(d.writeoffs) ? d.writeoffs : [];
		h += '<div class="kpis">' + kpi(dinero(t.sold), __("Sold", "dox-pos"), "", "", "ok") +
			(conEnvio ? kpi(dinero(sinEnvio), __("Sales · no shipping", "dox-pos"), sprintf(/* translators: %s: total shipping amount */ __("Shipping: %s", "dox-pos"), dinero(t.shipping)), "", "ok") : "") +
			kpi(t.orders, _n("Sale", "Sales", t.orders, "dox-pos"), "", "", "info") + kpi(t.units, _n("Unit", "Units", t.units, "dox-pos"), "", "", "info") + kpi(dinero(t.avg), __("Per sale", "dox-pos"), "", "", "info") +
			(conCosto ? kpi(dinero(t.profit), __("Profit", "dox-pos") + (t.margin !== null ? " · " + t.margin + " %" : ""), "", "", "vio") : "") +
			(d.losses ? kpiPerdidas(t, false) : "") +
			(t.pending_n ? kpi(dinero(t.pending), sprintf(__("Not paid yet (%d)", "dox-pos"), t.pending_n), "", "", "warn") : "") + "</div>";
		if (t.refunded > 0 || t.deposits > 0 || t.credit_used > 0) {
			const partes = [];
			const devDinero = redondear(Math.max(0, t.refunded - (t.refunded_no_out || 0)));
			if (devDinero > 0) partes.push(sprintf(__("%s was given back in money and is already taken off.", "dox-pos"), dinero(devDinero)));
			if (t.refunded_no_out > 0) partes.push(sprintf(__("%s was taken off without money going out (never charged).", "dox-pos"), dinero(t.refunded_no_out)));
			if (t.deposits > 0) partes.push(sprintf(__("It includes %s in deposits to store credit.", "dox-pos"), dinero(t.deposits)));
			if (t.credit_used > 0) partes.push(sprintf(__("%s was paid with store credit: it does not add up here, it already counted when the money came in.", "dox-pos"), dinero(t.credit_used)));
			h += '<p class="hint">' + esc(partes.join(" ")) + "</p>";
		}
		if (conCosto && t.no_cost_n) h += '<p class="hint">' + esc(sprintf(_n("%d sale does not have the cost of all its products, so it does not count towards the profit.", "%d sales do not have the cost of all their products, so they do not count towards the profit.", t.no_cost_n, "dox-pos"), t.no_cost_n)) + " " + esc(__("The cost is set in Products, or loaded all at once from the inventory Excel in Inventory.", "dox-pos")) + "</p>";
		if (full) {
			const brk = listaHist(__("By channel", "dox-pos"), d.by_channel, false, "canal") + listaHist(__("By payment method", "dox-pos"), d.by_payment, false, true) + listaHist(__("By salesperson", "dox-pos"), d.by_seller);
			if (brk) h += '<div class="brk">' + brk + "</div>";
			const dias = (d.by_day || []).filter((x) => x.n > 0 || x.total > 0);
			if (dias.length > 1) h += listaHist(__("By day", "dox-pos"), dias.map((x) => Object.assign({}, x, { label: diaBonito(x.name) })), true, false, "dias");
		}
		if (bajas.length) h += bloqueBajas(bajas, t.writeoff_unknown || 0);
		h += '<div class="grp"><h4>' + esc(__("Orders", "dox-pos")) + ' <span class="cnt">' + d.count + (d.count > d.items.length ? " · " + esc(sprintf(__("the latest %d", "dox-pos"), d.items.length)) : "") + (d.count || bajas.length ? " " + excelLink("ventas") : "") + "</span></h4>";
		if (!d.items.length) h += '<p class="empty">' + esc(__("Nothing in this period.", "dox-pos")) + "</p>";
		else h += '<div class="wrapx2"><table class="ped hped"><thead><tr><th>' + esc(__("Order", "dox-pos")) + '</th><th>' + esc(__("Customer", "dox-pos")) + '</th><th>' + esc(__("Products", "dox-pos")) + '</th><th>' + esc(__("Channel", "dox-pos")) + '</th><th>' + esc(__("Payment", "dox-pos")) + '</th><th class="num">' + esc(__("Total", "dox-pos")) + "</th>" + (conCosto ? '<th class="num">' + esc(__("Profit", "dox-pos")) + "</th>" : "") + "<th>" + esc(__("Status", "dox-pos")) + "</th></tr></thead><tbody>" + d.items.map((p) => filaPedidoHist(p, conCosto)).join("") + "</tbody></table></div>";
		h += "</div>";
		const box = $("#h-ventas");
		box.innerHTML = h;
		enlazarEditarBajas(box, bajas);
	}
	function pintarCaja(d) {
		const t = d.totals;
		let h = '<p class="hsub">' + esc(__("The cash", "dox-pos")) + " " + esc(textoPeriodo()) + "</p>";
		const conCosto = !!d.costs;
		const totPerd = t.losses_total !== undefined ? t.losses_total : redondear((t.loss || 0) + (t.writeoff || 0));
		const conPerdida = !!d.losses && (totPerd > 0 || (t.writeoff_n || 0) > 0 || (t.writeoff_units || 0) > 0); // Pérdidas en ventas o bajas del periodo: salen como cifra y como columna.
		const bajas = d.losses && Array.isArray(d.writeoffs) ? d.writeoffs : [];
		h += '<div class="kpis">' + kpi(dinero(t.cashed), __("Collected", "dox-pos"), "", "", "ok") + kpi(dinero(t.sold), __("Sold", "dox-pos"), "", "", "info") + (conCosto ? kpi(dinero(t.profit), __("Profit", "dox-pos"), "", "", "vio") : "") + (d.losses ? kpiPerdidas(t, true) : "") + kpi(dinero(t.cod), __("To collect on delivery", "dox-pos") + (t.cod_n ? " (" + t.cod_n + ")" : ""), "", "", "warn") + kpi(dinero(t.holds), __("Unpaid layaway", "dox-pos") + (t.holds_n ? " (" + t.holds_n + ")" : ""), "", "", "warn") + "</div>";
		if (t.refunded > 0) h += '<p class="hint">' + esc(sprintf(_n("%1$s went out in %2$d return, on the day it was given back and by the payment method it went out with.", "%1$s went out in %2$d returns, on the day they were given back and by the payment method they went out with.", t.refunds_n, "dox-pos"), dinero(t.refunded), t.refunds_n)) + "</p>";
		if (t.refunded_no_out > 0) h += '<p class="hint">' + esc(sprintf(_n("%1$s was taken off in %2$d adjustment with no money going out (not included in the payment methods).", "%1$s was taken off in %2$d adjustments with no money going out (not included in the payment methods).", t.refunds_no_out_n, "dox-pos"), dinero(t.refunded_no_out), t.refunds_no_out_n)) + "</p>";
		if (conCosto && t.no_cost_n) h += '<p class="hint">' + esc(sprintf(_n("%d sale without a complete cost does not count towards the profit.", "%d sales without a complete cost do not count towards the profit.", t.no_cost_n, "dox-pos"), t.no_cost_n)) + "</p>";
		if (d.method_totals && d.method_totals.length) h += '<div class="brk">' + listaHist(__("Collected by payment method", "dox-pos"), d.method_totals, false, true) + "</div>";
		h += '<div class="grp"><h4>' + esc(__("By day", "dox-pos")) + (d.days.length || bajas.length ? ' <span class="cnt">' + excelLink("caja") + "</span>" : "") + "</h4>";
		if (!d.days.length) h += '<p class="empty">' + esc(__("Nothing in this period.", "dox-pos")) + "</p>";
		else {
			const tot = (m) => (d.method_totals.find((x) => x.name === m) || {}).total || 0;
			h += '<div class="wrapx2"><table class="ped hped"><thead><tr><th>' + esc(__("Day", "dox-pos")) + '</th><th class="num">' + esc(__("Sales", "dox-pos")) + '</th><th class="num">' + esc(__("Sold", "dox-pos")) + "</th>" + (conCosto ? '<th class="num">' + esc(__("Cost", "dox-pos")) + '</th><th class="num">' + esc(__("Profit", "dox-pos")) + "</th>" : "") + (conPerdida ? '<th class="num">' + esc(__("Losses", "dox-pos")) + "</th>" : "") + d.methods.map((m) => '<th class="num">' + esc(m) + "</th>").join("") + '<th class="num">' + esc(__("To collect", "dox-pos")) + '</th><th class="num">' + esc(__("Layaway", "dox-pos")) + "</th></tr></thead><tbody>";
			d.days.forEach((r) => {
				const dPerd = r.losses_total !== undefined ? r.losses_total : redondear((r.loss || 0) + (r.writeoff || 0));
				const bajaSub = r.writeoff_units > 0
					? '<br><span class="sub">' + esc(sprintf(_n("%d unit written off", "%d units written off", r.writeoff_units, "dox-pos"), r.writeoff_units) + (r.writeoff_unknown > 0 ? " · " + __("no value", "dox-pos") : "")) + "</span>"
					: "";
				const perdCelda = (dPerd > 0 ? "−" + dinero(dPerd) : (r.writeoff_units > 0 ? dinero(0) : "")) + bajaSub;
				h += "<tr><td>" + esc(diaBonito(r.day)) + '</td><td class="num">' + r.n + '</td><td class="num">' + dinero(r.sold) + "</td>" + (conCosto ? '<td class="num">' + (r.n ? dinero(r.cost) : "") + '</td><td class="num">' + (r.n || r.profit ? dinero(r.profit) : "") + "</td>" : "") + (conPerdida ? '<td class="num">' + perdCelda + "</td>" : "") + d.methods.map((m) => '<td class="num">' + (r.methods[m] ? dinero(r.methods[m]) : "") + "</td>").join("") + '<td class="num">' + (r.cod ? dinero(r.cod) : "") + '</td><td class="num">' + (r.holds ? dinero(r.holds) : "") + "</td></tr>";
			});
			if (d.days.length > 1) h += '<tr class="tot"><td>' + esc(__("Total", "dox-pos")) + '</td><td class="num">' + t.orders + '</td><td class="num">' + dinero(t.sold) + "</td>" + (conCosto ? '<td class="num">' + dinero(t.cost) + '</td><td class="num">' + dinero(t.profit) + "</td>" : "") + (conPerdida ? '<td class="num">' + (totPerd > 0 ? "−" + dinero(totPerd) : dinero(0)) + "</td>" : "") + d.methods.map((m) => '<td class="num">' + dinero(tot(m)) + "</td>").join("") + '<td class="num">' + dinero(t.cod) + '</td><td class="num">' + dinero(t.holds) + "</td></tr>";
			h += "</tbody></table></div>";
		}
		h += "</div>";
		if (bajas.length) h += bloqueBajas(bajas, t.writeoff_unknown || 0);
		if (d.pending && d.pending.length) {
			h += '<div class="grp"><h4>' + esc(__("To collect", "dox-pos")) + ' <span class="cnt">' + d.pending.length + '</span></h4><ul class="bl">' + d.pending.map((p) =>
				"<li><span>" + (p.id ? '<button type="button" class="lnk" data-ver="' + (+p.id) + '">#' + esc(p.number) + "</button>" : "#" + esc(p.number)) + " · " + esc(p.customer || __("No name", "dox-pos")) + " " + (p.kind === "cod" ? '<span class="tag s-warn">' + esc(__("cash on delivery", "dox-pos")) + "</span> " : "") + '<span class="tag ' + (p.status ? claseEstado(p.status) : "e") + '">' + esc(p.label) + "</span></span><span><b>" + dinero(p.total) + "</b></span></li>"
			).join("") + "</ul></div>";
		}
		const box = $("#h-caja");
		box.innerHTML = h;
		enlazarEditarBajas(box, bajas);
	}
	function pintarTipos() {
		const tipos = [["", __("All", "dox-pos")], ["ventas", __("Sales", "dox-pos")], ["entradas", __("Stock entries", "dox-pos")], ["devueltos", __("Returned", "dox-pos")], ["ajustes", __("Adjustments", "dox-pos")]].concat(cfg.writeoff && Object.keys(cfg.writeoff).length ? [["bajas", __("Written off", "dox-pos")]] : []);
		chips($("#h-tipo"), tipos, hi.tipo, (x) => { hi.tipo = x; hi.page = 1; cargarHistorial(); });
	}
	function pintarMovimientos(d) {
		let h = '<p class="hsub">' + esc(__("Movements", "dox-pos")) + " " + esc(textoPeriodo()) + "</p>";
		// El filtro por producto, bien visible: una franja de color con el nombre y el botón para quitarlo.
		if (hi.producto) h += '<div class="hsolo" role="status"><span class="hsolo-l">' + esc(__("Only this product", "dox-pos")) + "</span><b>" + esc(hi.productoNombre) + '</b><button type="button" class="chip" id="h-solo-x">' + esc(__("See them all", "dox-pos")) + " \u2715</button></div>";
		if (d.total) h += '<div class="rbar"><p class="hint">' + esc(sprintf(_n("%d movement", "%d movements", d.total, "dox-pos"), d.total)) + " · " + esc(__("in", "dox-pos")) + " <b>+" + d.in + "</b> · " + esc(__("out", "dox-pos")) + " <b>−" + d.out + "</b></p>" + excelLink("movimientos") + "</div>";
		else h += '<p class="hint">' + esc(__("No movements in this period. Every sale, stock entry, cancellation and stock change is kept here, with its reason and who did it.", "dox-pos")) + "</p>";
		const bajasMov = [];
		if (d.items.length) {
			const puedeEditarBaja = !!d.losses;
			const hayBajas = d.items.some((r) => r.reason === "writeoff");
			const conCosto = !!d.costs || (puedeEditarBaja && hayBajas); // Costo por unidad (o valor de pérdida en bajas, aun con costos apagados).
			h += '<div class="wrapx2"><table class="ped kdx"><thead><tr><th>' + esc(__("When", "dox-pos")) + '</th><th>' + esc(__("Product", "dox-pos")) + '</th><th class="num">' + esc(__("Before", "dox-pos")) + '</th><th class="num">' + esc(__("Change", "dox-pos")) + '</th><th class="num">' + esc(__("After", "dox-pos")) + "</th>" + (conCosto ? '<th class="num">' + esc(d.costs ? __("Unit cost", "dox-pos") : __("Loss per unit", "dox-pos")) + "</th>" : "") + "<th>" + esc(__("Reason", "dox-pos")) + "</th><th>" + esc(__("Who", "dox-pos")) + "</th></tr></thead><tbody>";
			const monCosto = d.cost_currency || cfg.base_currency || "";
			d.items.forEach((r) => {
				const rawCosto = r.unit_cost === null || r.unit_cost === undefined ? "" : enMoneda(monCosto, () => dinero(r.unit_cost));
				let costoCelda = rawCosto;
				if (r.reason === "writeoff" && puedeEditarBaja) {
					bajasMov.push(r);
					const mLbl = rawCosto ? sprintf(/* translators: %s: product name */ __("Edit loss for %s", "dox-pos"), r.name) : sprintf(/* translators: %s: product name */ __("Set loss for %s", "dox-pos"), r.name);
					costoCelda = '<button type="button" class="lnk" data-wo-edit="' + (+r.id) + '" aria-label="' + esc(mLbl) + '">' + (rawCosto || esc(__("Set value", "dox-pos"))) + "</button>";
				}
				h += '<tr><td class="num"><span class="sub">' + esc(r.date) + '</span></td><td><button type="button" class="linkp" data-pid="' + r.product_id + '" data-name="' + esc(r.name) + '">' + esc(r.name) + '</button><br><span class="sub">' + esc(r.sku) + '</span></td><td class="num">' + (r.before === null ? "" : r.before) + '</td><td class="num"><span class="delta ' + (r.delta > 0 ? "in" : r.delta < 0 ? "out" : "zero") + '">' + (r.delta > 0 ? "+" : r.delta < 0 ? "−" : "") + Math.abs(r.delta) + '</span></td><td class="num"><b>' + (r.after === null ? "" : r.after) + "</b></td>" + (conCosto ? '<td class="num">' + costoCelda + "</td>" : "") + "<td>" + esc(r.label) + (r.note ? '<br><span class="sub">' + esc(r.note) + "</span>" : "") + "</td><td>" + esc(r.user) + "</td></tr>";
			});
			h += "</tbody></table></div>";
			if (d.pages > 1) h += '<div class="pager"><button type="button" class="mini" id="h-prev"' + (d.page <= 1 ? " disabled" : "") + ">" + esc(__("Previous", "dox-pos")) + "</button><span>" + esc(sprintf(__("%1$s-%2$s of %3$s", "dox-pos"), (d.page - 1) * 50 + 1, Math.min(d.total, d.page * 50), d.total)) + '</span><button type="button" class="mini" id="h-next"' + (d.page >= d.pages ? " disabled" : "") + ">" + esc(__("Next", "dox-pos")) + "</button></div>";
		}
		const box = $("#h-mov");
		box.innerHTML = h;
		enlazarEditarBajas(box, bajasMov);
		box.querySelectorAll(".linkp").forEach((b) => { b.onclick = () => { hi.producto = +b.dataset.pid; hi.productoNombre = b.dataset.name; hi.page = 1; cargarHistorial(); }; });
		const x = $("#h-solo-x");
		if (x) x.onclick = () => { hi.producto = 0; hi.productoNombre = ""; hi.page = 1; cargarHistorial(); };
		const pv = $("#h-prev"), nx = $("#h-next");
		if (pv) pv.onclick = () => { hi.page--; cargarHistorial(); $("#t-historial .scroll").scrollTop = 0; };
		if (nx) nx.onclick = () => { hi.page++; cargarHistorial(); $("#t-historial .scroll").scrollTop = 0; };
	}

	vistaHistorial({ id: "ventas", cargar: (a, b) => api("history/sales?from=" + a + "&to=" + b + consultaHistorial()), pintar: pintarVentas });
	vistaHistorial({ id: "caja", cargar: (a, b) => api("history/cash?from=" + a + "&to=" + b + consultaHistorial()), pintar: pintarCaja });
	// ----- el saldo a favor: lo que la tienda debe y cada clienta con sus movimientos (no depende del periodo) -----
	const sa = { q: "", page: 1, timer: 0 };
	function pintarSaldos(d) {
		const box = $("#h-saldo");
		if (!box.querySelector("#hs-q")) {
			box.innerHTML = '<p class="hsub">' + esc(__("Store credit", "dox-pos")) + '</p><div id="hs-top"></div><div class="hfil"><div class="searchwrap"><input id="hs-q" type="search" placeholder="' + esc(__("Name or phone", "dox-pos")) + '" autocomplete="off" aria-label="' + esc(__("Search customers", "dox-pos")) + '"></div>' + (cfg.credit && cfg.credit.manage ? '<button type="button" class="mini" id="hs-nuevo">' + esc(__("Load a balance", "dox-pos")) + "</button>" : "") + '</div><div id="hs-list"></div>';
			$("#hs-q").addEventListener("input", () => { clearTimeout(sa.timer); sa.timer = setTimeout(() => { sa.q = $("#hs-q").value.trim(); sa.page = 1; cargarHistorial(); }, 300); });
			if ($("#hs-nuevo")) $("#hs-nuevo").onclick = () => modalAjusteSaldo(null);
		}
		$("#hs-top").innerHTML = '<div class="kpis">' + kpi(dinero(d.owed), __("Owed in store credit", "dox-pos"), sprintf(_n("%d customer with a balance", "%d customers with a balance", d.owed_n, "dox-pos"), d.owed_n)) + '</div><p class="hint">' + esc(__("Deposits and exchanges that customers have not used yet. Each one counted as a sale when the money came in; when it is used, it does not count again.", "dox-pos")) + "</p>";
		let h = "";
		if (!d.items.length) h = '<p class="empty">' + esc(sa.q ? __("No customer matches.", "dox-pos") : __("No store credit yet. It appears when you take a deposit (Sell, Without a product) or return pieces to store credit from an order.", "dox-pos")) + "</p>";
		else h = '<ul class="bl hs">' + d.items.map((c) => '<li><button type="button" class="lnk" data-tel="' + esc(c.key) + '"><span class="who">' + esc(c.name || c.phone) + '</span></button><span class="sub">' + esc(c.phone) + " · " + esc(sprintf(__("last change %s", "dox-pos"), c.last)) + "</span><span><b" + (c.balance > 0 ? "" : ' class="sub"') + ">" + dinero(c.balance) + "</b></span></li>").join("") + "</ul>";
		if (d.page > 1 || d.more) h += '<div class="pager"><button type="button" class="mini" id="hs-prev"' + (d.page <= 1 ? " disabled" : "") + ">" + esc(__("Previous", "dox-pos")) + '</button><span>' + d.page + '</span><button type="button" class="mini" id="hs-next"' + (d.more ? "" : " disabled") + ">" + esc(__("Next", "dox-pos")) + "</button></div>";
		$("#hs-list").innerHTML = h;
		$("#hs-list").querySelectorAll("[data-tel]").forEach((b) => { b.onclick = () => verClienta(b.dataset.tel); });
		if ($("#hs-prev")) $("#hs-prev").onclick = () => { sa.page--; cargarHistorial(); };
		if ($("#hs-next")) $("#hs-next").onclick = () => { sa.page++; cargarHistorial(); };
	}
	async function verClienta(tel) {
		enMoneda("", () => modal("<h3>" + esc(__("Store credit", "dox-pos")) + '</h3><p class="mp">' + esc(__("Loading\u2026", "dox-pos")) + "</p>", "wide"));
		const req = modalReq;
		let c;
		try { c = await api("credit/customer?phone=" + encodeURIComponent("+" + String(tel).replace(/^\+/, ""))); } catch (e) {
			if (e.message !== "sesion" && req === modalReq) { toast(e.message); cerrarModal(); }
			return;
		}
		if (req !== modalReq || $("#modal").hidden) return;
		// Siempre pintamos el saldo en su propia moneda (la de la caja si no viene otra), sin heredar la de un pedido abierto antes.
		enMoneda(c.currency || "", () => {
			// Dos columnas, para que quepa también en el teléfono: qué fue (con la fecha, el pedido y quién lo hizo) y el importe con el saldo que quedó.
			const mov = c.movements.map((m) => "<tr><td><b>" + esc(m.label) + "</b>" + (m.note ? '<br><span class="sub">' + (m.order && String(m.note).includes("#" + m.number) ? esc(m.note).replace("#" + esc(m.number), '<button type="button" class="lnk" data-ver="' + m.order + '">#' + esc(m.number) + "</button>") : esc(m.note)) + "</span>" : "") + '<br><span class="sub">' + esc(m.date) + " · " + (m.order && !String(m.note).includes("#" + m.number) ? '<button type="button" class="lnk" data-ver="' + m.order + '">' + esc(sprintf(__("Order #%s", "dox-pos"), m.number)) + "</button> · " : "") + esc(m.user) + '</span></td><td class="num"><span class="delta ' + (m.amount > 0 ? "in" : "out") + '">' + (m.amount > 0 ? "+" : "−") + dinero(Math.abs(m.amount)) + '</span><br><span class="sub">' + esc(sprintf(__("balance %s", "dox-pos"), dinero(m.balance))) + "</span></td></tr>").join("");
			modal("<h3>" + esc(c.name || c.phone) + '</h3><p class="mp">' + esc(c.phone) + '</p><div class="kpis">' + kpi(dinero(c.balance), __("Store credit", "dox-pos")) + "</div>" +
				(mov ? '<table class="ped hsm"><thead><tr><th>' + esc(__("Movements", "dox-pos")) + '</th><th class="num">' + esc(__("Amount", "dox-pos")) + "</th></tr></thead><tbody>" + mov + "</tbody></table>" : "") +
				'<div class="mbtn stick odb"><div class="oda">' + (c.message ? '<a class="mini sec" href="' + esc(c.message) + '" target="_blank" rel="noopener">' + esc(MSG.tell) + "</a>" : "") + (cfg.credit && cfg.credit.manage ? '<button type="button" class="mini" id="mc-aj">' + esc(__("Adjust", "dox-pos")) + "</button>" : "") + '</div><button type="button" class="go alt" id="m-no">' + esc(__("Close", "dox-pos")) + "</button></div>", "wide");
			$("#m-no").onclick = cerrarModal;
			if ($("#mc-aj")) $("#mc-aj").onclick = () => modalAjusteSaldo(c);
		});
	}
	// Un ajuste a mano, con su motivo (corregir un error, o cargar un saldo que se llevaba en una hoja de cálculo).
	function modalAjusteSaldo(c) {
		modal("<h3>" + esc(c ? sprintf(__("Adjust the balance of %s", "dox-pos"), c.name || c.phone) : __("Load a balance", "dox-pos")) + '</h3><p class="mp">' + esc(c ? sprintf(__("Balance now: %s. Write a negative amount to lower it.", "dox-pos"), dinero(c.balance)) : __("For a balance you kept somewhere else (a spreadsheet, a notebook). It does not count as a sale: that money already came in.", "dox-pos")) + "</p>" +
			(c ? "" : '<div class="g2"><div class="field"><label for="ma-tel">' + esc(__("Customer phone", "dox-pos")) + '</label><input id="ma-tel" inputmode="tel" autocomplete="off"></div><div class="field"><label for="ma-nom">' + esc(__("Name", "dox-pos")) + '</label><input id="ma-nom" autocomplete="off"></div></div>') +
			'<div class="field mt"><label for="ma-v">' + esc(__("Amount", "dox-pos")) + '</label><input id="ma-v" inputmode="text" placeholder="0" autocomplete="off"></div><div class="field mt"><label for="ma-n">' + esc(__("Why", "dox-pos")) + '</label><input id="ma-n" placeholder="' + esc(c ? __("Correction", "dox-pos") : __("Balance carried over from the spreadsheet", "dox-pos")) + '"></div>' +
			'<div class="mbtn"><button type="button" class="go" id="m-ok">' + esc(__("Save", "dox-pos")) + '</button><button type="button" class="go alt" id="m-no">' + esc(__("Cancel", "dox-pos")) + "</button></div>");
		$("#m-no").onclick = () => (c ? verClienta(c.key) : cerrarModal());
		let guardando = false;
		$("#m-ok").onclick = async () => {
			if (guardando) return;
			const raw = $("#ma-v").value.trim();
			const neg = /^[-−]/.test(raw);
			const v = num(raw.replace(/^[-−]/, ""));
			if (!v) { toast(__("Write the amount.", "dox-pos")); $("#ma-v").focus(); return; }
			if (!$("#ma-n").value.trim()) { toast(__("Write why: it stays in the history.", "dox-pos")); $("#ma-n").focus(); return; }
			const tel = c ? c.phone : $("#ma-tel").value.trim();
			if (!c && tel.replace(/\D/g, "").length < 7) { toast(__("Write the customer’s phone number.", "dox-pos")); $("#ma-tel").focus(); return; }
			guardando = true;
			const okBtn = $("#m-ok");
			if (okBtn) okBtn.disabled = true;
			try {
				const r = await post("credit/adjust", { phone: tel, name: c ? c.name : $("#ma-nom").value.trim(), amount: (neg ? "-" : "") + v, note: $("#ma-n").value.trim() });
				toast(sprintf(__("Saved. The balance is now %s.", "dox-pos"), dinero(r.balance)));
				verClienta(r.key);
				cargarHistorial();
			} catch (e) {
				guardando = false;
				if (okBtn && okBtn.isConnected) okBtn.disabled = false;
				if (e.message !== "sesion") toast(e.message);
			}
		};
	}
	vistaHistorial({ id: "saldo", cargar: () => api("credit/customers?q=" + encodeURIComponent(sa.q) + "&page=" + sa.page), pintar: pintarSaldos });
	vistaHistorial({ id: "mov", cargar: (a, b) => api("history/stock?from=" + a + "&to=" + b + "&q=" + encodeURIComponent(hi.q) + "&product=" + hi.producto + "&kind=" + hi.tipo + "&page=" + hi.page), pintar: pintarMovimientos });

	// ---------- los costos de golpe: el Excel del inventario con la columna Costo llena ----------
	async function subirCostos() {
		const inp = $("#e-costos-file");
		const f = inp.files && inp.files[0];
		inp.value = "";
		if (!f) return;
		const soltar = ocupar($("#e-costos"), __("Uploading\u2026", "dox-pos"));
		try {
			const fd = new FormData();
			fd.append("file", f, f.name);
			const r = await api("costs/import", { method: "POST", body: fd });
			let t = sprintf(_n("%d cost changed", "%d costs changed", r.updated, "dox-pos"), r.updated) + " " + sprintf(_n("out of %d row.", "out of %d rows.", r.rows, "dox-pos"), r.rows);
			if (r.same) t += " " + sprintf(_n("%d was already the same.", "%d were already the same.", r.same, "dox-pos"), r.same);
			if (r.skipped) t += " " + sprintf(_n("%d row with no cost (skipped).", "%d rows with no cost (skipped).", r.skipped, "dox-pos"), r.skipped);
			if (r.missing) t += " " + sprintf(_n("%d SKU is not in the store", "%d SKUs are not in the store", r.missing, "dox-pos"), r.missing) + (r.missing_list && r.missing_list.length ? ": " + r.missing_list.map(esc).join(", ") : "") + ".";
			modal("<h3>" + esc(__("Costs loaded", "dox-pos")) + '</h3><p class="mp">' + t + '</p><div class="mbtn"><button type="button" class="go alt" id="m-no">' + esc(__("Done", "dox-pos")) + "</button></div>");
			$("#m-no").onclick = cerrarModal;
		} catch (e) {
			if (e.message !== "sesion") toast(e.red ? __("No signal: the file could not be uploaded.", "dox-pos") : e.message);
		}
		soltar();
	}

	// ---------- el Panel ----------
	// Las cifras del día como cuadro de mando, para quien administra. Se piden al abrir la pestaña (de nuevo
	// si pasó medio minuto, o hubo una venta o un pedido tocado); "Actualizar" las pide ya mismo.
	const PDIAS = [7, 14, 30, 90];             // los tramos de la gráfica; el que no cabe en lo que trae el Panel se pide aparte
	const PDIAS_MEM = "dox-pos-panel-dias";    // el tramo elegido, que se recuerda en este navegador
	const pa = { at: 0, data: null, dias: 14, largo: null };
	try { const n = parseInt(localStorage.getItem(PDIAS_MEM), 10); if (PDIAS.indexOf(n) >= 0) pa.dias = n; } catch (e) { /* sin memoria: catorce días */ }
	const ventasN = (n) => sprintf(_n("%d sale", "%d sales", n, "dox-pos"), n);
	const unidadesN = (n) => sprintf(_n("%d unit", "%d units", n, "dox-pos"), n);
	async function cargarPanel(fuerza) {
		const box = $("#panel");
		if (!box) return;
		if (!fuerza && pa.data && Date.now() - pa.at < 30000) { pintarPanel(pa.data); return; }
		if (!pa.data) box.innerHTML = '<p class="empty">' + esc(__("Loading\u2026", "dox-pos")) + "</p>";
		box.style.opacity = ".6";
		try {
			pa.data = await api("dashboard");
			pa.at = Date.now();
			pa.largo = null; // el tramo largo se vuelve a pedir con las cifras nuevas
			pintarPanel(pa.data);
		} catch (e) {
			if (e.message !== "sesion") box.innerHTML = '<p class="empty">' + esc(e.red ? __("No signal: the dashboard reads from the shop.", "dox-pos") : e.message) + "</p>";
		}
		box.style.opacity = "";
	}
	const thumbHtml = (p) => '<span class="thumb sm">' + esc(iniciales(p.name)) + (p.image ? '<img alt="" loading="lazy" src="' + esc(p.image) + '">' : "") + "</span>";
	function pintarPanel(d) {
		const t = d.today, y = d.yesterday, w = d.week, m = d.month, p = d.pending;
		const conCosto = !!d.costs;
		const dif = (a, b) => { if (!(b > 0)) return ""; const pc = Math.round((a - b) / b * 100); return ' <em class="' + (pc >= 0 ? "up" : "down") + '">' + (pc >= 0 ? "+" : "\u2212") + Math.abs(pc) + "\u00a0%</em>"; };
		const byCur = Array.isArray(p.by_currency) ? p.by_currency.filter((c) => (c.cod || 0) + (c.holds || 0) > 0 || (c.cod_n || 0) + (c.holds_n || 0) > 0) : [];
		const cobrarVal = byCur.length > 1
			? byCur.map((c) => enMoneda(c.currency, () => dinero((c.cod || 0) + (c.holds || 0)))).join(" + ")
			: (byCur.length === 1 ? enMoneda(byCur[0].currency, () => dinero((byCur[0].cod || 0) + (byCur[0].holds || 0))) : dinero((p.cod || 0) + (p.holds || 0)));
		const cobrarSub = byCur.length > 1
			? byCur.map((c) => enMoneda(c.currency, () => sprintf(__("cash on delivery %1$s (%2$d) · layaway %3$s (%4$d)", "dox-pos"), dinero(c.cod || 0), c.cod_n || 0, dinero(c.holds || 0), c.holds_n || 0))).join(" · ")
			: (byCur.length === 1
				? enMoneda(byCur[0].currency, () => sprintf(__("cash on delivery %1$s (%2$d) · layaway %3$s (%4$d)", "dox-pos"), dinero(byCur[0].cod || 0), byCur[0].cod_n || 0, dinero(byCur[0].holds || 0), byCur[0].holds_n || 0))
				: sprintf(__("cash on delivery %1$s (%2$d) · layaway %3$s (%4$d)", "dox-pos"), dinero(p.cod || 0), p.cod_n || 0, dinero(p.holds || 0), p.holds_n || 0));
		let h = '<div class="pnl-head"><p class="hsub">' + esc(d.date_label) + '</p><button type="button" class="mini" id="pnl-ref">' + esc(__("Refresh", "dox-pos")) + "</button></div>";
		// Lo de hoy, en grande: lo que se vendió, lo que dejó y lo que falta por cobrar (separado por moneda).
		h += '<div class="kpis big">' +
			kpi(dinero(t.sold), __("Sold today", "dox-pos"), ventasN(t.orders) + " · " + unidadesN(t.units) + " · " + sprintf(__("yesterday %s", "dox-pos"), dinero(y.sold)), "historial/ventas/hoy") +
			(conCosto ? kpi(dinero(t.profit || 0), __("Profit today", "dox-pos"), [t.margin !== null && t.margin !== undefined ? sprintf(__("%d %% margin", "dox-pos"), t.margin) : "", t.no_cost_n ? sprintf(_n("%d sale with no cost", "%d sales with no cost", t.no_cost_n, "dox-pos"), t.no_cost_n) : "", d.losses && ((t.losses_total !== undefined ? t.losses_total : t.loss) > 0) ? sprintf(__("losses %s", "dox-pos"), dinero(t.losses_total !== undefined ? t.losses_total : t.loss)) : (d.losses && (t.writeoff_units || 0) > 0 ? sprintf(_n("%d unit written off", "%d units written off", t.writeoff_units, "dox-pos"), t.writeoff_units) : "")].filter(Boolean).join(" · "), "historial/caja") : "") +
			kpi(cobrarVal, __("To collect", "dox-pos"), cobrarSub, "pedidos") +
			"</div>";
		// La semana, el mes y lo que añadan los módulos: una franja seguida, que no deja huecos aunque cambie el número de casillas.
		h += '<div class="kstrip">' +
			ks(dinero(w.sold), __("This week", "dox-pos"), dif(w.sold, w.prev), ventasN(w.orders) + " · " + sprintf(__("last week at this point: %s", "dox-pos"), dinero(w.prev)), "historial/ventas/semana") +
			ks(dinero(m.sold), __("This month", "dox-pos"), dif(m.sold, m.prev), ventasN(m.orders) + " · " + sprintf(__("last month at this point: %s", "dox-pos"), dinero(m.prev)), "historial/ventas/mes") +
			(d.extra || []).map((x) => ks(x.money !== undefined && x.money !== null ? enMoneda(x.currency || "", () => dinero(x.money)) : esc(x.text || ""), x.label || "", "", x.sub || "", x.go || "")).join("") +
			"</div>";
		// La gráfica va aparte, que se repinta sola al cambiar de tramo.
		h += '<div class="pcard pchart" id="pnl-graf"></div>';
		h += '<div class="pgrid"><div class="pcard pmain"><h4>' + esc(__("Best sellers", "dox-pos")) + '<span class="cnt">' + esc(__("last 30 days", "dox-pos")) + "</span></h4>" +
			(d.top.length ? '<ul class="bl ptop">' + d.top.map((x) => "<li>" + thumbHtml(x) + '<button type="button" class="lnk n" data-prod="' + x.id + '">' + esc(x.name) + "</button><span>" + esc(unidadesN(x.units)) + " · <b>" + dinero(x.total) + "</b></span></li>").join("") + "</ul>" : '<p class="empty">' + esc(__("No sales in the last 30 days.", "dox-pos")) + "</p>") + "</div>";
		h += '<div class="pside"><div class="pcard"><h4>' + esc(__("Collected today", "dox-pos")) + '<span class="cnt">' + dinero(t.cashed) + "</span></h4>" +
			(d.methods.length ? '<ul class="bl">' + d.methods.map((x) => "<li><span>" + esc(x.name) + "</span><span>" + esc(ventasN(x.n)) + " · <b>" + dinero(x.total) + "</b></span></li>").join("") + "</ul>" : '<p class="empty">' + esc(__("Nothing collected yet today.", "dox-pos")) + "</p>") + "</div>";
		// Los apartados que vencen pronto (y los vencidos con abonos): cada fila se pinta en la moneda del pedido.
		const lay = d.layaways || [];
		if (lay.length) {
			h += '<div class="pcard"><h4>' + esc(__("Layaways due soon", "dox-pos")) + '<span class="cnt">' + lay.length + '</span></h4><ul class="bl playa">' + lay.map((x) =>
				enMoneda(x.currency || "", () =>
					'<li><span><button type="button" class="lnk" data-ver="' + x.id + '">' + esc((x.customer || __("No name", "dox-pos")) + " · #" + x.number) + '</button><br><span class="sub">' +
					(x.expired ? '<span class="tag r">' + esc(__("Expired", "dox-pos")) + "</span> " : esc(x.hours_left <= 48 ? sprintf(__("in %d h", "dox-pos"), x.hours_left) : x.due) + " · ") +
					esc(x.deposited ? sprintf(__("deposited %s", "dox-pos"), dinero(x.deposited)) : __("no deposit", "dox-pos")) + "</span></span>" +
					"<span><b>" + esc(sprintf(__("left %s", "dox-pos"), dinero(x.remaining))) + "</b>" + (x.whatsapp ? ' <a class="mini sec" href="' + esc(x.whatsapp) + '" target="_blank" rel="noopener">' + esc(MSG.name) + "</a>" : "") + "</span></li>"
				)).join("") + "</ul></div>";
		}
		const pend = [[__("To ship", "dox-pos"), p.por_enviar, "por_enviar"], [__("On the way", "dox-pos"), p.enviado, "enviado"], [__("Layaways", "dox-pos"), p.apartado, "apartado"], [__("Payments to confirm", "dox-pos"), p.por_confirmar, "por_confirmar"], [__("Website orders unpaid", "dox-pos"), p.sin_pagar, "sin_pagar"]].filter((f) => f[1] > 0);
		h += '<div class="pcard"><h4>' + esc(__("Orders to handle", "dox-pos")) + "</h4>" +
			(pend.length ? '<ul class="bl">' + pend.map((f) => '<li><button type="button" class="lnk" data-go="pedidos/' + f[2] + '">' + esc(f[0]) + "</button><span><b>" + f[1] + "</b></span></li>").join("") + "</ul>" : '<p class="empty">' + esc(__("Nothing pending.", "dox-pos")) + "</p>") + "</div>";
		h += '<div class="pcard"><h4>' + esc(__("Stock", "dox-pos")) + '</h4><ul class="bl"><li><button type="button" class="lnk" data-go="entrada">' + esc(__("Units in stock", "dox-pos")) + "</button><span><b>" + (miles(d.stock.units) || "0") + "</b></span></li><li><span>" + esc(__("Products out of stock", "dox-pos")) + "</span><span><b>" + (miles(d.stock.out) || "0") + "</b></span></li></ul></div>";
		h += "</div></div>";
		const box = $("#panel");
		box.innerHTML = h;
		$("#pnl-ref").onclick = () => cargarPanel(true);
		box.querySelectorAll("[data-go]").forEach((el) => {
			el.onclick = () => ir(el.dataset.go);
			el.onkeydown = (e) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); ir(el.dataset.go); } };
		});
		pintarGrafica();
		if (pa.dias > (pa.data.series || []).length && !pa.largo) verDias(pa.dias); // el tramo largo que se quedó recordado
	}
	// Los días que se están viendo: del tramo largo si hace falta y ya está pedido, y si no de lo que trajo el Panel.
	function serieDias() {
		const s = (pa.largo && pa.largo.length >= pa.dias) ? pa.largo : ((pa.data && pa.data.series) || []);
		return s.slice(Math.max(0, s.length - pa.dias));
	}
	// La gráfica: la cifra del tramo con su rótulo, los botones de los días y las barras.
	function graficaHtml() {
		const s = serieDias();
		const n = s.length;
		if (!n) return "";
		const total = s.reduce((a, x) => a + x.total, 0);
		const nv = s.reduce((a, x) => a + x.n, 0);
		const max = Math.max(1, ...s.map((x) => x.total));
		// Con muchas barras: más finas, más juntas y con el día debajo solo cada tantas, que si no se pisan en 320-390px.
		const paso = n <= 14 ? 1 : (n <= 31 ? 5 : 15);
		const ancho = n <= 7 ? 72 : (n <= 14 ? 34 : (n <= 31 ? 22 : 12));
		const sep = n <= 14 ? 5 : (n <= 31 ? 3 : 1);
		const dia = (iso) => (n <= 31 ? parseInt(iso.slice(8), 10) : parseInt(iso.slice(8), 10) + "/" + parseInt(iso.slice(5, 7), 10));
		// El botón marcado es el del tramo que se ve de verdad, no el que se pidió: si la tienda no contesta, no miente.
		let h = '<div class="pch"><div class="pchn"><b>' + dinero(total) + "</b><span>" + esc(sprintf(__("sold in the last %d days", "dox-pos"), n)) + "</span><i>" +
			esc(ventasN(nv) + " · " + sprintf(__("%s a day", "dox-pos"), dinero(total / n))) + "</i></div>" +
			'<div class="seg pdays">' + PDIAS.map((x) => '<button type="button" data-d="' + x + '" aria-pressed="' + (x === n) + '" aria-label="' + esc(sprintf(_n("%d day", "%d days", x, "dox-pos"), x)) + '">' + x + "</button>").join("") + "</div></div>";
		h += '<div class="pbars' + (n > 14 ? " dense" : "") + '" style="--sep:' + sep + "px;--bw:" + ancho + 'px">' + s.map((x, i) => '<div class="pbar' + (i === n - 1 ? " now" : "") + '" title="' + esc(diaBonito(x.day) + ": " + dinero(x.total) + " · " + ventasN(x.n)) + '"><i style="--h:' + Math.round(x.total / max * 100) + '%"></i><span>' + ((n - 1 - i) % paso === 0 ? esc(String(dia(x.day))) : "") + "</span></div>").join("") + "</div>";
		return h;
	}
	function pintarGrafica() {
		const caja = $("#pnl-graf");
		if (!caja) return;
		caja.innerHTML = graficaHtml();
		caja.querySelectorAll(".pdays button").forEach((b) => { b.onclick = () => verDias(parseInt(b.dataset.d, 10)); });
	}
	// Cambiar de tramo: los cortos ya vienen con el Panel; el largo se pide una vez y se guarda.
	let diasSeq = 0;
	async function verDias(n) {
		if (!pa.data) return;
		const seq = ++diasSeq;
		const caja = $("#pnl-graf");
		if (n > (pa.data.series || []).length && (!pa.largo || pa.largo.length < n)) {
			if (caja) caja.style.opacity = ".6";
			try {
				const r = await api("dashboard/series?days=" + n);
				if (seq !== diasSeq) return;
				pa.largo = r.series || [];
			} catch (e) {
				if (seq === diasSeq && e.message !== "sesion") toast(e.red ? __("No signal: the dashboard reads from the shop.", "dox-pos") : e.message);
				return;
			} finally {
				if (caja && seq === diasSeq) caja.style.opacity = "";
			}
		} else if (caja) {
			caja.style.opacity = "";
		}
		if (seq !== diasSeq) return;
		pa.dias = n;
		try { localStorage.setItem(PDIAS_MEM, String(n)); } catch (e) { /* sin memoria: no se recuerda el tramo */ }
		pintarGrafica();
	}
	// Abre una pestaña como lo haría el #: "pedidos", "historial/ventas/semana"...
	function ir(donde) {
		if (donde.split("/")[0] === "vender") { $('#tabs button[data-t="vender"]').click(); return; }
		if (location.hash === "#" + donde) abrirDesdeHash(); else location.hash = "#" + donde; // El cambio de # ya abre la pestaña.
	}

	// ---------- pestañas y arranque ----------
	// Cada pestaña se registra con lo que hace al abrirse, lo que añade al # y cómo lee lo que venga en el #.
	// Las del núcleo van aquí; los añadidos (el Pro) registran las suyas con DoxPOS.pestaña().
	const pestañas = {};
	function pestaña(def) { pestañas[def.id] = def; }
	// Avisos entre módulos: "arranque" (todo listo), "pedido" (hubo una acción sobre un pedido) y "pestaña" (cambió).
	const oyentes = {};
	function on(ev, fn) { (oyentes[ev] = oyentes[ev] || []).push(fn); }
	function emit(ev, d) { (oyentes[ev] || []).forEach((fn) => { try { fn(d); } catch (e) { console.error(e); } }); }
	pestaña({ id: "entrada", abrir: () => { cargarEntradas(); if (!st.cat.items.length && !inputDe("entrada").value.trim()) mostrarCatalogo(); } }); // El catálogo se pide la primera vez que se abre.
	pestaña({
		id: "pedidos",
		abrir: cargarPedidos,
		hash: () => st.pedEstado || "",
		desdeHash(est) {
			const validos = ["por_enviar", "apartado", "por_confirmar", "enviado", "sin_pagar", "entregado"];
			st.pedEstado = validos.includes(est) ? est : "";
			if (st.pedEstado && $("#ped-q") && $("#ped-q").value.trim()) { $("#ped-q").value = ""; st.pedQ = ""; }
		},
	});
	pestaña({ id: "producto", abrir: () => {
		abrirProducto();
		// Abre con la lista: la primera vez se pide (luego se queda como estaba, también la ficha abierta).
		if (pr.modo === "editar" && !pr.edit && !$("#p-res").children.length) buscarProductos(1);
	} });
	pestaña({ id: "panel", abrir: () => cargarPanel(false) });
	on("pedido", () => { pa.at = 0; }); // Un pedido tocado: el Panel se vuelve a pedir al abrirlo.
	pestaña({
		id: "historial",
		abrir: cargarHistorial,
		hash: () => (hi.vista !== "ventas" ? hi.vista : ""),
		// #historial/mov, #historial/ventas/2026-09-05 (las ventas de un día) o #historial/ventas/semana.
		desdeHash(vista, extra) {
			if (vistasHist[vista]) { hi.vista = vista; document.querySelectorAll("#h-vista button").forEach((x) => x.setAttribute("aria-pressed", x.dataset.v === vista)); }
			const per = /^\d{4}-\d{2}-\d{2}$/.test(extra || "") ? "fechas" : (["hoy", "semana", "mes"].includes(extra) ? extra : "");
			if (per) {
				hi.periodo = per;
				if (per === "fechas") { hi.desde = extra; hi.hasta = extra; ["#h-desde", "#h-hasta"].forEach((sel) => { const el = $(sel); if (el) el.value = extra; }); }
				document.querySelectorAll("#h-periodo button").forEach((x) => x.setAttribute("aria-pressed", x.dataset.p === per));
				const fx = $("#h-fechas");
				if (fx) fx.hidden = per !== "fechas";
			}
		},
	});
	// La dirección lleva dónde se está (#asistente/chat, #historial/caja; Vender va sin nada) para que una
	// recarga vuelva al mismo sitio. replaceState: no se ensucia el historial del navegador con cada toque.
	function fijarHash() {
		let h = st.tab === "vender" ? "" : st.tab;
		const def = pestañas[st.tab];
		const sub = h && def && def.hash ? def.hash() : "";
		if (sub) h += "/" + sub;
		const want = h ? "#" + h : "";
		if (location.hash !== want) history.replaceState(null, "", location.pathname + location.search + want);
	}
	// Abre lo que diga la dirección: la pestaña y su vista, y, si viene, el pedido (#pedidos/123) o la ficha
	// de un producto (#producto/123). Así los enlaces del correo del resumen llegan a donde apuntan, se
	// abra la caja de cero o ya estuviera abierta.
	function abrirDesdeHash(inicial) {
		const [tabH, vistaH, extraH] = location.hash.replace(/^#/, "").split("/");
		if (!tabH && inicial === true && cfg.open_tab && cfg.open_tab !== "vender") { // Sin # al entrar: la pestaña que diga la configuración (el Panel para quien administra).
			let t0 = null;
			try { t0 = document.querySelector('#tabs button[data-t="' + cssEsc(cfg.open_tab) + '"]'); } catch (e) { return; }
			if (t0) setTimeout(() => t0.click(), 0);
			return;
		}
		if (!tabH || tabH === "vender") return;
		let t = null;
		try { t = document.querySelector('#tabs button[data-t="' + cssEsc(tabH) + '"]'); } catch (e) { return; }
		if (!t) return;
		const idH = /^\d+$/.test(vistaH || "") ? +vistaH : 0;
		const def = pestañas[tabH];
		if (def && def.desdeHash) def.desdeHash(vistaH || "", extraH || "");
		setTimeout(() => {
			t.click();
			if (tabH === "pedidos" && idH) verPedido(idH);
			if (tabH === "producto" && idH) verProducto(idH); // La tarjeta; desde ahí, Editar.
		}, 0);
	}
	function init() {
		// Cerrar el aviso de varios idiomas o monedas sin el Pro (includes/international-notice.php): una marca en el usuario.
		document.addEventListener("click", (e) => {
			const b = e.target.closest && e.target.closest(".dox-intl-close");
			if (!b) return;
			const box = b.closest(".dox-intl-notice");
			if (box) box.remove();
			api("notices/international", { method: "POST" }).catch(() => {});
		});
		document.querySelectorAll("#tabs button").forEach((b) => {
			b.onclick = () => {
				st.tab = b.dataset.t;
				document.querySelectorAll("#tabs button").forEach((x) => x.setAttribute("aria-pressed", x === b));
				document.querySelectorAll("section.tab").forEach((el) => { el.hidden = el.id !== "t-" + st.tab; });
				fijarHash();
				const def = pestañas[st.tab];
				if (def && def.abrir) def.abrir();
				emit("pestaña", st.tab);
			};
		});
		if (hayProducto()) {
			const file = $("#p-file");
			file.addEventListener("change", () => { agregarArchivos(file.files); file.value = ""; });
			const zona = $("#p-fotos");
			zona.addEventListener("dragover", (e) => { e.preventDefault(); zona.classList.add("over"); });
			zona.addEventListener("dragleave", () => zona.classList.remove("over"));
			zona.addEventListener("drop", (e) => { e.preventDefault(); zona.classList.remove("over"); if (e.dataTransfer) agregarArchivos(e.dataTransfer.files); });
			$("#p-nom").addEventListener("input", () => { pintarResumenProducto(); programarNombre(); });
			$("#p-precio").addEventListener("input", () => { formatearPrecio(); pintarResumenProducto(); });
			if ($("#p-oferta")) $("#p-oferta").addEventListener("input", () => { formatearPrecio(); pintarResumenProducto(); });
			if ($("#p-costo")) $("#p-costo").addEventListener("input", () => { formatearPrecio(); pintarResumenProducto(); });
			if ($("#p-duplicar")) $("#p-duplicar").onclick = async () => {
				if (!pr.edit) return;
				if (fichaConCambios() && !(await preguntar(__("You have unsaved changes in this product. Create a similar product without saving them?", "dox-pos"), __("Yes, create similar", "dox-pos"), __("No", "dox-pos")))) return;
				duplicarProducto(pr.edit);
			};
			["#p-peso", "#p-largo", "#p-ancho", "#p-alto"].forEach((q) => { if ($(q)) $(q).addEventListener("input", () => { pintarPaquetes(); pintarResumenProducto(); }); });
			$("#p-desc").addEventListener("input", programarBorrador);
			if ($("#p-corta")) $("#p-corta").addEventListener("input", programarBorrador);
			$("#p-pub").addEventListener("change", programarBorrador);
			$("#p-sku").addEventListener("input", comprobarCodigo);
			$("#p-vaciar").onclick = vaciarProducto;
			$("#p-color-add").onclick = añadirColorNuevo;
			if ($("#p-convertir-btn")) {
				$("#p-convertir-btn").onclick = () => {
					if (!pr.edit || pr.edit.type !== "simple") return;
					if (!pr.convertir) {
						pr.convertir = true;
					} else {
						pr.convertir = false;
						pr.tallas = [];
						pr.colores = [];
						pr.grupos = {};
						pr.totales = {};
						pr.real = new Set();
						pr.realQty = {};
						pr.fotos.forEach((f) => { f.color = ""; });
						pr.qty = {};
						Object.keys(pr.edit.qty || {}).forEach((ck) => { Object.keys(pr.edit.qty[ck] || {}).forEach((sid) => { pr.qty[qKey(ck, sid)] = Math.max(0, uds0(pr.edit.qty[ck][sid])); }); });
					}
					pintarProducto();
				};
			}
			$("#p-cat-add").onclick = añadirCategoriaNueva;
			emit("productoListo", {}); // El formulario ya está cableado: los añadidos enganchan los suyos (el Pro: pestañas de idioma, precios por zona).
			$("#p-talla-add").onclick = añadirTallaNueva;
			$("#p-talla-nom").addEventListener("keydown", (e) => { if (e.key === "Enter") { e.preventDefault(); añadirTallaNueva(); } });
			$("#p-cat-nom").addEventListener("keydown", (e) => { if (e.key === "Enter") { e.preventDefault(); añadirCategoriaNueva(); } });
			$("#p-color-nom").addEventListener("keydown", (e) => { if (e.key === "Enter") { e.preventDefault(); añadirColorNuevo(); } });
			$("#p-crear").onclick = crearProducto;
			$("#p-nuevo").onclick = nuevoProducto;
			if ($("#p-etiquetas")) $("#p-etiquetas").onclick = modalEtiquetas;
			$("#p-atras").onclick = salirDeFicha;
			if ($("#p-trash")) $("#p-trash").onclick = papeleraProducto;
			if ($("#p-trashlink")) $("#p-trashlink").onclick = abrirPapelera;
			if ($("#p-trash-back")) $("#p-trash-back").onclick = () => { pr.papelera = false; pintarModo(); buscarProductos(pr.ppage || 1); };
			if ($("#p-trash-q")) $("#p-trash-q").addEventListener("input", programarBusquedaPapelera);
			if ($("#p-trash-more")) $("#p-trash-more").onclick = masPapelera;
			pintarModo();
			$("#p-q").addEventListener("input", programarBusquedaProducto);
		}
		if (hayHistorial()) {
			document.querySelectorAll("#h-periodo button").forEach((b) => {
				b.onclick = () => {
					hi.periodo = b.dataset.p;
					document.querySelectorAll("#h-periodo button").forEach((x) => x.setAttribute("aria-pressed", x === b));
					$("#h-fechas").hidden = hi.periodo !== "fechas";
					hi.page = 1;
					cargarHistorial();
				};
			});
			["#h-desde", "#h-hasta"].forEach((sel) => {
				const el = $(sel);
				if (!el) return;
				el.value = fechaISO(hoyTienda());
				el.addEventListener("change", () => { hi.desde = $("#h-desde").value; hi.hasta = $("#h-hasta").value; hi.page = 1; cargarHistorial(); });
			});
			document.querySelectorAll("#h-vista button").forEach((b) => {
				b.onclick = () => {
					hi.vista = b.dataset.v;
					document.querySelectorAll("#h-vista button").forEach((x) => x.setAttribute("aria-pressed", x === b));
					hi.page = 1;
					fijarHash();
					cargarHistorial();
				};
			});
			pintarTipos();
			let hqTimer = null;
			$("#h-q").addEventListener("input", () => { clearTimeout(hqTimer); hqTimer = setTimeout(() => { hi.q = $("#h-q").value.trim(); hi.page = 1; cargarHistorial(); }, 300); });
		}
		vestirPestanas();
		armarBarraMovil();
		emit("arranque"); // Los añadidos enganchan lo suyo (el Pro: el chat, la insignia, el aviso de demostración).
		abrirDesdeHash(true);
		// Y si cambia el # con la caja ya abierta (el enlace del correo cae en esta misma pestaña, o
		// se toca "atrás"), se abre lo que pida sin recargar.
		window.addEventListener("hashchange", abrirDesdeHash);
		// En pantalla estrecha cada pestaña enseña una columna: buscar, o el pedido (o lo que llegó).
		[["#paneseg", "#col-cat", "#col-ord"], ["#paneseg2", "#col-cat2", "#col-ord2"]].forEach(([seg, cat, ord]) => {
			document.querySelectorAll(seg + " button").forEach((b) => {
				b.onclick = () => {
					document.querySelectorAll(seg + " button").forEach((x) => x.setAttribute("aria-pressed", x === b));
					$(cat).dataset.off = b.dataset.p === "buscar" ? "0" : "1";
					$(ord).dataset.off = b.dataset.p === "pedido" ? "0" : "1";
					if (b.dataset.p === "pedido") { const sc = $(ord + " .scroll"); if (sc) sc.scrollTop = 0; }
					pintarCestas();
				};
			});
			$(cat).dataset.off = "0";
			$(ord).dataset.off = "1";
		});
		$("#cesta").onclick = () => verPane("#paneseg", "pedido");
		$("#cesta2").onclick = () => {
			const irEntradas = $("#cesta2").dataset.modo === "entradas";
			verPane("#paneseg2", "pedido");
			if (irEntradas && $("#entradas")) {
				const grp = $("#entradas").closest(".grp") || $("#entradas");
				setTimeout(() => grp.scrollIntoView({ block: "start", behavior: "smooth" }), 50);
			}
		};
		document.querySelectorAll(".volver .atras").forEach((b) => { b.onclick = () => verPane(b.dataset.seg, "buscar"); });
		$("#vaciar").onclick = () => preguntar(__("Empty the order? The products and the customer details are removed.", "dox-pos"), __("Empty all", "dox-pos"), __("Cancel", "dox-pos")).then((ok) => { if (ok) limpiarPedido(); });
		$("#vaciar2").onclick = () => {
			const u = st.entrada.reduce((a, l) => a + l.n, 0);
			preguntar(sprintf(_n("Empty all? The %d unit you added is removed. The stock does not change.", "Empty all? The %d units you added are removed. The stock does not change.", u, "dox-pos"), u), __("Empty all", "dox-pos"), __("Cancel", "dox-pos")).then((ok) => {
				if (!ok) return;
				st.entrada = [];
				pintarTodo();
				verPane("#paneseg2", "buscar");
			});
		};
		if ($("#e-costos2")) $("#e-costos2").onclick = () => $("#e-costos").click();
		pintarCestas();
		$("#q").addEventListener("input", () => programar("venta"));
		$("#q2").addEventListener("input", () => programar("entrada"));
		// Inventario: al llegar abajo de la lista del catálogo, la siguiente página.
		listaDe("entrada").parentElement.addEventListener("scroll", (e) => { const el = e.target; if (st.catOn && st.cat.more && !st.cat.loading && el.scrollTop + el.clientHeight >= el.scrollHeight - 240) mostrarCatalogo(true); });
		["#f-desc", "#f-env"].forEach((s) => $(s).addEventListener("input", () => { pintarSum(); programarBorradorVenta(); }));
		["#f-nom", "#f-tel", "#f-mail", "#f-doc", "#f-ciu", "#f-dir", "#f-cp", "#f-nota"].forEach((s) => { if ($(s)) $(s).addEventListener("input", programarBorradorVenta); });
		if ($("#f-mail")) $("#f-mail").addEventListener("input", () => $("#f-mail").closest(".field").classList.remove("bad"));
		if ($("#f-dep")) $("#f-dep").addEventListener("change", programarBorradorVenta);
		$("#f-tel").addEventListener("input", programarSaldo);
		$("#f-libre").onclick = modalLibre;
		["#f-ciu", "#f-dir", "#f-cp"].forEach((s) => { if ($(s)) $(s).addEventListener("input", () => { programarEnvio(); programarImpuesto(); pintarClienteAuto(); }); });
		if ($("#f-dep")) $("#f-dep").addEventListener("change", pintarClienteAuto);
		$("#f-ciu").addEventListener("change", fijarCiudad); // Al salir del campo o al elegir la sugerencia.
		// Los costos de envío se ponen sin salir de la caja (quien administra): el engranaje y el enlace del envío de la venta.
		armarHoja();
		armarEngranaje();
		if ($("#f-envio-cfg")) $("#f-envio-cfg").onclick = abrirCostos;
		document.addEventListener("keydown", (e) => { if (e.key === "Escape" && hojaAbierta() && $("#modal").hidden && (!$("#gearmenu") || $("#gearmenu").hidden)) volver(); });
		$("#reg").onclick = () => cerrar(false);
		if ($("#f-otrodia")) $("#f-otrodia").onclick = () => {
			const abierto = $("#f-otrodia-box").hidden;
			ponerOtroDia(abierto);
			if (abierto) $("#f-od-fecha").focus();
		};
		$("#apartar").onclick = () => {
			if (otroDiaAbierto()) {
				toast(__("A layaway cannot be from another day. Close \u201cSale from another day\u201d first.", "dox-pos"));
				return;
			}
			if (!$("#f-tel").value.trim()) {
				toast(__("A layaway needs the customer\u2019s phone number.", "dox-pos"));
				$("#f-tel").focus();
				return;
			}
			modalApartar();
		};
		$("#reg2").onclick = guardarEntrada;
		if ($("#baja2")) $("#baja2").onclick = modalBaja;
		if ($("#e-costos")) {
			$("#e-costos").onclick = () => $("#e-costos-file").click();
			$("#e-costos-file").addEventListener("change", subirCostos);
		}
		// Mientras la ventana se cierra, un segundo toque (doble clic, dedo nervioso) no llega a sus botones:
		// el primero ya hizo lo suyo y el segundo apuntaría el abono o la línea otra vez.
		$("#modal").addEventListener("click", (e) => { if ($("#modal").classList.contains("out")) { e.stopImmediatePropagation(); e.preventDefault(); } }, true);
		let modalFondo = false; // Evita cerrar la ventana al soltar fuera tras seleccionar texto dentro.
		$("#modal").addEventListener("pointerdown", (e) => { modalFondo = e.target === $("#modal"); });
		$("#modal").addEventListener("click", (e) => { if (e.target === $("#modal") && modalFondo) cerrarModal(); modalFondo = false; });
		// Enter en un campo de la ventana hace lo del botón principal, como en el Mostrador.
		$("#modal").addEventListener("keydown", (e) => {
			if (e.key !== "Enter" || e.isComposing || e.target.tagName !== "INPUT" || /^(checkbox|radio|file)$/.test(e.target.type)) return;
			const ok = $("#m-ok");
			if (ok && !ok.disabled) { e.preventDefault(); ok.click(); }
		});
		// Tocar el número o los productos de un pedido (en Pedidos, Historial u Hoy) abre su detalle.
		// Solo cuando el atributo trae el número del pedido: un data-ver vacío es otro botón
		// (los añadidos usan sus propios atributos) y no tiene que abrir ninguna ficha.
		document.addEventListener("click", (e) => { const b = e.target.closest("[data-ver]"); const id = b ? parseInt(b.dataset.ver, 10) : 0; if (b && id > 0) { e.preventDefault(); verPedido(id); } });
		// Un toque en cualquier parte de un pedido de la lista lo abre; los botones y enlaces de la fila
		// siguen haciendo lo suyo, y seleccionar texto (copiar un teléfono) no lo abre.
		$("#tped").addEventListener("click", (e) => {
			const fila = e.target.closest("tr[data-abre]");
			if (!fila || e.target.closest("button, a, input, select, textarea, label")) return;
			if (String(window.getSelection ? window.getSelection() : "").trim()) return;
			const id = parseInt(fila.dataset.abre, 10);
			if (id > 0) verPedido(id);
		});
		// Y tocar el nombre de un producto (en el resumen, los consejos o lo que se agota) abre su ficha.
		// Un producto nombrado en cualquier parte (el asistente, el historial): su tarjeta, sin salir de donde se está.
		document.addEventListener("click", (e) => { const b = e.target.closest("[data-prod]"); if (b) { e.preventDefault(); verProducto(+b.dataset.prod); } });
		document.addEventListener("keydown", (e) => { if (e.key === "Escape" && !$("#modal").hidden) cerrarModal(); });
		const hoy = new Date();
		$("#e-fec").value = hoy.getFullYear() + "-" + String(hoy.getMonth() + 1).padStart(2, "0") + "-" + String(hoy.getDate()).padStart(2, "0");
		pintarDepartamentos();
		restaurarBorradorVenta();
		pintarChips();
		pintarTodo();
		pintarEnvio();
		// Guardar el borrador inmediatamente si el usuario cambia a WhatsApp o cierra la pestaña antes del debounce.
		const flushBorrador = () => { if (borrVentaTimer) { clearTimeout(borrVentaTimer); borrVentaTimer = 0; guardarBorradorVenta(); } };
		window.addEventListener("pagehide", flushBorrador);
		document.addEventListener("visibilitychange", () => { if (document.visibilityState === "hidden") flushBorrador(); });
		// En móvil, detectar cuándo el teclado virtual está realmente abierto (sin falsos positivos por pinch-zoom) para ocultar #p-foot.
		if (window.visualViewport) {
			const kb = () => {
				const vv = window.visualViewport;
				document.body.classList.toggle("kb-open", (vv.scale || 1) < 1.05 && window.innerHeight - vv.height > 120);
			};
			window.visualViewport.addEventListener("resize", kb);
			window.addEventListener("orientationchange", () => setTimeout(kb, 250));
		}
		armarUnSoloToque();
		mostrarTop(); // Lo más vendido, mientras no se busque nada.
		listaDe("entrada").innerHTML = vacio(__("Search what arrived by name or SKU.", "dox-pos"));
		cargarPedidos();
		// Los eventos online/offline del navegador son solo una pista: se comprueba la red de verdad.
		window.addEventListener("online", () => { pintarCola(); vaciarCola(); });
		window.addEventListener("offline", () => { ping().then(pintarCola); });
		// Cada 30 segundos: si hay algo guardado se intenta mandar (salvo pausa por PIN); si no, y la caja cree que no hay red, se comprueba.
		setInterval(() => { if (!st.pinPausa && leerCola().length) vaciarCola(); else if (!conectado) ping(); }, 30000);
		on("pin:desbloqueado", (d) => {
			if (d && d.id) { cfg.user_id = Number(d.id); cfg.user = d.name || cfg.user; }
			st.pinPausa = false;
			pintarCola();
			if (leerCola().length) vaciarCola();
		});
		on("pin:bloqueado", () => {
			cfg.user_id = 0;
			cfg.user = "";
			pintarCola();
		});
		pintarCola();
		vaciarCola();
		// En el teléfono no: el buscador con el foco esconde la barra de abajo (como mientras se escribe) aunque el
		// teclado no salga, y la caja abría sin pestañas.
		if (!matchMedia("(pointer: coarse) and (max-width: 620px)").matches) $("#q").focus();
	}
	// Lo que los añadidos pueden usar (el Pro se cuelga de aquí). El script va al final del body y el arranque
	// (DoxPOS.arrancar(), un script en línea del handle dox-pos-start que depende de todos) se imprime después de
	// los añadidos, así que todo lo que toca ya existe y sus pestañas ya están registradas. Esperar a
	// DOMContentLoaded es una trampa con optimizadores que retrasan el JS (el evento ya pasó, o fingen readyState).
	window.DoxPOS = {
		cfg, M, MSG, $, esc, num, uds, miles, redondear, dinero, iniciales, miniatura, kpi, ks, chip, chips, uuid, ocupar,
		api, post, modal, cerrarModal, confirmar, preguntar, toast,
		verPedido, verProducto, editarDesdeLista, cargarPedidos, accion, modalEnvio, refrescarStock, buscarProductos, fijarHash, hayProducto,
		producto: { // El formulario de producto, para los añadidos que le suman campos.
			editado: () => pr.edit,                         // El producto abierto para editar (null al crear).
			huella: huellaProducto,                         // Cómo está la ficha ahora...
			limpio: () => huellaProducto() === pr.huella,   // ...si no tiene cambios sin guardar...
			fijarHuella: () => { pr.huella = huellaProducto(); }, // ...y tomar la de ahora como la guardada.
			borrador: programarBorrador,                    // Pedir que se guarde el borrador.
		},
		vistaHistorial, rangoHistorial, textoPeriodo, excelLink, consultaHistorial, diaBonito, listaHist,
		historial: { recargar: cargarHistorial }, // Para que un añadido pida volver a cargar la vista abierta.
		dineroB, numB, milesB, redondearB, enMoneda, // La moneda base y la de un pedido, para los añadidos.
		pestaña, on, emit, pestañaActual: () => st.tab, arrancar: init,
	};
})();
