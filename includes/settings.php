<?php
/**
 * Los ajustes: Dox Plugins > POS, o WooCommerce > Dox POS sin el menú común. Todo lo que
 * cambia de una tienda a otra: la marca (nombre, logo, colores, fuentes), la pantalla (nombre y ruta), las
 * ventas (canales y formas de pago), los apartados (plazo y mensaje) y los
 * envíos (transportadoras). Los valores de fábrica son los de la primera
 * tienda; para otra marca se cambian desde aquí, sin tocar código.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =====================================================================
 * Valores de fábrica
 * ===================================================================== */

/**
 * Los cinco colores base. El resto de tonos (bordes, fondos hundidos, texto
 * secundario) se derivan de estos, así que con cinco se viste toda la caja.
 */
function dox_pos_default_colors() {
	return array(
		'bg'      => '#FFF9F4', // Fondo.
		'bar'     => '#26221F', // Barra superior.
		'primary' => '#FF8D27', // Botones y pestaña activa.
		'soft'    => '#FFE8CC', // Etiquetas, burbuja de WhatsApp y fotos que faltan.
		'ink'     => '#26221F', // Texto.
	);
}

function dox_pos_default_fonts() {
	return array(
		'ui'    => 'Poppins',
		'serif' => 'Manrope',
	);
}

/**
 * La familia de la interfaz: la del teléfono o el computador, sin descargar nada.
 */
function dox_pos_system_stack() {
	return '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif';
}

/**
 * Las fuentes para los totales y los títulos que no hay que descargar: ya vienen con el sistema.
 * Cada una lleva detrás las equivalentes de los demás sistemas, así que una tienda que elige
 * Charter (Mac y iPhone) ve Cambria en Windows y Georgia donde no haya ninguna de las dos.
 *
 * @return array<string,array{0:string,1:string}> clave => [nombre, familias del CSS].
 */
function dox_pos_local_fonts() {
	return array(
		'system'      => array( __( 'The one from the system (no serif)', 'dox-pos' ), dox_pos_system_stack() ),
		'georgia'     => array( 'Georgia', 'Georgia,serif' ),
		'charter'     => array( 'Charter', 'Charter,Cambria,Georgia,serif' ),
		'iowan'       => array( 'Iowan Old Style', '"Iowan Old Style","Palatino Linotype",Palatino,Georgia,serif' ),
		'palatino'    => array( 'Palatino', 'Palatino,"Palatino Linotype","Book Antiqua",Georgia,serif' ),
		'baskerville' => array( 'Baskerville', 'Baskerville,Cambria,Georgia,serif' ),
		'times'       => array( 'Times New Roman', '"Times New Roman",Times,serif' ),
	);
}

/**
 * Cuál de ellas usa la tienda para los totales y los títulos. De fábrica, la del sistema.
 *
 * @return string La clave.
 */
function dox_pos_local_font() {
	$b   = dox_pos_brand();
	$key = isset( $b['font_local'] ) ? (string) $b['font_local'] : '';
	return isset( dox_pos_local_fonts()[ $key ] ) ? $key : 'system';
}

/**
 * Las familias del CSS de esa elección, que son también el respaldo de la fuente de Google.
 *
 * @return string
 */
function dox_pos_local_font_stack() {
	return dox_pos_local_fonts()[ dox_pos_local_font() ][1];
}

/**
 * Los canales de fábrica. Donde se usa WhatsApp, por ahí llega casi todo; donde no (Estados Unidos y
 * los demás de dox_pos_whatsapp_country), la venta por chat entra por Instagram, TikTok y Facebook.
 *
 * @return array<int,array{name:string,pickup:bool}>
 */
function dox_pos_default_channels() {
	$in_person = array( 'name' => __( 'In person', 'dox-pos' ), 'pickup' => true );
	if ( dox_pos_whatsapp_country() ) {
		return array(
			array( 'name' => 'WhatsApp', 'pickup' => false ),
			array( 'name' => 'Instagram', 'pickup' => false ),
			$in_person,
		);
	}
	return array(
		array( 'name' => 'Instagram', 'pickup' => false ),
		array( 'name' => 'TikTok', 'pickup' => false ),
		array( 'name' => 'Facebook', 'pickup' => false ),
		$in_person,
	);
}

/**
 * Las formas de pago que la caja sabe manejar. "paid" = queda pagado al registrar;
 * contraentrega no, y por eso el pedido se queda en "procesando" hasta que llega.
 * Las cuatro de siempre en todas partes, y las del país de la tienda (Ajustes de WooCommerce):
 * Nequi en Colombia, Zelle y Venmo en Estados Unidos. Cualquier otra se añade por su nombre en
 * Ajustes > Ventas. El orden es el de la caja: primero la más usada en ese país.
 *
 * @return array<string,array{id:string,title:string,paid:bool}>
 */
function dox_pos_builtin_payments() {
	$all = array(
		'nequi'         => array( 'id' => 'dox_pos_nequi', 'title' => 'Nequi', 'paid' => true ),
		'zelle'         => array( 'id' => 'dox_pos_zelle', 'title' => 'Zelle', 'paid' => true ),
		'venmo'         => array( 'id' => 'dox_pos_venmo', 'title' => 'Venmo', 'paid' => true ),
		'transferencia' => array( 'id' => 'dox_pos_transfer', 'title' => __( 'Bank transfer', 'dox-pos' ), 'paid' => true ),
		'contraentrega' => array( 'id' => 'cod', 'title' => __( 'Cash on delivery', 'dox-pos' ), 'paid' => false ),
		'efectivo'      => array( 'id' => 'dox_pos_cash', 'title' => __( 'Cash payment', 'dox-pos' ), 'paid' => true ),
		'tarjeta'       => array( 'id' => 'dox_pos_card', 'title' => __( 'Card', 'dox-pos' ), 'paid' => true ),
	);
	$country = dox_pos_country();
	if ( 'CO' === $country ) {
		$keys = array( 'nequi', 'transferencia', 'contraentrega', 'efectivo', 'tarjeta' );
	} elseif ( 'US' === $country ) {
		$keys = array( 'tarjeta', 'efectivo', 'zelle', 'venmo', 'transferencia', 'contraentrega' );
	} else {
		$keys = array( 'tarjeta', 'efectivo', 'transferencia', 'contraentrega' );
	}
	$out = array();
	foreach ( $keys as $k ) {
		$out[ $k ] = $all[ $k ];
	}
	return $out;
}

function dox_pos_default_hold_message() {
	return __( "Hi {name}, I am holding {items} for you for {total}.\nI will keep it for you until {due}.\nDeposited: {deposit}. Left to pay: {remaining}.\nYou can pay here:\n{link}", 'dox-pos' );
}

/* =====================================================================
 * Lo que el resto del plugin pregunta
 * ===================================================================== */

/**
 * La página del plugin, donde están los planes del Pro. En un solo sitio para no repetirla.
 *
 * @param string $hash Ancla, si se quiere ir a una parte de la página.
 * @return string
 */
function dox_pos_site_url( $hash = '' ) {
	return 'https://doxstudio.com/dox-pos/' . ( $hash ? '#' . $hash : '' );
}

/**
 * ¿Tiene el Pro lo de las tiendas internacionales (idiomas y monedas, desde la 0.42.0)? Con uno más viejo el
 * aviso de la caja sigue saliendo, porque ese Pro no hace nada de eso. Tampoco cuenta uno instalado que no está
 * trabajando: su constante existe, pero no cargó las monedas.
 *
 * @return bool
 */
function dox_pos_pro_has_international() {
	return defined( 'DOX_POS_PRO_VERSION' ) && version_compare( (string) DOX_POS_PRO_VERSION, '0.42.0', '>=' ) && function_exists( 'dox_pos_pro_currency' );
}

/**
 * ¿Está instalado Dox POS Pro? Con él puesto, el plugin no ofrece nada: ya lo tiene.
 *
 * @return bool
 */
function dox_pos_pro_active() {
	return defined( 'DOX_POS_PRO_VERSION' );
}

/**
 * ¿Borrar los ajustes al desinstalar el plugin? De fábrica no: quien borra el plugin para probar
 * otra cosa, o para volver a instalarlo, se encuentra su caja tal como la dejó. WordPress no
 * pregunta nada mientras borra (ejecuta uninstall.php y ya), así que la respuesta se guarda antes,
 * aquí, en Ajustes > Pantalla.
 *
 * @return bool
 */
function dox_pos_delete_data() {
	return (bool) get_option( 'dox_pos_delete_data', 0 );
}

function dox_pos_brand() {
	$b = get_option( 'dox_pos_brand', array() );
	return is_array( $b ) ? $b : array();
}

/**
 * El nombre de la marca: el del ajuste, o el del sitio sin su lema ("Mi Tienda | Ropa para
 * niños" se queda en "Mi Tienda").
 */
function dox_pos_brand_name() {
	$b = dox_pos_brand();
	if ( ! empty( $b['name'] ) ) {
		return (string) $b['name'];
	}
	$site = trim( (string) preg_split( '/\s+[|\x{2013}\x{2014}-]\s+/u', get_bloginfo( 'name' ), 2 )[0] );
	return $site ? $site : get_bloginfo( 'name' );
}

/**
 * Los cinco colores, ya validados; lo que falte lo pone el valor de fábrica.
 *
 * @return array<string,string>
 */
function dox_pos_colors() {
	$b   = dox_pos_brand();
	$set = isset( $b['colors'] ) && is_array( $b['colors'] ) ? $b['colors'] : array();
	$out = array();
	foreach ( dox_pos_default_colors() as $k => $default ) {
		$hex       = isset( $set[ $k ] ) ? dox_pos_hex( $set[ $k ] ) : '';
		$out[ $k ] = $hex ? $hex : $default;
	}
	return $out;
}

/**
 * ¿Se cargan las fuentes desde Google Fonts? De fábrica no: hay que encenderlo en Ajustes > Marca.
 * Apagado, la caja y la página de ajustes usan las fuentes del sistema y el plugin no habla con
 * ningún servidor de fuera. Es lo que pide el directorio de WordPress.org: nada sale del sitio sin
 * que la tienda lo elija.
 */
function dox_pos_fonts_on() {
	$b = dox_pos_brand();
	return ! empty( $b['fonts_google'] );
}

/**
 * Las dos fuentes (de Google Fonts): la de la interfaz y la de los títulos y totales, ya limpias.
 *
 * @return array{ui:string,serif:string}
 */
function dox_pos_fonts() {
	$b   = dox_pos_brand();
	$out = dox_pos_default_fonts();
	foreach ( $out as $k => $default ) {
		$font = isset( $b[ 'font_' . $k ] ) ? dox_pos_font_name( $b[ 'font_' . $k ] ) : '';
		if ( '' !== $font ) {
			$out[ $k ] = $font;
		}
	}
	return $out;
}

/**
 * El nombre de una fuente, limpio para ir dentro del CSS y de la URL de Google Fonts: solo letras,
 * números, espacios y guiones (es lo que llevan los nombres de Google Fonts). Fuera comillas, punto y
 * coma, llaves o etiquetas, que podrían cerrar la declaración o la hoja de estilo.
 *
 * @param string $name Lo que haya en el ajuste.
 * @return string
 */
function dox_pos_font_name( $name ) {
	$name = preg_replace( '/[^A-Za-z0-9 \-]/', '', (string) $name );
	$name = trim( preg_replace( '/\s+/', ' ', $name ) );
	return substr( $name, 0, 60 );
}

function dox_pos_screen() {
	$s = get_option( 'dox_pos_screen', array() );
	return is_array( $s ) ? $s : array();
}

/**
 * Cómo se llama la pantalla en la barra y en el título ("Caja"; "POS" en inglés, porque "Register"
 * suelto en una web se lee como "crear cuenta").
 */
function dox_pos_screen_name() {
	$s = dox_pos_screen();
	return ! empty( $s['name'] ) ? (string) $s['name'] : __( 'POS', 'dox-pos' );
}

/**
 * La ruta: dominio.com/<esto>/.
 */
function dox_pos_slug() {
	$s    = dox_pos_screen();
	$slug = ! empty( $s['slug'] ) ? sanitize_title( $s['slug'] ) : '';
	return $slug ? $slug : dox_pos_default_slug();
}

/**
 * La ruta de fábrica según el idioma del sitio: /caja/ en cualquier español (es_ES, es_CO, es_MX...) y
 * /pos/ en los demás. Sale del locale, no de un archivo de traducción, así que vale igual en el zip de
 * WordPress.org, que no lleva traducciones. Se escribe en el ajuste al instalar (dox_pos_freeze_slug)
 * para que no se mueva después.
 */
function dox_pos_default_slug() {
	return preg_match( '/^es(_|$)/', get_locale() ) ? 'caja' : DOX_POS_SLUG;
}

/**
 * La guía de Dox POS en el centro de ayuda, en el idioma de quien mira los ajustes: la española en
 * cualquier es_* (es_ES, es_CO, es_MX...) y la inglesa en los demás. get_user_locale() cae en el idioma
 * del sitio cuando el usuario no eligió otro. Es un enlace normal: el plugin no llama a ningún servidor.
 */
function dox_pos_help_url() {
	return preg_match( '/^es(_|$)/', get_user_locale() )
		? 'https://help.doxstudio.com/es/caja-dox-pos/'
		: 'https://help.doxstudio.com/dox-pos/';
}

function dox_pos_sales() {
	$s = get_option( 'dox_pos_sales', array() );
	return is_array( $s ) ? $s : array();
}

/**
 * Si la pestaña Pedidos enseña también los de la página web (y los hechos a mano en
 * WooCommerce). De fábrica sí; se apaga en Ajustes > Ventas.
 */
function dox_pos_discount_max( $user = null ) {
	if ( $user instanceof WP_User ) {
		if ( user_can( $user, 'manage_woocommerce' ) ) {
			return null;
		}
	} elseif ( function_exists( 'dox_pos_counter_actor_can' ) && apply_filters( 'dox_pos_counter_pin_active', false ) ) {
		if ( dox_pos_counter_actor_can( 'manage_woocommerce' ) ) {
			return null;
		}
	} elseif ( current_user_can( 'manage_woocommerce' ) ) {
		return null; // Quien administra la tienda no tiene tope.
	}
	$s = dox_pos_sales();
	return isset( $s['discount_max'] ) ? max( 0, min( 100, (int) $s['discount_max'] ) ) : 100;
}

/**
 * Si la pestaña Pedidos enseña también los de la página web (y los hechos a mano en
 * WooCommerce). De fábrica sí; se apaga en Ajustes > Ventas.
 */
function dox_pos_show_web_orders() {
	$s = dox_pos_sales();
	return ! isset( $s['web_orders'] ) || ! empty( $s['web_orders'] );
}

/**
 * Si la caja abre en el Panel a quien administra la tienda (los demás siempre entran por Vender).
 */
function dox_pos_open_panel() {
	$s = dox_pos_sales();
	return ! isset( $s['open_panel'] ) || ! empty( $s['open_panel'] );
}

/**
 * Los canales por los que entra una venta. "pickup" = se entrega en mano, sin envío.
 *
 * @return array<int,array{name:string,pickup:bool}>
 */
function dox_pos_channels() {
	$s   = dox_pos_sales();
	$out = array();
	foreach ( (array) ( $s['channels'] ?? array() ) as $ch ) {
		$name = sanitize_text_field( $ch['name'] ?? '' );
		if ( $name ) {
			$out[] = array( 'name' => $name, 'pickup' => ! empty( $ch['pickup'] ) );
		}
	}
	return $out ? $out : dox_pos_default_channels();
}

/**
 * Las formas de pago activas, con el título que se les puso.
 *
 * @return array<string,array{id:string,title:string,paid:bool}>
 */
function dox_pos_payment_methods() {
	$s   = dox_pos_sales();
	$set = isset( $s['payments'] ) && is_array( $s['payments'] ) ? $s['payments'] : null;
	$out = array();
	foreach ( dox_pos_builtin_payments() as $key => $m ) {
		if ( null === $set ) { // Sin ajuste guardado: todas.
			$out[ $key ] = $m;
			continue;
		}
		if ( empty( $set[ $key ]['on'] ) ) {
			continue;
		}
		if ( ! empty( $set[ $key ]['title'] ) ) {
			$m['title'] = sanitize_text_field( $set[ $key ]['title'] );
		}
		$out[ $key ] = $m;
	}
	// Las que la tienda añadió en Ajustes > Ventas (otra cuenta de Nequi, Daviplata, Addi...): quedan
	// pagadas al registrar la venta.
	foreach ( dox_pos_custom_payments() as $m ) {
		if ( $m['on'] ) {
			$out[ $m['key'] ] = array( 'id' => 'dox_pos_' . $m['key'], 'title' => $m['title'], 'paid' => true );
		}
	}
	return $out ? $out : dox_pos_builtin_payments();
}

/**
 * Las formas de pago propias, tal como se guardaron (encendidas o no). La clave ("p_" y seis
 * letras o cifras) se asigna al crearla y no cambia aunque se renombre: los pedidos la llevan.
 *
 * @return array<int,array{key:string,title:string,on:bool}>
 */
function dox_pos_custom_payments() {
	$s   = dox_pos_sales();
	$out = array();
	foreach ( (array) ( $s['custom_payments'] ?? array() ) as $m ) {
		$key   = sanitize_key( is_array( $m ) ? ( $m['key'] ?? '' ) : '' );
		$title = sanitize_text_field( is_array( $m ) ? ( $m['title'] ?? '' ) : '' );
		if ( '' !== $key && '' !== $title ) {
			$out[] = array( 'key' => $key, 'title' => $title, 'on' => ! empty( $m['on'] ), 'gateway' => sanitize_key( $m['gateway'] ?? '' ) );
		}
	}
	return $out;
}

/**
 * Las pasarelas encendidas en WooCommerce (Ajustes > Pagos) que la caja todavía no tiene, para
 * proponerlas en Ajustes > Ventas. No se añaden solas: muchas solo tienen sentido en la web
 * (PSE, Wompi), y la tienda elige. Contra reembolso y transferencia ya vienen de fábrica.
 * Al añadirla, la caja la apunta como una forma de pago propia, con su propia clave: el pedido no
 * lleva el código de la pasarela para que WooCommerce no ofrezca reembolsarlo por ella ni la
 * pasarela lo trate como un cobro suyo.
 *
 * @return array<string,string> id de la pasarela => nombre.
 */
function dox_pos_store_gateways() {
	if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
		return array();
	}
	$out = array();
	foreach ( (array) WC()->payment_gateways()->payment_gateways() as $id => $g ) {
		if ( ! is_object( $g ) || 'yes' !== ( $g->enabled ?? '' ) || in_array( $id, array( 'cod', 'bacs' ), true ) ) {
			continue;
		}
		// El nombre de la pasarela (Wompi, Addi), no el título que ve el cliente en el pago, que suele
		// ser una frase ("Paga con tarjeta, PSE o Nequi"). Si es largo, el corto de los dos.
		$name  = trim( wp_strip_all_tags( (string) $g->get_method_title() ) );
		$shown = trim( wp_strip_all_tags( (string) $g->get_title() ) );
		$title = ( '' === $name || ( '' !== $shown && mb_strlen( $shown ) < mb_strlen( $name ) ) ) ? $shown : $name;
		if ( '' !== $title ) {
			$out[ sanitize_key( $id ) ] = $title;
		}
	}
	return $out;
}

/**
 * Una clave nueva para una forma de pago propia, distinta de las que ya hay.
 *
 * @param string[] $used Las claves ocupadas.
 * @return string
 */
function dox_pos_new_payment_key( $used ) {
	do {
		$key = 'p_' . substr( md5( wp_generate_uuid4() ), 0, 6 );
	} while ( in_array( $key, $used, true ) );
	return $key;
}

/**
 * Una fila de forma de pago propia en Ajustes > Ventas. También pinta la plantilla de las nuevas,
 * con el índice __i__ que el JS sustituye al añadirla.
 *
 * @param int|string $i       Índice en el formulario.
 * @param array      $m       key, title, on y, si vino de la tienda, gateway.
 * @param string     $chosen  La forma de pago por defecto.
 */
function dox_pos_custom_payment_row( $i, $m, $chosen ) {
	$name = 'dox_pos_sales[custom_payments][' . $i . ']';
	?>
	<div class="dp-pay dp-pay-own<?php echo ! empty( $m['on'] ) ? '' : ' off'; ?>" data-key="<?php echo esc_attr( $m['key'] ); ?>">
		<input type="hidden" name="<?php echo esc_attr( $name ); ?>[key]" value="<?php echo esc_attr( $m['key'] ); ?>" class="dp-pay-key">
		<input type="hidden" name="<?php echo esc_attr( $name ); ?>[gateway]" value="<?php echo esc_attr( $m['gateway'] ?? '' ); ?>" class="dp-pay-gateway">
		<label class="dp-switch"><input type="checkbox" role="switch" name="<?php echo esc_attr( $name ); ?>[on]" value="1" <?php checked( ! empty( $m['on'] ) ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $m['title'] ); ?></span></label>
		<div class="dp-pay-main">
			<input type="text" name="<?php echo esc_attr( $name ); ?>[title]" value="<?php echo esc_attr( $m['title'] ); ?>" class="dp-input" placeholder="<?php esc_attr_e( 'Name of the payment method', 'dox-pos' ); ?>" aria-label="<?php esc_attr_e( 'Name of the payment method', 'dox-pos' ); ?>">
			<span class="dp-hint"><?php esc_html_e( 'It is marked as paid when recorded.', 'dox-pos' ); ?></span>
		</div>
		<label class="dp-def"><input type="radio" name="dox_pos_sales[default_payment]" value="<?php echo esc_attr( $m['key'] ); ?>" <?php checked( $chosen, $m['key'] ); ?> <?php disabled( empty( $m['on'] ) ); ?>><span class="dp-def-on"><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Default', 'dox-pos' ); ?></span><span class="dp-def-off"><?php esc_html_e( 'Make default', 'dox-pos' ); ?></span></label>
		<button type="button" class="dp-iconbtn dp-quitar" aria-label="<?php esc_attr_e( 'Remove', 'dox-pos' ); ?>"><?php echo wp_kses( dox_pos_icon( 'trash' ), dox_pos_svg_tags() ); ?></button>
	</div>
	<?php
}

/**
 * La forma de pago que sale marcada al abrir la caja.
 */
function dox_pos_default_payment() {
	$s       = dox_pos_sales();
	$methods = dox_pos_payment_methods();
	$key     = sanitize_key( $s['default_payment'] ?? '' );
	if ( $key && isset( $methods[ $key ] ) ) {
		return $key;
	}
	// En Colombia casi todo llega por transferencia; en los demás países, la primera de la lista (tarjeta).
	if ( 'CO' === dox_pos_country() && isset( $methods['transferencia'] ) ) {
		return 'transferencia';
	}
	return (string) array_key_first( $methods );
}

/**
 * Las transportadoras que se sugieren al marcar un pedido como enviado.
 *
 * @return string[]
 */
function dox_pos_carriers() {
	$s = dox_pos_sales();
	if ( ! isset( $s['carriers'] ) ) { // Ventas nunca guardadas: las conocidas del país.
		return array_values( dox_pos_carrier_presets() );
	}
	$out = array();
	foreach ( (array) $s['carriers'] as $c ) {
		$row  = is_array( $c ) ? $c : array( 'name' => $c ); // Los ajustes viejos guardaban solo el nombre.
		$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
		if ( '' === $name ) {
			continue;
		}
		$url = trim( (string) ( $row['url'] ?? '' ) );
		if ( '' === $url ) {
			$url = dox_pos_carrier_presets()[ dox_pos_carrier_key( $name ) ]['url'] ?? '';
		}
		$out[] = array( 'name' => $name, 'url' => $url );
	}
	return $out;
}

/**
 * "Inter Rapidísimo", "interrapidisimo" e "Interrapidísimo" son la misma transportadora.
 */
function dox_pos_carrier_key( $name ) {
	return strtolower( preg_replace( '/[^a-z0-9]+/i', '', remove_accents( (string) $name ) ) );
}

/**
 * Las transportadoras conocidas del país de la tienda, con el enlace de rastreo que se sabe. Con
 * {tracking} en el enlace, el rastreo abre con la guía puesta; sin {tracking}, el enlace lleva a la
 * página de rastreo y la guía va aparte; sin enlace, solo el nombre. Las de Colombia se comprobaron
 * el 5/09/2026. Las claves son dox_pos_carrier_key() del nombre. En un país sin lista, las tres
 * internacionales.
 *
 * @return array<string,array{name:string,url:string}>
 */
