<?php
/**
 * El rol "caja" y el permiso que abre la puerta.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Crea el rol "caja" (solo puede usar la caja) y da el permiso a administradores
 * y gerentes de tienda. Se ejecuta al activar; repetirlo no hace daño.
 */
function dox_pos_install_roles() {
	$role = get_role( 'caja' );
	if ( ! $role ) {
		$role = add_role( 'caja', __( 'Cashier', 'dox-pos' ), array( 'read' => true ) );
	}
	if ( $role ) {
		$role->add_cap( DOX_POS_CAP );
	}
	dox_pos_install_counter_role();
	foreach ( array( 'administrator', 'shop_manager' ) as $name ) {
		$r = get_role( $name );
		if ( $r ) {
			$r->add_cap( DOX_POS_CAP );
		}
	}
}

/**
 * ¿Este usuario es solo de caja? Tiene el rol y ningún permiso de edición.
 *
 * @param WP_User|null $user Por defecto, el usuario actual.
 * @return bool
 */
function dox_pos_is_cashier_only( $user = null ) {
	$user = $user instanceof WP_User ? $user : wp_get_current_user();
	if ( ! $user || ! $user->exists() ) {
		return false;
	}
	return array_intersect( array( 'caja', DOX_POS_COUNTER_ROLE ), (array) $user->roles )
		&& ! user_can( $user, 'edit_posts' )
		&& ! user_can( $user, 'manage_woocommerce' );
}

/**
 * Quien es solo de caja no entra a wp-admin: se le manda a la caja.
 */
add_action( 'admin_init', 'dox_pos_lock_admin' );
function dox_pos_lock_admin() {
	if ( wp_doing_ajax() || ! dox_pos_is_cashier_only() ) {
		return;
	}
	wp_safe_redirect( dox_pos_url() );
	exit;
}

/**
 * Sin barra de administración para quien es solo de caja.
 *
 * @param bool $show Lo que WordPress iba a hacer.
 * @return bool
 */
add_filter( 'show_admin_bar', 'dox_pos_hide_admin_bar' );
function dox_pos_hide_admin_bar( $show ) {
	return dox_pos_is_cashier_only() ? false : $show;
}

/**
 * Si entra por el login normal de WordPress, quien es solo de caja acaba en la caja.
 *
 * @param string           $redirect_to A dónde iba.
 * @param string           $requested   Lo que pidió.
 * @param WP_User|WP_Error $user        El usuario que entró.
 * @return string
 */
add_filter( 'login_redirect', 'dox_pos_login_redirect', 10, 3 );
function dox_pos_login_redirect( $redirect_to, $requested, $user ) {
	if ( $user instanceof WP_User && dox_pos_is_cashier_only( $user ) ) {
		return dox_pos_url();
	}
	return $redirect_to;
}

/**
 * El rol "Cajero de mostrador": solo cobra en el Mostrador de la tienda física. No ve Vender,
 * Inventario, Pedidos ni los informes, y la API tampoco le deja hacer esas cosas por detrás
 * (dox_pos_counter_only_allows). El rol "Caja" sigue igual para quien vende por chat.
 */
const DOX_POS_COUNTER_ROLE = 'caja_mostrador';
function dox_pos_install_counter_role() {
	$role = get_role( DOX_POS_COUNTER_ROLE );
	if ( ! $role ) {
		$role = add_role( DOX_POS_COUNTER_ROLE, __( 'Counter cashier', 'dox-pos' ), array( 'read' => true ) );
	}
	if ( $role ) {
		$role->add_cap( DOX_POS_CAP );
	}
}

/**
 * Actor efectivo de la caja: el cajero identificado por PIN en Mostrador Pro o el usuario de WordPress.
 *
 * @return WP_User
 */
function dox_pos_actor() {
	if ( function_exists( 'dox_pos_counter_actor' ) ) {
		return dox_pos_counter_actor();
	}
	$u = apply_filters( 'dox_pos_counter_actor', wp_get_current_user() );
	return $u instanceof WP_User && $u->exists() ? $u : wp_get_current_user();
}

/**
 * ¿Es una petición REST de las rutas exclusivas de Ajustes en wp-admin lanzada por un administrador?
 * La cabecera X-Dox-Admin lleva un nonce que solo se imprime dentro de wp-admin (nunca en /pos/),
 * y además se limita estrictamente a las 5 rutas de ajustes para que nunca pueda eludir el PIN en la caja.
 *
 * @param string $sub Subruta opcional bajo /dox-pos/v1 (ej. /settings/slug).
 * @return bool
 */
function dox_pos_is_wp_admin_rest( $sub = '' ) {
	if ( ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! current_user_can( 'manage_woocommerce' ) ) {
		return false;
	}
	$tok = isset( $_SERVER['HTTP_X_DOX_ADMIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_DOX_ADMIN'] ) ) : '';
	if ( '' === $tok || ! wp_verify_nonce( $tok, 'dox_pos_admin_rest' ) ) {
		return false;
	}
	$path = '' !== $sub ? $sub : (string) ( $GLOBALS['wp']->query_vars['rest_route'] ?? '' );
	if ( '' === $path && isset( $_SERVER['REQUEST_URI'] ) ) {
		$path = (string) wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
	}
	$path = strtolower( untrailingslashit( $path ) );
	if ( false !== strpos( $path, '/dox-pos/v1/' ) ) {
		$path = substr( $path, strpos( $path, '/dox-pos/v1/' ) + strlen( '/dox-pos/v1' ) );
	}
	return (bool) preg_match( '#^/(settings/slug|counter/terminal/readers|assistant/test|demo(?:/(?:on|off))?|notices/international)$#', $path );
}

