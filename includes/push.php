<?php
/**
 * Avisos de venta (el "cachín") en los teléfonos conectados. La tienda no habla con Apple ni con Google ni ve el
 * token de ningún teléfono: le pide a api.doxstudio.com que avise a los teléfonos que dice por su uuid (el id
 * público de la llave), con el número del pedido, el importe y la moneda. Nada de datos del cliente.
 *
 * Existe solo con la conexión de teléfonos encendida (includes/app.php) y no llama a nadie ni escribe en la cola
 * mientras ninguna persona haya encendido los avisos en su teléfono. El cambio de estado solo se apunta; la cola se
 * escribe y se envía al terminar la petición, después de responder: una venta nunca espera ni falla por un aviso.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DOX_POS_PUSH_DB       = '2';
const DOX_POS_PUSH_SEND     = 'dox_pos_push_send'; // La tarea de Action Scheduler que reintenta.
const DOX_POS_PUSH_FRESH    = HOUR_IN_SECONDS;     // Un pago más viejo que esto ya no es noticia.
const DOX_POS_PUSH_LIFE     = DAY_IN_SECONDS;      // Un aviso que no salió en este tiempo se descarta.
const DOX_POS_PUSH_CAP      = 5;                   // Avisos de pedidos web sin pagar (los crea cualquiera)...
const DOX_POS_PUSH_CAP_COD  = 20;                  // ...los de contraentrega, aparte, que son pedidos de verdad...
const DOX_POS_PUSH_WINDOW   = 10 * MINUTE_IN_SECONDS; // ...cada este rato.
const DOX_POS_PUSH_BATCH    = 5;                   // Más ventas pagadas que estas en una petición son un solo aviso.

/**
 * La dirección del intermediario. La constante solo sirve para probar en local.
 *
 * @return string
 */
function dox_pos_push_relay() {
	return untrailingslashit( defined( 'DOX_POS_PUSH_RELAY' ) ? DOX_POS_PUSH_RELAY : 'https://api.doxstudio.com/wp-json/dox-push/v1' );
}

/**
 * La dirección de la tienda como la conoce el intermediario. El ajuste y no home_url(): un plugin de idiomas la
 * cambia según la visita.
 *
 * @return string
 */
function dox_pos_push_home() {
	return untrailingslashit( (string) get_option( 'home' ) );
}

/**
 * Apunta un fallo en el registro. Nunca con secretos, boletos ni llaves.
 *
 * @param string $text Qué pasó.
 */
function dox_pos_push_log( $text ) {
	error_log( 'Dox POS push: ' . $text ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

/**
 * ¿Sirve el alta? Con el secreto rechazado o la tienda en otra dirección (migración, copia) hay que volver a darse
 * de alta, y los teléfonos tienen que registrarse otra vez.
 *
 * @param mixed $store La opción dox_pos_push_store.
 * @return bool
 */
function dox_pos_push_store_ok( $store ) {
	return ! empty( $store['secret'] ) && empty( $store['stale'] ) && dox_pos_push_home() === $store['url'];
}

/**
 * Las opciones que se miran en cada petición van en autoload y se leen de ahí, sin consultas aunque no existan.
 *
 * @param string $name dox_pos_push_on (hay algún teléfono con avisos), dox_pos_push_known (hay alguno apuntado) o
 *                     dox_pos_push_next (cuándo toca reintentar).
 * @return int
 */
function dox_pos_push_flag( $name ) {
	$all = wp_load_alloptions();
	return (int) ( $all[ $name ] ?? 0 );
}

function dox_pos_push_devices_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_push_devices';
}

function dox_pos_push_queue_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_push_queue';
}

/**
 * Las tablas se crean la primera vez que un teléfono pide los avisos: una tienda que no los usa no las tiene.
 *
 * @return bool Quedaron hechas.
 */
function dox_pos_push_install() {
	global $wpdb;
	if ( DOX_POS_PUSH_DB === (string) get_option( 'dox_pos_push_db', '0' ) ) {
		return true;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$devices = dox_pos_push_devices_table();
	$queue   = dox_pos_push_queue_table();
	dbDelta(
		"CREATE TABLE {$devices} (
			app_uuid char(36) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			scope varchar(20) NOT NULL DEFAULT 'all',
			min_amount decimal(15,2) NOT NULL DEFAULT 0,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (app_uuid)
		) {$charset};"
	);
	dbDelta(
		"CREATE TABLE {$queue} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id varchar(100) NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(20) NOT NULL,
			capped tinyint(1) NOT NULL DEFAULT 0,
			device char(36) NOT NULL DEFAULT '',
			skip_user bigint(20) unsigned NOT NULL DEFAULT 0,
			qty int(11) unsigned NOT NULL DEFAULT 0,
			attempts int(11) NOT NULL DEFAULT 0,
			next_at bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			sent_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY pending (sent_at,next_at)
		) {$charset};"
	);
	foreach ( array( $devices, $queue ) as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false;
		}
	}
	update_option( 'dox_pos_push_db', DOX_POS_PUSH_DB, false );
	return true;
}

/* ------------------------------------------------ Quién puede recibirlos */

/**
 * ¿Le tocan avisos a esta persona? Con la caja y los pedidos: el cajero de mostrador no.
 *
 * @param WP_User $user La persona.
 * @return bool
 */
function dox_pos_push_allowed( $user ) {
	return $user instanceof WP_User && user_can( $user, DOX_POS_CAP ) && ! dox_pos_is_counter_only( $user );
}

/**
 * Cómo está hoy la llave de un teléfono: 'ok', 'paused' (hoy no entra, pero puede volver) o 'gone' (ya no vuelve).
 *
 * @param string $uuid El teléfono.
 * @return string
 */