function dox_pos_carrier_presets() {
	$dhl   = array( 'name' => 'DHL', 'url' => 'https://www.dhl.com/global-en/home/tracking.html?tracking-id={tracking}' );
	$ups   = array( 'name' => 'UPS', 'url' => 'https://www.ups.com/track?tracknum={tracking}' );
	$fedex = array( 'name' => 'FedEx', 'url' => 'https://www.fedex.com/fedextrack/?trknbr={tracking}' );
	$sets  = array(
		'CO' => array(
			'coordinadora'    => array( 'name' => 'Coordinadora', 'url' => 'https://rastreo.coordinadora.com/?guia={tracking}' ),
			'servientrega'    => array( 'name' => 'Servientrega', 'url' => 'https://www.servientrega.com/wps/portal/rastreo-envio' ),
			'interrapidisimo' => array( 'name' => 'Interrapidísimo', 'url' => 'https://interrapidisimo.com/' ),
			'tcc'             => array( 'name' => 'TCC', 'url' => 'https://www.tcc.com.co/rastrear-envio/' ),
			'envia'           => array( 'name' => 'Envía', 'url' => '' ),
			'deprisa'         => array( 'name' => 'Deprisa', 'url' => '' ),
			'472'             => array( 'name' => '4-72', 'url' => '' ),
		),
		'US' => array(
			'usps'  => array( 'name' => 'USPS', 'url' => 'https://tools.usps.com/go/TrackConfirmAction?tLabels={tracking}' ),
			'ups'   => $ups,
			'fedex' => $fedex,
			'dhl'   => $dhl,
		),
		'MX' => array(
			'estafeta'      => array( 'name' => 'Estafeta', 'url' => 'https://www.estafeta.com/Herramientas/Rastreo' ),
			'dhl'           => $dhl,
			'fedex'         => $fedex,
			'redpack'       => array( 'name' => 'Redpack', 'url' => 'https://www.redpack.com.mx/es/rastreo/' ),
			'paquetexpress' => array( 'name' => 'Paquetexpress', 'url' => '' ),
			'99minutos'     => array( 'name' => '99minutos', 'url' => '' ),
		),
		'ES' => array(
			'correos' => array( 'name' => 'Correos', 'url' => 'https://www.correos.es/es/es/herramientas/localizador/envios/detalle?tracking-number={tracking}' ),
			'seur'    => array( 'name' => 'SEUR', 'url' => 'https://www.seur.com/livetracking/?segOnlineIdentificador={tracking}' ),
			'mrw'     => array( 'name' => 'MRW', 'url' => 'https://www.mrw.es/seguimiento_envios/MRW_resultados_consultas.asp?modo=nacional&envio={tracking}' ),
			'gls'     => array( 'name' => 'GLS', 'url' => '' ),
			'nacex'   => array( 'name' => 'Nacex', 'url' => '' ),
		),
		'AR' => array(
			'correoargentino' => array( 'name' => 'Correo Argentino', 'url' => 'https://www.correoargentino.com.ar/formularios/ondnc' ),
			'andreani'        => array( 'name' => 'Andreani', 'url' => '' ),
			'oca'             => array( 'name' => 'OCA', 'url' => '' ),
		),
		'CL' => array(
			'chilexpress'    => array( 'name' => 'Chilexpress', 'url' => '' ),
			'starken'        => array( 'name' => 'Starken', 'url' => '' ),
			'correosdechile' => array( 'name' => 'Correos de Chile', 'url' => '' ),
			'blueexpress'    => array( 'name' => 'Blue Express', 'url' => '' ),
		),
		'PE' => array(
			'olvacourier' => array( 'name' => 'Olva Courier', 'url' => '' ),
			'serpost'     => array( 'name' => 'Serpost', 'url' => '' ),
			'shalom'      => array( 'name' => 'Shalom', 'url' => '' ),
		),
		'EC' => array(
			'servientrega' => array( 'name' => 'Servientrega', 'url' => '' ),
			'urbano'       => array( 'name' => 'Urbano', 'url' => '' ),
			'laarcourier'  => array( 'name' => 'Laar Courier', 'url' => '' ),
		),
	);
	$country = dox_pos_country();
	$out     = $sets[ $country ] ?? array( 'dhl' => $dhl, 'ups' => $ups, 'fedex' => $fedex );
	return apply_filters( 'dox_pos_carrier_presets', $out, $country );
}

/**
 * El enlace de rastreo de un envío: la plantilla de la transportadora (la de la tienda, o la
 * conocida) con la guía puesta donde va {tracking}. Una plantilla sin {tracking} es la página de
 * rastreo tal cual. Vacío si no hay transportadora con enlace.
 */
function dox_pos_tracking_url( $carrier, $guide ) {
	$key = dox_pos_carrier_key( $carrier );
	if ( '' === $key ) {
		return '';
	}
	$url = '';
	foreach ( dox_pos_carriers() as $c ) {
		if ( dox_pos_carrier_key( $c['name'] ) === $key ) {
			$url = $c['url'];
			break;
		}
	}
	if ( '' === $url ) {
		$url = dox_pos_carrier_presets()[ $key ]['url'] ?? '';
	}
	if ( '' === $url ) {
		return '';
	}
	$guide = trim( (string) $guide );
	if ( false !== strpos( $url, '{tracking}' ) ) {
		return '' === $guide ? '' : str_replace( '{tracking}', rawurlencode( $guide ), $url );
	}
	return $url;
}

/**
 * Si al marcar enviado se le manda un correo a la clienta (cuando el pedido tiene correo). De fábrica sí.
 */
function dox_pos_ship_email_on() {
	$s = dox_pos_sales();
	return ! isset( $s['ship_email'] ) || ! empty( $s['ship_email'] );
}

function dox_pos_default_ship_message() {
	return __( "Hi {name}, your order #{order} from {store} is on its way with {carrier}.\nTracking number: {tracking}\nYou can follow it here: {link}", 'dox-pos' );
}

/**
 * La plantilla del mensaje de WhatsApp del envío, con sus {comodines}.
 */
function dox_pos_ship_message_template() {
	$t = trim( (string) get_option( 'dox_pos_ship_message', '' ) );
	return $t ? $t : dox_pos_default_ship_message();
}

/**
 * Horas que se guarda un apartado antes de liberarse solo (el plazo de fábrica de Ajustes > Apartados;
 * cada apartado puede llevar el suyo). Si la tienda eligió "Sin vencer", ver dox_pos_hold_default_hours().
 */
function dox_pos_hold_hours() {
	$h = (int) get_option( 'dox_pos_hold_hours', 48 );
	return $h > 0 ? $h : 48;
}

/**
 * En qué se escribe el plazo en Ajustes: horas o días (se guarda siempre en horas).
 */
function dox_pos_hold_unit() {
	return 'days' === get_option( 'dox_pos_hold_unit', 'hours' ) ? 'days' : 'hours';
}

/**
 * Cómo pagar por fuera del link (número de cuenta, Nequi...). Va al final del mensaje.
 */
function dox_pos_payment_note() {
	return trim( (string) get_option( 'dox_pos_payment_note', '' ) );
}

/**
 * La plantilla del mensaje de WhatsApp del apartado, con sus {comodines}.
 */
function dox_pos_hold_message_template() {
	$t = trim( (string) get_option( 'dox_pos_hold_message', '' ) );
	return $t ? $t : dox_pos_default_hold_message();
}

/**
 * El país de la tienda (Ajustes de WooCommerce). Los departamentos y las ciudades salen de ahí.
 */
function dox_pos_country() {
	return function_exists( 'WC' ) ? (string) WC()->countries->get_base_country() : 'CO';
}

/**
 * Las ciudades de cada departamento, si la tienda está en Colombia y el sitio tiene Colciudades.
 *
 * @return array<string,string[]> Código del departamento (CO-ANT) => nombres de sus ciudades.
 */
function dox_pos_cities() {
	return 'CO' === dox_pos_country() && function_exists( 'colciu_get_ciudades' ) ? (array) colciu_get_ciudades() : array();
}

/**
 * La ciudad escrita a mano, con el nombre de la lista si es la misma sin contar tildes, mayúsculas ni
 * espacios de más ("medellin" -> "Medellín"). Si no está en la lista (veredas, corregimientos), se
 * deja como se escribió. Colciudades compara igual (normalize_city).
 *
 * @param string $city  Ciudad, tal como llegó.
 * @param string $state Código del departamento.
 * @return string
 */
function dox_pos_city_from_list( $city, $state ) {
	$list = dox_pos_cities()[ $state ] ?? array();
	if ( '' === trim( $city ) || ! is_array( $list ) || ! $list ) {
		return $city;
	}
	$key = dox_pos_fold( $city );
	foreach ( $list as $name ) {
		if ( dox_pos_fold( $name ) === $key ) {
			return (string) $name;
		}
	}
	return $city;
}

/**
 * ¿En este país se le escribe a la clienta por WhatsApp? En Estados Unidos, Canadá, Australia, Nueva
 * Zelanda, Japón, Corea y China casi nadie lo usa: ahí la caja manda mensajes de texto.
 *
 * @return bool
 */
function dox_pos_whatsapp_country() {
	return ! in_array( dox_pos_country(), array( 'US', 'CA', 'AU', 'NZ', 'JP', 'KR', 'CN' ), true );
}

/**
 * Por dónde se le escribe a la clienta: "whatsapp" (enlace wa.me) o "sms" (la app de Mensajes del
 * teléfono, con el texto ya escrito). Lo que diga Ajustes > Ventas; sin ajuste, según el país.
 *
 * @return string
 */
function dox_pos_messaging() {
	$s = dox_pos_sales();
	if ( isset( $s['messaging'] ) && in_array( $s['messaging'], array( 'whatsapp', 'sms' ), true ) ) {
		return $s['messaging'];
	}
	return dox_pos_whatsapp_country() ? 'whatsapp' : 'sms';
}

/**
 * Cómo se llama en pantalla lo que se le manda a la clienta: "WhatsApp" o "Text message".
 *
 * @return string
 */
function dox_pos_messaging_name() {
	return 'sms' === dox_pos_messaging() ? __( 'Text message', 'dox-pos' ) : 'WhatsApp';
}

/**
 * El rótulo del teléfono en la venta: "WhatsApp" donde se usa, "Phone" donde se manda un SMS.
 *
 * @return string
 */
function dox_pos_phone_label() {
	return 'sms' === dox_pos_messaging() ? __( 'Phone', 'dox-pos' ) : 'WhatsApp';
}

/**
 * El indicativo del país, sin el "+", para armar el enlace de WhatsApp.
 */
function dox_pos_calling_code() {
	if ( ! function_exists( 'WC' ) ) {
		return '57';
	}
	$code = WC()->countries->get_country_calling_code( dox_pos_country() );
	$code = is_array( $code ) ? reset( $code ) : $code;
	return preg_replace( '/\D/', '', (string) $code );
}

/**
 * Los campos de dirección de WooCommerce para el país de la tienda, en el idioma de esta petición. WooCommerce los
 * guarda en memoria la primera vez que alguien los pide, a veces antes de que la caja cambie de idioma: por eso se
 * arman de nuevo.
 *
 * @return array
 */
function dox_pos_address_fields() {
	$locale = ( new WC_Countries() )->get_country_locale();
	return (array) ( $locale[ dox_pos_country() ] ?? array() );
}

/**
 * Un rótulo de WooCommerce que llega en inglés porque la tienda no tiene su traducción instalada, con la nuestra.
 * Uno ya traducido, o puesto por otro plugin, queda como está.
 *
 * @param string $label El rótulo de WooCommerce.
 * @return string
 */
function dox_pos_address_label( $label ) {
	$own = array(
		'State'                   => _x( 'State', 'address field', 'dox-pos' ),
		'Department'              => __( 'Department', 'dox-pos' ),
		'Province'                => __( 'Province', 'dox-pos' ),
		'County'                  => __( 'County', 'dox-pos' ),
		'Canton'                  => __( 'Canton', 'dox-pos' ),
		'District'                => __( 'District', 'dox-pos' ),
		'Region'                  => __( 'Region', 'dox-pos' ),
		'Parish'                  => __( 'Parish', 'dox-pos' ),
		'Prefecture'              => __( 'Prefecture', 'dox-pos' ),
		'Municipality'            => __( 'Municipality', 'dox-pos' ),
		'State / Zone'            => __( 'State / Zone', 'dox-pos' ),
		'Municipality / District' => __( 'Municipality / District', 'dox-pos' ),
		'Postcode'                => __( 'Postcode', 'dox-pos' ),
		'Postal code'             => __( 'Postal code', 'dox-pos' ),
		'ZIP Code'                => __( 'ZIP Code', 'dox-pos' ),
	);
	return $own[ $label ] ?? $label;
}

/**
 * Cómo llama WooCommerce al campo de departamento en este país ("Departamento", "Provincia"...).
 */
function dox_pos_state_label() {
	if ( function_exists( 'WC' ) ) {
		$fields = dox_pos_address_fields();
		if ( ! empty( $fields['state']['label'] ) ) {
			return dox_pos_address_label( (string) $fields['state']['label'] );
		}
	}
	return __( 'State', 'dox-pos' );
}

/**
 * El rótulo del código postal en el país de la tienda ("ZIP Code", "Postcode"), o vacío donde no se
 * usa o no se exige (Colombia, por ejemplo): la venta solo lo pregunta si lo hay. Sin él, las zonas
 * de envío por código postal no encajan y a la transportadora le falta un dato.
 *
 * @return string
 */
function dox_pos_postcode_label() {
	if ( ! function_exists( 'WC' ) ) {
		return '';
	}
	$pc = (array) ( dox_pos_address_fields()['postcode'] ?? array() );
	if ( ! empty( $pc['hidden'] ) || ( isset( $pc['required'] ) && ! $pc['required'] ) ) {
		return '';
	}
	return ! empty( $pc['label'] ) ? dox_pos_address_label( (string) $pc['label'] ) : __( 'Postcode', 'dox-pos' );
}

/**
 * El rótulo por defecto del documento de identidad o ID fiscal según el país de la tienda.
 *
 * @param string $country Código ISO-2 (vacío: el país de la tienda).
 * @return string
 */
function dox_pos_default_tax_id_label( $country = '' ) {
	$c   = '' !== $country ? strtoupper( (string) $country ) : dox_pos_country();
	$map = array(
		'CO' => __( 'Cédula / NIT', 'dox-pos' ),
		'MX' => __( 'RFC', 'dox-pos' ),
		'CL' => __( 'RUT', 'dox-pos' ),
		'PE' => __( 'DNI / RUC', 'dox-pos' ),
		'AR' => __( 'DNI / CUIT', 'dox-pos' ),
		'BR' => __( 'CPF / CNPJ', 'dox-pos' ),
		'EC' => __( 'Cédula / RUC', 'dox-pos' ),
		'ES' => __( 'DNI / NIF', 'dox-pos' ),
		'UY' => __( 'CI / RUT', 'dox-pos' ),
		'PY' => __( 'CI / RUC', 'dox-pos' ),
		'DO' => __( 'Cédula / RNC', 'dox-pos' ),
		'PA' => __( 'Cédula / RUC', 'dox-pos' ),
		'CR' => __( 'Cédula', 'dox-pos' ),
		'GT' => __( 'NIT / DPI', 'dox-pos' ),
		'VE' => __( 'Cédula / RIF', 'dox-pos' ),
		'BO' => __( 'CI / NIT', 'dox-pos' ),
	);
	return $map[ $c ] ?? __( 'Tax ID', 'dox-pos' );
}

/**
 * Claves meta internas de WooCommerce que nunca pueden elegirse ni detectarse como documento de identidad.
 *
 * @return string[]
 */
function dox_pos_tax_id_blocked_keys() {
	return array(
		'is_vat_exempt', '_is_vat_exempt', '_order_total', '_order_tax', '_order_shipping',
		'_order_shipping_tax', '_order_currency', '_order_key', '_cart_hash', '_prices_include_tax',
		'_billing_first_name', '_billing_last_name', '_billing_company', '_billing_address_1',
		'_billing_address_2', '_billing_city', '_billing_state', '_billing_postcode', '_billing_country',
		'_billing_email', '_billing_phone', '_shipping_first_name', '_shipping_last_name',
		'_shipping_company', '_shipping_address_1', '_shipping_address_2', '_shipping_city',
		'_shipping_state', '_shipping_postcode', '_shipping_country', '_shipping_phone',
		'_payment_method', '_payment_method_title', '_transaction_id', '_customer_user',
		'_customer_ip_address', '_customer_user_agent', '_created_via', '_recorded_sales',
		'_recorded_coupon_usage_counts', '_download_permissions_granted', '_order_stock_reduced',
		'_date_paid', '_date_completed',
	);
}

/**
 * Comprueba si un valor de meta parece realmente un documento de identidad / ID fiscal (y no "yes"/"no", un correo o una URL).
 *
 * @param mixed $val Valor guardado en el pedido.
 * @return bool
 */
function dox_pos_tax_id_value_looks_valid( $val ) {
	if ( ! is_scalar( $val ) ) {
		return false;
	}
	$s = trim( (string) $val );
	if ( strlen( $s ) < 4 || strlen( $s ) > 64 ) {
		return false;
	}
	if ( in_array( strtolower( $s ), array( 'yes', 'no', 'true', 'false', 'on', 'off', 'none', 'null', 'n/a' ), true ) ) {
		return false;
	}
	if ( is_email( $s ) || preg_match( '#^https?://#i', $s ) ) {
		return false;
	}
	return preg_match_all( '/\d/', $s ) >= 3;
}

/**
 * Detecta en qué meta_key guarda esta tienda el documento de identidad o ID fiscal en los pedidos.
 * Primero mira los últimos pedidos de la web (lo que realmente se guarda hoy, por ejemplo _billing_cdulanit);
 * luego revisa opciones guardadas de plugins de checkout (ThemeHigh Checkout Field Editor, WooCCM) sin disparar
 * filtros de frontend fuera del checkout. Si no encuentra ninguno, propone _billing_tax_id.
 *
 * @return array{detected:string,candidates:array<string,string>}
 */
function dox_pos_detect_tax_id_fields() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	$blocked    = array_flip( dox_pos_tax_id_blocked_keys() );
	$rx         = '/(^|_)(billing_)?(cedul[a-z0-9]*|cdula[a-z0-9]*|nit|dni|rut|rfc|ruc|cpf|cnpj|cuit|cuil|tax_?id|eu_?vat|vat(_?id|_?number)?|doc_?num[a-z0-9]*|documento[a-z0-9]*|document_?id|id_?number|identificaci[a-z0-9]*)($|_)/i';
	$skip       = '/^(_wc_|_stripe|_wompi|_addi|_dox_pos|_edit_|_wp_|_alg_|_wcpdf_|_order_|_payment|_transaction|_customer_|_shipping_|is_)|(_type|_tipo|_label|_verified|_exempt)$/i';
	$counts     = array();
	$candidates = array();

	// 1) Últimos pedidos hechos por la web: es la fuente más fiel porque refleja lo que el checkout guarda de verdad.
	if ( function_exists( 'wc_get_orders' ) ) {
		$orders = wc_get_orders(
			array(
				'limit'       => 25,
				'orderby'     => 'date',
				'order'       => 'DESC',
				'created_via' => 'checkout',
				'status'      => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-pending' ),
			)
		);
		foreach ( $orders as $o ) {
			if ( ! $o instanceof WC_Order ) {
				continue;
			}
			foreach ( $o->get_meta_data() as $m ) {
				$k = (string) $m->key;
				if ( '' === $k || isset( $blocked[ $k ] ) || ! dox_pos_tax_id_value_looks_valid( $m->value ) ) {
					continue;
				}
				if ( preg_match( $skip, $k ) || ! preg_match( $rx, $k ) ) {
					continue;
				}
				$counts[ $k ] = ( $counts[ $k ] ?? 0 ) + 1;
			}
		}
		if ( $counts ) {
			arsort( $counts );
			foreach ( $counts as $k => $n ) {
				/* translators: %d: number of recent web orders */
				$candidates[ $k ] = sprintf( __( '%1$s (found in %2$d recent web orders)', 'dox-pos' ), $k, $n );
			}
		}
	}

	// 2) Opciones guardadas de plugins habituales de checkout (ThemeHigh Checkout Field Editor, WooCCM).
	// No se dispara woocommerce_billing_fields fuera del checkout para evitar errores en plugins que esperan el carrito.
	$field_sources = array();
	$thw           = get_option( 'wc_fields_billing' );
	if ( is_array( $thw ) ) {
		$field_sources[] = $thw;
	}
	$ccm = get_option( 'wooccm_billing' );
	if ( is_array( $ccm ) ) {
		$field_sources[] = $ccm;
	}
	$std = array( 'billing_first_name', 'billing_last_name', 'billing_company', 'billing_country', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_phone', 'billing_email' );
	foreach ( $field_sources as $src ) {
		foreach ( $src as $k => $f ) {
			if ( ! is_array( $f ) ) {
				continue;
			}
			$fk = trim( (string) ( $f['key'] ?? $k ) );
			if ( '' === $fk || in_array( $fk, $std, true ) || isset( $blocked[ $fk ] ) || isset( $blocked[ '_' . ltrim( $fk, '_' ) ] ) ) {
				continue;
			}
			if ( isset( $f['enabled'] ) && ! $f['enabled'] ) {
				continue;
			}
			$lbl = (string) ( $f['label'] ?? '' );
			if ( preg_match( $skip, $fk ) ) {
				continue;
			}
			if ( ! preg_match( $rx, $fk ) && ! preg_match( $rx, $lbl ) ) {
				continue;
			}
			// ThemeHigh y WooCCM guardan el meta tal cual su clave (sin guion bajo delante); se respeta como está.
			if ( ! isset( $candidates[ $fk ] ) && ! isset( $candidates[ '_' . ltrim( $fk, '_' ) ] ) ) {
				$candidates[ $fk ] = '' !== $lbl ? $fk . ' (' . wp_strip_all_tags( $lbl ) . ')' : $fk;
			}
		}
	}

	$detected = $counts ? (string) array_key_first( $counts ) : ( $candidates ? (string) array_key_first( $candidates ) : '_billing_tax_id' );
	if ( ! isset( $candidates['_billing_tax_id'] ) ) {
		$candidates['_billing_tax_id'] = '_billing_tax_id (' . __( 'Dox POS default', 'dox-pos' ) . ')';
	}
	$cache = array( 'detected' => $detected, 'candidates' => $candidates );
	return $cache;
}

/**
 * Ajustes del documento de identidad / ID fiscal en pedidos de la caja.
 * Apagado por defecto para no estorbar en tiendas que no lo piden (EE. UU., Europa, etc.).
 *
 * @return array{enabled:bool,required:bool,label:string,meta_key:string,auto_key:string}
 */
function dox_pos_tax_id_settings() {
	$s     = dox_pos_sales();
	$label = trim( (string) ( $s['tax_id_label'] ?? '' ) );
	return array(
		'enabled'  => ! empty( $s['tax_id_on'] ),
		'required' => ! empty( $s['tax_id_on'] ) && ! empty( $s['tax_id_required'] ),
		'label'    => '' !== $label ? $label : dox_pos_default_tax_id_label(),
		'meta_key' => (string) ( $s['tax_id_meta_key'] ?? '' ),
		'auto_key' => (string) ( $s['tax_id_auto_key'] ?? '' ),
	);
}

/**
 * La clave meta efectiva donde se guarda el documento en los pedidos de WooCommerce.
 * Si el dueño la dejó en automático, usa la clave fijada al guardar Ajustes (sin reescanear pedidos en cada petición).
 *
 * @return string
 */
function dox_pos_tax_id_meta_key() {
	$cfg     = dox_pos_tax_id_settings();
	$blocked = array_flip( dox_pos_tax_id_blocked_keys() );
	if ( '' !== $cfg['meta_key'] && ! isset( $blocked[ $cfg['meta_key'] ] ) ) {
		return $cfg['meta_key'];
	}
	if ( '' !== $cfg['auto_key'] && ! isset( $blocked[ $cfg['auto_key'] ] ) ) {
		return $cfg['auto_key'];
	}
	if ( ! $cfg['enabled'] ) {
		return '_billing_tax_id';
	}
	$cached = get_transient( 'dox_pos_tax_id_auto_key' );
	if ( is_string( $cached ) && '' !== $cached && ! isset( $blocked[ $cached ] ) ) {
		return $cached;
	}
	$det = dox_pos_detect_tax_id_fields();
	$key = '' !== $det['detected'] && ! isset( $blocked[ $det['detected'] ] ) ? $det['detected'] : '_billing_tax_id';
	set_transient( 'dox_pos_tax_id_auto_key', $key, HOUR_IN_SECONDS );
	return $key;
}

/**
 * Lee el documento de identidad / ID fiscal guardado en un pedido.
 * Si la función está apagada en Ajustes, devuelve vacío al instante sin consultar nada.
 *
 * @param WC_Order $order Pedido.
 * @return string
 */