/**
 * ID del actor efectivo (0 si el modo PIN está activo pero bloqueado, fallando cerrado).
 *
 * @return int
 */
function dox_pos_actor_id() {
	if ( 0 === get_current_user_id() ) {
		return 0;
	}
	if ( ( is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) || dox_pos_is_wp_admin_rest() ) {
		return get_current_user_id();
	}
	if ( apply_filters( 'dox_pos_counter_pin_active', false ) && ! apply_filters( 'dox_pos_counter_pin_unlocked', false ) ) {
		return 0;
	}
	$u = dox_pos_actor();
	return $u instanceof WP_User && $u->exists() ? (int) $u->ID : 0;
}

/**
 * Comprueba una capacidad sobre el actor efectivo (PIN en Mostrador Pro o sesión WordPress).
 * Respeta WP-Cron (usuario 0 con filtros de capacidad temporales) y pantallas wp-admin.
 *
 * @param string $cap     Capacidad de WordPress (ej. manage_woocommerce, delete_post).
 * @param mixed  ...$args Argumentos opcionales (ej. ID de post).
 * @return bool
 */
function dox_pos_actor_can( $cap, ...$args ) {
	if ( 0 === get_current_user_id() ) {
		return current_user_can( $cap, ...$args );
	}
	if ( ( is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) || dox_pos_is_wp_admin_rest() ) {
		return current_user_can( $cap, ...$args );
	}
	if ( apply_filters( 'dox_pos_counter_pin_active', false ) && ! apply_filters( 'dox_pos_counter_pin_unlocked', false ) ) {
		if ( DOX_POS_CAP !== $cap ) {
			return false;
		}
	}
	$u = dox_pos_actor();
	return $u instanceof WP_User && $u->exists() && user_can( $u, $cap, ...$args );
}

/**
 * ¿Este usuario solo cobra en el Mostrador? Tiene el rol y nada que le dé más (gerente, editor).
 * Sin parámetro evalúa al actor efectivo (cajero del PIN si el modo PIN está activo).
 *
 * @param WP_User|null $user Usuario explícito, o null para evaluar al actor efectivo.
 * @return bool
 */
function dox_pos_is_counter_only( $user = null ) {
	if ( ! ( $user instanceof WP_User ) ) {
		$in_wp_admin = is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		if ( ! $in_wp_admin && get_current_user_id() > 0 && apply_filters( 'dox_pos_counter_pin_active', false ) ) {
			if ( ! apply_filters( 'dox_pos_counter_pin_unlocked', false ) ) {
				return true; // Pantalla bajo bloqueo de PIN: falla cerrado a solo Mostrador.
			}
			$user = dox_pos_actor();
		} else {
			$user = wp_get_current_user();
		}
	}
	if ( ! $user || ! $user->exists() ) {
		return false;
	}
	return in_array( DOX_POS_COUNTER_ROLE, (array) $user->roles, true )
		&& ! in_array( 'caja', (array) $user->roles, true )
		&& ! user_can( $user, 'edit_posts' )
		&& ! user_can( $user, 'manage_woocommerce' );
}

/**
 * Lo que la API le deja hacer a quien solo cobra en el Mostrador: buscar, escanear, cobrar (solo
 * ventas de mostrador), el turno y las devoluciones. La lista de pedidos le llega vacía.
 *
 * @param WP_REST_Request $request La petición.
 * @return bool
 */
function dox_pos_counter_only_allows( $request ) {
	$route  = strtolower( untrailingslashit( preg_replace( '#^/dox-pos/v1#i', '', (string) $request->get_route() ) ) );
	$method = $request->get_method();
	if ( ! dox_pos_counter_on() ) {
		return false; // Con el Mostrador apagado, quien solo cobra en él no tiene nada que hacer en la caja.
	}
	// Con el bloqueo de PIN activo y sin desbloquear, fallar cerrado (solo /ping; el Pro abre sus rutas de desbloqueo).
	if ( apply_filters( 'dox_pos_counter_pin_active', false ) && ! apply_filters( 'dox_pos_counter_pin_unlocked', false ) ) {
		$ok = 'GET' === $method && '/ping' === $route;
		return (bool) apply_filters( 'dox_pos_counter_only_allows', $ok, $route, $method, $request );
	}
	if ( preg_match( '#^/app/(info|claim|code|me|devices|shared)(/|$)#', $route ) && dox_pos_app_enabled() ) {
		$ok = true; // Conectar y desconectar su propio teléfono (includes/app.php ya limita de quién).
	} elseif ( 'GET' === $method ) {
		$ok = (bool) preg_match( '#^/(search|top|orders|credit|ping|counter/(scan|shift|order))$#', $route ); // credit: el saldo de la clienta, para cobrar con él.
	} elseif ( '/orders' === $route ) {
		$b  = (array) $request->get_json_params();
		$ok = ! empty( $b['counter'] ) && empty( $b['hold'] );
	} else {
		$ok = (bool) preg_match( '#^/counter/(quote|shift/open|shift/close|refund)$#', $route );
	}
	// Los añadidos abren lo suyo del Mostrador (el Pro: el PIN y las entradas y salidas de dinero).
	return (bool) apply_filters( 'dox_pos_counter_only_allows', $ok, $route, $method, $request );
}