function dox_pos_push_key_state( $uuid ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', dox_pos_app_phones_table(), $uuid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $wpdb->last_error ) {
		return 'paused'; // Un fallo de la base no borra nada.
	}
	if ( ! $row || null !== $row['revoked_at'] || get_current_blog_id() !== (int) $row['blog_id'] || ( $row['last_used_at'] ?? $row['created_at'] ) < dox_pos_app_idle_cutoff() ) {
		return 'gone';
	}
	$user = get_userdata( (int) $row['user_id'] );
	if ( ! $user || ! hash_equals( $row['pass_mark'], dox_pos_app_pass_mark( $user ) ) || ! user_can( $user, DOX_POS_CAP ) ) {
		return $wpdb->last_error ? 'paused' : 'gone';
	}
	$ok = dox_pos_push_allowed( $user )
		&& ( ! is_multisite() || is_user_member_of_blog( $user->ID ) )
		&& dox_pos_app_maker_ok( $row, $user )
		&& dox_pos_app_access( $user, $uuid )
		&& '' === (string) ( $row['shared'] ?? '' ); // A una caja compartida no le llegan nunca: enseñarían ventas a quien sea.
	return $ok ? 'ok' : 'paused';
}

/**
 * ¿Tiene este teléfono los avisos encendidos?
 *
 * @param string $uuid El teléfono.
 * @return bool
 */