function dox_pos_order_tax_id( $order ) {
	if ( ! $order instanceof WC_Order || ! dox_pos_tax_id_settings()['enabled'] ) {
		return '';
	}
	$key     = dox_pos_tax_id_meta_key();
	$blocked = array_flip( dox_pos_tax_id_blocked_keys() );
	$keys    = array_values( array_unique( array( $key, '_' . ltrim( $key, '_' ), ltrim( $key, '_' ), '_billing_tax_id' ) ) );
	foreach ( $keys as $k ) {
		if ( '' === $k || isset( $blocked[ $k ] ) ) {
			continue;
		}
		$v = $order->get_meta( $k, true );
		if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
			return trim( (string) $v );
		}
	}
	return '';
}

/**
 * Un importe como texto plano ("$189.000"), con el formato de la tienda.
 */
function dox_pos_money( $amount, $currency = '' ) {
	$cur  = '' !== (string) $currency ? strtoupper( (string) $currency ) : dox_pos_currency();
	$args = array();
	if ( get_woocommerce_currency() !== $cur || has_filter( 'dox_pos_money_format' ) ) {
		// Otra moneda (la de una zona, la de un pedido): su símbolo, separadores y decimales.
		$f    = dox_pos_money_format( $cur );
		$args = array(
			'currency'           => $cur,
			'decimal_separator'  => $f['decimal'],
			'thousand_separator' => $f['thousand'],
			'decimals'           => (int) $f['decimals'],
			'price_format'       => array(
				'left'        => '%1$s%2$s',
				'right'       => '%2$s%1$s',
				'left_space'  => '%1$s&nbsp;%2$s',
				'right_space' => '%2$s&nbsp;%1$s',
			)[ $f['pos'] ] ?? '%1$s%2$s',
		);
	}
	return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, $args ) ), ENT_QUOTES, 'UTF-8' );
}

/**
 * El total de ejemplo de la vista previa y del mensaje del apartado: lo que costaría un vestido en la
 * moneda de la tienda. Un solo número fijo (189.000) quedaba bien en pesos y salía "$189,000.00" en dólares.
 */
function dox_pos_sample_total( $raw = false ) {
	$amounts = array(
		'COP' => 189000,
		'CLP' => 45000,
		'ARS' => 65000,
		'PYG' => 350000,
		'UYU' => 2000,
		'MXN' => 899,
		'PEN' => 179,
		'BOB' => 350,
		'DOP' => 2900,
		'CRC' => 25000,
		'JPY' => 7900,
		'KRW' => 69000,
		'INR' => 3999,
		'BRL' => 249,
	);
	$currency = dox_pos_currency();
	$amount   = $amounts[ $currency ] ?? 49;
	return $raw ? $amount : dox_pos_money( $amount );
}

/* =====================================================================
 * Colores: validar, mezclar y decidir el texto que va encima
 * ===================================================================== */

/**
 * Un color como #RRGGBB en mayúsculas, o vacío si no es un color.
 */
function dox_pos_hex( $value ) {
	$v = strtoupper( trim( (string) $value ) );
	if ( preg_match( '/^#?([0-9A-F]{6})$/', $v, $m ) ) {
		return '#' . $m[1];
	}
	if ( preg_match( '/^#?([0-9A-F])([0-9A-F])([0-9A-F])$/', $v, $m ) ) {
		return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
	}
	return '';
}

/**
 * Mezcla dos colores: $t es cuánto pesa el segundo (0 a 1).
 */
function dox_pos_mix( $a, $b, $t ) {
	$ca  = sscanf( ltrim( $a, '#' ), '%02x%02x%02x' );
	$cb  = sscanf( ltrim( $b, '#' ), '%02x%02x%02x' );
	$out = '#';
	for ( $i = 0; $i < 3; $i++ ) {
		$out .= sprintf( '%02X', (int) round( $ca[ $i ] * ( 1 - $t ) + $cb[ $i ] * $t ) );
	}
	return $out;
}

/**
 * La luminancia relativa de un color (0 negro, 1 blanco), como la mide la WCAG.
 */
function dox_pos_luminance( $hex ) {
	list( $r, $g, $b ) = sscanf( ltrim( $hex, '#' ), '%02x%02x%02x' );
	$lin = function ( $c ) {
		$c /= 255;
		return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
	};
	return 0.2126 * $lin( $r ) + 0.7152 * $lin( $g ) + 0.0722 * $lin( $b );
}

/**
 * ¿Es oscuro? Sirve para decidir si el texto que va encima es blanco o de color.
 */
function dox_pos_is_dark( $hex ) {
	return dox_pos_luminance( $hex ) < 0.25;
}

/**
 * El contraste entre dos colores, de 1 (iguales) a 21 (negro sobre blanco).
 */
function dox_pos_contrast( $a, $b ) {
	$la = dox_pos_luminance( $a );
	$lb = dox_pos_luminance( $b );
	return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
}

/**
 * El primero de los candidatos que se lee sobre el fondo; si ninguno llega, el que más contrasta.
 * Así la marca manda cuando se ve (el principal sobre la barra) y, cuando no (un verde sobre el
 * mismo verde), entra el siguiente color de la marca antes que un negro genérico.
 *
 * @param string   $bg    El fondo.
 * @param string[] $cands Los colores, por orden de preferencia.
 * @param float    $min   El contraste que basta.
 */
function dox_pos_readable( $bg, $cands, $min ) {
	$best = $cands[0];
	foreach ( $cands as $c ) {
		if ( dox_pos_contrast( $c, $bg ) >= $min ) {
			return $c;
		}
		if ( dox_pos_contrast( $c, $bg ) > dox_pos_contrast( $best, $bg ) ) {
			$best = $c;
		}
	}
	return $best;
}

/**
 * El color, oscurecido (o aclarado, sobre un fondo oscuro) hasta que se lea sobre el fondo. Así un
 * enlace o un texto de la marca sigue siendo de la marca: el naranja de fábrica pasa a un naranja
 * tostado en vez de caer en el negro del texto.
 *
 * @param string $color El color de la marca.
 * @param string $bg    El fondo sobre el que va.
 * @param float  $min   El contraste que basta.
 */
function dox_pos_toward( $color, $bg, $min ) {
	$to = dox_pos_is_dark( $bg ) ? '#FFFFFF' : '#000000';
	for ( $i = 0; $i <= 22; $i++ ) { // Pasos de 0,04 contados en enteros: ajustes.js da los mismos.
		$c = dox_pos_mix( $color, $to, $i * 0.04 );
		if ( dox_pos_contrast( $c, $bg ) >= $min ) {
			return $c;
		}
	}
	return dox_pos_mix( $color, $to, 0.92 );
}

/**
 * Los colores de la caja: los cinco del ajuste y los tonos que salen de ellos. Se calculan siempre,
 * también con los de fábrica, para que la caja y la vista previa de Ajustes > Marca no lleven cada
 * una su copia. ajustes.js repite estas mismas reglas (tools/test-colors.js comprueba que coinciden).
 *
 * @param array $c Los cinco colores (bg, bar, primary, soft, ink).
 * @return array<string,string> variable => valor.
 */
function dox_pos_theme_vars( $c ) {
	$white      = '#FFFFFF';
	$dark_bg    = dox_pos_is_dark( $c['bg'] );
	$dark_bar   = dox_pos_is_dark( $c['bar'] );
	$dark_prim  = dox_pos_is_dark( $c['primary'] );
	$dark_soft  = dox_pos_is_dark( $c['soft'] );
	$surf       = $dark_bg ? dox_pos_mix( $c['bg'], $white, 0.06 ) : $white;
	// El principal hace de letra sobre la barra clara y sobre el suave: solo si se lee. Si no (Cakto:
	// barra y principal del mismo verde), el suave o el texto.
	$brand      = array( $c['primary'], $c['soft'], $c['ink'] );
	$bar_ink    = $dark_bar ? $white : dox_pos_readable( $c['bar'], $brand, 4.5 );
	$tab_on     = $dark_bar ? $white : dox_pos_readable( $c['bar'], $brand, 1.6 ); // Una píldora: basta con que se distinga.
	// Lo oscuro que va sobre el principal: el texto de la tienda si se lee, si no un casi negro.
	$on_dark    = dox_pos_contrast( $c['ink'], $c['primary'] ) >= 4.5 ? $c['ink'] : '#141313';
	$white_on   = dox_pos_contrast( $white, $c['primary'] );
	$badge_prim = dox_pos_contrast( $c['primary'], $c['bar'] ) >= 1.8;
	$vars       = array(
		'--paper'          => $c['bg'],
		'--surface'        => $surf,
		'--bar'            => $c['bar'],
		'--primary'        => $c['primary'],
		'--soft'           => $c['soft'],
		'--ink'            => $c['ink'],
		'--primary-ink'    => $dark_prim ? $white : $c['ink'],
		'--bar-ink'        => $bar_ink,
		// Texto de la marca sobre el fondo (o sobre la tarjeta oscura si el fondo es oscuro) y sobre el suave.
		'--primary-text'   => dox_pos_toward( $c['primary'], $dark_bg ? $surf : $c['bg'], 4.5 ),
		'--soft-ink'       => $dark_soft ? $white : $c['ink'],
		'--soft-accent'    => $dark_soft ? $white : dox_pos_toward( $c['primary'], $c['soft'], 3 ),
		// Con la barra oscura, la pestaña activa se pinta al revés para que siempre se vea.
		'--tab-on'         => $tab_on,
		'--tab-on-ink'     => $dark_bar ? $c['bar'] : ( dox_pos_is_dark( $tab_on ) ? $white : $c['ink'] ),
		'--sunk'           => $dark_bg ? dox_pos_mix( $c['bg'], $white, 0.03 ) : dox_pos_mix( $c['bg'], $c['ink'], 0.03 ),
		'--line'           => $dark_bg ? dox_pos_mix( $c['bg'], $white, 0.14 ) : dox_pos_mix( $c['bg'], $c['ink'], 0.12 ),
		'--faint'          => dox_pos_mix( $c['bg'], $c['ink'], $dark_bg ? 0.48 : 0.5 ),
		'--muted'          => dox_pos_mix( $c['ink'], $c['bg'], $dark_bg ? 0.28 : 0.12 ),
		'--warn-soft'      => dox_pos_mix( $dark_bg ? $surf : $c['bg'], $c['ink'], 0.08 ),
		'--scrim'          => $dark_bg ? 'rgba(0,0,0,.6)' : 'rgba(' . implode( ',', sscanf( ltrim( $c['ink'], '#' ), '%02x%02x%02x' ) ) . ',.45)',
		// Los tonos del rediseño (dox-design): todo lo elegido sale del principal, nunca del suave,
		// que en algunas tiendas es oscuro.
		'--primary-deep'   => dox_pos_mix( $c['primary'], '#000000', 0.12 ),
		'--primary-tint'   => dox_pos_mix( $surf, $c['primary'], $dark_bg ? 0.16 : 0.12 ),
		'--primary-strong' => dox_pos_toward( $c['primary'], $surf, 4.5 ),
		// Letra sobre el principal: en botones y titulares grandes vale el blanco desde 2,25:1 (la regla
		// de la marca Dox: blanco sobre su naranja); en lo pequeño (contadores, insignias) pide 4,5:1.
		'--on-primary'     => $white_on >= 2.25 ? $white : $on_dark,
		'--on-primary-sm'  => $white_on >= 4.5 ? $white : $on_dark,
		// Los contadores de las pestañas: del principal si se distingue de la barra (Cakto: barra y
		// principal del mismo verde), si no del color de la letra de la barra.
		'--bar-badge'      => $badge_prim ? $c['primary'] : $bar_ink,
		'--bar-badge-ink'  => $badge_prim ? ( $white_on >= 4.5 ? $white : $on_dark ) : $c['bar'],
	);
	if ( $dark_bg ) {
		// Paleta personalizada con fondo oscuro en apariencia Clara: adaptamos estados, canales y peligro para mantener contraste.
		$st = array( 'ok' => '#34D399', 'warn' => '#FBBF24', 'bad' => '#F87171', 'info' => '#60A5FA', 'vio' => '#A78BFA' );
		foreach ( $st as $k => $hex ) {
			$vars[ '--st-' . $k ]           = $hex;
			$vars[ '--st-' . $k . '-soft' ] = dox_pos_mix( $surf, $hex, 0.16 );
		}
		$vars = array_merge(
			$vars,
			array(
				'--warn'        => $c['ink'],
				'--ok'          => '#4ADE80',
				'--ok-soft'     => dox_pos_mix( $surf, '#4ADE80', 0.15 ),
				'--real'        => '#F0A3B0',
				'--real-soft'   => dox_pos_mix( $surf, '#F0A3B0', 0.15 ),
				'--danger'      => '#EF4444',
				'--danger-ink'  => '#FCA5A5',
				'--danger-soft' => dox_pos_mix( $surf, '#EF4444', 0.16 ),
				'--danger-ring' => 'rgba(239,68,68,.25)',
				'--ch-wa'       => '#4ADE80',
				'--ch-ig'       => '#F472B6',
				'--ch-web'      => '#60A5FA',
				'--ch-per'      => '#FBBF24',
				'--on-solid'    => '#141313',
				'--ini-mix'     => '#FFFFFF',
				'--whisper'     => '0 1px 2px rgba(0,0,0,.3),0 4px 12px rgba(0,0,0,.25)',
				'color-scheme'  => 'dark',
			)
		);
	}
	return $vars;
}

/**
 * La apariencia de la caja (Ajustes > Marca): clara (de fábrica), oscura, o la del equipo
 * (sigue el modo oscuro del teléfono o del computador).
 *
 * @return string light, dark o auto.
 */
function dox_pos_appearance() {
	$a = (string) ( dox_pos_brand()['appearance'] ?? 'light' );
	return in_array( $a, array( 'light', 'dark', 'auto' ), true ) ? $a : 'light';
}

/**
 * Los colores del modo oscuro, sacados de los de la tienda: el fondo casi negro con un poco de su
 * principal, el principal aclarado hasta que se lea, la barra oscura, y los estados y canales en tonos
 * que se leen sobre oscuro. Los tonos derivados salen de las mismas reglas que el modo claro.
 *
 * @param array $c Los cinco colores (bg, bar, primary, soft, ink).
 * @return array<string,string> variable => valor.
 */
function dox_pos_theme_dark_vars( $c ) {
	$white = '#FFFFFF';
	$bg    = dox_pos_mix( '#141210', $c['primary'], 0.03 );
	$ink   = '#F2EEEA';
	$bar   = dox_pos_is_dark( $c['bar'] ) ? dox_pos_mix( $c['bar'], '#000000', 0.35 ) : dox_pos_mix( $bg, '#000000', 0.3 );
	$prim  = dox_pos_contrast( $c['primary'], $bg ) >= 3 ? $c['primary'] : dox_pos_toward( $c['primary'], $bg, 3 );
	$surf  = dox_pos_mix( $bg, $white, 0.055 );
	$v     = dox_pos_theme_vars( array( 'bg' => $bg, 'bar' => $bar, 'primary' => $prim, 'soft' => dox_pos_mix( $bg, $prim, 0.25 ), 'ink' => $ink ) );
	$st    = array( 'ok' => '#34D399', 'warn' => '#FBBF24', 'bad' => '#F87171', 'info' => '#60A5FA', 'vio' => '#A78BFA' );
	foreach ( $st as $k => $hex ) {
		$v[ '--st-' . $k ]           = $hex;
		$v[ '--st-' . $k . '-soft' ] = dox_pos_mix( $surf, $hex, 0.16 );
	}
	return array_merge(
		$v,
		array(
			'--surface'        => $surf,
			'--tab-on'         => dox_pos_mix( $surf, $white, 0.14 ), // La pestaña elegida: un gris claro, no el blanco que deslumbra.
			'--tab-on-ink'     => $ink,
			'--sunk'           => dox_pos_mix( $bg, $white, 0.03 ),
			'--line'           => dox_pos_mix( $bg, $white, 0.13 ),
			'--faint'          => dox_pos_mix( $bg, $ink, 0.45 ),
			'--muted'          => dox_pos_mix( $ink, $bg, 0.28 ),
			'--primary-tint'   => dox_pos_mix( $surf, $prim, 0.16 ),
			'--primary-strong' => dox_pos_toward( $prim, $surf, 4.5 ),
			'--primary-text'   => dox_pos_toward( $prim, $surf, 4.5 ),
			'--warn'           => $ink,
			'--warn-soft'      => dox_pos_mix( $surf, $ink, 0.08 ),
			'--ok'             => '#4ADE80',
			'--ok-soft'        => dox_pos_mix( $surf, '#4ADE80', 0.15 ),
			'--real'           => '#F0A3B0',
			'--real-soft'      => dox_pos_mix( $surf, '#F0A3B0', 0.15 ),
			'--danger'         => '#EF4444',
			'--danger-ink'     => '#FCA5A5',
			'--danger-soft'    => dox_pos_mix( $surf, '#EF4444', 0.16 ),
			'--danger-ring'    => 'rgba(239,68,68,.25)',
			'--ch-wa'          => '#4ADE80',
			'--ch-ig'          => '#F472B6',
			'--ch-web'         => '#60A5FA',
			'--ch-per'         => '#FBBF24',
			'--on-solid'       => '#141313', // El texto sobre los colores sólidos, que en oscuro son claros.
			'--ini-mix'        => '#FFFFFF', // Las iniciales de color se aclaran en vez de oscurecerse.
			'--scrim'          => 'rgba(0,0,0,.6)',
			'--whisper'        => '0 1px 2px rgba(0,0,0,.3),0 4px 12px rgba(0,0,0,.25)',
			'color-scheme'     => 'dark',
		)
	);
}

/**
 * El <style> que viste la caja con los colores y fuentes del ajuste.
 */
function dox_pos_theme_css() {
	$f     = dox_pos_fonts();
	$on    = dox_pos_fonts_on();
	$ui    = dox_pos_font_name( $f['ui'] ); // Limpias aquí mismo, justo antes de entrar en el CSS.
	$serif = dox_pos_font_name( $f['serif'] );
	$local = dox_pos_local_font_stack(); // La elegida en Marca: también es el respaldo si Google falla.
	$vars  = array(
		'--ui'    => ( $on && $ui ? '"' . $ui . '",' : '' ) . dox_pos_system_stack(),
		'--serif' => ( $on && $serif ? '"' . $serif . '",' : '' ) . $local,
	) + dox_pos_theme_vars( dox_pos_colors() );
	$css = '';
	foreach ( $vars as $k => $v ) {
		$css .= $k . ':' . $v . ';';
	}
	$out = ':root{' . $css . '}';
	// El modo oscuro: siempre, o cuando el equipo lo pide. data-theme lo pone la plantilla en <html>.
	$app = dox_pos_appearance();
	if ( 'light' !== $app ) {
		$dark = '';
		foreach ( dox_pos_theme_dark_vars( dox_pos_colors() ) as $k => $v ) {
			$dark .= $k . ':' . $v . ';';
		}
		$out .= 'dark' === $app ? ':root[data-theme="dark"]{' . $dark . '}' : '@media (prefers-color-scheme:dark){:root[data-theme="auto"]{' . $dark . '}}';
	}
	return $out;
}

/**
 * La hoja de Google Fonts con las dos fuentes, o vacío si el ajuste dice que no se carguen.
 */
function dox_pos_fonts_url() {
	if ( ! dox_pos_fonts_on() ) {
		return '';
	}
	$f = dox_pos_fonts();
	$q = function ( $name ) {
		return str_replace( ' ', '+', dox_pos_font_name( $name ) ); // Solo letras, números, + y guiones llegan a la URL.
	};
	return 'https://fonts.googleapis.com/css2?family=' . $q( $f['ui'] ) . ':wght@400;500;600;700&family=' . $q( $f['serif'] ) . ':wght@400;600;700&display=swap';
}

/**
 * ¿Google Fonts conoce esa fuente? Se pregunta una vez al día por fuente; si no hay
 * red se da por buena para no bloquear el guardado.
 */
function dox_pos_google_font_exists( $family ) {
	$key   = 'dox_pos_font_' . md5( $family );
	$known = get_transient( $key );
	if ( false !== $known ) {
		return 'yes' === $known;
	}
	$r = wp_remote_get(
		'https://fonts.googleapis.com/css2?family=' . rawurlencode( $family ) . '&display=swap',
		array(
			'timeout'    => 6,
			'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0 Safari/537.36',
		)
	);
	if ( is_wp_error( $r ) ) {
		return true;
	}
	$ok = 200 === (int) wp_remote_retrieve_response_code( $r );
	set_transient( $key, $ok ? 'yes' : 'no', DAY_IN_SECONDS );
	return $ok;
}
/* =====================================================================
 * La página de ajustes (Dox Plugins > POS, o WooCommerce > Dox POS)
 *
 * Una aplicación dentro de wp-admin: cabecera fija con las cinco pestañas
 * (marca, pantalla, ventas, apartados, envíos), tarjetas y una vista previa
 * que cambia al momento. Guarda por el Settings API de siempre (options.php).
 * ===================================================================== */

// Con el menú común de Dox Studio (lo trae la copia de GitHub y cualquier otro plugin Dox), la página
// cuelga de Dox Plugins > POS y el submenú lo crea ese menú. Sin él (la copia de WordPress.org sola),
// se queda en WooCommerce > Dox POS. La dirección es la misma en los dos casos: admin.php?page=dox-pos.
add_action( 'admin_menu', 'dox_pos_admin_menu' );
function dox_pos_admin_menu() {
	if ( function_exists( 'dox_core' ) ) {
		return;
	}
	add_submenu_page( 'woocommerce', 'Dox POS', 'Dox POS', 'manage_woocommerce', 'dox-pos', 'dox_pos_settings_page' );
}

add_action( 'dox_core_register', 'dox_pos_register_in_dox_menu' );
function dox_pos_register_in_dox_menu( $core ) {
	$core->register_plugin(
		array(
			'slug'    => 'dox-pos',
			'name'    => 'Dox POS',
			'version' => DOX_POS_VERSION,
			'summary' => __( 'A point of sale for WooCommerce: sell in person with the same catalogue and the same stock.', 'dox-pos' ),
			'page'    => array(
				'page_title' => 'Dox POS',
				'menu_title' => 'POS',
				'capability' => 'manage_woocommerce', // Los gerentes de tienda también entran, igual que cuando colgaba de WooCommerce.
				'menu_slug'  => 'dox-pos',
				'callback'   => 'dox_pos_settings_page',
			),
		)
	);
}

// options.php pide manage_options si no se le dice otra cosa; los gerentes de tienda también guardan.
add_filter( 'option_page_capability_dox_pos', 'dox_pos_option_page_capability' );
function dox_pos_option_page_capability() {
	return 'manage_woocommerce';
}

// El enlace "Ajustes" en la lista de plugins.
add_filter( 'plugin_action_links_' . plugin_basename( DOX_POS_FILE ), 'dox_pos_action_links' );
function dox_pos_action_links( $links ) {
	if ( ! dox_pos_pro_active() ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=dox-pos&tab=pro' ) ) . '">' . esc_html__( 'Pro', 'dox-pos' ) . '</a>';
	}
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=dox-pos' ) ) . '">' . esc_html__( 'Settings', 'dox-pos' ) . '</a>' );
	// Quien encendió el interruptor lo ve aquí, justo al lado del enlace que borra.
	if ( dox_pos_delete_data() ) {
		$links[] = '<span style="color:#b32d2e">' . esc_html__( 'Deleting also erases your settings', 'dox-pos' ) . '</span>';
	}
	return $links;
}

add_action( 'admin_init', 'dox_pos_register_settings' );
function dox_pos_register_settings() {
	register_setting( 'dox_pos', 'dox_pos_brand', array( 'type' => 'array', 'sanitize_callback' => 'dox_pos_sanitize_brand', 'default' => array() ) );
	register_setting( 'dox_pos', 'dox_pos_logo', array( 'type' => 'string', 'sanitize_callback' => 'esc_url_raw', 'default' => '' ) );
	register_setting( 'dox_pos', 'dox_pos_screen', array( 'type' => 'array', 'sanitize_callback' => 'dox_pos_sanitize_screen', 'default' => array() ) );
	register_setting( 'dox_pos', 'dox_pos_sales', array( 'type' => 'array', 'sanitize_callback' => 'dox_pos_sanitize_sales', 'default' => array() ) );
	register_setting( 'dox_pos', 'dox_pos_hold_hours', array( 'type' => 'integer', 'sanitize_callback' => 'dox_pos_sanitize_hours', 'default' => 48 ) );
	register_setting( 'dox_pos', 'dox_pos_hold_unit', array( 'type' => 'string', 'sanitize_callback' => fn( $v ) => 'days' === $v ? 'days' : 'hours', 'default' => 'hours' ) );
	register_setting( 'dox_pos', 'dox_pos_hold_never', array( 'type' => 'integer', 'sanitize_callback' => fn( $v ) => empty( $v ) ? 0 : 1, 'default' => 0 ) );
	register_setting( 'dox_pos', 'dox_pos_hold_message', array( 'type' => 'string', 'sanitize_callback' => 'dox_pos_sanitize_hold_message', 'default' => '' ) );
	register_setting( 'dox_pos', 'dox_pos_ship_message', array( 'type' => 'string', 'sanitize_callback' => 'dox_pos_sanitize_ship_message', 'default' => '' ) );
	register_setting( 'dox_pos', 'dox_pos_payment_note', array( 'type' => 'string', 'sanitize_callback' => 'dox_pos_sanitize_note', 'default' => '' ) );
	register_setting( 'dox_pos', 'dox_pos_products', array( 'type' => 'array', 'sanitize_callback' => 'dox_pos_sanitize_products', 'default' => array() ) );
	register_setting( 'dox_pos', 'dox_pos_delete_data', array( 'type' => 'boolean', 'sanitize_callback' => 'dox_pos_sanitize_delete_data', 'default' => 0 ) );
}

