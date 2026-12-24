<?php
/**
 * La caja: página completa, fuera del tema.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$logo  = dox_pos_logo_url();
$brand = dox_pos_brand_name();
$cfg   = dox_pos_js_config();
$im    = wc_get_price_decimals() > 0 ? 'decimal' : 'numeric'; // El teclado de los importes: con decimales, el que trae la coma.
$solo  = ! empty( $cfg['counter_only'] ); // El cajero de mostrador: solo ve el Mostrador (las demás pestañas siguen en la página, escondidas).
dox_pos_enqueue_caja( $cfg );
?>
<!doctype html>
<html <?php language_attributes(); ?> data-theme="<?php echo esc_attr( dox_pos_appearance() ); ?>">
<head>
<?php dox_pos_head(); ?>
</head>
<body>
<div class="app" id="app">
	<header class="bar">
		<span class="brand">
			<?php if ( $logo ) : ?>
				<img class="logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $brand ); ?>">
			<?php else : ?>
				<span class="brand-text"><?php echo esc_html( $brand ); ?></span>
			<?php endif; ?>
			<span class="cajita"><?php echo esc_html( $cfg['screen'] ); ?></span>
		</span>
		<nav class="tabs" id="tabs">
			<?php if ( $cfg['history_full'] ) : ?>
			<button type="button" data-t="panel" aria-pressed="false"<?php echo $solo ? ' hidden' : ''; ?>><?php esc_html_e( 'Dashboard', 'dox-pos' ); ?></button>
			<?php endif; ?>
			<button type="button" data-t="vender" aria-pressed="true"<?php echo $solo ? ' hidden' : ''; ?>><?php esc_html_e( 'Sell', 'dox-pos' ); ?></button>
			<?php if ( ! empty( $cfg['counter'] ) ) : // La tienda física (Ajustes > Ventas). ?>
			<button type="button" data-t="mostrador" aria-pressed="false"><?php esc_html_e( 'Counter', 'dox-pos' ); ?></button>
			<?php endif; ?>
			<button type="button" data-t="entrada" aria-pressed="false"<?php echo $solo ? ' hidden' : ''; ?>><?php esc_html_e( 'Inventory', 'dox-pos' ); ?></button>
			<button type="button" data-t="pedidos" aria-pressed="false"<?php echo $solo ? ' hidden' : ''; ?>><?php esc_html_e( 'Orders', 'dox-pos' ); ?> <span id="npend"></span></button>
			<?php if ( $cfg['products'] ) : ?>
			<button type="button" data-t="producto" aria-pressed="false"<?php echo $solo ? ' hidden' : ''; ?>><?php esc_html_e( 'Products', 'dox-pos' ); ?></button>
			<?php endif; ?>
			<button type="button" data-t="historial" aria-pressed="false"<?php echo $solo ? ' hidden' : ''; ?>><?php echo esc_html( $cfg['history_full'] ? __( 'Reports', 'dox-pos' ) : __( 'My day', 'dox-pos' ) ); ?></button>
			<?php
			if ( ! $solo ) {
				do_action( 'dox_pos_tabs', $cfg ); // Pestañas de los añadidos (el Pro pone Asistente).
			}
			?>
		</nav>
		<span class="user"><span class="u-name"><?php echo esc_html( $cfg['user'] ); ?></span><span class="u-sep" aria-hidden="true">·</span><a href="<?php echo esc_url( $cfg['logout'] ); ?>"><?php esc_html_e( 'Sign out', 'dox-pos' ); ?></a></span>
<?php if ( dox_pos_app_enabled() ) : // La conexión de teléfonos, apagada de fábrica. Sin sangría: apagada no deja ni un espacio. ?>
		<button type="button" class="gear phone" id="app-qr" aria-label="<?php esc_attr_e( 'Use it on your phone', 'dox-pos' ); ?>" title="<?php esc_attr_e( 'Use it on your phone', 'dox-pos' ); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="2" width="12" height="20" rx="2.5"/><path d="M11 18h2"/></svg></button>
<?php endif; ?>
		<?php if ( $cfg['shipping_setup'] ) : // Lo que se ajusta sin salir de la caja (quien administra). ?>
		<button type="button" class="gear" id="gear" aria-haspopup="menu" aria-expanded="false" aria-controls="gearmenu" aria-label="<?php esc_attr_e( 'Settings', 'dox-pos' ); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg></button>
		<?php endif; ?>
	</header>
	<?php do_action( 'dox_pos_after_header', $cfg ); // Avisos bajo la cabecera (el Pro pone el de datos de demostración). ?>
	<div class="cola" id="cola" hidden></div>

	<div class="body">
		<!-- ================= VENDER ================= -->
		<section class="tab" id="t-vender"<?php echo $solo ? ' hidden' : ''; ?>>
			<div class="paneseg"><div class="seg" id="paneseg">
				<button type="button" data-p="buscar" aria-pressed="true"><?php esc_html_e( 'Search products', 'dox-pos' ); ?></button>
				<button type="button" data-p="pedido" aria-pressed="false"><?php esc_html_e( 'The order', 'dox-pos' ); ?> <span id="npane"></span></button>
			</div></div>
			<div class="cols">
				<div class="col cat" id="col-cat">
					<div class="searchwrap"><input id="q" type="search" placeholder="<?php esc_attr_e( 'Search by name or SKU', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search products', 'dox-pos' ); ?>"></div>
					<div class="scroll"><ul class="res" id="res"></ul></div>
					<button type="button" class="cesta" id="cesta" hidden></button>
				</div>
				<div class="col ord" id="col-ord">
					<div class="volver"><button type="button" class="atras" data-seg="#paneseg"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg><?php esc_html_e( 'Keep searching', 'dox-pos' ); ?></button><button type="button" class="vaciar" id="vaciar"><?php esc_html_e( 'Empty all', 'dox-pos' ); ?></button></div>
					<div class="scroll">
						<div class="grp">
							<h4><?php esc_html_e( 'Products', 'dox-pos' ); ?> <span id="n-lin" class="cnt"></span> <button type="button" class="undo" id="f-libre"><?php esc_html_e( 'Without a product', 'dox-pos' ); ?></button></h4>
							<ul class="res" id="lineas"></ul>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'How the sale came in', 'dox-pos' ); ?></h4>
							<div class="chips" id="f-canal"></div>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'Customer', 'dox-pos' ); ?></h4>
							<div class="g2">
								<div class="field"><label for="f-nom"><?php esc_html_e( 'Name', 'dox-pos' ); ?></label><input id="f-nom" autocomplete="off"></div>
								<div class="field"><label for="f-tel"><?php echo esc_html( dox_pos_phone_label() ); ?></label><input id="f-tel" inputmode="tel" autocomplete="off"></div>
							</div>
							<div class="field mt"><label for="f-mail"><?php esc_html_e( 'Email', 'dox-pos' ); ?></label><input id="f-mail" type="email" inputmode="email" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="100"></div>
							<div class="cli-auto" id="f-cliente-auto" hidden></div>
							<?php if ( $cfg['customer_langs'] ) : // La tienda tiene varios idiomas: en cuál se le escribe a esta clienta. ?>
							<div class="field mt"><span class="lbl" id="f-lang-t"><?php esc_html_e( 'Emails and messages in', 'dox-pos' ); ?></span><div class="chips" id="f-lang" role="group" aria-labelledby="f-lang-t"></div></div>
							<?php endif; ?>
							<div class="g2 mt">
								<div class="field"><label for="f-dep"><?php echo esc_html( $cfg['state_label'] ); ?></label><select id="f-dep"></select></div>
								<div class="field"><label for="f-ciu"><?php esc_html_e( 'City', 'dox-pos' ); ?></label><input id="f-ciu" list="ciudades" autocomplete="off"><datalist id="ciudades"></datalist></div>
							</div>
							<?php if ( '' !== $cfg['postcode'] ) : // El país de la tienda usa código postal: va con la dirección. ?>
							<div class="gaz mt">
								<div class="field"><label for="f-dir"><?php esc_html_e( 'Address', 'dox-pos' ); ?></label><input id="f-dir" autocomplete="off"></div>
								<div class="field"><label for="f-cp"><?php echo esc_html( $cfg['postcode'] ); ?></label><input id="f-cp" autocomplete="off" autocapitalize="characters" spellcheck="false"></div>
							</div>
							<?php else : ?>
							<div class="field mt"><label for="f-dir"><?php esc_html_e( 'Address', 'dox-pos' ); ?></label><input id="f-dir" autocomplete="off"></div>
							<?php endif; ?>
							<?php if ( ! empty( $cfg['tax_id']['enabled'] ) ) : ?>
							<div class="field mt"><label for="f-doc"><?php echo esc_html( $cfg['tax_id']['label'] ); ?></label><input id="f-doc" maxlength="64" autocomplete="off" spellcheck="false"></div>
							<?php endif; ?>
						</div>
						<div class="grp">
							<h4>
								<?php esc_html_e( 'Payment', 'dox-pos' ); ?>
								<button type="button" class="undo" id="f-dividir" hidden></button>
							</h4>
							<div class="saldo" id="f-saldo" hidden></div>
							<div class="chips" id="f-pago"></div>
							<div class="partes repar" id="f-partes" hidden></div>
							<div class="field mt"<?php echo 0 === dox_pos_discount_max() ? ' hidden' : ''; // Sin descuentos para este usuario (Ajustes > Ventas). ?>><label for="f-desc"><?php esc_html_e( 'Discount', 'dox-pos' ); ?></label><input id="f-desc" value="0" inputmode="<?php echo esc_attr( $im ); ?>"></div>
						</div>
						<div class="grp" id="g-envio">
							<h4>
								<?php esc_html_e( 'Shipping', 'dox-pos' ); ?>
								<?php if ( $cfg['shipping_setup'] ) : // Quien administra pone los costos de envío desde aquí mismo. ?>
								<button type="button" class="undo" id="f-envio-cfg"><?php esc_html_e( 'Shipping costs', 'dox-pos' ); ?></button>
								<?php endif; ?>
							</h4>
							<div class="chips" id="f-envio"></div>
							<div class="field mt"><label for="f-env"><?php esc_html_e( 'Shipping cost', 'dox-pos' ); ?></label><input id="f-env" value="0" inputmode="<?php echo esc_attr( $im ); ?>"></div>
						</div>
						<div class="grp">
							<h4>
								<?php esc_html_e( 'Note', 'dox-pos' ); ?>
								<?php if ( ! empty( $cfg['backdate'] ) ) : // Solo quien administra: una venta que se registra con la fecha de otro día. ?>
								<button type="button" class="undo" id="f-otrodia" aria-expanded="false" aria-controls="f-otrodia-box"><?php esc_html_e( 'Sale from another day', 'dox-pos' ); ?></button>
								<?php endif; ?>
							</h4>
							<textarea id="f-nota" aria-label="<?php esc_attr_e( 'Note', 'dox-pos' ); ?>"></textarea>
							<?php if ( ! empty( $cfg['backdate'] ) ) : ?>
							<div class="g2 mt" id="f-otrodia-box" hidden>
								<div class="field"><label for="f-od-fecha"><?php esc_html_e( 'Sale date', 'dox-pos' ); ?></label><input id="f-od-fecha" type="date" min="<?php echo esc_attr( $cfg['backdate']['min'] ); ?>" max="<?php echo esc_attr( $cfg['backdate']['max'] ); ?>"></div>
								<div class="field"><label for="f-od-motivo"><?php esc_html_e( 'Reason', 'dox-pos' ); ?></label><input id="f-od-motivo" maxlength="200" autocomplete="off" placeholder="<?php esc_attr_e( 'E.g. it was sold on the 31st and we did not get to record it', 'dox-pos' ); ?>"></div>
								<p class="hint"><?php esc_html_e( 'It counts on that day in the reports. You can go back up to 7 days, and it has to be a sale already paid.', 'dox-pos' ); ?></p>
							</div>
							<?php endif; ?>
						</div>
					</div>
					<div class="foot">
						<div class="sum" id="sum"></div>
						<button type="button" class="go" id="reg"><?php esc_html_e( 'Paid: record the sale', 'dox-pos' ); ?></button>
						<button type="button" class="go alt" id="apartar"><?php esc_html_e( 'Not paid yet: put on layaway', 'dox-pos' ); ?></button>
					</div>
				</div>
			</div>
		</section>

		<!-- ================= ENTRÓ MERCANCÍA ================= -->
		<section class="tab" id="t-entrada" hidden>
			<div class="paneseg"><div class="seg" id="paneseg2">
				<button type="button" data-p="buscar" aria-pressed="true"><?php esc_html_e( 'Search products', 'dox-pos' ); ?></button>
				<button type="button" data-p="pedido" aria-pressed="false"><?php esc_html_e( 'What arrived', 'dox-pos' ); ?> <span id="npane2"></span></button>
			</div></div>
			<div class="cols">
				<div class="col cat" id="col-cat2">
					<div class="searchwrap"><input id="q2" type="search" placeholder="<?php esc_attr_e( 'Search what arrived', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search what arrived', 'dox-pos' ); ?>"></div>
					<?php // En el teléfono, el Excel y los costos van aquí, bajo el buscador: no tienen que ver con registrar lo que llegó. ?>
					<div class="xl">
						<a class="xlb" href="<?php echo esc_url( add_query_arg( 'descargar', 'inventario', dox_pos_url() ) ); ?>" download><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg><?php esc_html_e( 'Download Excel', 'dox-pos' ); ?></a>
						<?php if ( $cfg['costs'] ) : ?>
						<button type="button" class="xlb" id="e-costos2"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3"/><path d="m7 8 5-5 5 5"/><path d="M5 21h14"/></svg><?php esc_html_e( 'Upload costs', 'dox-pos' ); ?></button>
						<?php endif; ?>
					</div>
					<div class="scroll"><ul class="res" id="res2"></ul></div>
					<button type="button" class="cesta" id="cesta2" hidden></button>
				</div>
				<div class="col ord" id="col-ord2">
					<div class="volver"><button type="button" class="atras" data-seg="#paneseg2"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg><?php esc_html_e( 'Keep searching', 'dox-pos' ); ?></button><button type="button" class="vaciar" id="vaciar2"><?php esc_html_e( 'Empty all', 'dox-pos' ); ?></button></div>
					<div class="scroll">
						<div class="grp">
							<h4><?php esc_html_e( 'Where it comes from', 'dox-pos' ); ?></h4>
							<div class="g2">
								<div class="field"><label for="e-prov"><?php esc_html_e( 'Supplier', 'dox-pos' ); ?></label><input id="e-prov" autocomplete="off"></div>
								<div class="field"><label for="e-fac"><?php esc_html_e( 'Invoice or delivery note', 'dox-pos' ); ?></label><input id="e-fac" autocomplete="off"></div>
							</div>
							<div class="field mt"><label for="e-fec"><?php esc_html_e( 'Date', 'dox-pos' ); ?></label><input id="e-fec" type="date"></div>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'What arrived', 'dox-pos' ); ?> <span id="n-lin2" class="cnt"></span></h4>
							<ul class="res" id="lineas2"></ul>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'Note', 'dox-pos' ); ?></h4>
							<textarea id="e-nota" aria-label="<?php esc_attr_e( 'Note', 'dox-pos' ); ?>"></textarea>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'Latest stock entries', 'dox-pos' ); ?></h4>
							<ul class="res" id="entradas"></ul>
						</div>
						<div class="grp solo-ancho">
							<h4><?php esc_html_e( 'Full inventory', 'dox-pos' ); ?></h4>
							<a class="go alt dl" id="e-excel" href="<?php echo esc_url( add_query_arg( 'descargar', 'inventario', dox_pos_url() ) ); ?>" download><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg><?php esc_html_e( 'Download as Excel', 'dox-pos' ); ?></a>
							<p class="hint"><?php echo esc_html( $cfg['costs'] ? __( 'Every product with size, color, price, cost, stock and its value (at price and at cost), plus a summary by category. Opens in Excel, Numbers or Google Sheets.', 'dox-pos' ) : __( 'Every product with size, color, price, stock and its value, plus a summary by category. Opens in Excel, Numbers or Google Sheets.', 'dox-pos' ) ); ?></p>
						</div>
						<?php if ( $cfg['costs'] ) : // Los costos de golpe, desde ese mismo Excel con la columna Costo llena. ?>
						<div class="grp solo-ancho">
							<h4><?php esc_html_e( 'Upload costs', 'dox-pos' ); ?></h4>
							<input type="file" id="e-costos-file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" hidden>
							<button type="button" class="go alt dl" id="e-costos"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 15V3"/><path d="m7 8 5-5 5 5"/><path d="M5 21h14"/></svg><?php esc_html_e( 'Upload costs from Excel', 'dox-pos' ); ?></button>
							<p class="hint"><?php esc_html_e( 'Download the inventory, fill in the Cost column (on each size row, or on the product row to set it for all of them) and upload it here. It only changes costs: it does not touch stock or prices.', 'dox-pos' ); ?></p>
						</div>
						<?php endif; ?>
					</div>
					<div class="foot">
						<div class="sum" id="sum2"></div>
						<button type="button" class="go" id="reg2"><?php esc_html_e( 'Save the entry and add the stock', 'dox-pos' ); ?></button>
						<?php if ( ! empty( $cfg['writeoff'] ) ) : // Dar de baja lo dañado o perdido: las mismas líneas, pero restan. ?>
						<button type="button" class="go alt" id="baja2"><?php esc_html_e( 'Write these off instead', 'dox-pos' ); ?></button>
						<?php endif; ?>
					</div>
				</div>
			</div>
		</section>

		<!-- ================= PEDIDOS ================= -->
		<section class="tab" id="t-pedidos" hidden>
			<div class="searchwrap"><input id="ped-q" type="search" placeholder="<?php esc_attr_e( 'Name, phone, product or order number', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search orders', 'dox-pos' ); ?>"></div>
			<div class="chips ped-filtros" id="ped-filtros" hidden></div>
			<div class="wrapx">
				<table class="ped">
					<thead><tr>
						<th><?php esc_html_e( 'Order', 'dox-pos' ); ?></th>
						<th><?php esc_html_e( 'Customer', 'dox-pos' ); ?></th>
						<th><?php esc_html_e( 'Products', 'dox-pos' ); ?></th>
						<th><?php esc_html_e( 'Channel', 'dox-pos' ); ?></th>
						<th><?php esc_html_e( 'Payment', 'dox-pos' ); ?></th>
						<th class="num"><?php esc_html_e( 'Total', 'dox-pos' ); ?></th>
						<th><?php esc_html_e( 'Status', 'dox-pos' ); ?></th>
						<th></th>
					</tr></thead>
					<tbody id="tped"></tbody>
				</table>
				<p class="empty big-empty" id="ped-empty" hidden><?php echo esc_html( dox_pos_show_web_orders() ? __( 'Orders from the register and from the website will show up here.', 'dox-pos' ) : __( 'The orders you record from the register will show up here.', 'dox-pos' ) ); ?></p>
			</div>
		</section>

		<?php if ( $cfg['products'] ) : ?>
		<!-- ================= PRODUCTOS: crear uno nuevo o editar uno ================= -->
		<section class="tab" id="t-producto" hidden>
			<div class="col prodcol">
				<?php // Productos abre con la lista; cada producto se abre en su ficha, con la flecha para volver. ?>
				<div class="pcab" id="p-cab"><h2><?php esc_html_e( 'Products', 'dox-pos' ); ?></h2><button type="button" class="nuevo sec" id="p-etiquetas" aria-label="<?php esc_attr_e( 'Labels', 'dox-pos' ); ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5v14M7 5v14M11 5v14M14 5v14M18 5v14M21 5v14"/></svg><span><?php esc_html_e( 'Labels', 'dox-pos' ); ?></span></button><button type="button" class="nuevo" id="p-nuevo"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg><?php esc_html_e( 'New product', 'dox-pos' ); ?></button></div>
				<div class="fcab" id="p-fcab" hidden><button type="button" id="p-atras"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg><span id="p-atras-txt"><?php esc_html_e( 'Products', 'dox-pos' ); ?></span></button><span class="ft" id="p-ftit"></span></div>
				<div class="scroll">
					<div class="prodwrap" id="p-buscar" hidden>
						<div class="grp" id="p-listgrp">
							<div class="searchwrap"><input id="p-q" type="search" placeholder="<?php esc_attr_e( 'Name or SKU', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search for the product', 'dox-pos' ); ?>"></div>
							<ul class="res" id="p-res"></ul>
							<div class="pager" id="p-pager" hidden><button type="button" class="mini" id="p-prev"><?php esc_html_e( 'Previous', 'dox-pos' ); ?></button><span id="p-pager-txt"></span><button type="button" class="mini" id="p-next"><?php esc_html_e( 'Next', 'dox-pos' ); ?></button></div>
							<?php if ( ! empty( $cfg['can_trash'] ) ) : ?>
							<button type="button" class="undo trashlink" id="p-trashlink" hidden></button>
							<?php endif; ?>
							<p class="hint"><?php esc_html_e( 'Here you can change the name, the category, the price, the photos, the description, the units and whether it is published, and add, change or remove sizes and colors. To change the SKU, you have to go into WooCommerce.', 'dox-pos' ); ?></p>
						</div>
						<?php if ( ! empty( $cfg['can_trash'] ) ) : ?>
						<div class="grp" id="p-trashview" hidden>
							<div class="trashhead"><button type="button" class="undo" id="p-trash-back"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg><?php esc_html_e( 'Products', 'dox-pos' ); ?></button><h4><?php esc_html_e( 'Trash', 'dox-pos' ); ?></h4></div>
							<p class="hint" id="p-trash-hint"></p>
							<div class="searchwrap" id="p-trash-search"><input id="p-trash-q" type="search" placeholder="<?php esc_attr_e( 'Name or SKU', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search the trash', 'dox-pos' ); ?>"></div>
							<ul class="res" id="p-trashlist"></ul>
							<div class="vermas" id="p-trash-more-wrap" hidden><button type="button" class="mini" id="p-trash-more"><span></span><b></b><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button></div>
						</div>
						<?php endif; ?>
					</div>
					<div class="prodwrap" id="p-form">
						<div class="editbar" id="p-editbar" hidden><span><b id="p-edit-title"></b><i id="p-edit-hint"></i></span><span class="editacts"><button type="button" class="undo" id="p-duplicar"><?php esc_html_e( 'Create similar', 'dox-pos' ); ?></button><a class="undo" id="p-edit-view" href="#" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14 21 3"/></svg><?php esc_html_e( 'View in the store', 'dox-pos' ); ?></a></span></div>
						<div class="newbar" id="p-newbar"><i><?php esc_html_e( 'Fill in what you know; before creating you will see a summary to review. What you type is kept on this phone until you create it.', 'dox-pos' ); ?></i><button type="button" class="undo" id="p-vaciar" hidden><?php esc_html_e( 'Start over', 'dox-pos' ); ?></button></div>
						<div class="grp">
							<h4><?php esc_html_e( 'Photos', 'dox-pos' ); ?> <span class="cnt" id="p-nfotos"></span></h4>
							<div class="fotos" id="p-fotos"></div>
							<input type="file" id="p-file" accept="image/*,.heic,.heif" multiple hidden>
							<p class="hint"><?php esc_html_e( 'The first one is the main photo. iPhone photos (HEIC) work: the store keeps them as WebP and the original is not stored.', 'dox-pos' ); ?></p>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'The product', 'dox-pos' ); ?></h4>
							<?php dox_pos_product_form_slot( 'name_before', $cfg ); // Los añadidos meten aquí lo suyo (el Pro: las pestañas de idioma). ?>
							<div class="field"><label for="p-nom"><?php esc_html_e( 'Name', 'dox-pos' ); ?></label><input id="p-nom" autocomplete="off" placeholder="<?php esc_attr_e( 'Classic backpack', 'dox-pos' ); ?>"><?php dox_pos_product_form_slot( 'name_after', $cfg ); ?><p class="fwarn" id="p-nom-dup" hidden></p></div>
							<div class="field mt"><span class="lbl" id="p-cats-label"><?php esc_html_e( 'Category', 'dox-pos' ); ?></span><div class="catgroups" id="p-cats" role="group" aria-labelledby="p-cats-label"></div>
								<div class="nuevacat" id="p-nuevacat" hidden><?php // Una categoría nueva: se crea al momento y queda elegida (la abre el botón "Nueva categoría…", que pinta el JS). ?>
									<input id="p-cat-nom" placeholder="<?php esc_attr_e( 'Category name', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Name of the new category', 'dox-pos' ); ?>">
									<select id="p-cat-padre" aria-label="<?php esc_attr_e( 'Inside another category', 'dox-pos' ); ?>"></select>
									<button type="button" class="mini" id="p-cat-add"><?php esc_html_e( 'Add', 'dox-pos' ); ?></button>
								</div>
								<p class="tipotalla" id="p-varia" hidden></p><?php // Por qué varían los productos de la categoría elegida ("Termos varía por Capacidad y Color · Cambiar"). ?>
								<div class="variabox" id="p-variabox" hidden><?php // Cambiarlo: dos menús, un atributo nuevo y guardar (lo pinta el JS). ?></div>
							</div>
							<div class="g2 mt">
								<div class="field"><label for="p-precio"><?php esc_html_e( 'Price', 'dox-pos' ); ?></label><input id="p-precio" inputmode="<?php echo esc_attr( $im ); ?>" autocomplete="off" placeholder="0"></div>
								<div class="field"><label for="p-oferta"><?php esc_html_e( 'Sale price', 'dox-pos' ); ?> <span class="cnt"><?php esc_html_e( 'optional', 'dox-pos' ); ?></span></label><input id="p-oferta" inputmode="<?php echo esc_attr( $im ); ?>" autocomplete="off" placeholder="0"></div>
							</div>
							<p class="hint" id="p-oferta-hint" hidden></p>
							<div class="field mt"><label for="p-sku"><?php esc_html_e( 'SKU', 'dox-pos' ); ?></label><input id="p-sku" autocomplete="off" autocapitalize="characters" spellcheck="false"><span class="pstatus" id="p-sku-st" aria-live="polite"></span></div>
							<?php dox_pos_product_form_slot( 'price_after', $cfg ); // Los añadidos meten aquí lo suyo (el Pro: un precio por zona). ?>
							<?php if ( $cfg['costs'] ) : // El costo por unidad, solo para quien administra. ?>
							<div class="g2 mt">
								<div class="field"><label for="p-costo"><?php esc_html_e( 'Cost per unit', 'dox-pos' ); ?></label><input id="p-costo" inputmode="<?php echo esc_attr( $im ); ?>" autocomplete="off" placeholder="0"></div>
								<div class="field"><span class="lbl"><?php esc_html_e( 'Profit', 'dox-pos' ); ?></span><p class="margen" id="p-margen"><?php esc_html_e( 'Enter a price and a cost.', 'dox-pos' ); ?></p></div>
							</div>
							<p class="hint"><?php esc_html_e( 'What you paid for each unit, including the supplier\'s shipping if there was any. Only people who administer the store can see it, and the profit is kept with every sale. A product with sizes carries one cost for all of them; if one costs something different, set it in WooCommerce.', 'dox-pos' ); ?></p>
							<?php endif; ?>
						</div>
						<div class="grp" id="g-convertir" hidden>
							<h4><?php esc_html_e( 'Sizes or colors', 'dox-pos' ); ?></h4>
							<button type="button" class="mini" id="p-convertir-btn"><?php esc_html_e( 'Make variable (add sizes or colors)', 'dox-pos' ); ?></button>
							<p class="hint" id="p-convertir-hint"><?php esc_html_e( 'Keeps the photos, SKU, price and sales history.', 'dox-pos' ); ?></p>
						</div>
						<div class="grp" id="g-colores">
							<h4><span id="p-col-tit"><?php esc_html_e( 'Colors', 'dox-pos' ); ?></span> <span class="cnt" id="p-ncol"></span></h4><?php // El título es el de la segunda opción: Colores, o Material. ?>
							<div class="chips" id="p-colores"></div>
							<div class="tonos" id="p-tonos" hidden></div><?php // Los colores elegidos que no tienen tono: aquí se les pone (lo pinta el JS). ?>
							<div class="nuevocolor" id="p-nuevocolor" hidden>
								<label class="swatchpick" id="p-color-swatch" title="<?php esc_attr_e( 'Pick the shade', 'dox-pos' ); ?>"><input type="color" id="p-color-hex" value="#F4C1C0" aria-label="<?php esc_attr_e( 'Shade of the new color', 'dox-pos' ); ?>"></label>
								<input id="p-color-nom" placeholder="<?php esc_attr_e( 'Color name', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Name of the new color', 'dox-pos' ); ?>">
								<button type="button" class="mini" id="p-color-add"><?php esc_html_e( 'Add', 'dox-pos' ); ?></button>
							</div>
							<p class="hint" id="p-colores-hint"><?php esc_html_e( 'No colors: the product only varies by size.', 'dox-pos' ); ?></p>
						</div>
						<div class="grp" id="g-tallas">
							<h4><span id="p-fila-tit"><?php esc_html_e( 'Sizes', 'dox-pos' ); ?></span> <span class="cnt" id="p-ntal"></span></h4><?php // El de la primera opción: Tallas, o Capacidad. ?>
							<div class="chips" id="p-tallas"></div>
							<div class="nuevacat" id="p-nuevatalla" hidden><?php // Una talla nueva: se crea al momento en las tallas de la categoría y queda marcada. ?>
								<input id="p-talla-nom" placeholder="<?php esc_attr_e( 'Size, for example 42', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Name of the new size', 'dox-pos' ); ?>">
								<button type="button" class="mini" id="p-talla-add"><?php esc_html_e( 'Add', 'dox-pos' ); ?></button>
							</div>
							<p class="hint" id="p-tallas-hint"><?php esc_html_e( 'Choose the category and its sizes appear.', 'dox-pos' ); ?></p>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'Units', 'dox-pos' ); ?></h4>
							<div class="qcards" id="p-qty"></div><?php // Una tarjeta por color: sus tallas y, debajo, las unidades que comparten (las pinta el JS). ?>
							<p class="hint" id="p-qty-shared" hidden></p>
						</div>
						<div class="grp" id="g-paquete">
							<h4><?php esc_html_e( 'Weight and size', 'dox-pos' ); ?> <span class="cnt"><?php esc_html_e( 'optional', 'dox-pos' ); ?></span></h4>
							<div class="chips tira" id="p-paquetes" hidden></div><?php // Los paquetes que más se repiten en la tienda: un toque y quedan puestos (los pinta el JS). ?>
							<div class="pack">
								<div class="field"><label for="p-peso"><?php esc_html_e( 'Weight', 'dox-pos' ); ?></label><span class="uwrap"><input id="p-peso" inputmode="decimal" autocomplete="off" placeholder="0"><i><?php echo esc_html( $cfg['units']['weight'] ); ?></i></span></div>
								<div class="field"><label for="p-largo"><?php esc_html_e( 'Length', 'dox-pos' ); ?></label><span class="uwrap"><input id="p-largo" inputmode="decimal" autocomplete="off" placeholder="0"><i><?php echo esc_html( $cfg['units']['dimension'] ); ?></i></span></div>
								<div class="field"><label for="p-ancho"><?php esc_html_e( 'Width', 'dox-pos' ); ?></label><span class="uwrap"><input id="p-ancho" inputmode="decimal" autocomplete="off" placeholder="0"><i><?php echo esc_html( $cfg['units']['dimension'] ); ?></i></span></div>
								<div class="field"><label for="p-alto"><?php esc_html_e( 'Height', 'dox-pos' ); ?></label><span class="uwrap"><input id="p-alto" inputmode="decimal" autocomplete="off" placeholder="0"><i><?php echo esc_html( $cfg['units']['dimension'] ); ?></i></span></div>
							</div>
							<p class="hint" id="p-paquete-hint"><?php esc_html_e( 'The product already packed, ready to ship. It is what the shipping by weight and the carriers’ labels use.', 'dox-pos' ); ?></p>
						</div>
						<div class="grp">
							<h4><?php esc_html_e( 'Description', 'dox-pos' ); ?> <span class="cnt"><?php esc_html_e( 'optional', 'dox-pos' ); ?></span></h4>
							<?php dox_pos_product_form_slot( 'short_before', $cfg ); ?>
							<div class="field"><label for="p-corta"><?php esc_html_e( 'Short description', 'dox-pos' ); ?></label><textarea id="p-corta" class="corta" placeholder="<?php esc_attr_e( 'One line under the price', 'dox-pos' ); ?>"></textarea><?php dox_pos_product_form_slot( 'short_after', $cfg ); ?></div>
							<div class="field mt"><label for="p-desc"><?php esc_html_e( 'Description', 'dox-pos' ); ?></label><textarea id="p-desc" placeholder="<?php esc_attr_e( 'Materials, details, care or dimensions…', 'dox-pos' ); ?>"></textarea><?php dox_pos_product_form_slot( 'description_after', $cfg ); ?></div>
						</div>
						<div class="grp">
							<label class="switch"><input type="checkbox" id="p-pub" checked><span class="switch-ui" aria-hidden="true"></span><span><span id="p-pub-text"><?php esc_html_e( 'Publish in the store now', 'dox-pos' ); ?></span><i id="p-pub-hint"><?php esc_html_e( 'Off: it is saved but hidden; you publish it later from Products.', 'dox-pos' ); ?></i></span></label>
						</div>
						<?php if ( ! empty( $cfg['can_trash'] ) ) : ?>
						<div class="grp trashbox" id="p-trashbox" hidden>
							<button type="button" class="trashbtn" id="p-trash"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="M19 6l-1 14H6L5 6"/><path d="M10 11v6M14 11v6"/></svg><span><?php esc_html_e( 'Move to trash', 'dox-pos' ); ?></span></button>
							<p class="hint"><?php esc_html_e( 'It disappears from the store and the register. You can bring it back from Trash, in Products.', 'dox-pos' ); ?></p>
						</div>
						<?php endif; ?>
					</div>
				</div>
				<div class="foot" id="p-foot">
					<div class="prodwrap">
						<div class="sum" id="p-sum"></div>
						<button type="button" class="go" id="p-crear"><?php esc_html_e( 'Create product', 'dox-pos' ); ?></button>
					</div>
				</div>
			</div>
		</section>
		<?php endif; ?>
		<?php if ( $cfg['history_full'] ) : ?>
		<!-- ================= PANEL: las cifras del día, como cuadro de mando ================= -->
		<section class="tab" id="t-panel" hidden>
			<div class="scroll"><div class="histwrap pnl" id="panel"></div></div>
		</section>
		<?php endif; ?>

		<!-- ================= HISTORIAL: ventas, la caja del día y los movimientos ================= -->
		<section class="tab" id="t-historial" hidden>
			<div class="histbar">
				<?php if ( $cfg['history_full'] ) : ?>
				<div class="seg" id="h-periodo" role="group" aria-label="<?php esc_attr_e( 'Period', 'dox-pos' ); ?>">
					<button type="button" data-p="hoy" aria-pressed="true"><?php esc_html_e( 'Today', 'dox-pos' ); ?></button>
					<button type="button" data-p="semana" aria-pressed="false"><?php esc_html_e( 'This week', 'dox-pos' ); ?></button>
					<button type="button" data-p="mes" aria-pressed="false"><?php esc_html_e( 'This month', 'dox-pos' ); ?></button>
					<button type="button" data-p="fechas" aria-pressed="false"><?php esc_html_e( 'Dates', 'dox-pos' ); ?></button>
				</div>
				<div class="hfechas" id="h-fechas" hidden><input type="date" id="h-desde" aria-label="<?php esc_attr_e( 'From', 'dox-pos' ); ?>"><span><?php esc_html_e( 'to', 'dox-pos' ); ?></span><input type="date" id="h-hasta" aria-label="<?php esc_attr_e( 'To', 'dox-pos' ); ?>"></div>
				<div class="seg" id="h-vista" role="group" aria-label="<?php esc_attr_e( 'Reports', 'dox-pos' ); ?>">
					<button type="button" data-v="ventas" aria-pressed="true"><?php esc_html_e( 'Sales', 'dox-pos' ); ?></button>
					<button type="button" data-v="caja" aria-pressed="false"><?php esc_html_e( 'Daily cash', 'dox-pos' ); ?></button>
					<button type="button" data-v="mov" aria-pressed="false"><?php esc_html_e( 'Movements', 'dox-pos' ); ?></button>
					<button type="button" data-v="saldo" aria-pressed="false"><?php esc_html_e( 'Store credit', 'dox-pos' ); ?></button>
					<?php do_action( 'dox_pos_history_views', $cfg ); // Vistas de los añadidos (el Pro pone Rendimiento): un botón data-v="<vista>". ?>
				</div>
				<?php endif; ?>
			</div>
			<div class="scroll"><div class="histwrap">
				<div class="hfil" id="h-fil" hidden>
					<div class="searchwrap"><input id="h-q" type="search" placeholder="<?php esc_attr_e( 'Product or SKU', 'dox-pos' ); ?>" autocomplete="off" aria-label="<?php esc_attr_e( 'Search the movements', 'dox-pos' ); ?>"></div>
					<div class="chips" id="h-tipo"></div>
				</div>
				<div id="h-ventas"></div>
				<div id="h-caja" hidden></div>
				<div id="h-mov" hidden></div>
				<div id="h-saldo" hidden></div>
				<?php do_action( 'dox_pos_history_panels', $cfg ); // Sus paneles: un div id="h-<vista>" oculto. ?>
			</div></div>
		</section>

		<?php
		if ( ! empty( $cfg['counter'] ) ) {
			include DOX_POS_PATH . 'templates/counter.php';
		} elseif ( $solo ) { // Cajero de mostrador con el Mostrador apagado: que sepa por qué no ve nada.
			echo '<section class="tab" id="t-mostrador"><div class="big-empty"><p>' . esc_html__( 'The Counter is turned off. Ask whoever manages the shop to turn it on in Settings, Sales tab.', 'dox-pos' ) . '</p></div></section>';
		}
		do_action( 'dox_pos_sections', $cfg ); // El Pro pone aquí la pestaña Asistente.
		?>
	</div>
	<?php // En el teléfono las pestañas bajan aquí, como en una app: las cuatro de cada día y "Más" con el resto. La arma caja.js con las de #tabs. ?>
	<nav class="tabbar" id="tabbar" aria-label="<?php esc_attr_e( 'Sections', 'dox-pos' ); ?>" data-more="<?php esc_attr_e( 'More', 'dox-pos' ); ?>"></nav>
	<div class="toasts" id="toasts" aria-live="polite"></div>
	<?php if ( $cfg['shipping_setup'] ) : ?>
	<div class="gearmenu" id="gearmenu" role="menu" aria-labelledby="gear" hidden>
		<button type="button" role="menuitem" id="gm-envios"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/></svg><?php esc_html_e( 'Shipping costs', 'dox-pos' ); ?></button>
		<?php if ( ! empty( $cfg['settings_url'] ) ) : ?>
		<a role="menuitem" href="<?php echo esc_url( $cfg['settings_url'] ); ?>" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14 21 3"/></svg><?php esc_html_e( 'All the settings', 'dox-pos' ); ?></a>
		<?php endif; ?>
		<a role="menuitem" href="<?php echo esc_url( dox_pos_help_url() ); ?>" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg><?php esc_html_e( 'Guide', 'dox-pos' ); ?></a>
	</div>
	<div class="sheet" id="sheet" hidden>
		<div class="sheet-card" id="sheet-card" role="dialog" aria-modal="true" aria-labelledby="sheet-title" tabindex="-1">
			<div class="sheet-top" id="sheet-top">
				<span class="sheet-grab" aria-hidden="true"></span>
				<div class="sheet-head">
					<button type="button" class="sheet-nav" id="sheet-back" hidden><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg><span id="sheet-back-txt"></span></button>
					<h3 id="sheet-title"></h3>
					<button type="button" class="sheet-nav end" id="sheet-done"><?php esc_html_e( 'Done', 'dox-pos' ); ?></button>
				</div>
			</div>
			<div class="sheet-views" id="sheet-views"></div>
		</div>
	</div>
	<?php endif; ?>
	<div class="modal" id="modal" hidden><div class="card" id="modal-card" role="dialog" aria-modal="true"></div></div>
</div>
<?php
do_action( 'dox_pos_scripts', $cfg ); // Los añadidos encolan los suyos, con dependencia de dox-pos-caja.
dox_pos_enqueue_start();                // La línea que arranca la caja, detrás de todos.
wp_print_scripts( dox_pos_assets( 'script' ) ); // caja.js con su configuración delante, luego los de los añadidos y al final el arranque.
?>
</body>
</html>