function dox_pos_push_is_on( $uuid ) {
	global $wpdb;
	if ( '' === $uuid || DOX_POS_PUSH_DB !== (string) get_option( 'dox_pos_push_db', '0' ) ) {
		return false;
	}
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE app_uuid = %s AND enabled = 1', dox_pos_push_devices_table(), $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Apunta si queda algún teléfono con avisos. enabled: 1 encendido, 0 solo pidió el boleto, 2 tiene que registrarse
 * otra vez (la tienda se dio de alta como otra).
 */
function dox_pos_push_recount() {
	global $wpdb;
	$count = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS known, COALESCE( SUM( enabled = 1 ), 0 ) AS live FROM %i', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	update_option( 'dox_pos_push_on', (int) $count->live ? 1 : 0, true );
	update_option( 'dox_pos_push_known', (int) $count->known ? 1 : 0, true );
	if ( ! (int) $count->known ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE type <> 'drop'", dox_pos_push_queue_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/**
 * Deja de avisar a un teléfono. Con $tell, el intermediario borra además su token: queda en la cola y sale después de
 * responder.
 *
 * @param string $uuid El teléfono.
 * @param bool   $tell Falso cuando fue el intermediario quien dijo que no lo conoce.
 */
function dox_pos_push_forget( $uuid, $tell = true ) {
	global $wpdb;
	if ( ! $wpdb->delete( dox_pos_push_devices_table(), array( 'app_uuid' => $uuid ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return;
	}
	$store = get_option( 'dox_pos_push_store' );
	if ( $tell && ! empty( $store['id'] ) ) {
		// El de una vez anterior (ya enviado) no puede tapar este: el teléfono se volvió a registrar.
		$wpdb->delete( dox_pos_push_queue_table(), array( 'event_id' => $store['id'] . ':drop:' . $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_push_insert( $store['id'] . ':drop:' . $uuid, 0, 'drop', $uuid );
	}
	dox_pos_push_recount();
}

/**
 * Los teléfonos cuya llave ya no vuelve a valer (desconectados, sin permiso, contraseña nueva) salen de los avisos.
 */
function dox_pos_push_sweep() {
	global $wpdb;
	$uuids = $wpdb->get_col( $wpdb->prepare( 'SELECT app_uuid FROM %i', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( (array) $uuids as $uuid ) {
		if ( 'gone' === dox_pos_push_key_state( $uuid ) ) {
			dox_pos_push_forget( $uuid );
		}
	}
}

// app.php avisa cuando corta teléfonos; se mira al terminar, ya escrito todo.
add_action( 'dox_pos_app_phones_changed', 'dox_pos_push_phones_changed' );
function dox_pos_push_phones_changed() {
	if ( dox_pos_push_flag( 'dox_pos_push_known' ) ) {
		$GLOBALS['dox_pos_push_sweep'][ get_current_blog_id() ] = true;
	}
}

/* ------------------------------------------------------- Qué dispara el aviso */

// El gancho solo anota: ni consultas ni llamadas en medio de la venta.
add_action( 'woocommerce_order_status_changed', 'dox_pos_push_note', 10, 3 );
function dox_pos_push_note( $order_id, $from, $to ) {
	try {
		if ( ! dox_pos_push_flag( 'dox_pos_push_on' ) || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
			return;
		}
		$sold = in_array( $to, DOX_POS_SOLD, true ) && ! in_array( $from, DOX_POS_SOLD, true );
		$held = 'on-hold' === $to && ! in_array( $from, DOX_POS_SOLD, true );
		// Sacar un pedido de la papelera no es una venta.
		if ( 'trash' === $from || ( ! $sold && ! $held ) ) {
			return;
		}
		$key  = get_current_blog_id() . ':' . (int) $order_id;
		$seen = $GLOBALS['dox_pos_push_seen'][ $key ] ?? array(
			'blog'   => get_current_blog_id(),
			'order'  => (int) $order_id,
			'sold'   => false,
			'held'   => false,
			'waited' => false,
			'phone'  => '',
			'user'   => 0,
		);
		$seen['sold'] = $seen['sold'] || $sold;
		$seen['held'] = $seen['held'] || $held;
		// De "en espera" a vendido: alguien está confirmando ahora un pago por fuera.
		$seen['waited'] = $seen['waited'] || ( $sold && 'on-hold' === $from );
		// El teléfono que hace la venta ya suena solo. Se apunta ahora: al terminar la petición ya no está.
		if ( dox_pos_app_phone() ) {
			$seen['phone'] = (string) $GLOBALS['dox_pos_app_phone']['id'];
		} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST && dox_pos_app_is_route( $GLOBALS['wp']->query_vars['rest_route'] ?? '' ) ) {
			// Vendido en la caja web: quien cobra (con PIN, quien lo puso) no necesita el aviso en su propio teléfono.
			$seen['user'] = (int) dox_pos_actor_id();
		}
		$GLOBALS['dox_pos_push_seen'][ $key ] = $seen;
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}

/**
 * Lo que hay que cobrarle a la memoria de la venta: lo que entró por una forma de pago más lo que se pagó con saldo o
 * abonos, sin el abono al saldo que vaya dentro (eso no es una venta).
 *
 * @param WC_Order $order El pedido.
 * @return float
 */
function dox_pos_push_amount( $order ) {
	return round( (float) $order->get_total() + dox_pos_order_credit_used( $order ) - dox_pos_order_deposit( $order ), 3 );
}

/**
 * Con el pedido ya guardado del todo (sus marcas se pueden escribir después del cambio de estado), dice si suena y cómo.
 *
 * @param array $seen Lo que apuntó dox_pos_push_note().
 * @return array|null order, type y web.
 */
function dox_pos_push_classify( $seen ) {
	$order = wc_get_order( $seen['order'] );
	if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type()
		|| $order->get_meta( '_dox_pos_demo' ) || $order->get_meta( '_dox_pos_layaway_of' ) ) {
		return null; // Una demostración o un abono no son una venta.
	}
	$amount = dox_pos_push_amount( $order );
	$web    = 'web' === dox_pos_order_origin( $order );
	$paid   = $order->get_date_paid();
	$method = $order->get_payment_method();
	$type   = '';
	if ( $seen['sold'] && in_array( $order->get_status(), DOX_POS_SOLD, true ) ) {
		// Cuenta la fecha de pago y no la de creación: un apartado viejo que se paga hoy suena hoy. Sin fecha de pago
		// solo se sabe cuándo se creó: un pedido viejo que alguien mueve no es una venta de hoy, salvo que estuviera
		// en espera o sea contraentrega o transferencia, que justo así es como se dan por vendidas.
		$made = $paid ? $paid : $order->get_date_created();
		if ( $made && $made->getTimestamp() < time() - DOX_POS_PUSH_FRESH && ( $paid || ( ! $seen['waited'] && ! in_array( $method, array( 'cod', 'bacs', 'dox_pos_transfer' ), true ) ) ) ) {
			return null;
		}
		if ( $amount > 0 ) {
			$type = 'cod' === $method && ! $order->has_status( 'completed' ) ? 'cod' : 'paid';
		} elseif ( $web && ! $order->has_status( 'completed' ) && ! dox_pos_order_deposit( $order ) ) {
			$type = 'to_ship'; // Cupón o tarjeta de regalo lo dejan en 0, pero hay que despacharlo.
		}
	} elseif ( $seen['held'] && $web && $amount > 0 && $order->has_status( 'on-hold' ) && ! $paid ) {
		$type = 'unpaid';
	}
	return $type ? array(
		'order' => $order->get_id(),
		'type'  => $type,
		'web'   => $web,
	) : null;
}

/**
 * ¿Hay alguien más a quien avisar, aparte de quien vendió?
 */
function dox_pos_push_others( $seen ) {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE enabled = 1 AND app_uuid <> %s AND ( %d = 0 OR user_id <> %d ) LIMIT 1', dox_pos_push_devices_table(), $seen['phone'], $seen['user'], $seen['user'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Deja en la cola lo que se vendió en esta petición, en este sitio. Cada pedido va por su cuenta: uno que falle no
 * calla a los demás.
 *
 * @param array[] $list Lo que apuntó dox_pos_push_note().
 */
function dox_pos_push_decide( $list ) {
	$store = get_option( 'dox_pos_push_store' );
	// La instalación pone al día las tablas si vienen de una versión anterior.
	if ( empty( $store['id'] ) || ! dox_pos_push_install() ) {
		return;
	}
	$found = array();
	foreach ( $list as $seen ) {
		try {
			$one = dox_pos_push_classify( $seen );
			if ( $one && dox_pos_push_others( $seen ) ) {
				$found[] = $one + $seen;
			}
		} catch ( Throwable $e ) {
			dox_pos_push_log( $e->getMessage() );
		}
	}
	// Muchas ventas de golpe (una importación a mano, un cambio en lote): un solo cachín que las cuenta.
	$paid  = count( array_keys( array_column( $found, 'type' ), 'paid', true ) );
	$batch = $paid > DOX_POS_PUSH_BATCH;
	$many  = null;
	foreach ( $found as $one ) {
		try {
			$event = $store['id'] . ':' . $one['order'] . ':' . $one['type'];
			if ( 'paid' === $one['type'] && $batch ) {
				dox_pos_push_insert( $event, $one['order'], 'paid', '', array( 'sent_at' => time() ) ); // Apuntada: no suena después.
				$many = $one;
			} elseif ( in_array( $one['type'], array( 'unpaid', 'to_ship' ), true ) || ( 'cod' === $one['type'] && $one['web'] ) ) {
				dox_pos_push_insert_capped( $store['id'], $event, $one );
			} else {
				dox_pos_push_insert( $event, $one['order'], $one['type'], $one['phone'], array( 'skip_user' => $one['user'] ) );
			}
		} catch ( Throwable $e ) {
			dox_pos_push_log( $e->getMessage() );
		}
	}
	if ( $many ) {
		dox_pos_push_insert( $store['id'] . ':manypaid:' . time() . wp_rand( 100, 999 ), 0, 'many_paid', $many['phone'], array( 'skip_user' => $many['user'], 'qty' => $paid ) );
	}
}

/**
 * Los pedidos sin pagar de la web tienen tope. Con candado, para que dos a la vez no cuenten lo mismo.
 */
function dox_pos_push_insert_capped( $store_id, $event, $one ) {
	global $wpdb;
	$lock = 'dox_pos_push_cap_' . md5( $wpdb->prefix . DB_NAME );
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$table = dox_pos_push_queue_table();
	$since = time() - DOX_POS_PUSH_WINDOW;
	// Contraentregas y pedidos en 0 (hay que despacharlos) comparten tope.
	list( $cap, $first, $second ) = 'unpaid' === $one['type'] ? array( DOX_POS_PUSH_CAP, 'unpaid', 'unpaid' ) : array( DOX_POS_PUSH_CAP_COD, 'cod', 'to_ship' );
	if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE capped = 1 AND type IN (%s, %s) AND created_at > %d', $table, $first, $second, $since ) ) < $cap ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_push_insert( $event, $one['order'], $one['type'], $one['phone'], array( 'capped' => 1, 'skip_user' => $one['user'] ) );
	} elseif ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE type = 'many_unpaid' AND created_at > %d LIMIT 1", $table, $since ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_push_insert( $store_id . ':many:' . time(), 0, 'many_unpaid', '' );
	}
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Una fila en la cola. event_id es único: el mismo pedido y tipo entra una sola vez, lleguen cuantos cambios lleguen.
 *
 * @param string $event_id El id del aviso.
 * @param int    $order_id El pedido, o 0.
 * @param string $type     paid, many_paid, cod, to_ship, unpaid, many_unpaid o drop (borrar un teléfono en el intermediario).
 * @param string $device   El teléfono que vendió (no se le avisa) o, en drop, el que se borra.
 * @param array  $more     capped, skip_user, qty o sent_at.
 */
function dox_pos_push_insert( $event_id, $order_id, $type, $device, $more = array() ) {
	global $wpdb;
	$more += array(
		'capped'    => 0,
		'skip_user' => 0,
		'qty'       => 0,
		'sent_at'   => 0,
	);
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			'INSERT IGNORE INTO %i (event_id, order_id, type, capped, device, skip_user, qty, next_at, created_at, sent_at) VALUES (%s, %d, %s, %d, %s, %d, %d, %d, %d, %d)',
			dox_pos_push_queue_table(),
			$event_id,
			$order_id,
			$type,
			$more['capped'],
			$device,
			$more['skip_user'],
			$more['qty'],
			time(),
			time(),
			$more['sent_at']
		)
	);
	$GLOBALS['dox_pos_push_due'][ get_current_blog_id() ] = true;
}

/* ------------------------------------------------------------------ El envío */

/**
 * Al terminar la petición: escribe la cola y la envía sin que nadie espere.
 */
add_action( 'shutdown', 'dox_pos_push_shutdown', PHP_INT_MAX );
function dox_pos_push_shutdown() {
	try {
		$seen  = $GLOBALS['dox_pos_push_seen'] ?? array();
		$sweep = $GLOBALS['dox_pos_push_sweep'] ?? array();
		unset( $GLOBALS['dox_pos_push_seen'], $GLOBALS['dox_pos_push_sweep'] );
		$next  = dox_pos_push_flag( 'dox_pos_push_next' );
		$retry = $next && $next <= time();
		if ( ! $seen && ! $sweep && ! $retry && empty( $GLOBALS['dox_pos_push_due'] ) ) {
			return;
		}
		if ( ! dox_pos_app_enabled() ) {
			return;
		}
		$finish = function_exists( 'fastcgi_finish_request' ) ? 'fastcgi_finish_request' : ( function_exists( 'litespeed_finish_request' ) ? 'litespeed_finish_request' : '' );
		// Primero se responde: nada de lo que sigue lo puede esperar nadie. Con la sesión abierta, la siguiente
		// petición de ese navegador esperaría por ella.
		if ( $finish ) {
			if ( PHP_SESSION_ACTIVE === session_status() ) {
				session_write_close();
			}
			$finish();
		}
		foreach ( array_keys( $sweep ) as $blog ) {
			dox_pos_push_on_blog( $blog, 'dox_pos_push_sweep' );
		}
		$sales = array();
		foreach ( $seen as $one ) {
			$sales[ $one['blog'] ][] = $one;
		}
		foreach ( $sales as $blog => $list ) {
			dox_pos_push_on_blog( $blog, fn() => dox_pos_push_decide( $list ) );
		}
		$blogs = array_keys( $GLOBALS['dox_pos_push_due'] ?? array() );
		unset( $GLOBALS['dox_pos_push_due'] );
		if ( $retry ) {
			$blogs[] = get_current_blog_id();
		}
		// Sin forma de cerrar la respuesta lo manda Action Scheduler; en una tarea o por consola no hay nadie esperando.
		if ( ! $finish && ! wp_doing_cron() && 'cli' !== PHP_SAPI ) {
			foreach ( array_unique( $blogs ) as $blog ) {
				dox_pos_push_on_blog( $blog, fn() => dox_pos_push_schedule( time() ) );
			}
			return;
		}
		foreach ( array_unique( $blogs ) as $blog ) {
			dox_pos_push_on_blog( $blog, 'dox_pos_push_flush' );
		}
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}

/**
 * Hace algo en el sitio de la red donde pasó.
 */
function dox_pos_push_on_blog( $blog, $do ) {
	$switched = is_multisite() && get_current_blog_id() !== (int) $blog && switch_to_blog( (int) $blog );
	try {
		$do();
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Deja la tarea de reintento para la hora dada (una sola: la más temprana).
 *
 * @param int $when Cuándo.
 */
function dox_pos_push_schedule( $when ) {
	if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
		return;
	}
	$next = as_next_scheduled_action( DOX_POS_PUSH_SEND, array(), 'dox-pos' );
	if ( true === $next ) {
		$next = false; // La que está corriendo ahora no cuenta.
	}
	if ( false === $next || $next > $when ) {
		if ( false !== $next ) {
			as_unschedule_all_actions( DOX_POS_PUSH_SEND, array(), 'dox-pos' );
		}
		as_schedule_single_action( $when, DOX_POS_PUSH_SEND, array(), 'dox-pos' );
	}
}

add_action( DOX_POS_PUSH_SEND, 'dox_pos_push_flush' );
/**
 * Envía lo que está pendiente y ya toca. Un solo proceso a la vez: con el intermediario caído espera uno y no todos.
 */
function dox_pos_push_flush( $again = true ) {
	global $wpdb;
	if ( ! dox_pos_app_enabled() || DOX_POS_PUSH_DB !== (string) get_option( 'dox_pos_push_db', '0' ) ) {
		return;
	}
	$lock = 'dox_pos_push_flush_' . md5( $wpdb->prefix . DB_NAME );
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_push_schedule( time() + MINUTE_IN_SECONDS ); // Lo recoge quien está enviando; esto, por si no.
		return;
	}
	$table = dox_pos_push_queue_table();
	$down  = false;
	$taken = 0;
	try {
		// El reintento queda puesto antes de empezar: si el proceso se corta a la mitad, alguien vuelve.
		update_option( 'dox_pos_push_next', time() + MINUTE_IN_SECONDS, true );
		dox_pos_push_schedule( time() + MINUTE_IN_SECONDS );
		$now = time();
		// Lo viejo se descarta; lo enviado se guarda unos días para no repetirlo.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE (sent_at = 0 AND created_at < %d) OR (sent_at > 0 AND sent_at < %d)', $table, $now - DOX_POS_PUSH_LIFE, $now - WEEK_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		for ( $round = 0; $round < 5 && ! $down; $round++ ) {
			$now  = time();
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE sent_at = 0 AND next_at <= %d ORDER BY id LIMIT 20', $table, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $rows ) {
				break;
			}
			$before = $taken;
			foreach ( $rows as $row ) {
				$wait = $row->attempts < 1 ? MINUTE_IN_SECONDS : ( $row->attempts < 2 ? 5 * MINUTE_IN_SECONDS : 30 * MINUTE_IN_SECONDS );
				// Se toma la fila antes de enviarla.
				if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_at = %d, attempts = attempts + 1 WHERE id = %d AND sent_at = 0 AND next_at <= %d', $table, time() + $wait, $row->id, $now ) ) || $down ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					continue;
				}
				++$taken;
				try {
					$result = 'drop' === $row->type ? dox_pos_push_drop( $row->device ) : dox_pos_push_event( $row );
				} catch ( Throwable $e ) {
					dox_pos_push_log( $e->getMessage() );
					continue;
				}
				if ( 'done' === $result ) {
					$wpdb->update( $table, array( 'sent_at' => time() ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} elseif ( 'discard' === $result ) {
					$wpdb->delete( $table, array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} elseif ( 'soon' === $result ) {
					$wpdb->update( $table, array( 'next_at' => time() + 30 ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				} elseif ( 'down' === $result ) {
					$down = true; // No contesta: las demás no esperan otros tres segundos cada una.
				}
			}
			if ( $before === $taken ) {
				break; // No se pudo tomar ninguna (base llena o de solo lectura): no tiene sentido insistir.
			}
		}
		$next = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(next_at) FROM %i WHERE sent_at = 0', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'dox_pos_push_next', $next, true );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( DOX_POS_PUSH_SEND, array(), 'dox-pos' );
		}
		if ( $next ) {
			dox_pos_push_schedule( max( $next, time() + 30 ) );
		}
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
		if ( ! $taken ) {
			dox_pos_push_schedule( time() + 30 );
		}
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	// Lo que otra petición dejó mientras se soltaba el candado: una sola vuelta más, y solo si esta avanzó.
	if ( ! $down && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE sent_at = 0 AND attempts = 0 AND next_at <= %d LIMIT 1', $table, time() ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $again && $taken ) {
			dox_pos_push_flush( false );
		} else {
			dox_pos_push_schedule( time() + 30 );
		}
	}
}

/**
 * Los teléfonos a los que hoy se les puede avisar. Se comprueba cada llave justo antes de enviar.
 *
 * @param object $row La fila: no van el teléfono ni la persona que vendieron, ni quien encendió los avisos después.
 * @return string[]
 */
function dox_pos_push_recipients( $row ) {
	global $wpdb;
	$uuids = $wpdb->get_col( $wpdb->prepare( 'SELECT app_uuid FROM %i WHERE enabled = 1 AND app_uuid <> %s AND ( %d = 0 OR user_id <> %d ) AND created_at <= %d', dox_pos_push_devices_table(), $row->device, $row->skip_user, $row->skip_user, $row->created_at ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$out   = array();
	foreach ( (array) $uuids as $uuid ) {
		$state = dox_pos_push_key_state( $uuid );
		if ( 'ok' === $state ) {
			$out[] = $uuid;
		} elseif ( 'gone' === $state ) {
			dox_pos_push_forget( $uuid );
		}
	}
	return $out;
}

/**
 * Manda el aviso de una fila.
 *
 * @param object $row La fila.
 * @return string done, discard, soon (volver a preguntar ya), retry o down (no contesta).
 */
function dox_pos_push_event( $row ) {
	global $wpdb;
	$devices = dox_pos_push_recipients( $row );
	if ( ! $devices ) {
		// Con teléfonos por volver a registrarse se espera; sin nadie, no hay a quién.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE enabled = 2 LIMIT 1', dox_pos_push_devices_table() ) ) ? 'retry' : 'discard'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$store = get_option( 'dox_pos_push_store' );
	$body  = array(
		// Con el id de hoy: la tienda pudo volver a darse de alta con el aviso en la cola.
		'event_id'   => ( $store['id'] ?? '' ) . strstr( $row->event_id, ':' ),
		'type'       => $row->type,
		'store_name' => wp_specialchars_decode( dox_pos_brand_name(), ENT_QUOTES ),
		'devices'    => $devices,
	);
	if ( 'many_paid' === $row->type ) {
		$body['count'] = (int) $row->qty;
	}
	if ( $row->order_id ) {
		$order = wc_get_order( (int) $row->order_id );
		if ( ! $order instanceof WC_Order || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) )
			|| ( 'unpaid' === $row->type && ( ! $order->has_status( 'on-hold' ) || $order->get_date_paid() ) ) ) {
			return 'discard'; // Ya no hay venta que celebrar, o ya no está sin pagar.
		}
		$body += array(
			'order_id'     => $order->get_id(),
			'order_number' => (string) $order->get_order_number(),
			'amount'       => dox_pos_push_amount( $order ),
			'currency'     => $order->get_currency(),
		);
	}
	$res = dox_pos_push_call( 'POST', '/events', $body, 3 );
	dox_pos_push_unknown( $res );
	if ( 200 === $res['code'] && 'sent' === ( $res['body']['state'] ?? '' ) ) {
		return 'done';
	}
	if ( 409 === $res['code'] ) {
		$state = $res['body']['state'] ?? '';
		return 'sent' === $state ? 'done' : ( 'queued' === $state ? 'soon' : 'retry' );
	}
	return dox_pos_push_failed( $res );
}

/**
 * Borra un teléfono en el intermediario.
 *
 * @param string $uuid El teléfono.
 * @return string
 */
function dox_pos_push_drop( $uuid ) {
	if ( dox_pos_push_is_on( $uuid ) ) {
		return 'discard'; // Lo volvieron a encender: el token nuevo no se borra.
	}
	$res = dox_pos_push_call( 'DELETE', '/devices/' . $uuid, array( 'uuid' => $uuid ), 3 );
	return 200 === $res['code'] || 404 === $res['code'] ? 'done' : dox_pos_push_failed( $res );
}

/**
 * Qué hacer con una respuesta que no fue buena.
 */
function dox_pos_push_failed( $res ) {
	if ( 0 === $res['code'] ) {
		return 'down';
	}
	if ( $res['code'] < 0 ) {
		return 'retry'; // El alta no sirve: la fila espera a que un teléfono la renueve.
	}
	if ( 401 === $res['code'] ) {
		if ( 'dox_push_time' === ( $res['body']['code'] ?? '' ) ) {
			return 'retry';
		}
		// Se relee de la base: otro proceso pudo renovar el alta mientras este enviaba.
		wp_cache_delete( 'dox_pos_push_store', 'options' );
		$store = get_option( 'dox_pos_push_store' );
		if ( empty( $store['secret'] ) ) {
			return 'retry';
		}
		if ( $store['secret'] !== ( $res['secret'] ?? '' ) ) {
			return 'soon';
		}
		// El intermediario ya no reconoce a la tienda (una renovación cortada a la mitad): se vuelve a dar de alta
		// aquí mismo, que ya se respondió, con el límite de una vez por hora.
		update_option( 'dox_pos_push_store', array_merge( $store, array( 'stale' => 1 ) ), false );
		return dox_pos_push_store_ok( dox_pos_push_store() ) ? 'soon' : 'retry';
	}
	dox_pos_push_log( 'relay answered ' . $res['code'] . ' ' . ( $res['body']['code'] ?? '' ) );
	return 429 === $res['code'] || $res['code'] >= 500 ? 'retry' : 'discard';
}

/**
 * Los teléfonos que el intermediario ya no conoce (Apple o Google rechazaron su token).
 */
function dox_pos_push_unknown( $res ) {
	foreach ( (array) ( $res['body']['unknown_devices'] ?? array() ) as $uuid ) {
		if ( is_string( $uuid ) ) {
			dox_pos_push_forget( $uuid, false );
		}
	}
}

/**
 * Una llamada firmada al intermediario: HMAC del método, la ruta, el sello de tiempo y el cuerpo con el secreto.
 *
 * @return array{code:int,body:array} code 0 = no contestó; -1 = sin un alta que sirva, no se llamó.
 */
function dox_pos_push_call( $method, $path, $body, $timeout ) {
	$store = get_option( 'dox_pos_push_store' );
	// Una copia de la tienda (pruebas, migración) conserva el secreto: no puede avisar a los teléfonos de la original.
	if ( ! dox_pos_push_store_ok( $store ) ) {
		return array(
			'code' => -1,
			'body' => array(),
		);
	}
	$json = wp_json_encode( $body );
	$time = (string) time();
	$res = dox_pos_push_request(
		$method,
		$path,
		$json,
		$timeout,
		array(
			'X-Dox-Store'     => $store['id'],
			'X-Dox-Timestamp' => $time,
			'X-Dox-Signature' => hash_hmac( 'sha256', $method . "\n" . $path . "\n" . $time . "\n" . $json, $store['secret'] ),
		)
	);
	return $res + array( 'secret' => $store['secret'] ); // Con cuál se firmó, por si la rechazan.
}

function dox_pos_push_request( $method, $path, $json, $timeout, $headers = array() ) {
	$res = wp_remote_request(
		dox_pos_push_relay() . $path,
		array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => 16 * KB_IN_BYTES,
			'headers'             => array( 'Content-Type' => 'application/json' ) + $headers,
			'body'                => $json,
		)
	);
	if ( is_wp_error( $res ) ) {
		dox_pos_push_log( $res->get_error_message() );
		return array(
			'code' => 0,
			'body' => array(),
		);
	}
	$body = json_decode( wp_remote_retrieve_body( $res ), true );
	$body = is_array( $body ) ? $body : array();
	// El código acaba en el registro: solo letras, números y guiones.
	if ( isset( $body['code'] ) ) {
		$body['code'] = is_string( $body['code'] ) ? sanitize_key( $body['code'] ) : '';
	}
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $res ),
		'body' => $body,
	);
}

/* ---------------------------------------------------------- El alta de la tienda */

/**
 * El secreto de la tienda. Si no lo tiene (o ya no sirve) se da de alta: el intermediario no lo responde, se lo
 * entrega a la dirección de la tienda, y esta solo lo recibe si fue ella quien empezó.
 *
 * @return array|null id, secret, url y at (cuándo se dio de alta).
 */
function dox_pos_push_store() {
	global $wpdb;
	$lock = 'dox_pos_push_enroll_' . md5( $wpdb->prefix . DB_NAME );
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null;
	}
	try {
		wp_cache_delete( 'dox_pos_push_store', 'options' );
		$store = get_option( 'dox_pos_push_store' );
		$good  = dox_pos_push_store_ok( $store );
		// Un alta que sirve se renueva como mucho una vez al día (por si el intermediario la perdió).
		if ( $good && (int) ( $store['at'] ?? 0 ) > time() - DAY_IN_SECONDS ) {
			return $store;
		}
		// Una que dejó de servir no se rehace más de una vez por hora.
		$broken = ! $good && ! empty( $store['secret'] );
		if ( $broken && (int) get_option( 'dox_pos_push_tried', 0 ) > time() - HOUR_IN_SECONDS ) {
			return null;
		}
		$request  = bin2hex( random_bytes( 16 ) );
		$verifier = bin2hex( random_bytes( 32 ) );
		set_transient( 'dox_pos_push_req_' . $request, $verifier, 10 * MINUTE_IN_SECONDS );
		$res = dox_pos_push_request(
			'POST',
			'/stores',
			wp_json_encode(
				array(
					'store_url'     => dox_pos_push_home(),
					'request_id'    => $request,
					'verifier_hash' => hash( 'sha256', $verifier ),
				)
			),
			12
		);
		delete_transient( 'dox_pos_push_req_' . $request );
		// Cuenta el intento que el intermediario contestó de verdad; un 429 o un 503 no son un no.
		if ( $broken && in_array( $res['code'], array( 200, 400, 403 ), true ) ) {
			update_option( 'dox_pos_push_tried', time(), false );
		}
		// Lo dejó la otra petición (push/enroll), que corrió aparte mientras esta esperaba.
		$got = get_transient( 'dox_pos_push_got_' . $request );
		delete_transient( 'dox_pos_push_got_' . $request );
		// Sin respuesta pero con la entrega hecha: el intermediario ya guardó el secreto nuevo.
		if ( ! in_array( $res['code'], array( 0, 200 ), true ) || ! is_array( $got ) ) {
			return $good ? $store : null;
		}
		// Si ahora es otra tienda para el intermediario, los teléfonos de antes tienen que registrarse de nuevo.
		if ( ! empty( $store['id'] ) && $store['id'] !== $got['id'] ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET enabled = 2 WHERE enabled = 1', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			dox_pos_push_recount();
		}
		$store = $got + array(
			'url' => dox_pos_push_home(),
			'at'  => time(),
		);
		update_option( 'dox_pos_push_store', $store, false ); // Sin autoload: el secreto no va en cada visita.
		return $store;
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/* ------------------------------------------------------------------- API REST */

// Se engancha a la par de las rutas de la app, así que solo existen con la conexión encendida.
add_action( 'rest_api_init', 'dox_pos_push_routes' );
function dox_pos_push_routes() {
	if ( ! dox_pos_app_enabled() ) {
		return;
	}
	$ns = 'dox-pos/v1';
	// Pública: la llama el intermediario. Solo vale mientras la tienda espera justo esa respuesta.
	register_rest_route(
		$ns,
		'/push/enroll',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dox_pos_rest_push_enroll',
			'permission_callback' => '__return_true',
		)
	);
	foreach ( array(
		'/app/push/ticket' => 'dox_pos_rest_push_ticket',
		'/app/push'        => 'dox_pos_rest_push_set',
		'/app/push/test'   => 'dox_pos_rest_push_test',
	) as $route => $callback ) {
		register_rest_route(
			$ns,
			$route,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => $callback,
				'permission_callback' => '/app/push' === $route ? 'dox_pos_push_set_permission' : 'dox_pos_rest_permission',
			)
		);
	}
}

/**
 * Apagar los avisos del propio teléfono lo puede quien sea, también el cajero de mostrador.
 */
function dox_pos_push_set_permission( $request ) {
	if ( dox_pos_app_phone() && current_user_can( DOX_POS_CAP ) && false === ( ( (array) $request->get_json_params() )['enabled'] ?? null ) ) {
		return true;
	}
	return dox_pos_rest_permission( $request );
}

function dox_pos_rest_push_enroll( WP_REST_Request $request ) {
	$b       = (array) $request->get_json_params();
	$id      = is_string( $b['request_id'] ?? null ) && preg_match( '/^[0-9a-f]{32}$/D', $b['request_id'] ) ? $b['request_id'] : '';
	$store   = is_string( $b['store_id'] ?? null ) && preg_match( '/^st_[0-9a-f]{16,32}$/D', $b['store_id'] ) ? $b['store_id'] : '';
	$secret  = is_string( $b['secret'] ?? null ) && preg_match( '/^[0-9a-f]{64}$/D', $b['secret'] ) ? $b['secret'] : '';
	$pending = $id ? get_transient( 'dox_pos_push_req_' . $id ) : false;
	// Borrarlo antes de responder: la petición sirve una sola vez.
	if ( ! $pending || ! $store || ! $secret || ! delete_transient( 'dox_pos_push_req_' . $id ) ) {
		return new WP_Error( 'dox_pos_push_enroll', __( 'This store did not ask for that.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	set_transient(
		'dox_pos_push_got_' . $id,
		array(
			'id'     => $store,
			'secret' => $secret,
		),
		MINUTE_IN_SECONDS
	);
	return rest_ensure_response( array( 'verifier' => $pending ) );
}

/**
 * El teléfono de la petición, si le tocan avisos. El uuid sale de la llave, nunca del cuerpo.
 *
 * @return string|WP_Error
 */
function dox_pos_push_phone() {
	if ( ! dox_pos_app_phone() ) {
		return new WP_Error( 'dox_pos_push_phone', __( 'Sale alerts are turned on from the phone app.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	if ( dox_pos_app_till() ) {
		return new WP_Error( 'dox_pos_push_shared', __( 'A shared till phone does not get sale alerts.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	if ( ! dox_pos_push_allowed( wp_get_current_user() ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user cannot get sale alerts: it needs access to the orders.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	return (string) $GLOBALS['dox_pos_app_phone']['id'];
}

/**
 * Lo que dice app/me de este teléfono.
 *
 * @return array{available:bool,enabled:bool}
 */
function dox_pos_push_me() {
	$available = ! dox_pos_app_till() && dox_pos_push_allowed( wp_get_current_user() );
	// Con el alta rota dice apagado: la app vuelve a registrarse y con eso se arregla.
	return array(
		'available' => $available,
		'enabled'   => $available && dox_pos_app_phone() && dox_pos_push_is_on( (string) $GLOBALS['dox_pos_app_phone']['id'] ) && dox_pos_push_store_ok( get_option( 'dox_pos_push_store' ) ),
	);
}

function dox_pos_push_unavailable() {
	return new WP_Error( 'dox_pos_push_unavailable', __( 'Sale alerts could not be set up right now. Try again in a few minutes.', 'dox-pos' ), array( 'status' => 503 ) );
}

function dox_pos_rest_push_ticket() {
	global $wpdb;
	$uuid = dox_pos_push_phone();
	if ( is_wp_error( $uuid ) ) {
		return $uuid;
	}
	$store = dox_pos_push_install() ? dox_pos_push_store() : null;
	if ( ! $store ) {
		return dox_pos_push_unavailable();
	}
	// Un borrado pendiente de antes se llevaría el registro nuevo.
	$wpdb->delete( dox_pos_push_queue_table(), array( 'event_id' => $store['id'] . ':drop:' . $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	// Se apunta ya: aunque la app registre el token y no llegue a encender, al desconectarse se manda el borrado.
	$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (app_uuid, user_id, enabled, created_at) VALUES (%s, %d, 0, %d)', dox_pos_push_devices_table(), $uuid, get_current_user_id(), time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	dox_pos_push_recount();
	$payload = rtrim( strtr( base64_encode( wp_json_encode( array( 's' => $store['id'], 'u' => $uuid, 'e' => time() + 5 * MINUTE_IN_SECONDS ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- El boleto firmado, no ofusca nada.
	return rest_ensure_response(
		array(
			'ticket'  => $payload . '.' . hash_hmac( 'sha256', $payload, $store['secret'] ),
			'relay'   => dox_pos_push_relay(),
			'expires' => 5 * MINUTE_IN_SECONDS,
		)
	);
}

function dox_pos_rest_push_set( WP_REST_Request $request ) {
	global $wpdb;
	$enabled = ( (array) $request->get_json_params() )['enabled'] ?? null;
	if ( ! is_bool( $enabled ) ) {
		return new WP_Error( 'dox_pos_push_value', __( 'Say whether sale alerts are on or off.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	// Apagar no pide permiso de pedidos: quien lo perdió también puede apagarlos.
	if ( ! $enabled ) {
		if ( dox_pos_app_phone() && DOX_POS_PUSH_DB === (string) get_option( 'dox_pos_push_db', '0' ) ) {
			dox_pos_push_forget( (string) $GLOBALS['dox_pos_app_phone']['id'] );
		}
		return rest_ensure_response( array( 'enabled' => false ) );
	}
	$uuid = dox_pos_push_phone();
	if ( is_wp_error( $uuid ) ) {
		return $uuid;
	}
	$store = get_option( 'dox_pos_push_store' );
	if ( ! dox_pos_push_store_ok( $store ) || ! dox_pos_push_install() ) {
		return dox_pos_push_unavailable();
	}
	$table = dox_pos_push_devices_table();
	$done  = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (app_uuid, user_id, created_at) VALUES (%s, %d, %d) ON DUPLICATE KEY UPDATE created_at = IF(enabled = 0, VALUES(created_at), created_at), enabled = 1', $table, $uuid, get_current_user_id(), time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( false === $done ) {
		return dox_pos_app_db_error();
	}
	$wpdb->delete( dox_pos_push_queue_table(), array( 'event_id' => $store['id'] . ':drop:' . $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	dox_pos_push_recount();
	return rest_ensure_response( array( 'enabled' => true ) );
}

function dox_pos_rest_push_test() {
	$uuid = dox_pos_push_phone();
	if ( is_wp_error( $uuid ) ) {
		return $uuid;
	}
	if ( ! dox_pos_push_is_on( $uuid ) ) {
		return new WP_Error( 'dox_pos_push_off', __( 'Turn on sale alerts on this phone first.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	$key  = 'dox_pos_push_test_' . $uuid;
	$used = array_filter( (array) get_transient( $key ), fn( $t ) => (int) $t > time() - MINUTE_IN_SECONDS );
	if ( count( $used ) >= 5 ) {
		return new WP_Error( 'dox_pos_push_limit', __( 'Too many test alerts. Wait a minute and try again.', 'dox-pos' ), array( 'status' => 429 ) );
	}
	$used[] = time();
	set_transient( $key, $used, MINUTE_IN_SECONDS );
	$store = get_option( 'dox_pos_push_store' );
	$res   = dox_pos_push_call(
		'POST',
		'/events',
		array(
			'event_id'   => ( $store['id'] ?? '' ) . ':test:' . bin2hex( random_bytes( 8 ) ),
			'type'       => 'test',
			'store_name' => wp_specialchars_decode( dox_pos_brand_name(), ENT_QUOTES ),
			'devices'    => array( $uuid ),
		),
		10
	);
	dox_pos_push_unknown( $res );
	if ( in_array( $uuid, (array) ( $res['body']['unknown_devices'] ?? array() ), true ) ) {
		return new WP_Error( 'dox_pos_push_device', __( 'This phone is no longer registered for sale alerts. Turn them off and on again.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	if ( 200 !== $res['code'] || 'sent' !== ( $res['body']['state'] ?? '' ) || empty( $res['body']['accepted'] ) ) {
		dox_pos_push_failed( $res );
		return new WP_Error( 'dox_pos_push_unavailable', __( 'The test alert could not be sent. Try again in a moment.', 'dox-pos' ), array( 'status' => 503 ) );
	}
	return rest_ensure_response( array( 'sent' => true ) );
}

/* ------------------------------------------------------------------- Limpieza */

/**
 * Al desactivar o desinstalar: el intermediario borra de una vez todos los teléfonos de este sitio, y aquí se van los
 * teléfonos, la cola, la tarea y el secreto (volver a activar da de alta con uno nuevo). Sirve también desde
 * uninstall.php, sin el resto del plugin.
 *
 * @param bool $all También las tablas.
 */
function dox_pos_push_clean( $all = false ) {
	global $wpdb;
	try {
		if ( DOX_POS_PUSH_DB === (string) get_option( 'dox_pos_push_db', '0' ) ) {
			dox_pos_push_call( 'DELETE', '/devices', new stdClass(), 3 ); // Si no contesta, sin filas aquí tampoco se manda nada.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', dox_pos_push_queue_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		delete_option( 'dox_pos_push_store' );
		delete_option( 'dox_pos_push_tried' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( DOX_POS_PUSH_SEND );
		}
		delete_option( 'dox_pos_push_on' );
		delete_option( 'dox_pos_push_known' );
		delete_option( 'dox_pos_push_next' );
		if ( $all ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', dox_pos_push_queue_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			delete_option( 'dox_pos_push_db' );
		}
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}