/**
 * Los ajustes de "Nuevo producto": calidad y tamaño del WebP, formato del código y los
 * atributos de talla y color. Vacío en los atributos = se detectan por el nombre.
 */
function dox_pos_sanitize_products( $in ) {
	$in   = is_array( $in ) ? $in : array();
	$all  = dox_pos_attribute_taxonomies();
	$q    = (int) ( $in['quality'] ?? 88 );
	$px   = (int) ( $in['max_px'] ?? 1600 );
	$sku  = (string) ( $in['sku'] ?? '' );
	$col  = (string) ( $in['color_attr'] ?? '' );
	// Los atributos de talla marcados. Si son justo los que se detectan solos y no se había fijado nada,
	// se queda en automático (así un atributo de talla nuevo entra sin volver aquí). Ninguno: "-".
	$sizes = array_values( array_filter( array_map( 'strval', (array) ( $in['size_attrs'] ?? array() ) ), fn( $t ) => isset( $all[ $t ] ) || '-' === $t ) );
	$old   = (array) get_option( 'dox_pos_products', array() );
	$auto  = dox_pos_attribute_candidates( dox_pos_attribute_names( 'size' ) );
	$was   = array_values( (array) ( $old['size_attrs'] ?? array() ) );
	if ( empty( $in['size_seen'] ) ) {
		// No viene de la pantalla (lo guarda el código, o WordPress lo pasa otra vez por aquí al crear la
		// opción): lo que traiga ya está limpio; si no trae nada, se queda lo de antes.
		$sizes = isset( $in['size_attrs'] ) ? $sizes : $was;
	} elseif ( ! $sizes ) {
		$sizes = array( '-' );
	} elseif ( ! $was && empty( $old['size_attr'] ) && ! array_diff( $sizes, $auto ) && ! array_diff( $auto, $sizes ) ) {
		$sizes = array();
	}
	$cat_size = array();
	foreach ( (array) ( $in['cat_size'] ?? array() ) as $cid => $tax ) {
		$tax = (string) $tax;
		if ( (int) $cid > 0 && ( '-' === $tax || isset( $all[ $tax ] ) ) ) {
			$cat_size[ (int) $cid ] = $tax;
		}
	}
	if ( ! isset( $in['cat_size'] ) ) {
		$cat_size = (array) ( $old['cat_size'] ?? array() ); // No viene de la pantalla: se guarda lo que había.
	}
	// "Varía por" de cada categoría (0.57): en la pantalla, dos menús por categoría (el primero vacío es automático,
	// "-" es que no varía). Desde 0.68 se serializa en un solo campo JSON (cat_vary_json) con solo las categorías
	// modificadas para no chocar con max_input_vars=1000 en tiendas con cientos de categorías.
	$cat_vary = array();
	if ( ! empty( $in['vary_seen'] ) ) {
		// Solo cambia lo que se tocó en la pantalla: lo demás se queda como está guardado,
		// que la caja puede haber cambiado mientras esta pantalla seguía abierta.
		$cat_vary = (array) ( $old['cat_vary'] ?? array() );
		$cat_size = (array) ( $old['cat_size'] ?? array() );
		$raw_json = isset( $in['cat_vary_json'] ) && is_string( $in['cat_vary_json'] ) ? $in['cat_vary_json'] : '';
		$decoded  = '' !== $raw_json ? json_decode( $raw_json, true ) : null;
		if ( null === $decoded && '' !== $raw_json ) {
			$decoded = json_decode( wp_unslash( $raw_json ), true );
		}
		if ( is_array( $decoded ) ) {
			foreach ( $decoded as $cid => $pair ) {
				$cid  = (int) $cid;
				$pair = array_values( array_map( 'strval', array_filter( (array) $pair, 'is_scalar' ) ) );
				$a    = $pair[0] ?? '';
				$b    = $pair[1] ?? '';
				if ( $cid <= 0 ) {
					continue;
				}
				if ( '' === $a ) { // Automático.
					unset( $cat_vary[ $cid ], $cat_size[ $cid ] );
					continue;
				}
				$set = '-' === $a ? array() : dox_pos_clean_vary( array_filter( array( $a, $b ) ), $all );
				if ( null !== $set ) {
					$cat_vary[ $cid ] = $set ? dox_pos_vary_color_last( $set ) : array( '-' );
					$cat_size[ $cid ] = dox_pos_vary_size_compat( $set );
				}
			}
		} else {
			// Compatibilidad hacia atrás si algún envío antiguo manda cat_vary como array PHP.
			$orig = (array) ( $in['vary_orig'] ?? array() );
			foreach ( (array) ( $in['cat_vary'] ?? array() ) as $cid => $pair ) {
				$cid  = (int) $cid;
				$pair = array_values( array_map( 'strval', array_filter( (array) $pair, 'is_scalar' ) ) );
				$a    = $pair[0] ?? '';
				$b    = $pair[1] ?? '';
				if ( $cid <= 0 || ( isset( $orig[ $cid ] ) && is_scalar( $orig[ $cid ] ) && (string) $orig[ $cid ] === $a . '|' . $b ) ) {
					continue;
				}
				if ( '' === $a ) { // Automático.
					unset( $cat_vary[ $cid ], $cat_size[ $cid ] );
					continue;
				}
				$set = '-' === $a ? array() : dox_pos_clean_vary( array_filter( array( $a, $b ) ), $all );
				if ( null !== $set ) {
					$cat_vary[ $cid ] = $set ? dox_pos_vary_color_last( $set ) : array( '-' );
					$cat_size[ $cid ] = dox_pos_vary_size_compat( $set );
				}
			}
		}
		// Las categorías que ya no existen no se quedan en el ajuste.
		foreach ( array_keys( $cat_vary + $cat_size ) as $cid ) {
			if ( ! term_exists( (int) $cid, 'product_cat' ) ) {
				unset( $cat_vary[ $cid ], $cat_size[ $cid ] );
			}
		}
	} else {
		foreach ( (array) ( $in['cat_vary'] ?? ( $old['cat_vary'] ?? array() ) ) as $cid => $set ) {
			$set = dox_pos_clean_vary( $set, $all );
			if ( (int) $cid > 0 && null !== $set ) {
				$cat_vary[ (int) $cid ] = $set ? $set : array( '-' );
			}
		}
	}
	if ( $q < 50 || $q > 100 ) {
		add_settings_error( 'dox_pos', 'quality', __( 'Quality goes from 50 to 100. It was left at 88.', 'dox-pos' ) );
		$q = 88;
	}
	if ( $px < 800 || $px > 4000 ) {
		add_settings_error( 'dox_pos', 'max_px', __( 'The longest side goes from 800 to 4000 px. It was left at 1600.', 'dox-pos' ) );
		$px = 1600;
	}
	delete_transient( 'dox_pos_product_form' );
	delete_transient( 'dox_pos_settings_cats' );
	// El campo de costo de WooCommerce se enciende aquí y solo aquí: al guardar con el interruptor
	// puesto, que es una decisión de quien administra. La instalación del plugin no toca nada suyo.
	if ( ! empty( $in['costs'] ) && method_exists( 'WC_Product', 'get_cogs_value' ) && ! dox_pos_wc_cogs_enabled() ) {
		dox_pos_costs_enable();
		add_settings_error( 'dox_pos', 'costs_on', __( 'The WooCommerce cost field was turned on (Settings > Advanced > Features), which is where each product\'s cost is stored.', 'dox-pos' ), 'info' );
	}
	$clean = array(
		'quality'    => $q,
		'max_px'     => $px,
		'sku'        => in_array( $sku, array( 'codes', 'slugs', 'none' ), true ) ? $sku : 'codes',
		'size_attrs' => $sizes,
		'size_attr'  => isset( $sizes[0] ) && '-' !== $sizes[0] ? dox_pos_attributes_by_use( $sizes )[0] : '', // Para quien vuelva a una versión anterior a la 0.56.
		'cat_size'   => $cat_size,
		'cat_vary'   => $cat_vary,
		'color_attr' => isset( $all[ $col ] ) ? $col : '',
		'costs'      => ! empty( $in['costs'] ),
		'real_near'  => ! empty( $in['real_near_on'] ) ? max( 1, min( 9, (int) ( $in['real_near'] ?? 1 ) ) ) : 0,
	);
	$old_costs = ! empty( $old['costs'] );
	if ( (bool) $clean['costs'] !== $old_costs && function_exists( 'dox_pos_bump_dash_ver' ) ) {
		dox_pos_bump_dash_ver();
	}
	$clean = array_merge( array_diff_key( (array) get_option( 'dox_pos_products', array() ), $clean ), $clean ); // Lo que guardó un añadido que hoy no está (el Pro) se conserva.
	return apply_filters( 'dox_pos_products_sanitize', $clean, $in ); // Los añadidos guardan sus ajustes de Productos (el Pro: crear en los otros idiomas).
}

/**
 * El interruptor de "borrar mis ajustes al desinstalar": 1 o 0, nunca otra cosa.
 *
 * @param mixed $in Lo que llega del formulario.
 * @return int
 */
function dox_pos_sanitize_delete_data( $in ) {
	return empty( $in ) ? 0 : 1;
}

function dox_pos_sanitize_brand( $in ) {
	$in  = is_array( $in ) ? $in : array();
	$old = dox_pos_brand();
	$local = sanitize_key( $in['font_local'] ?? '' );
	$out   = array(
		'name'         => sanitize_text_field( $in['name'] ?? '' ),
		'colors'       => array(),
		'fonts_google' => empty( $in['fonts_google'] ) ? 0 : 1,
		'font_local'   => isset( dox_pos_local_fonts()[ $local ] ) ? $local : 'system',
		'appearance'   => in_array( $in['appearance'] ?? '', array( 'light', 'dark', 'auto' ), true ) ? $in['appearance'] : 'light',
	);
	foreach ( dox_pos_default_colors() as $k => $default ) {
		$out['colors'][ $k ] = dox_pos_hex( $in['colors'][ $k ] ?? '' ) ?: $default;
	}
	foreach ( dox_pos_default_fonts() as $k => $default ) {
		$font = dox_pos_font_name( sanitize_text_field( $in[ 'font_' . $k ] ?? '' ) );
		if ( '' === $font || $font === $default ) {
			$out[ 'font_' . $k ] = '';
			continue;
		}
		$was = (string) ( $old[ 'font_' . $k ] ?? '' );
		// Solo se le pregunta a Google si las fuentes se cargan de ahí.
		if ( $out['fonts_google'] && $font !== $was && ! dox_pos_google_font_exists( $font ) ) {
			add_settings_error( 'dox_pos', 'font_' . $k, sprintf( /* translators: %s: font name */ __( 'Google Fonts does not know the font "%s". Copy the name exactly as it appears on fonts.google.com. The previous one was kept.', 'dox-pos' ), $font ) );
			$font = $was;
		}
		$out[ 'font_' . $k ] = $font;
	}
	return $out;
}

/**
 * ¿Se puede usar esa ruta? Devuelve el motivo si no, o vacío si sí. Lo usan el
 * guardado y la comprobación en vivo mientras se escribe.
 *
 * @param string $slug La ruta, ya pasada por sanitize_title.
 * @return string
 */
function dox_pos_slug_problem( $slug ) {
	$slug = sanitize_title( $slug );
	if ( '' === $slug ) {
		return __( 'Enter a path: letters, numbers and hyphens.', 'dox-pos' );
	}
	$taken = in_array( $slug, array( 'wp-admin', 'wp-login', 'wp-json', 'wp-content', 'wp-includes', 'feed', 'shop', 'tienda', 'cart', 'carrito', 'checkout', 'finalizar-compra', 'my-account', 'mi-cuenta' ), true );
	if ( ! $taken ) {
		$perma = (array) get_option( 'woocommerce_permalinks', array() );
		foreach ( array( 'product_base', 'category_base', 'tag_base' ) as $k ) {
			if ( trim( (string) ( $perma[ $k ] ?? '' ), '/' ) === $slug ) {
				$taken = true;
			}
		}
	}
	if ( ! $taken && get_page_by_path( $slug, OBJECT, array( 'page', 'post', 'product' ) ) ) {
		$taken = true;
	}
	if ( $taken ) {
		return sprintf( /* translators: %s: path */ __( 'The path /%s/ is already used by another page.', 'dox-pos' ), $slug );
	}
	return '';
}

function dox_pos_sanitize_screen( $in ) {
	$in   = is_array( $in ) ? $in : array();
	$old  = dox_pos_screen();
	$slug = sanitize_title( $in['slug'] ?? '' );
	$prev = ! empty( $old['slug'] ) ? sanitize_title( $old['slug'] ) : dox_pos_default_slug();
	if ( '' === $slug ) {
		$slug = dox_pos_default_slug();
	}
	if ( $slug !== $prev ) {
		$problem = dox_pos_slug_problem( $slug );
		if ( $problem ) {
			add_settings_error( 'dox_pos', 'slug', $problem . ' ' . __( 'The previous one was kept.', 'dox-pos' ) );
			$slug = $prev;
		} else {
			update_option( 'dox_pos_flush', '1', true ); // En la próxima carga se reescriben las rutas con la nueva.
		}
	}
	return array(
		'name' => sanitize_text_field( $in['name'] ?? '' ),
		'slug' => $slug,
	);
}

function dox_pos_sanitize_sales( $in ) {
	$in      = is_array( $in ) ? $in : array();
	$old_web = (bool) dox_pos_show_web_orders();
	$out     = array( 'channels' => array(), 'payments' => array(), 'default_payment' => '', 'carriers' => array() );

	foreach ( (array) ( $in['channels'] ?? array() ) as $ch ) {
		$name = sanitize_text_field( is_array( $ch ) ? ( $ch['name'] ?? '' ) : '' );
		if ( '' === $name ) {
			continue;
		}
		$out['channels'][] = array( 'name' => $name, 'pickup' => ! empty( $ch['pickup'] ) );
	}
	if ( ! $out['channels'] ) {
		add_settings_error( 'dox_pos', 'channels', __( 'At least one sales channel is needed. The default ones were restored.', 'dox-pos' ) );
		$out['channels'] = dox_pos_default_channels();
	}

	$set = (array) ( $in['payments'] ?? array() );
	$any = false;
	foreach ( dox_pos_builtin_payments() as $key => $m ) {
		$on                      = ! empty( $set[ $key ]['on'] );
		$any                     = $any || $on;
		$out['payments'][ $key ] = array(
			'on'    => $on,
			'title' => sanitize_text_field( $set[ $key ]['title'] ?? '' ) ?: $m['title'],
		);
	}
	// Las formas de pago propias: nombre y si está encendida. La clave viene del formulario (el JS
	// la asigna al añadir la fila) y, si falta o se repite, se le pone una nueva.
	$out['custom_payments'] = array();
	$used                   = array_keys( $out['payments'] );
	foreach ( (array) ( $in['custom_payments'] ?? array() ) as $row ) {
		$title = sanitize_text_field( is_array( $row ) ? ( $row['title'] ?? '' ) : '' );
		if ( '' === $title ) {
			continue; // Una fila vacía: como si no se hubiera añadido.
		}
		$key = sanitize_key( $row['key'] ?? '' );
		if ( ! preg_match( '/^p_[a-z0-9]{6}$/', $key ) || in_array( $key, $used, true ) ) {
			$key = dox_pos_new_payment_key( $used );
		}
		$used[] = $key;
		$on     = ! empty( $row['on'] );
		$any    = $any || $on;
		$out['custom_payments'][] = array( 'key' => $key, 'title' => $title, 'on' => $on, 'gateway' => sanitize_key( $row['gateway'] ?? '' ) );
	}
	if ( ! $any ) {
		add_settings_error( 'dox_pos', 'payments', __( 'At least one payment method is needed. All of them were turned on.', 'dox-pos' ) );
		foreach ( $out['payments'] as &$p ) {
			$p['on'] = true;
		}
		unset( $p );
		foreach ( $out['custom_payments'] as &$p ) {
			$p['on'] = true;
		}
		unset( $p );
	}
	$on_keys = array();
	foreach ( $out['payments'] as $key => $p ) {
		if ( $p['on'] ) {
			$on_keys[] = $key;
		}
	}
	foreach ( $out['custom_payments'] as $p ) {
		if ( $p['on'] ) {
			$on_keys[] = $p['key'];
		}
	}
	$default = sanitize_key( $in['default_payment'] ?? '' );
	if ( ! in_array( $default, $on_keys, true ) ) {
		$default = (string) ( $on_keys[0] ?? '' );
	}
	$out['default_payment'] = $default;
	$out['web_orders']      = ! empty( $in['web_orders'] );
	$out['discount_max']    = max( 0, min( 100, (int) ( $in['discount_max'] ?? 100 ) ) ); // El descuento máximo de quien no administra (%).
	$out['exchange_fee']    = round( max( 0, min( 100, (float) str_replace( ',', '.', (string) ( $in['exchange_fee'] ?? 0 ) ) ) ), 2 ); // El cargo por cambio que se queda la tienda al pasar prendas al saldo a favor (%).
	$out['open_panel']      = ! empty( $in['open_panel'] );
	$out['counter']         = ! empty( $in['counter'] );
	// El ticket del Mostrador: ancho del papel, encabezado y pie, y si lleva el logo.
	$out['receipt_width']  = isset( $in['receipt_width'] ) && 58 === (int) $in['receipt_width'] ? 58 : 80;
	$out['receipt_header'] = sanitize_textarea_field( $in['receipt_header'] ?? '' );
	$out['receipt_footer'] = sanitize_textarea_field( $in['receipt_footer'] ?? '' );
	$out['receipt_logo']   = ! empty( $in['receipt_logo'] );
	$out['receipt_size']   = in_array( $in['receipt_size'] ?? '', array( 'small', 'large' ), true ) ? $in['receipt_size'] : 'normal';
	$out['receipt_show']   = array();
	foreach ( array_keys( dox_pos_counter_receipt_parts() ) as $k ) {
		$out['receipt_show'][ $k ] = ! empty( $in['receipt_show'][ $k ] );
	}
	$out['messaging']       = in_array( $in['messaging'] ?? '', array( 'whatsapp', 'sms' ), true ) ? $in['messaging'] : '';

	// Transportadoras: nombre y enlace de rastreo. El {tracking} se protege, que esc_url se lo comería.
	$carriers = is_array( $in['carriers'] ?? null ) ? $in['carriers'] : preg_split( '/\r\n|\r|\n/', (string) ( $in['carriers'] ?? '' ) );
	$seen     = array();
	foreach ( (array) $carriers as $c ) {
		$row  = is_array( $c ) ? $c : array( 'name' => $c );
		$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
		$key  = dox_pos_carrier_key( $name );
		if ( '' === $key || isset( $seen[ $key ] ) ) {
			continue;
		}
		$url = trim( (string) ( $row['url'] ?? '' ) );
		if ( '' !== $url ) {
			if ( ! preg_match( '#^https?://#i', $url ) ) {
				$url = 'https://' . $url;
			}
			$url = str_replace( '__GUIA__', '{tracking}', esc_url_raw( str_replace( array( '{tracking}', '%7Btracking%7D' ), '__GUIA__', $url ) ) );
			if ( ! preg_match( '#^https://#i', $url ) ) {
				/* translators: %s: carrier */
				add_settings_error( 'dox_pos', 'carrier_url', sprintf( __( 'The %s link is not valid: it has to start with https://', 'dox-pos' ), $name ) );
				$url = '';
			}
		}
		$seen[ $key ]      = true;
		$out['carriers'][] = array( 'name' => $name, 'url' => $url );
	}
	$out['ship_email'] = ! empty( $in['ship_email'] );
	// Documento de identidad / ID fiscal en pedidos desde la caja.
	$out['tax_id_on']       = ! empty( $in['tax_id_on'] );
	$out['tax_id_required'] = ! empty( $in['tax_id_on'] ) && ! empty( $in['tax_id_required'] );
	$out['tax_id_label']    = sanitize_text_field( (string) ( $in['tax_id_label'] ?? '' ) );
	$mk                     = trim( (string) ( $in['tax_id_meta_key'] ?? '' ) );
	$mk                     = substr( (string) preg_replace( '/[^a-zA-Z0-9_-]/', '', $mk ), 0, 64 );
	$blocked                = array_flip( dox_pos_tax_id_blocked_keys() );
	if ( '' !== $mk && isset( $blocked[ $mk ] ) ) {
		$mk = '';
	}
	$out['tax_id_meta_key'] = $mk;
	// En modo automático, si ya había una clave fijada la conservamos para que guardar otros ajustes de Ventas nunca
	// la cambie sola ni oculte documentos ya guardados. Solo se detecta al activarlo por primera vez sin clave fijada.
	$prev_auto = (string) ( dox_pos_sales()['tax_id_auto_key'] ?? '' );
	if ( '' !== $prev_auto && isset( $blocked[ $prev_auto ] ) ) {
		$prev_auto = '';
	}
	if ( $out['tax_id_on'] && '' === $mk ) {
		if ( '' !== $prev_auto ) {
			$out['tax_id_auto_key'] = $prev_auto;
		} else {
			$det                    = dox_pos_detect_tax_id_fields();
			$out['tax_id_auto_key'] = '' !== $det['detected'] && ! isset( $blocked[ $det['detected'] ] ) ? $det['detected'] : '_billing_tax_id';
		}
	} else {
		$out['tax_id_auto_key'] = $prev_auto;
	}
	delete_transient( 'dox_pos_tax_id_auto_key' );
	if ( (bool) $out['web_orders'] !== $old_web && function_exists( 'dox_pos_bump_dash_ver' ) ) {
		dox_pos_bump_dash_ver();
	}
	return $out;
}

