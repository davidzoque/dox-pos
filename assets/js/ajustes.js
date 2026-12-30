/* Dox POS: la página de ajustes. Pestañas, vista previa en vivo, comprobación de la ruta
   mientras se escribe, cambios sin guardar y avisos. Sin jQuery: solo wp.media para el logo. */
(function () {
	"use strict";
	const cfg = window.DOX_POS_AJUSTES || {};
	const i18n = cfg.i18n || {};
	const defaults = cfg.defaults || {};
	const app = document.getElementById("dp-app");
	const form = document.getElementById("dp-form");
	const prev = document.getElementById("dp-preview");
	if (!app || !form || !prev) return;
	const $ = (s, el) => (el || app).querySelector(s);
	const $$ = (s, el) => Array.from((el || app).querySelectorAll(s));
	const esc = (s) => String(s == null ? "" : s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/"/g, "&quot;");

	const ICON = {
		check: '<path d="M20 6 9 17l-5-5"/>',
		x: '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
		alert: '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
	};
	const icon = (n) => '<svg class="dp-i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + ICON[n] + "</svg>";

	// ---------- la cabecera mide para que la vista previa se pegue debajo ----------
	const head = $(".dp-head");
	function medir() { app.style.setProperty("--dp-head-h", head.offsetHeight + "px"); }

	// ---------- pestañas ----------
	const tabs = $$(".dp-tab-btn");
	const panels = $$(".dp-panel");
	const ind = $(".dp-ind");
	// Qué vista previa enseña cada pestaña: lo dice el botón (data-view), así los añadidos traen la suya.
	const views = {};
	tabs.forEach((b) => { views[b.dataset.tab] = b.dataset.view || "caja"; });
	let current = "";
	function indicador() {
		const b = tabs.find((t) => t.dataset.tab === current);
		if (!b || !ind) return;
		ind.style.width = b.offsetWidth + "px";
		ind.style.transform = "translateX(" + b.offsetLeft + "px)";
	}
	function abrir(id, foco) {
		if (!views[id]) id = "marca";
		if (id === current) return;
		current = id;
		tabs.forEach((b) => {
			const on = b.dataset.tab === id;
			b.setAttribute("aria-selected", on ? "true" : "false");
			b.tabIndex = on ? 0 : -1;
			if (on && foco) b.focus();
		});
		panels.forEach((p) => { p.hidden = p.dataset.panel !== id; });
		$$(".dp-mock").forEach((m) => { m.hidden = m.dataset.view !== views[id]; });
		indicador();
		// Al guardar, WordPress vuelve a la dirección del campo _wp_http_referer: que traiga la pestaña.
		const u = new URL(location.href);
		u.searchParams.set("tab", id);
		u.searchParams.delete("settings-updated");
		const ref = form.querySelector('input[name="_wp_http_referer"]');
		if (ref) ref.value = u.pathname + u.search;
		history.replaceState(null, "", u);
	}
	tabs.forEach((b) => {
		b.addEventListener("click", () => abrir(b.dataset.tab, false));
		b.addEventListener("keydown", (e) => {
			const i = tabs.indexOf(b);
			let j = -1;
			if (e.key === "ArrowRight") j = (i + 1) % tabs.length;
			if (e.key === "ArrowLeft") j = (i - 1 + tabs.length) % tabs.length;
			if (e.key === "Home") j = 0;
			if (e.key === "End") j = tabs.length - 1;
			if (j >= 0) { e.preventDefault(); abrir(tabs[j].dataset.tab, true); }
		});
	});
	ind.classList.add("no-anim");
	abrir(new URL(location.href).searchParams.get("tab") || location.hash.replace("#", "") || "marca", false);
	medir();
	requestAnimationFrame(() => requestAnimationFrame(() => ind.classList.remove("no-anim")));
	addEventListener("resize", () => { medir(); indicador(); });
	if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => { medir(); indicador(); });

	// ---------- colores: las mismas reglas que dox_pos_theme_css() en PHP ----------
	function hex(v) {
		v = String(v || "").trim().toUpperCase();
		let m = v.match(/^#?([0-9A-F]{6})$/);
		if (m) return "#" + m[1];
		m = v.match(/^#?([0-9A-F])([0-9A-F])([0-9A-F])$/);
		return m ? "#" + m[1] + m[1] + m[2] + m[2] + m[3] + m[3] : "";
	}
	const rgb = (h) => [1, 3, 5].map((i) => parseInt(h.substr(i, 2), 16));
	function mix(a, b, t) {
		const A = rgb(a), B = rgb(b);
		return "#" + A.map((c, i) => Math.round(c * (1 - t) + B[i] * t).toString(16).padStart(2, "0")).join("").toUpperCase();
	}
	function luma(h) {
		const lin = (c) => { c /= 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
		const [r, g, b] = rgb(h);
		return 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);
	}
	const isDark = (h) => luma(h) < 0.25;
	const contraste = (a, b) => { const x = luma(a), y = luma(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
	// El primero que se lee sobre el fondo; si ninguno llega, el que más contrasta (dox_pos_readable).
	function legible(bg, cands, min) {
		let best = cands[0];
		for (const c of cands) {
			if (contraste(c, bg) >= min) return c;
			if (contraste(c, bg) > contraste(best, bg)) best = c;
		}
		return best;
	}
	// El color llevado hacia el negro (o el blanco, sobre fondo oscuro) hasta que se lea (dox_pos_toward).
	function hacia(color, bg, min) {
		const to = isDark(bg) ? "#FFFFFF" : "#000000";
		for (let i = 0; i <= 22; i++) {
			const x = mix(color, to, i * 0.04);
			if (contraste(x, bg) >= min) return x;
		}
		return mix(color, to, 0.92);
	}
	// Los colores de la caja a partir de los cinco del ajuste: dox_pos_theme_vars() en PHP, regla por regla
	// (tools/test-colors.js comprueba que los dos dan lo mismo).
	function temaVars(c) {
		const W = "#FFFFFF";
		const darkBg = isDark(c.bg), darkBar = isDark(c.bar), darkPrim = isDark(c.primary), darkSoft = isDark(c.soft);
		const surf = darkBg ? mix(c.bg, W, 0.06) : W;
		const brand = [c.primary, c.soft, c.ink];
		const tabOn = darkBar ? W : legible(c.bar, brand, 1.6);
		const onDark = contraste(c.ink, c.primary) >= 4.5 ? c.ink : "#141313";
		const whiteOn = contraste(W, c.primary);
		const badgePrim = contraste(c.primary, c.bar) >= 1.8;
		const barInk = darkBar ? W : legible(c.bar, brand, 4.5);
		const [r, g, b] = rgb(c.ink);
		const vars = {
			"--paper": c.bg, "--surface": surf, "--bar": c.bar, "--primary": c.primary, "--soft": c.soft, "--ink": c.ink,
			"--primary-ink": darkPrim ? W : c.ink,
			"--bar-ink": barInk,
			"--primary-text": hacia(c.primary, darkBg ? surf : c.bg, 4.5),
			"--soft-ink": darkSoft ? W : c.ink,
			"--soft-accent": darkSoft ? W : hacia(c.primary, c.soft, 3),
			"--tab-on": tabOn,
			"--tab-on-ink": darkBar ? c.bar : (isDark(tabOn) ? W : c.ink),
			"--sunk": darkBg ? mix(c.bg, W, 0.03) : mix(c.bg, c.ink, 0.03),
			"--line": darkBg ? mix(c.bg, W, 0.14) : mix(c.bg, c.ink, 0.12),
			"--faint": mix(c.bg, c.ink, darkBg ? 0.48 : 0.5),
			"--muted": mix(c.ink, c.bg, darkBg ? 0.28 : 0.12),
			"--warn-soft": mix(darkBg ? surf : c.bg, c.ink, 0.08),
			"--scrim": darkBg ? "rgba(0,0,0,.6)" : "rgba(" + r + "," + g + "," + b + ",.45)",
			"--primary-deep": mix(c.primary, "#000000", 0.12),
			"--primary-tint": mix(surf, c.primary, darkBg ? 0.16 : 0.12),
			"--primary-strong": hacia(c.primary, surf, 4.5),
			"--on-primary": whiteOn >= 2.25 ? W : onDark,
			"--on-primary-sm": whiteOn >= 4.5 ? W : onDark,
			"--bar-badge": badgePrim ? c.primary : barInk,
			"--bar-badge-ink": badgePrim ? (whiteOn >= 4.5 ? W : onDark) : c.bar,
		};
		if (darkBg) {
			const st = { ok: "#34D399", warn: "#FBBF24", bad: "#F87171", info: "#60A5FA", vio: "#A78BFA" };
			Object.keys(st).forEach((k) => {
				vars["--st-" + k] = st[k];
				vars["--st-" + k + "-soft"] = mix(surf, st[k], 0.16);
			});
			Object.assign(vars, {
				"--warn": c.ink,
				"--ok": "#4ADE80",
				"--ok-soft": mix(surf, "#4ADE80", 0.15),
				"--real": "#F0A3B0",
				"--real-soft": mix(surf, "#F0A3B0", 0.15),
				"--danger": "#EF4444",
				"--danger-ink": "#FCA5A5",
				"--danger-soft": mix(surf, "#EF4444", 0.16),
				"--danger-ring": "rgba(239,68,68,.25)",
				"--ch-wa": "#4ADE80",
				"--ch-ig": "#F472B6",
				"--ch-web": "#60A5FA",
				"--ch-per": "#FBBF24",
				"--on-solid": "#141313",
				"--ini-mix": "#FFFFFF",
				"--whisper": "0 1px 2px rgba(0,0,0,.3),0 4px 12px rgba(0,0,0,.25)",
				"color-scheme": "dark",
			});
		}
		return vars;
	}
	const swatches = $$(".dp-swatch");
	let prevKeys = [];
	swatches.forEach((t) => { t.dataset.last = hex($(".dp-hex", t).value) || t.dataset.default; });
	function pintarColores() {
		const c = {};
		swatches.forEach((t) => {
			const h = hex($(".dp-hex", t).value);
			if (h) t.dataset.last = h; // mientras se escribe un hex a medias, se queda el último válido
			c[t.dataset.key] = t.dataset.last;
			t.style.setProperty("--sw", c[t.dataset.key]);
			$('input[type="color"]', t).value = c[t.dataset.key];
		});
		const darkBar = isDark(c.bar);
		const vars = temaVars(c);
		// Al volver de un fondo oscuro a uno claro, limpiamos las variables semánticas oscuras sobrantes.
		prevKeys.forEach((k) => { if (!(k in vars)) prev.style.removeProperty(k); });
		prevKeys = Object.keys(vars);
		prevKeys.forEach((k) => prev.style.setProperty(k, vars[k]));
		const tile = $("#dp-logo-tile");
		if (tile) { tile.style.setProperty("--tile", c.bar); tile.style.color = darkBar ? "#fff" : "rgba(0,0,0,.6)"; }
		const reset = $("#dp-colors-reset");
		if (reset) reset.disabled = !swatches.some((t) => c[t.dataset.key] !== t.dataset.default);
	}
	swatches.forEach((t) => {
		const color = $('input[type="color"]', t), text = $(".dp-hex", t);
		color.addEventListener("input", () => { text.value = color.value.toUpperCase(); pintarColores(); sucio(); });
		text.addEventListener("blur", () => { text.value = t.dataset.last; });
	});
	const reset = $("#dp-colors-reset");
	if (reset) reset.addEventListener("click", () => {
		swatches.forEach((t) => { $(".dp-hex", t).value = t.dataset.default; });
		pintarColores();
		sucio();
	});

	// ---------- fuentes: se cargan de Google al momento para verlas en la vista previa ----------
	// Con el interruptor apagado no se pide nada a Google: la vista previa usa las del sistema.
	const googleOn = () => { const c = $('input[name="dox_pos_brand[fonts_google]"]'); return !c || c.checked; };
	const cargadas = {};
	function cargarFuente(fam, cb) {
		if (!googleOn()) return cb(false);
		if (cargadas[fam]) return cb(cargadas[fam] === "ok");
		const l = document.createElement("link");
		l.rel = "stylesheet";
		l.href = "https://fonts.googleapis.com/css2?family=" + encodeURIComponent(fam).replace(/%20/g, "+") + ":wght@400;500;600;700&display=swap";
		l.onload = () => { cargadas[fam] = "ok"; cb(true); };
		l.onerror = () => { cargadas[fam] = "no"; l.remove(); cb(false); };
		document.head.appendChild(l);
	}
	// Con Google apagado solo se elige la de los totales (ya instalada); encendido, las dos de Google.
	const local = $("#dp-font-local"), bloqueLocal = $("#dp-fonts-local"), bloqueGoogle = $("#dp-fonts-google");
	const pilaLocal = () => (cfg.localFonts || {})[local ? local.value : "system"] || cfg.systemFont || "Georgia,serif";
	function pintarFuentes() {
		const on = googleOn();
		if (bloqueLocal) bloqueLocal.hidden = on;
		if (bloqueGoogle) bloqueGoogle.hidden = !on;
		// La vista previa: la de Google delante si está encendida, y detrás siempre la elegida aquí.
		const ui = $("#dp-font-ui"), serif = $("#dp-font-serif");
		const fam = (el, k) => (el && el.value.trim().replace(/\s+/g, " ")) || (defaults.fonts || {})[k] || "";
		const nom = (el, k) => (on && fam(el, k) ? '"' + fam(el, k) + '",' : "");
		prev.style.setProperty("--ui", nom(ui, "ui") + (cfg.systemFont || "sans-serif"));
		prev.style.setProperty("--serif", nom(serif, "serif") + pilaLocal());
		// Si Google se enciende aquí mismo (la página cargó con él apagado), las dos fuentes se piden ahora: sin esto la
		// vista previa decía su nombre y seguía pintando la del sistema hasta que se escribía en un campo.
		if (on) [[ui, "ui"], [serif, "serif"]].forEach(([el, k]) => { if (fam(el, k)) cargarFuente(fam(el, k), () => {}); });
	}
	const swGoogle = $('input[name="dox_pos_brand[fonts_google]"]');
	if (swGoogle) swGoogle.addEventListener("change", pintarFuentes);
	if (local) local.addEventListener("change", () => { pintarFuentes(); sucio(); });

	[["ui", "#dp-font-ui", "sans-serif"], ["serif", "#dp-font-serif", "serif"]].forEach(([k, sel, fallback]) => {
		const el = $(sel);
		if (!el) return;
		const estado = el.closest(".dp-field").querySelector(".dp-status");
		let t;
		el.addEventListener("input", () => {
			clearTimeout(t);
			estado.textContent = "";
			estado.className = "dp-status";
			el.closest(".dp-field").classList.remove("is-invalid");
			t = setTimeout(() => {
				const fam = el.value.trim().replace(/\s+/g, " ") || (defaults.fonts || {})[k] || el.placeholder;
				cargarFuente(fam, (ok) => {
					if (fam !== (el.value.trim().replace(/\s+/g, " ") || (defaults.fonts || {})[k] || el.placeholder)) return;
					if (ok) {
						prev.style.setProperty("--" + k, '"' + fam + '",' + ("serif" === k ? pilaLocal() : (cfg.systemFont || fallback)));
						if (el.value.trim()) { estado.textContent = i18n.fontOk || ""; estado.classList.add("ok"); }
					} else {
						estado.textContent = i18n.fontBad || "";
						estado.classList.add("bad");
					}
				});
			}, 500);
		});
	});

	// ---------- nombre, pantalla, logo y dirección ----------
	const logoInput = $("#dox_pos_logo");
	function limpiarSlug(v) {
		return String(v || "").toLowerCase().normalize("NFD").replace(/[\u0300-\u036f]/g, "").replace(/[^a-z0-9-]+/g, "-").replace(/-{2,}/g, "-");
	}
	function pintarTextos() {
		const url = (logoInput.value || "").trim() || cfg.siteLogo || "";
		[[$("#dp-preview-logo"), $("#dp-preview-brand")], [$("#dp-logo-img"), $("#dp-logo-empty")]].forEach(([img, alt]) => {
			if (!img || !alt) return;
			if (url) { if (img.getAttribute("src") !== url) img.src = url; img.hidden = false; alt.hidden = true; }
			else { img.hidden = true; alt.hidden = false; }
		});
		$("#dp-preview-brand").textContent = $("#dp-name").value.trim() || cfg.siteName || "";
		$("#dp-preview-screen").textContent = $("#dp-screen").value.trim() || defaults.screen || "";
		const s = limpiarSlug($("#dp-slug").value).replace(/^-|-$/g, "") || defaults.slug || "";
		$("#dp-preview-url").textContent = cfg.posAt || (cfg.homeHost || "") + "/" + s;
	}
	$("#dp-logo-pick").addEventListener("click", () => {
		if (!window.wp || !wp.media) return;
		const frame = wp.media({ title: i18n.pickLogo || "", button: { text: i18n.use || "OK" }, multiple: false, library: { type: "image" } });
		frame.on("select", () => {
			const a = frame.state().get("selection").first().toJSON();
			logoInput.value = a.url;
			pintarTextos();
			sucio();
		});
		frame.open();
	});
	$("#dp-logo-clear").addEventListener("click", () => {
		logoInput.value = "";
		pintarTextos();
		sucio();
		if (!cfg.siteLogo) toast(i18n.noSiteLogo || "", "info"); // El tema no deja su logo donde WordPress lo guarda: no hay nada que usar.
	});

	// La dirección se comprueba en vivo: ¿la usa otra página?
	const slug = $("#dp-slug"), slugEstado = $("#dp-slug-status");
	let st;
	function comprobarSlug() {
		const v = limpiarSlug(slug.value).replace(/^-|-$/g, "");
		slugEstado.className = "dp-status";
		slugEstado.textContent = "";
		slug.closest(".dp-field").classList.remove("is-invalid");
		clearTimeout(st);
		if (!v) return;
		if (v === cfg.slug) { slugEstado.textContent = i18n.slugSame || ""; slugEstado.classList.add("wait"); return; }
		slugEstado.textContent = i18n.checking || "";
		slugEstado.classList.add("wait");
		st = setTimeout(async () => {
			try {
				const r = await fetch(cfg.rest + "settings/slug" + (cfg.rest.includes("?") ? "&" : "?") + "slug=" + encodeURIComponent(v), { headers: { "X-WP-Nonce": cfg.nonce, "X-Dox-Admin": cfg.adminNonce || "" }, credentials: "same-origin" });
				const j = await r.json();
				if (limpiarSlug(slug.value).replace(/^-|-$/g, "") !== v) return; // ya escribió otra cosa
				slugEstado.className = "dp-status " + (j.ok ? "ok" : "bad");
				slugEstado.textContent = j.ok ? (i18n.slugOk || "") : (j.message || "");
			} catch (e) {
				slugEstado.className = "dp-status";
				slugEstado.textContent = "";
			}
		}, 350);
	}
	slug.addEventListener("input", () => {
		const pos = slug.selectionStart;
		const limpio = limpiarSlug(slug.value);
		if (limpio !== slug.value) { slug.value = limpio; slug.setSelectionRange(pos, pos); }
		comprobarSlug();
	});
	slug.addEventListener("blur", () => { slug.value = limpiarSlug(slug.value).replace(/^-|-$/g, ""); pintarTextos(); comprobarSlug(); });

	// ---------- canales: añadir, quitar y ordenar ----------
	// La caja en miniatura pinta canales y formas de pago como la caja (0.53.0): icono de su color y,
	// el elegido, en su tinte. Las mismas reglas que claseCanal/clasePago de caja.js.
	const claseCanalPrev = (n) => { const t = String(n).toLowerCase(); return /whats/.test(t) ? "wa" : /insta/.test(t) ? "ig" : /face|messenger/.test(t) ? "fb" : /tik/.test(t) ? "tt" : /web|p[aá]gina|site|online|tienda en l/.test(t) ? "web" : /person|tienda|local|store|mostrador|counter/.test(t) ? "per" : "otro"; };
	const clasePagoPrev = (k) => { const t = String(k).toLowerCase(); return /efectivo|cash/.test(t) ? "cash" : /tarjeta|card|dat[aá]fono|cr[eé]dito|d[eé]bito/.test(t) ? "card" : /contra|cod|delivery/.test(t) ? "cod" : /saldo|credit/.test(t) ? "credit" : /transf|bank|nequi|davi|zelle|venmo|pse|yape|plin|pix|mercado|paypal|bizum|sinpe/.test(t) ? "transfer" : "otro"; };
	const ICONOS_PREV = {
		wa: '<path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.4 8.4 0 1 1 21 11.5z"/>',
		ig: '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/>',
		fb: '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>',
		tt: '<path d="M9 12a4 4 0 1 0 4 4V2a5 5 0 0 0 5 5"/>',
		web: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a14 14 0 0 1 0 18M12 3a14 14 0 0 0 0 18"/>',
		per: '<path d="M4 12v8a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-8"/><path d="M2 7h20v3H2z"/>',
		cash: '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>',
		card: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>',
		transfer: '<path d="M17 3l4 4-4 4"/><path d="M3 7h18"/><path d="M7 21l-4-4 4-4"/><path d="M21 17H3"/>',
		cod: '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
		credit: '<path d="M20 12v8H4v-8"/><path d="M2 7h20v5H2z"/><path d="M12 22V7"/>',
		otro: '<circle cx="12" cy="12" r="3"/>',
	};
	function chipPrev(name, k, on) {
		const s = document.createElement("span");
		s.dataset.k = k;
		if (on) s.className = "on";
		const ic = document.createElement("i");
		ic.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONOS_PREV[k] || ICONOS_PREV.otro) + "</svg>";
		s.appendChild(ic);
		s.appendChild(document.createTextNode(name)); // El nombre como texto: lo escribe la tienda.
		return s;
	}
	const lista = $("#dp-canales");
	const plantilla = $(".dp-row", lista).cloneNode(true);
	let n = lista.children.length; // los índices nuevos siguen contando aunque se quiten filas
	function pintarCanales() {
		const box = $("#dp-preview-channels");
		const names = $$(".dp-row .dp-input", lista).map((i) => i.value.trim()).filter(Boolean);
		box.innerHTML = "";
		names.slice(0, 4).forEach((name, i) => box.appendChild(chipPrev(name, claseCanalPrev(name), !i)));
	}
	$("#dp-canal-add").addEventListener("click", () => {
		const d = plantilla.cloneNode(true);
		d.classList.add("is-new");
		$$("input", d).forEach((i) => {
			i.name = i.name.replace(/\[channels\]\[\d+\]/, "[channels][" + n + "]");
			if (i.type === "checkbox") i.checked = false; else i.value = "";
		});
		n++;
		lista.appendChild(d);
		$(".dp-input", d).focus();
		sucio();
	});
	lista.addEventListener("click", (e) => {
		const b = e.target.closest(".dp-quitar");
		if (!b) return;
		const row = b.closest(".dp-row");
		row.classList.add("out");
		setTimeout(() => { row.remove(); pintarCanales(); sucio(); }, 140);
	});
	// Arrastrar por el asa: la fila cambia de sitio al cruzar la mitad de la vecina.
	let drag = null;
	lista.addEventListener("pointerdown", (e) => {
		const grip = e.target.closest(".dp-grip");
		if (!grip || e.button !== 0) return;
		drag = { row: grip.closest(".dp-row"), grip };
		drag.row.classList.add("is-dragging");
		grip.setPointerCapture(e.pointerId);
		e.preventDefault();
	});
	lista.addEventListener("pointermove", (e) => {
		if (!drag) return;
		const rows = $$(".dp-row", lista);
		const idxD = rows.indexOf(drag.row);
		for (const r of rows) {
			if (r === drag.row) continue;
			const b = r.getBoundingClientRect();
			const idxR = rows.indexOf(r);
			if (idxR < idxD && e.clientY < b.top + b.height / 2) { lista.insertBefore(drag.row, r); break; }
			if (idxR > idxD && e.clientY > b.top + b.height / 2) { lista.insertBefore(drag.row, r.nextSibling); break; }
		}
	});
	function soltar() {
		if (!drag) return;
		drag.row.classList.remove("is-dragging");
		drag = null;
		pintarCanales();
		sucio();
	}
	lista.addEventListener("pointerup", soltar);
	lista.addEventListener("pointercancel", soltar);
	// Y con el teclado, desde el asa: flecha arriba o abajo.
	lista.addEventListener("keydown", (e) => {
		const grip = e.target.closest(".dp-grip");
		if (!grip) return;
		const row = grip.closest(".dp-row");
		if (e.key === "ArrowUp" && row.previousElementSibling) { e.preventDefault(); lista.insertBefore(row, row.previousElementSibling); }
		else if (e.key === "ArrowDown" && row.nextElementSibling) { e.preventDefault(); lista.insertBefore(row.nextElementSibling, row); }
		else return;
		grip.focus();
		pintarCanales();
		sucio();
	});

	// ---------- formas de pago ----------
	// La burbuja de la vista previa sigue a la elección: verde de WhatsApp o azul de Mensajes.
	const messaging = $("#dp-messaging");
	if (messaging) messaging.addEventListener("change", () => { const wa = $(".dp-wa", prev); if (wa) wa.classList.toggle("dp-sms", $('input[value="sms"]', messaging).checked); });

	// Los atributos de talla: la fila apagada se ve atenuada, como las formas de pago.
	const tallasAttr = $("#dp-size-attrs");
	if (tallasAttr) tallasAttr.addEventListener("change", (e) => {
		const sw = e.target.closest('input[type="checkbox"]');
		if (sw) sw.closest(".dp-pay").classList.toggle("off", !sw.checked);
	});

	// Varía por: la segunda opción solo vale con una primera elegida (ni automático ni "no varía"), y no puede ser la misma.
	// Si se elige arriba la que estaba abajo, se cambian de sitio (antes la de abajo se vaciaba y se perdía el color).
	// Se serializan solo las categorías modificadas en un único campo JSON para no chocar con max_input_vars en tiendas grandes.
	const varia = $("#dp-vary");
	const variaJson = $("#dp-vary-json");
	function serializarVaria() {
		if (!varia || !variaJson) return;
		const cambios = {};
		$$(".dp-vary", varia).forEach((row) => {
			const cid = row.dataset.cid;
			if (!cid) return;
			const a = $('select[data-vary="1"]', row);
			const b = $('select[data-vary="2"]', row);
			const va = a ? a.value : "";
			const vb = b && !b.disabled ? b.value : "";
			const actual = va + "|" + (va === "" || va === "-" ? "" : vb);
			if (actual !== (row.dataset.orig || "")) {
				cambios[cid] = [va, vb];
			}
		});
		variaJson.value = JSON.stringify(cambios);
	}
	if (varia) {
		$$('select[data-vary="1"]', varia).forEach((a) => {
			a.dataset.antes = a.value;
			$$("option", $('select[data-vary="2"]', a.closest(".dp-vary"))).forEach((o) => { o.disabled = o.value !== "" && o.value === a.value; });
		});
		varia.addEventListener("change", (e) => {
			const a = e.target.closest('select[data-vary="1"]');
			if (a) {
				const b = $('select[data-vary="2"]', a.closest(".dp-vary"));
				const antes = a.dataset.antes || "";
				b.disabled = a.value === "" || a.value === "-";
				if (b.value === a.value) b.value = antes !== "" && antes !== "-" && antes !== a.value ? antes : "";
				$$("option", b).forEach((o) => { o.disabled = o.value !== "" && o.value === a.value; });
				a.dataset.antes = a.value;
			}
			serializarVaria();
		});
		const dpForm = $("#dp-form");
		if (dpForm) dpForm.addEventListener("submit", serializarVaria);
		serializarVaria();
	}

	const pagos = $("#dp-pagos");
	function pintarPagos() {
		const box = $("#dp-preview-payments");
		box.innerHTML = "";
		$$(".dp-pay", pagos).forEach((row) => {
			if (!$('input[type="checkbox"]', row).checked) return;
			const input = $(".dp-input", row);
			const name = input.value.trim() || (row.classList.contains("dp-pay-own") ? "" : input.placeholder); // Una propia sin nombre todavía no sale.
			if (!name) return;
			const k = clasePagoPrev(name) !== "otro" ? clasePagoPrev(name) : clasePagoPrev(row.dataset.key || ""); // Por el nombre que ve la tienda; si no dice nada, por su clave.
			box.appendChild(chipPrev(name, k, $('input[type="radio"]', row).checked));
		});
	}
	pagos.addEventListener("change", (e) => {
		const sw = e.target.closest('input[type="checkbox"]');
		if (!sw) return;
		const row = sw.closest(".dp-pay");
		const radio = $('input[type="radio"]', row);
		row.classList.toggle("off", !sw.checked);
		radio.disabled = !sw.checked;
		if (!sw.checked && radio.checked) {
			radio.checked = false;
			const primera = $$('.dp-pay input[type="checkbox"]', pagos).find((c) => c.checked);
			if (primera) $('input[type="radio"]', primera.closest(".dp-pay")).checked = true;
		}
	});
	// Las formas de pago propias: se añaden con una clave nueva (que ya no cambia: los pedidos la llevan) y se quitan.
	const pagoTpl = $("#dp-pago-tpl");
	let np = $$(".dp-pay-own", pagos).length; // Los índices nuevos siguen contando aunque se quiten filas.
	const claveNueva = () => "p_" + Array.from({ length: 6 }, () => "abcdefghijklmnopqrstuvwxyz0123456789"[Math.floor(Math.random() * 36)]).join("");
	function nuevoPago(title, gateway) {
		const row = pagoTpl.content.cloneNode(true).querySelector(".dp-pay");
		const key = claveNueva();
		$$("input", row).forEach((i) => { i.name = i.name.replace("__i__", String(np)); });
		row.dataset.key = key;
		$(".dp-pay-key", row).value = key;
		$(".dp-pay-gateway", row).value = gateway || "";
		$('input[type="radio"]', row).value = key;
		row.classList.add("is-new");
		np++;
		pagos.appendChild(row);
		const input = $(".dp-input", row);
		if (title) input.value = title;
		else input.focus();
		pintarPagos();
		sincronizarTienda();
		sucio();
	}
	// Las pasarelas de la web que la caja todavía no tiene: un botón cada una, que se esconde
	// cuando ya hay una fila con esa pasarela o con su mismo nombre, y vuelve si se quita.
	const tienda = $("#dp-pago-tienda");
	function sincronizarTienda() {
		if (!tienda) return;
		const filas = $$(".dp-pay", pagos);
		const pasarelas = filas.map((r) => { const g = $(".dp-pay-gateway", r); return g ? g.value : ""; });
		const nombres = filas.map((r) => $(".dp-input", r).value.trim().toLowerCase());
		let alguna = false;
		$$(".dp-pay-sug", tienda).forEach((b) => {
			const ya = pasarelas.includes(b.dataset.gateway) || nombres.includes(b.dataset.title.toLowerCase());
			b.hidden = ya;
			alguna = alguna || !ya;
		});
		tienda.hidden = !alguna;
	}
	if (pagoTpl) {
		$("#dp-pago-add").addEventListener("click", () => nuevoPago("", ""));
		if (tienda) tienda.addEventListener("click", (e) => {
			const b = e.target.closest(".dp-pay-sug");
			if (b) nuevoPago(b.dataset.title, b.dataset.gateway);
		});
	}
	pagos.addEventListener("input", (e) => { if (e.target.classList.contains("dp-input")) sincronizarTienda(); });
	pagos.addEventListener("click", (e) => {
		const b = e.target.closest(".dp-quitar");
		if (!b) return;
		const row = b.closest(".dp-pay");
		const eraDefault = $('input[type="radio"]', row).checked;
		row.classList.add("out");
		setTimeout(() => {
			row.remove();
			if (eraDefault) { // La que sale marcada pasa a ser la primera encendida.
				const primera = $$('.dp-pay input[type="checkbox"]', pagos).find((c) => c.checked);
				if (primera) $('input[type="radio"]', primera.closest(".dp-pay")).checked = true;
			}
			pintarPagos();
			sincronizarTienda();
			sucio();
		}, 140);
	});

	// ---------- apartados: horas, mensaje y nota ----------
	const mensaje = $("#dox_pos_hold_message"), nota = $("#dox_pos_payment_note"), horas = $("#dox_pos_hold_hours");
	const unidad = $('[name="dox_pos_hold_unit"]'), sinVencer = $('[name="dox_pos_hold_never"]');
	function linkear(text) {
		const frag = document.createDocumentFragment();
		const re = /https?:\/\/[^\s]+/g;
		let last = 0, m;
		while ((m = re.exec(text))) {
			frag.appendChild(document.createTextNode(text.slice(last, m.index)));
			const a = document.createElement("a");
			a.textContent = m[0];
			a.href = "#";
			a.tabIndex = -1;
			a.addEventListener("click", (e) => e.preventDefault());
			frag.appendChild(a);
			last = m.index + m[0].length;
		}
		frag.appendChild(document.createTextNode(text.slice(last)));
		return frag;
	}
	function pintarMensaje() {
		const s = cfg.sample || {};
		const t = mensaje.value.trim() || defaults.message || "";
		// El plazo de ejemplo es el de Ajustes; sin vencer, las frases con {due} y {hours} se quitan (como en la caja).
		const nunca = !!(sinVencer && sinVencer.checked);
		const n = parseInt(horas.value, 10) > 0 ? parseInt(horas.value, 10) : defaults.hours || 48;
		const h = unidad && unidad.value === "days" ? n * 24 : n;
		const vence = new Date(Date.now() + h * 3600000);
		const fecha = vence.toLocaleDateString(document.documentElement.lang || undefined, { month: "long", day: "numeric" }) + ", " + vence.getHours() + ":" + String(vence.getMinutes()).padStart(2, "0");
		const VACIO = "\u0000";
		let out = t
			.replace(/\{name\}/g, s.name || "")
			.replace(/\{items\}/g, s.products || "")
			.replace(/\{total\}/g, s.total || "")
			.replace(/\{hours\}/g, nunca ? VACIO : String(h))
			.replace(/\{due\}/g, nunca ? VACIO : fecha)
			.replace(/\{deposit\}/g, s.deposit || "")
			.replace(/\{remaining\}/g, s.remaining || "")
			.replace(/\{link\}/g, s.link || "")
			.replace(/\{store\}/g, $("#dp-name").value.trim() || cfg.siteName || "");
		// Se quita la frase con el dato vacío, no la línea entera, y nunca el enlace (como en la caja).
		const frases = (l) => l.split(/(?<=[.!?])\s+/u).filter((f) => f.indexOf(VACIO) < 0 || (s.link && f.indexOf(s.link) >= 0)).map((f) => f.split(VACIO).join("")).join(" ");
		out = out.split("\n").map((l) => (l.indexOf(VACIO) < 0 ? l : frases(l).trim() || null)).filter((l) => l !== null).join("\n");
		out = out.replace(/[ \t]+([,.!?])/g, "$1").replace(/[ \t]{2,}/g, " ");
		const extra = nota.value.trim();
		if (extra) out += "\n" + extra;
		const p = $("#dp-preview-message");
		p.textContent = "";
		p.appendChild(linkear(out.trim()));
	}
	$$("#dp-placeholders .dp-chip").forEach((b) => b.addEventListener("click", () => {
		const ini = mensaje.selectionStart, fin = mensaje.selectionEnd, ins = b.dataset.insert;
		mensaje.value = mensaje.value.slice(0, ini) + ins + mensaje.value.slice(fin);
		mensaje.focus();
		mensaje.setSelectionRange(ini + ins.length, ini + ins.length);
		pintarMensaje();
		sucio();
	}));
	$("#dp-message-reset").addEventListener("click", () => { mensaje.value = defaults.message || ""; pintarMensaje(); sucio(); });

	// ---------- transportadoras: nombre y enlace de rastreo ----------
	const carriersBox = $("#dp-carriers"), carrierPreset = $("#dp-carrier-preset"), carrierAdd = $("#dp-carrier-add");
	const presets = cfg.carrierPresets || {};
	function carrierNames() { return $$(".dp-carrier input[data-k='name']", carriersBox).map((i) => i.value.trim()).filter(Boolean); }
	function pintarTransportadoras() {
		const box = $("#dp-preview-carriers");
		if (!box || !carriersBox) return;
		box.innerHTML = "";
		const names = carrierNames();
		(names.length ? names : (i18n.carriers || [])).slice(0, 5).forEach((name) => {
			const s = document.createElement("span");
			s.textContent = name;
			if (!names.length) s.className = "faint";
			box.appendChild(s);
		});
	}
	function addCarrier(name, url, focus) {
		const key = "c" + Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
		const row = document.createElement("div");
		row.className = "dp-carrier dp-row is-new";
		row.innerHTML = '<input type="text" class="dp-input" data-k="name" name="dox_pos_sales[carriers][' + key + '][name]" placeholder="' + esc(i18n.carrierName || "Transportadora") + '" aria-label="' + esc(i18n.carrierName || "Transportadora") + '">' +
			'<input type="text" class="dp-input" data-k="url" name="dox_pos_sales[carriers][' + key + '][url]" placeholder="https://… {tracking}" aria-label="' + esc(i18n.carrierUrl || "Enlace de rastreo") + '" inputmode="url" autocomplete="off">' +
			'<button type="button" class="dp-carrier-x" aria-label="' + esc(i18n.remove || "Quitar") + '">' + icon("x") + "</button>";
		row.querySelector("[data-k='name']").value = name || "";
		row.querySelector("[data-k='url']").value = url || "";
		carriersBox.appendChild(row);
		if (focus) row.querySelector("[data-k='name']").focus();
		pintarTransportadoras();
		sucio();
	}
	if (carriersBox) {
		carriersBox.addEventListener("click", (e) => { const b = e.target.closest(".dp-carrier-x"); if (b) { b.closest(".dp-carrier").remove(); pintarTransportadoras(); sucio(); } });
		carriersBox.addEventListener("input", (e) => { if (e.target.dataset.k === "name") pintarTransportadoras(); });
		if (carrierAdd) carrierAdd.addEventListener("click", () => addCarrier("", "", true));
		if (carrierPreset) carrierPreset.addEventListener("change", () => {
			const p = presets[carrierPreset.value];
			if (p && !carrierNames().some((n) => n.toLowerCase() === p.name.toLowerCase())) addCarrier(p.name, p.url, false);
			carrierPreset.value = "";
		});
	}
	// El mensaje de WhatsApp del envío: comodines y texto de fábrica.
	const shipMsg = $("#dox_pos_ship_message");
	if (shipMsg) {
		$$("#dp-ship-placeholders .dp-chip").forEach((b) => b.addEventListener("click", () => {
			const ini = shipMsg.selectionStart, fin = shipMsg.selectionEnd, ins = b.dataset.insert;
			shipMsg.value = shipMsg.value.slice(0, ini) + ins + shipMsg.value.slice(fin);
			shipMsg.focus();
			shipMsg.setSelectionRange(ini + ins.length, ini + ins.length);
			sucio();
		}));
		const r = $("#dp-ship-reset");
		if (r) r.addEventListener("click", () => { shipMsg.value = defaults.shipMessage || ""; sucio(); });
	}

	// ---------- productos: la calidad y el tamaño del WebP, y el código de ejemplo ----------
	function pintarProductos() {
		const q = $("#dp-quality"), px = $("#dp-maxpx");
		if (!q || !px) return;
		const pq = $("#dp-preview-quality"), ppx = $("#dp-preview-px"), sku = $("#dp-preview-sku");
		if (pq) pq.textContent = q.value || "88";
		if (ppx) ppx.textContent = px.value || "1600";
		const fmt = (form.querySelector('input[name="dox_pos_products[sku]"]:checked') || {}).value;
		if (sku) sku.textContent = fmt === "slugs" ? "PR83-m-black" : (fmt === "none" ? "PR83" : "PR830213");
	}

	// ---------- todo se repinta con cualquier cambio ----------
	function repintar() { pintarColores(); pintarTextos(); pintarCanales(); pintarPagos(); pintarTransportadoras(); pintarMensaje(); pintarProductos(); document.dispatchEvent(new CustomEvent("dox-pos-repintar")); }
	form.addEventListener("input", () => { repintar(); sucio(); });
	form.addEventListener("change", () => { repintar(); sucio(); });
	repintar();

	// ---------- cambios sin guardar ----------
	function foto() {
		const fd = new FormData(form);
		const pares = [];
		for (const [k, v] of fd.entries()) { if (k.indexOf("dox_pos") === 0) pares.push(k + "=" + v); }
		return pares.join("&");
	}
	const inicial = foto();
	let saliendo = false;
	function sucio() {
		const d = foto() !== inicial;
		app.classList.toggle("is-dirty", d);
		return d;
	}
	const guardar = $("#dp-save");
	form.addEventListener("submit", () => {
		saliendo = true;
		guardar.setAttribute("aria-busy", "true");
		$(".dp-save-text", guardar).textContent = i18n.saving || "…";
	});
	$("#dp-discard").addEventListener("click", () => { saliendo = true; location.reload(); });
	addEventListener("keydown", (e) => {
		if ((e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === "s") { e.preventDefault(); form.requestSubmit(); }
	});
	addEventListener("beforeunload", (e) => {
		if (saliendo || !sucio()) return;
		e.preventDefault();
		e.returnValue = "";
	});

	// ---------- avisos del guardado ----------
	const toasts = $("#dp-toasts");
	function toast(msg, type) {
		const t = document.createElement("div");
		t.className = "dp-toast is-" + (type || "error"); // Con "is-": WordPress mueve de sitio cualquier div.error o div.updated
		t.innerHTML = icon(type === "success" ? "check" : "alert") + '<span></span><button type="button">' + icon("x") + "</button>";
		t.querySelector("span").textContent = msg;
		t.querySelector("button").setAttribute("aria-label", i18n.close || "Cerrar");
		const quitar = () => { if (t.classList.contains("out")) return; t.classList.add("out"); setTimeout(() => t.remove(), 170); };
		t.querySelector("button").addEventListener("click", quitar);
		toasts.appendChild(t);
		if (type === "success") setTimeout(quitar, 5000);
	}
	const campos = { font_ui: ["marca", "#dp-font-ui"], font_serif: ["marca", "#dp-font-serif"], slug: ["pantalla", "#dp-slug"], channels: ["ventas", "#dp-canales"], payments: ["ventas", "#dp-pagos"], quality: ["productos", "#dp-quality"], max_px: ["productos", "#dp-maxpx"] };
	(cfg.notices || []).forEach((nt) => {
		toast(nt.message, nt.type === "success" ? "success" : "error");
		// Los campos de los añadidos no están en la lista: se buscan por su id (#dp-ai-key para ai_key) y su pestaña.
		let c = campos[nt.code];
		if (!c) {
			const guess = $("#dp-" + String(nt.code).replace(/_/g, "-"));
			const panel = guess && guess.closest(".dp-panel");
			if (!panel) return;
			c = [panel.dataset.panel, "#dp-" + String(nt.code).replace(/_/g, "-")];
		}
		abrir(c[0], false);
		const el = $(c[1]);
		const field = el && el.closest(".dp-field");
		if (field) {
			field.classList.add("is-invalid");
			const s = field.querySelector(".dp-status");
			if (s) { s.textContent = nt.message; s.className = "dp-status bad"; }
		}
	});
	// Cerrar el aviso de varios idiomas o monedas sin el Pro (includes/international-notice.php): una marca en el usuario.
	document.addEventListener("click", (e) => {
		const b = e.target.closest && e.target.closest(".dox-intl-close");
		if (!b) return;
		const box = b.closest(".dox-intl-notice");
		if (box) box.remove();
		fetch(cfg.rest + "notices/international", { method: "POST", headers: { "X-WP-Nonce": cfg.nonce, "X-Dox-Admin": cfg.adminNonce || "" }, credentials: "same-origin" }).catch(() => {});
	});
	// Documento de identidad / ID fiscal: mostrar sus opciones solo cuando el interruptor está encendido.
	const taxOn = $("#dp-tax-id-on"), taxEd = $("#dp-tax-id-ed");
	if (taxOn && taxEd) {
		taxOn.addEventListener("change", () => { taxEd.style.display = taxOn.checked ? "" : "none"; });
	}
})();
