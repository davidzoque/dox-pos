/* global DoxPOS, DoxCatalogLabels */
(() => {
	"use strict";
	const { cfg, esc, api, post, modal, cerrarModal, toast } = DoxPOS;
	const labels = DoxCatalogLabels;
	const list = document.getElementById("p-listgrp");
	if (!list || cfg.counter_only) return;

	const actions = document.createElement("div");
	actions.className = "dp-actions";
	list.prepend(actions);
	function add(key, path) {
		const button = document.createElement("button");
		button.type = "button";
		button.className = "mini";
		button.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true"><path d="' + path + '"/></svg>' + esc(labels[key]);
		button.onclick = () => openTool(key);
		actions.append(button);
	}
	if (cfg.bulk_edit) add("bulk", "M4 6h8m-8 6h5m-5 6h3m4 1 1-4L20 7l-3-3-8 8m8-4 3 3");
	if (cfg.coupon_editor) add("coupons", "M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4zM14 5v2m0 4v2m0 4v2");

	function openTool(key) {
		const promo = key === "coupons";
		const selected = new Map();
		const modes = ["price", "raise", "lower", "sale", "discount", "clear", "stock"];
		const types = ["percent", "fixed_cart", "fixed_product"];
		let dirty = false, writingNow = false, stale = false, sharing = false;
		let data, draft, preview, result, request, busy = false;
		let page = 1, query = "", mode = "price", value = "";
		modal('<div id="dp-catalog"></div>', "dp-tools");
		const root = document.getElementById("dp-catalog");
		const card = root.parentElement;
		const alive = () => root.isConnected && !card.parentElement.hidden && !card.parentElement.classList.contains("out");
		const canLeave = () => !writingNow && (!dirty || window.confirm(labels.abandon));
		root.addEventListener("doxpos:close", (event) => { if (!canLeave()) event.preventDefault(); });
		const get = (id) => root.querySelector("#ct-" + id);
		const t = (id) => esc(labels[id] || id);
		const button = (id, text, disabled = false, main = false) => '<button type="button" id="ct-' + id + '" class="' + (main ? "go" : "mini") + '"' + (disabled ? " disabled" : "") + ">" + t(text) + "</button>";
		const bind = (id, fn) => { if (get(id)) get(id).onclick = () => { if (!busy || (id === "close" && !writingNow)) fn(); }; };
		const hint = (text) => '<div class="ct-note">' + t(text) + "</div>";
		const footer = (html) => '<div class="mbtn stick ct-line">' + html + "</div>";
		const locale = (cfg.locale || "en_US").split("_").slice(0, 2).join("-");
		const numeric = (value) => Number(value.replace(",", "."));
		const plain = (raw) => /^\d{1,12}([.,]\d{1,2})?$/.test(raw);
		function pretty(raw) {
			if (!plain(raw)) return raw;
			try { return numeric(raw).toLocaleString(locale, { maximumFractionDigits: 2 }); }
			catch { return raw; }
		}
		function shortDate(raw) {
			if (!raw) return labels.noExpiry;
			try { return new Date(raw + "T12:00:00").toLocaleDateString(locale, { day: "numeric", month: "short", year: "numeric" }); }
			catch { return raw; }
		}
		const title = (row) => esc(row.name) + " · " + esc(row.sku || "#" + row.id);
		const select = (id, text, choices, current) => '<label class="ct-field">' + t(text) + '<select id="ct-' + id + '">' +
			choices.map((v) => '<option value="' + v + '"' + (current === v ? " selected" : "") + ">" + t(v) + "</option>").join("") + "</select></label>";
		function render(heading, body, back) {
			dirty = false;
			card.classList.toggle("ct-wide", heading === "editCoupon" || heading === "newCoupon");
			root.innerHTML = '<div class="ct-line ct-head">' + (back ? button("back", "back") : "") + '<h3 id="ct-heading" tabindex="-1">' + t(heading) +
				"</h3>" + button("close", "close") + '</div><div class="ct-error" id="ct-error" role="alert"></div>' + body;
			card.setAttribute("aria-label", labels[heading]);
			card.scrollTop = 0;
			get("heading").focus({ preventScroll: true });
			bind("close", () => cerrarModal(false));
			bind("back", back);
		}
		function error(message) {
			get("error").textContent = message;
			if (message) card.scrollTop = 0;
		}
		async function run(work, writing = false) {
			if (busy || !alive()) return;
			busy = true; writingNow = writing;
			root.setAttribute("aria-busy", "true");
			const locked = Array.from(root.children).filter((el) => !el.classList.contains("ct-head") && el.id !== "ct-error");
			locked.forEach((el) => { el.inert = true; });
			const progress = document.createElement("small");
			progress.className = "ct-progress";
			progress.setAttribute("role", "status");
			progress.textContent = writing ? labels.busySave : labels.loading;
			get("heading").after(progress);
			error("");
			try { await work(); }
			catch (e) {
				if (alive()) {
					if (promo && writing && ((e.status === 409 && draft.id) || !e.status || e.status >= 500)) {
						stale = true;
						if (get("save")) {
							get("save").textContent = labels.refresh;
							get("save").type = "button";
							bind("save", () => { if (canLeave()) reloadCoupons(); });
						}
					}
					if (writing && preview) { preview = null; settings(); }
					if (!promo && (e.status === 409 || (writing && (!e.status || e.status >= 500)))) {
						selected.clear(); render(key, "");
						get("error").after(Object.assign(document.createElement("button"), {
							className: "mini", type: "button", textContent: labels.refresh, onclick: () => load(page),
						}));
					}
					error(e.message + (writing && (!e.status || e.status >= 500) ? " " + labels.uncertain : ""));
				}
			} finally {
				progress.remove();
				locked.forEach((el) => { el.inert = false; });
				root.removeAttribute("aria-busy");
				busy = false; writingNow = false;
				if (alive() && !root.contains(document.activeElement)) get("heading").focus({ preventScroll: true });
			}
		}
		async function fetchPage(number, text) {
			const response = await api("catalog-tools/" + key + "?page=" + number + "&q=" + encodeURIComponent(text));
			if (!alive()) return;
			data = response; stale = false;
			if (!promo) for (const row of data.items) if (selected.has(row.id)) selected.set(row.id, row.stamp);
			page = number; query = text;
			showList();
		}
		function load(number = 1, text = query) { run(() => fetchPage(number, text)); }
		function reloadCoupons() {
			render(key, button("refresh", "refresh"));
			bind("refresh", () => load(page));
			load(page);
		}
		function showList() {
			preview = null;
			const field = promo ? "codeSearch" : "search";
			let html = '<form class="ct-line" id="ct-form"><input type="search" id="ct-search" placeholder="' + t(field) + '" aria-label="' + t(field) +
				'" value="' + esc(query) + '"><button type="submit" class="mini">' + t("find") + "</button></form>";
			if (promo) {
				if (!data.enabled) html += hint("off");
			} else {
				html += hint("limitHint") + '<div class="ct-line ct-note">' + button("select", "select") + button("reset", "reset") + "</div>";
			}
			html += data.items.length ? '<div class="ct-list">' + data.items.map(promo ? couponRow : itemRow).join("") + "</div>" : hint(data.more ? "pageEmpty" : "empty");
			if (data.more || page > 1) html += '<div class="ct-line ct-pager">' + button("prev", "previous", page === 1) + page + button("next", "next", !data.more) + "</div>";
			if (!promo) html += footer('<b id="ct-count" aria-live="polite"></b>' + button("continue", "choose", false, true));
			else if (data.enabled) html += footer(button("new", "newCoupon", false, true));
			render(key, html);
			get("form").onsubmit = (event) => { event.preventDefault(); load(1, get("search").value.trim()); };
			bind("prev", () => load(page - 1));
			bind("next", () => load(page + 1));
			if (promo) {
				bind("new", () => edit({ id: 0, code: "", type: "percent", amount: "", limit: "", expires: "", minimum: "", individual: false, active: true }));
				for (const row of data.items) {
					for (const action of ["edit", "share"]) {
						const control = get(action + row.id);
						if (control) control.setAttribute("aria-label", control.textContent + " · " + row.code);
					}
					bind("edit" + row.id, () => edit(row));
					bind("share" + row.id, () => share(row));
				}
				return;
			}
			bind("reset", () => { selected.clear(); sync(); });
			bind("select", () => {
				const all = data.items.every((r) => selected.has(r.id));
				for (const row of data.items) {
					if (all) selected.delete(row.id);
					else selected.set(row.id, row.stamp);
				}
				sync();
			});
			for (const row of data.items) get("item" + row.id).onchange = (event) => {
				if (event.target.checked && selected.size < 50) selected.set(row.id, row.stamp);
				else selected.delete(row.id);
				sync();
			};
			bind("continue", settings);
			sync();
		}
		function sync() {
			const missing = data.items.filter((r) => !selected.has(r.id)).length;
			get("select").textContent = labels[missing || !data.items.length ? "select" : "clearPage"];
			get("select").disabled = !data.items.length || selected.size + missing > 50;
			get("reset").disabled = selected.size === 0;
			get("count").textContent = labels.selected + " · " + selected.size;
			get("continue").disabled = !selected.size;
			for (const row of data.items) {
				const input = get("item" + row.id);
				input.checked = selected.has(row.id);
				input.disabled = !input.checked && selected.size >= 50;
			}
		}
		function itemRow(row) {
			const info = [!row.published && t("draftStatus"), row.price && esc(row.price + " " + data.currency), row.sale && t("offer") + " " + esc(row.sale),
				row.scheduled && t("scheduled"), row.stock === "" ? t("single") : t("quantity") + " " + esc(row.stock)];
			return '<label class="ct-row"><input type="checkbox" id="ct-item' + row.id + '"><span><b>' + title(row) + "</b><small>" +
				info.filter(Boolean).join(" · ") + "</small></span></label>";
		}
		function settings() {
			const stock = mode === "stock";
			const unit = stock ? t("quantity") : ["sale", "price"].includes(mode) ? esc(data.currency) : "%";
			render("bulk", "<b>" + t("selected") + " · " + selected.size + "</b>" + select("mode", "change", modes, mode) +
				(mode === "clear" ? "" : '<label class="ct-field">' + t("value") + " · " + unit + '<input id="ct-value" inputmode="' +
				(stock ? "numeric" : "decimal") + '" value="' + esc(value) + '"></label>' + hint(stock ? "stockHint" : unit === "%" ? "percentHint" : "hint")) +
				footer(button("review", "review", false, true)), showList);
			get("mode").onchange = (event) => { mode = event.target.value; value = ""; settings(); get("mode").focus(); };
			bind("review", () => run(async () => {
				value = get("value") ? get("value").value.trim() : "";
				request = { mode, value, items: Array.from(selected, ([id, stamp]) => ({ id, stamp })) };
				preview = await post("catalog-tools/bulk/preview", request);
				if (!alive()) return;
				const changes = preview.changes.map((r) => '<div class="ct-row"><span>' + title(r) + (r.published === false ? " · " + t("draftStatus") : "") +
					(r.regular && ["discount", "sale", "clear"].includes(mode) ? "<small>" + t("regular") + " · " + esc(r.regular + " " + preview.currency) + "</small>" : "") +
					"</span><strong>" + esc(r.before || r.regular || "–") +
					" → " + esc(r.after || r.regular || "–") + (stock ? "" : " " + esc(preview.currency)) + "</strong></div>").join("");
				render("review", "<b>" + t(mode) + (["raise", "lower", "discount"].includes(mode) ? " · " + esc(value) + "%" : "") + "</b>" + hint("reviewHint") + '<div class="ct-list">' + changes + "</div>" +
					footer(button("apply", "apply", false, true)), () => { preview = null; settings(); });
				bind("apply", apply);
			}));
		}
		function apply() {
			run(async () => {
				try { result = await post("catalog-tools/bulk/apply", { ...request, proof: preview.proof }); }
				finally { DoxPOS.refrescarStock(); DoxPOS.buscarProductos(1); }
				if (!alive()) { toast(labels.done + " " + result.done.length + (result.failed.length ? " · " + labels.verify : "")); return; }
				selected.clear(); preview = null; value = "";
				render("done", "<b>" + t("done") + " · " + result.done.length + "</b>" +
					(result.failed.length ? hint("verify") + result.failed.map((message) => "<div>" + esc(message) + "</div>").join("") : "") +
					footer(button("refresh", "refresh", false, true)));
				bind("refresh", () => load());
			}, true);
		}
		const paths = {
			percent: "M5 19 19 5M9 6.5a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0M20 17.5a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0",
			fixed_cart: "M2 4h3l3 12h11l3-9H6M10 20a1 1 0 1 1-2 0 1 1 0 0 1 2 0M20 20a1 1 0 1 1-2 0 1 1 0 0 1 2 0",
			fixed_product: "m3 7 9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M7.5 4.5l9 5",
			ticket: "M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4zM14 5v2m0 4v2m0 4v2",
			preview: "M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0",
			close: "M6 6l12 12M18 6 6 18", back: "M20 12H4m7-7-7 7 7 7",
			check: "M4 12l5 5L20 6", plus: "M5 12h14M12 5v14",
			edit: "m4 16 12-12 4 4-12 12-5 1zM14 6l4 4",
			share: "M12 15V3m-5 5 5-5 5 5M5 12H3v9h18v-9h-2",
		};
		function icon(name) {
			return '<svg class="ct-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + paths[name] + '"/></svg>';
		}
		function chip(state) {
			return '<small class="ct-status' + (state === "active" ? " is-live" : "") + '">' + t(state) + "</small>";
		}
		function couponRow(c) {
			const amount = !types.includes(c.type) ? icon("ticket") : esc(pretty(c.amount)) + (c.type === "percent" ? "%" : " " + esc(data.currency));
			const terms = [t("used") + " " + esc(c.used) + (c.limit ? "/" + esc(c.limit) : ""),
				c.minimum && numeric(c.minimum) ? t("minimum") + " " + esc(pretty(c.minimum) + " " + data.currency) : "",
				c.expires ? t("until") + " " + esc(shortDate(c.expires)) : t("noExpiry")];
			return '<div class="ct-row ct-promo"><div class="ct-value">' + icon(paths[c.type] ? c.type : "ticket") + "<b>" + amount +
				'</b></div><div class="ct-meta"><div class="ct-line"><b class="ct-code">' + esc(c.code) + "</b>" + chip(c.state) +
				"</div><small>" + t(types.includes(c.type) ? c.type : "otherType") + " · " + terms.filter(Boolean).join(" · ") +
				(c.restricted ? "<br>" + t("restrictions") : "") + (!c.editable ? "<br>" + t("unsupported") : "") + "</small></div>" +
				'<div class="ct-line">' + (data.enabled && c.editable ? button("edit" + c.id, "edit") : "") +
				(data.enabled && c.state === "active" ? button("share" + c.id, navigator.share ? "share" : "copy") : "") + "</div></div>";
		}
		async function share(row) {
			if (sharing || !alive() || !data.enabled || row.state !== "active" || stale) return;
			sharing = true;
			try {
				if (navigator.share) {
					try { await navigator.share({ text: row.code }); return; }
					catch (e) { if (e.name === "AbortError" || !alive()) return; }
				}
				await navigator.clipboard.writeText(row.code);
				if (alive()) toast(labels.copied);
			} catch {
				if (alive()) window.prompt(labels.copy, row.code);
			} finally { sharing = false; }
		}
		function edit(c) {
			const position = card.scrollTop;
			const restore = () => {
				card.scrollTop = position;
				get("edit" + c.id)?.focus({ preventScroll: true });
			};
			draft = { ...c, currency: data.currency };
			const field = (id, input = "text", suffix = "", placeholder = "") =>
				'<label class="ct-field"><span>' + t(id) + '</span><span class="ct-input"><input id="ct-' + id + '" value="' + esc(c[id]) +
				'" placeholder="' + esc(placeholder) + '"' + (id === "code" && c.id ? " readonly" : "") +
				(input === "date" ? ' type="date"' : ' inputmode="' + input + '"') +
				">" + (suffix ? '<b id="ct-unit-' + id + '">' + esc(suffix) + "</b>" : "") + "</span></label>";
			const toggle = (id, label) => '<label class="ct-switch"><span>' + t(label) + '</span><input role="switch" type="checkbox" id="ct-' + id + '"' + (c[id] ? " checked" : "") + "></label>";
			const options = types.map((type, i) => '<label><input type="radio" name="ct-kind" value="' + type + '"' +
				(c.type === type ? " checked" : "") + ">" + icon(type) + t(["percent", "order", "perProduct"][i]) + "</label>").join("");
			const ticket = '<aside class="ct-preview"><div class="ct-eyebrow">' + icon("preview") + t("preview") +
				'</div><div class="ct-ticket"><div class="ct-face"><div id="ct-state"></div><strong id="ct-price"></strong><div id="ct-scope"></div></div>' +
				'<div class="ct-stub">' + icon("ticket") + '<b id="ct-sample"></b></div></div><dl>' +
				["minimum", "totalUses", "expires"].map((k) => "<div><dt>" + t(k) + '</dt><dd id="ct-detail-' + k + '"></dd></div>').join("") +
				'</dl><div class="ct-summary" id="ct-stack"></div></aside>';
			render(c.id ? "editCoupon" : "newCoupon", '<form id="ct-edit-form"><div class="ct-editor"><div class="ct-fields">' +
				'<div class="ct-grid">' + field("code", "text", "", labels.codeExample) + field("amount", "decimal", "%", "0") + '</div>' +
				'<fieldset class="ct-kinds"><legend>' + t("type") + '</legend><div>' + options + '</div></fieldset>' +
				'<h4>' + t("conditions") + '</h4><div class="ct-grid">' + field("minimum", "decimal", data.currency, "0") +
				field("limit", "numeric", "", labels.unlimited) + '</div>' + field("expires", "date") + '<small id="ct-date-note">' + t("expiresNote") + "</small>" +
				toggle("individual", "individual") + (c.restricted ? hint("restrictions") : "") + "</div>" + ticket + "</div>" +
				'<div class="ct-save">' + toggle("active", "enabled") + button("save", "save", false, true) + "</div></form>", () => {
					if (!canLeave()) return;
					if (stale) reloadCoupons();
					else { showList(); restore(); }
				});
			get("save").type = "submit";
			get("code").spellcheck = false;
			get("code").setAttribute("autocorrect", "off");
			get("code").setAttribute("autocapitalize", "characters");
			get("code").required = !c.id;
			if (!c.id) get("code").maxLength = 64;
			get("amount").required = true;
			get("expires").setAttribute("aria-describedby", "ct-date-note");
			const note = document.createElement("small");
			note.textContent = (c.id ? labels.codeFixed + " " : "") + labels.plainAmount;
			get("code").closest(".ct-grid").after(note);
			get("save").innerHTML = icon("check") + t("save");
			get("close").innerHTML = icon("close");
			get("close").setAttribute("aria-label", labels.close);
			get("back").innerHTML = icon("back");
			get("back").setAttribute("aria-label", labels.back);
			const read = () => {
				for (const name of ["amount", "minimum", "limit", "expires"]) draft[name] = get(name).value.trim();
				if (!draft.id) {
					draft.code = get("code").value.trim();
					get("code").setCustomValidity(!draft.code && get("code").value ? labels.oneCode : "");
				}
				draft.active = get("active").checked;
				draft.individual = get("individual").checked;
				draft.type = root.querySelector("input[name=ct-kind]:checked").value;
			};
			const refresh = () => {
				read();
				const percent = draft.type === "percent";
				const unit = percent ? "%" : " " + data.currency;
				const invalid = draft.amount !== "" && (!plain(draft.amount) || numeric(draft.amount) <= 0 || (percent && numeric(draft.amount) > 100));
				get("amount").setCustomValidity(invalid && draft.amount !== c.amount ? labels.checkAmount : "");
				get("minimum").setCustomValidity(draft.minimum && !plain(draft.minimum) && draft.minimum !== c.minimum ? labels.plainAmount : "");
				get("limit").setCustomValidity(draft.limit && !/^[1-9]\d{0,8}$/.test(draft.limit) ? labels.checkAmount : "");
				get("edit-form").classList.toggle("ct-percent", percent);
				get("unit-amount").textContent = unit;
				get("sample").textContent = draft.code || labels.oneCode;
				get("price").textContent = invalid ? labels.checkAmount : pretty(draft.amount || "0") + unit;
				get("scope").textContent = labels[percent ? "discountOn" : draft.type === "fixed_product" ? "perProduct" : "order"];
				get("state").innerHTML = chip(!draft.active ? "paused" : draft.expires && draft.expires <= data.today ? "expired" :
					Number(draft.limit) > 0 && Number(draft.limit) <= (c.used || 0) ? "spent" : "active");
				get("detail-minimum").textContent = draft.minimum && !plain(draft.minimum) ? labels.checkAmount : numeric(draft.minimum) !== 0 ? pretty(draft.minimum) + " " + data.currency : labels.noMinimum;
				get("detail-totalUses").textContent = !get("limit").validity.valid ? labels.checkAmount : (c.used || 0) + " / " + (draft.limit || labels.unlimited);
				get("detail-expires").textContent = get("expires").validity.badInput ? labels.dateError : shortDate(draft.expires);
				get("stack").textContent = labels[draft.individual ? "notCombined" : "combinable"];
				dirty = !get("expires").checkValidity() || ["code", "type", "amount", "minimum", "limit", "expires", "active", "individual"].some((name) => draft[name] !== c[name]);
			};
			root.querySelectorAll("input").forEach((el) => { el.oninput = refresh; el.onchange = refresh; });
			refresh();
			get("edit-form").onsubmit = (event) => {
				event.preventDefault();
				if (stale || busy) return;
				read();
				if (!draft.code || !draft.amount) {
					get(!draft.code ? "code" : "amount").focus();
					return;
				}
				run(async () => {
					await post("catalog-tools/coupons/save", draft);
					dirty = false;
					writingNow = false;
					if (!alive()) return;
					toast(labels.created);
					const target = c.id ? page : 1;
					const search = c.id ? query : "";
					render(key, button("refresh", "refresh"));
					bind("refresh", () => load(target, search));
					try { await fetchPage(target, search); if (c.id && alive()) restore(); }
					catch (e) { if (alive()) error(e.message); }
				}, true);
			};
		}
		render(key, button("refresh", "refresh"));
		bind("refresh", () => load());
		load();
	}
})();