function dox_pos_sanitize_hours( $v ) {
	// El número llega en la unidad elegida en el mismo formulario (horas o días): se guarda en horas.
	// Se lee del formulario y no de $v: la primera vez que se guarda, WordPress pasa el valor dos veces
	// por aquí (update_option y luego add_option) y la segunda ya vendría en horas.
	$days = isset( $_POST['dox_pos_hold_unit'] ) && 'days' === $_POST['dox_pos_hold_unit']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php ya comprobó el nonce.
	$n    = $days && isset( $_POST['dox_pos_hold_hours'] ) ? absint( wp_unslash( $_POST['dox_pos_hold_hours'] ) ) : absint( $v ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	if ( $n <= 0 ) {
		return 48;
	}
	return $days ? min( 366, $n ) * 24 : min( 8784, $n );
}

function dox_pos_sanitize_hold_message( $v ) {
	$v = str_replace( "\r\n", "\n", sanitize_textarea_field( (string) $v ) ); // El navegador manda \r\n; el mensaje va con \n.
	return trim( $v ) === trim( dox_pos_default_hold_message() ) ? '' : $v;
}

function dox_pos_sanitize_ship_message( $v ) {
	$v = str_replace( "\r\n", "\n", sanitize_textarea_field( (string) $v ) );
	return trim( $v ) === trim( dox_pos_default_ship_message() ) ? '' : $v;
}

function dox_pos_sanitize_note( $v ) {
	return str_replace( "\r\n", "\n", sanitize_textarea_field( (string) $v ) );
}

/**
 * La comprobación de la ruta en vivo: /wp-json/dox-pos/v1/settings/slug?slug=...
 */
add_action( 'rest_api_init', 'dox_pos_register_settings_routes' );
function dox_pos_register_settings_routes() {
	register_rest_route(
		'dox-pos/v1',
		'/settings/slug',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'dox_pos_rest_slug_check',
			'permission_callback' => 'dox_pos_rest_settings_permission',
			'args'                => array(
				'slug' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);
}

function dox_pos_rest_settings_permission() {
	return function_exists( 'dox_pos_actor_can' ) ? dox_pos_actor_can( 'manage_woocommerce' ) : current_user_can( 'manage_woocommerce' );
}

function dox_pos_rest_slug_check( WP_REST_Request $request ) {
	$slug    = sanitize_title( $request->get_param( 'slug' ) );
	$current = dox_pos_slug();
	$problem = $slug === $current ? '' : dox_pos_slug_problem( $slug );
	return rest_ensure_response(
		array(
			'slug'    => $slug,
			'ok'      => '' === $problem,
			'current' => $slug === $current,
			'message' => $problem,
		)
	);
}

/**
 * Los avisos del guardado (los propios y el "Ajustes guardados" de WordPress),
 * listos para que el JS los enseñe como notificaciones y junto al campo.
 *
 * @return array<int,array{code:string,type:string,message:string}>
 */
function dox_pos_settings_notices() {
	$out = array();
	foreach ( get_settings_errors() as $e ) {
		$out[] = array(
			'code'    => (string) $e['code'],
			'type'    => 'settings_updated' === $e['code'] ? 'success' : (string) $e['type'],
			'message' => wp_strip_all_tags( (string) $e['message'] ),
		);
	}
	return $out;
}

/**
 * Fuentes de Google que se sugieren al escribir. Se puede escribir cualquier otra.
 *
 * @return string[]
 */
function dox_pos_font_suggestions() {
	return array( 'Inter', 'Poppins', 'Montserrat', 'DM Sans', 'Manrope', 'Plus Jakarta Sans', 'Outfit', 'Nunito', 'Lato', 'Roboto', 'Open Sans', 'Work Sans', 'Raleway', 'Josefin Sans', 'Quicksand', 'Karla', 'Figtree', 'Sora', 'Libre Baskerville', 'Playfair Display', 'Cormorant Garamond', 'EB Garamond', 'Lora', 'Merriweather', 'DM Serif Display', 'Fraunces', 'Cinzel', 'Italiana' );
}

/**
 * Quiénes pueden entrar a la caja: administradores, gerentes de tienda y el rol "Caja".
 *
 * @return array{users:array<int,array{name:string,role:string,initials:string}>,total:int}
 */
function dox_pos_users_with_access( $limit = 6 ) {
	$roles = array( 'administrator', 'shop_manager', 'caja', DOX_POS_COUNTER_ROLE );
	$names = wp_roles()->get_names();
	$all   = get_users( array( 'role__in' => $roles, 'orderby' => 'display_name', 'order' => 'ASC', 'fields' => 'ID' ) );
	$users = get_users( array( 'role__in' => $roles, 'orderby' => 'display_name', 'order' => 'ASC', 'number' => $limit ) );
	$out   = array();
	foreach ( $users as $u ) {
		$role = '';
		foreach ( $roles as $r ) {
			if ( in_array( $r, (array) $u->roles, true ) ) {
				$role = isset( $names[ $r ] ) ? translate_user_role( $names[ $r ] ) : $r;
				break;
			}
		}
		$name  = $u->display_name ? $u->display_name : $u->user_login;
		$parts = preg_split( '/\s+/', trim( $name ) );
		$ini   = mb_strtoupper( mb_substr( $parts[0], 0, 1 ) . ( isset( $parts[1] ) ? mb_substr( $parts[1], 0, 1 ) : '' ) );
		$out[] = array( 'name' => $name, 'role' => $role, 'initials' => $ini );
	}
	return array( 'users' => $out, 'total' => count( $all ) );
}

/**
 * Un icono de línea (estilo Lucide), en SVG dentro del HTML: sin peticiones ni emojis.
 *
 * @param string $name  Cuál.
 * @param string $class Clases extra.
 * @return string
 */
/**
 * Las etiquetas de un icono para wp_kses: así el SVG se imprime escapado, sin silenciar el aviso.
 * El navegador corrige "viewbox" a "viewBox" al leer un SVG dentro del HTML.
 *
 * @return array
 */
function dox_pos_svg_tags() {
	$shape = array( 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true );
	return array(
		'svg'      => array_merge( $shape, array( 'class' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'xmlns' => true, 'aria-hidden' => true, 'aria-label' => true, 'focusable' => true, 'role' => true ) ),
		'g'        => $shape,
		'path'     => array_merge( $shape, array( 'd' => true ) ),
		'circle'   => array_merge( $shape, array( 'cx' => true, 'cy' => true, 'r' => true ) ),
		'rect'     => array_merge( $shape, array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true ) ),
		'line'     => array_merge( $shape, array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true ) ),
		'polyline' => array_merge( $shape, array( 'points' => true ) ),
		'polygon'  => array_merge( $shape, array( 'points' => true ) ),
	);
}

/**
 * El logotipo de Dox POS: el isotipo de Dox Studio y el nombre, tal cual vienen del archivo de la
 * marca. Lleva los colores puestos (son dos) y el tamaño lo decide el CSS por la altura.
 *
 * @return string
 */
function dox_pos_wordmark_svg() {
	return '<svg class="dp-wordmark" viewBox="0 0 284.16 67.15" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Dox POS">'
		. '<polygon fill="#141313" points="34.25 0 8.56 14.82 34.25 29.66 34.25 59.31 59.93 44.49 59.93 14.82 34.25 0"/><path fill="#FF8D27" d="M6.42,53.14h0c8.56,4.94,19.26-1.24,19.26-11.12h0c0-4.59-2.45-8.83-6.42-11.12h0C10.7,25.95,0,32.13,0,42.01c0,4.59,2.45,8.83,6.42,11.13"/><path fill="#141313" d="M109.53,8.08v43.05h-7.99v-4.1c-2.51,3.53-6.62,5.7-12.1,4.7-8.07-1.47-14.35-8.22-14.62-16.41-.32-9.76,7.53-17.81,17.22-17.81,4.19,0,7.4,2,9.5,4.95v-14.38h7.99ZM100.85,34.75c0-5.31-3.67-9.57-8.71-9.57s-9.14,4.29-9.14,9.57,4.16,9.53,9.14,9.53,8.71-4.26,8.71-9.53Z"/><path fill="#141313" d="M112.97,34.75c0-9.57,7.34-17.3,16.38-17.3s16.38,7.73,16.38,17.3-7.34,17.23-16.38,17.23-16.38-7.73-16.38-17.23ZM137.73,34.75c0-5.08-3.77-9.3-8.39-9.3s-8.39,4.32-8.39,9.3,3.83,9.24,8.39,9.24,8.39-4.26,8.39-9.24Z"/><path fill="#141313" d="M156.86,34.68l-11.89-16.35h9.86l6.95,9.53,6.98-9.53h9.86l-11.89,16.35,11.99,16.45h-9.86l-7.08-9.7-7.04,9.7h-9.86l11.99-16.45Z"/><path fill="#FF8D27" d="M198.15,19.21c2.01-1.04,4.28-1.57,6.81-1.57,2.89,0,5.53.71,7.92,2.14,2.39,1.43,4.27,3.42,5.63,5.99,1.36,2.57,2.05,5.52,2.05,8.85s-.68,6.31-2.05,8.94c-1.37,2.63-3.24,4.68-5.63,6.14-2.39,1.47-5.03,2.2-7.92,2.2-2.53,0-4.78-.51-6.75-1.54-1.97-1.02-3.57-2.3-4.82-3.82v20.6h-6.87V18.19h6.87v4.88c1.16-1.53,2.75-2.81,4.76-3.85ZM212.15,28.7c-.94-1.67-2.19-2.93-3.73-3.79-1.55-.86-3.2-1.29-4.97-1.29s-3.36.44-4.91,1.32c-1.55.88-2.79,2.17-3.73,3.85s-1.42,3.67-1.42,5.96.47,4.29,1.42,5.99c.94,1.71,2.19,3,3.73,3.89,1.54.88,3.18,1.32,4.91,1.32s3.42-.45,4.97-1.35c1.54-.9,2.79-2.22,3.73-3.95.94-1.73,1.42-3.73,1.42-6.02s-.47-4.27-1.42-5.93Z"/><path fill="#FF8D27" d="M230.07,49.78c-2.53-1.42-4.52-3.43-5.96-6.02s-2.17-5.59-2.17-9,.74-6.36,2.23-8.97c1.48-2.61,3.51-4.62,6.08-6.02,2.57-1.4,5.44-2.11,8.61-2.11s6.04.7,8.61,2.11c2.57,1.41,4.6,3.41,6.08,6.02,1.48,2.61,2.23,5.6,2.23,8.97s-.76,6.36-2.29,8.97c-1.53,2.61-3.6,4.63-6.23,6.05-2.63,1.43-5.53,2.14-8.7,2.14s-5.96-.71-8.49-2.14ZM243.53,44.69c1.54-.84,2.8-2.11,3.76-3.79.96-1.69,1.45-3.73,1.45-6.14s-.46-4.45-1.39-6.11c-.92-1.67-2.15-2.92-3.67-3.76-1.53-.84-3.17-1.26-4.94-1.26s-3.4.42-4.91,1.26-2.7,2.1-3.58,3.76c-.88,1.67-1.33,3.7-1.33,6.11,0,3.57.91,6.33,2.74,8.28,1.83,1.95,4.13,2.92,6.9,2.92,1.77,0,3.42-.42,4.97-1.26Z"/><path fill="#FF8D27" d="M264.43,50.5c-2.07-.94-3.7-2.23-4.91-3.85-1.2-1.63-1.85-3.44-1.93-5.45h7.11c.12,1.41.79,2.58,2.02,3.52,1.22.94,2.76,1.42,4.61,1.42s3.42-.37,4.49-1.11c1.06-.74,1.6-1.7,1.6-2.86,0-1.24-.59-2.17-1.78-2.77-1.18-.6-3.06-1.26-5.63-1.99-2.49-.68-4.52-1.34-6.08-1.99-1.57-.64-2.92-1.63-4.07-2.95-1.14-1.32-1.72-3.07-1.72-5.24,0-1.77.52-3.38,1.57-4.85,1.04-1.47,2.54-2.62,4.49-3.46,1.95-.84,4.19-1.26,6.72-1.26,3.77,0,6.82.95,9.12,2.86,2.31,1.91,3.54,4.51,3.7,7.8h-6.87c-.12-1.48-.72-2.67-1.81-3.55-1.08-.88-2.55-1.32-4.4-1.32s-3.19.34-4.16,1.02c-.96.68-1.45,1.59-1.45,2.71,0,.88.32,1.63.96,2.23.64.6,1.42,1.08,2.35,1.42.92.34,2.29.77,4.1,1.29,2.41.64,4.39,1.29,5.93,1.96,1.54.66,2.88,1.64,4,2.92,1.12,1.29,1.71,2.99,1.75,5.12,0,1.89-.52,3.57-1.57,5.06-1.04,1.49-2.52,2.65-4.43,3.49-1.91.84-4.15,1.26-6.72,1.26s-4.95-.47-7.02-1.42Z"/>'
		. '</svg>';
}

function dox_pos_icon( $name, $css = '' ) {
	$paths = array(
		'palette'  => '<circle cx="13.5" cy="6.5" r=".9"/><circle cx="17.5" cy="10.5" r=".9"/><circle cx="8.5" cy="7.5" r=".9"/><circle cx="6.5" cy="12.5" r=".9"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.9 0 1.6-.7 1.6-1.6 0-.4-.2-.8-.4-1.1-.3-.3-.4-.7-.4-1.1 0-.9.7-1.6 1.6-1.6H16c3.3 0 6-2.7 6-6 0-4.9-4.5-8.6-10-8.6z"/>',
		'screen'   => '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/>',
		'bag'      => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
		'clock'    => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
		'truck'    => '<path d="M14 18V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v11a1 1 0 0 0 1 1h2"/><path d="M15 18H9"/><path d="M19 18h2a1 1 0 0 0 1-1v-3.65a1 1 0 0 0-.22-.62l-3.48-4.35A1 1 0 0 0 17.52 8H14"/><circle cx="17" cy="18" r="2"/><circle cx="7" cy="18" r="2"/>',
		'external' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
		'plus'     => '<path d="M5 12h14"/><path d="M12 5v14"/>',
		'trash'    => '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/>',
		'grip'     => '<circle cx="9" cy="6" r="1"/><circle cx="15" cy="6" r="1"/><circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="9" cy="18" r="1"/><circle cx="15" cy="18" r="1"/>',
		'check'    => '<path d="M20 6 9 17l-5-5"/>',
		'x'        => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
		'image'    => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/>',
		'users'    => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
		'info'     => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
		'undo'     => '<path d="M3 7v6h6"/><path d="M21 17a9 9 0 0 0-9-9 9 9 0 0 0-6 2.3L3 13"/>',
		'link'     => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
		'chat'     => '<path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.6 8.6 0 0 1-3.8-.9L3 21l1.9-5.2A8.4 8.4 0 0 1 3 11.5a8.4 8.4 0 0 1 9-8.4 8.4 8.4 0 0 1 9 8.4z"/>',
		'alert'    => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
		'pin'      => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/>',
		'coins'    => '<circle cx="8" cy="8" r="6"/><path d="M18.09 10.37A6 6 0 1 1 10.34 18"/><path d="M7 6h1v4"/><path d="m16.71 13.88.7.71-2.82 2.82"/>',
		'tag'      => '<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r="1"/>',
		'camera'   => '<path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3z"/><circle cx="12" cy="13" r="3"/>',
		'sparkle'  => '<path d="M12 3l1.9 5.6 5.6 1.9-5.6 1.9L12 18l-1.9-5.6L4.5 10.5l5.6-1.9z"/><path d="M19 2v4"/><path d="M17 4h4"/><path d="M5 18v3"/><path d="M3.5 19.5h3"/>',
		'mail'     => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
		'globe'    => '<circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/>',
	);
	if ( ! isset( $paths[ $name ] ) ) {
		return '';
	}
	return '<svg class="dp-i' . ( $css ? ' ' . esc_attr( $css ) : '' ) . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
}

