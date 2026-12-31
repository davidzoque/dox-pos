<?php
/**
 * La página de la caja: la ruta, el login propio y las plantillas.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * La ruta (/caja, o la que diga el ajuste) apunta a la variable de consulta dox_pos.
 */
add_action( 'init', 'dox_pos_add_rewrite' );
function dox_pos_add_rewrite() {
	add_rewrite_rule( '^' . dox_pos_slug() . '/?$', 'index.php?dox_pos=1', 'top' );
}

add_filter( 'query_vars', 'dox_pos_query_vars' );
function dox_pos_query_vars( $vars ) {
	$vars[] = 'dox_pos';
	return $vars;
}

/**
 * Sirve la caja (o el login) y corta la carga del tema.
 */
add_action( 'template_redirect', 'dox_pos_render', 0 );
function dox_pos_render() {
	if ( ! get_query_var( 'dox_pos' ) ) {
		return;
	}
	if ( function_exists( 'dox_pos_load_app' ) ) {
		dox_pos_load_app();
	}
	// Fijamos el idioma de la caja antes de pintar nada: una cookie frontal de Polylang (/en/) no cambia la caja.
	dox_pos_force_locale( dox_pos_register_locale() );
	dox_pos_no_cache();

	if ( ! function_exists( 'wc_get_product' ) ) {
		wp_die( esc_html__( 'The register needs WooCommerce to be active.', 'dox-pos' ) );
	}

	// Salir de la caja: el enlace lleva salir=1 y su nonce.
	if ( isset( $_GET['salir'] ) ) {
		if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'dox_pos_logout' ) ) {
			wp_logout();
		}
		wp_safe_redirect( dox_pos_url() );
		exit;
	}

	$app_pending = dox_pos_app_enabled() ? dox_pos_app_pending() : null; // La app pidió conectarse (?app=connect): se recuerda mientras la persona entra.

	$error      = '';
	$code_step  = ''; // Entrar con código: '' (contraseña), 'ask' (pide el correo) o 'code' (pide el código).
	$code_login = '';
	if ( isset( $_POST['dox_pos_login'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- El nonce se comprueba dentro.
		$error = dox_pos_handle_login(); // Si entra bien, redirige y no vuelve.
	} elseif ( isset( $_POST['dox_pos_code'] ) && dox_pos_login_code_enabled() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- El nonce se comprueba dentro.
		list( $error, $code_step, $code_login ) = dox_pos_handle_code_login(); // Igual: si entra, redirige.
	} elseif ( isset( $_GET['codigo'] ) && dox_pos_login_code_enabled() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code_step = 'ask';
	}

	if ( ! is_user_logged_in() || ! current_user_can( DOX_POS_CAP ) ) {
		$sin_permiso = is_user_logged_in(); // Entró, pero con un usuario que no tiene acceso.
		include DOX_POS_PATH . 'templates/login.php';
		exit;
	}

	if ( $app_pending && ! isset( $_GET['descargar'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Las descargas salen igual.
		dox_pos_app_connect_screen( $app_pending ); // Pinta "Conectar este teléfono" y termina.
	}

	// Los Excel: /caja/?descargar=inventario, o ventas|caja|movimientos&desde=&hasta= (solo leen; con la sesión y el permiso ya comprobados).
	if ( isset( $_GET['descargar'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Quien solo cobra en el Mostrador (o una pantalla bajo bloqueo de PIN) no ve el inventario ni el historial en Excel.
		$what    = sanitize_key( wp_unslash( $_GET['descargar'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$blocked = apply_filters( 'dox_pos_download_blocked', false, $what );
		if ( $blocked ) {
			$msg = is_string( $blocked ) ? $blocked : __( 'Enter your PIN to download reports.', 'dox-pos' );
			wp_die( esc_html( $msg ), '', array( 'response' => 403 ) );
		}
		if ( dox_pos_is_counter_only() ) {
			wp_die( esc_html__( 'Your user only has access to the Counter.', 'dox-pos' ), '', array( 'response' => 403 ) );
		}
		if ( 'inventario' === $what ) {
			dox_pos_send_inventory();
		} elseif ( in_array( $what, array( 'ventas', 'caja', 'movimientos' ), true ) ) {
			$g = fn( $k ) => sanitize_text_field( wp_unslash( $_GET[ $k ] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			dox_pos_send_history( $what, $g( 'desde' ), $g( 'hasta' ), $g( 'q' ), (int) $g( 'producto' ), $g( 'tipo' ) );
		} else {
			do_action( 'dox_pos_download', $what ); // Los Excel de los añadidos (el Pro: rendimiento). Quien lo sirve termina con exit.
		}
	}

	do_action( 'dox_pos_caja_open' ); // Los añadidos hacen lo suyo al abrir (el Pro pide el resumen atrasado).
	include DOX_POS_PATH . 'templates/caja.php';
	exit;
}

/**
 * El idioma oficial de la caja: si el usuario eligió uno en su perfil, manda ese; si no, el de la tienda.
 *
 * @return string Código de locale (por ejemplo es_ES, es_CO, en_US).
 */
function dox_pos_register_locale() {
	$uid = get_current_user_id();
	if ( $uid > 0 ) {
		$user_loc = trim( (string) get_user_meta( $uid, 'locale', true ) );
		if ( '' !== $user_loc ) {
			return $user_loc;
		}
	}
	return dox_pos_site_locale();
}

// El idioma principal de Polylang, o '' si no está.
function dox_pos_polylang_locale() {
	return function_exists( 'pll_default_language' ) ? trim( (string) pll_default_language( 'locale' ) ) : '';
}

/**
 * El idioma de la tienda, sin mirar el perfil de nadie: el del sitio (WPLANG) o el principal de Polylang, nunca la
 * cookie frontal del visitante (/en/).
 *
 * @return string
 */
function dox_pos_site_locale() {
	$loc = trim( (string) get_option( 'WPLANG', '' ) );
	$loc = '' !== $loc ? $loc : dox_pos_polylang_locale();
	// Sin filtro frontal de Polylang (por ejemplo, sin Polylang instalado), el idioma normal del sitio.
	$loc = '' !== $loc ? $loc : trim( (string) get_locale() );
	return '' !== $loc ? $loc : 'en_US';
}

/**
 * Los idiomas en que se le puede escribir a la clienta: los de Polylang si hay dos o más. Con uno solo no hay nada que elegir.
 *
 * @return array [{locale, name}], con el de la tienda primero.
 */
function dox_pos_customer_languages() {
	if ( ! function_exists( 'pll_languages_list' ) ) {
		return array();
	}
	$locales = array_values( (array) pll_languages_list( array( 'fields' => 'locale' ) ) );
	$names   = array_values( (array) pll_languages_list( array( 'fields' => 'name' ) ) );
	$main    = dox_pos_polylang_locale();
	$out     = array();
	foreach ( $locales as $i => $locale ) {
		$one = array( 'locale' => (string) $locale, 'name' => (string) ( $names[ $i ] ?? $locale ) );
		if ( $locale === $main ) {
			array_unshift( $out, $one );
		} else {
			$out[] = $one;
		}
	}
	return count( $out ) > 1 ? $out : array();
}

/**
 * El idioma de la clienta de un pedido, si se sabe: el que se eligió en la caja o el del pedido en Polylang.
 *
 * @param WC_Abstract_Order|int $order El pedido o su número.
 * @return string Código de locale, o '' si nadie lo dijo.
 */
function dox_pos_order_language( $order ) {
	$order = is_object( $order ) ? $order : ( $order ? wc_get_order( $order ) : null );
	if ( ! $order instanceof WC_Abstract_Order ) {
		return '';
	}
	$loc = trim( (string) $order->get_meta( '_dox_pos_lang' ) );
	if ( '' === $loc && function_exists( 'pll_get_post_language' ) ) {
		$loc = trim( (string) pll_get_post_language( $order->get_id(), 'locale' ) );
	}
	/**
	 * El idioma en que se le escribe a la clienta de este pedido, para la tienda que lo guarda por su cuenta.
	 *
	 * @param string            $loc   Código de locale (en_US, es_CO), o '' para el de la tienda.
	 * @param WC_Abstract_Order $order El pedido.
	 */
	return trim( (string) apply_filters( 'dox_pos_order_language', $loc, $order ) );
}

/**
 * Arma un texto para la clienta (el mensaje de WhatsApp) en su idioma. Si no se sabe cuál es, en el de la pantalla.
 *
 * @param WC_Abstract_Order $order El pedido.
 * @param callable          $write Quien lo arma; recibe el pedido.
 * @return string
 */
function dox_pos_in_order_language( $order, $write ) {
	$loc = dox_pos_order_language( $order );
	if ( '' === $loc || determine_locale() === $loc ) {
		return $write( $order );
	}
	dox_pos_mail_locale_start( $order->get_id() );
	try {
		return $write( $order );
	} finally {
		dox_pos_mail_locale_end();
	}
}

/**
 * El idioma de un correo a la clienta: el del pedido si se sabe, o el principal de Polylang. Va antes
 * que WPLANG porque hay tiendas con el escritorio en inglés (WPLANG en_US) que venden en español.
 *
 * @param int $order_id El pedido, o 0.
 * @return string
 */
function dox_pos_customer_locale( $order_id = 0 ) {
	$loc = dox_pos_order_language( $order_id );
	$loc = '' !== $loc ? $loc : dox_pos_polylang_locale();
	return '' !== $loc ? $loc : dox_pos_site_locale();
}

/**
 * Comprueba si un locale recibido por cabecera es uno de los idiomas válidos de esta instalación.
 *
 * @param string $locale Locale candidato (por ejemplo es_ES).
 * @return bool
 */
function dox_pos_is_allowed_locale( $locale ) {
	$locale = trim( (string) $locale );
	if ( ! preg_match( '/^[a-z]{2,3}(_[A-Z0-9]{2,3})?(_[a-zA-Z0-9]+)?$/', $locale ) ) {
		return false;
	}
	$allowed = array( 'en_US', dox_pos_register_locale(), get_locale(), get_user_locale() );
	$avail   = get_available_languages();
	if ( is_array( $avail ) ) {
		$allowed = array_merge( $allowed, $avail );
	}
	if ( function_exists( 'pll_languages_list' ) ) {
		$pll = pll_languages_list( array( 'fields' => 'locale' ) );
		if ( is_array( $pll ) ) {
			$allowed = array_merge( $allowed, $pll );
		}
	}
	return in_array( $locale, array_unique( array_filter( $allowed ) ), true );
}

/**
 * Fija el locale activo para esta petición (página de la caja o su API REST), aunque falte el paquete
 * del núcleo de WordPress (wp-content/languages/<locale>.mo) y switch_to_locale() se niegue a cambiar.
 *
 * @param string $target Locale destino.
 * @return string Locale activo tras aplicarlo.
 */
function dox_pos_patch_spanish_wp_locale() {
	if ( 0 !== strpos( (string) determine_locale(), 'es_' ) || empty( $GLOBALS['wp_locale'] ) || ! is_object( $GLOBALS['wp_locale'] ) ) {
		return;
	}
	$wl = $GLOBALS['wp_locale'];
	if ( 'Monday' !== ( $wl->weekday[1] ?? '' ) && 'January' !== ( $wl->month['01'] ?? '' ) ) {
		return; // El paquete de idioma del núcleo ya puso días y meses en español.
	}
	$state       = &dox_pos_locale_pin_state();
	$state['wl'] = array( $wl, get_object_vars( $wl ) ); // Como estaba, para devolverlo al soltar el idioma.
	$wl->weekday        = array( 0 => 'domingo', 1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado' );
	$wl->weekday_abbrev = array( 'domingo' => 'dom', 'lunes' => 'lun', 'martes' => 'mar', 'miércoles' => 'mié', 'jueves' => 'jue', 'viernes' => 'vie', 'sábado' => 'sáb' );
	$wl->weekday_initial = array( 'domingo' => 'D', 'lunes' => 'L', 'martes' => 'M', 'miércoles' => 'X', 'jueves' => 'J', 'viernes' => 'V', 'sábado' => 'S' );
	$wl->month          = array( '01' => 'enero', '02' => 'febrero', '03' => 'marzo', '04' => 'abril', '05' => 'mayo', '06' => 'junio', '07' => 'julio', '08' => 'agosto', '09' => 'septiembre', '10' => 'octubre', '11' => 'noviembre', '12' => 'diciembre' );
	$wl->month_genitive = $wl->month;
	$wl->month_abbrev   = array( 'enero' => 'ene', 'febrero' => 'feb', 'marzo' => 'mar', 'abril' => 'abr', 'mayo' => 'may', 'junio' => 'jun', 'julio' => 'jul', 'agosto' => 'ago', 'septiembre' => 'sep', 'octubre' => 'oct', 'noviembre' => 'nov', 'diciembre' => 'dic' );
}

function &dox_pos_locale_pin_state() {
	static $state = array(
		'pinned'   => '',
		'cb'       => null,
		'switched' => 0,
		'texts'    => null, // Los textos de Dox POS que se cargaron aquí: array( idioma, lo que quedó en $l10n ).
		'wl'       => null, // Los días y meses de antes de dox_pos_patch_spanish_wp_locale().
		'mails'    => 0,    // Correos saliendo ahora (uno puede disparar otro).
		'held'     => '',   // El idioma fijado que se soltó mientras salen.
		'direct'   => 0,    // De esos, los que abre el plugin a mano (con try): no se pueden quedar colgados.
		'order'    => 0,    // El pedido del correo que está saliendo.
		'base'     => false, // Lo que había en la pila de switch_to_locale() al fijar: si cambia, otro puso su idioma.
		'actions'  => array(), // Las acciones de WooCommerce que mandan correo.
	);
	return $state;
}

function dox_pos_reload_textdomain( $target ) {
	unload_textdomain( 'dox-pos', true );
	if ( '' !== $target && 0 !== strpos( $target, 'en_' ) ) {
		dox_pos_load_texts( $target, false );
	}
	$state          = &dox_pos_locale_pin_state();
	$state['texts'] = array( $target, $GLOBALS['l10n']['dox-pos'] ?? null );
}

/**
 * Los textos de un idioma, de lo que más manda a lo que menos: WordPress se queda con la primera traducción que
 * encuentra, así que el paquete oficial manda y lo del plugin completa lo que a un paquete viejo le falte.
 * El plugin solo trae un español (es_ES, neutro): vale para cualquier otro (es_CO, es_MX...).
 *
 * @param string $locale   Idioma.
 * @param bool   $fallback Si se completa otro español con el es_ES. Al recargar no: eso lo hace dox_pos_spanish_fallback()
 *                         después de los añadidos, para que no le gane a la variante regional del Pro (el voseo).
 */
function dox_pos_load_texts( $locale, $fallback = true ) {
	// El oficial se pide aunque no esté: ahí entran los plugins que ponen el suyo (Loco Translate).
	load_textdomain( 'dox-pos', WP_LANG_DIR . '/plugins/dox-pos-' . $locale . '.mo', $locale );
	$own = array( $locale );
	if ( $fallback && 0 === strpos( $locale, 'es_' ) && 'es_ES' !== $locale ) {
		$own[] = 'es_ES';
	}
	foreach ( $own as $one ) {
		$mo = DOX_POS_PATH . 'languages/dox-pos-' . $one . '.mo';
		if ( is_readable( $mo ) || is_readable( substr( $mo, 0, -3 ) . '.l10n.php' ) ) {
			load_textdomain( 'dox-pos', $mo, $locale );
		}
	}
}

// El español de respaldo, también sin idioma fijado (el escritorio, los correos, las tareas programadas). Va después
// de los añadidos que cargan los suyos (el Pro, con prioridad 20 o antes): aquí solo se completa lo que les falte.
add_action( 'init', 'dox_pos_spanish_fallback', 30 );
add_action( 'change_locale', 'dox_pos_spanish_fallback', 30 );
add_action( 'pll_language_defined', 'dox_pos_spanish_fallback', 30 );
add_action( 'dox_pos_locale_switched', 'dox_pos_spanish_fallback', 30 );
function dox_pos_spanish_fallback() {
	$locale = determine_locale();
	if ( 0 === strpos( $locale, 'es_' ) ) {
		dox_pos_load_texts( $locale );
	}
}

// Lo mismo para los textos del JavaScript: sin ningún JSON del idioma (WordPress lo dice con $file en false), el nuestro.
add_filter( 'load_script_translation_file', 'dox_pos_spanish_script_file', 20, 3 );
function dox_pos_spanish_script_file( $file, $handle, $domain ) {
	if ( 'dox-pos' !== $domain || $file ) {
		return $file;
	}
	$ours = dox_pos_spanish_script_json( $handle );
	return '' !== $ours ? $ours : $file;
}

// Y si el que hay es de un paquete viejo o de otro añadido, se le completa lo que le falte.
add_filter( 'load_script_translations', 'dox_pos_spanish_script_merge', 20, 4 );
function dox_pos_spanish_script_merge( $translations, $file, $handle, $domain ) {
	$ours = 'dox-pos' === $domain ? dox_pos_spanish_script_json( $handle ) : '';
	if ( '' === $ours || $file === $ours ) {
		return $translations;
	}
	$a = json_decode( (string) $translations, true );
	$b = json_decode( (string) file_get_contents( $ours ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo del propio plugin.
	if ( ! is_array( $a ) || ! is_array( $b ) ) {
		return $translations;
	}
	// Con + y no array_merge: lo que ya venía manda.
	$a['locale_data']['messages'] = (array) ( $a['locale_data']['messages'] ?? array() ) + (array) ( $b['locale_data']['messages'] ?? array() );
	return wp_json_encode( $a );
}

/**
 * El JSON en es_ES de un script del plugin, si el idioma de ahora es un español. Lleva el md5 de la ruta del script.
 *
 * @param string $handle El script.
 * @return string La ruta, o '' si no hay.
 */
function dox_pos_spanish_script_json( $handle ) {
	if ( 0 !== strpos( determine_locale(), 'es_' ) ) {
		return '';
	}
	$script = wp_scripts()->registered[ $handle ] ?? null;
	if ( ! $script || ! preg_match( '#/(assets/js/[^?]+\.js)#', (string) $script->src, $m ) ) {
		return '';
	}
	$file = DOX_POS_PATH . 'languages/dox-pos-es_ES-' . md5( $m[1] ) . '.json';
	return is_readable( $file ) ? $file : '';
}

/**
 * ¿Siguen puestos los textos que se cargaron para este idioma? No basta con que haya algo cargado: puede ser
 * el NOOP_Translations de WordPress (no tradujo nada) o el paquete oficial solo, sin lo que completa el del plugin.
 *
 * @param string $target Locale destino.
 * @return bool
 */
function dox_pos_textdomain_ready( $target ) {
	$state = &dox_pos_locale_pin_state();
	if ( ! $state['texts'] || $state['texts'][0] !== $target ) {
		return false;
	}
	$now = $GLOBALS['l10n']['dox-pos'] ?? null;
	// Sin nada que cargar (inglés, o un idioma sin traducción), el NOOP que pone WordPress da lo mismo.
	return $now === $state['texts'][1] || ( null === $state['texts'][1] && $now instanceof NOOP_Translations );
}

// El último idioma puesto con switch_to_locale(), o false.
function dox_pos_switched_locale() {
	$switcher = $GLOBALS['wp_locale_switcher'] ?? null;
	return $switcher && method_exists( $switcher, 'get_switched_locale' ) ? $switcher->get_switched_locale() : false;
}

function dox_pos_force_locale( $target ) {
	$state  = &dox_pos_locale_pin_state();
	$target = trim( (string) $target );
	if ( '' === $target || ! preg_match( '/^[a-z]{2,3}(_[A-Z0-9]{2,3})?(_[a-zA-Z0-9]+)?$/', $target ) ) {
		return determine_locale();
	}
	// Soltamos el pin temporalmente ANTES de switch_to_locale() para que WP_Locale_Switcher no cortocircuite pensando que ya está en $target.
	$was_pinned      = $state['pinned'];
	$state['pinned'] = '';
	$prev            = determine_locale();
	// Si el paquete del núcleo existe, switch_to_locale actualiza también $wp_locale, el núcleo y WooCommerce.
	if ( $target !== $prev && function_exists( 'switch_to_locale' ) ) {
		if ( switch_to_locale( $target ) ) {
			$state['switched']++;
		}
	}
	$state['base']   = dox_pos_switched_locale();
	$state['pinned'] = $target;
	if ( null === $state['cb'] ) {
		$state['cb'] = function ( $loc ) {
			$st = &dox_pos_locale_pin_state();
			// Mientras salen correos, quien cambie de idioma después (un plugin con el del pedido, el del usuario) manda.
			if ( '' === $st['pinned'] || ( $st['mails'] > 0 && dox_pos_switched_locale() !== $st['base'] ) ) {
				return $loc;
			}
			return $st['pinned'];
		};
	}
	if ( ! has_filter( 'locale', $state['cb'] ) ) {
		add_filter( 'locale', $state['cb'], 999 );
	}
	if ( ! has_filter( 'determine_locale', $state['cb'] ) ) {
		add_filter( 'determine_locale', $state['cb'], 999 );
	}
	// Si WordPress está en en_US sin paquete es_*.mo instalado, poblamos $wp_locale en español para que wp_date()/date_i18n() nunca mezclen días/meses en inglés.
	dox_pos_patch_spanish_wp_locale();
	// Recargamos los textos de Dox POS para el idioma destino (también al volver a en_US sin paquete core .mo).
	$changed = ( $target !== $prev ) || ( '' !== $was_pinned && $target !== $was_pinned );
	if ( $changed || ! dox_pos_textdomain_ready( $target ) ) {
		dox_pos_reload_textdomain( $target );
	}
	do_action( 'dox_pos_locale_switched', $target );
	// El Pro suma sus textos en ese gancho: lo que quede es lo bueno, para no recargar en la próxima llamada.
	if ( $state['texts'] && $state['texts'][0] === $target ) {
		$state['texts'][1] = $GLOBALS['l10n']['dox-pos'] ?? null;
	}
	return determine_locale();
}

/**
 * Con el idioma fijado, el switch_to_locale( get_locale() ) de WooCommerce (antes de cada correo al cliente) no
 * apila nada, porque ya es el activo, pero su restore_previous_locale() sí desapila: se lleva el cambio de
 * dox_pos_force_locale() y los meses y los días vuelven al idioma del sitio. Si eso pasa, se vuelve a poner.
 *
 * @param string $locale   El idioma que quedó.
 * @param string $previous El que se quitó.
 */
add_action( 'restore_previous_locale', 'dox_pos_repin_locale', 10, 2 );
function dox_pos_repin_locale( $locale, $previous ) {
	$state = &dox_pos_locale_pin_state();
	if ( '' === $state['pinned'] || $previous !== $state['pinned'] || $state['switched'] < 1 ) {
		return;
	}
	$state['switched']--; // Ese cambio ya no está en la pila.
	dox_pos_force_locale( $state['pinned'] );
}

/**
 * Suelta el idioma fijado temporalmente (por ejemplo al terminar un cron) y restaura la pila de WP_Locale_Switcher
 * y los textdomains sin dejar filtros prioridad 999 colgados para otros trabajos del mismo proceso.
 */
function dox_pos_restore_locale() {
	$state           = &dox_pos_locale_pin_state();
	$was_pinned      = $state['pinned'];
	$state['pinned'] = '';
	if ( null !== $state['cb'] ) {
		remove_filter( 'locale', $state['cb'], 999 );
		remove_filter( 'determine_locale', $state['cb'], 999 );
	}
	if ( $state['wl'] && ( $GLOBALS['wp_locale'] ?? null ) === $state['wl'][0] ) {
		foreach ( $state['wl'][1] as $prop => $value ) {
			$state['wl'][0]->$prop = $value;
		}
	}
	$state['wl'] = null;
	while ( $state['switched'] > 0 ) {
		$state['switched']--;
		if ( function_exists( 'restore_previous_locale' ) ) {
			restore_previous_locale();
		}
	}
	$cur = determine_locale();
	if ( '' !== $was_pinned && $cur !== $was_pinned ) {
		dox_pos_reload_textdomain( $cur );
	}
	do_action( 'dox_pos_locale_switched', $cur );
	return $cur;
}

/**
 * Mientras salen correos no manda el idioma del teléfono ni el de la cajera (el filtro que lo fija cambia también
 * get_locale(), que es con lo que WooCommerce escribe a la clienta): se suelta y se pone el de la tienda, y en cada
 * correo a la clienta el suyo. Sin idioma fijado (wp-admin, la web) no se toca nada.
 *
 * @param int  $order_id    Pedido de un correo a la clienta que manda el plugin (el aviso de envío).
 * @param bool $from_action Lo abre una acción de WooCommerce, no el plugin con su try.
 */
function dox_pos_mail_locale_start( $order_id = 0, $from_action = false ) {
	$state            = &dox_pos_locale_pin_state();
	$state['direct'] += $from_action ? 0 : 1;
	if ( 0 === $state['mails']++ && '' !== $state['pinned'] ) {
		$state['held'] = $state['pinned'];
		dox_pos_restore_locale();
		dox_pos_mail_locale_use( dox_pos_site_locale() );
	}
	if ( $order_id ) {
		dox_pos_mail_locale_use( dox_pos_customer_locale( $order_id ) );
	}
}

function dox_pos_mail_locale_end( $from_action = false ) {
	$state            = &dox_pos_locale_pin_state();
	$state['direct'] -= $from_action ? 0 : 1;
	$state['mails']   = max( 0, $state['mails'] - 1 );
	if ( 0 === $state['mails'] ) {
		dox_pos_mail_locale_close();
	}
}

// Vuelve el idioma del teléfono.
function dox_pos_mail_locale_close() {
	$state          = &dox_pos_locale_pin_state();
	$held           = $state['held'];
	$state['order'] = 0;
	if ( '' !== $held ) {
		$state['held'] = '';
		dox_pos_restore_locale();
		dox_pos_force_locale( $held );
	}
}

// Pone el idioma de un correo. Con WPML decide WPML, y si otro plugin ya cambió de idioma por su cuenta, se respeta.
function dox_pos_mail_locale_use( $locale ) {
	$state = &dox_pos_locale_pin_state();
	if ( '' === $state['held'] || defined( 'ICL_SITEPRESS_VERSION' ) || ( '' !== $state['pinned'] && dox_pos_switched_locale() !== $state['base'] ) ) {
		return;
	}
	dox_pos_force_locale( $locale );
}

/**
 * Si otro plugin lanza una excepción mientras sale un correo, WooCommerce la atrapa y el cierre no corre. doing_action()
 * no sirve para saberlo: do_action() tampoco llega a quitar la acción de su lista. Se mira la pila de llamadas de verdad.
 *
 * @param int $current Cuántas de esas acciones pueden estar en marcha sin que haya nada colgado (la que abre ahora).
 */
function dox_pos_mail_locale_recover( $current = 0 ) {
	$state = &dox_pos_locale_pin_state();
	if ( $state['mails'] <= $state['direct'] ) {
		return;
	}
	$running = 0;
	foreach ( debug_backtrace( 0 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		$running += empty( $frame['class'] ) && in_array( $frame['function'], array( 'do_action', 'do_action_ref_array' ), true ) && isset( $state['actions'][ (string) ( $frame['args'][0] ?? '' ) ] ) ? 1 : 0;
	}
	if ( $running > $current ) {
		return;
	}
	$state['mails'] = $state['direct'];
	if ( 0 === $state['mails'] ) {
		dox_pos_mail_locale_close();
	}
}

// Al atrapar la excepción, WooCommerce deja una nota en el pedido: ahí mismo vuelve el idioma, antes de armar la respuesta.
add_action( 'woocommerce_order_note_added', 'dox_pos_mail_locale_recover', 10, 0 );

function dox_pos_mail_action_start( $first = null ) {
	dox_pos_mail_locale_recover( 1 );
	dox_pos_mail_locale_start( 0, true );
	// El pedido de este correo: las de estado mandan su número y la de la nota a la clienta, un arreglo.
	$id = is_array( $first ) ? ( $first['order_id'] ?? 0 ) : $first;
	if ( is_numeric( $id ) && $id ) {
		$state          = &dox_pos_locale_pin_state();
		$state['order'] = (int) $id;
	}
}

function dox_pos_mail_action_end() {
	dox_pos_mail_locale_end( true );
}

// Cada correo de WooCommerce pregunta esto antes de escribirse: a la clienta en su idioma y al administrador en el de la tienda.
add_filter( 'woocommerce_allow_switching_email_locale', 'dox_pos_mail_locale_for', PHP_INT_MAX, 2 );
function dox_pos_mail_locale_for( $allow, $email = null ) {
	$state = &dox_pos_locale_pin_state();
	if ( '' !== $state['held'] && $email instanceof WC_Email ) {
		dox_pos_mail_locale_use( $email->is_customer_email() ? dox_pos_customer_locale( $state['order'] ) : dox_pos_site_locale() );
	}
	return $allow;
}

// Envuelve los correos de WooCommerce (pedido nuevo, apartado, anulado, restaurado, reembolso, existencias) desde antes
// de que se envíen o se encolen hasta después.
add_filter( 'woocommerce_email_actions', 'dox_pos_mail_locale_actions', PHP_INT_MAX );
function dox_pos_mail_locale_actions( $actions ) {
	$state = &dox_pos_locale_pin_state();
	foreach ( (array) $actions as $action ) {
		$state['actions'][ $action ] = true;
		add_action( $action, 'dox_pos_mail_action_start', PHP_INT_MIN, 1 );
		add_action( $action, 'dox_pos_mail_action_end', PHP_INT_MAX, 0 );
	}
	return $actions;
}

/**
 * Nada de caché para esta página: ni LiteSpeed, ni Cloudflare, ni buscadores.
 */
function dox_pos_no_cache() {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	do_action( 'litespeed_control_set_nocache', 'dox-pos' );
	nocache_headers();
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
	header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
}

/**
 * Procesa el formulario de entrada. Los campos se llaman como en wp-login.php
 * (log, pwd, rememberme) para que wp_signon() los lea exactamente igual que el
 * login de WordPress. Devuelve el mensaje de error, o redirige si entró.
 *
 * @return string
 */
function dox_pos_handle_login() {
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'dox_pos_login' ) ) {
		return __( 'The page expired. Please try again.', 'dox-pos' );
	}
	// Conservamos correos con "+" (como ana+caja@gmail.com), igual que wp-login.php.
	$log = trim( sanitize_text_field( wp_unslash( $_POST['log'] ?? '' ) ) );
	$pwd = (string) wp_unslash( $_POST['pwd'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Contraseña cruda para wp_authenticate.
	// Tope por IP + usuario (10 intentos fallidos en 15 min) para no bloquear a toda la tienda si comparten Wi-Fi o Cloudflare.
	$ip       = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	$rl_key   = 'dox_pos_rl_' . md5( $ip . '|' . strtolower( $log ) );
	$attempts = (int) get_transient( $rl_key );
	if ( $attempts >= 10 ) {
		return __( 'Too many failed attempts. Wait a few minutes and try again.', 'dox-pos' );
	}
	// Autenticamos primero sin crear cookie ni token: un usuario sin acceso a caja nunca abre sesión ni invalida las suyas de la tienda.
	$auth = wp_authenticate( $log, $pwd );
	if ( is_wp_error( $auth ) ) {
		set_transient( $rl_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );
		return __( 'Wrong username or password, or your user does not have access to the register.', 'dox-pos' );
	}
	// La misma respuesta que con la clave mal, y cuenta como intento: si no, aquí se probarían las claves de los clientes de la tienda.
	if ( ! user_can( $auth, DOX_POS_CAP ) ) {
		set_transient( $rl_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );
		return __( 'Wrong username or password, or your user does not have access to the register.', 'dox-pos' );
	}
	$user = wp_signon(
		array(
			'user_login'    => $log,
			'user_password' => $pwd,
			'remember'      => ! empty( $_POST['rememberme'] ),
		),
		is_ssl()
	);
	if ( is_wp_error( $user ) ) {
		set_transient( $rl_key, $attempts + 1, 15 * MINUTE_IN_SECONDS );
		return __( 'Wrong username or password, or your user does not have access to the register.', 'dox-pos' );
	}
	delete_transient( $rl_key );
	wp_safe_redirect( dox_pos_url() );
	exit;
}

/**
 * ¿Hay otro plugin que da códigos de un solo uso por correo? Dox POS no los envía:
 * los pide por estos filtros (Dox Care, de Dox Studio, los implementa). Sin ese
 * plugin, la caja solo pide usuario y contraseña, como siempre.
 *
 * El contrato de los filtros, para quien los implemente:
 * - dox_pos_login_code_send( $result, $login, $cap ): envía un código solo si la cuenta
 *   tiene el permiso $cap (el de usar la caja), y responde igual exista o no, para no
 *   delatar cuentas. Devuelve true, o WP_Error para mostrar un error.
 * - dox_pos_login_code_verify( $result, $login, $code, $cap ): comprueba el código y,
 *   si vale y la cuenta tiene $cap, ABRE LA SESIÓN y devuelve ese WP_User. Si no,
 *   WP_Error. Dox POS comprueba después la sesión real, no solo lo que se devuelve.
 *
 * @return bool
 */
function dox_pos_login_code_enabled() {
	return (bool) apply_filters( 'dox_pos_login_code_enabled', false );
}

/**
 * Procesa los dos pasos de entrar con código: enviarlo y comprobarlo.
 * Devuelve [ error, paso, usuario escrito ], o redirige si entró.
 *
 * @return array
 */
function dox_pos_handle_code_login() {
	$login = sanitize_text_field( wp_unslash( is_scalar( $_POST['log'] ?? '' ) ? ( $_POST['log'] ?? '' ) : '' ) );
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'dox_pos_code' ) ) {
		return array( __( 'The page expired. Please try again.', 'dox-pos' ), 'ask', $login );
	}
	$unavailable = new WP_Error( 'dox_pos_code', __( 'Signing in with a code is not available. Use your password.', 'dox-pos' ) );

	// El paso va en un campo oculto y no en el nombre del botón: con Enter, algunos
	// navegadores no mandan el botón.
	$step = sanitize_key( is_scalar( $_POST['step'] ?? '' ) ? wp_unslash( $_POST['step'] ?? '' ) : '' );
	if ( 'verify' !== $step ) {
		$sent = apply_filters( 'dox_pos_login_code_send', $unavailable, $login, DOX_POS_CAP );
		if ( is_wp_error( $sent ) ) {
			return array( $sent->get_error_message(), 'ask', $login );
		}
		return array( '', 'code', $login );
	}

	$code = sanitize_text_field( wp_unslash( is_scalar( $_POST['code'] ?? '' ) ? ( $_POST['code'] ?? '' ) : '' ) );
	$user = apply_filters( 'dox_pos_login_code_verify', $unavailable, $login, $code, DOX_POS_CAP );
	if ( ! $user instanceof WP_User ) {
		return array( is_wp_error( $user ) ? $user->get_error_message() : $unavailable->get_error_message(), 'code', $login );
	}
	// Se decide con la sesión que de verdad quedó abierta, no con lo que devolvió el filtro.
	$current = wp_get_current_user();
	if ( ! $current->exists() || $current->ID !== $user->ID ) {
		// El filtro devolvió una cuenta que no es la de la sesión: no se toca la sesión de
		// nadie (podría ser la de otro cajero en este navegador), solo no se deja pasar.
		return array( __( 'That user does not have access to the register.', 'dox-pos' ), 'ask', '' );
	}
	if ( ! user_can( $current, DOX_POS_CAP ) ) {
		// wp_logout() no sirve aquí: busca la sesión en la cookie de esta petición, que
		// todavía no la trae. Se cierran las sesiones de esa cuenta y se borra la cookie.
		WP_Session_Tokens::get_instance( $current->ID )->destroy_all();
		wp_clear_auth_cookie();
		wp_set_current_user( 0 );
		return array( __( 'That user does not have access to the register.', 'dox-pos' ), 'ask', '' );
	}
	wp_safe_redirect( dox_pos_url() );
	exit;
}

/**
 * El enlace para salir.
 *
 * @return string
 */
function dox_pos_logout_url() {
	return add_query_arg(
		array(
			'salir'    => 1,
			'_wpnonce' => wp_create_nonce( 'dox_pos_logout' ),
		),
		dox_pos_url()
	);
}

/**
 * El logo: el del ajuste, o el del sitio.
 *
 * @return string URL, o vacío.
 */
function dox_pos_logo_url() {
	$url = get_option( 'dox_pos_logo', '' );
	if ( ! $url ) {
		$url = dox_pos_site_logo_url();
	}
	return (string) apply_filters( 'dox_pos_logo_url', $url ? $url : '' );
}

/**
 * El logo del sitio, esté donde esté: el de Apariencia > Personalizar (custom_logo), que es donde lo
 * dejan los temas del directorio, los de bloques y Elementor; o, si el tema lo guarda en sus propias
 * opciones (UiCore, Flatsome, WoodMart, Avada, Divi), el que tenga ahí. Vacío si no hay ninguno.
 *
 * @return string URL, o vacío.
 */
function dox_pos_site_logo_url() {
	$id  = (int) get_theme_mod( 'custom_logo' );
	$url = $id ? (string) wp_get_attachment_image_url( $id, 'full' ) : '';
	if ( '' === $url ) {
		// [opción, clave]: cada tema lo guarda como URL, como id del adjunto o como array con url o id.
		$places = array(
			array( 'uicore_theme_options', 'logo' ), // UiCore.
			array( 'flatsome_options', 'site_logo' ), // Flatsome.
			array( 'woodmart_options', 'logo' ), // WoodMart.
			array( 'fusion_options', 'logo' ), // Avada.
			array( 'et_divi', 'divi_logo' ), // Divi.
		);
		foreach ( $places as $p ) {
			$o = get_option( $p[0] );
			if ( is_array( $o ) && isset( $o[ $p[1] ] ) ) {
				$url = dox_pos_logo_from_value( $o[ $p[1] ] );
				if ( '' !== $url ) {
					break;
				}
			}
		}
	}
	return (string) apply_filters( 'dox_pos_site_logo_url', $url );
}

/**
 * El icono del sitio para la pestaña del navegador y para cuando la caja se añade a la pantalla de
 * inicio del teléfono.
 *
 * No se usa wp_site_icon() a propósito: su filtro site_icon_meta_tags lo vacían temas que ponen el
 * suyo dentro de wp_head (UiCore lo hace: devuelve un array vacío siempre), y la caja es una página
 * fuera del tema que no llama a wp_head, así que se quedaba sin icono ninguno. Aquí se lee la URL
 * directamente, y si WordPress no tiene icono propio se busca el del tema, como con el logo.
 *
 * @param int $size El lado en píxeles que se pide.
 * @return string URL, o vacío.
 */
function dox_pos_site_icon_url( $size = 512 ) {
	$url = has_site_icon() ? (string) get_site_icon_url( $size ) : '';
	if ( '' === $url ) {
		// [opción, clave]: donde guardan su icono los temas que no usan el de WordPress.
		$places = array(
			array( 'uicore_theme_options', 'fav' ), // UiCore.
			array( 'flatsome_options', 'favicon' ), // Flatsome.
			array( 'woodmart_options', 'favicon' ), // WoodMart.
			array( 'fusion_options', 'favicon' ), // Avada.
			array( 'et_divi', 'divi_favicon' ), // Divi.
		);
		foreach ( $places as $p ) {
			$o = get_option( $p[0] );
			if ( is_array( $o ) && isset( $o[ $p[1] ] ) ) {
				$url = dox_pos_logo_from_value( $o[ $p[1] ] );
				if ( '' !== $url ) {
					break;
				}
			}
		}
	}
	return (string) apply_filters( 'dox_pos_site_icon_url', $url, $size );
}

/**
 * Una URL a partir de lo que un tema guarda como logo: la URL misma, el id del adjunto, o un array
 * con "url" o "id" dentro.
 *
 * @param mixed $v Lo guardado.
 * @return string
 */
function dox_pos_logo_from_value( $v ) {
	if ( is_array( $v ) ) {
		$v = ! empty( $v['url'] ) ? $v['url'] : ( ! empty( $v['id'] ) ? $v['id'] : '' );
	}
	if ( is_numeric( $v ) ) {
		return (int) $v > 0 ? (string) wp_get_attachment_image_url( (int) $v, 'full' ) : '';
	}
	$v = trim( (string) $v );
	return preg_match( '#^(https?:)?//|^/#', $v ) ? esc_url_raw( $v ) : '';
}

/**
 * Encola lo que usa la pantalla: la hoja de estilo con los colores de la marca como CSS en línea,
 * las fuentes (solo si la tienda encendió el interruptor de Google Fonts) y, con $cfg, el JS de la
 * caja con su configuración delante. La caja es una página completa fuera del tema, así que no llama
 * a wp_head() ni a wp_footer() (arrastrarían todo lo del tema y de los demás plugins): imprime solo
 * esta cola, con wp_print_styles() en la cabecera y wp_print_scripts() al final de la plantilla.
 *
 * @param array|null $cfg Lo que va al navegador, o null en el login (que no lleva JS).
 */
function dox_pos_enqueue_caja( $cfg = null ) {
	// Con la fecha de los archivos, como en la página de ajustes: volver a subir la misma versión a una tienda
	// (al probar antes de publicar) no deja el JS viejo en la caché del navegador ni en la de Cloudflare.
	$ver = DOX_POS_VERSION . '.' . (int) filemtime( DOX_POS_PATH . 'assets/css/caja.css' ) . (int) filemtime( DOX_POS_PATH . 'assets/js/caja.js' );
	if ( dox_pos_fonts_on() ) {
		wp_enqueue_style( 'dox-pos-fonts', dox_pos_fonts_url(), array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- La hoja de Google lleva su propia versión.
	}
	wp_enqueue_style( 'dox-pos-caja', DOX_POS_URL . 'assets/css/caja.css', array(), $ver );
	wp_add_inline_style( 'dox-pos-caja', dox_pos_theme_css() );
	if ( null === $cfg ) {
		return;
	}
	dox_pos_counter_register_ticket(); // ticket.js trae el código de barras: el ticket del Mostrador y las etiquetas de Productos.
	wp_enqueue_script( 'dox-pos-caja', DOX_POS_URL . 'assets/js/caja.js', array( 'wp-i18n', 'dox-pos-ticket' ), $ver, true );
	wp_set_script_translations( 'dox-pos-caja', 'dox-pos', is_dir( DOX_POS_PATH . 'languages' ) ? DOX_POS_PATH . 'languages' : '' ); // Los textos del JS: del paquete de idioma de WordPress.org (o de Loco Translate); languages/ solo existe en el repo.
	wp_add_inline_script( 'dox-pos-caja', 'window.DOX_POS = ' . wp_json_encode( $cfg ) . ';', 'before' );
	if ( ! empty( $cfg['bulk_edit'] ) || ! empty( $cfg['coupon_editor'] ) ) {
		$tools_ver = $ver . '.' . (int) filemtime( DOX_POS_PATH . 'assets/js/catalog-tools.js' ) . (int) filemtime( DOX_POS_PATH . 'assets/css/catalog-tools.css' );
		wp_enqueue_style( 'dox-pos-catalog-tools', DOX_POS_URL . 'assets/css/catalog-tools.css', array( 'dox-pos-caja' ), $tools_ver );
		wp_enqueue_script( 'dox-pos-catalog-tools', DOX_POS_URL . 'assets/js/catalog-tools.js', array( 'dox-pos-caja' ), $tools_ver, true );
		wp_localize_script( 'dox-pos-catalog-tools', 'DoxCatalogLabels', require DOX_POS_PATH . 'includes/catalog-tools-labels.php' );
	}
	// El QR para conectar la app del teléfono (includes/app.php); la librería lo dibuja aquí, sin servicios de fuera.
	if ( ! dox_pos_app_enabled() ) {
		return;
	}
	wp_enqueue_script( 'dox-pos-qrcode', DOX_POS_URL . 'assets/vendor/qrcode-generator/qrcode.js', array(), '1.4.4', true );
	wp_enqueue_script( 'dox-pos-app-qr', DOX_POS_URL . 'assets/js/app-qr.js', array( 'dox-pos-caja', 'dox-pos-qrcode', 'wp-i18n' ), $ver . (int) filemtime( DOX_POS_PATH . 'assets/js/app-qr.js' ), true );
	wp_add_inline_script( 'dox-pos-app-qr', 'window.DOX_POS_QR = ' . wp_json_encode( dox_pos_app_window_hints() ) . ';', 'before' );
	wp_set_script_translations( 'dox-pos-app-qr', 'dox-pos', is_dir( DOX_POS_PATH . 'languages' ) ? DOX_POS_PATH . 'languages' : '' );
}

/**
 * La línea que arranca la caja, como script en línea de WordPress. Va en un handle sin archivo
 * (dox-pos-start) que depende de todo lo encolado para la caja, el de caja.js y los de los añadidos,
 * así que se imprime el último, cuando los añadidos ya se engancharon a los eventos. La plantilla
 * lo llama después del gancho dox_pos_scripts. No se espera a DOMContentLoaded a propósito: los
 * optimizadores que retrasan el JS lo disparan antes de tiempo o fingen readyState.
 */
function dox_pos_enqueue_start() {
	$deps = array_values( array_diff( dox_pos_assets( 'script' ), array( 'dox-pos-start' ) ) );
	wp_register_script( 'dox-pos-start', false, $deps, DOX_POS_VERSION, true );
	wp_add_inline_script( 'dox-pos-start', 'window.DoxPOS && window.DoxPOS.arrancar();' );
	wp_enqueue_script( 'dox-pos-start' );
}

/**
 * Qué se imprime en la caja: lo encolado por el plugin y por sus añadidos (todo lo que empieza por
 * "dox-pos"), y nada más. La cola trae también lo de la barra de administración y lo de otros
 * plugins que encolan pronto, y esta pantalla es una página aparte: no tiene por qué cargarlo.
 * Un añadido con otro prefijo se apunta con el filtro dox_pos_assets.
 *
 * @param string $type style | script.
 * @return string[]
 */
function dox_pos_assets( $type ) {
	$q   = 'style' === $type ? wp_styles() : wp_scripts();
	$out = array();
	foreach ( (array) $q->queue as $handle ) {
		if ( 0 === strpos( $handle, 'dox-pos' ) ) {
			$out[] = $handle;
		}
	}
	return (array) apply_filters( 'dox_pos_assets', $out, $type );
}

/**
 * El <head> común de la caja y del login: título, el icono del sitio, el color de la barra del
 * navegador y las hojas de estilo ya encoladas.
 */
function dox_pos_head() {
	$colors = dox_pos_colors();
	?>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
	<?php
	// En el iPhone y el iPad, Safari amplía la página al tocar un campo con letra de menos de 16 px y no
	// vuelve: la caja quedaba más grande, cortada y con la barra de abajo debajo de la de Safari. Con
	// maximum-scale=1 no amplía solo, y se sigue pudiendo ampliar con dos dedos. Solo ahí: en Android
	// impediría ampliar.
	wp_print_inline_script_tag( 'if(/iPhone|iPad|iPod/.test(navigator.userAgent)||(navigator.platform==="MacIntel"&&navigator.maxTouchPoints>1)){var m=document.querySelector(\'meta[name="viewport"]\');if(m)m.content+=",maximum-scale=1";}' );
	?>
	<meta name="robots" content="noindex,nofollow,noarchive">
	<?php
	// La barra del teléfono, del color de la de la caja; en modo oscuro, el de la barra oscura.
	$look     = dox_pos_appearance();
	$dark_bar = 'light' === $look ? '' : ( dox_pos_theme_dark_vars( $colors )['--bar'] ?? '' );
	if ( 'auto' === $look && $dark_bar ) {
		printf( '<meta name="theme-color" media="(prefers-color-scheme: light)" content="%s">' . "\n", esc_attr( $colors['bar'] ) );
		printf( '<meta name="theme-color" media="(prefers-color-scheme: dark)" content="%s">' . "\n", esc_attr( $dark_bar ) );
	} else {
		printf( '<meta name="theme-color" content="%s">' . "\n", esc_attr( 'dark' === $look && $dark_bar ? $dark_bar : $colors['bar'] ) );
	}
	?>
	<title><?php echo esc_html( dox_pos_screen_name() . ' · ' . dox_pos_brand_name() ); ?></title>
	<?php
	$icon = dox_pos_site_icon_url( 512 );
	if ( '' !== $icon ) {
		$small = dox_pos_site_icon_url( 32 );
		printf( '<link rel="icon" href="%s" sizes="32x32">' . "\n", esc_url( $small ? $small : $icon ) );
		printf( '<link rel="icon" href="%s" sizes="192x192">' . "\n", esc_url( $icon ) );
		printf( '<link rel="apple-touch-icon" href="%s">' . "\n", esc_url( dox_pos_site_icon_url( 180 ) ?: $icon ) ); // Al añadirla a la pantalla de inicio.
	}
	wp_print_styles( dox_pos_assets( 'style' ) ); // Solo lo de la caja (y la hoja de Google Fonts, si la tienda la encendió).
	do_action( 'dox_pos_head' ); // Hojas de estilo de los añadidos.
}

/**
 * Lo que el JS necesita saber para trabajar.
 *
 * @return array
 */
function dox_pos_js_config() {
	$actor_id = dox_pos_actor_id();
	$user     = $actor_id > 0 ? dox_pos_actor() : null;
	$country  = dox_pos_country();
	$payments = array();
	foreach ( dox_pos_payment_methods() as $key => $m ) {
		$payments[] = array( 'key' => $key, 'title' => $m['title'], 'paid' => ! empty( $m['paid'] ) ); // paid: entra ya (sirve para un abono).
	}
	$cfg = array(
		'rest'            => esc_url_raw( rest_url( 'dox-pos/v1/' ) ),
		'nonce'           => wp_create_nonce( 'wp_rest' ),
		'locale'          => determine_locale(),                           // El idioma de la pantalla: viaja en X-Dox-Locale para que la API responda en el mismo.
		'user'            => $user instanceof WP_User && $user->exists() ? ( $user->display_name ? $user->display_name : $user->user_login ) : '',
		'user_id'         => $actor_id,
		'logout'          => dox_pos_logout_url(),
		'site'            => dox_pos_brand_name(),
		'screen'          => dox_pos_screen_name(),
		'channels'        => dox_pos_channels(),
		'payments'        => $payments,
		'default_payment' => dox_pos_default_payment(),
		'carriers'        => dox_pos_carriers(),                            // [{name, url}] para el modal de envío.
		'ship_email'      => dox_pos_ship_email_on(),                       // ¿Se le manda correo a la clienta al marcar enviado?
		'customer_langs'  => dox_pos_customer_languages(),                  // [{locale, name}] si la tienda tiene dos o más idiomas: en cuál se le escribe a la clienta.
		'messaging'       => dox_pos_messaging(),                           // "whatsapp" o "sms": por dónde se le escribe a la clienta.
		'messaging_name'  => dox_pos_messaging_name(),                      // Cómo se llama en los botones ("WhatsApp" o "Text message").
		'state_label'     => dox_pos_state_label(),
		'postcode'        => dox_pos_postcode_label(),                     // El rótulo del código postal, o vacío en los países que no lo usan (Colombia): la venta solo lo pregunta si lo hay.
		'tax_id'          => array(
			'enabled'  => dox_pos_tax_id_settings()['enabled'],
			'required' => dox_pos_tax_id_settings()['required'],
			'label'    => dox_pos_tax_id_settings()['label'],
		),
		'states'          => function_exists( 'WC' ) ? WC()->countries->get_states( $country ) : array(),
		'cities'          => dox_pos_cities(),
		'money'           => dox_pos_money_format(),
		'currency'        => strtoupper( dox_pos_currency() ),            // El código de la moneda de la caja: los importes de un pedido de otra moneda lo llevan al lado.
		'tax_extra'       => wc_tax_enabled() && ! wc_prices_include_tax(),     // Los precios van sin impuesto: el pedido lo suma al guardarse.
		'low_stock'       => max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) ), // Pocas unidades: el umbral de WooCommerce (Inventario).
		'paper'           => in_array( $country, array( 'US', 'CA', 'MX', 'CO', 'CL', 'VE', 'CR', 'GT', 'SV', 'HN', 'NI', 'PA', 'DO', 'PR', 'PH' ), true ) ? 'letter' : 'a4', // Las hojas de etiquetas: carta en América (salvo Argentina, Perú...), A4 en el resto.
		'hold_hours'      => dox_pos_hold_default_hours(),                 // El plazo con que empieza un apartado, en horas (0: sin vencer).
		'products'        => dox_pos_actor_can( dox_pos_products_cap() ), // ¿Ve la pestaña "Productos"?
		'can_trash'       => dox_pos_trash_allowed(),                      // ¿Manda productos a la papelera y los restaura desde la caja? (quien puede borrar productos, con la papelera encendida)
		'history_full'    => dox_pos_history_full(),                      // ¿Ve todo el historial, o solo sus ventas de hoy?
		'open_tab'        => dox_pos_history_full() && dox_pos_open_panel() ? 'panel' : '', // Sin # al entrar: quien administra cae en el Panel, si el ajuste lo dice.
		'losses'          => dox_pos_can_see_losses(),                    // ¿Anota y ve las pérdidas de los pedidos? (administradores y gerentes)
		'writeoff'        => dox_pos_can_see_losses() ? dox_pos_writeoff_reasons() : array(), // Los motivos para dar de baja lo dañado o perdido (vacío: no puede).
		'credit'          => array( 'fee' => dox_pos_exchange_fee(), 'manage' => dox_pos_actor_can( 'manage_woocommerce' ) ), // El saldo a favor: el cargo por cambio y si devuelve al saldo y ajusta (quien administra).
		'backdate'        => dox_pos_actor_can( 'manage_woocommerce' ) ? dox_pos_backdate_window() + array( 'offset' => wp_timezone()->getOffset( new DateTime( 'now' ) ) ) : null, // "Venta de otro día": los días que admite {min, max} y el desfase de la tienda en segundos (la caja recalcula la ventana al abrirla; solo quien administra, si no null).
		'margin_good'     => 40,                                          // La ganancia sale en verde desde este margen; el Pro pone el de sus ajustes.
		'margin_low'      => 20,                                          // Y en rojo por debajo de este.
		'costs'           => dox_pos_can_see_costs(),                     // ¿Ve costos y ganancia? (administradores y gerentes, con los costos encendidos)
		'units'           => array( 'weight' => dox_pos_weight_unit(), 'dimension' => dox_pos_dimension_unit() ), // Las unidades de la tienda, para el peso y las medidas del producto.
		'shipping_setup'  => dox_pos_can_manage_shipping(),               // ¿Pone los costos de envío desde la caja? (el engranaje: administradores y gerentes)
		'settings_url'    => dox_pos_can_manage_shipping() ? admin_url( 'admin.php?page=dox-pos' ) : '', // "Todos los ajustes", en el mismo engranaje.
		'url'             => dox_pos_url(),
		'memory'          => home_url( '/' . dox_pos_slug() . '/' ),       // Con qué se guardan en el navegador la venta a medias y las pendientes: no cambia con el tipo de enlaces permanentes.
		'today'           => wp_date( 'Y-m-d' ),                          // El día de la tienda, para los periodos.
		'max_upload'      => (int) wp_max_upload_size(),
		'max_px'          => (int) dox_pos_products_settings()['max_px'], // El lado mayor con el que se guardan las fotos: el teléfono ya las manda a esa medida.
		'version'         => DOX_POS_VERSION,
	);
	return apply_filters( 'dox_pos_cfg', $cfg ); // Los añadidos meten lo suyo (el Pro: assistant, ai_ready, demo).
}

/**
 * Un hueco del formulario de producto de la caja para los añadidos (el Pro: pestañas de idioma, precios por zona).
 * Los huecos: name_before, name_after (dentro del campo del nombre), price_after, short_before, short_after (dentro del
 * campo de la descripción corta) y description_after (dentro del campo de la descripción). Lo que el filtro devuelve es
 * HTML ya escapado por quien lo arma: solo lo registra código de otro plugin, nunca llega de un formulario.
 *
 * @param string $slot Nombre del hueco.
 * @param array  $cfg  Lo mismo que lleva window.DoxPOS.cfg.
 */
function dox_pos_product_form_slot( $slot, $cfg ) {
	echo apply_filters( 'dox_pos_product_form_fields', '', (string) $slot, (array) $cfg ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML de un añadido, escapado por él.
}