add_action( 'admin_enqueue_scripts', 'dox_pos_admin_assets' );
function dox_pos_admin_assets( $hook ) {
	if ( ! preg_match( '/_page_dox-pos$/', (string) $hook ) ) { // woocommerce_page_dox-pos o dox-plugins_page_dox-pos, según de qué menú cuelgue.
		return;
	}
	wp_enqueue_media();
	if ( dox_pos_fonts_on() ) { // Con el ajuste apagado, ni la caja ni esta página piden nada a Google.
		wp_enqueue_style( 'dox-pos-inter', 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap', array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- La hoja de Google lleva su propia versión.
		wp_enqueue_style( 'dox-pos-fonts', dox_pos_fonts_url(), array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Igual.
	}
	$ver = DOX_POS_VERSION . '.' . (int) filemtime( DOX_POS_PATH . 'assets/css/ajustes.css' ) . (int) filemtime( DOX_POS_PATH . 'assets/js/ajustes.js' ); // Con la fecha: un cambio nunca se queda en la caché.
	wp_enqueue_style( 'dox-pos-ajustes', DOX_POS_URL . 'assets/css/ajustes.css', array(), $ver );
	wp_enqueue_script( 'dox-pos-ajustes', DOX_POS_URL . 'assets/js/ajustes.js', array( 'jquery' ), $ver, true );
	// El editor básico del ticket: su vista previa con el mismo ticket.js que imprime el Mostrador.
	dox_pos_counter_register_ticket();
	wp_enqueue_script( 'dox-pos-ticket-ajustes', DOX_POS_URL . 'assets/js/ticket-ajustes.js', array( 'dox-pos-ticket' ), $ver . (int) filemtime( DOX_POS_PATH . 'assets/js/ticket-ajustes.js' ), true );
	wp_localize_script( 'dox-pos-ticket-ajustes', 'DOX_POS_TICKET', dox_pos_counter_receipt_sample() );

	$home = home_url( '/' );
	wp_localize_script(
		'dox-pos-ajustes',
		'DOX_POS_AJUSTES',
		array(
			'rest'       => esc_url_raw( rest_url( 'dox-pos/v1/' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'adminNonce' => wp_create_nonce( 'dox_pos_admin_rest' ),
			'home'       => $home,
			'homeHost' => preg_replace( '#^https?://#', '', untrailingslashit( $home ) ),
			'slug'     => dox_pos_slug(),
			'posAt'    => dox_pos_has_path() ? '' : preg_replace( '#^https?://#', '', dox_pos_url() ), // Con enlaces simples la dirección no sale de la ruta escrita.
			'carrierPresets' => dox_pos_carrier_presets(),
			'defaults' => array(
				'colors'  => dox_pos_default_colors(),
				'fonts'   => dox_pos_default_fonts(),
				'message' => dox_pos_default_hold_message(),
				'shipMessage' => dox_pos_default_ship_message(),
				'screen'  => __( 'POS', 'dox-pos' ),
				'slug'    => dox_pos_default_slug(),
				'hours'   => 48,
			),
			'localFonts' => wp_list_pluck( dox_pos_local_fonts(), 1 ), // clave => familias del CSS.
			'systemFont' => dox_pos_system_stack(),
			'siteLogo' => dox_pos_site_logo_url(),
			'siteName' => dox_pos_brand_name(),
			'sample'   => array(
				'name'     => __( 'Ana', 'dox-pos' ),
				'products' => __( 'Classic Jacket (M · Black)', 'dox-pos' ),
				'total'    => dox_pos_sample_total(),
				// Un abono de ejemplo, de algo menos de la mitad, y lo que falta.
				'deposit'   => dox_pos_money( round( dox_pos_sample_total( true ) * 0.4, wc_get_price_decimals() ) ),
				'remaining' => dox_pos_money( dox_pos_sample_total( true ) - round( dox_pos_sample_total( true ) * 0.4, wc_get_price_decimals() ) ),
				'link'     => add_query_arg( array( 'pay_for_order' => 'true', 'key' => 'wc_order_ejemplo' ), wc_get_endpoint_url( 'order-pay', 1234, wc_get_checkout_url() ) ),
			),
			'notices'  => dox_pos_settings_notices(),
			'i18n'     => array(
				'carriers' => array( __( 'DHL', 'dox-pos' ), __( 'UPS', 'dox-pos' ), __( 'FedEx', 'dox-pos' ) ),
				'pickLogo'  => __( 'POS logo', 'dox-pos' ),
				'noSiteLogo' => __( 'This theme does not leave its logo where WordPress keeps it, so there is none to use: choose it from the library.', 'dox-pos' ),
				'use'       => __( 'Use this image', 'dox-pos' ),
				'channel'   => __( 'Channel name', 'dox-pos' ),
				'pickup'    => __( 'Pickup', 'dox-pos' ),
				'pickupLong' => __( 'Handed over in person, no shipping', 'dox-pos' ),
				'remove'    => __( 'Remove', 'dox-pos' ),
				'reorder'   => __( 'Drag to reorder, or use the arrow keys', 'dox-pos' ),
				'checking'  => __( 'Checking…', 'dox-pos' ),
				'carrierName' => __( 'Carrier', 'dox-pos' ),
				'carrierUrl' => __( 'Tracking link', 'dox-pos' ),
				'slugOk'    => __( 'Available.', 'dox-pos' ),
				'slugSame'  => __( 'That is the current path.', 'dox-pos' ),
				'fontOk'    => __( 'Google Fonts has it.', 'dox-pos' ),
				'fontBad'   => __( 'Google Fonts does not know that font. Copy the name exactly as it appears on fonts.google.com.', 'dox-pos' ),
				'saving'    => __( 'Saving…', 'dox-pos' ),
				'unsaved'   => __( 'There are unsaved changes.', 'dox-pos' ),
				'close'     => __( 'Close', 'dox-pos' ),
				/* translators: %s: name of the tag being removed */
				'removeTag' => __( 'Remove %s', 'dox-pos' ),
			),
		)
	);
	do_action( 'dox_pos_settings_assets' ); // Los añadidos encolan lo suyo (el Pro, su JS del asistente).
}

/**
 * La página.
 */
function dox_pos_settings_page() {
	$brand    = dox_pos_brand();
	$colors   = dox_pos_colors();
	$defaults = dox_pos_default_colors();
	$fonts    = dox_pos_fonts();
	$screen   = dox_pos_screen();
	$sales    = dox_pos_sales();
	$channels = dox_pos_channels();
	$payments = dox_pos_builtin_payments();
	$customs  = dox_pos_custom_payments();
	$gateways = dox_pos_store_gateways();
	$active   = dox_pos_payment_methods();
	$default  = dox_pos_default_payment();
	$logo     = dox_pos_logo_url();
	$slug     = dox_pos_slug();
	$carriers = dox_pos_carriers();
	$access   = dox_pos_users_with_access( 6 );
	$country  = dox_pos_country();
	$states   = function_exists( 'WC' ) ? (array) WC()->countries->get_states( $country ) : array();
	$cname    = function_exists( 'WC' ) && isset( WC()->countries->countries[ $country ] ) ? WC()->countries->countries[ $country ] : $country;
	$zones    = class_exists( 'WC_Shipping_Zones' ) ? count( WC_Shipping_Zones::get_zones() ) : 0;
	$host     = preg_replace( '#^https?://#', '', untrailingslashit( home_url( '/' ) ) );
	$pos_at   = preg_replace( '#^https?://#', '', dox_pos_url() ); // La dirección de verdad, también con los enlaces permanentes en "Simple".
	$products = dox_pos_products_settings();
	$praw     = (array) get_option( 'dox_pos_products', array() ); // Lo guardado tal cual: vacío = automático.
	$attrs    = dox_pos_attribute_taxonomies();
	$heic     = class_exists( 'Imagick' ) && in_array( 'HEIC', (array) Imagick::queryFormats( 'HEIC' ), true );
	// Cada pestaña: título, icono y qué vista previa enseña. Los añadidos (el Pro) meten las suyas por el filtro.
	$base     = array(
		'marca'     => array( __( 'Brand', 'dox-pos' ), 'palette', 'caja' ),
		'pantalla'  => array( __( 'Screen', 'dox-pos' ), 'screen', 'caja' ),
		'ventas'    => array( __( 'Sales', 'dox-pos' ), 'bag', 'caja' ),
		'apartados' => array( __( 'Layaways', 'dox-pos' ), 'clock', 'whatsapp' ),
		'envios'    => array( __( 'Shipments', 'dox-pos' ), 'truck', 'envio' ),
		'productos' => array( __( 'Products', 'dox-pos' ), 'tag', 'producto' ),
	);
	if ( ! dox_pos_pro_active() ) { // Quien ya tiene el Pro no ve esta pestaña.
		$base['pro'] = array( __( 'Pro', 'dox-pos' ), 'sparkle', 'caja' );
	}
	$tabs     = apply_filters( 'dox_pos_settings_tabs', $base );
	$skufmt   = array(
		'codes' => array( __( 'Like the store: parent + size + color', 'dox-pos' ), __( 'Two digits for the first option and two for the second, learned from the products that already exist (PR83 + 01 + 13 = PR830113). With no second option, a 0.', 'dox-pos' ) ),
		'slugs' => array( __( 'Parent, size and color with hyphens', 'dox-pos' ), __( 'PR83-m-black. Easy to read at a glance; longer.', 'dox-pos' ) ),
		'none'  => array( __( 'No SKU on the variations', 'dox-pos' ), __( 'Only the product carries a SKU; the variations carry none.', 'dox-pos' ) ),
	);
	$labels   = array(
		'bg'      => __( 'Background', 'dox-pos' ),
		'bar'     => __( 'Bar', 'dox-pos' ),
		'primary' => __( 'Primary', 'dox-pos' ),
		'soft'    => __( 'Soft', 'dox-pos' ),
		'ink'     => __( 'Text', 'dox-pos' ),
	);
	$hints    = array(
		'bg'      => __( 'The whole screen', 'dox-pos' ),
		'bar'     => __( 'Logo and tabs', 'dox-pos' ),
		'primary' => __( 'Buttons and selection', 'dox-pos' ),
		'soft'    => __( 'Tags and bubble', 'dox-pos' ),
		'ink'     => __( 'The lettering', 'dox-pos' ),
	);
	$kses_a   = array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ), 'code' => array(), 'b' => array() );
	?>
	<div class="dp-app" id="dp-app">
		<header class="dp-head">
			<div class="dp-head-row">
				<div class="dp-brandmark">
					<h1 class="dp-title"><?php echo wp_kses( dox_pos_wordmark_svg(), dox_pos_svg_tags() ); ?> <span class="dp-pill"><?php echo esc_html( DOX_POS_VERSION ); ?></span></h1>
					<a class="dp-help" href="<?php echo esc_url( dox_pos_help_url() ); ?>" target="_blank" rel="noopener"><?php echo wp_kses( dox_pos_icon( 'info' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Help', 'dox-pos' ); ?></span></a>
				</div>
				<div class="dp-head-actions">
					<a class="dp-btn dp-btn-ghost dp-urlchip" href="<?php echo esc_url( dox_pos_url() ); ?>" target="_blank" rel="noopener"><?php echo wp_kses( dox_pos_icon( 'external' ), dox_pos_svg_tags() ); ?><span><?php echo esc_html( untrailingslashit( $pos_at ) ); ?></span></a>
					<button type="button" class="dp-btn dp-btn-ghost dp-discard" id="dp-discard"><?php echo wp_kses( dox_pos_icon( 'undo' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Discard', 'dox-pos' ); ?></button>
					<button type="submit" form="dp-form" class="dp-btn dp-btn-primary" id="dp-save"><span class="dp-dot" aria-hidden="true"></span><span class="dp-save-text"><?php esc_html_e( 'Save changes', 'dox-pos' ); ?></span></button>
				</div>
			</div>
			<nav class="dp-tabbar" role="tablist" aria-label="<?php esc_attr_e( 'Settings sections', 'dox-pos' ); ?>">
				<?php foreach ( $tabs as $id => $t ) : ?>
				<button type="button" role="tab" class="dp-tab-btn" id="dp-tab-<?php echo esc_attr( $id ); ?>" data-tab="<?php echo esc_attr( $id ); ?>" data-view="<?php echo esc_attr( $t[2] ?? 'caja' ); ?>" aria-selected="false" aria-controls="dp-panel-<?php echo esc_attr( $id ); ?>" tabindex="-1"><?php echo wp_kses( dox_pos_icon( $t[1] ), dox_pos_svg_tags() ); ?><span><?php echo esc_html( $t[0] ); ?></span></button>
				<?php endforeach; ?>
				<i class="dp-ind" aria-hidden="true"></i>
			</nav>
		</header>
		<div class="dp-foreign"><hr class="wp-header-end" hidden></div>

		<div class="dp-toasts" id="dp-toasts" aria-live="polite"></div>

		<?php echo wp_kses( dox_pos_international_notice_html( 'settings' ), dox_pos_international_notice_tags() ); // Polylang, WPML o varias monedas sin el Pro: se avisa una vez. ?>

		<div class="dp-body">
			<form method="post" action="options.php" class="dp-form" id="dp-form" novalidate>
				<?php settings_fields( 'dox_pos' ); ?>

				<!-- ===================== Marca ===================== -->
				<section class="dp-panel" id="dp-panel-marca" data-panel="marca" role="tabpanel" aria-labelledby="dp-tab-marca" hidden>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Identity', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'What whoever opens the register sees: the name in the browser tab and on the sign-in screen, and the logo on the bar.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-field">
							<label class="dp-label" for="dp-name"><?php esc_html_e( 'Brand name', 'dox-pos' ); ?></label>
							<input type="text" id="dp-name" name="dox_pos_brand[name]" value="<?php echo esc_attr( $brand['name'] ?? '' ); ?>" class="dp-input" placeholder="<?php echo esc_attr( dox_pos_brand_name() ); ?>" autocomplete="off">
							<p class="dp-hint"><?php esc_html_e( 'Empty: the site name, without the tagline.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-field">
							<span class="dp-label" id="dp-logo-label"><?php esc_html_e( 'Logo', 'dox-pos' ); ?></span>
							<div class="dp-logo" role="group" aria-labelledby="dp-logo-label">
								<div class="dp-logo-tile" id="dp-logo-tile">
									<img id="dp-logo-img" src="<?php echo esc_url( $logo ); ?>" alt="" <?php echo $logo ? '' : 'hidden'; ?>>
									<span class="dp-logo-empty" id="dp-logo-empty" <?php echo $logo ? 'hidden' : ''; ?>><?php echo wp_kses( dox_pos_icon( 'image' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'No logo: the name shows', 'dox-pos' ); ?></span>
								</div>
								<div class="dp-logo-actions">
									<input type="hidden" id="dox_pos_logo" name="dox_pos_logo" value="<?php echo esc_attr( get_option( 'dox_pos_logo', '' ) ); ?>">
									<button type="button" class="dp-btn dp-btn-soft" id="dp-logo-pick"><?php echo wp_kses( dox_pos_icon( 'image' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Choose from the library', 'dox-pos' ); ?></button>
									<button type="button" class="dp-btn dp-btn-link" id="dp-logo-clear"><?php esc_html_e( 'Use the site\'s one', 'dox-pos' ); ?></button>
									<p class="dp-hint"><?php esc_html_e( 'It sits on the bar: if the bar is dark, a light version works better. Empty: the site\'s logo, wherever the theme keeps it.', 'dox-pos' ); ?></p>
								</div>
							</div>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Colors', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Four colors dress the whole register; the border and background shades, and the tint of what is chosen, come from them. The text on the bar and on the buttons is decided on its own, from how dark the background is.', 'dox-pos' ); ?></p>
							<button type="button" class="dp-btn dp-btn-link dp-card-action" id="dp-colors-reset" disabled><?php echo wp_kses( dox_pos_icon( 'undo' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Back to the site\'s colors', 'dox-pos' ); ?></button>
						</div>
						<div class="dp-swatches">
							<?php foreach ( $labels as $k => $label ) : ?>
							<?php // El suave ya no pinta nada en la caja (los tintes salen del principal): no se enseña, pero se conserva lo guardado. ?>
							<div class="dp-swatch" data-key="<?php echo esc_attr( $k ); ?>" data-default="<?php echo esc_attr( $defaults[ $k ] ); ?>" style="--sw:<?php echo esc_attr( $colors[ $k ] ); ?>"<?php echo 'soft' === $k ? ' hidden' : ''; ?>>
								<label class="dp-swatch-well" for="dp-pick-<?php echo esc_attr( $k ); ?>">
									<input type="color" id="dp-pick-<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $colors[ $k ] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: colour name */ __( 'Pick the color: %s', 'dox-pos' ), $label ) ); ?>">
								</label>
								<div class="dp-swatch-meta">
									<label class="dp-swatch-name" for="dp-color-<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $label ); ?></label>
									<input type="text" id="dp-color-<?php echo esc_attr( $k ); ?>" class="dp-input dp-hex" name="dox_pos_brand[colors][<?php echo esc_attr( $k ); ?>]" value="<?php echo esc_attr( $colors[ $k ] ); ?>" maxlength="7" spellcheck="false" autocomplete="off">
									<span class="dp-swatch-hint"><?php echo esc_html( $hints[ $k ] ); ?></span>
								</div>
							</div>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Appearance', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Light or dark. Dark is easier on the eyes at night and in dim stores; it is made from your colors. "Like the device" follows the dark mode of each phone or computer.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-seg" role="radiogroup" aria-label="<?php esc_attr_e( 'Appearance', 'dox-pos' ); ?>">
							<?php foreach ( array( 'light' => __( 'Light', 'dox-pos' ), 'dark' => __( 'Dark', 'dox-pos' ), 'auto' => __( 'Like the device', 'dox-pos' ) ) as $dox_pos_k => $dox_pos_l ) : ?>
								<label><input type="radio" name="dox_pos_brand[appearance]" value="<?php echo esc_attr( $dox_pos_k ); ?>" <?php checked( dox_pos_appearance(), $dox_pos_k ); ?>><span><?php echo esc_html( $dox_pos_l ); ?></span></label>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Fonts', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Two fonts for the register: one for the interface and one for the totals and the headings. Off, it uses what the phone or the computer already has and nothing leaves the site; you only choose the one for the totals. On, they are downloaded from Google Fonts when the register opens, so the browser of whoever uses it connects to Google (fonts.googleapis.com and fonts.gstatic.com), this page asks Google whether a font name you type exists, and the one you picked below stays as the backup if Google does not answer.', 'dox-pos' ); ?></p>
						</div>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_brand[fonts_google]" value="1" <?php checked( dox_pos_fonts_on() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Load the fonts from Google Fonts', 'dox-pos' ); ?></b><span><?php esc_html_e( 'On, the browser of whoever opens the register downloads the two fonts from Google.', 'dox-pos' ); ?></span></span></label>
						<div class="dp-mt dp-field dp-field-short" id="dp-fonts-local" <?php echo dox_pos_fonts_on() ? 'hidden' : ''; ?>>
							<label class="dp-label" for="dp-font-local"><?php esc_html_e( 'Totals and headings', 'dox-pos' ); ?></label>
							<select id="dp-font-local" name="dox_pos_brand[font_local]" class="dp-input">
								<?php foreach ( dox_pos_local_fonts() as $key => $f ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( dox_pos_local_font(), $key ); ?>><?php echo esc_html( $f[0] ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="dp-hint"><?php esc_html_e( 'The figures of the Dashboard, the total of the sale and the headings. They are all installed already, on any phone and any computer: nothing is downloaded and nothing is requested from outside.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-mt" id="dp-fonts-google" <?php echo dox_pos_fonts_on() ? '' : 'hidden'; ?>>
						<div class="dp-grid-2">
							<div class="dp-field">
								<label class="dp-label" for="dp-font-ui"><?php esc_html_e( 'Interface', 'dox-pos' ); ?></label>
								<input type="text" id="dp-font-ui" name="dox_pos_brand[font_ui]" value="<?php echo esc_attr( $brand['font_ui'] ?? '' ); ?>" class="dp-input" placeholder="<?php echo esc_attr( dox_pos_default_fonts()['ui'] ); ?>" list="dp-font-list" autocomplete="off">
								<p class="dp-status" aria-live="polite"></p>
								<p class="dp-hint"><?php echo esc_html( sprintf( /* translators: %s: default font */ __( 'Empty: %s.', 'dox-pos' ), dox_pos_default_fonts()['ui'] ) ); ?></p>
							</div>
							<div class="dp-field">
								<label class="dp-label" for="dp-font-serif"><?php esc_html_e( 'Totals and headings', 'dox-pos' ); ?></label>
								<input type="text" id="dp-font-serif" name="dox_pos_brand[font_serif]" value="<?php echo esc_attr( $brand['font_serif'] ?? '' ); ?>" class="dp-input" placeholder="<?php echo esc_attr( dox_pos_default_fonts()['serif'] ); ?>" list="dp-font-list" autocomplete="off">
								<p class="dp-status" aria-live="polite"></p>
								<p class="dp-hint"><?php echo esc_html( sprintf( /* translators: %s: default font */ __( 'Empty: %s.', 'dox-pos' ), dox_pos_default_fonts()['serif'] ) ); ?></p>
							</div>
						</div>
						<datalist id="dp-font-list">
							<?php foreach ( dox_pos_font_suggestions() as $f ) : ?>
							<option value="<?php echo esc_attr( $f ); ?>"></option>
							<?php endforeach; ?>
						</datalist>
						</div>
					</div>
				</section>

				<!-- ===================== Pantalla ===================== -->
				<section class="dp-panel" id="dp-panel-pantalla" data-panel="pantalla" role="tabpanel" aria-labelledby="dp-tab-pantalla" hidden>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Name and address', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'What the screen is called and at what address it opens. The address can be changed; if you change it, tell whoever has it saved on their phone.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-field">
							<label class="dp-label" for="dp-screen"><?php esc_html_e( 'Screen name', 'dox-pos' ); ?></label>
							<input type="text" id="dp-screen" name="dox_pos_screen[name]" value="<?php echo esc_attr( $screen['name'] ?? '' ); ?>" class="dp-input" placeholder="<?php esc_attr_e( 'POS', 'dox-pos' ); ?>" autocomplete="off">
							<p class="dp-hint"><?php esc_html_e( 'The word next to the logo and in the tab title. Empty: POS.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-field">
							<label class="dp-label" for="dp-slug"><?php esc_html_e( 'POS address', 'dox-pos' ); ?></label>
							<div class="dp-urlfield">
								<span class="dp-urlfield-pre"><?php echo esc_html( $host ); ?>/</span>
								<input type="text" id="dp-slug" name="dox_pos_screen[slug]" value="<?php echo esc_attr( $slug ); ?>" class="dp-input" spellcheck="false" autocomplete="off" autocapitalize="off" pattern="[a-z0-9-]+">
								<span class="dp-urlfield-post">/</span>
							</div>
							<p class="dp-status" id="dp-slug-status" aria-live="polite"></p>
							<p class="dp-hint"><?php esc_html_e( 'Only letters, numbers and hyphens. It is checked right away that no other page uses it; the change applies when you save.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-callout">
							<?php echo wp_kses( dox_pos_icon( 'link' ), dox_pos_svg_tags() ); ?>
							<div>
								<b><?php esc_html_e( 'Right now the register is at', 'dox-pos' ); ?> <a href="<?php echo esc_url( dox_pos_url() ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $pos_at ); ?></a></b>
								<span><?php esc_html_e( 'On a phone: open it in the browser and choose "Add to Home Screen". It looks like an app.', 'dox-pos' ); ?></span>
							</div>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Who signs in', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Administrators, shop managers and users with the "Cashier" role can sign in. Someone who only has the Cashier role never sees the WordPress dashboard: they sign in and go straight to the register.', 'dox-pos' ); ?></p>
							<a class="dp-btn dp-btn-soft dp-card-action" href="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>"><?php echo wp_kses( dox_pos_icon( 'plus' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'New user', 'dox-pos' ); ?></a>
						</div>
						<ul class="dp-people">
							<?php foreach ( $access['users'] as $u ) : ?>
							<li><span class="dp-avatar" aria-hidden="true"><?php echo esc_html( $u['initials'] ); ?></span><span class="dp-person"><b><?php echo esc_html( $u['name'] ); ?></b><i><?php echo esc_html( $u['role'] ); ?></i></span></li>
							<?php endforeach; ?>
						</ul>
						<?php if ( $access['total'] > count( $access['users'] ) ) : ?>
						<p class="dp-hint"><a href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>"><?php echo esc_html( sprintf( /* translators: %d: number of users */ _n( 'See the %d remaining user', 'See the %d remaining users', $access['total'], 'dox-pos' ), $access['total'] ) ); ?></a></p>
						<?php endif; ?>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'If you delete the plugin', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Deleting the plugin from Plugins leaves everything as it is: your brand, your colors, the address of the register, the channels, the payment methods, the carriers, your messages and the Cashier role stay, so installing it again picks up where you left off. Orders, stock, the stock entries and the ledger are never touched either way. WordPress asks nothing while it deletes, so if you would rather it take your settings with it, say so here beforehand.', 'dox-pos' ); ?></p>
						</div>
						<input type="hidden" name="dox_pos_delete_data" value="0">
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_delete_data" value="1" <?php checked( dox_pos_delete_data() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Also delete my settings when the plugin is deleted', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Off: deleting the plugin keeps everything. On: the settings, the Cashier role and the demo orders go with it, and that cannot be undone.', 'dox-pos' ); ?></span></span></label>
						<?php if ( dox_pos_delete_data() ) : ?>
						<div class="dp-callout">
							<?php echo wp_kses( dox_pos_icon( 'alert' ), dox_pos_svg_tags() ); ?>
							<div>
								<b><?php esc_html_e( 'Deleting the plugin will now erase your settings', 'dox-pos' ); ?></b>
								<span><?php esc_html_e( 'It says so next to the plugin in the plugins list too, so nobody deletes it by mistake. Your orders, your stock and the ledger are still kept.', 'dox-pos' ); ?></span>
							</div>
						</div>
						<?php endif; ?>
					</div>
				</section>

				<!-- ===================== Ventas ===================== -->
				<section class="dp-panel" id="dp-panel-ventas" data-panel="ventas" role="tabpanel" aria-labelledby="dp-tab-ventas" hidden>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Where the sale comes in', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The first one is selected by default. "Pickup" channels do not ask for a city or for shipping. Drag to reorder.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-rows" id="dp-canales">
							<?php foreach ( $channels as $i => $ch ) : ?>
							<div class="dp-row">
								<button type="button" class="dp-grip" aria-label="<?php esc_attr_e( 'Drag to reorder, or use the arrow keys', 'dox-pos' ); ?>"><?php echo wp_kses( dox_pos_icon( 'grip' ), dox_pos_svg_tags() ); ?></button>
								<input type="text" name="dox_pos_sales[channels][<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $ch['name'] ); ?>" class="dp-input" placeholder="<?php esc_attr_e( 'Channel name', 'dox-pos' ); ?>" aria-label="<?php esc_attr_e( 'Channel name', 'dox-pos' ); ?>">
								<label class="dp-switch" title="<?php esc_attr_e( 'Handed over in person, no shipping', 'dox-pos' ); ?>"><input type="checkbox" role="switch" name="dox_pos_sales[channels][<?php echo (int) $i; ?>][pickup]" value="1" <?php checked( $ch['pickup'] ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-switch-text"><?php esc_html_e( 'Pickup', 'dox-pos' ); ?></span></label>
								<button type="button" class="dp-iconbtn dp-quitar" aria-label="<?php esc_attr_e( 'Remove', 'dox-pos' ); ?>"><?php echo wp_kses( dox_pos_icon( 'trash' ), dox_pos_svg_tags() ); ?></button>
							</div>
							<?php endforeach; ?>
						</div>
						<button type="button" class="dp-btn dp-btn-soft" id="dp-canal-add"><?php echo wp_kses( dox_pos_icon( 'plus' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Add channel', 'dox-pos' ); ?></button>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Messages to the customer', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The layaway message, the shipping notice and the "write to them" buttons open with the text already written. Where WhatsApp is the norm they open in WhatsApp; where it is not (the United States, Canada, Australia...), in the phone\'s Messages app, as a text message. It is set from the store country; change it if your customers are elsewhere.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-pays" id="dp-messaging">
							<?php
							$msg_opts = array(
								'whatsapp' => array( 'WhatsApp', __( 'Links that open WhatsApp with the number and the message in them. The customer field says "WhatsApp".', 'dox-pos' ) ),
								'sms'      => array( __( 'Text message (SMS)', 'dox-pos' ), __( 'The phone\'s Messages app opens with the text written. The customer field says "Phone".', 'dox-pos' ) ),
							);
							foreach ( $msg_opts as $key => $t ) :
								?>
							<label class="dp-pay dp-radio">
								<input type="radio" name="dox_pos_sales[messaging]" value="<?php echo esc_attr( $key ); ?>" <?php checked( dox_pos_messaging(), $key ); ?>>
								<span class="dp-radio-ui" aria-hidden="true"></span>
								<span class="dp-pay-main"><b><?php echo esc_html( $t[0] ); ?></b><span class="dp-hint"><?php echo esc_html( $t[1] ); ?></span></span>
							</label>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Payment methods', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Turn off the ones you do not use and name them however you want. The one marked "default" comes selected when the register opens.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-pays" id="dp-pagos">
							<?php foreach ( $payments as $key => $m ) : ?>
							<div class="dp-pay<?php echo isset( $active[ $key ] ) ? '' : ' off'; ?>" data-key="<?php echo esc_attr( $key ); ?>">
								<label class="dp-switch"><input type="checkbox" role="switch" name="dox_pos_sales[payments][<?php echo esc_attr( $key ); ?>][on]" value="1" <?php checked( isset( $active[ $key ] ) ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $m['title'] ); ?></span></label>
								<div class="dp-pay-main">
									<input type="text" name="dox_pos_sales[payments][<?php echo esc_attr( $key ); ?>][title]" value="<?php echo esc_attr( $active[ $key ]['title'] ?? ( $sales['payments'][ $key ]['title'] ?? $m['title'] ) ); ?>" class="dp-input" placeholder="<?php echo esc_attr( $m['title'] ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: payment method */ __( 'Name of %s', 'dox-pos' ), $m['title'] ) ); ?>">
									<span class="dp-hint"><?php echo $m['paid'] ? esc_html__( 'It is marked as paid when recorded.', 'dox-pos' ) : esc_html__( 'It stays "to ship" and is collected on delivery.', 'dox-pos' ); ?></span>
								</div>
								<label class="dp-def"><input type="radio" name="dox_pos_sales[default_payment]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $default, $key ); ?> <?php disabled( ! isset( $active[ $key ] ) ); ?>><span class="dp-def-on"><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Default', 'dox-pos' ); ?></span><span class="dp-def-off"><?php esc_html_e( 'Make default', 'dox-pos' ); ?></span></label>
							</div>
							<?php endforeach; ?>
							<?php foreach ( $customs as $i => $m ) : ?>
								<?php dox_pos_custom_payment_row( $i, $m, $default ); ?>
							<?php endforeach; ?>
						</div>
						<button type="button" class="dp-btn dp-btn-soft" id="dp-pago-add"><?php echo wp_kses( dox_pos_icon( 'plus' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Add payment method', 'dox-pos' ); ?></button>
						<template id="dp-pago-tpl"><?php dox_pos_custom_payment_row( '__i__', array( 'key' => '', 'title' => '', 'on' => true, 'gateway' => '' ), '-' ); ?></template>
						<?php
						if ( $gateways ) :
							// Las que ya tiene (por la pasarela o por el mismo nombre) salen escondidas; el JS las vuelve a enseñar si se quitan.
							$taken = array();
							foreach ( $customs as $m ) {
								$taken[] = $m['gateway'];
								$taken[] = strtolower( $m['title'] );
							}
							foreach ( $payments as $key => $m ) {
								$taken[] = strtolower( $active[ $key ]['title'] ?? ( $sales['payments'][ $key ]['title'] ?? $m['title'] ) );
							}
							$left = array_filter( $gateways, fn( $title, $id ) => ! in_array( $id, $taken, true ) && ! in_array( strtolower( $title ), $taken, true ), ARRAY_FILTER_USE_BOTH );
							?>
						<div class="dp-pay-suggest" id="dp-pago-tienda"<?php echo $left ? '' : ' hidden'; ?>>
							<span class="dp-hint"><?php esc_html_e( 'Also active on your website:', 'dox-pos' ); ?></span>
							<?php foreach ( $gateways as $id => $title ) : ?>
							<button type="button" class="dp-pay-sug" data-gateway="<?php echo esc_attr( $id ); ?>" data-title="<?php echo esc_attr( $title ); ?>"<?php echo isset( $left[ $id ] ) ? '' : ' hidden'; ?>><?php echo wp_kses( dox_pos_icon( 'plus' ), dox_pos_svg_tags() ); ?><?php echo esc_html( $title ); ?></button>
							<?php endforeach; ?>
						</div>
						<?php endif; ?>
					</div>

					<?php if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) : // Sin esto, ninguna venta descuenta y ningún apartado reserva. ?>
					<div class="dp-card">
						<div class="dp-callout">
							<?php echo wp_kses( dox_pos_icon( 'alert' ), dox_pos_svg_tags() ); ?>
							<div>
								<b><?php esc_html_e( 'WooCommerce is not managing stock', 'dox-pos' ); ?></b>
								<span><?php esc_html_e( 'Sales do not lower the stock and layaways do not reserve anything until "Manage stock" is on in WooCommerce > Settings > Products > Inventory.', 'dox-pos' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=products&section=inventory' ) ); ?>"><?php esc_html_e( 'Open that setting', 'dox-pos' ); ?></a></span>
							</div>
						</div>
					</div>
					<?php endif; ?>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Discounts', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'How much discount salespeople and cashiers can give on a sale, in Sell and at the Counter. Whoever manages the shop has no limit.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-field dp-field-short">
							<label class="dp-label" for="dp-discount-max"><?php esc_html_e( 'Maximum discount', 'dox-pos' ); ?></label>
							<div class="dp-unitfield">
								<input type="number" min="0" max="100" step="1" id="dp-discount-max" name="dox_pos_sales[discount_max]" value="<?php echo esc_attr( (string) ( dox_pos_sales()["discount_max"] ?? 100 ) ); ?>" class="dp-input" inputmode="numeric">
								<span class="dp-unit">%</span>
							</div>
							<p class="dp-hint"><?php esc_html_e( '0: they cannot give discounts. 100: no limit.', 'dox-pos' ); ?></p>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Store credit', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Money a customer leaves with the shop to use later: a deposit on a made-to-order piece, or what returned items are worth when the shop does not give money back. It is kept by phone number, it is used as a payment method in Sell and at the Counter, and the Reports tab shows each customer\'s balance and history.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-field dp-field-short">
							<label class="dp-label" for="dp-exchange-fee"><?php esc_html_e( 'Exchange fee', 'dox-pos' ); ?></label>
							<div class="dp-unitfield">
								<input type="number" min="0" max="100" step="0.5" id="dp-exchange-fee" name="dox_pos_sales[exchange_fee]" value="<?php echo esc_attr( (string) dox_pos_exchange_fee() ); ?>" class="dp-input" inputmode="decimal">
								<span class="dp-unit">%</span>
							</div>
							<p class="dp-hint"><?php esc_html_e( 'What the shop keeps when returned items go to store credit. 0: the customer keeps their full value. It can be changed on each return.', 'dox-pos' ); ?></p>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Customer ID / Tax ID', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Ask for a national ID or tax ID on register orders. Dox POS saves it in the same field your website checkout uses, so shipping carriers and invoicing plugins find it automatically.', 'dox-pos' ); ?></p>
						</div>
						<?php
						$dox_pos_tid     = dox_pos_tax_id_settings();
						$dox_pos_tid_det = dox_pos_detect_tax_id_fields();
						$dox_pos_tid_def = dox_pos_default_tax_id_label();
						?>
						<label class="dp-toggle"><input type="checkbox" role="switch" id="dp-tax-id-on" name="dox_pos_sales[tax_id_on]" value="1" <?php checked( $dox_pos_tid['enabled'] ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Ask for customer ID / Tax ID in the register', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Off by default. Turn on if your country, carrier or invoicing system needs it.', 'dox-pos' ); ?></span></span></label>
						<div id="dp-tax-id-ed" style="margin-top:14px;padding-top:14px;border-top:1px solid var(--dp-line)<?php echo $dox_pos_tid['enabled'] ? '' : ';display:none'; ?>">
							<div class="dp-grid-2" style="margin-bottom:12px">
								<div class="dp-field">
									<label class="dp-label" for="dp-tax-id-label"><?php esc_html_e( 'Field label in the register', 'dox-pos' ); ?></label>
									<input type="text" id="dp-tax-id-label" name="dox_pos_sales[tax_id_label]" value="<?php echo esc_attr( (string) ( dox_pos_sales()['tax_id_label'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( $dox_pos_tid_def ); ?>" class="dp-input">
									<p class="dp-hint"><?php echo esc_html( sprintf( /* translators: %s: default label for the store's country */ __( 'Blank uses "%s" for your store’s country.', 'dox-pos' ), $dox_pos_tid_def ) ); ?></p>
								</div>
								<div class="dp-field" style="display:flex;align-items:center">
									<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_sales[tax_id_required]" value="1" <?php checked( $dox_pos_tid['required'] ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Required to record the order', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Off: optional, filled only when needed.', 'dox-pos' ); ?></span></span></label>
								</div>
							</div>
							<details style="margin-top:6px">
								<summary style="cursor:pointer;font-size:13px;color:var(--dp-muted)"><?php esc_html_e( 'Advanced: WooCommerce order field', 'dox-pos' ); ?></summary>
								<div class="dp-field" style="margin-top:10px;max-width:460px">
									<label class="dp-label" for="dp-tax-id-key"><?php esc_html_e( 'Order meta key', 'dox-pos' ); ?></label>
									<select id="dp-tax-id-key" name="dox_pos_sales[tax_id_meta_key]" class="dp-input">
										<?php $dox_pos_tid_auto_show = '' !== $dox_pos_tid['auto_key'] ? $dox_pos_tid['auto_key'] : $dox_pos_tid_det['detected']; ?>
										<option value="" <?php selected( '', $dox_pos_tid['meta_key'] ); ?>><?php echo esc_html( sprintf( /* translators: %s: auto-detected meta key */ __( 'Automatic (%s)', 'dox-pos' ), $dox_pos_tid_auto_show ) ); ?></option>
										<?php foreach ( $dox_pos_tid_det['candidates'] as $dox_pos_ck => $dox_pos_cl ) : ?>
											<option value="<?php echo esc_attr( $dox_pos_ck ); ?>" <?php selected( $dox_pos_ck, $dox_pos_tid['meta_key'] ); ?>><?php echo esc_html( $dox_pos_cl ); ?></option>
										<?php endforeach; ?>
										<?php if ( '' !== $dox_pos_tid['meta_key'] && ! isset( $dox_pos_tid_det['candidates'][ $dox_pos_tid['meta_key'] ] ) ) : ?>
											<option value="<?php echo esc_attr( $dox_pos_tid['meta_key'] ); ?>" selected><?php echo esc_html( $dox_pos_tid['meta_key'] ); ?></option>
										<?php endif; ?>
									</select>
									<p class="dp-hint"><?php esc_html_e( 'Leave on Automatic so register orders save in the exact same field as your online checkout.', 'dox-pos' ); ?></p>
								</div>
							</details>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Orders from the website', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The Orders tab also shows what people buy in the online store, tagged "Website" and with where the customer came from, so you can mark it shipped or delivered from your phone just like a register sale.', 'dox-pos' ); ?></p>
						</div>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_sales[web_orders]" value="1" <?php checked( dox_pos_show_web_orders() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Show website orders in the register', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Tagged "Website", with where the customer came from, next to the register sales.', 'dox-pos' ); ?></span></span></label>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'The dashboard', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Administrators and shop managers get a Dashboard tab in the register: sold today with yesterday next to it, the week and the month against the previous ones, the last fourteen days, what came in by payment method, what is owed, the orders to handle, the best sellers and the stock. Salespeople do not see it and always land on Sell.', 'dox-pos' ); ?></p>
						</div>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_sales[open_panel]" value="1" <?php checked( dox_pos_open_panel() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Open the register on the Dashboard for whoever manages the shop', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Salespeople always land on Sell.', 'dox-pos' ); ?></span></span></label>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Physical store', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'A Counter tab for selling at the till: scan barcodes with a USB or Bluetooth scanner or with the camera, take cash and see the change, card or any other payment, and put a sale on hold to serve the next customer. Each sale is a WooCommerce order, like the ones from Sell. The computer at the till can be set to always open on the Counter.', 'dox-pos' ); ?></p>
						</div>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_sales[counter]" value="1" <?php checked( dox_pos_counter_on() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'I have a physical store: show the Counter tab', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Off, the register stays as it is.', 'dox-pos' ); ?></span></span></label>
						<?php $dox_pos_rc = dox_pos_counter_receipt_settings(); ?>
						<div class="dp-ticket-ed" id="dp-ticket-ed">
							<div class="dp-ticket-campos">
								<h3 class="dp-sub"><?php esc_html_e( 'The receipt', 'dox-pos' ); ?></h3>
								<div class="dp-grid-2">
									<div class="dp-field">
										<label class="dp-label" for="dp-receipt-width"><?php esc_html_e( 'Paper', 'dox-pos' ); ?></label>
										<select id="dp-receipt-width" name="dox_pos_sales[receipt_width]" class="dp-input">
											<option value="80" <?php selected( 80, $dox_pos_rc['width'] ); ?>><?php esc_html_e( '80 mm (the usual one)', 'dox-pos' ); ?></option>
											<option value="58" <?php selected( 58, $dox_pos_rc['width'] ); ?>><?php esc_html_e( '58 mm (small printers)', 'dox-pos' ); ?></option>
										</select>
									</div>
									<div class="dp-field">
										<label class="dp-label" for="dp-receipt-size"><?php esc_html_e( 'Text size', 'dox-pos' ); ?></label>
										<select id="dp-receipt-size" name="dox_pos_sales[receipt_size]" class="dp-input">
											<option value="small" <?php selected( 'small', $dox_pos_rc['size'] ); ?>><?php esc_html_e( 'Small', 'dox-pos' ); ?></option>
											<option value="normal" <?php selected( 'normal', $dox_pos_rc['size'] ); ?>><?php esc_html_e( 'Normal', 'dox-pos' ); ?></option>
											<option value="large" <?php selected( 'large', $dox_pos_rc['size'] ); ?>><?php esc_html_e( 'Large', 'dox-pos' ); ?></option>
										</select>
									</div>
								</div>
								<div class="dp-field">
									<label class="dp-label" for="dp-receipt-header"><?php esc_html_e( 'Top of the receipt', 'dox-pos' ); ?></label>
									<textarea id="dp-receipt-header" name="dox_pos_sales[receipt_header]" class="dp-input" rows="3"><?php echo esc_textarea( $dox_pos_rc['header'] ); ?></textarea>
									<p class="dp-hint"><?php esc_html_e( 'Under the shop name: address, phone, website, tax ID.', 'dox-pos' ); ?></p>
								</div>
								<div class="dp-field">
									<label class="dp-label" for="dp-receipt-footer"><?php esc_html_e( 'Bottom of the receipt', 'dox-pos' ); ?></label>
									<textarea id="dp-receipt-footer" name="dox_pos_sales[receipt_footer]" class="dp-input" rows="2"><?php echo esc_textarea( $dox_pos_rc['footer'] ); ?></textarea>
									<p class="dp-hint"><?php esc_html_e( 'Your returns policy, a thank you, your social media.', 'dox-pos' ); ?></p>
								</div>
								<p class="dp-label"><?php esc_html_e( 'What it shows', 'dox-pos' ); ?></p>
								<div class="dp-ticket-show">
									<label><input type="checkbox" name="dox_pos_sales[receipt_logo]" value="1" <?php checked( '' !== $dox_pos_rc['logo'] || ! dox_pos_logo_url() ); ?>> <?php esc_html_e( 'Logo, in black and white', 'dox-pos' ); ?></label>
									<?php foreach ( dox_pos_counter_receipt_parts() as $dox_pos_k => $dox_pos_l ) : ?>
									<label><input type="checkbox" name="dox_pos_sales[receipt_show][<?php echo esc_attr( $dox_pos_k ); ?>]" value="1" <?php checked( ! empty( $dox_pos_rc['show'][ $dox_pos_k ] ) ); ?>> <?php echo esc_html( $dox_pos_l ); ?></label>
									<?php endforeach; ?>
								</div>
								<p class="dp-hint"><?php esc_html_e( 'The receipt prints from the browser on any printer.', 'dox-pos' ); ?></p>
								<?php do_action( 'dox_pos_receipt_editor_fields', $dox_pos_rc ); // El editor completo del Pro (plantilla, QR, cupón). ?>
							</div>
							<div class="dp-ticket-vista">
								<iframe id="dp-ticket-preview" title="<?php esc_attr_e( 'Receipt preview', 'dox-pos' ); ?>" tabindex="-1"></iframe>
							</div>
						</div>
						<?php if ( ! function_exists( 'dox_pos_pro_receipt_editor' ) ) : // El editor completo es del Pro: aquí solo se cuenta que existe. ?>
						<p class="dp-ticket-pro"><?php echo wp_kses( dox_pos_icon( 'sparkle' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Dox POS Pro adds custom receipt templates, a printed QR code for reviews or social links, and a coupon for the next purchase.', 'dox-pos' ); ?> <a href="<?php echo esc_url( dox_pos_site_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Learn more about Dox POS Pro', 'dox-pos' ); ?></a></span></p>
						<?php endif; ?>
					</div>
				</section>

				<!-- ===================== Apartados ===================== -->
				<section class="dp-panel" id="dp-panel-apartados" data-panel="apartados" role="tabpanel" aria-labelledby="dp-tab-apartados" hidden>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Deadline', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'A layaway keeps the product reserved. If it is not paid within the deadline, it cancels itself and the product goes back to stock. A layaway with deposits does not cancel itself: it shows up as expired on the Dashboard until you extend it or cancel it. Each layaway can have its own deadline: this is the one it starts with.', 'dox-pos' ); ?></p>
						</div>
						<?php $hold_days = 'days' === dox_pos_hold_unit() && 0 === dox_pos_hold_hours() % 24; ?>
						<div class="dp-field dp-field-short">
							<label class="dp-label" for="dox_pos_hold_hours"><?php esc_html_e( 'Held for', 'dox-pos' ); ?></label>
							<div class="dp-unitfield">
								<input type="number" min="1" max="8784" step="1" id="dox_pos_hold_hours" name="dox_pos_hold_hours" value="<?php echo esc_attr( $hold_days ? dox_pos_hold_hours() / 24 : dox_pos_hold_hours() ); ?>" class="dp-input" inputmode="numeric">
								<select class="dp-unit" name="dox_pos_hold_unit" aria-label="<?php esc_attr_e( 'Hours or days', 'dox-pos' ); ?>">
									<option value="hours" <?php selected( ! $hold_days ); ?>><?php esc_html_e( 'hours', 'dox-pos' ); ?></option>
									<option value="days" <?php selected( $hold_days ); ?>><?php esc_html_e( 'days', 'dox-pos' ); ?></option>
								</select>
							</div>
						</div>
						<label class="dp-toggle dp-mt"><input type="checkbox" role="switch" name="dox_pos_hold_never" value="1" <?php checked( (bool) get_option( 'dox_pos_hold_never' ) ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Layaways do not expire', 'dox-pos' ); ?></b><span><?php esc_html_e( 'New layaways start with no deadline. You can still give one a deadline when you put it on layaway.', 'dox-pos' ); ?></span></span></label>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Layaway message', 'dox-pos' ); ?></h2>
							<p><?php echo esc_html( 'sms' === dox_pos_messaging() ? __( 'It opens already written in the phone\'s Messages app when you put something on layaway; you only have to send it. Tap a placeholder to insert it where the cursor is.', 'dox-pos' ) : __( 'It opens already written in WhatsApp when you put something on layaway; you only have to send it. Tap a placeholder to insert it where the cursor is.', 'dox-pos' ) ); ?></p>
							<button type="button" class="dp-btn dp-btn-link dp-card-action" id="dp-message-reset"><?php echo wp_kses( dox_pos_icon( 'undo' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Default message', 'dox-pos' ); ?></button>
						</div>
						<div class="dp-field">
							<label class="dp-label" for="dox_pos_hold_message"><?php esc_html_e( 'Text', 'dox-pos' ); ?></label>
							<div class="dp-chips" id="dp-placeholders" aria-label="<?php esc_attr_e( 'Placeholders', 'dox-pos' ); ?>">
								<?php foreach ( array( 'name', 'items', 'total', 'due', 'deposit', 'remaining', 'hours', 'link', 'store' ) as $p ) : ?>
								<button type="button" class="dp-chip" data-insert="{<?php echo esc_attr( $p ); ?>}">{<?php echo esc_html( $p ); ?>}</button>
								<?php endforeach; ?>
							</div>
							<textarea id="dox_pos_hold_message" name="dox_pos_hold_message" rows="5" class="dp-input dp-textarea"><?php echo esc_textarea( dox_pos_hold_message_template() ); ?></textarea>
							<p class="dp-hint"><?php echo wp_kses( __( '<code>{link}</code> is the order\'s payment link and <code>{store}</code> is the brand name.', 'dox-pos' ), $kses_a ); ?> <?php echo wp_kses( __( '<code>{due}</code> is when that layaway expires, <code>{deposit}</code> what has been paid on it and <code>{remaining}</code> what is left. A line whose placeholder does not apply (no deadline, no deposits) removes itself.', 'dox-pos' ), $kses_a ); ?></p>
						</div>
						<div class="dp-field">
							<label class="dp-label" for="dox_pos_payment_note"><?php esc_html_e( 'How to pay outside the link', 'dox-pos' ); ?></label>
							<textarea id="dox_pos_payment_note" name="dox_pos_payment_note" rows="2" class="dp-input dp-textarea" placeholder="<?php esc_attr_e( 'Or by bank transfer to 000-123456', 'dox-pos' ); ?>"><?php echo esc_textarea( dox_pos_payment_note() ); ?></textarea>
							<p class="dp-hint"><?php esc_html_e( 'It is added at the end of the message, as is. Empty: only the link goes.', 'dox-pos' ); ?></p>
						</div>
					</div>
				</section>

				<!-- ===================== Envíos ===================== -->
				<section class="dp-panel" id="dp-panel-envios" data-panel="envios" role="tabpanel" aria-labelledby="dp-tab-envios" hidden>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Carriers', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'They are suggested when you mark an order as shipped (you can also type another one on the spot). The tracking link goes in the email and in the message to the customer: put {tracking} where the carrier expects the number; if their page does not take it, leave the link to the tracking page and the number goes separately.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-rows dp-carriers" id="dp-carriers">
							<?php foreach ( $carriers as $i => $c ) : ?>
							<div class="dp-carrier dp-row">
								<input type="text" class="dp-input" data-k="name" name="dox_pos_sales[carriers][<?php echo (int) $i; ?>][name]" value="<?php echo esc_attr( $c['name'] ); ?>" placeholder="<?php esc_attr_e( 'Carrier', 'dox-pos' ); ?>" aria-label="<?php esc_attr_e( 'Carrier', 'dox-pos' ); ?>">
								<input type="text" class="dp-input" data-k="url" name="dox_pos_sales[carriers][<?php echo (int) $i; ?>][url]" value="<?php echo esc_attr( $c['url'] ); ?>" placeholder="https://… {tracking}" aria-label="<?php esc_attr_e( 'Tracking link', 'dox-pos' ); ?>" inputmode="url" autocomplete="off">
								<button type="button" class="dp-carrier-x" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: carrier */ __( 'Remove %s', 'dox-pos' ), $c['name'] ) ); ?>"><?php echo wp_kses( dox_pos_icon( 'x' ), dox_pos_svg_tags() ); ?></button>
							</div>
							<?php endforeach; ?>
						</div>
						<div class="dp-carrier-add">
							<select id="dp-carrier-preset" class="dp-input" aria-label="<?php esc_attr_e( 'Add a known carrier', 'dox-pos' ); ?>">
								<option value=""><?php esc_html_e( 'Add a known one…', 'dox-pos' ); ?></option>
								<?php foreach ( dox_pos_carrier_presets() as $key => $p ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $p['name'] ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="button" class="dp-btn dp-btn-ghost" id="dp-carrier-add"><?php esc_html_e( 'Another carrier', 'dox-pos' ); ?></button>
						</div>
						<p class="dp-hint"><?php esc_html_e( 'The known ones are those of the store country. A link with {tracking} opens the tracking with the number already in it; a link without it opens the carrier\'s page and the number goes separately. Any other carrier: its name and, if it has one, its link with {tracking}.', 'dox-pos' ); ?></p>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Notice to the customer', 'dox-pos' ); ?></h2>
							<p><?php echo esc_html( 'sms' === dox_pos_messaging() ? __( 'When you mark an order as shipped, if it has an email address the customer gets one with the carrier, the tracking number and the tracking link, using the store\'s email design and sender. If it has a phone number, the register gets the text message ready.', 'dox-pos' ) : __( 'When you mark an order as shipped, if it has an email address the customer gets one with the carrier, the tracking number and the tracking link, using the store\'s email design and sender. If it has a phone number, the register gets the WhatsApp message ready.', 'dox-pos' ) ); ?></p>
						</div>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_sales[ship_email]" value="1" <?php checked( dox_pos_ship_email_on() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Email the customer when marking as shipped', 'dox-pos' ); ?></b><span><?php esc_html_e( 'The carrier, the tracking number and the link, in the store\'s email design.', 'dox-pos' ); ?></span></span></label>
						<div class="dp-field dp-mt">
							<label class="dp-label" for="dox_pos_ship_message"><?php esc_html_e( 'Shipping message', 'dox-pos' ); ?></label>
							<div class="dp-chips" id="dp-ship-placeholders" aria-label="<?php esc_attr_e( 'Placeholders', 'dox-pos' ); ?>">
								<?php foreach ( array( 'name', 'order', 'carrier', 'tracking', 'link', 'items', 'store' ) as $p ) : ?>
								<button type="button" class="dp-chip" data-insert="{<?php echo esc_attr( $p ); ?>}">{<?php echo esc_html( $p ); ?>}</button>
								<?php endforeach; ?>
							</div>
							<textarea id="dox_pos_ship_message" name="dox_pos_ship_message" rows="4" class="dp-input dp-textarea"><?php echo esc_textarea( dox_pos_ship_message_template() ); ?></textarea>
							<p class="dp-hint"><?php esc_html_e( 'A line whose placeholder ends up empty (no tracking number, no link) removes itself.', 'dox-pos' ); ?> <button type="button" class="dp-btn dp-btn-link" id="dp-ship-reset"><?php esc_html_e( 'Default message', 'dox-pos' ); ?></button></p>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Costs and zones', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The register has no rates of its own: it charges shipping just like the checkout, with the WooCommerce zones. You set them without leaving the register, from the gear at the top (Shipping costs): a fixed price, by weight, free from an amount or store pickup. The country, the states and the cities come from the store settings.', 'dox-pos' ); ?></p>
							<a class="dp-btn dp-btn-soft dp-card-action" href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ); ?>"><?php echo wp_kses( dox_pos_icon( 'truck' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Shipping zones', 'dox-pos' ); ?></a>
						</div>
						<dl class="dp-facts">
							<div><dt><?php echo wp_kses( dox_pos_icon( 'pin' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Country', 'dox-pos' ); ?></dt><dd><?php echo esc_html( $cname ); ?> <i><?php echo esc_html( sprintf( /* translators: 1: label (State), 2: how many */ __( '%1$s: %2$d', 'dox-pos' ), dox_pos_state_label(), count( $states ) ) ); ?></i></dd></div>
							<div><dt><?php echo wp_kses( dox_pos_icon( 'coins' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Currency', 'dox-pos' ); ?></dt><dd><?php echo esc_html( dox_pos_currency() ); ?> <i><?php echo esc_html( sprintf( /* translators: %s: sample amount */ __( 'written as %s', 'dox-pos' ), dox_pos_money( dox_pos_decimals() > 0 ? 49.90 : 12000 ) ) ); ?></i></dd></div>
							<div><dt><?php echo wp_kses( dox_pos_icon( 'truck' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Zones', 'dox-pos' ); ?></dt><dd><?php echo esc_html( sprintf( /* translators: %d: number of shipping zones */ _n( '%d shipping zone', '%d shipping zones', $zones, 'dox-pos' ), $zones ) ); ?></dd></div>
							<div><dt><?php echo wp_kses( dox_pos_icon( 'chat' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Cities', 'dox-pos' ); ?></dt><dd><?php echo function_exists( 'colciu_get_ciudades' ) ? esc_html__( 'With a list to choose from (Colciudades)', 'dox-pos' ) : esc_html__( 'Typed by hand', 'dox-pos' ); ?></dd></div>
						</dl>
					</div>
				</section>

				<!-- ===================== Productos ===================== -->
				<section class="dp-panel" id="dp-panel-productos" data-panel="productos" role="tabpanel" aria-labelledby="dp-tab-productos" hidden>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Photos', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Photos uploaded from the register are resized and stored as WebP on the server, with their sizes; the original (JPG, PNG or iPhone HEIC) is not kept.', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-grid-2">
							<div class="dp-field dp-field-short">
								<label class="dp-label" for="dp-quality"><?php esc_html_e( 'WebP quality', 'dox-pos' ); ?></label>
								<div class="dp-unitfield">
									<input type="number" min="50" max="100" step="1" id="dp-quality" name="dox_pos_products[quality]" value="<?php echo esc_attr( $products['quality'] ); ?>" class="dp-input" inputmode="numeric">
									<span class="dp-unit">%</span>
								</div>
								<p class="dp-status" aria-live="polite"></p>
								<p class="dp-hint"><?php esc_html_e( 'Default is 88: a 12 MP iPhone photo ends up around 300 KB (at 82, around 210). Above 92 it is barely noticeable and weighs much more.', 'dox-pos' ); ?></p>
							</div>
							<div class="dp-field dp-field-short">
								<label class="dp-label" for="dp-maxpx"><?php esc_html_e( 'Longest side', 'dox-pos' ); ?></label>
								<div class="dp-unitfield">
									<input type="number" min="800" max="4000" step="100" id="dp-maxpx" name="dox_pos_products[max_px]" value="<?php echo esc_attr( $products['max_px'] ); ?>" class="dp-input" inputmode="numeric">
									<span class="dp-unit">px</span>
								</div>
								<p class="dp-status" aria-live="polite"></p>
								<p class="dp-hint"><?php esc_html_e( 'Default is 1600: plenty for the product page and the zoom. Smaller photos are left as they are.', 'dox-pos' ); ?></p>
							</div>
						</div>
						<div class="dp-callout">
							<?php echo wp_kses( dox_pos_icon( $heic ? 'check' : 'alert' ), dox_pos_svg_tags() ); ?>
							<div>
								<b><?php echo $heic ? esc_html__( 'This server reads HEIC photos', 'dox-pos' ) : esc_html__( 'This server does not read HEIC photos', 'dox-pos' ); ?></b>
								<span><?php echo $heic ? esc_html__( 'iPhone photos go in as they are and come out as WebP.', 'dox-pos' ) : esc_html__( 'ImageMagick with libheif is needed. In the meantime, the iPhone sends JPG if you choose "Most Compatible" in Settings > Camera > Formats.', 'dox-pos' ); ?></span>
							</div>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Sizes and colors', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The WooCommerce attributes the register builds the variations with. They are detected by name; change them if the store calls them something else.', 'dox-pos' ); ?></p>
						</div>
						<?php if ( ! $attrs ) : ?>
						<p class="dp-hint"><?php esc_html_e( 'The store has no global attributes yet (Products > Attributes). Without them, the register creates one-size products.', 'dox-pos' ); ?></p>
						<?php else : ?>
							<?php
							$size_on   = dox_pos_size_attributes();
							$size_auto = empty( $praw['size_attrs'] ) && empty( $praw['size_attr'] );
							$size_uses = dox_pos_attribute_uses( array_keys( $attrs ) );
							?>
						<div class="dp-field">
							<span class="dp-label"><?php esc_html_e( 'Size attributes', 'dox-pos' ); ?></span>
							<p class="dp-hint"><?php echo $size_auto ? esc_html__( 'Detected by name. Mark every attribute that holds sizes: a store can have letters for clothes and numbers for shoes, and each category uses its own.', 'dox-pos' ) : esc_html__( 'Mark every attribute that holds sizes: a store can have letters for clothes and numbers for shoes, and each category uses its own.', 'dox-pos' ); ?></p>
							<input type="hidden" name="dox_pos_products[size_seen]" value="1">
							<div class="dp-pays" id="dp-size-attrs">
								<?php foreach ( $attrs as $tax => $alabel ) : ?>
									<?php
									$ex = array_slice( array_column( dox_pos_attribute_terms( $tax, 'size' ), 'name' ), 0, 5 );
									$n  = $size_uses[ $tax ] ?? 0;
									?>
								<div class="dp-pay<?php echo in_array( $tax, $size_on, true ) ? '' : ' off'; ?>">
									<label class="dp-switch"><input type="checkbox" role="switch" name="dox_pos_products[size_attrs][]" value="<?php echo esc_attr( $tax ); ?>" <?php checked( in_array( $tax, $size_on, true ) ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="screen-reader-text"><?php echo esc_html( $alabel ); ?></span></label>
									<span class="dp-pay-main"><b><?php echo esc_html( $alabel ); ?></b><span class="dp-hint"><?php echo esc_html( implode( ', ', $ex ) . ( $ex ? ' · ' : '' ) . ( $n ? __( 'in use', 'dox-pos' ) : __( 'no product uses it yet', 'dox-pos' ) ) ); ?></span></span>
								</div>
								<?php endforeach; ?>
							</div>
						</div>
						<div class="dp-field">
							<label class="dp-label" for="dp-color_attr"><?php esc_html_e( 'Color', 'dox-pos' ); ?></label>
							<select id="dp-color_attr" name="dox_pos_products[color_attr]" class="dp-input">
								<option value=""><?php echo esc_html( $products['color_attr'] ? sprintf( /* translators: %s: attribute that was detected */ __( 'Automatic: %s', 'dox-pos' ), $attrs[ $products['color_attr'] ] ) : __( 'Automatic: none', 'dox-pos' ) ); ?></option>
								<?php foreach ( $attrs as $tax => $alabel ) : ?>
								<option value="<?php echo esc_attr( $tax ); ?>" <?php selected( $praw['color_attr'] ?? '', $tax ); ?>><?php echo esc_html( $alabel . ' (' . $tax . ')' ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<?php endif; ?>
					</div>

					<?php if ( $attrs ) : ?>
						<?php
						$pset       = dox_pos_products_settings();
						$cat_cached = get_transient( 'dox_pos_settings_cats' );
						if ( is_array( $cat_cached ) && isset( $cat_cached['list'], $cat_cached['solas'] ) ) {
							$cat_list = $cat_cached['list'];
							$solas    = $cat_cached['solas'];
						} else {
							$cat_list = dox_pos_product_categories();
							$solas    = dox_pos_category_vary_map( null, null, false ); // Lo que le tocaría a cada una sin lo suyo: un mapa para todas.
							set_transient( 'dox_pos_settings_cats', array( 'list' => $cat_list, 'solas' => $solas ), 10 * MINUTE_IN_SECONDS );
						}
						$names    = function ( $set ) use ( $attrs ) {
							$set = array_map( fn( $t ) => $attrs[ $t ] ?? $t, (array) $set );
							if ( ! $set ) {
								return __( 'nothing (one size)', 'dox-pos' );
							}
							/* translators: 1: first option, 2: second option */
							return 2 === count( $set ) ? sprintf( __( '%1$s and %2$s', 'dox-pos' ), $set[0], $set[1] ) : $set[0];
						};
	?>
					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Varies by', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'What the products of each category vary by: up to two attributes of the store (clothes by Size and Color, thermoses by Capacity and Color, cases by Model). The first one goes in the rows of the register\'s form and the second in the columns. Automatic is the size its products already use plus the color; a subcategory without one of its own takes its parent\'s.', 'dox-pos' ); ?></p>
						</div>
						<input type="hidden" name="dox_pos_products[vary_seen]" value="1">
						<input type="hidden" name="dox_pos_products[cat_vary_json]" id="dp-vary-json" value="{}">
						<div class="dp-pays" id="dp-vary">
							<?php foreach ( $cat_list as $c ) : ?>
								<?php
								$cid   = (int) $c['id'];
								$vset  = $pset['cat_vary'];
								$sset  = $pset['cat_size'];
								$mine  = null; // Lo fijado a esta categoría: su "Varía por", o lo que fijó la 0.56 (su talla y el color).
								if ( isset( $vset[ $cid ] ) ) {
									$mine = $vset[ $cid ];
								} elseif ( isset( $sset[ $cid ] ) ) {
									$mine = array_values( array_unique( array_filter( array( '-' === $sset[ $cid ] ? '' : $sset[ $cid ], $pset['color_attr'] ) ) ) );
								}
								$sola  = $solas[ $cid ] ?? array();
								$first = null === $mine ? '' : ( $mine ? $mine[0] : '-' );
								$second = $mine[1] ?? '';
								$label = $c['path'] ? $c['path'] . ' › ' . $c['name'] : $c['name'];
								$orig_val = $first . '|' . ( '' === $first || '-' === $first ? '' : $second );
								?>
							<div class="dp-pay dp-pay-cat dp-vary" data-cid="<?php echo (int) $cid; ?>" data-orig="<?php echo esc_attr( $orig_val ); ?>">
								<span class="dp-pay-main"><b><?php echo esc_html( $label ); ?></b><span class="dp-hint"><?php echo esc_html( sprintf( /* translators: %d: number of products */ _n( '%d product', '%d products', $c['count'], 'dox-pos' ), $c['count'] ) ); ?></span></span>
								<span class="dp-vary-sel">
									<select class="dp-input" data-vary="1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: category name */ __( 'First option of %s', 'dox-pos' ), $c['name'] ) ); ?>">
										<option value=""><?php echo esc_html( sprintf( /* translators: %s: what the category varies by when nothing is set */ __( 'Automatic: %s', 'dox-pos' ), $names( $sola ) ) ); ?></option>
										<?php foreach ( $attrs as $tax => $alabel ) : ?>
										<option value="<?php echo esc_attr( $tax ); ?>" <?php selected( $first, $tax ); ?>><?php echo esc_html( $alabel ); ?></option>
										<?php endforeach; ?>
										<option value="-" <?php selected( $first, '-' ); ?>><?php esc_html_e( 'Nothing (one size)', 'dox-pos' ); ?></option>
									</select>
									<select class="dp-input" data-vary="2" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: category name */ __( 'Second option of %s', 'dox-pos' ), $c['name'] ) ); ?>"<?php disabled( '' === $first || '-' === $first ); ?>>
										<option value=""><?php esc_html_e( 'No second option', 'dox-pos' ); ?></option>
										<?php foreach ( $attrs as $tax => $alabel ) : ?>
										<option value="<?php echo esc_attr( $tax ); ?>" <?php selected( $second, $tax ); ?>><?php echo esc_html( $alabel ); ?></option>
										<?php endforeach; ?>
									</select>
								</span>
							</div>
							<?php endforeach; ?>
						</div>
					</div>
					<?php endif; ?>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'The SKU', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The register suggests the next free SKU for the prefix the category uses (if the last product is PR82, it suggests PR83) and builds each variation\'s SKU like this:', 'dox-pos' ); ?></p>
						</div>
						<div class="dp-pays" id="dp-skufmt">
							<?php foreach ( $skufmt as $key => $t ) : ?>
							<label class="dp-pay dp-radio">
								<input type="radio" name="dox_pos_products[sku]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $products['sku'], $key ); ?>>
								<span class="dp-radio-ui" aria-hidden="true"></span>
								<span class="dp-pay-main"><b><?php echo esc_html( $t[0] ); ?></b><span class="dp-hint"><?php echo esc_html( $t[1] ); ?></span></span>
							</label>
							<?php endforeach; ?>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Sizes that share units', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'When several sizes share the same units, each piece still carries one size label: its actual size. When a piece is sold, the register takes the closest actual size. Off, a size is offered while the group has any unit left; on, only while there is a piece with an actual size close enough.', 'dox-pos' ); ?></p>
						</div>
						<?php $near = (int) $products['real_near']; ?>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_products[real_near_on]" value="1" <?php checked( $near > 0 ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Offer a size only if there is a piece with an actual size close to it', 'dox-pos' ); ?></b><span><?php esc_html_e( 'A size with no piece close enough shows as out of stock on the website and in the register, even if the group still has units.', 'dox-pos' ); ?></span></span></label>
						<div class="dp-field" style="margin-top:12px">
							<label class="dp-label" for="dp-real-near"><?php esc_html_e( 'How close', 'dox-pos' ); ?></label>
							<select id="dp-real-near" name="dox_pos_products[real_near]" class="dp-input" style="max-width:260px">
								<?php for ( $i = 1; $i <= 4; $i++ ) : ?>
								<option value="<?php echo esc_attr( $i ); ?>" <?php selected( max( 1, $near ), $i ); ?>><?php echo esc_html( sprintf( /* translators: %d: number of sizes */ _n( 'Up to %d size away', 'Up to %d sizes away', $i, 'dox-pos' ), $i ) ); ?></option>
								<?php endfor; ?>
							</select>
							<p class="dp-hint"><?php esc_html_e( 'With 1, a 6-12 months size is offered only if there is a piece of 0-6, 6-12 or 12-18 months.', 'dox-pos' ); ?></p>
						</div>
					</div>

					<?php do_action( 'dox_pos_settings_products', $products ); // Los añadidos suman sus tarjetas (el Pro: Idiomas). ?>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Costs and profit', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'What each unit costs you, so the history, the Excel files and the order detail show the profit of every sale. The cost lives in the WooCommerce cost field; every sale freezes it in the order, so a later change does not rewrite past sales, and every stock entry with its cost recalculates the product\'s average cost.', 'dox-pos' ); ?></p>
						</div>
						<label class="dp-toggle"><input type="checkbox" role="switch" name="dox_pos_products[costs]" value="1" <?php checked( dox_pos_costs_setting() ); ?>><span class="dp-switch-ui" aria-hidden="true"></span><span class="dp-toggle-text"><b><?php esc_html_e( 'Track product costs and see the profit', 'dox-pos' ); ?></b><span><?php esc_html_e( 'Turns on the WooCommerce cost field. Administrators and shop managers see it; the Cashier role sells and records stock without seeing any cost.', 'dox-pos' ); ?></span></span></label>
						<?php if ( ! method_exists( 'WC_Product', 'get_cogs_value' ) ) : ?>
						<div class="dp-callout">
							<?php echo wp_kses( dox_pos_icon( 'alert' ), dox_pos_svg_tags() ); ?>
							<div>
								<b><?php esc_html_e( 'This version of WooCommerce does not have the cost field', 'dox-pos' ); ?></b>
								<span><?php esc_html_e( 'WooCommerce 9.5 or newer is needed. Once you update it, costs turn on by themselves.', 'dox-pos' ); ?></span>
							</div>
						</div>
						<?php endif; ?>
						<?php if ( method_exists( 'WC_Product', 'get_cogs_value' ) && dox_pos_costs_setting() && ! dox_pos_wc_cogs_enabled() ) : ?>
						<div class="dp-callout">
							<?php echo wp_kses( dox_pos_icon( 'info' ), dox_pos_svg_tags() ); ?>
							<div>
								<b><?php esc_html_e( 'The WooCommerce cost field still has to be turned on', 'dox-pos' ); ?></b>
								<span><?php esc_html_e( 'Save these settings with the switch on and it turns on (WooCommerce > Settings > Advanced > Features > Cost of Goods Sold). Until then, the register does not ask for costs.', 'dox-pos' ); ?></span>
							</div>
						</div>
						<?php endif; ?>
						<p class="dp-hint"><?php esc_html_e( 'To load costs all at once: download the inventory as Excel from the register, fill in the Cost column and upload it with "Upload costs from Excel" in Inventory.', 'dox-pos' ); ?></p>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'Who creates products', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'The "Products" tab (create a new one or edit one) is for administrators and shop managers. Someone with only the Cashier role sells and records stock, but does not touch products.', 'dox-pos' ); ?></p>
							<a class="dp-btn dp-btn-soft dp-card-action" href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>"><?php echo wp_kses( dox_pos_icon( 'users' ), dox_pos_svg_tags() ); ?><?php esc_html_e( 'Users', 'dox-pos' ); ?></a>
						</div>
					</div>
				</section>

				<?php if ( ! dox_pos_pro_active() ) : ?>
				<!-- ===================== Pro ===================== -->
				<section class="dp-panel" id="dp-panel-pro" data-panel="pro" role="tabpanel" aria-labelledby="dp-tab-pro" hidden>
					<div class="dp-card">
						<div class="dp-pro-hero">
							<div class="dp-pro-hero-text">
								<h2 class="dp-pro-logo"><?php echo wp_kses( dox_pos_wordmark_svg(), dox_pos_svg_tags() ); ?> <span class="dp-pro-tag">PRO</span></h2>
								<p class="dp-pro-lead"><?php esc_html_e( 'Add AI, your team and more sales to your register', 'dox-pos' ); ?></p>
								<p class="dp-pro-sub"><?php esc_html_e( 'An optional add-on with four modules that work inside the register you already use.', 'dox-pos' ); ?></p>
								<a class="dp-btn dp-btn-primary dp-pro-cta" href="<?php echo esc_url( dox_pos_site_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Learn more about Dox POS Pro', 'dox-pos' ); ?><?php echo wp_kses( dox_pos_icon( 'external' ), dox_pos_svg_tags() ); ?></a>
							</div>
							<?php // Ejemplos con datos inventados de lo que hace el Pro: son decoración, no los lee el lector de pantalla. ?>
							<div class="dp-pro-scene" aria-hidden="true">
								<div class="dp-pro-chip"><span class="dp-pro-ico"><?php echo wp_kses( dox_pos_icon( 'sparkle' ), dox_pos_svg_tags() ); ?></span><span><small><?php esc_html_e( 'Running out soon', 'dox-pos' ); ?></small><b><?php esc_html_e( 'Linen blouse, 3 left', 'dox-pos' ); ?></b></span></div>
								<div class="dp-pro-chip"><span class="dp-pro-ico is-ok"><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?></span><span><small><?php esc_html_e( 'Cart recovered', 'dox-pos' ); ?></small><b>$48.00</b></span></div>
								<div class="dp-pro-chip"><span class="dp-pro-ico"><?php echo wp_kses( dox_pos_icon( 'users' ), dox_pos_svg_tags() ); ?></span><span><small><?php esc_html_e( 'Till 2, shift open', 'dox-pos' ); ?></small><b>Laura</b></span></div>
							</div>
						</div>
						<div class="dp-pro-grid">
							<div class="dp-pro-pillar">
								<div class="dp-pro-phead">
									<span class="dp-pro-ico"><?php echo wp_kses( dox_pos_icon( 'sparkle' ), dox_pos_svg_tags() ); ?></span>
									<h3><?php esc_html_e( 'AI business assistant', 'dox-pos' ); ?></h3>
								</div>
								<p><?php esc_html_e( 'Reads your store sales, stock and margins to highlight what needs attention and apply changes you confirm.', 'dox-pos' ); ?></p>
								<ul class="dp-pro-bullets">
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'AI chat and product description drafting, ready to use or connectable to your own OpenAI key.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Morning email summary, stock forecast and margin performance reports.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Catalog checks with guided fixes and undoable chat actions.', 'dox-pos' ); ?></span></li>
								</ul>
							</div>

							<div class="dp-pro-pillar">
								<div class="dp-pro-phead">
									<span class="dp-pro-ico"><?php echo wp_kses( dox_pos_icon( 'screen' ), dox_pos_svg_tags() ); ?></span>
									<h3><?php esc_html_e( 'Counter Pro for physical stores', 'dox-pos' ); ?></h3>
								</div>
								<p><?php esc_html_e( 'Adds team controls, shift reporting and point-of-sale hardware support to the Counter tab.', 'dox-pos' ); ?></p>
								<ul class="dp-pro-bullets">
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Cashier PINs, multiple tills, cash in/out and Z-closings in Reports with Excel.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Stripe Terminal card readers and a second-monitor customer display.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Direct printing to Star and Epson printers with cash drawer, plus QR and coupon receipts.', 'dox-pos' ); ?></span></li>
								</ul>
							</div>

							<div class="dp-pro-pillar">
								<div class="dp-pro-phead">
									<span class="dp-pro-ico"><?php echo wp_kses( dox_pos_icon( 'globe' ), dox_pos_svg_tags() ); ?></span>
									<h3><?php esc_html_e( 'International stores', 'dox-pos' ); ?></h3>
								</div>
								<p><?php esc_html_e( 'Sell and manage products across languages and currencies without leaving the register.', 'dox-pos' ); ?></p>
								<ul class="dp-pro-bullets">
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Polylang: a tab per language in Products, create in all languages at once and AI translate.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Price Based on Country: sell in any zone currency with automatic or manual zone prices.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Reports per currency, and layaways and store credit kept in their original currency.', 'dox-pos' ); ?></span></li>
								</ul>
							</div>

							<div class="dp-pro-pillar">
								<div class="dp-pro-phead">
									<span class="dp-pro-ico"><?php echo wp_kses( dox_pos_icon( 'undo' ), dox_pos_svg_tags() ); ?></span>
									<h3><?php esc_html_e( 'Recover lost sales', 'dox-pos' ); ?></h3>
								</div>
								<p><?php esc_html_e( 'Tracks unpaid orders and abandoned website checkouts so your team can follow up.', 'dox-pos' ); ?></p>
								<ul class="dp-pro-bullets">
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Detects unpaid orders and abandoned carts in both classic and block checkout.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Automatic reminder emails with one-click payment or cart restore links and optional coupon.', 'dox-pos' ); ?></span></li>
									<li><?php echo wp_kses( dox_pos_icon( 'check' ), dox_pos_svg_tags() ); ?><span><?php esc_html_e( 'Pending list under Today with ready-to-send customer messages and recovery tracking.', 'dox-pos' ); ?></span></li>
								</ul>
							</div>
						</div>
					</div>

					<div class="dp-card">
						<div class="dp-card-head">
							<h2><?php esc_html_e( 'How it works', 'dox-pos' ); ?></h2>
							<p><?php esc_html_e( 'Dox POS Pro installs as a separate add-on plugin and adds its options to the same register and settings screen.', 'dox-pos' ); ?></p>
						</div>
					</div>
				</section>
				<?php endif; ?>

				<?php do_action( 'dox_pos_settings_panels' ); // Las pestañas de los añadidos (el Pro pone Asistente). ?>
			</form>

			<aside class="dp-side" aria-label="<?php esc_attr_e( 'Preview', 'dox-pos' ); ?>">
				<div class="dp-side-head">
					<span class="dp-side-title"><?php esc_html_e( 'Preview', 'dox-pos' ); ?></span>
					<span class="dp-live"><i aria-hidden="true"></i><?php esc_html_e( 'Live', 'dox-pos' ); ?></span>
				</div>
				<div class="dp-device" id="dp-preview" style="--ui:<?php echo esc_attr( ( dox_pos_fonts_on() ? '"' . $fonts['ui'] . '",' : '' ) . dox_pos_system_stack() ); ?>;--serif:<?php echo esc_attr( ( dox_pos_fonts_on() ? '"' . $fonts['serif'] . '",' : '' ) . dox_pos_local_font_stack() ); ?>">
					<div class="dp-chrome"><span class="dp-dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="dp-url" id="dp-preview-url"><?php echo esc_html( untrailingslashit( $pos_at ) ); ?></span></div>

					<div class="dp-mock" data-view="caja">
						<div class="dp-bar">
							<img class="dp-logo-prev" id="dp-preview-logo" src="<?php echo esc_url( $logo ); ?>" alt="" <?php echo $logo ? '' : 'hidden'; ?>>
							<span class="dp-brand" id="dp-preview-brand" <?php echo $logo ? 'hidden' : ''; ?>><?php echo esc_html( dox_pos_brand_name() ); ?></span>
							<span class="dp-cajita" id="dp-preview-screen"><?php echo esc_html( dox_pos_screen_name() ); ?></span>
							<span class="dp-tabs"><span class="dp-tab on"><?php esc_html_e( 'Sell', 'dox-pos' ); ?></span><span class="dp-tab"><?php esc_html_e( 'Orders', 'dox-pos' ); ?></span></span>
						</div>
						<div class="dp-body-prev">
							<div class="dp-card-prev">
								<p class="dp-lbl"><?php esc_html_e( 'How the sale came in', 'dox-pos' ); ?></p>
								<p class="dp-chips-prev" id="dp-preview-channels"></p>
								<p class="dp-line"><span class="dp-thumb">CJ</span><span><?php esc_html_e( 'Classic Jacket', 'dox-pos' ); ?><i><?php esc_html_e( 'M · Black', 'dox-pos' ); ?></i></span><span class="dp-tag-prev"><?php esc_html_e( 'Layaway', 'dox-pos' ); ?></span></p>
								<p class="dp-lbl"><?php esc_html_e( 'How they pay', 'dox-pos' ); ?></p>
								<p class="dp-chips-prev" id="dp-preview-payments"></p>
								<p class="dp-total"><span><?php esc_html_e( 'Total', 'dox-pos' ); ?></span><b><?php echo esc_html( dox_pos_sample_total() ); ?></b></p>
								<span class="dp-go"><?php esc_html_e( 'Paid: record the sale', 'dox-pos' ); ?></span>
								<span class="dp-go alt"><?php esc_html_e( 'Not paid yet: put on layaway', 'dox-pos' ); ?></span>
							</div>
						</div>
					</div>

					<div class="dp-mock dp-wa<?php echo 'sms' === dox_pos_messaging() ? ' dp-sms' : ''; ?>" data-view="whatsapp" hidden>
						<div class="dp-wa-head"><span class="dp-wa-avatar">A</span><span class="dp-wa-who"><b><?php esc_html_e( 'Ana', 'dox-pos' ); ?></b><i><?php esc_html_e( 'online', 'dox-pos' ); ?></i></span></div>
						<div class="dp-wa-body"><div class="dp-wa-bubble"><p id="dp-preview-message"></p><span class="dp-wa-time">10:42</span></div></div>
					</div>

					<div class="dp-mock dp-envio" data-view="envio" hidden>
						<div class="dp-modal-prev">
							<p class="dp-modal-title"><?php esc_html_e( 'Mark as shipped', 'dox-pos' ); ?></p>
							<p class="dp-lbl"><?php esc_html_e( 'Carrier', 'dox-pos' ); ?></p>
							<p class="dp-chips-prev" id="dp-preview-carriers"></p>
							<p class="dp-lbl"><?php esc_html_e( 'Tracking number', 'dox-pos' ); ?></p>
							<span class="dp-fake-input"></span>
							<span class="dp-go"><?php esc_html_e( 'Save', 'dox-pos' ); ?></span>
						</div>
					</div>

					<div class="dp-mock" data-view="producto" hidden>
						<div class="dp-bar">
							<span class="dp-cajita" style="border-left:0;padding-left:0"><?php echo esc_html( dox_pos_screen_name() ); ?></span>
							<span class="dp-tabs"><span class="dp-tab"><?php esc_html_e( 'Sell', 'dox-pos' ); ?></span><span class="dp-tab on"><?php esc_html_e( 'Products', 'dox-pos' ); ?></span></span>
						</div>
						<div class="dp-body-prev">
							<div class="dp-card-prev">
								<p class="dp-lbl"><?php esc_html_e( 'Photos', 'dox-pos' ); ?></p>
								<div class="dp-photos">
									<span class="dp-photo"><i>WebP · <b id="dp-preview-quality"><?php echo esc_html( $products['quality'] ); ?></b> %</i></span>
									<span class="dp-photo"><i><b id="dp-preview-px"><?php echo esc_html( $products['max_px'] ); ?></b> px</i></span>
									<span class="dp-photo add"><?php echo wp_kses( dox_pos_icon( 'camera' ), dox_pos_svg_tags() ); ?></span>
								</div>
								<p class="dp-lbl"><?php esc_html_e( 'Sizes', 'dox-pos' ); ?></p>
								<p class="dp-chips-prev"><span class="on">S</span><span class="on">M</span><span class="on">L</span><span>XL</span></p>
								<p class="dp-lbl"><?php esc_html_e( 'SKU', 'dox-pos' ); ?></p>
								<span class="dp-fake-input dp-mono" id="dp-preview-sku">PR83</span>
								<span class="dp-go"><?php esc_html_e( 'Create product', 'dox-pos' ); ?></span>
							</div>
						</div>
					</div>

					<?php do_action( 'dox_pos_settings_mocks' ); // Las vistas previas de los añadidos. ?>
				</div>
				<p class="dp-side-note"><?php esc_html_e( 'What you change shows up here right away. In the register, when you save.', 'dox-pos' ); ?></p>
			</aside>
		</div>
	</div>
	<?php
}
